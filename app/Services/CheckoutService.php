<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Payment;
use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use Illuminate\Support\Facades\DB;
use App\Enums\PaymentMethod;
use App\Enums\BookingPaymentStatus;
use App\Events\BookingPaymentConfirmed;
use App\Events\PaymentSucceeded;
use App\Services\RewardService;
use Illuminate\Validation\ValidationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Auth\Access\AuthorizationException;
use App\Models\User;
use App\Services\CurrencyService;

class CheckoutService
{
    public function __construct(
        private StripeService $stripeService,
        private RewardService $rewardService
    ) {}

    public function validateCheckout(
        Booking $booking,
        User $user,
        int $requestedAmountCents,
        int $redeemPoints
    ) : float {

        if ($user->id !== auth()->id()) {
            throw new AuthorizationException(
                __('messages.unauthorized_action')
            );
        }

        //cancelled or completed bookings can not be paid
        if (in_array($booking->status, [
            BookingStatus::CANCELLED,
            BookingStatus::COMPLETED,
        ])) {
            throw ValidationException::withMessages([
                'message' => __('messages.booking_already_completed_or_cancelled'),
            ]);
        }

        //expired bookings
        if ($booking->isExpired()) {
            throw ValidationException::withMessages([
                'message' => __('messages.booking_expired_cannot_pay'),
            ]);
        }

        $totalPaid = $booking->payments()
            ->where('status', PaymentStatus::PAID)
            ->sum(DB::raw('amount + discount_amount'));

        $totalPaidCents = (int) round((float) $totalPaid * 100);
        $bookingTotalCents=(int)round($booking->total_price*100);

        $remainingAmountCents = $bookingTotalCents - $totalPaidCents;

        if ($remainingAmountCents <= 0) {
            throw ValidationException::withMessages([
                'message' => __('messages.booking_already_paid'),
            ]);
        }

        if ($requestedAmountCents > $remainingAmountCents) {
            throw ValidationException::withMessages([
                'message' => __('messages.amount_exceeds_the_remaining_balance'),
            ]);
        }

        if ($redeemPoints > $user->reward_points) {
            throw ValidationException::withMessages([
                'message' => __('messages.redeem_points_exceeds_the_user_reward_points'),
            ]);
        }

        return $remainingAmountCents;
    }


    public function calculateAmounts(
        int $requestedAmountCents,
        int $redeemPoints,
        int $remainingAmountCents
    ): array {

        $redeemRate = max(1, (int) config('rewards.redeem_rate'));
        $redeemValueCents = (int) round(
            (float) config('rewards.redeem_value') * 100
        );

        // how many blocks of points are needed to cover this payment (rounded up)
        $neededBlocks = $redeemValueCents > 0
        ? intdiv($requestedAmountCents + $redeemValueCents - 1, $redeemValueCents)
        : 0;

        $usedBlocks = min(intdiv($redeemPoints, $redeemRate), $neededBlocks);

        $discountCents = min($usedBlocks * $redeemValueCents, $requestedAmountCents);

        $amountToChargeCents = max(
            0,
            $requestedAmountCents - $discountCents
        );

        $remainingAfterPaymentCents = max(
            0,
            $remainingAmountCents - $requestedAmountCents
        );

        return [
            'discountCents' => $discountCents,
            'amountToChargeCents' => $amountToChargeCents,
            'remainingAfterPaymentCents' => $remainingAfterPaymentCents,
            'redeemedPoints' => $usedBlocks * $redeemRate,
        ];
    }

    // a reused key is only valid for the exact same request
    private function ensureSameRequest(
        Payment $payment,
        Booking $booking,
        int $requestedDisplayAmountCents,
        string $requestedCurrency,
        int $redeemPoints
    ): void {
        $same = (int) $payment->booking_id === (int) $booking->id
            && (int) round($payment->requested_amount * 100) === $requestedDisplayAmountCents
            && $payment->requested_currency === $requestedCurrency
            && (int) $payment->redeemed_points === $redeemPoints;

        abort_unless($same, 409, __('messages.idempotency_key_reused'));
    }

    public function createPayment(
        Booking $booking,
        int $requestedDisplayAmountCents,
        string $requestedCurrency,
        int $amountToChargeCents,
        int $remainingAfterPaymentCents,
        int $redeemPoints,
        int $discountCents,
        string $idempotencyKey
    ): array{
        return DB::transaction(function () use (
            $booking,
            $requestedDisplayAmountCents,
            $requestedCurrency,
            $amountToChargeCents,
            $remainingAfterPaymentCents,
            $redeemPoints,
            $discountCents,
            $idempotencyKey
        ) {
            //lock booking
            $booking = Booking::whereKey($booking->id)
                ->lockForUpdate()
                ->first();

            //check if the booking is already confirmed(confirmed || checked_in || checked_out || completed)
            $wasConfirmed = ! in_array($booking->status, [
                BookingStatus::PENDING,
                BookingStatus::CANCELLED,
            ]);

            if ($booking->status === BookingStatus::CANCELLED || $booking->isExpired()) {
                throw ValidationException::withMessages([
                    'message' => __('messages.booking_expired_cannot_pay'),
                ]);
            }

            //check if a payment with the same idempotency key already exists
            $payment = Payment::where('idempotency_key', $idempotencyKey)
            ->lockForUpdate()
            ->first();

            if ($payment) {
                // a closed checkout's key can't be reused
                abort_if($payment->points_released_at !== null, 409, __('messages.idempotency_key_reused'));

                // must be the same booking, amount, currency and points
                $this->ensureSameRequest($payment, $booking, $requestedDisplayAmountCents, $requestedCurrency, $redeemPoints);

                return [
                    'payment' => $payment,
                    'booking' => $booking,
                    'wasConfirmed' => $wasConfirmed,
                ];
            }

            // only one active checkout per booking
            $hasActiveCheckout = Payment::where('booking_id', $booking->id)
                ->whereIn('status', [PaymentStatus::PENDING, PaymentStatus::FAILED])
                ->whereNull('points_released_at') // not closed yet
                ->lockForUpdate()
                ->exists();

            abort_if($hasActiveCheckout, 409, __('messages.payment_in_progress'));

            if ($redeemPoints > 0) {
                // lock the user: a second checkout has to wait here
                $user = User::whereKey($booking->user_id)->lockForUpdate()->firstOrFail();

                // points held by this user's unfinished payments
                $heldPoints = (int) Payment::whereIn('booking_id', Booking::where('user_id', $user->id)->select('id'))
                    ->whereIn('status', [PaymentStatus::PENDING, PaymentStatus::FAILED]) // declined cards still hold
                    ->whereNull('points_released_at')
                    ->lockForUpdate()
                    ->sum('redeemed_points');

                if ($redeemPoints > $user->reward_points - $heldPoints) {
                    throw ValidationException::withMessages([
                        'message' => __('messages.redeem_points_exceeds_the_user_reward_points'),
                    ]);
                }
            }

            //otherwise, create a new payment record
            try {

                // Create a new payment
                $payment = Payment::create([
                    'booking_id' => $booking->id,
                    'requested_amount'=>number_format(
                        $requestedDisplayAmountCents / 100,
                        2,
                        '.',
                        ''
                    ),
                    'requested_currency'=>$requestedCurrency,
                    'amount' => number_format($amountToChargeCents / 100, 2, '.', ''),
                    'remaining' => number_format($remainingAfterPaymentCents / 100, 2, '.', ''),
                    'discount_amount' => number_format($discountCents / 100, 2, '.', ''),
                    'redeemed_points' => $redeemPoints,
                    'status' => PaymentStatus::PENDING,
                    'payment_method' => PaymentMethod::CARD,
                    'idempotency_key' => $idempotencyKey,
                    'currency' => strtolower(config('app.currency', 'USD')),
                ]);

            } catch (\Illuminate\Database\QueryException $e) {

                //throw the exception if it's not a duplicate entry error
                if ($e->errorInfo[1] !== 1062) {
                    throw $e;
                }

                // Another request created the payment first.
                // Return the existing payment instead of failing.
                $payment=Payment::where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                $this->ensureSameRequest($payment, $booking, $requestedDisplayAmountCents, $requestedCurrency, $redeemPoints);
                return [
                    'payment' => $payment,
                    'booking' => $booking,
                    'wasConfirmed' => $wasConfirmed,
                ];
            }

            // Fully paid using reward points
            if ($amountToChargeCents <= 0) {

                $this->rewardService->process($booking->user, $booking, $payment);

                $payment->update([
                    'payment_method' => PaymentMethod::WALLET,
                    'status' => PaymentStatus::PAID,
                    'paid_at' => now(),
                ]);

                $remainingAmount=$payment->remaining;

                $booking->update([
                    'status' => $wasConfirmed ? $booking->status : BookingStatus::CONFIRMED,
                    'payment_status' => $remainingAmount <= 0
                            ? BookingPaymentStatus::PAID
                            : BookingPaymentStatus::PARTIAL,
                    'expires_at' => null,
                ]);

                // count the offer only once, when the booking is first confirmed
                if (! $wasConfirmed) {
                    $booking->offer?->increment('used_count');
                }
            }

            return [
                'payment' => $payment,
                'booking' => $booking,
                'wasConfirmed' => $wasConfirmed,
            ];
        });
    }

    public function completeRewardPayment(
        User $user,
        Booking $booking,
        Payment $payment,
        bool $wasConfirmed
    ): JsonResponse {
        //process the reward payment
        $this->rewardService->process(
            $user,
            $booking,
            $payment
        );
        $booking->load('user');
        //fire the payment succeeded event
        event(new PaymentSucceeded($booking, $payment));
        //fire the booking confirmed event only if it is the first payment and the booking was not already confirmed
        if(! $wasConfirmed && $booking->status === BookingStatus::CONFIRMED){
            event(new BookingPaymentConfirmed($booking, $payment));
        }

        return response()->json([
            'status_code' => 200,
            'message' => __('messages.payment_completed_using_reward_points'),
        ]);
    }

    public function createCheckoutSession(
        User $user,
        Booking $booking,
        Payment $payment,
        float $amountToCharge,
        string $idempotencyKey
    ) : JsonResponse {
        // Payment was already completed by a previous request
        if ($payment->status === PaymentStatus::PAID) {
            return response()->json([
                'status_code' => 200,
                'message' => __('messages.payment_already_completed'),
            ]);
        }
        if (! $payment->stripe_session_id) {
            //create a new checkout session
            $session = $this->stripeService->createCheckoutSession(
                $user,
                $booking,
                $payment,
                $amountToCharge,
                $idempotencyKey
            );

            $payment->update([
                'stripe_session_id' => $session->id,
                'stripe_payment_intent_id' => $session->payment_intent,
            ]);
        }else{
            //if the payment already has a stripe session id, return the existing session id and url
            $session = $this->stripeService->retrieveCheckoutSession($payment->stripe_session_id);
        }

        return response()->json([
            'status_code' => 200,
            'message' => __('messages.checkout_session_created'),
            'session_id' => $session->id,
            'checkout_url' => $session->url,
        ]);
    }

    public function closeOldCheckouts(Booking $booking, string $idempotencyKey): void
    {
        $oldPayments = $booking->payments()
            ->whereIn('status', [PaymentStatus::PENDING, PaymentStatus::FAILED])
            ->whereNull('points_released_at') // still active
            ->where('idempotency_key', '!=', $idempotencyKey) // a retry isn't "old"
            ->get();

        foreach ($oldPayments as $old) {
            if ($old->stripe_session_id) {
                abort_unless(
                    $this->stripeService->closeCheckoutSession($old->stripe_session_id),
                    409,
                    __('messages.payment_in_progress')
                );
            } else {
                // very new and no page yet: another request is still creating it
                abort_if($old->created_at->gt(now()->subMinute()), 409, __('messages.payment_in_progress'));
            }

            $old->update(['status' => PaymentStatus::FAILED, 'points_released_at' => now()]);
        }
    }

    public function createStripeCustomer(
        User $user
    ): void {
        $this->stripeService->createCustomer($user);
    }

    public function convertToBaseCurrency(
    float $amount,
    User $user
    ): float {
        $currency = strtoupper(
            $user->currency ?? config('app.currency', 'USD')
        );

        $baseCurrency = strtoupper(config('app.currency', 'USD'));

        return app(CurrencyService::class)->convertToBaseUsingDisplayRate(
            $amount,
            $currency,
            $baseCurrency
        );
    }

}

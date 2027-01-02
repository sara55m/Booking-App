<?php

namespace App\Services;

use App\Enums\BookingPaymentStatus;
use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Events\BookingPaymentConfirmed;
use App\Events\PaymentSucceeded;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\PaymentMethod as UserPaymentMethod;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Stripe\Event;
use Stripe\Stripe;
use App\Enums\BookingCancellationReason;
use App\Models\Room;
use Carbon\Carbon;


class StripeWebhookService
{

    public function __construct(
        private RewardService $rewardService,
        private RefundService $refundService,
    ) {
    }

    public function handle(Event $event): JsonResponse
    {
        switch ($event->type) {

            case 'checkout.session.completed':
                return $this->handleCheckoutCompleted($event);

            case 'payment_intent.payment_failed':
                return $this->handlePaymentFailed($event);

            case 'checkout.session.expired':
                return $this->handleCheckoutExpired($event);

            default:
                return response()->json([
                    'message' => __('messages.webhook_handled_successfully'),
                ]);
        }
    }

    private function handleCheckoutCompleted(Event $event): JsonResponse
    {
        //set stripe api key
        Stripe::setApiKey(config('services.stripe.secret'));
        try {
            $session = $event->data->object;

            $paymentId =
                $session->metadata->payment_id ?? null;

            if (! $paymentId) {
                throw ValidationException::withMessages([
                    'message' => __('messages.payment_id_not_found_in_metadata'),
                ]);
            }

            if (! $session->payment_intent) {
                throw ValidationException::withMessages([
                    'message' => __('messages.payment_intent_not_found'),
                ]);
            }

            $paymentIntent = \Stripe\PaymentIntent::retrieve(
                $session->payment_intent
            );

            if (! $paymentIntent->payment_method) {
                throw ValidationException::withMessages([
                    'message' => __('messages.payment_method_not_found'),
                ]);
            }

            $stripePaymentMethod = \Stripe\PaymentMethod::retrieve(
                $paymentIntent->payment_method
            );

            $paymentToRefund=DB::transaction(function () use ($paymentId,$session,$stripePaymentMethod) {
                    $payment = Payment::whereKey($paymentId)
                    ->lockForUpdate()
                    ->first();

                    if (! $payment) {
                        throw ValidationException::withMessages([
                            'message' => __('messages.payment_not_found'),
                        ]);
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | Prevent duplicate webhook processing (Idempotency)
                    |--------------------------------------------------------------------------
                    */

                    if (in_array($payment->status, [PaymentStatus::PAID, PaymentStatus::REFUNDED])) {
                        return null;
                    }

                    $booking = Booking::whereKey($payment->booking_id)->lockForUpdate()->firstOrFail();

                    // lock the room, so nobody can book it while we decide
                    Room::whereKey($booking->room_id)->lockForUpdate()->firstOrFail();

                    //if the booking expired and was marked as cancelled by the mark expired as cancelled job + room is no longer available-->must refund
                    $cancelled = $booking->status === BookingStatus::CANCELLED;
                    $expiredByJob = $cancelled
                        && $booking->cancellation_reason === BookingCancellationReason::PAYMENT_EXPIRED;
                    $late = $booking->isExpired() || $expiredByJob;

                    $mustRefund = ($cancelled && ! $expiredByJob) // cancelled on purpose
                        || ($late && ! Booking::isRoomAvailable(
                            $booking->room_id,
                            Carbon::parse($booking->check_in)->toDateString(),
                            Carbon::parse($booking->check_out)->toDateString(),
                            $booking->id // ignore this booking itself
                        ));

                    if ($mustRefund) {
                        // the refund needs the payment intent
                        $payment->update(['stripe_payment_intent_id' => $session->payment_intent]);

                        return $payment;
                    }

                    //calculate earned points (100 Egp = 1 point)
                    $earnedPoints=intdiv((int)$payment->amount , config('rewards.earn_rate'));

                    $payment->update([

                        'stripe_payment_intent_id' =>
                            $session->payment_intent,

                        'transaction_id' =>
                            $session->payment_intent,

                        'paid_at' => now(),

                        'status' => PaymentStatus::PAID,

                        'earned_points'=>$earnedPoints
                    ]);

                    //Update booking payment status
                    $booking = Booking::with(['user', 'property', 'offer'])
                        ->whereKey($payment->booking_id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    //consider adding the amount paid through reward points discount
                    $totalPaid = $booking->payments()
                        ->where('status', PaymentStatus::PAID)
                        ->sum(DB::raw('amount + discount_amount'));

                    $remainingAmount =
                        $booking->total_price - $totalPaid;

                    // anything past PENDING or CANCELLED was already confirmed once
                    $wasConfirmed = ! in_array($booking->status, [
                        BookingStatus::PENDING,
                        BookingStatus::CANCELLED,
                    ]);

                    $booking->update([
                        'status' => $wasConfirmed ? $booking->status : BookingStatus::CONFIRMED,
                        'cancellation_reason' => null,
                        'expires_at' => null,
                        'payment_status' => $remainingAmount <= 0
                            ? BookingPaymentStatus::PAID
                            : BookingPaymentStatus::PARTIAL,
                    ]);

                    // Increment offer usage only once,
                    // when the booking is confirmed for the first time.
                    if (! $wasConfirmed && $booking->offer) {
                        $booking->offer->increment('used_count');
                    }

                    $isFirstPaymentMethod = ! UserPaymentMethod::where(
                        'user_id',
                        $booking->user_id
                    )->exists();

                    UserPaymentMethod::firstOrCreate(
                        [
                            'user_id' => $booking->user_id,
                            'fingerprint' => $stripePaymentMethod->card->fingerprint,
                        ],
                        [
                            'stripe_payment_method_id' => $stripePaymentMethod->id,
                            'brand' => $stripePaymentMethod->card->brand,
                            'last_four' => $stripePaymentMethod->card->last4,
                            'exp_month' => $stripePaymentMethod->card->exp_month,
                            'exp_year' => $stripePaymentMethod->card->exp_year,
                            'is_default' => $isFirstPaymentMethod,
                        ]
                    );

                    // Process rewards
                    $this->rewardService->process(
                        $booking->user,
                        $booking,
                        $payment
                    );

                    //fire payment completed event to generate the invoice
                    event(new PaymentSucceeded($booking,$payment));

                    if(! $wasConfirmed && $booking->status === BookingStatus::CONFIRMED){
                        //fire booking confirmation event if it is the first payment
                        event(new BookingPaymentConfirmed($booking,$payment));
                    }
                    return null; // nothing to refund
            });

            // refund a late payment
            if ($paymentToRefund) {
                $this->refundService->refund(
                    $paymentToRefund,
                    (float) $paymentToRefund->amount
                );
            }

            return response()->json([
                'message' => __('messages.webhook_handled_successfully'),
            ]);

        } catch (\Throwable $e) {

            Log::error('Stripe checkout.session.completed webhook failed', [
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'message' => __('messages.something_went_wrong'),
            ], 500);
        }
    }

    private function handlePaymentFailed(Event $event): JsonResponse
    {
        try {

            DB::transaction(function () use ($event) {

                $paymentIntent = $event->data->object;

                $paymentId = $paymentIntent->metadata->payment_id ?? null;

                if(! $paymentId){
                    return;
                }

                $payment = Payment::whereKey($paymentId)
                ->lockForUpdate()
                ->first();

                if (! $payment) {
                    return;
                }

                if ($payment->status === PaymentStatus::FAILED) {
                    return;
                }

                if ($payment->status === PaymentStatus::PAID) {
                    return;
                }

                if ($payment->status === PaymentStatus::REFUNDED) {
                    return;
                }

                $payment->update([
                    'status' => PaymentStatus::FAILED,
                ]);
            });

            return response()->json([
                'message' => __('messages.webhook_handled_successfully'),
            ]);

        } catch (\Throwable $e) {

            Log::error('Stripe payment_intent.payment_failed webhook failed', [
                'payment_intent_id' => $event->data->object->id ?? null,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'message' => __('messages.something_went_wrong'),
            ], 500);
        }
    }

    private function handleCheckoutExpired(Event $event): JsonResponse
    {
        $paymentId = $event->data->object->metadata->payment_id ?? null;

        if ($paymentId) {
            Payment::whereKey($paymentId)
                ->whereIn('status', [PaymentStatus::PENDING, PaymentStatus::FAILED]) // never a paid one
                ->update([
                    'status' => PaymentStatus::FAILED,
                    'points_released_at' => now(), // points are free again
                ]);
        }

        return response()->json(['message' => __('messages.webhook_handled_successfully')]);
    }
}

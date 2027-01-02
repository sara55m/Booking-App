<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Booking;
use App\Services\StripeWebhookService;
use Illuminate\Support\Facades\Log;
use Stripe\Webhook;
use Stripe\Exception\SignatureVerificationException;
use App\Services\CheckoutService;
use App\Events\BookingPaymentFailed;
use Illuminate\Http\JsonResponse;
use App\Enums\PaymentStatus;
use App\Http\Requests\Bookings\CheckoutRequest;
use App\Services\CurrencyService;

class PaymentController extends Controller
{
    public function checkout(
        CheckoutRequest $request,
        Booking $booking,
        CheckoutService $checkoutService
    ) {
        //check the request user is the booking owner
        abort_unless($booking->user_id === $request->user()->id, 403, __('messages.unauthorized_action'));

        $validated=$request->validated();

        $idempotencyKey = $request->header('Idempotency-Key');

        if (!$idempotencyKey) {
            return response()->json([
                'message' => __('messages.idempotency_key_required'),
            ], 400);
        }

        $user = $booking->user;

        $isFirstPayment = ! $booking->payments()
            ->where('status', PaymentStatus::PAID)
            ->exists();

        $paymentCurrency = strtoupper($user->currency);
        $baseCurrency = strtoupper(config('app.currency', 'USD'));

        $minimumPaymentAmount = app(CurrencyService::class)->convert(
            $booking->getMinimumPaymentAmount(), // base currency
            $baseCurrency,
            $paymentCurrency,
        );

        if ($isFirstPayment && (float) $validated['amount'] < $minimumPaymentAmount) {
            return response()->json([
                'message' => __('messages.minimum_payment_error', [
                    'amount' => number_format($minimumPaymentAmount, 2),
                    'currency' => $paymentCurrency,
                ]),
            ], 422);
        }

        $requestedDisplayAmountCents = (int) round(
            (float) $validated['amount'] * 100
        );

        $requestedCurrency = strtoupper(
            $user->currency ?? config('app.currency', 'USD')
        );

        //convert currency from the user preferred currency to the base app currency
        $requestedAmount = $checkoutService->convertToBaseCurrency(
            (float) $validated['amount'],
            $user
        );

        //convert requested amount to cents to avoid calculations inaccuracy
        $requestedAmountCents=(int) round($requestedAmount*100);

        $redeemPoints = (int) ($validated['redeem_points'] ?? 0);

        //validate checkout
        $remainingAmountCents = $checkoutService->validateCheckout(
            $booking,
            $user,
            $requestedAmountCents,
            $redeemPoints
        );

        //calculate amounts
        [
            'discountCents' => $discountCents,
            'amountToChargeCents' => $amountToChargeCents,
            'remainingAfterPaymentCents' => $remainingAfterPaymentCents,
            'redeemedPoints' => $redeemPoints,
                ] = $checkoutService->calculateAmounts(
            $requestedAmountCents,
            $redeemPoints,
            $remainingAmountCents
        );

        //if booking due date is today or has passed ,then require full payment at checkout
        if ($booking->isBalanceOverdue() && $remainingAfterPaymentCents > 0) {
            return response()->json([
                'message' => __('messages.full_payment_required_for_overdue_booking'),
            ], 422);
        }

        try {
            $checkoutService->closeOldCheckouts($booking, $idempotencyKey);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            throw $e; // keep the 409
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => __('messages.payment_in_progress')], 409);
        }

        // Creates customer only if needed.
        // Any Stripe exception is logged inside the service.
        try {
            $checkoutService->createStripeCustomer($user);

        } catch (\Throwable $e) {

            Log::error('Stripe customer creation failed', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'message' => __('messages.something_went_wrong_in_stripe_customer_creation'),
            ], 500);
        }

        try {

            $result = $checkoutService->createPayment(
                $booking,
                $requestedDisplayAmountCents,
                $requestedCurrency,
                $amountToChargeCents,
                $remainingAfterPaymentCents,
                $redeemPoints,
                $discountCents,
                $idempotencyKey,
            );

            $payment = $result['payment'];
            $booking = $result['booking'];
            $wasConfirmed = $result['wasConfirmed'];

        } catch (\Illuminate\Validation\ValidationException | \Symfony\Component\HttpKernel\Exception\HttpException $e) {

            throw $e; //422 and 409

        } catch (\Throwable $e) {

            Log::error('Checkout payment creation failed', [
                'booking_id' => $booking->id,
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'message' => __('messages.something_went_wrong_in_checkout_payment_creation'),
            ], 500);
        }

        //if the amount to charge is zero or less, complete the payment using reward points
        if ($amountToChargeCents <= 0) {
            return $checkoutService->completeRewardPayment(
                $user,
                $booking,
                $payment,
                $wasConfirmed
            );
        }

        //otherwise create Stripe checkout session
        try {
            $amountToCharge=$amountToChargeCents / 100;

            return $checkoutService->createCheckoutSession(
                $user,
                $booking,
                $payment,
                $amountToCharge,
                $idempotencyKey
            );
        } catch (\Throwable $e) {

            Log::error('Checkout session creation failed', [
                'booking_id' => $booking->id,
                'payment_id' => $payment->id,
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);

            $payment->update([
                'status' => PaymentStatus::FAILED,
                'points_released_at' => now(),
            ]);

            $booking->load('user');
            //fire payment failed event
            event(new BookingPaymentFailed($booking, $payment));

            return response()->json([
                'message' => __('messages.something_went_wrong_in_stripe_session_creation'),
            ], 500);
        }

    }

    public function webhook(Request $request, StripeWebhookService $stripeWebhookService) : JsonResponse
    {
        $payload = $request->getContent();

        $signature = $request->server('HTTP_STRIPE_SIGNATURE');

        $webhookSecret = config('services.stripe.webhook_secret');

        /*
        |--------------------------------------------------------------------------
        | Verify Stripe webhook signature
        |--------------------------------------------------------------------------
        */

        try {

            $event = Webhook::constructEvent(
                $payload,
                $signature,
                $webhookSecret
            );

        } catch (\UnexpectedValueException $e) {

            Log::error('Stripe webhook invalid payload', [
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'message' => __('messages.invalid_payload')
            ], 400);

        } catch (SignatureVerificationException $e) {

            Log::error('Stripe webhook invalid signature', [
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'message' => __('messages.invalid_signature')
            ], 400);
        }

        //handle the event using the StripeWebhookService
        return $stripeWebhookService->handle($event);
    }
}

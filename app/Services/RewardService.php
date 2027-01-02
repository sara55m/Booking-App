<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Payment;
use App\Models\RewardPoint;
use App\Models\User;
use App\Enums\RewardPointType;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RewardService
{
    public function process(User $user, Booking $booking, Payment $payment): void
    {
        DB::transaction(function () use ($user, $booking, $payment) {

            if ($payment->redeemed_points > 0) {

                $history = RewardPoint::firstOrCreate(
                    [
                        'payment_id' => $payment->id,
                        'type' => RewardPointType::REDEEMED,
                    ],
                    [
                        'user_id' => $user->id,
                        'points' => $payment->redeemed_points,
                        'description' => "Redeemed from payment #{$payment->id} for booking #{$booking->id}",
                    ]
                );

                if ($history->wasRecentlyCreated) {
                    $user->decrement('reward_points', $payment->redeemed_points);
                }
            }

            if ($payment->earned_points > 0) {

                $history = RewardPoint::firstOrCreate(
                    [
                        'payment_id' => $payment->id,
                        'type' => RewardPointType::EARNED,
                    ],
                    [
                        'user_id' => $user->id,
                        'points' => $payment->earned_points,
                        'description' => "Earned from payment #{$payment->id} from booking #{$booking->id}",
                    ]
                );

                if ($history->wasRecentlyCreated) {
                    $user->increment('reward_points', $payment->earned_points);
                }
            }
        });
    }

    public function reverse(Payment $payment,float $refundedAmount): void
    {
        $user = $payment->booking->user;
        $booking = $payment->booking;
        DB::transaction(function () use ($payment,$user,$booking,$refundedAmount) {

            if ($payment->amount == 0) {
                // Payment was entirely made using reward points
                $returnedPoints = $payment->redeemed_points;
                $reversedPoints = $payment->earned_points;
            } else {
                $refundRatio = $refundedAmount / $payment->amount;

                $returnedPoints = (int) round(
                    $payment->redeemed_points * $refundRatio
                );

                $reversedPoints = (int) round(
                    $payment->earned_points * $refundRatio
                );
            }

            if ($returnedPoints > 0) {

                $history = RewardPoint::firstOrCreate(
                    [
                        'payment_id' => $payment->id,
                        'type' => RewardPointType::RETURNED,
                    ],
                    [
                        'user_id' => $user->id,
                        'points' => $returnedPoints,
                        'description' => 'Returned redeemed points for cancelled booking #' . $booking->id,
                    ]
                );

                if ($history->wasRecentlyCreated) {
                    $user->increment('reward_points', $returnedPoints);
                }
            }

            if ($reversedPoints > 0) {

                $history = RewardPoint::firstOrCreate(
                    [
                        'payment_id' => $payment->id,
                        'type' => RewardPointType::REVERSED,
                    ],
                    [
                        'user_id' => $user->id,
                        'points' => $reversedPoints,
                        'description' => 'Reversed earned points for cancelled booking #' . $booking->id,
                    ]
                );

                if ($history->wasRecentlyCreated) {
                    //allow negative reward points value
                    $user->decrement('reward_points', $reversedPoints);
                }
            }
        });
    }

    public function getSummary(User $user){
        $rewardPoints=$user->reward_points;

        $rate = config('rewards.redeem_rate');
        $value = config('rewards.redeem_value');

        $rewardPointsBalance=intdiv($rewardPoints,$rate) * $value;

        //redeem points must be multiple of 100 (2450/100=24*100=2400 that can be used)
        $availableRedeemPoints=intdiv($rewardPoints,$rate) * $rate;

        //the next redemption required points(2450/100=24+1=25*100=2500)
        $nextRedeemAt=(intdiv($rewardPoints,$rate )+ 1) * $rate;

        return [
            'points'=>$rewardPoints,
            'balance'=>$rewardPointsBalance,
            'rate'=>$rate,
            'value'=>$value,
            'available_redeem_points'=>$availableRedeemPoints,
            'next_redeem_at'=>$nextRedeemAt
        ];
    }


    public function calculate(User $user,float $amount,string $currency,int $redeemPoints) : array{

        // User can't redeem more than they own
        if ($redeemPoints > $user->reward_points) {
            throw ValidationException::withMessages([
                'points' => __('messages.redeem_points_exceeds_the_user_reward_points'),
            ]);
        }

        //ensure the points are multiples of 100
        $availableRedeemPoints =
            intdiv(
                $redeemPoints,
                config('rewards.redeem_rate')
            ) * config('rewards.redeem_rate');

        $baseCurrency = strtoupper(config('app.currency', 'USD'));
        $currencyService = app(CurrencyService::class);
        $currency = strtoupper($currency);
        $originalAmount = round($amount, 2);

        $amountInBaseCurrency = $currencyService->convertToBaseUsingDisplayRate(
            (float) $amount,
            $currency,
            $baseCurrency,
        );

        $redeemRate = max(1, (int) config('rewards.redeem_rate'));
        $redeemValueCents = (int) round((float) config('rewards.redeem_value') * 100);
        $amountCents = (int) round($amountInBaseCurrency * 100);

        // how many blocks are needed to cover this amount (rounded up)
        $neededBlocks = $redeemValueCents > 0
            ? intdiv($amountCents + $redeemValueCents - 1, $redeemValueCents)
            : 0;

        // use no more than the user offered, and no more than needed
        $usedBlocks = min(intdiv($redeemPoints, $redeemRate), $neededBlocks);

        $availableRedeemPoints = $usedBlocks * $redeemRate;

        // the discount can't exceed the amount
        $discountInBaseCurrency = min($amountCents, $usedBlocks * $redeemValueCents) / 100;

        $discountInUserCurrency = $discountInBaseCurrency >= $amountInBaseCurrency
        ? $originalAmount
        : min(
            $originalAmount,
            $currencyService->convert($discountInBaseCurrency, $baseCurrency, $currency),
        );

        //amount to charge > 0
        $chargeInBaseCurrency = round(max(0, $amountInBaseCurrency - $discountInBaseCurrency), 2);

        $chargeInUserCurrency = round(
            max(0, $originalAmount - $discountInUserCurrency),
            2,
        );

        //earned points
        $earnedPoints=intdiv((int)$chargeInBaseCurrency,config('rewards.earn_rate'));

        return [
            'original_amount'=>$originalAmount,
            "requested_points"=>$redeemPoints,
            'applied_points'=>$availableRedeemPoints,
            "unused_points"=>$redeemPoints-$availableRedeemPoints,
            'discount_amount'=>$discountInUserCurrency,
            'amount_to_charge'=>$chargeInUserCurrency,
            'earned_points'=>$earnedPoints
        ];
    }
}

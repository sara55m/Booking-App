<?php

namespace App\Services;

use App\Models\Offer;
use App\Models\Property;
use App\Enums\BookingStatus;
use App\Models\User;


class OfferService
{

    public function validateOffer($userId,Offer $offer,$propertyId,$totalPrice,?int $nights = null) : array{

        //check usage limit
        if($offer->usage_limit && $offer->used_count >= $offer->usage_limit){
            return [
                'valid' => false,
                'message' =>
                    __('messages.offer_usage_limit_reached'),
            ];
        }

        //check per user limit
        //get the number of bookings with this offer and the same user
        if($userId && $offer->per_user_limit){
            $userUsageCount = $offer->bookings()
                ->where('user_id', $userId)
                ->where(function ($query) {
                    $query->whereIn('status', [
                            BookingStatus::CONFIRMED,
                            BookingStatus::CHECKED_IN,
                            BookingStatus::CHECKED_OUT,
                            BookingStatus::COMPLETED,
                        ])
                        ->orWhere(function ($query) { // pending bookings, but not expired yet
                            $query->where('status', BookingStatus::PENDING)
                                ->where('expires_at', '>', now());
                        });
                })
                ->lockForUpdate() 
                ->count();

            if($userUsageCount >= $offer->per_user_limit){
                return [
                    'valid' => false,
                    'message' =>
                        __('messages.user_offer_limit_reached'),
                ];
            }
        }

        //check property
        if($offer->property_id && $offer->property_id!=$propertyId){
            return [
                'valid' => false,
                'message' =>
                    __('messages.offer_not_valid_for_this_property'),
            ];
        }
        //check the offer is active
        if(!$offer->is_active){
            return
            [
                'valid'=>false,
                'message'=> __('messages.offer_is_not_active'),
            ];
        }

        //check the start and end dates
        if($offer->starts_at && $offer->starts_at->isFuture()){
            return [
                'valid' => false,
                'message' => __('messages.offer_not_started_yet'),
            ];
        }

        if($offer->ends_at && $offer->ends_at->isPast()){
            return [
                'valid' => false,
                'message' => __('messages.offer_has_expired'),
            ];
        }

        //check minimum booking amount
        if($offer->minimum_booking_amount && $totalPrice < $offer->minimum_booking_amount){
            return [
                'valid' => false,
                'message' =>
                    __('messages.booking_amount_does_not_meet_offer_requirement'),
            ];
        }

        //check minimum nights only if dates is provided
        if (
            $nights !== null &&
            $offer->minimum_nights &&
            $nights < $offer->minimum_nights
        ) {
            return [
                'valid' => false,
                'message' => __('messages.minimum_nights_not_met'),
            ];
        }

        //when offer is valid
        return [
            'valid' => true,
            'message' => __('messages.offer_is_valid'),
        ];
    }

    public function calculateDiscount(Offer $offer,$originalPrice) :float{
        //check offer discount type
        if($offer->discount_type === "percentage")
        {
            return $originalPrice*$offer->discount_value/100;
        }

        if($offer->discount_type === "fixed")
        {
            return min($originalPrice,$offer->discount_value);
        }

        return 0;
    }

    public function calculatePrice(Property $property,?int $nights=null, ?int $userId = null) : array{

        $pricePerNight = $property->room_types_min_base_price;

        $user = $userId && $userId !== auth()->id()
        ? User::findOrFail($userId)
        : auth()->user();

        $currency = $user->currency ?? config('app.currency', 'USD');

        // No dates selected yet.
        // Return the per-night price without applying the discount.
        if ($nights === null) {
            $offer = $property->offers
            ->where('is_active', true)
            ->first();

            return [
                'original_price' => app(CurrencyService::class)->convert((float)$pricePerNight, config('app.currency', 'USD'), $currency),
                'final_price' => app(CurrencyService::class)->convert((float)$pricePerNight, config('app.currency', 'USD'), $currency),
                'discount' => 0,
                'currency' => strtoupper($currency),
                'offer' => $offer,
                'offer_applicable' => false,
            ];
        }

        $originalPrice = $pricePerNight * $nights;

        //find the best applicable property-specific offer.
        $offer = $this->findBestPropertyOffer(
            propertyId: $property->id,
            originalPrice: $originalPrice,
            nights: $nights
        );

        //no applicable offer
        if(!$offer){
            return [
                'original_price' => app(CurrencyService::class)->convert($originalPrice, config('app.currency', 'USD'), $currency),
                'final_price' => app(CurrencyService::class)->convert($originalPrice, config('app.currency', 'USD'), $currency),
                'currency' => strtoupper($currency),
                'discount' => 0,
                'offer' => null,
                'offer_applicable' => false,
            ];
        }

        $discount = $this->calculateDiscount($offer,$originalPrice);
        $finalPrice = max(0, $originalPrice - $discount);

        return [
            'original_price' => app(CurrencyService::class)->convert($originalPrice, config('app.currency', 'USD'), $currency),
            'final_price' => app(CurrencyService::class)->convert($finalPrice, config('app.currency', 'USD'), $currency),
            'currency' => strtoupper($currency),
            'discount' => app(CurrencyService::class)->convert($discount, config('app.currency', 'USD'), $currency),
            'offer' => $offer,
            'offer_applicable' => true,
        ];

    }

    public function findBestPropertyOffer(
    int $propertyId,
    float $originalPrice,
    int $nights
    ): ?Offer {

        $offers = Offer::where('property_id', $propertyId)
            ->active($nights)
            ->lockForUpdate()
            ->get();

        return $offers
            ->filter(function (Offer $offer) use (
                $propertyId,
                $originalPrice,
                $nights
            ) {
                $validation = $this->validateOffer(
                    userId: auth()->id(),
                    offer: $offer,
                    propertyId: $propertyId,
                    totalPrice: $originalPrice,
                    nights: $nights
                );

                return $validation['valid'];
            })
            ->sortByDesc(function (Offer $offer) use ($originalPrice) {
                return $this->calculateDiscount(
                    $offer,
                    $originalPrice
                );
            })
            ->first();
    }

}

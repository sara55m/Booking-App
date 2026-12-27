<?php

namespace Tests\Feature\Offers;

use App\Models\Offer;
use App\Services\OfferService;
use Tests\TestCase;

class OfferServiceTest extends TestCase
{
    private function offer(array $data = []): Offer // helper: build a valid offer
    {
        return (new Offer)->forceFill(array_merge([
            'is_active' => true,
            'discount_type' => 'percentage',
            'discount_value' => 10,
        ], $data));
    }

    private function isValid(Offer $offer): bool // helper: does the offer pass?
    {
        $result = app(OfferService::class)->validateOffer(
            null, // no user, so the per-user limit is skipped
            $offer, // the offer to check
            1, // property ID
            500, // total price
            3 // number of nights
        );

        return $result['valid']; // true or false
    }

    public function test_good_offer_is_valid(): void
    {
        $this->assertTrue($this->isValid($this->offer())); // a normal offer passes
    }

    public function test_offers_that_break_a_rule_are_rejected(): void
    {
        $rules = [
            ['is_active' => false],
            ['starts_at' => now()->addDay()],
            ['ends_at' => now()->subDay()],
            ['property_id' => 2], // belongs to another property
            ['usage_limit' => 5, 'used_count' => 5],
            ['minimum_booking_amount' => 600],
            ['minimum_nights' => 4],
        ];

        foreach ($rules as $rule) { // try them one by one
            $this->assertFalse(
                $this->isValid($this->offer($rule)), // must be rejected
                json_encode($rule) // shows which rule failed
            );
        }
    }

    public function test_percentage_discount_is_calculated(): void
    {
        $discount = app(OfferService::class)->calculateDiscount($this->offer(), 500); // 10% of 500

        $this->assertEquals(50, $discount); // expect 50
    }

    public function test_fixed_discount_cannot_exceed_price(): void
    {
        $offer = $this->offer(['discount_type' => 'fixed', 'discount_value' => 900]);

        $discount = app(OfferService::class)->calculateDiscount($offer, 500); 

        $this->assertEquals(500, $discount); // limited to the price
    }
}

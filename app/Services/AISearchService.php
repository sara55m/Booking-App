<?php

namespace App\Services;

use App\Models\Amenity;
use App\Models\PropertyType;
use App\Models\Country;
use RuntimeException;
use App\Models\City;
use App\Services\GroqService;
use Illuminate\Support\Facades\Validator;

class AISearchService
{

    public function __construct(
        protected GroqService $groq
    ) {
    }

    public function extractFilters(string $query): array
    {
        $countries = Country::orderBy('name')
        ->get(['name', 'iso_code'])
        ->map(fn ($country) => [
            'name' => $country->name,
            'iso_code' => $country->iso_code,
        ])
        ->values();

        $cities = City::orderBy('name')
            ->get(['name', 'slug'])
            ->map(fn ($city) => [
                'name' => $city->name,
                'slug' => $city->slug,
            ])
            ->values();

        $types = PropertyType::orderBy('name')
            ->get(['name', 'slug'])
            ->map(fn ($type) => [
                'name' => $type->name,
                'slug' => $type->slug,
            ])
            ->values();

        $amenities = Amenity::orderBy('name')
            ->pluck('name')
            ->values();

        $today = now()->toDateString();

        $prompt = "
            You are an AI assistant for a hotel booking platform.

            Your task is to extract search filters from the user's request.

            Return ONLY valid JSON.
            Do NOT include markdown.
            Do NOT include explanations.
            Do NOT wrap the JSON inside ```.

            Available countries:

            {$countries->toJson(JSON_PRETTY_PRINT)}

            Available cities:
            {$cities->toJson(JSON_PRETTY_PRINT)}

            Available property types:
            {$types->toJson(JSON_PRETTY_PRINT)}

            Available amenities:
            {$amenities->toJson(JSON_PRETTY_PRINT)}

            Rules:

            - Return the country ISO code.
            - Return city SLUGS.
            - Return property type SLUGS.
            - Amenities must match exactly one of the available amenities.
            - If the user mentions multiple amenities, return all of them.
            - Convert prices to numbers.
            - Guests must be an integer.
            - Dates must use YYYY-MM-DD.
            - If a field is not mentioned, return null.
            - Today's date is {$today}. Never return dates before it.

            Allowed sort values:
            price_asc
            price_desc
            hotel_rating
            guest_rating
            newest

            Return exactly this JSON structure:

            {
                \"country\":null,
                \"city\": null,
                \"type\": null,
                \"check_in\": null,
                \"check_out\": null,
                \"guests\": null,
                \"min_price\": null,
                \"max_price\": null,
                \"guest_rating\": null,
                \"hotel_rating\": null,
                \"amenities\": [],
                \"sort\": null
            }

            User request:

            {$query}
            ";

        $content = $this->groq->chat(
            $prompt,
            $query
        );

        $filters = json_decode($content, true);

        if (! is_array($filters)) {
            throw new RuntimeException('AI returned invalid JSON.');
        }

        return $filters;
    }

    public function validateFilters(array $filters): array // takes the AI's filters, returns the safe ones
    {
        $rules = [
            'country' => ['nullable', 'string'],
            'city' => ['nullable', 'string'],
            'type' => ['nullable', 'string'],
            'check_in' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
            'check_out' => ['nullable', 'date_format:Y-m-d', 'after:check_in'],
            'guests' => ['nullable', 'integer', 'min:1'],
            'min_price' => ['nullable', 'numeric', 'min:0'],
            'max_price' => ['nullable', 'numeric', 'min:0'],
            'guest_rating' => ['nullable', 'numeric', 'between:1,5'],
            'hotel_rating' => ['nullable', 'numeric', 'between:1,5'],
            'amenities' => ['nullable', 'array'],
            'amenities.*' => ['string'],
            'sort' => ['nullable', 'in:newest,price_asc,price_desc,hotel_rating,guest_rating'],
        ];

        $errors = Validator::make($filters, $rules) // check the filters against the rules
            ->errors() // collect what failed
            ->keys(); // only the field names, such as "guests" or "amenities.0"

        foreach ($errors as $key) { // go through each bad field
            $field = explode('.', $key)[0]; // "amenities.0" becomes "amenities"
            unset($filters[$field]); // remove that filter
        }

        if (empty($filters['check_in']) || empty($filters['check_out'])) { // is either date missing?
            unset($filters['check_in'], $filters['check_out']); // then remove both
        }

        return array_intersect_key($filters, $rules); // keep only keys that appear in $rules
    }

    public function normalizeFilters(array $filters): array
    {

        if (! empty($filters['amenities'])) {

            $amenityIds = Amenity::whereIn('name', $filters['amenities'])
            ->pluck('id')->toArray();

            $filters['amenities']=$amenityIds;
        }

        return $filters;
    }
}

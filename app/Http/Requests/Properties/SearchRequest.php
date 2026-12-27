<?php

namespace App\Http\Requests\Properties;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class SearchRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $maxPriceRules=
        [
            'nullable',
            'numeric',
            'min:0'
        ];

        if($this->filled('min_price')){
            $maxPriceRules[] = 'gte:min_price';
        }

        return [
            'search' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string'],
            'country' => ['nullable', 'string'],
            'type' => ['nullable', 'string'],
            'guest_rating' => ['nullable', 'numeric', 'between:1,5'],

            'hotel_rating' => ['nullable', 'numeric', 'between:1,5'],

            'min_price' => ['nullable', 'numeric', 'min:0'],

            'max_price' => $maxPriceRules,
            'sort' => [
            'nullable',
            'in:newest,price_asc,price_desc,hotel_rating,guest_rating,nearest',
            ],
            'amenities' => ['nullable', 'array'],
            'amenities.*' => [
                'integer',
                'exists:amenities,id',
            ],

            'guests' => ['nullable', 'integer', 'min:1'],
            'check_in' => [
                'nullable',
                'date',
                'after_or_equal:today',
                'required_with:check_out',
            ],

            'check_out' => [
                'nullable',
                'date',
                'after:check_in',
                'required_with:check_in',
            ],
            'latitude'=>[
                'nullable',
                'numeric',
                'required_with:longitude,radius',
                'between:-90,90',
                'required_if:sort,nearest',//required to calculate distance
            ],

            'longitude'=>[
                'nullable',
                'numeric',
                'required_with:latitude,radius',
                'between:-180,180',
                'required_if:sort,nearest',//required to calculate distance
            ],
            'radius' => [
                'nullable',
                'numeric',
                'min:1',
                'max:100',
            ],
            'page' => ['nullable', 'integer'],
        ];
    }
}

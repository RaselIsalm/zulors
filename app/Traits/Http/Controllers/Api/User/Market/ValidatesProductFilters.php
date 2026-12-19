<?php

namespace App\Traits\Http\Controllers\Api\User\Market;

use Illuminate\Support\Facades\Validator;
use Illuminate\Http\Request;
use App\Models\MarketplaceLocation;
use Illuminate\Validation\ValidationException;
use App\Services\World\WorldService;

trait ValidatesProductFilters
{
	protected function getValidatedFilters(Request $request)
	{
		$filterRequest = $request->get('filter');
        $filterOptions = [];

        $validator = Validator::make(data: [
            'cursor' => data_get($filterRequest, 'cursor'),
            'query' => data_get($filterRequest, 'query'),
            'category_id' => data_get($filterRequest, 'category_id'),
            'price' => data_get($filterRequest, 'price'),
            'is_store' => data_get($filterRequest, 'is_store', false),
            'with_discount' => data_get($filterRequest, 'with_discount', false),
            'high_rating' => data_get($filterRequest, 'high_rating', false),
            'currencies' => data_get($filterRequest, 'currencies'),
            'conditions' => data_get($filterRequest, 'conditions'),
            'types' => data_get($filterRequest, 'types'),
            'division_code' => data_get($filterRequest, 'division_code'),
            'district_code' => data_get($filterRequest, 'district_code'),
            'upazila_code' => data_get($filterRequest, 'upazila_code'),
            'area' => data_get($filterRequest, 'area'),
            'country_code' => data_get($filterRequest, 'country_code'),
            'city' => data_get($filterRequest, 'city'),
        ], rules: [
            'cursor' => ['nullable', 'string', 'max:32', 'regex:/^(?:[1-9]\d*|\d+:[1-9]\d*)$/'],
            'query' => ['nullable', 'string', 'max:120'],
            'category_id' => ['nullable', 'integer', 'min:1'],
            'price.from' => ['nullable', 'numeric', 'min:1'],
            'price.to' => ['nullable', 'numeric', 'min:1'],
            'is_store' => ['nullable', 'boolean'],
            'with_discount' => ['nullable', 'boolean'],
            'high_rating' => ['nullable', 'boolean'],
            'currencies' => ['nullable', 'array'],
            'currencies.*' => ['boolean'],
            'conditions' => ['nullable', 'array'],
            'conditions.*' => ['boolean'],
            'types' => ['nullable', 'array'],
            'types.*' => ['boolean'],
            'division_code' => ['nullable', 'string', 'max:16', 'exists:marketplace_locations,code'],
            'district_code' => ['nullable', 'string', 'max:16', 'exists:marketplace_locations,code'],
            'upazila_code' => ['nullable', 'string', 'max:16', 'exists:marketplace_locations,code'],
            'area' => ['nullable', 'string', 'max:120'],
            'country_code' => ['nullable', 'string', 'size:2', 'in:'.implode(',', array_keys(app(WorldService::class)->countries()))],
            'city' => ['nullable', 'string', 'max:120'],
        ]);

        $validator->after(function ($validator) use ($filterRequest) {
            $divisionCode = data_get($filterRequest, 'division_code');
            $districtCode = data_get($filterRequest, 'district_code');
            $upazilaCode = data_get($filterRequest, 'upazila_code');
            $area = data_get($filterRequest, 'area');

            $division = $divisionCode ? MarketplaceLocation::query()->where('code', $divisionCode)->where('type', 'division')->first() : null;
            $district = $districtCode ? MarketplaceLocation::query()->where('code', $districtCode)->where('type', 'district')->first() : null;
            $upazila = $upazilaCode ? MarketplaceLocation::query()->where('code', $upazilaCode)->where('type', 'upazila')->first() : null;
            $countryCode = data_get($filterRequest, 'country_code') ?: (($divisionCode || $districtCode || $upazilaCode) ? 'BD' : null);
            $city = data_get($filterRequest, 'city');

            if ($divisionCode && ! $division) $validator->errors()->add('filter.division_code', 'Choose a valid division.');
            if ($districtCode && (! $district || ($divisionCode && $district->parent_code !== $divisionCode))) {
                $validator->errors()->add('filter.district_code', 'Choose a district within the selected division.');
            }
            if ($upazilaCode && (! $upazila || ($districtCode && $upazila->parent_code !== $districtCode))) {
                $validator->errors()->add('filter.upazila_code', 'Choose an upazila within the selected district.');
            }
            if (($divisionCode || $districtCode || $upazilaCode) && $countryCode !== 'BD') {
                $validator->errors()->add('filter.country_code', 'Choose Bangladesh for Bangladesh locations.');
            }
            if ($area && $countryCode === 'BD' && ! $districtCode) {
                $validator->errors()->add('filter.area', 'Choose a district before filtering by area.');
            }
            if ($area && $countryCode !== 'BD' && (! $countryCode || ! $city)) {
                $validator->errors()->add('filter.area', 'Choose a country and city before filtering by area.');
            }
            if ($city && ! $countryCode) {
                $validator->errors()->add('filter.city', 'Choose a country before filtering by city.');
            }
        });

        if ($validator->passes()) {
            $filterOptions = $validator->validated();
        } elseif (data_get($filterRequest, 'division_code') || data_get($filterRequest, 'district_code') || data_get($filterRequest, 'upazila_code') || data_get($filterRequest, 'area') || data_get($filterRequest, 'country_code') || data_get($filterRequest, 'city')) {
            throw new ValidationException($validator);
        }

		return $filterOptions;
	}
}

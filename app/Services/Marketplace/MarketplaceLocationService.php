<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceLocation;
use App\Models\Product;
use App\Services\World\WorldService;
use Illuminate\Support\Str;

class MarketplaceLocationService
{
    private const SEARCH_ALIASES = [
        'chittagong' => 'BD2015',
        'chattagram' => 'BD2015',
        'ctg' => 'BD2015',
        'চিটাগাং' => 'BD2015',
        'চট্টগ্রাম' => 'BD2015',
        'ঢাকা' => 'BD3026',
        'dhaka' => 'BD3026',
        'cox bazar' => 'BD2030',
        "cox's bazar" => 'BD2030',
        'coxs bazar' => 'BD2030',
        'cxb' => 'BD2030',
        'কক্সবাজার' => 'BD2030',
    ];

    private const DETECTED_LOCATION_ALIASES = [
        'division' => [
            'chittagong' => 'BD20',
            'chittagong division' => 'BD20',
            'barisal' => 'BD10',
            'barisal division' => 'BD10',
        ],
        'district' => [
            'chittagong' => 'BD2015',
            'chittagong district' => 'BD2015',
            'coxs bazar' => 'BD2030',
            'cox s bazar' => 'BD2030',
            'cox bazar' => 'BD2030',
        ],
    ];

    private const LOCATION_SUFFIXES = [
        'division' => 'division', 'div' => 'division',
        'district' => 'district', 'zilla' => 'district', 'zila' => 'district',
        'upazila' => 'upazila', 'upazilla' => 'upazila', 'thana' => 'upazila',
        'বিভাগ' => 'division', 'জেলা' => 'district', 'উপজেলা' => 'upazila', 'থানা' => 'upazila',
    ];

    public function options(string $type, ?string $parentCode = null): array
    {
        return MarketplaceLocation::query()
            ->where('type', $type)
            ->when($parentCode, fn ($query) => $query->where('parent_code', $parentCode))
            ->orderBy('name_en')
            ->get(['code', 'parent_code', 'name_en', 'name_bn'])
            ->map(fn (MarketplaceLocation $location) => [
                'code' => $location->code,
                'key' => $location->code,
                'parent_code' => $location->parent_code,
                'name_en' => $location->name_en,
                'name_bn' => $location->name_bn,
                'label' => app()->getLocale() === 'bn' ? $location->name_bn : $location->name_en,
                'value' => app()->getLocale() === 'bn' ? $location->name_bn : $location->name_en,
            ])->all();
    }

    public function countryOptions(): array
    {
        return collect(app(WorldService::class)->countries())
            ->map(fn ($name, $code) => [
                'code' => $code,
                'key' => $code,
                'label' => $name,
                'value' => $name,
            ])->values()->all();
    }

    public function findCode(string $type, ?string $name, ?string $parentCode = null): ?string
    {
        $normalized = self::normalize($name);

        if (! $normalized) {
            return null;
        }

        $normalized = preg_replace('/\\s+(division|district|zilla|zila|upazila|upazilla|thana)$/u', '', $normalized) ?: $normalized;
        $aliasCode = self::DETECTED_LOCATION_ALIASES[$type][$normalized] ?? null;

        if ($aliasCode) {
            $alias = MarketplaceLocation::query()
                ->whereKey($aliasCode)
                ->where('type', $type)
                ->when($parentCode, fn ($query) => $query->where('parent_code', $parentCode))
                ->first();

            if ($alias) {
                return $alias->code;
            }
        }

        return MarketplaceLocation::query()
            ->where('type', $type)
            ->when($parentCode, fn ($query) => $query->where('parent_code', $parentCode))
            ->where(function ($query) use ($normalized, $name) {
                $query->whereRaw('LOWER(name_en) = ?', [$normalized])
                    ->orWhere('name_bn', trim((string) $name));
            })
            ->value('code');
    }

    public function suggestions(string $districtCode, ?string $upazilaCode, string $query): array
    {
        $normalized = self::normalize($query);

        if (mb_strlen($normalized) < 2) {
            return [];
        }

        return Product::listable()
            ->where('district_code', $districtCode)
            ->when($upazilaCode, fn ($products) => $products->where('upazila_code', $upazilaCode))
            ->whereNotNull('area_normalized')
            ->where('area_normalized', 'like', $normalized . '%')
            ->selectRaw('MIN(area) as area, area_normalized')
            ->groupBy('area_normalized')
            ->orderBy('area_normalized')
            ->limit(10)
            ->get()
            ->map(fn (Product $product) => ['label' => $product->area, 'value' => $product->area])
            ->all();
    }

    public function parseProductQuery(string $query): array
    {
        $tokens = preg_split('/\s+/u', self::normalize($query) ?? '') ?: [];
        $locationCodes = [];
        $countryCode = null;
        $remaining = [];
        $locationConflict = false;

        $countryNames = collect(app(WorldService::class)->countries());
        $countries = $countryNames->mapWithKeys(fn ($name, $code) => [self::normalize($name) => $code]);
        $phrase = implode(' ', $tokens);

        foreach ($countryNames->sortByDesc(fn ($name) => mb_strlen(self::normalize($name) ?? '')) as $code => $name) {
            $normalizedName = self::normalize($name);
            if ($normalizedName && preg_match('/(?:^|\s)'.preg_quote($normalizedName, '/').'(?:$|\s)/u', $phrase)) {
                $countryCode = $code;
                $phrase = trim(preg_replace('/(?:^|\s)'.preg_quote($normalizedName, '/').'(?:$|\s)/u', ' ', $phrase) ?? $phrase);
                break;
            }
        }
        $tokens = preg_split('/\s+/u', $phrase) ?: [];

        for ($index = 0, $count = count($tokens); $index < $count;) {
            $token = $tokens[$index];
            if ($countries->has($token) || $countryNames->has(strtoupper($token))) {
                $matchedCountry = $countries[$token] ?? strtoupper($token);
                $locationConflict = $locationConflict || ($countryCode !== null && $countryCode !== $matchedCountry);
                $countryCode = $matchedCountry;
                $index++;
                continue;
            }

            $match = null;
            $matchedLength = 0;
            for ($length = min(4, $count - $index); $length > 0; $length--) {
                $candidate = implode(' ', array_slice($tokens, $index, $length));
                $suffix = $tokens[$index + $length] ?? null;
                $requiredType = $suffix !== null ? (self::LOCATION_SUFFIXES[$suffix] ?? null) : null;
                $aliasCode = self::SEARCH_ALIASES[$candidate] ?? null;

                $candidateLocation = $aliasCode
                    ? MarketplaceLocation::query()->where('code', $aliasCode)->first()
                    : MarketplaceLocation::query()->where(function ($locations) use ($candidate) {
                        $locations->whereRaw('LOWER(name_en) = ?', [$candidate])->orWhere('name_bn', $candidate);
                    })->when($requiredType, fn ($locations) => $locations->where('type', $requiredType))
                        ->orderByRaw("CASE type WHEN 'district' THEN 0 WHEN 'upazila' THEN 1 ELSE 2 END")
                        ->first();

                if ($candidateLocation && $requiredType && $candidateLocation->type !== $requiredType) {
                    $ancestor = $candidateLocation;
                    while ($ancestor && $ancestor->type !== $requiredType) {
                        $ancestor = $ancestor->parent;
                    }
                    $candidateLocation = $ancestor;
                }

                if ($candidateLocation && (! $requiredType || $candidateLocation->type === $requiredType)) {
                    $match = $candidateLocation;
                    $matchedLength = $length + ($requiredType ? 1 : 0);
                    break;
                }
            }

            if ($match) {
                $type = $match->type;
                $locationConflict = $locationConflict || (isset($locationCodes[$type]) && $locationCodes[$type] !== $match->code);
                $locationCodes[$type] = $match->code;
                if ($countryCode !== null && $countryCode !== 'BD') $locationConflict = true;
                $countryCode = 'BD';
                $index += $matchedLength;
                continue;
            }

            if (isset(self::LOCATION_SUFFIXES[$token])) {
                $index++;
                continue;
            }

            $remaining[] = $token;
            $index++;
        }

        if (isset($locationCodes['upazila'])) {
            $upazila = MarketplaceLocation::query()->whereKey($locationCodes['upazila'])->first();
            if ($upazila?->parent_code) {
                $locationConflict = $locationConflict || (isset($locationCodes['district']) && $locationCodes['district'] !== $upazila->parent_code);
                $locationCodes['district'] = $upazila->parent_code;
            }
        }
        if (isset($locationCodes['district'])) {
            $district = MarketplaceLocation::query()->whereKey($locationCodes['district'])->first();
            if ($district?->parent_code) {
                $locationConflict = $locationConflict || (isset($locationCodes['division']) && $locationCodes['division'] !== $district->parent_code);
                $locationCodes['division'] = $district->parent_code;
            }
        }

        return [
            'query' => implode(' ', $remaining),
            'location' => $locationCodes,
            'country_code' => $countryCode,
            'location_conflict' => $locationConflict,
        ];
    }

    public static function normalize(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        return mb_strtolower(preg_replace('/\s+/u', ' ', trim($value)));
    }

    public static function displayArea(string $value): string
    {
        return Str::of($value)->replaceMatches('/\s+/u', ' ')->trim()->toString();
    }
}

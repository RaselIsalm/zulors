<?php

namespace App\Services\Ad;

use App\Models\Ad;
use App\Models\User;
use Illuminate\Http\Request;

class CampaignAudience
{
    public static function rules(string $field): array
    {
        return [
            $field => ['nullable', 'array:country,city,language,age_band,gender'],
            $field.'.country' => ['nullable', 'regex:/\A[A-Za-z]{2}\z/'],
            $field.'.city' => ['nullable', 'string', 'max:80'],
            $field.'.language' => ['nullable', 'regex:/\A[A-Za-z]{2,3}(?:-[A-Za-z]{2})?\z/'],
            $field.'.age_band' => ['nullable', 'in:18-24,25-34,35-44,45-54,55-64,65+'],
            $field.'.gender' => ['nullable', 'in:female,male'],
        ];
    }

    public function matches(Ad $ad, ?User $viewer, string $placement, ?Request $request = null, bool $relevance = false): bool
    {
        $filters = $ad->campaign_audience ?? [];
        foreach (['country', 'city', 'language'] as $field) {
            if (blank($filters[$field] ?? null)) continue;
            if ($field === 'country' && $request && $viewer && strcasecmp($filters[$field], 'BD') === 0
                && $relevance) {
                $country = app(BangladeshAdBudget::class)->trustedCountry($request);
                if ($country !== null) {
                    if ($country !== 'BD') return false;
                    continue;
                }
            }
            if (in_array($field, ['country', 'city'], true) && $viewer?->privacySettings?->{$field.'_privacy'}) return false;
            if (mb_strtolower(trim((string) $viewer?->{$field})) !== mb_strtolower(trim($filters[$field]))) return false;
        }

        if ($placement === 'jobs' || $ad->target_category === 'jobs'
            || (blank($filters['age_band'] ?? null) && blank($filters['gender'] ?? null))) return true;

        $interests = app(UserAdInterestService::class);
        $personalized = $relevance ? app(AdRelevanceSignals::class)->enabled($viewer) : $interests->isEnabled($viewer);
        if (! $personalized) return false;
        if (filled($filters['gender'] ?? null) && $viewer->gender !== $filters['gender']) return false;
        if (blank($filters['age_band'] ?? null)) return true;

        $age = $interests->age($viewer);
        [$min, $max] = $filters['age_band'] === '65+' ? [65, PHP_INT_MAX] : explode('-', $filters['age_band']);

        return $age >= (int) $min && $age <= (int) $max;
    }
}

<?php

namespace App\Http\Controllers\Api\User\Settings;

use App\Http\Controllers\Controller;
use App\Models\UserAdPreference;
use App\Services\Ad\UserAdInterestService;
use App\Traits\Http\Api\SupportsApiResponses;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Models\User;
use App\Services\Ad\AdRelevanceSignals;

class AdPersonalizationSettingsController extends Controller
{
    use SupportsApiResponses;

    public function show(Request $request, UserAdInterestService $interests)
    {
        $preference = $request->user()->adPreference;
        return $this->responseSuccess(['data' => [
            'personalized_ads' => (bool) $preference?->personalized_ads,
            'eligible' => $interests->age($request->user()) !== null && $interests->age($request->user()) >= 18,
            'consent_version' => config('ads.personalization.consent_version'),
        ]]);
    }

    public function update(Request $request, UserAdInterestService $interests)
    {
        $data = $request->validate(['personalized_ads' => ['required', 'boolean']]);
        $user = $request->user();
        $enabled = (bool) $data['personalized_ads']
            && $interests->age($user) !== null
            && $interests->age($user) >= 18;

        DB::transaction(function () use ($user, $enabled, $interests) {
            User::query()->lockForUpdate()->findOrFail($user->id);
            $preference = UserAdPreference::query()->firstOrNew(['user_id' => $user->id]);
            $preference->personalized_ads = $enabled;
            $preference->consented_at = $enabled ? ($preference->consented_at ?? now()) : null;
            $preference->consent_version = $enabled ? config('ads.personalization.consent_version') : null;
            $preference->save();
            if (! $enabled) $interests->forget($user);
        }, 3);

        return $this->responseSuccess(['data' => ['personalized_ads' => $enabled, 'eligible' => $interests->age($user) >= 18]]);
    }

    public function interests(Request $request, UserAdInterestService $interests)
    {
        $scores = $interests->scores($request->user());
        if (AdRelevanceSignals::collecting()) {
            $profile = app(AdRelevanceSignals::class)->profile($request->user());
            $scores = $profile['interest'];
            foreach ($profile['search'] as $topic => $score) {
                $scores[$topic] = ($scores[$topic] ?? 0) + $score;
            }
        }
        return $this->responseSuccess(['data' => collect($scores)->map(fn($score, $topic) => ['topic' => $topic, 'score' => round($score, 2)])->values()]);
    }

    public function resetInterests(Request $request, UserAdInterestService $interests)
    {
        $interests->forget($request->user());
        return $this->responseSuccess(['data' => ['reset' => true]]);
    }
}

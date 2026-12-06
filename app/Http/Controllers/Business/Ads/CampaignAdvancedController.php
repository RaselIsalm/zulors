<?php

namespace App\Http\Controllers\Business\Ads;

use App\Enums\Ad\AdApproval;
use App\Http\Controllers\Controller;
use App\Models\Ad;
use App\Services\Ad\AdDeliveryService;
use App\Services\Ad\CampaignExperiments;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class CampaignAdvancedController extends Controller
{
    public function show(int $adId, CampaignExperiments $experiments)
    {
        $ad = $this->campaign($adId);
        DB::transaction(fn () => $experiments->defaultSet(Ad::query()->lockForUpdate()->findOrFail($ad->id)), 3);
        $sets = $ad->adSets()->with('variants')->orderByDesc('is_default')->orderBy('id')->get();

        return view('business::ads.advanced', [
            'ad' => $ad, 'sets' => $sets, 'comparisons' => $experiments->comparisons($ad),
            'placements' => array_intersect(AdDeliveryService::placements(), $ad->placement_flags ?: ['sidebar']),
        ]);
    }

    public function createSet(Request $request, int $adId)
    {
        $ad = $this->campaign($adId);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'category' => ['nullable', Rule::in(array_keys(__('business/ads.form.target_categories')))],
            'placements' => ['required', 'array', 'min:1'],
            'placements.*' => ['distinct', Rule::in($ad->placement_flags ?: ['sidebar'])],
            'weight' => ['required', 'integer', 'between:1,10'],
            'starts_at' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'ends_at' => array_filter(['nullable', 'date_format:Y-m-d\TH:i', $request->filled('starts_at') ? 'after:starts_at' : null]),
        ]);
        foreach (['starts_at', 'ends_at'] as $field) {
            if (filled($data[$field] ?? null)) $data[$field] = \Illuminate\Support\Carbon::parse($data[$field], 'Asia/Dhaka')->utc();
        }
        $this->addSet($ad, $data);

        return back();
    }

    public function duplicateSet(int $adId, int $setId)
    {
        $ad = $this->campaign($adId);
        $source = $ad->adSets()->findOrFail($setId);
        $this->addSet($ad, [
            'name' => \Illuminate\Support\Str::limit($source->name, 110, '').' — Copy',
            'category' => $source->category, 'placements' => $source->placements, 'weight' => $source->weight,
            'starts_at' => $source->starts_at, 'ends_at' => $source->ends_at,
        ]);

        return back();
    }

    public function createVariant(Request $request, int $adId, int $setId)
    {
        $ad = $this->campaign($adId);
        abort_if($ad->isPostSourced() || $ad->promoted_product_id, 409);
        $data = $request->validate([
            'headline' => ['required_without:creative_asset_id', 'nullable', 'string', 'max:120'],
            'caption' => ['required_without:creative_asset_id', 'nullable', 'string', 'max:2000'],
            'creative_asset_id' => ['nullable', 'integer', 'min:1'],
        ]);
        DB::transaction(function () use ($ad, $setId, $data) {
            $ad = Ad::query()->lockForUpdate()->findOrFail($ad->id);
            $set = $ad->adSets()->lockForUpdate()->findOrFail($setId);
            abort_if($set->variants()->count() >= 10, 422, __('An ad set supports up to ten creative variants.'));
            if (isset($data['creative_asset_id'])) {
                $assetId = (int) $data['creative_asset_id'];
                $hasPlacement = collect($set->is_default ? $ad->placement_flags : $set->placements)
                    ->contains(fn ($placement) => $ad->rotatesPlacementCreative($placement)
                        && $ad->placementMedia($placement)->skip(1)->contains('id', $assetId));
                abort_unless($hasPlacement, 422, __('Choose another approved creative in this ad set.'));
                $data['headline'] = $ad->display_title;
                $data['caption'] = $ad->display_content;
            }
            $set->variants()->create($data);
        }, 3);

        return back();
    }

    public function experiment(Request $request, int $adId, int $variantId, CampaignExperiments $experiments)
    {
        $data = $request->validate(['action' => ['required', 'in:start,stop']]);
        $experiments->toggle($this->campaign($adId), $variantId, $data['action'] === 'start');

        return back();
    }

    private function campaign(int $id): Ad
    {
        abort_unless(config('ads.campaign_advanced'), 404);

        return me()->advertising()->campaigns()->excludeDraft()->where('approval', AdApproval::APPROVED)->findOrFail($id);
    }

    private function addSet(Ad $ad, array $data): void
    {
        DB::transaction(function () use ($ad, $data) {
            $campaign = Ad::query()->lockForUpdate()->findOrFail($ad->id);
            app(CampaignExperiments::class)->defaultSet($campaign);
            abort_if($campaign->adSets()->count() >= 10, 422, __('A campaign supports up to ten ad sets.'));
            $campaign->adSets()->create($data);
        }, 3);
    }
}

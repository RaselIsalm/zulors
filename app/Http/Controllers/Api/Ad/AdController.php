<?php

namespace App\Http\Controllers\Api\Ad;

use App\Enums\Ad\AdEventType;
use App\Models\Ad;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Http\Resources\Ad\AdResource;
use App\Services\Ad\TargetedAdService;
use App\Services\Ad\AdDestinationResolver;
use App\Services\Ad\AdDeliveryService;
use App\Traits\Http\Api\SupportsApiResponses;

class AdController extends Controller
{
    use SupportsApiResponses;

    public function getAd(Request $request, TargetedAdService $targetedAdService, AdDeliveryService $deliveries)
    {
        if ($request->filled('placement') && ! in_array($request->query('placement'), AdDeliveryService::placements(), true)) {
            return $this->responseSuccess(['data' => null]);
        }

        $adData = $targetedAdService->selectForRequest($request);

        // No published ads is a valid empty state for feeds.

        if(! $adData || ! $deliveries->attach($adData, $request)) {
            return $this->responseSuccess([
                'data' => null
            ]);
        }
        
        return $this->responseSuccess([
            'data' => AdResource::make($adData)
        ]);
    }

    public function viewable(string $deliveryId, Request $request, AdDeliveryService $deliveries)
    {
        $delivery = \App\Models\AdDelivery::query()->where('delivery_id', $deliveryId)->firstOrFail();
        $delivery = $deliveries->markViewable($delivery, $request);

        return $this->responseSuccess(['data' => [
            'delivery_id' => $delivery->delivery_id,
            'viewable' => (bool) $delivery->viewable_at,
            'billable' => $delivery->charged_cents > 0,
        ]]);
    }

    public function click(int $adId, Request $request, TargetedAdService $targetedAdService, AdDestinationResolver $destinationResolver, AdDeliveryService $deliveries)
    {
        $adData = Ad::published()->approved()->with(['media', 'reelsMedia', 'sourcePost.media', 'user'])->findOrFail($adId);

        abort_if($request->filled('placement') && ! in_array($request->query('placement'), AdDeliveryService::placements(), true), 404);
        $placement = in_array($request->query('placement'), \App\Services\Ad\AdDeliveryService::placements(), true)
            ? $request->query('placement')
            : 'sidebar';
        abort_unless($adData->isSourceAvailableForPlacement($placement), 404);
        abort_if(blank($destination = $destinationResolver->resolve($adData)), 404);
        if ($adData->promoted_product_id && $request->filled('delivery_id')) {
            $destination = url()->query($destination, ['ad_delivery' => $request->string('delivery_id')->toString()]);
        }
        if ($adData->objective === 'lead') {
            $deliveryId = $request->string('delivery_id')->toString();
            $delivery = \App\Models\AdDelivery::query()->where('ad_id', $adData->id)->where('delivery_id', $deliveryId)->firstOrFail();
            abort_unless(hash_equals($delivery->viewer_key, $targetedAdService->fingerprint($request, $request->user())), 404);
            $destination = url()->query($destination, ['delivery_id' => $deliveryId]);
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($targetedAdService, $adData, $request, $deliveries) {
            if ($adData->objective === 'lead' && $request->filled('delivery_id')) {
                $delivery = \App\Models\AdDelivery::query()->where('ad_id', $adData->id)
                    ->where('delivery_id', $request->string('delivery_id')->toString())->lockForUpdate()->firstOrFail();
                $event = \App\Models\AdEvent::query()->where('delivery_id', $delivery->delivery_id)
                    ->where('event_type', AdEventType::CTA_CLICK->value)->first();
                if (! $event) {
                    $deliveries->applyEvent($delivery, $request, AdEventType::CTA_CLICK->value);
                    $event = $adData->events()->create([
                        'campaign_id' => $adData->id,
                        'user_id' => $request->user()?->id,
                        'delivery_id' => $delivery->delivery_id,
                        'event_type' => AdEventType::CTA_CLICK->value,
                        'placement' => $delivery->placement,
                        'selection_lane' => $delivery->selection_lane,
                        'model_version' => $delivery->model_version,
                    ]);
                }
            } else {
                $event = $targetedAdService->recordEvent($adData, $request->merge(['event_type' => AdEventType::CTA_CLICK->value]));
            }
            if ($event->wasRecentlyCreated) $targetedAdService->recordClick($adData, $request);
        }, 3);

        return redirect()->away($destination);
    }

    public function details(int $adId, Request $request, \App\Services\Ad\AdMessenger $messenger)
    {
        $ad = $messenger->availableAd($adId);
        abort_unless($ad, 404);
        $card = $messenger->displayCard($messenger->card($ad), $request->user(), $ad);
        abort_unless($card['view_url'], 404);

        return $this->responseSuccess(['data' => [
            ...$card,
            'advertiser' => $ad->user?->name,
            'description' => html_entity_decode(strip_tags((string) $ad->display_content)),
            'video_url' => $ad->display_media_type === 'video' ? $ad->display_media_url : null,
        ]]);
    }

    public function event(int $adId, Request $request, TargetedAdService $targetedAdService)
    {
        $adData = Ad::published()->approved()->findOrFail($adId);
        $eventType = $request->input('event_type');
        abort_if($adData->objective === 'lead' && $eventType === AdEventType::LEAD->value, 422,
            'Lead campaign results must come from the consented lead form.');
        abort_if($adData->promoted_product_id && in_array($eventType, AdEventType::values(
            AdEventType::LANDING_VISIT, AdEventType::CONVERSION, AdEventType::LEAD,
        ), true), 422);
        abort_if(\App\Services\Ad\FixedViewCampaignBudget::applies($adData)
            && in_array($eventType, AdEventType::values(
                AdEventType::IMPRESSION, AdEventType::UNIQUE_IMPRESSION, AdEventType::CTA_CLICK,
                AdEventType::LANDING_VISIT, AdEventType::CONVERSION, AdEventType::LEAD,
            ), true), 422);
        $event = $targetedAdService->recordEvent($adData, $request);

        return $this->responseSuccess(['data' => ['id' => $event->id]]);
    }

    public function engagements(int $adId, Request $request)
    {
        $ad = Ad::published()->approved()->findOrFail($adId);
        $userId = $request->user()->id;

        $comments = $ad->engagements()->where('type', 'comment')->whereNull('parent_id')
            ->with(['user', 'replies.user'])->latest()->limit(50)->get();

        return $this->responseSuccess(['data' => [
            'comments' => $comments,
            'counts' => [
                'likes' => $ad->engagements()->where('type', 'like')->count(),
                'comments' => $ad->engagements()->where('type', 'comment')->count(),
                'shares' => $ad->events()->where('event_type', AdEventType::SHARE->value)->count(),
                'saves' => $ad->engagements()->where('type', 'save')->count(),
            ],
            'viewer' => [
                'liked' => $ad->engagements()->where(['user_id' => $userId, 'type' => 'like'])->exists(),
                'saved' => $ad->engagements()->where(['user_id' => $userId, 'type' => 'save'])->exists(),
            ],
        ]]);
    }

    public function engage(int $adId, Request $request, TargetedAdService $targetedAdService)
    {
        $ad = Ad::published()->approved()->findOrFail($adId);
        $data = $request->validate([
            'type' => ['required', 'in:like,save,comment,share,report'],
            'content' => ['nullable', 'string', 'max:2000'],
            'parent_id' => ['nullable', 'integer'],
            'active' => ['sometimes', 'boolean'],
        ]);

        $userId = $request->user()->id;
        $type = $data['type'];
        $engagement = null;
        $changed = true;

        if(in_array($type, ['like', 'save'], true)) {
            [$active, $changed, $engagement] = \Illuminate\Support\Facades\DB::transaction(function () use ($ad, $userId, $type, $data) {
                $current = Ad::published()->approved()->lockForUpdate()->findOrFail($ad->id);
                $identity = ['user_id' => $userId, 'type' => $type];
                $existing = $current->engagements()->where($identity)->first();
                $active = array_key_exists('active', $data) ? (bool) $data['active'] : ! $existing;
                if ($active) return [true, ! $existing, $existing ?? $current->engagements()->create($identity)];

                if ($existing) $current->engagements()->where($identity)->delete();

                return [false, (bool) $existing, null];
            }, 3);
        } elseif($type === 'comment') {
            abort_if(blank(trim((string) ($data['content'] ?? ''))), 422, 'Comment content is required.');
            $parentId = $data['parent_id'] ?? null;
            if($parentId) {
                abort_unless($ad->engagements()->where(['id' => $parentId, 'type' => 'comment'])->exists(), 422, 'Invalid comment parent.');
            }
            $engagement = $ad->engagements()->create([
                'user_id' => $userId,
                'parent_id' => $parentId,
                'type' => 'comment',
                'content' => trim($data['content']),
            ]);
            $active = true;
        } else {
            $targetedAdService->recordEvent($ad, $request->merge(['event_type' => $type]));
            $active = true;
        }

        if($active && $changed && in_array($type, ['like', 'save', 'comment'], true)) {
            $targetedAdService->recordEvent($ad, $request->merge(['event_type' => $type]));
        }

        return $this->responseSuccess(['data' => [
            'active' => $active,
            'engagement' => $engagement,
            'counts' => [
                'likes' => $ad->engagements()->where('type', 'like')->count(),
                'comments' => $ad->engagements()->where('type', 'comment')->count(),
                'saves' => $ad->engagements()->where('type', 'save')->count(),
            ],
        ]]);
    }
}

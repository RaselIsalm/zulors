<?php

namespace App\Http\Controllers\Ad;

use App\Enums\Ad\AdEventType;
use App\Http\Controllers\Controller;
use App\Models\Ad;
use App\Models\AdDelivery;
use App\Models\AdEvent;
use App\Models\AdLead;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class AdLeadController extends Controller
{
    public function form(int $adId, Request $request)
    {
        $ad = Ad::query()->published()->approved()->where('objective', 'lead')->with('user')->findOrFail($adId);
        $delivery = $this->delivery($ad, $request->string('delivery_id')->toString());
        $viewerHash = $this->viewerHash($ad, $delivery);
        $submitted = AdLead::query()->where('ad_id', $ad->id)->where('viewer_hash', $viewerHash)->exists();

        return response()->view('apps.mpa.ads.leads.form', compact('ad', 'delivery', 'submitted'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function submit(int $adId, Request $request)
    {
        if ($request->filled('website')) {
            return redirect()->route('ads.leads.form', ['adId' => $adId, 'delivery_id' => $request->input('delivery_id')])
                ->with('lead-submitted', true);
        }

        $validator = Validator::make($request->all(), [
            'delivery_id' => ['required', 'uuid'],
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:254'],
            'phone' => ['nullable', 'string', 'max:40'],
            'consent' => ['accepted'],
        ]);
        if ($validator->fails()) {
            return redirect()->route('ads.leads.form', ['adId' => $adId, 'delivery_id' => $request->input('delivery_id')])
                ->withErrors($validator)->withInput([]);
        }

        $data = $validator->validated();
        DB::transaction(function () use ($adId, $data, $request) {
            $ad = Ad::query()->published()->approved()->where('objective', 'lead')->lockForUpdate()->findOrFail($adId);
            $delivery = $this->delivery($ad, $data['delivery_id'], lock: true);
            $viewerHash = $this->viewerHash($ad, $delivery);
            $lead = AdLead::query()->firstOrCreate([
                'ad_id' => $ad->id,
                'viewer_hash' => $viewerHash,
            ], [
                'delivery_id' => $delivery->delivery_id,
                'placement' => $delivery->placement,
                'name' => trim(strip_tags($data['name'])),
                'email' => mb_strtolower(trim($data['email'])),
                'phone' => filled($data['phone'] ?? null) ? trim(strip_tags($data['phone'])) : null,
                'consented_at' => now(),
                'consent_version' => '1',
            ]);
            if (! $lead->wasRecentlyCreated) return false;

            AdEvent::query()->firstOrCreate([
                'delivery_id' => $delivery->delivery_id,
                'event_type' => AdEventType::LEAD->value,
            ], [
                'ad_id' => $ad->id,
                'campaign_id' => $ad->id,
                'user_id' => $request->user()?->id,
                'placement' => $delivery->placement,
                'device' => $request->userAgent() && preg_match('/mobile|android|iphone|ipad/i', $request->userAgent()) ? 'mobile' : 'desktop',
                'selection_lane' => $delivery->selection_lane,
                'model_version' => $delivery->model_version,
            ]);
            $delivery->forceFill(['converted_at' => now()])->save();

            return true;
        }, 3);

        return redirect()->route('ads.leads.form', ['adId' => $adId, 'delivery_id' => $data['delivery_id']])
            ->with('lead-submitted', true)
            ->header('Cache-Control', 'private, no-store');
    }

    private function delivery(Ad $ad, string $deliveryId, bool $lock = false): AdDelivery
    {
        abort_unless((bool) preg_match('/\A[0-9a-f-]{36}\z/iD', $deliveryId), 404);
        $delivery = AdDelivery::query()->where('ad_id', $ad->id)->where('delivery_id', $deliveryId)
            ->when($lock, fn ($query) => $query->lockForUpdate())->firstOrFail();
        return $delivery;
    }

    private function viewerHash(Ad $ad, AdDelivery $delivery): string
    {
        return hash_hmac('sha256', 'campaign-lead|'.$ad->id.'|'.$delivery->viewer_key, (string) config('app.key'));
    }
}

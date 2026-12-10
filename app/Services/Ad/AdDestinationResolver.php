<?php

namespace App\Services\Ad;

use App\Models\Ad;

class AdDestinationResolver
{
    public const UTM_FIELDS = ['source', 'medium', 'campaign', 'term', 'content'];

    public static function utmRules(string $field): array
    {
        return [$field => ['nullable', 'array:'.implode(',', self::UTM_FIELDS)]]
            + array_fill_keys(array_map(fn ($name) => $field.'.'.$name, self::UTM_FIELDS), ['nullable', 'string', 'max:120']);
    }

    public static function icon(?string $destination): string
    {
        return match ($destination) {
            'whatsapp' => 'whatsapp',
            'lead_form' => 'user-02',
            'phone' => 'phone',
            'message', AdMessenger::DESTINATION => 'message-circle-02',
            default => 'arrow-up-right',
        };
    }

    public function resolve(Ad $ad): ?string
    {
        if ($ad->objective === 'lead' && $ad->destination_type === 'lead_form') {
            return route('ads.leads.form', ['adId' => $ad->id]);
        }

        if ($ad->promoted_product_id) return $ad->isSourceAvailable() ? $ad->promotedProduct->url : null;

        if($ad->cta_type === 'NO_BUTTON') {
            return null;
        }

        return match($ad->destination_type) {
            AdMessenger::DESTINATION => null,
            'message' => $ad->target_url,
            'phone' => filled($ad->user?->phone) ? 'tel:' . preg_replace('/[^0-9+]/', '', $ad->user->phone) : $ad->target_url,
            'whatsapp' => $this->whatsappUrl($ad),
            'internal_post' => $ad->sourcePost?->url ?: $ad->target_url,
            'profile' => $ad->user?->profile_url ?: $ad->target_url,
            'external_url', 'product', 'offer', 'booking' => $this->withUtm($ad),
            default => $ad->target_url,
        };
    }

    private function withUtm(Ad $ad): ?string
    {
        if (! $ad->target_url || ! $ad->utm_parameters) return $ad->target_url;
        $params = [];
        foreach (self::UTM_FIELDS as $field) {
            if (filled($ad->utm_parameters[$field] ?? null)) $params['utm_'.$field] = $ad->utm_parameters[$field];
        }
        if (! $params) return $ad->target_url;
        [$target, $fragment] = array_pad(explode('#', $ad->target_url, 2), 2, null);

        return url()->query($target, $params).($fragment === null ? '' : '#'.$fragment);
    }

    private function whatsappUrl(Ad $ad): ?string
    {
        $phone = preg_replace('/[^0-9]/', '', (string) $ad->user?->phone);

        if($phone === '') {
            return $ad->target_url;
        }

        $url = 'https://wa.me/' . $phone;
        $message = trim((string) $ad->cta_message);

        return $message !== '' ? $url . '?text=' . rawurlencode($message) : $url;
    }
}

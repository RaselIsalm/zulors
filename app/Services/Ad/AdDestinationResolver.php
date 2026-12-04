<?php

namespace App\Services\Ad;

use App\Models\Ad;

class AdDestinationResolver
{
    public static function icon(?string $destination): string
    {
        return match ($destination) {
            'whatsapp' => 'whatsapp',
            'phone' => 'phone',
            'message', AdMessenger::DESTINATION => 'message-circle-02',
            default => 'arrow-up-right',
        };
    }

    public function resolve(Ad $ad): ?string
    {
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
            'external_url', 'product', 'offer', 'booking' => $ad->target_url,
            default => $ad->target_url,
        };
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

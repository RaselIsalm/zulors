<?php

namespace App\Services\Ad;

use App\Models\Ad;
use App\Models\User;
use App\Services\Relations\BlockService;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AdMessenger
{
    public const DESTINATION = 'zulors_message';

    public static function enabled(): bool
    {
        return (bool) config('ads.messenger_enabled');
    }

    public function availableAd(int $adId): ?Ad
    {
        $ad = Ad::published()->approved()->whereHas('user', fn ($user) => $user->active())->with(['user', 'media', 'sourcePost.media', 'reelsMedia'])->find($adId);

        if (! $ad || ! $ad->isSourceAvailable() || $ad->start_at?->isFuture() || $ad->end_at?->isPast()) {
            return null;
        }

        return $ad;
    }

    public function campaign(int $adId, string $placement): Ad
    {
        abort_unless(self::enabled(), 404);
        $ad = $this->availableAd($adId);
        abort_unless($ad && $ad->destination_type === self::DESTINATION && $ad->cta_type !== 'NO_BUTTON'
            && in_array($placement, $ad->placement_flags ?: ['sidebar'], true)
            && $ad->isSourceAvailableForPlacement($placement), 404, __('This ad is unavailable.'));

        return $ad;
    }

    public function card(Ad $ad): array
    {
        $text = static fn ($value, int $limit) => Str::limit(trim(strip_tags(html_entity_decode((string) $value, ENT_QUOTES, 'UTF-8'))), $limit);

        return [
            'ad_id' => $ad->id,
            'source' => $ad->isPostSourced() ? 'post' : 'ad',
            'source_post_id' => $ad->source_post_id,
            'media_id' => $ad->displayMedia()?->id,
            'title' => $text($ad->display_title, 180),
            'description' => $text($ad->display_content, 240),
            'greeting' => $ad->message_greeting,
        ];
    }

    public function displayCard(array $card, ?User $viewer = null, ?Ad $ad = null): array
    {
        $ad ??= $this->availableAd($card['ad_id']);
        $visible = $ad && (! $viewer || $ad->user_id === $viewer->id || ($ad->user && ! (new BlockService($viewer, $ad->user))->blockedAny()))
            && $ad->source_post_id === $card['source_post_id'];
        $media = $visible ? $ad->displayMedia() : null;
        $thumbnail = $media && $media->id === $card['media_id'] ? $ad->display_thumbnail_url : null;
        $displayCard = $visible ? $this->card($ad) : $card;

        return [
            'title' => $displayCard['title'],
            'description' => $displayCard['description'],
            'greeting' => $card['greeting'],
            'source' => $card['source'],
            'thumbnail_url' => $thumbnail,
            'view_url' => $visible ? ($ad->isPostSourced() ? $ad->sourcePost?->url : url("/ads/{$ad->id}/details")) : null,
        ];
    }

    public function issueContext(Ad $ad, int $viewerId, string $chatId, string $placement): string
    {
        return Crypt::encryptString(json_encode([
            'purpose' => 'ad_messenger',
            'ad_id' => $ad->id,
            'viewer_id' => $viewerId,
            'recipient_id' => $ad->user_id,
            'chat_id' => $chatId,
            'placement' => $placement,
            'expires' => now()->addMinutes(30)->timestamp,
        ], JSON_THROW_ON_ERROR));
    }

    public function readContext(string $token, int $viewerId, string $chatId): array
    {
        try {
            $context = json_decode(Crypt::decryptString($token), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            abort(403, __('Invalid ad message context.'));
        }

        abort_unless(is_array($context) && ($context['purpose'] ?? null) === 'ad_messenger'
            && $context['viewer_id'] === $viewerId && $context['chat_id'] === $chatId, 403);

        return $context;
    }

    public function attribution(int $adId, int $viewerId): \Illuminate\Database\Query\Builder
    {
        return DB::table('ad_messenger_attributions')->where(['ad_id' => $adId, 'viewer_id' => $viewerId]);
    }

    public function recordOpen(int $adId, int $viewerId, ?string $deliveryId = null): void
    {
        DB::table('ad_messenger_attributions')->insertOrIgnore([
            'ad_id' => $adId,
            'viewer_id' => $viewerId,
            'opened_at' => now(),
            'delivery_id' => $deliveryId,
        ]);
    }
}

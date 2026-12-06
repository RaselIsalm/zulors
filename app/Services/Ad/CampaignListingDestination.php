<?php

namespace App\Services\Ad;

use App\Models\JobListing;
use App\Models\Product;

class CampaignListingDestination
{
    public const PLACEMENTS = ['marketplace', 'jobs'];

    public function find(string $placement, ?string $url, int $owner): JobListing|Product|null
    {
        $target = parse_url((string) $url);
        if (! is_array($target) || ! in_array($target['scheme'] ?? '', ['https', 'http'], true)
            || strcasecmp($target['host'] ?? '', parse_url(config('app.url'), PHP_URL_HOST) ?? '') !== 0
            || isset($target['user']) || isset($target['pass'])) return null;

        $prefix = $placement === 'marketplace' ? 'marketplace/product' : 'jobs';
        if (! preg_match('~^/'.$prefix.'/([a-zA-Z0-9]+)$~D', $target['path'] ?? '', $match)
            || ! ($id = decode_id($match[1]))) return null;

        $model = $placement === 'marketplace' ? Product::class : JobListing::class;

        return $model::query()->listable()->where('user_id', $owner)->find($id);
    }
}

<?php

namespace App\Services\Ad;

use App\Models\PostTopic;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class AdInterestCatalog
{
    public const TOPICS = [
        'business' => ['Business', 'ব্যবসা', 'business bebsha byabsha small business ব্যবসায় উদ্যোগ'],
        'entrepreneurship' => ['Entrepreneurship', 'উদ্যোক্তা', 'business startups startup uddokta উদ্যোক্তা স্টার্টআপ'],
        'ecommerce' => ['E-commerce', 'ই-কমার্স', 'business online shopping ecommerce online dokan ইকমার্স অনলাইন ব্যবসা'],
        'digital marketing' => ['Digital marketing', 'ডিজিটাল মার্কেটিং', 'business digital marketing facebook marketing ডিজিটাল বিপণন'],
        'education' => ['Education', 'শিক্ষা', 'education shikkha study পড়াশোনা পড়াশোনা'],
        'technology' => ['Technology', 'প্রযুক্তি', 'technology tech projukti আইটি'],
        'fashion' => ['Fashion', 'ফ্যাশন', 'fashion poshak পোশাক'],
        'travel' => ['Travel', 'ভ্রমণ', 'travel vromon tourism পর্যটন'],
        'food' => ['Food', 'খাবার', 'food khabar cooking রান্না'],
        'sports' => ['Sports', 'খেলাধুলা', 'sports khela cricket football ক্রিকেট ফুটবল'],
        'music' => ['Music', 'সংগীত', 'music song gaan গান সঙ্গীত'],
        'photography' => ['Photography', 'ফটোগ্রাফি', 'photo photography camera ছবি'],
        'gaming' => ['Gaming', 'গেমিং', 'gaming games esports গেম'],
        'gardening' => ['Gardening', 'বাগান', 'gardening bagan plants গাছ'],
        'entertainment' => ['Entertainment', 'বিনোদন', 'entertainment binodon movies সিনেমা'],
        'social media' => ['Social media', 'সামাজিক যোগাযোগমাধ্যম', 'social network facebook instagram twitter tiktok zulors সোশ্যাল মিডিয়া'],
    ];

    public const CATEGORY_KEYS = ['business', 'education', 'fashion', 'technology', 'travel'];
    public const MAX_SELECTED = 10;
    public const SIGNAL_ALIASES = [
        'ব্যবসা' => 'business', 'bebsha' => 'business', 'byabsha' => 'business',
        'উদ্যোক্তা' => 'entrepreneurship', 'startup' => 'entrepreneurship',
        'ইকমার্স' => 'ecommerce', 'ই-কমার্স' => 'ecommerce',
        'digitalmarketing' => 'digital marketing',
        'শিক্ষা' => 'education', 'shikkha' => 'education',
        'প্রযুক্তি' => 'technology', 'tech' => 'technology', 'projukti' => 'technology',
        'ফ্যাশন' => 'fashion', 'পোশাক' => 'fashion',
        'ভ্রমণ' => 'travel', 'vromon' => 'travel',
        'খাবার' => 'food', 'khabar' => 'food',
        'খেলাধুলা' => 'sports', 'cricket' => 'sports', 'football' => 'sports',
        'গান' => 'music', 'ছবি' => 'photography', 'গেমিং' => 'gaming',
        'বাগান' => 'gardening', 'বিনোদন' => 'entertainment',
        'socialmedia' => 'social media', 'facebook' => 'social media', 'instagram' => 'social media',
        'tiktok' => 'social media', 'twitter' => 'social media', 'zulors' => 'social media',
    ];

    public static function canonical(string $topic): string
    {
        return self::SIGNAL_ALIASES[$topic] ?? $topic;
    }

    public function suggestions(): array
    {
        return Cache::remember('bd-ad-interest-catalog-v1', 3600, function () {
            $counts = PostTopic::query()
                ->whereIn('topic', [...array_keys(self::TOPICS), ...array_keys(self::SIGNAL_ALIASES)])
                ->whereHas('post', fn ($query) => $query->where('status', 'active'))
                ->groupBy('topic')->havingRaw('COUNT(DISTINCT post_id) >= 10')
                ->pluck(DB::raw('COUNT(DISTINCT post_id)'), 'topic');
            $weights = [];
            foreach ($counts as $topic => $count) {
                $key = self::canonical($topic);
                $weights[$key] = ($weights[$key] ?? 0) + $count;
            }

            return collect(self::TOPICS)->sortByDesc(fn ($labels, $key) => $weights[$key] ?? 0)->all();
        });
    }
}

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
        'web hosting' => ['Web hosting', 'ওয়েব হোস্টিং', 'web hosting website hosting cpanel ওয়েব হোস্টিং ওয়েব হোস্টিং'],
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
        'website hosting' => 'web hosting', 'cpanel hosting' => 'web hosting', 'hosting' => 'web hosting',
        'web host' => 'web hosting', 'হোস্টিং' => 'web hosting',
        'ওয়েব হোস্টিং' => 'web hosting', 'ওয়েব হোস্টিং' => 'web hosting',
        'ডিজিটাল মার্কেটিং' => 'digital marketing', 'ডিজিটাল বিপণন' => 'digital marketing',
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

    /** Return only catalog matches, with multiword phrases before single words. */
    public static function matchText(string $text): array
    {
        $text = mb_strtolower(html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8'));
        $text = preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', $text) ?? '';
        $text = ' '.trim($text).' ';
        $terms = self::SIGNAL_ALIASES;
        foreach (self::TOPICS as $key => [$english, $bangla]) {
            $terms[mb_strtolower($english)] = $key;
            $terms[mb_strtolower($bangla)] = $key;
        }
        uksort($terms, fn ($left, $right) => mb_strlen($right) <=> mb_strlen($left));
        $matched = [];
        foreach ($terms as $term => $key) {
            $term = preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', $term);
            if (str_contains($text, ' '.$term.' ')) $matched[$key] = true;
        }

        return array_keys($matched);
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

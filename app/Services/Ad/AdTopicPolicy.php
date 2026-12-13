<?php

namespace App\Services\Ad;

use App\Services\Timeline\TopicExtractionService;

class AdTopicPolicy
{
    private const BLOCKED_TOPICS = [
        'health', 'medical', 'medicine', 'mental health', 'depression', 'diabetes', 'cancer',
        'religion', 'islam', 'muslim', 'christianity', 'hinduism', 'buddhism',
        'politics', 'political', 'election', 'party', 'ethnicity', 'race', 'tribe',
        'sexuality', 'sexual orientation', 'lgbt', 'financial hardship', 'debt', 'loan', 'bankruptcy',
    ];

    public function __construct(private TopicExtractionService $topics)
    {
    }

    public function containsSensitiveTerms(string $text): bool
    {
        $terms = [...self::BLOCKED_TOPICS, 'স্বাস্থ্য', 'চিকিৎসা', 'রোগ', 'ঋণ', 'ধর্ম', 'রাজনীতি', 'নির্বাচন',
            'ক্যান্সার', 'ডায়াবেটিস', 'ওষুধ', 'হাসপাতাল', 'ডাক্তার', 'ইসলাম', 'হিন্দু', 'নামাজ', 'মসজিদ',
            'সুদ', 'দেনা', 'জাতি', 'যৌনতা', 'islamic', 'rin', 'rog', 'dhormo', 'rajniti'];
        $pattern = implode('|', array_map(fn (string $term) => preg_quote($term, '/'), $terms));
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8');
        $text = preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', $text) ?? '';

        return (bool) preg_match('/(?<![\p{L}\p{M}\p{N}])(?:'.$pattern.')(?![\p{L}\p{M}\p{N}])/iu', $text);
    }

    public function normalizeAllowed(?string $topic): ?string
    {
        if(preg_match('/^(author|language|media_type|duration_bucket|sound_signature):/i', trim((string) $topic))) {
            return null;
        }
        $normalized = $this->topics->normalizeTopic($topic);

        if(blank($normalized) || mb_strlen($normalized) > 80) {
            return null;
        }

        foreach(self::BLOCKED_TOPICS as $blocked) {
            if($normalized === $blocked || str_starts_with($normalized, $blocked . ' ')) {
                return null;
            }
        }

        return $normalized;
    }
}

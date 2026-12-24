<?php

return [
    'enabled' => (bool) env('FEED_POLICY_ENABLED', false),
    'pilot_user_ids' => array_filter(explode(',', (string) env('FEED_PILOT_USER_IDS', ''))),
    'synthetic_viewer_ids' => array_filter(explode(',', (string) env('FEED_SYNTHETIC_VIEWER_IDS', ''))),
    'seen_cooldown_hours' => 24,
    'policy_version' => 'home-reels-v4-all-public-posts',
    'seen_backfill_complete' => (bool) env('FEED_SEEN_BACKFILL_COMPLETE', false),
    'seen_once_backfill_complete' => (bool) env('FEED_SEEN_ONCE_BACKFILL_COMPLETE', false),
    'ad_selection_budget_ms' => 100,
    'ad_served_cooldown_minutes' => 30,
    // Twelve followed, five interest and three discovery slots per twenty items.
    'home_mix' => ['followed', 'interest', 'followed', 'discovery', 'followed', 'interest', 'followed', 'followed', 'interest', 'followed', 'discovery', 'followed', 'interest', 'followed', 'followed', 'discovery', 'followed', 'interest', 'followed', 'followed'],
];

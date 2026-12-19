<?php

return [
    'campaign_draft_writes_enabled' => env('ADS_CAMPAIGN_DRAFT_WRITES_ENABLED', true),
    'campaign_fixed_view_enabled' => env('ADS_CAMPAIGN_FIXED_VIEW_ENABLED', false),
    'campaign_partial_funding' => env('ADS_CAMPAIGN_PARTIAL_FUNDING', false),
    'campaign_fixed_view_builder' => env('ADS_CAMPAIGN_FIXED_VIEW_BUILDER', false),
    'campaign_topic_matching' => env('ADS_CAMPAIGN_TOPIC_MATCHING', false),
    'campaign_revisions_enabled' => env('ADS_CAMPAIGN_REVISIONS_ENABLED', true),
    'campaign_product_ads' => env('ADS_CAMPAIGN_PRODUCT_ADS', false),
    'campaign_story_ads' => env('ADS_CAMPAIGN_STORY_ADS', false),
    'campaign_ranking_v2' => env('ADS_CAMPAIGN_RANKING_V2', false),
    'campaign_ranking_shadow' => env('ADS_CAMPAIGN_RANKING_SHADOW', false),
    'campaign_ranking_v2_percent' => (int) env('ADS_CAMPAIGN_RANKING_V2_PERCENT', 10),
    'campaign_ranking_pilot_users' => array_filter(explode(',', (string) env('ADS_CAMPAIGN_RANKING_PILOT_USERS', ''))),
    'campaign_relevance_signals' => env('ADS_CAMPAIGN_RELEVANCE_SIGNALS', false),
    'campaign_relevance_mode' => env('ADS_CAMPAIGN_RELEVANCE_MODE', 'off'),
    'campaign_delivery_diagnostics' => env('ADS_CAMPAIGN_DELIVERY_DIAGNOSTICS', false),
    'campaign_advanced' => env('ADS_CAMPAIGN_ADVANCED', false),
    'campaign_media_library' => env('ADS_CAMPAIGN_MEDIA_LIBRARY', false),
    'campaign_creative_delivery' => env('ADS_CAMPAIGN_CREATIVE_DELIVERY', false),
    'campaign_budget_defaults' => [
        'total' => 10,
        'daily' => 4,
        'minimum_daily' => 4,
    ],
    'campaign_marketplace_placement' => env('ADS_CAMPAIGN_MARKETPLACE_PLACEMENT', false),
    'campaign_marketplace_detail_placement' => env('ADS_CAMPAIGN_MARKETPLACE_DETAIL_PLACEMENT', false),
    'campaign_jobs_placement' => env('ADS_CAMPAIGN_JOBS_PLACEMENT', false),
	'messenger_enabled' => env('ADS_MESSENGER_ENABLED', false),
	'name' => env('ADS_NAME', 'ZulorsAds'),
	'document_links' => [
		'advertising_guide' => 'documents/advertising-guide.pdf',
		'advertising_rules' => 'documents/advertising-rules.pdf'
	],
	'ad' => [
		'validation' => [
			'title' => [
				'min' => 12,
				'max' => 120
			],
			'content' => [
				'min' => 62,
				'max' => 2000
			],
			'cta_text' => [
				'min' => 4,
				'max' => 32
			],
			'total_budget' => [
				'min' => 1,
				'max' => env('ADS_MAX_BUDGET', 10000)
			],
			'target_url' => [
				'max' => 320,
			],
			'creative' => [
				'mimes' => join(',', [
					'jpeg',
					'png',
					'jpg',
					'webp',
					'gif'
				]),
				'mimetypes' => join(',', [
					'image/jpeg',
					'image/webp',
					'image/png',
					'image/jpg',
					'image/gif'
				]),
				'max' => '2048' // 2MB
			],
			'video' => [
				'mimes' => join(',', [
					'mp4',
					'webm',
					'mov'
				]),
				'mimetypes' => join(',', [
					'video/mp4',
					'video/webm',
					'video/quicktime'
				]),
				'max' => env('ADS_VIDEO_MAX_KB', 51200),
				'max_duration_seconds' => env('ADS_VIDEO_MAX_DURATION_SECONDS', 30)
			]
		],
		'default_preview' => 'assets/ads/default-preview.png',
		'image_width' => 800,
		'image_height' => 500
	],
	'default_approval' => env('ADS_DEFAULT_APPROVAL', true),
    'bangladesh' => [
        'builder_enabled' => env('ADS_BD_BUILDER_ENABLED', false),
        'renewal_controls_enabled' => env('ADS_BD_RENEWAL_CONTROLS_ENABLED', false),
        'renewal_enabled' => env('ADS_BD_RENEWAL_ENABLED', false),
        'delivery_enabled' => env('ADS_BD_DELIVERY_ENABLED', false),
        'trusted_country_proxies' => array_values(array_filter(array_map('trim', explode(',', env('ADS_BD_TRUSTED_COUNTRY_PROXIES', ''))))),
        'rate' => env('ADS_BD_FIXED_RATE', '0.01'),
        'min_daily' => 5,
        'max_daily' => 10000,
        'max_days' => 90,
    ],
	'price_per_view' => env('ADS_PRICE_PER_VIEW', 0.01),
	'price_per_click' => 0.05,
	'price_per_view_limits' => [
		'min' => env('ADS_MIN_PRICE_PER_VIEW', 0.01),
		'max' => env('ADS_MAX_PRICE_PER_VIEW', 1)
	],

	// Add refresh interval in minutes.
	'refresh_interval' => env('ADS_AD_REFRESH_INTERVAL', 30),

	// Add charge interval in minutes.
	'charge_interval' => env('ADS_CHARGE_INTERVAL', 10),

	'targeting' => [
		'frequency_cap' => env('ADS_FREQUENCY_CAP', 3),
		'topics_limit' => env('ADS_TARGET_TOPICS_LIMIT', 10),
		'topics_max_length' => env('ADS_TARGET_TOPICS_MAX_LENGTH', 320)
	],
	'personalization' => [
		'enabled' => env('ADS_PERSONALIZATION_ENABLED', true),
		'ranking_enabled' => env('ADS_RANKING_ENABLED', false),
		'holdout_percent' => env('ADS_RANKING_HOLDOUT_PERCENT', 10),
		'daily_viewable_cap' => env('ADS_DAILY_VIEWABLE_CAP', 2),
		'weekly_viewable_cap' => env('ADS_WEEKLY_VIEWABLE_CAP', 4),
		'no_action_cooldown_days' => env('ADS_NO_ACTION_COOLDOWN_DAYS', 7),
		'post_click_cooldown_hours' => env('ADS_POST_CLICK_COOLDOWN_HOURS', 24),
		'post_click_reminder_cap' => env('ADS_POST_CLICK_REMINDER_CAP', 2),
		'event_retention_days' => env('ADS_EVENT_RETENTION_DAYS', 90),
		'consent_version' => '2026-10-v1',
	]
];

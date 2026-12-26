<?php

return [
    'messenger_playback' => [
        'enabled' => (bool) env('MESSENGER_PLAYBACK_ENABLED', true),
        'qa_user_ids' => array_filter(explode(',', (string) env('MESSENGER_QA_USER_IDS', ''))),
    ],
	'marketplace' => [
		'enabled' => true,
	],
	'jobs' => [
		'enabled' => true,
	],
	'ads' => [
		'enabled' => false,
	],
	'wallet' => [
		'enabled' => true,
	],
	'api' => [
		'enabled' => false,
	],
	'business_accounts' => [
		'enabled' => true,
	],
	'feed_ranking_v2' => [
		'enabled' => true,
	],
	'home_feed_startup_v1' => [
		'enabled' => env('HOME_FEED_STARTUP_V1_ENABLED', false),
	],
	'reels_smooth_playback' => [
		'enabled' => env('REELS_SMOOTH_PLAYBACK_ENABLED', false),
	],
	'reels_home_handoff' => [
		'enabled' => false,
	],
	'reels_compact_feed' => [
		'enabled' => false,
	],
	'reels_ranking_v2' => [
		'enabled' => true,
	],
	'story_discovery' => [
		'enabled' => env('STORY_DISCOVERY_ENABLED', true),
	]
];

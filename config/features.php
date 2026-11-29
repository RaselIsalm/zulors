<?php

return [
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
	'reels_ranking_v2' => [
		'enabled' => true,
	],
	'story_discovery' => [
		'enabled' => env('STORY_DISCOVERY_ENABLED', true),
	]
];

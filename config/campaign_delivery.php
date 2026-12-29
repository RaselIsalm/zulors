<?php
return [
    'enabled' => (bool) env('CAMPAIGN_DELIVERY_ENABLED', false),
    'pilot_percent' => (int) env('CAMPAIGN_DELIVERY_PILOT_PERCENT', 10),
    'exploration_percent' => 10,
    'minimum_days' => 7,
    'minimum_exposures_per_arm' => 1000,
    'minimum_viewers_per_arm' => 100,
];

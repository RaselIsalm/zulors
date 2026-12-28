<?php

return [
    'lifecycle' => (bool) env('POST_ENGAGEMENT_LIFECYCLE', false),
    'mutations' => (bool) env('POST_ENGAGEMENT_MUTATIONS', false),
    'qualified_views' => (bool) env('POST_ENGAGEMENT_QUALIFIED_VIEWS', false),
    'view_shadow' => (bool) env('POST_ENGAGEMENT_VIEW_SHADOW', false),
    'insights' => (bool) env('POST_ENGAGEMENT_INSIGHTS', false),
    'sync' => (bool) env('POST_ENGAGEMENT_SYNC', false),
    'retire_ad_api' => (bool) env('POST_ENGAGEMENT_RETIRE_AD_API', false),
];

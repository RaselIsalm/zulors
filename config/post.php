<?php

return [
    'max_images_count' => 10,
    'paginate_per' => 30,
    'profile_paginate_per' => 10,
    'reels_max_duration_seconds' => (int) env('REELS_MAX_DURATION_SECONDS', 180),
    'reels_session_cache_store' => env('REELS_SESSION_CACHE_STORE', env('APP_ENV') === 'production' ? 'redis' : null),
    'validation' => [
        'content' => [
            'min' => 1,
            'max' => 8200
        ],
        'image' => [
            'mimes' => join(',', [
                'jpeg',
                'png',
                'webp',
                'jpg',
                'gif'
            ]),
            'mimetypes' => join(',', [
                'image/jpeg',
                'image/webp',
                'image/png',
                'image/jpg',
                'image/gif'
            ]),
            'max' => '128000' // 128MB
        ],
        'video' => [
            'mimes' => join(',', [
                'mp4',
                'avi',
                'mpeg',
                'mov'
            ]),
            'mimetypes' => join(',', [
                'video/mp4',
                'video/avi',
                'video/mpeg',
                'video/quicktime',
                'video/webm'
            ]),
            'max' => env('POST_VIDEO_MAX_SIZE', 8388608) // 8 GiB in KiB
        ],
        'audio' => [
            'mimes' => join(',', [
                'mp3',
                'wav',
                'webm'
            ]),
            'mimetypes' => join(',', [
                'audio/mpeg',
                'audio/wav',
                'audio/x-wav',
                'video/webm',
                'audio/webm'
            ]),
            'max' => '24576', // 24MB,
        ],
        'gif' => [
            'mimes' => 'gif',
            'mimetypes' => join(',', [
                'image/gif'
            ]), 
            'max' => '2048' // 2MB
        ],
        'document' => [
            'mimes' => join(',', [
                'pdf',
                'doc', 
                'docx', 
                'ppt', 
                'pptx', 
                'xls', 
                'xlsx'
            ]),
            'mimetypes' => join(',', [
                'application/pdf',
                'application/msword',
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'application/vnd.ms-powerpoint',
                'application/vnd.openxmlformats-officedocument.presentationml.presentation',
                'application/vnd.ms-excel',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
            ]),
            'max' => '24576', // 24MB,
        ]
    ],
    'processing' => [
        'image' => [
            'compress_rate' => (int) env('POST_IMAGE_QUALITY', 84), // Set quality of image from 1 to 100
        ],
        'thumbnail' => [
            'compress_rate' => (int) env('POST_VIDEO_THUMBNAIL_QUALITY', 84),
        ],
        'video' => [
            'crf' => (int) env('POST_VIDEO_CRF', 21),
            'preset' => env('POST_VIDEO_PRESET', 'fast'),
            'audio_bitrate' => (int) env('POST_VIDEO_AUDIO_BITRATE', 128),
            'max_width' => (int) env('POST_VIDEO_MAX_WIDTH', 1080),
            'max_height' => (int) env('POST_VIDEO_MAX_HEIGHT', 1920),
            'timeout' => (int) env('POST_VIDEO_PROCESSING_TIMEOUT', 3600),
        ]
    ],
    'link_preview' => [
        'enable' => true,
        'driver' => 'php-embed'
    ],
    'reactions' => [
        'people_list_enabled' => env('POST_REACTION_PEOPLE_ENABLED', true),
        'allow_multiple_reactions' => false,
        'staging_test_reactions_enabled' => env('STAGING_POST_TEST_REACTIONS_ENABLED', false),
    ],
    'comments' => [
        'paginate_per' => 20,
        'validation' => [
            'min' => 1,
            'max' => 2200
        ]
    ]
];

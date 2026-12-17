<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'youtube' => [
        'api_key' => env('YOUTUBE_API_KEY'),
        'channel_id' => env('YOUTUBE_CHANNEL_ID'),
        'oauth_client_id' => env('YOUTUBE_OAUTH_CLIENT_ID'),
        'oauth_client_secret' => env('YOUTUBE_OAUTH_CLIENT_SECRET'),
        'oauth_redirect_uri' => env('YOUTUBE_OAUTH_REDIRECT_URI'),
        'oauth_scope' => env('YOUTUBE_OAUTH_SCOPE', 'https://www.googleapis.com/auth/youtube.force-ssl'),
        'oauth_app_testing' => (bool) env('YOUTUBE_OAUTH_APP_TESTING', true),
    ],

    'meta' => [
        'app_id' => env('META_APP_ID'),
        'app_secret' => env('META_APP_SECRET'),
        'webhook_verify_token' => env('META_WEBHOOK_VERIFY_TOKEN'),
        'page_id' => env('META_PAGE_ID', env('INSTAGRAM_PAGE_ID')),
        'ig_user_id' => env('META_IG_USER_ID', env('INSTAGRAM_BUSINESS_ACCOUNT_ID')),
        'page_token' => env('META_PAGE_TOKEN'),
        'ig_username' => env('META_IG_USERNAME'),
        'graph_version' => env('META_GRAPH_VERSION', 'v19.0'),
        'app_mode' => env('META_APP_MODE', 'development'),
        'use_human_agent_tag' => filter_var(env('INSTAGRAM_USE_HUMAN_AGENT_TAG', true), FILTER_VALIDATE_BOOLEAN),
        'new_ticket_after_hours' => max(1, (int) env('INSTAGRAM_NEW_TICKET_AFTER_HOURS', 24)),
        'new_ticket_after_substantive_reply' => filter_var(env('INSTAGRAM_NEW_TICKET_AFTER_SUBSTANTIVE_REPLY', true), FILTER_VALIDATE_BOOLEAN),
        'facebook_new_ticket_after_hours' => max(1, (int) env('FACEBOOK_NEW_TICKET_AFTER_HOURS', env('INSTAGRAM_NEW_TICKET_AFTER_HOURS', 24))),
        'facebook_new_ticket_after_substantive_reply' => filter_var(
            env('FACEBOOK_NEW_TICKET_AFTER_SUBSTANTIVE_REPLY', env('INSTAGRAM_NEW_TICKET_AFTER_SUBSTANTIVE_REPLY', true)),
            FILTER_VALIDATE_BOOLEAN
        ),
    ],

    'social_import' => [
        'enabled' => env('SOCIAL_IMPORT_ENABLED', true),
        'default_classification' => env('SOCIAL_IMPORT_DEFAULT_CLASSIFICATION', 'pengaduan'),
        'media_lookback_days' => (int) env('SOCIAL_IMPORT_MEDIA_LOOKBACK_DAYS', 30),
        'backfill' => [
            'max_range_days' => (int) env('SOCIAL_IMPORT_MAX_RANGE_DAYS', 730),
            'default_max_comments' => (int) env('SOCIAL_IMPORT_BACKFILL_MAX_COMMENTS', 5000),
            'max_comments_limit' => (int) env('SOCIAL_IMPORT_BACKFILL_MAX_LIMIT', 20000),
            'chunk_size' => (int) env('SOCIAL_IMPORT_BACKFILL_CHUNK_SIZE', 5),
        ],
        'reply' => [
            'enabled' => env('SOCIAL_REPLY_ENABLED', true),
            'tries' => (int) env('SOCIAL_REPLY_TRIES', 4),
            'backoff' => [
                (int) env('SOCIAL_REPLY_BACKOFF_1', 10),
                (int) env('SOCIAL_REPLY_BACKOFF_2', 60),
                (int) env('SOCIAL_REPLY_BACKOFF_3', 300),
            ],
            'timeout' => (int) env('SOCIAL_REPLY_TIMEOUT', 15),
            'connect_timeout' => (int) env('SOCIAL_REPLY_CONNECT_TIMEOUT', 5),
            'job_timeout' => (int) env('SOCIAL_REPLY_JOB_TIMEOUT', 45),
            'stuck_after_minutes' => (int) env('SOCIAL_REPLY_STUCK_AFTER_MINUTES', 2),
            'notify_stuck' => (bool) env('SOCIAL_REPLY_NOTIFY_STUCK', true),
        ],
    ],

];

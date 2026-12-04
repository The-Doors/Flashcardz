<?php

return [

    'zenrows' => [
        'api_key' => env('ZENROWS_API_KEY'),
    ],

    'openwebui' => [
        'url' => env('OPENWEBUI_URL'),
        'api_key' => env('OPENWEBUI_API_KEY'),
        'model' => env('OPENWEBUI_MODEL'),
        'anthropic_workspace_id' => env('ANTHROPIC_WORKSPACE_ID'),
    ],

    'supabase' => [
        'url' => env('SUPABASE_URL'),
        'jwks_url' => env('SUPABASE_JWKS_URL'),
        'jwks_cache_store' => env('SUPABASE_JWKS_CACHE_STORE', 'file'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];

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

    'xendit' => [
        'secret_key' => env('XENDIT_SECRET_KEY'),
        'webhook_token' => env('XENDIT_WEBHOOK_TOKEN'),
        'base_url' => env('XENDIT_BASE_URL', 'https://api.xendit.co'),
    ],

    'mindee' => [
        'api_key' => env('MINDEE_API_KEY'),
        'model_id' => env('MINDEE_MODEL_ID'),
        'base_url' => env('MINDEE_BASE_URL', 'https://api-v2.mindee.net'),
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI'),
    ],

    'microsoft' => [
        'client_id' => env('MICROSOFT_CLIENT_ID'),
        'client_secret' => env('MICROSOFT_CLIENT_SECRET'),
        'tenant' => env('MICROSOFT_TENANT_ID', 'common'),
        'redirect' => env('MICROSOFT_REDIRECT_URI'),
    ],

    'saml' => [
        'idp_entity_id' => env('SAML_IDP_ENTITY_ID'),
        'sso_url' => env('SAML_SSO_URL'),
        'idp_x509_cert' => env('SAML_IDP_X509_CERT'),
        'sp_entity_id' => env('SAML_SP_ENTITY_ID'),
        'redirect' => env('SAML_ACS_URL'),
        'want_assertions_signed' => (bool) env('SAML_WANT_ASSERTIONS_SIGNED', true),
        'want_messages_signed' => (bool) env('SAML_WANT_MESSAGES_SIGNED', false),
        'email_attribute' => env('SAML_EMAIL_ATTRIBUTE'),
        'name_attribute' => env('SAML_NAME_ATTRIBUTE'),
        'allow_nameid_email_fallback' => (bool) env('SAML_ALLOW_NAMEID_EMAIL_FALLBACK', true),
    ],

];

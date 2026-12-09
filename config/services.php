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

    // Jeton partagé avec l'application Android « Relais SMS » (en-tête Authorization: Bearer …)
    'sms_relais' => [
        'token' => env('SMS_RELAIS_TOKEN'),
        // Expéditeurs proposés par défaut pour un nouveau téléphone (séparés par des virgules), ex. « OrangeMoney »
        'expediteurs' => env('SMS_RELAIS_EXPEDITEURS', ''),
    ],

    // API Orange SMS (api.orange.com) : SMS des demandes des commerciaux envoyés à la tête de pont.
    // Mêmes réglages que le projet « SMS Manager ». Sans client_id / secret / numéro, l'envoi est désactivé.
    'orange_sms' => [
        'client_id' => env('ORANGE_CLIENT_ID'),
        'client_secret' => env('ORANGE_CLIENT_SECRET'),
        'sender_number' => env('ORANGE_SENDER_NUMBER'),
        'sender_name' => env('ORANGE_SENDER_NAME', ''),
        'country_code' => env('SMS_DEFAULT_COUNTRY_CODE', '223'),
        'verify' => env('ORANGE_CA_BUNDLE'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];

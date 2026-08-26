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

    'ai_engine' => [
        'url' => env('AI_ENGINE_URL', 'http://127.0.0.1:5000'),
        'timeout' => env('AI_ENGINE_TIMEOUT', 5),

        // HMAC-SHA256 paylaşılan sırrı. Laravel ve FastAPI aynı değeri okur.
        // Boş bırakılırsa imza başlıkları hiç gönderilmez (bkz. AiEngineClient).
        'secret' => env('AI_ENGINE_SECRET', ''),

        'retry' => [
            // 3 TOPLAM deneme (1 asıl + 2 tekrar). Gerekçe: timeout 5 sn, en
            // kötü durumda 3*5 sn + ~0,6 sn geri çekilme ≈ 15,6 sn. Bu, tipik
            // 30 sn'lik php-fpm/nginx isteği bütçesinin altında kalır; 4.
            // deneme bütçeyi aşıp kullanıcıyı 502 ile karşılardı.
            'times' => env('AI_ENGINE_RETRY_TIMES', 3),

            // Üstel taban: 200ms → 400ms (+ %25'e kadar jitter). Kısa tutuldu
            // çünkü bu çağrı bir kullanıcı isteğinin İÇİNDE, senkron duruyor.
            'base_delay_ms' => env('AI_ENGINE_RETRY_BASE_DELAY_MS', 200),
        ],

        'circuit_breaker' => [
            'enabled' => env('AI_ENGINE_CB_ENABLED', true),

            // Art arda 5 BAŞARISIZ ÇAĞRI (her biri kendi içinde zaten yeniden
            // denenmiş) → toplam 15 denemeden sonra açılır. Tek bir geçici
            // hıçkırığın devreyi açmasına izin vermeyecek kadar yüksek,
            // gerçek bir kesintide worker'ları timeout'ta tutmayacak kadar düşük.
            'threshold' => env('AI_ENGINE_CB_THRESHOLD', 5),

            // 30 sn soğuma: yeniden başlayan bir uvicorn konteynerinin ayağa
            // kalkması için yeterli, toparlanmış bir motoru gereksiz yere
            // dışlamayacak kadar kısa. Süre dolunca tek bir "yarı-açık"
            // deneme geçirilir.
            'cooldown' => env('AI_ENGINE_CB_COOLDOWN', 30),
        ],
    ],

];

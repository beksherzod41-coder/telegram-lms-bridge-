<?php

/*
|--------------------------------------------------------------------------
| Telegram bot
|--------------------------------------------------------------------------
| TELEGRAM_BOT_TOKEN   — @BotFather bergan token
| TELEGRAM_BOT_USERNAME — botning nomi, @ belgisisiz (example_bot)
| TELEGRAM_MODE        — polling (SSL boʻlmasa ham ishlaydi, cron har daqiqa ishga tushiradi)
|                        yoki webhook (SSL sertifikat kerak; tezroq)
| TELEGRAM_WEBHOOK_SECRET — webhook manzilidagi maxfiy qism (kamida 24 belgi)
*/

return [
    'token' => env('TELEGRAM_BOT_TOKEN'),
    'username' => env('TELEGRAM_BOT_USERNAME', 'example_bot'),
    'mode' => env('TELEGRAM_MODE', 'polling'),
    'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET'),

    // Bot tillari: kod => tugmadagi nom
    'locales' => [
        'uz' => '🇺🇿 Oʻzbekcha',
        'kaa' => 'Qaraqalpaqsha',
        'ru' => '🇷🇺 Русский',
        'en' => '🇬🇧 English',
    ],

    // Diskdan foydalanish shu foizga yetganda super adminga ogohlantirish
    'disk_alert_percent' => 80,

    // Oʻqituvchi shubhali ishni necha kundan beri koʻrmasa, mudirga xabar
    'stale_review_days' => 3,
];

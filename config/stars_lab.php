<?php

return [
    'enabled' => env('STARS_LAB_ENABLED', false),
    'database' => env('STARS_LAB_DATABASE'),
    'username' => env('STARS_LAB_DB_USERNAME'),
    'password' => env('STARS_LAB_DB_PASSWORD'),
    'key' => env('STARS_LAB_KEY'),
    'pin' => env('STARS_LAB_PIN'),
    'chat' => (int) env('STARS_LAB_TELEGRAM_ID', 0),
    'bot_username' => env('STARS_LAB_BOT_USERNAME'),
    'token' => env('STARS_LAB_BOT_TOKEN'),
    'webhook' => env('STARS_LAB_WEBHOOK_SECRET'),
    'activation' => env('STARS_LAB_ACTIVATION_KEY'),
    'outbound' => env('STARS_LAB_OUTBOUND', false),
];

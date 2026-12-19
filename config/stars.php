<?php

return [
    'reminder_evening_time' => '21:55',
    'enabled' => env('STARS_ENABLED', false),
    'students' => env('STARS_STUDENTS_ENABLED', false),
    'outbound' => env('STARS_OUTBOUND_ENABLED', false),
    'teacher' => (int) env('STARS_TEACHER_ID', 1),
    'expected_students' => 30,
    'bot' => env('STARS_BOT_KEY', '7g'),
    'token' => env('STARS_BOT_TOKEN'),
    'webhook' => env('STARS_WEBHOOK_SECRET'),
    'activation' => env('STARS_ACTIVATION_KEY'),
];

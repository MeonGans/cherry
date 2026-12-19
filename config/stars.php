<?php

return [
    'lab' => false,
    'mirror_secret' => env('STARS_MIRROR_SECRET'),
    'mirror_student' => (int) env('STARS_MIRROR_STUDENT', 0),
    'mirror_manual' => env('STARS_MIRROR_MANUAL', false),
    'reminder_evening_time' => '21:55',
    'progress' => [
        'version' => 1,
        'subjects' => [2 => 'informatics', 3 => 'ukrainian', 4 => 'english', 5 => 'algebra', 6 => 'geometry', 7 => 'biology', 8 => 'history_ukraine', 9 => 'physical_education'],
        'earned' => [12 => 100, 13 => 150, 14 => 300, 15 => 500, 16 => 1000],
    ],
    'enabled' => env('STARS_ENABLED', false),
    'students' => env('STARS_STUDENTS_ENABLED', false),
    'outbound' => env('STARS_OUTBOUND_ENABLED', false),
    'teacher' => (int) env('STARS_TEACHER_ID', 1),
    'expected_students' => 30,
    'bot' => env('STARS_BOT_KEY', '7g'),
    'username' => env('STARS_BOT_USERNAME'),
    'token' => env('STARS_BOT_TOKEN'),
    'webhook' => env('STARS_WEBHOOK_SECRET'),
    'activation' => env('STARS_ACTIVATION_KEY'),
];

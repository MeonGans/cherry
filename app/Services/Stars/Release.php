<?php

namespace App\Services\Stars;

final class Release
{
    public const VERSION = '2.0.6';

    public const BOT = self::VERSION;

    public const ADMIN = self::VERSION;

    public const LABEL = 'Бот '.self::BOT.' · Адмінка '.self::ADMIN;
}

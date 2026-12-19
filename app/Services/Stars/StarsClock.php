<?php

namespace App\Services\Stars;

use Carbon\CarbonImmutable;

final class StarsClock
{
    public static function now(): CarbonImmutable
    {
        $now = CarbonImmutable::now('UTC');

        return config('stars.lab') ? $now->addSeconds((int) cache('stars.lab.offset', 0)) : $now;
    }

    public static function kyiv(): string
    {
        // The PHP 8.1 build bundled with OSPanel predates the IANA rename.
        return in_array('Europe/Kyiv', timezone_identifiers_list(), true) ? 'Europe/Kyiv' : 'Europe/Kiev';
    }

    public static function parseLocal(string $value): CarbonImmutable
    {
        $instant = CarbonImmutable::parse($value, self::kyiv())->utc();
        $matches = fn ($time) => $time->setTimezone(self::kyiv())->format('Y-m-d\TH:i') === $value;
        abort_unless($matches($instant) && ! $matches($instant->addHour()) && ! $matches($instant->subHour()), 422);

        return $instant;
    }

    public static function resume(): ?CarbonImmutable
    {
        $kyiv = self::now()->setTimezone(self::kyiv());

        return $kyiv->isMonday() && $kyiv->format('H:i') < '00:15'
            ? $kyiv->startOfDay()->addMinutes(15) : null;
    }
}

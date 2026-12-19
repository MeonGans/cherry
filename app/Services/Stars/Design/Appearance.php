<?php

namespace App\Services\Stars\Design;

use App\Models\Stars\SchoolClass;
use App\Services\Stars\StarsClock;

final class Appearance
{
    public const THEMES = ['night' => 'Орбіта', 'day' => 'Світанок', 'mint' => 'Біосфера'];

    public const DEFAULTS = ['theme_key' => 'night', 'welcome_enabled' => false, 'welcome_title' => null,
        'welcome_text' => null, 'welcome_path' => null, 'starts_at' => null, 'ends_at' => null];

    public static function version(SchoolClass $class, int $offset = 0): array
    {
        $row = $class->rows('appearances')->latest('version')->skip($offset)->first();

        return $row ? (array) $row : self::DEFAULTS + ['version' => 0];
    }

    public static function current(SchoolClass $class, object $owner): array
    {
        $row = self::version($class);
        $now = StarsClock::now()->format('Y-m-d H:i:s');
        $enabled = $row['welcome_enabled'] && (! $row['starts_at'] || $row['starts_at'] <= $now)
            && (! $row['ends_at'] || $row['ends_at'] > $now);
        $replace = fn ($text) => trim(str_replace('{name}', Classmates::firstName($owner) ?? '', (string) $text));

        return [
            'theme' => isset(self::THEMES[$row['theme_key']]) ? $row['theme_key'] : 'night',
            'welcome' => $enabled ? ['title' => $replace($row['welcome_title']) ?: 'Привіт!',
                'text' => $replace($row['welcome_text']), 'asset' => Artwork::url($row['welcome_path'])] : null,
            'next' => $row['starts_at'] > $now ? $row['starts_at'].'Z' : ($enabled && $row['ends_at'] ? $row['ends_at'].'Z' : null),
        ];
    }
}

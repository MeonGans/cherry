<?php

namespace App\Services\Stars\Design;

use App\Models\Stars\SchoolClass;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class Artwork
{
    public const EFFECTS = ['none', 'stars', 'water', 'dust', 'mars', 'forest', 'neon', 'bubbles', 'aurora'];

    public static function effect(?string $key): string
    {
        return in_array($key, self::EFFECTS, true) ? $key : 'none';
    }

    public static function url(?string $path): ?string
    {
        return $path && is_file(public_path($path)) ? '/'.$path : null;
    }

    public static function write(SchoolClass $class, string $type, string $ext, string $bytes): string
    {
        $path = "assets/stars/{$class->class_id}/$type/".Str::uuid().".$ext";
        $target = public_path($path);
        File::ensureDirectoryExists(dirname($target), 0755);
        if (file_put_contents($target, $bytes, LOCK_EX) !== strlen($bytes)
            || hash_file('sha256', $target) !== hash('sha256', $bytes)) {
            throw new RuntimeException('Не вдалося зберегти і перевірити файл.');
        }

        return $path;
    }

    private static function requireValid(bool $ok, string $message): void
    {
        if (! $ok) {
            throw ValidationException::withMessages(['artwork' => $message]);
        }
    }

    public static function encode(UploadedFile $upload, string $slot): array
    {
        self::requireValid(function_exists('imagewebp') && function_exists('imagecreatefromwebp'), 'На сервері потрібен GD з WebP.');
        $wide = in_array($slot, ['background', 'welcome'], true);
        $raw = $upload->get();
        $info = @getimagesizefromstring($raw);
        $png = ($info[2] ?? 0) === IMAGETYPE_PNG;
        $webp = ($info[2] ?? 0) === IMAGETYPE_WEBP;
        self::requireValid(($png && $slot !== 'welcome') || ($wide && $webp),
            $wide ? 'Потрібен статичний WebP або PNG для фону, WebP для привітання.' : 'Потрібен PNG RGBA.');
        $max = $png && $wide ? 8 : 1;
        self::requireValid(strlen($raw) <= $max * 1048576, "Завеликий файл. Максимум $max МіБ.");
        [$w, $h] = $wide ? [1600, 800] : [512, 512];
        self::requireValid($info[0] === $w && $info[1] === $h,
            "Отримано {$info[0]} × {$info[1]}. Потрібно $w × $h.");
        self::requireValid($png ? ! str_contains($raw, 'acTL') : ! str_contains($raw, 'ANIM'),
            'Анімовані файли заборонено.');
        self::requireValid($wide || substr($raw, 24, 2) === "\x08\x06", 'Потрібен PNG RGBA, 8 біт на канал.');
        $image = @imagecreatefromstring($raw);
        self::requireValid((bool) $image, 'Не вдалося декодувати файл.');
        imagepalettetotruecolor($image);
        $ink = 0;
        $quadrants = [];
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $alpha = imagecolorat($image, $x, $y) >> 24;
                if ($wide) {
                    if ($alpha !== 0) {
                        self::requireValid(false, 'Фон має бути непрозорим.');
                    }

                    continue;
                }
                if ($alpha >= 125) {
                    continue;
                }
                $r2 = ($x - 255.5) ** 2 + ($y - 255.5) ** 2;
                if ($slot === 'frame') {
                    self::requireValid($r2 >= 190 ** 2 && min($x, $y, 511 - $x, 511 - $y) >= 12,
                        'Залиште прозорий центр радіусом 190 px і поля від 12 px.');
                    if ($r2 <= 208 ** 2) {
                        $quadrants[($x < 256 ? 1 : 0) + ($y < 256 ? 2 : 0)] = true;
                    }
                } else {
                    self::requireValid($r2 < 340 ** 2, 'Для аватара потрібні прозорі кути.');
                }
                if ($r2 <= 208 ** 2) {
                    $ink++;
                }
            }
        }
        self::requireValid($wide || ($ink > 0 && ($slot !== 'frame' || count($quadrants) === 4)),
            'Немає видимого зображення в межах маски або кільця.');
        imagesavealpha($image, true);
        ob_start();
        try {
            $ok = $wide ? imagewebp($image, null, 90) : imagepng($image, null, 9);
            $bytes = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        self::requireValid($ok && $bytes && strlen($bytes) <= 1048576 && @imagecreatefromstring($bytes),
            'Після кодування файл має бути справним і не більшим за 1 МіБ.');

        return [$wide ? 'webp' : 'png', $bytes];
    }
}

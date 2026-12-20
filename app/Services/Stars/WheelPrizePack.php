<?php

namespace App\Services\Stars;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;

final class WheelPrizePack
{
    public const VERSION = '1.0';
    public const PREFIX = 'sweets/';
    public const DATE = '2026-12-21';
    public const PUBLIC_DIR = 'assets/stars/wheel-prizes/'.self::VERSION;

    private array $items = [];
    private array $checksums = [];

    public function __construct(private ?string $directory = null)
    {
        $this->directory ??= base_path('docs/Stars_Wheel_Prizes_v'.self::VERSION);
    }

    private function read(string $path): string
    {
        $file = $this->directory.'/'.$path;
        if (! is_file($file) || is_link($file) || is_link(dirname($file)) || ! is_readable($file)) {
            throw new RuntimeException("Недоступний файл пакета $path");
        }
        $bytes = file_get_contents($file);
        if ($bytes === false || ($path !== 'SHA256SUMS' && ($this->checksums[$path] ?? null) !== hash('sha256', $bytes))) {
            throw new RuntimeException("Помилка SHA256 для $path");
        }

        return $bytes;
    }

    public function items(): array
    {
        if ($this->items) {
            return $this->items;
        }
        foreach (preg_split('/\R/', trim($this->read('SHA256SUMS'))) as $line) {
            if (! preg_match('/^([a-f0-9]{64})  (.+)$/D', $line, $parts)) {
                throw new RuntimeException('Некоректний SHA256SUMS');
            }
            $this->checksums[$parts[2]] = $parts[1];
        }
        $data = json_decode($this->read('prizes.json'), true, flags: JSON_THROW_ON_ERROR);
        if (($data['version'] ?? null) !== self::VERSION || ($data['category'] ?? null) !== 'physical'
            || ($data['class_label'] ?? null) !== '7-Г' || ($data['event_date'] ?? null) !== self::DATE
            || ($data['timezone'] ?? null) !== 'Europe/Kyiv' || ($data['total_initial_stock'] ?? null) !== 74
            || ! is_array($data['items'] ?? null) || ! array_is_list($data['items'])) {
            throw new RuntimeException('Невідповідний пакет призів');
        }
        $items = [];
        foreach ($data['items'] as $item) {
            $key = $item['key'] ?? '';
            if (! is_string($key) || ! preg_match('/^[a-z0-9_]{1,64}$/D', $key) || isset($items[$key])
                || ! is_int($item['initial_stock'] ?? null) || $item['initial_stock'] < 1) {
                throw new RuntimeException('Некоректний ключ, дублікат або запас призу');
            }
            foreach (['name', 'unit', 'short_name'] as $field) {
                if (! is_string($item[$field] ?? null) || trim($item[$field]) === '' || mb_strlen($item[$field]) > 160) {
                    throw new RuntimeException("Некоректне поле $field для $key");
                }
            }
            foreach (['image' => 'images', 'thumbnail' => 'thumbs'] as $field => $folder) {
                if (! is_string($item[$field] ?? null) || ! preg_match("~^$folder/prize_[0-9]{2}_{$key}\.webp$~D", $item[$field])) {
                    throw new RuntimeException("Некоректний шлях $field для $key");
                }
                $item[$field.'_url'] = '/'.self::PUBLIC_DIR."/$folder/$key.webp";
            }
            $items[$key] = $item;
        }
        if (count($items) !== 13 || array_sum(array_column($items, 'initial_stock')) !== 74) {
            throw new RuntimeException('Очікується 13 видів і 74 одиниці');
        }

        return $this->items = $items;
    }

    /** Only the CLI decodes WebP. Publish all 26 verified files as one immutable directory. */
    public function images(bool $publish): void
    {
        if (! function_exists('imagecreatefromwebp')) {
            throw new RuntimeException('Потрібне розширення PHP GD з WebP');
        }
        $target = public_path(self::PUBLIC_DIR);
        $existing = is_dir($target);
        $stage = $publish && ! $existing ? $target.'-'.Str::uuid() : null;
        try {
            foreach ($this->items() as $item) {
                foreach (['image' => 600, 'thumbnail' => 160] as $field => $size) {
                    $path = $item[$field];
                    $bytes = $this->read($path);
                    $info = @getimagesizefromstring($bytes);
                    if (! $info || $info[2] !== IMAGETYPE_WEBP || $info[0] !== $size || $info[1] !== $size
                        || ! @imagecreatefromstring($bytes)) {
                        throw new RuntimeException("Некоректне WebP $path");
                    }
                    $relative = substr($item[$field.'_url'], strlen(self::PUBLIC_DIR) + 1);
                    if ($existing && (! is_file($target.$relative) || hash_file('sha256', $target.$relative) !== $this->checksums[$path])) {
                        throw new RuntimeException("Конфлікт опублікованого файлу $relative");
                    }
                    if ($stage) {
                        File::ensureDirectoryExists(dirname($stage.$relative), 0755);
                        if (file_put_contents($stage.$relative, $bytes) !== strlen($bytes)
                            || hash_file('sha256', $stage.$relative) !== $this->checksums[$path]) {
                            throw new RuntimeException("Помилка запису $relative");
                        }
                    }
                }
            }
            if ($stage && ! rename($stage, $target)) {
                throw new RuntimeException('Не вдалося опублікувати пакет');
            }
        } finally {
            if ($stage && is_dir($stage)) {
                File::deleteDirectory($stage);
            }
        }
    }
}

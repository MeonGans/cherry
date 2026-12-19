<?php

namespace App\Services\Stars;

use App\Models\Stars\SchoolClass;

final class Catalog
{
    public const PRICES = ['avatar' => 20, 'frame' => 15, 'background' => 25];

    private const SETS = [
        'starter' => ['Старт', ['Панда в навушниках', 'Кіт у худі', 'Пес-мандрівник', 'Хамелеон', 'Хмарний баранець', 'Біп'], ['Срібне коло', 'Бірюзова хвиля', 'Мідна облямівка'], ['Тераса над містом', 'Берег річки', 'Горище']],
        'orbit' => ['Орбіта', ['Заєць-астронавт', 'Місяцехід', 'Зоряний кит'], ['Кільця Сатурна', 'Ілюмінатор'], ['Обсерваторія', 'Світанок на Марсі']],
        'forest' => ['Ліс духів', ['Лис-слідопит', 'Сова-картограф', 'Лісовий дух'], ['Папороть', 'Світлячки'], ['Галявина в сутінках', 'Лісове озеро']],
        'neon' => ['Неонове місто', ['Робот-кур’єр', 'Кіберкіт', 'Борсук-гонщик'], ['Еквалайзер', 'Блискавка'], ['Дах хмарочоса', 'Нічний експрес']],
        'sea' => ['Морські глибини', ['Скат-мандрівник', 'Восьминіг', 'Робот-водолаз'], ['Корали', 'Бульбашки'], ['Підводне місто', 'Затонулий корабель']],
    ];

    // Called under the class lock. Keep existing identifiers, prices and availability.
    public static function seed(SchoolClass $class): void
    {
        foreach (self::SETS as $code => $set) {
            $starter = $code === 'starter';
            $name = array_shift($set);
            $series = self::series($class, $code, $name, $starter ? 'starter' : 'permanent');
            foreach (array_combine(array_keys(self::PRICES), $set) as $slot => $names) {
                foreach ($names as $i => $title) {
                    self::item($class, $series, "$code/$slot/$i", $title, $slot, $starter ? 'starter' : 'shop', "$code-$slot-$i");
                }
            }
        }
        $event = $class->rows('wheel_events')->oldest('id')->first();
        if ($event) {
            self::wheel($class, $event->id, $event->name, true);
        }
        foreach ($class->rows('items')->where('is_active', 1)->get() as $item) {
            if (! $item->asset_path || ! is_file(public_path($item->asset_path))) {
                throw new \RuntimeException("Missing Stars asset for item $item->id");
            }
        }
    }

    public static function wheel(SchoolClass $class, int $event, string $name, bool $winter): void
    {
        $series = self::series($class, "wheel/$event", $name, 'wheel');
        foreach (['avatar' => 'Полярне ведмежа', 'frame' => 'Крижана зірка', 'background' => 'Новорічна ніч'] as $slot => $label) {
            self::item($class, $series, "wheel/$event/$slot", $winter ? "$label · Новорічна серія" : mb_substr($name, 0, 90).' · '.$slot,
                $slot, 'wheel', "winter-$slot-0");
        }
    }

    private static function series(SchoolClass $class, string $code, string $name, string $kind): int
    {
        return $class->rows('collections')->where('code', $code)->value('id') ??
            $class->rows('collections')->insertGetId($class->fields() + compact('code', 'name', 'kind'));
    }

    private static function item(SchoolClass $class, int $series, string $sku, string $name, string $slot, string $channel, string $asset): void
    {
        $query = $class->rows('items')->where('sku', $sku);
        $path = "assets/stars/$asset.svg";
        if ($row = (clone $query)->first()) {
            if (! $row->asset_path) {
                $query->update(['asset_path' => $path]);
            }

            return;
        }
        $class->rows('items')->insert($class->fields() + compact('sku', 'name', 'slot', 'channel') + [
            'collection_id' => $series, 'asset_path' => $path,
            'base_price' => match ($channel) {
                'shop' => self::PRICES[$slot],'starter' => 0,default => null
            },
        ]);
    }
}

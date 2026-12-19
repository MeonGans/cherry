<?php

namespace App\Services\Stars\Design;

use App\Models\Stars\SchoolClass;
use App\Services\Stars\StarsClock;

// All writers hold the same class lock. Keep old paths and never overwrite a file in place.
final class Bindings
{
    public static function change(SchoolClass $class, string $target, object $row, array $fields, string $source): void
    {
        $before = array_intersect_key((array) $row, $fields);
        $class->rows('design_changes')->insert($class->fields() + [
            'source' => $source, 'target' => $target, 'target_id' => $row->id,
            'previous_json' => json_encode($before, JSON_THROW_ON_ERROR),
            'next_json' => json_encode($fields, JSON_THROW_ON_ERROR),
            'updated_by' => $source === 'teacher' ? $class->teacher_user_id : null,
        ]);
        $class->rows($target)->where('id', $row->id)->update($fields + [
            'design_version' => $row->design_version + 1, 'updated_at' => StarsClock::now(),
        ]);
    }

    public static function previous(object $row, iterable $changes): ?array
    {
        foreach ($changes as $change) {
            $previous = json_decode($change->previous_json, true, flags: JSON_THROW_ON_ERROR);
            $path = $previous['asset_path'] ?? null;
            if ($path && $path !== $row->asset_path && Artwork::url($path)) {
                return ['asset_path' => $path, 'effect_key' => Artwork::effect($previous['effect_key'] ?? null)];
            }
        }

        return null;
    }

    public static function validCover(object $set, ?object $item, string $slot): bool
    {
        return $item && $item->class_id === $set->class_id && $item->collection_id === $set->id
            && $item->slot === $slot && $item->is_active && Artwork::url($item->asset_path);
    }

    public static function covers(object $set, $items): array
    {
        $cover = [];
        foreach (['background', 'avatar'] as $slot) {
            $key = 'cover_'.$slot.'_item_id';
            $item = $items->get($set->$key);
            if (! self::validCover($set, $item, $slot)) {
                $item = $items->first(fn ($i) => self::validCover($set, $i, $slot));
            }
            $cover[$slot] = $item ? '/'.$item->asset_path : null;
        }

        return $cover;
    }
}

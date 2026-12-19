<?php

namespace App\Services\Stars;

use App\Models\Stars\SchoolClass;
use Illuminate\Http\Request;

final class Profile
{
    public static function initialize(SchoolClass $class, int $id): void
    {
        if ($class->rows('profile_changes')->where('student_id', $id)->exists()) {
            return;
        }
        $action = Actions::system($class, 'profile.initial', (string) $id);
        $slots = $rows = [];
        foreach ($class->rows('items')->where(['channel' => 'starter', 'is_active' => 1])->orderBy('id')->get() as $item) {
            $slots[$item->slot] ??= $item->id;
            $rows[] = $class->fields() + ['student_id' => $id, 'action_id' => $action, 'item_id' => $item->id, 'source' => 'starter', 'acquired_at' => StarsClock::now()];
        }
        abort_unless(count($rows) === 12 && count($slots) === 3, 409);
        $class->rows('inventory')->insert($rows);
        self::snapshot($class, $id, $action, 'initial', $slots);
    }

    public static function slots(object $row): array
    {
        return ['avatar' => $row->avatar_id, 'frame' => $row->frame_id, 'background' => $row->background_id];
    }

    public static function current(SchoolClass $class, int $student): object
    {
        return $class->rows('profile_changes')->where('student_id', $student)->latest('id')->first() ?? abort(409);
    }

    public static function snapshot(SchoolClass $class, int $id, int $action, string $reason, array $slots): void
    {
        $now = StarsClock::now();
        $class->rows('profile_changes')->insert(['class_id' => $class->class_id, 'student_id' => $id, 'action_id' => $action,
            'reason' => $reason, 'avatar_id' => $slots['avatar'], 'frame_id' => $slots['frame'], 'background_id' => $slots['background'],
            'saved_at' => $now, 'created_at' => $now]);
        if ($reason === 'student') {
            Progress::refresh($class, $id, 'style');
        }
    }

    public function save(Request $request): array
    {
        $data = $request->validate(array_fill_keys(['avatar', 'frame', 'background', 'version'], 'required|integer|min:1'));

        return Actions::run($request, 'profile.save', $data, function ($class, $action, $digest, $owner) use ($data) {
            $id = $owner->id;
            $current = self::current($class, $id);
            abort_unless((int) $data['version'] === $current->id, 409);
            $owned = $class->rows('inventory')->where('student_id', $id)->whereNull('revoked_at')->select('item_id');
            $slots = [];
            foreach (array_keys(Catalog::PRICES) as $slot) {
                $slots[$slot] = (int) $data[$slot];
                abort_unless($class->rows('items')->where('slot', $slot)->whereIn('id', clone $owned)->find($slots[$slot]), 409);
            }
            if ($slots !== self::slots($current)) {
                self::snapshot($class, $id, $action, 'student', $slots);
            }

            return ['slots' => $slots];
        });
    }

    public static function replaceReturned(SchoolClass $class, int $id, int $action, array $items): void
    {
        $slots = self::slots(self::current($class, $id));
        if (! array_intersect($slots, $items)) {
            return;
        }
        $initial = self::slots($class->rows('profile_changes')->where(['student_id' => $id, 'reason' => 'initial'])->first());
        foreach ($slots as $key => $item) {
            if (in_array($item, $items, true)) {
                $slots[$key] = $initial[$key];
            }
        }
        self::snapshot($class, $id, $action, 'refund', $slots);
    }
}

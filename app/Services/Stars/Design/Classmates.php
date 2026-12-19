<?php

namespace App\Services\Stars\Design;

use App\Models\Stars\SchoolClass;
use App\Services\Stars\Profile;

final class Classmates
{
    private static function parts(object $student): array
    {
        return preg_split('/\s+/u', $student->display_name, flags: PREG_SPLIT_NO_EMPTY);
    }

    public static function firstName(object $student): ?string
    {
        $parts = self::parts($student);
        $name = $student->preferred_name ?? $student->first_name ?? (count($parts) === 2 ? $parts[1] : null);

        return $name && preg_match("/^[\p{L}\p{M}’'ʼ-]+$/uD", $name) ? $name : null;
    }

    public static function key(SchoolClass $class, int $id, string $purpose): string
    {
        return hash_hmac('sha256', "stars/$class->bot_key/$class->class_id/$purpose/$id", config('app.key'));
    }

    public function read(SchoolClass $class, object $viewer, ?string $key, bool $preview): array
    {
        $saved = $class->rows('profile_changes')->selectRaw('MAX(id)')->groupBy('student_id');
        $looks = $class->rows('profile_changes')->whereIn('id', $saved)->get()->keyBy('student_id');
        $members = $class->activeStudents()->whereNotNull('activated_at')->whereNotNull('telegram_id')
            ->whereIn('id', $looks->keys())->get()->keyBy('id');
        $names = $members->map(fn ($m) => self::firstName($m) ?? 'Однокласник');
        $counts = $names->map(fn ($name) => mb_strtolower($name))->countBy();
        foreach ($members as $id => $member) {
            $parts = self::parts($member);
            if ($counts[mb_strtolower($names[$id])] > 1 && self::firstName($member) && count($parts) === 2) {
                $names[$id] .= ' '.mb_strtoupper(mb_substr($parts[0], 0, 1)).'.';
            }
        }
        $counts = $names->map(fn ($name) => mb_strtolower($name))->countBy();
        $items = $class->rows('items')->get(['id', 'asset_path', 'effect_key', 'slot'])->keyBy('id');
        $list = [];
        foreach ($members as $id => $member) {
            if (($id === $viewer->id) !== $preview) {
                continue;
            }
            $opaque = self::key($class, $id, 'guest/'.$viewer->id);
            if ($key !== null && ! hash_equals($opaque, $key)) {
                continue;
            }
            $name = $names[$id];
            if ($counts[mb_strtolower($name)] > 1 && $member->public_alias) {
                $alias = trim($member->public_alias);
                $surname = self::parts($member)[0] ?? '';
                if ($alias && ! str_contains(mb_strtolower($alias), mb_strtolower($surname))) {
                    $name = $alias;
                }
            }
            $slots = Profile::slots($looks[$id]);
            $look = ['name' => $name];
            foreach ($slots as $slot => $itemId) {
                $item = $items->get($itemId);
                $look[$slot] = $item?->slot === $slot ? Artwork::url($item->asset_path) : null;
            }
            if ($preview || $key !== null) {
                return $look + ['effect_key' => Artwork::effect($items->get($slots['background'])?->effect_key)];
            }
            $list[] = ['key' => $opaque, 'name' => $name, 'avatar' => $look['avatar']];
        }
        abort_if($preview || $key !== null, 404);

        return ['class' => $class->name, 'members' => $list];
    }
}

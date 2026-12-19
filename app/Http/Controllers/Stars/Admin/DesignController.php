<?php

namespace App\Http\Controllers\Stars\Admin;

use App\Models\Stars\SchoolClass;
use App\Services\Stars\Actions;
use App\Services\Stars\ClassAccess;
use App\Services\Stars\Design\Appearance;
use App\Services\Stars\Design\Artwork;
use App\Services\Stars\Design\Bindings;
use App\Services\Stars\Offers;
use App\Services\Stars\StarsClock;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class DesignController
{
    private const VERSION = ['id' => 'nullable|integer|min:1', 'design_version' => 'required|integer|min:0',
        'name' => 'required|string|max:120', 'is_active' => 'required|boolean'];

    private const PERIOD = ['starts_at' => 'nullable|date_format:Y-m-d\TH:i', 'ends_at' => 'nullable|date_format:Y-m-d\TH:i'];

    public static function catalog(SchoolClass $class): array
    {
        $owners = $class->rows('inventory')->whereNull('revoked_at')->groupBy('item_id')
            ->selectRaw('item_id, COUNT(*) AS total')->pluck('total', 'item_id');
        $items = $class->rows('items')->where('slot', '<>', 'title')->orderBy('id')->get()->keyBy('id');
        $history = $class->rows('design_changes')->where('target', 'items')->latest('id')
            ->get(['target_id', 'previous_json'])->groupBy('target_id');
        foreach ($items as $item) {
            $item->previous = Bindings::previous($item, $history->get($item->id, []));
            $item->owners = $owners->get($item->id, 0);
            $item->asset = Artwork::url($item->asset_path);
        }
        $sets = $class->rows('collections')->orderBy('id')->get();
        foreach ($sets as $set) {
            $set->cover = Bindings::covers($set, $items);
            $set->warning = false;
            foreach (['background', 'avatar'] as $slot) {
                $key = 'cover_'.$slot.'_item_id';
                if ($set->$key && ! Bindings::validCover($set, $items->get($set->$key), $slot)) {
                    $set->warning = true;
                }
            }
            $active = $items->where('collection_id', $set->id)->where('is_active', 1);
            $set->count = $active->count();
            $set->ready = $active->where('channel', 'wheel')->filter(fn ($i) => $i->asset)->unique('slot')->count();
            foreach (['starts_at', 'ends_at'] as $field) {
                $set->$field = self::local($set->$field);
            }
        }

        return ['sets' => $sets, 'items' => $items->values()];
    }

    private static function local(?string $value): ?string
    {
        return $value ? CarbonImmutable::parse($value, 'UTC')->setTimezone(StarsClock::kyiv())->format('Y-m-d\TH:i') : null;
    }

    private static function check(bool $ok, string $message): void
    {
        if (! $ok) {
            throw ValidationException::withMessages(['design' => $message]);
        }
    }

    private function period(array $data): array
    {
        foreach (['starts_at', 'ends_at'] as $key) {
            $data[$key] = empty($data[$key]) ? null : StarsClock::parseLocal($data[$key])->toDateTimeString();
        }
        self::check(! $data['starts_at'] || ! $data['ends_at'] || $data['starts_at'] < $data['ends_at'],
            'Завершення має бути пізніше за початок.');

        return $data;
    }

    private function current(SchoolClass $class, string $table, array $data): ?object
    {
        $row = empty($data['id']) ? null : ($class->rows($table)->lockForUpdate()->find($data['id']) ?? abort(404));
        abort_unless(($row->design_version ?? 0) === (int) $data['design_version'], 409);

        return $row;
    }

    private function save(SchoolClass $class, string $table, ?object $row, array $data): array
    {
        unset($data['id'], $data['design_version']);
        if ($row) {
            Bindings::change($class, $table, $row, $data, 'teacher');

            return ['id' => $row->id];
        }
        $code = $table === 'items' ? 'sku' : 'code';

        return ['id' => $class->rows($table)->insertGetId($class->fields() + $data + [$code => 'custom/'.Str::uuid()])];
    }

    private function wheelGuard(SchoolClass $class, object $set): void
    {
        if (preg_match('~^wheel/(\d+)$~', $set->code, $m)) {
            abort_if($class->rows('wheel_events')->where('status', 'live')->where('id', $m[1])->exists(), 409);
        }
    }

    public function collection(Request $request): array
    {
        ClassAccess::teacher($request);
        $data = $this->period($request->validate(self::VERSION + self::PERIOD + [
            'kind' => 'required|in:starter,permanent,seasonal,wheel,achievement',
            'cover_background_item_id' => 'nullable|integer|min:1|required_with:cover_avatar_item_id',
            'cover_avatar_item_id' => 'nullable|integer|min:1|required_with:cover_background_item_id',
        ]));

        return Actions::run($request, 'design.collection', $data, function ($class) use ($data) {
            $set = $this->current($class, 'collections', $data);
            if ($set) {
                $this->wheelGuard($class, $set);
                self::check($set->kind === $data['kind'] || (in_array($set->kind, ['permanent', 'seasonal'])
                    && in_array($data['kind'], ['permanent', 'seasonal'])), 'Тип не відповідає каналу колекції.');
                if (! $data['is_active']) {
                    self::check(! $class->rows('items')->where(['collection_id' => $set->id, 'is_active' => 1])
                        ->where('channel', 'starter')->exists(), 'Стартовий комплект потрібен для входу нових учнів.');
                    self::check(! $class->rows('chest_items')->whereIn('item_id',
                        $class->rows('items')->where('collection_id', $set->id)->select('id'))
                        ->whereIn('event_id', $class->rows('wheel_events')->where('status', '<>', 'finished')->select('id'))->exists(),
                        'Спочатку зніміть скриню з розіграшу.');
                }
            }
            if ($data['kind'] === 'wheel' && $data['is_active']) {
                $items = $set ? $class->rows('items')->where(['collection_id' => $set->id, 'channel' => 'wheel', 'is_active' => 1])
                    ->get()->filter(fn ($i) => Artwork::url($i->asset_path)) : collect();
                self::check($items->count() === 3 && $items->unique('slot')->count() === 3,
                    'Для публікації скрині потрібні один аватар, одна рамка й один фон.');
            }
            foreach (['background', 'avatar'] as $slot) {
                $field = 'cover_'.$slot.'_item_id';
                if (! empty($data[$field])) {
                    $item = $class->rows('items')->find($data[$field]) ?? abort(404);
                    self::check($set && Bindings::validCover($set, $item, $slot), 'Виберіть активний фон і героя цієї колекції з графікою.');
                }
            }

            return $this->save($class, 'collections', $set, $data);
        });
    }

    private function upload(Request $request, array &$data, string $slot): ?array
    {
        unset($data['artwork']);
        if (! $request->hasFile('artwork')) {
            return null;
        }
        $encoded = Artwork::encode($request->file('artwork'), $slot);
        $data['file_hash'] = hash('sha256', $encoded[1]);

        return $encoded;
    }

    public function item(Request $request): array
    {
        ClassAccess::teacher($request);
        $data = $request->validate(self::VERSION + [
            'collection_id' => 'required|integer|min:1', 'slot' => 'required|in:avatar,frame,background',
            'channel' => 'required|in:starter,shop,wheel,achievement', 'price_version' => 'required|integer|min:0',
            'base_price' => 'nullable|integer|min:0|max:1000000|required_if:channel,shop',
            'effect_key' => ['required', Rule::in(Artwork::EFFECTS)], 'artwork' => 'nullable|file|max:8192',
            'restore_graphic' => 'sometimes|boolean',
        ]);
        $encoded = $this->upload($request, $data, $data['slot']);

        return Actions::run($request, 'design.item', $data, function ($class) use ($data, $encoded) {
            $item = $this->current($class, 'items', $data);
            abort_unless(($item->price_version ?? 0) === (int) $data['price_version'], 409);
            $set = $class->rows('collections')->find($data['collection_id']) ?? abort(404);
            $this->wheelGuard($class, $set);
            $channel = $data['channel'];
            self::check($channel === (in_array($set->kind, ['permanent', 'seasonal']) ? 'shop' : $set->kind),
                'Канал не відповідає типу колекції.');
            if ($item) {
                $original = $class->rows('collections')->find($item->collection_id);
                $this->wheelGuard($class, $original);
                self::check($channel !== 'wheel' || ! $item->is_active || ! $original->is_active || $original->id === $set->id,
                    'Перед зміною складу приховайте призову серію.');
                self::check($item->slot === $data['slot'] && $item->channel === $channel,
                    'Для іншого слота чи каналу створіть новий SKU.');
                if ($item->collection_id !== $set->id || ! $data['is_active']) {
                    self::check(! $class->rows('chest_items')->where('item_id', $item->id)->exists(),
                        'Не можна змінити склад прив’язаної скрині.');
                }
            }
            if ($channel === 'starter') {
                $required = $data['slot'] === 'avatar' ? 6 : 3;
                $others = $class->rows('items')->where(['channel' => 'starter', 'slot' => $data['slot'], 'is_active' => 1])
                    ->where('id', '<>', $item?->id ?? 0)->count();
                self::check($others + (int) $data['is_active'] === $required && (! $data['is_active'] || $set->is_active),
                    'Для першого входу потрібні 6 аватарів, 3 рамки та 3 фони. Замініть графіку в чинному SKU.');
            }
            if ($channel === 'wheel' && $set->is_active) {
                self::check(! ($item?->is_active && (! $data['is_active'] || $item->collection_id !== $set->id))
                    && (! $data['is_active'] || ! $class->rows('items')->where(['collection_id' => $set->id,
                        'slot' => $data['slot'], 'is_active' => 1])->where('id', '<>', $item?->id ?? 0)->exists()),
                    'Не можна порушити склад опублікованої скрині.');
            }
            unset($data['file_hash'], $data['price_version']);
            $price = $data['base_price'] ?? null;
            self::check($channel !== 'shop' || $price > 0, 'Вкажіть додатну цілу ціну.');
            $data['base_price'] = match ($channel) {
                'shop' => (int) $price, 'starter' => 0, default => null,
            };
            if ($item && $channel === 'shop' && $item->base_price !== (int) $price) {
                $data += Offers::priceChange($class, $item, (int) $price);
            }
            $data['effect_key'] = $data['slot'] === 'background' ? $data['effect_key'] : 'none';
            if (! empty($data['restore_graphic'])) {
                self::check($item && ! $encoded, 'Виберіть або завантаження, або повернення попередньої графіки.');
                $previous = Bindings::previous($item, $class->rows('design_changes')
                    ->where(['target' => 'items', 'target_id' => $item->id])->latest('id')->get());
                self::check((bool) $previous, 'Попередня графіка недоступна.');
                $data = $previous + $data;
            } else {
                $data['asset_path'] = $encoded ? Artwork::write($class, $data['slot'], ...$encoded) : $item?->asset_path;
            }
            unset($data['restore_graphic']);
            self::check(! $data['is_active'] || (bool) Artwork::url($data['asset_path']), 'Для публікації завантажте графіку.');

            return $this->save($class, 'items', $item, $data);
        });
    }

    public function appearance(Request $request)
    {
        $class = ClassAccess::teacher($request);
        $current = Appearance::version($class);
        foreach (['starts_at', 'ends_at'] as $key) {
            $current[$key] = self::local($current[$key]);
        }

        return view('stars.admin.appearance', compact('class', 'current') + ['design' => self::catalog($class)]);
    }

    public function publish(Request $request): array
    {
        ClassAccess::teacher($request);
        $data = $request->validate(['version' => 'required|integer|min:0', 'restore' => 'sometimes|boolean']);
        $encoded = null;
        if (empty($data['restore'])) {
            $data += $this->period($request->validate(self::PERIOD + [
                'theme_key' => ['required', Rule::in(array_keys(Appearance::THEMES))],
                'welcome_enabled' => 'required|boolean', 'welcome_title' => 'nullable|string|max:36',
                'welcome_text' => 'nullable|string|max:80', 'remove' => 'sometimes|boolean', 'artwork' => 'nullable|file|max:1024',
            ]));
            $encoded = $this->upload($request, $data, 'welcome');
        }

        return Actions::run($request, 'design.publish', $data, function ($class) use ($data, $encoded) {
            $old = Appearance::version($class);
            abort_unless($old['version'] === (int) $data['version'], 409);
            if (! empty($data['restore'])) {
                abort_unless($old['version'], 409);
                $data = Appearance::version($class, 1);
            } else {
                $data['welcome_path'] = $encoded ? Artwork::write($class, 'welcome', ...$encoded)
                    : (empty($data['remove']) ? $old['welcome_path'] : null);
            }
            $version = $old['version'] + 1;
            $class->rows('appearances')->insert($class->fields() + ['version' => $version, 'updated_by' => $class->teacher_user_id]
                + array_intersect_key($data + Appearance::DEFAULTS, Appearance::DEFAULTS));

            return compact('version');
        });
    }
}

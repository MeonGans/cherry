<?php

namespace App\Services\Stars;

use App\Models\Stars\SchoolClass;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

final class Offers
{
    public static function price(Request $request, int $item): array
    {
        $data = $request->validate(['price' => 'required|integer|min:1|max:1000000', 'version' => 'required|integer|min:1']);

        return Actions::run($request, 'shop.price', [$item, $data], function ($class) use ($item, $data) {
            $row = $class->rows('items')->where(['channel' => 'shop', 'price_version' => $data['version']])->lockForUpdate()->find($item) ?? abort(409);
            $class->rows('items')->where('id', $item)->update(self::priceChange($class, $row, (int) $data['price']) + ['updated_at' => StarsClock::now()]);

            return ['before' => $row->base_price, 'after' => (int) $data['price']];
        });
    }

    public static function priceChange(SchoolClass $class, object $row, int $price): array
    {
        abort_if($price === 1 && $class->rows('discounts')->where(['status' => 'scheduled', 'item_id' => $row->id])
            ->where('ends_at', '>', StarsClock::now())->exists(), 409);

        return ['base_price' => $price, 'price_version' => $row->price_version + 1];
    }

    public static function schedule(Request $request): array
    {
        $data = $request->validate(['item_id' => 'required|integer|min:1', 'percent' => 'required|integer|in:10,20,30',
            'start' => 'required|date_format:Y-m-d\TH:i', 'end' => 'required|date_format:Y-m-d\TH:i']);

        return Actions::run($request, 'shop.discount', $data, function ($class, $action) use ($data) {
            $start = StarsClock::parseLocal($data['start']);
            $end = StarsClock::parseLocal($data['end']);
            abort_unless($start->lt($end) && $end->gt(StarsClock::now()), 422);

            return self::create($class, $action, $start, $end, $data);
        });
    }

    public static function weekly(SchoolClass $class, CarbonImmutable $monday): void
    {
        self::create($class, null, $monday->utc(), $monday->addWeek()->utc(), null);
    }

    private static function create(SchoolClass $class, ?int $action, CarbonImmutable $start, CarbonImmutable $end, ?array $data): array
    {
        $overlap = $class->rows('discounts')->where('starts_at', '<', $end)->where('ends_at', '>', $start)
            ->where(fn ($q) => $q->where('status', 'scheduled')->orWhere('starts_at', $start))->lockForUpdate()->exists();
        if ($overlap) {
            abort_if($data !== null, 409);

            return [];
        }
        $sets = $class->rows('collections')->where('is_active', 1)->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $start))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', $end))->select('id');
        $pool = $class->rows('items')->where(['channel' => 'shop', 'is_active' => 1])->where('base_price', '>', 1)->whereIn('collection_id', $sets)->pluck('id')->all();
        if ($data) {
            $item = (int) $data['item_id'];
            abort_unless(in_array($item, $pool, true), 422);
            $percent = (int) $data['percent'];
        } else {
            $action = Actions::system($class, 'shop.week', $start->toIso8601String());
            $item = $pool ? $pool[random_int(0, count($pool) - 1)] : null;
            $percent = $item ? random_int(1, 3) * 10 : null;
        }
        $id = $class->rows('discounts')->insertGetId($class->fields() + ['item_id' => $item, 'percent_off' => $percent,
            'mode' => $data ? 'manual' : 'random', 'status' => $item ? 'scheduled' : 'skipped', 'starts_at' => $start, 'ends_at' => $end, 'action_id' => $action]);

        return ['discount_id' => $id];
    }
}

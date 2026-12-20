<?php

namespace App\Services\Stars;

use App\Models\Stars\Product;
use App\Models\Stars\SchoolClass;
use App\Services\FortuneReel;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class WheelAdapter
{
    private const CHEST_LABEL = 'Скриня з прикрасою';
    private const CHEST_IMAGE = '/assets/stars/ui/chest_winter.png';

    public function __construct(private FortuneReel $reel, private WheelPrizePack $pack)
    {
    }

    public function series(SchoolClass $class, int $event)
    {
        return $class->rows('items')->where('channel', 'wheel')->whereNull('base_price')->where('is_active', 1)
            ->whereNotNull('asset_path')
            ->whereIn('collection_id', $class->rows('collections')->where('kind', 'wheel')->where('is_active', 1)->where('code', "wheel/$event")->select('id'));
    }

    private function checkSeries(SchoolClass $class, int $event, array $items, int $quantity): void
    {
        $valid = $this->series($class, $event)->whereIn('id', $items)->get()
            ->filter(fn ($item) => Design\Artwork::url($item->asset_path));
        abort_if($valid->count() !== count($items) || ($quantity && (count($items) !== 3
            || array_diff(array_keys(Catalog::PRICES), $valid->pluck('slot')->all()))), 422, 'chest_incomplete');
    }

    public function checkChest(SchoolClass $class, int $event): void
    {
        $chest = $class->rows('wheel_prizes')->where(['event_id' => $event, 'kind' => 'chest', 'is_enabled' => 1])
            ->where('remaining_qty', '>', 0)->first();
        if ($chest) {
            $ids = $class->rows('chest_items')->where(['event_id' => $event, 'prize_id' => $chest->id])->pluck('item_id')->all();
            $this->checkSeries($class, $event, $ids, $chest->remaining_qty);
        }
    }

    public function stock(SchoolClass $class, int $event, bool $lock = false): Collection
    {
        $rows = $class->rows('wheel_prizes')->where('event_id', $event)->orderBy('id');
        $prizes = ($lock ? $rows->lockForUpdate() : $rows)->get();
        $allocations = $class->rows('product_allocations')->where('event_id', $event)->orderBy('product_id');
        $stock = ($lock ? $allocations->lockForUpdate() : $allocations)->get()->keyBy('prize_id');
        $products = Product::where('class_id', $class->class_id)->whereIn('id', $stock->pluck('product_id'))->orderBy('id');
        $products = ($lock ? $products->lockForUpdate() : $products)->get()->keyBy('id');
        foreach ($prizes as $prize) {
            $prize->quantity = $prize->remaining_qty;
            $prize->image = null;
            if ($prize->kind === 'physical') {
                $allocation = $stock->get($prize->id) ?? abort(409);
                abort_unless((string) $allocation->product_id === $prize->native_prize_key, 409);
                $product = $products->get($allocation->product_id) ?? abort(409);
                $prize->quantity = $allocation->quantity;
                $prize->image = $product->image_url;
                $prize->stock_key = 'physical/'.$allocation->product_id;
                if (str_starts_with($prize->prize_key, WheelPrizePack::PREFIX)) {
                    $key = substr($prize->prize_key, strlen(WheelPrizePack::PREFIX));
                    $item = $this->pack->items()[$key] ?? abort(409);
                    $prize->image = $item['image_url'];
                    $prize->thumbnail = $item['thumbnail_url'];
                    $prize->short_name = $prize->label === $item['name'] ? $item['short_name'] : $prize->label;
                    $prize->unit = $item['unit'];
                } else {
                    abort_unless($prize->prize_key === $prize->stock_key, 409);
                }
            }
        }

        return $prizes;
    }

    public function capacity(SchoolClass $class, int $event, Collection $stock, Collection $tickets): array
    {
        $waiting = $tickets->whereIn('status', ['issued', 'current', 'next']);
        $enabled = $stock->where('is_enabled', 1);
        $count = $enabled->where('kind', '!=', 'chest')->sum('quantity');
        $chests = $enabled->where('kind', 'chest')->sum('quantity');
        if ($chests && $waiting->isNotEmpty()) {
            $items = $this->series($class, $event)->whereIn('id', $class->rows('chest_items')
                ->where('event_id', $event)->select('item_id'))->pluck('id');
            $students = $waiting->countBy('student_id');
            $owned = $class->rows('inventory')->whereNull('revoked_at')->whereIn('student_id', $students->keys())
                ->whereIn('item_id', $items)->select('student_id', 'item_id')
                ->union($class->rows('spins')->whereIn('student_id', $students->keys())
                    ->whereIn('item_id', $items)->select('student_id', 'item_id'))->get()->countBy('student_id');
            $slots = $students->map(fn ($n, $id) => min($n, $items->count() - $owned->get($id, 0)))->sum();
            $count += min($slots, $chests);
        }

        return ['prizes' => $count, 'tickets' => $waiting->count()];
    }

    public function save(Request $request, int $event): array
    {
        $data = $request->validate([
            'kind' => 'required|in:physical,stars,chest', 'product_id' => 'required_if:kind,physical|integer|min:1',
            'stars_amount' => 'required_if:kind,stars|integer|in:30,50,100', 'quantity' => 'required|integer|min:0|max:2147483647',
            'items' => 'array', 'items.*' => 'integer|distinct|min:1', 'reason' => 'nullable|string|max:400',
            'expected' => 'nullable|integer|min:0',
        ]);
        $data['event_id'] = $event;

        return Actions::run($request, 'wheel.stock', $data, function ($class) use ($event, $data) {
            SemesterService::current($class, true);
            $row = $class->rows('wheel_events')->lockForUpdate()->find($event) ?? abort(404);
            abort_if($row->status === 'finished', 409);
            $kind = $data['kind'];
            $qty = (int) $data['quantity'];
            $key = match ($kind) {
                'physical' => 'physical/'.(int) $data['product_id'],
                'stars' => 'stars/'.(int) $data['stars_amount'],
                'chest' => 'chest',
            };
            $prize = $this->stock($class, $event, true)->first(fn ($p) => ($p->stock_key ?? $p->prize_key) === $key);
            $live = $row->status === 'live';
            abort_if($live && trim($data['reason'] ?? '') === '', 422);
            abort_if($prize && (! isset($data['expected']) || (int) $data['expected'] !== $prize->quantity), 409);
            $before = $prize?->quantity ?? 0;
            $native = $prize?->native_prize_key;
            if ($kind === 'physical') {
                $product = Product::catalog($class)->lockForUpdate()->find($data['product_id']) ?? abort(404);
                abort_if($qty > $product->quantity - $product->reserved + $before, 422, 'stock_shortage');
                $native = (string) $product->id;
                $label = $prize->label ?? mb_substr($product->name, 0, 160);
            } else {
                $label = $kind === 'stars' ? $data['stars_amount'].' ⭐' : self::CHEST_LABEL;
            }
            $fields = ['remaining_qty' => $native ? null : $qty, 'updated_at' => StarsClock::now()];
            if (! $prize || (! $live && ! isset($prize->unit))) {
                $fields['initial_qty'] = $qty;
            }
            if ($prize) {
                $id = $prize->id;
                $class->rows('wheel_prizes')->where('id', $id)->update($fields);
            } else {
                $id = $class->rows('wheel_prizes')->insertGetId($fields + $class->fields() + [
                    'event_id' => $event, 'prize_key' => $key, 'kind' => $kind, 'native_prize_key' => $native,
                    'label' => $label, 'stars_amount' => $kind === 'stars' ? $data['stars_amount'] : null,
                ]);
            }
            if ($kind === 'physical') {
                $class->rows('product_allocations')->updateOrInsert([
                    'class_id' => $class->class_id, 'event_id' => $event, 'prize_id' => $id, 'product_id' => $native,
                ], ['quantity' => $qty]);
            }
            if ($kind === 'chest') {
                $links = $class->rows('chest_items')->where('event_id', $event)->where('prize_id', $id);
                $frozen = $live || $class->rows('spins')->where('event_id', $event)->exists();
                $old = $links->orderBy('item_id')->pluck('item_id')->all();
                $items = array_map('intval', $data['items'] ?? ($frozen ? $old : []));
                sort($items);
                abort_if($frozen && $items !== $old, 409);
                $this->checkSeries($class, $event, $items, $qty);
                if ($items !== $old) {
                    $links->delete();
                    foreach ($items as $item) {
                        $links->insert(['class_id' => $class->class_id, 'event_id' => $event, 'prize_id' => $id, 'item_id' => $item, 'created_at' => StarsClock::now()]);
                    }
                }
            }

            return ['event_id' => $event, 'prize_id' => $id, 'before' => $before, 'after' => $qty, 'reason' => $data['reason'] ?? null];
        });
    }

    public static function projectorSectors(array $sectors): array
    {
        return array_map(static function (array $sector) {
            // Older snapshots stored no sector kind and no image for a chest.
            $image = $sector['image_url'] ?? null;
            if (! $image && $sector['name'] === self::CHEST_LABEL) {
                $image = self::CHEST_IMAGE;
            }

            return ['name' => $sector['name'], 'image_url' => $image];
        }, $sectors);
    }

    public function rehearse(SchoolClass $class, int $event, int $student): array
    {
        return $this->draw($class, $event, $student, false)[2];
    }

    private function draw(SchoolClass $class, int $event, int $student, bool $lock): array
    {
        $stock = $this->stock($class, $event, $lock)->keyBy('id');
        $inventory = $class->rows('inventory')->where('student_id', $student)->whereNull('revoked_at');
        $owned = ($lock ? $inventory->lockForUpdate() : $inventory)->pluck('item_id');
        $items = $this->series($class, $event)->whereIn('id', $class->rows('chest_items')->where('event_id', $event)->select('item_id'))
            ->whereNotIn('id', $owned)->whereNotIn('id', $class->rows('spins')->where('student_id', $student)->whereNotNull('item_id')->select('item_id'))->get();
        $pool = $stock->filter(fn ($p) => $p->is_enabled && $p->quantity > 0 && ($p->kind !== 'chest' || $items->isNotEmpty()))->values();
        abort_if($pool->isEmpty(), 409, 'wheel_empty');
        $winners = $this->reel->pickUniquePrizes($pool, 1);
        $winner = $winners->first();
        $item = $winner->kind === 'chest' ? $items[random_int(0, $items->count() - 1)] : null;
        $sectors = $this->reel->buildReelItems($pool, $winners)->map(fn ($p) => [
            'name' => $p->label,
            'image_url' => $p->kind === 'chest' ? self::CHEST_IMAGE : $p->image,
        ])->all();

        return [$winner, $item, ['version' => 1, 'kind' => $winner->kind, 'label' => $item?->name ?? $winner->label,
            'target' => FortuneReel::TARGET_START_INDEX, 'sectors' => $sectors] + (isset($winner->unit) ? [
                'unit' => $winner->unit, 'thumbnail' => $winner->thumbnail, 'short_name' => $winner->short_name,
            ] : [])];
    }

    public function reserve(SchoolClass $class, int $event, int $student): array
    {
        abort_unless(DB::transactionLevel() && (new Product)->getConnection() === DB::connection(), 409);
        $draw = $this->draw($class, $event, $student, true);
        $winner = $draw[0];
        if ($winner->kind === 'physical') {
            $changed = $class->rows('product_allocations')->where('event_id', $event)->where('prize_id', $winner->id)
                ->where('quantity', '>', 0)->decrement('quantity');
            abort_unless($changed === 1, 409);
            $changed = $class->rows('products')->where('id', $winner->native_prize_key)->where('quantity', '>', 0)
                ->decrement('quantity', 1, ['version' => DB::raw('version + 1'), 'updated_at' => StarsClock::now()]);
        } else {
            $changed = $class->rows('wheel_prizes')->where('id', $winner->id)->where('remaining_qty', '>', 0)->decrement('remaining_qty', 1, ['updated_at' => StarsClock::now()]);
        }
        abort_unless($changed === 1, 409);

        return $draw;
    }
}

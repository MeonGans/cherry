<?php

namespace App\Services\Stars;

use App\Models\Stars\SchoolClass;
use App\Services\Stars\Design\Artwork;
use App\Services\Stars\Design\Bindings;
use Illuminate\Http\Request;

final class Shop
{
    public function __construct(private LedgerService $ledger)
    {
    }

    public static function catalog(SchoolClass $class, object $student): array
    {
        $profile = Profile::current($class, $student->id);
        $owned = $class->rows('inventory')->where('student_id', $student->id)->whereNull('revoked_at')->pluck('item_id')->all();
        $sets = $class->rows('collections')->get()->keyBy('id');
        $now = StarsClock::now()->format('Y-m-d H:i:s.u');
        $sale = $class->rows('discounts')->where('status', 'scheduled')->where('starts_at', '<=', $now)->where('ends_at', '>', $now)->first();
        $items = [];
        $sellingItems = [];
        foreach ($class->rows('items')->whereIn('slot', array_keys(Catalog::PRICES))->orderBy('id')->get() as $item) {
            $set = $sets[$item->collection_id];
            $mine = in_array($item->id, $owned, true);
            $asset = Artwork::url($item->asset_path);
            $selling = $item->channel === 'shop' && $item->is_active && $asset && $set->is_active
                && (! $set->starts_at || $set->starts_at <= $now) && (! $set->ends_at || $now < $set->ends_at);
            if (! $mine && ! $selling) {
                continue;
            }
            $offer = $sale?->item_id === $item->id ? $sale : null;
            $percent = $offer->percent_off ?? 0;
            $line = ['item_id' => $item->id, 'base_price' => $item->base_price, 'discount_id' => $offer?->id, 'percent_off' => $percent,
                'paid_price' => intdiv((int) $item->base_price * (100 - $percent), 100)];
            if ($selling) {
                $item->paid_price = $line['paid_price'];
                $sellingItems[$set->id][$item->id] = $item;
            }
            $items[] = $line + ['name' => $item->name, 'slot' => $item->slot, 'asset' => $asset, 'owned' => $mine, 'selling' => $selling,
                'sku' => $item->sku, 'collection_id' => $set->id, 'effect_key' => Artwork::effect($item->effect_key),
                'source' => $item->channel, 'collection' => $set->name, 'until' => $offer ? $offer->ends_at.'Z' : null,
                'quote' => bin2hex(Actions::hash([$line, $item->price_version, $offer?->ends_at]))];
        }

        $collections = [];
        foreach ($sellingItems as $id => $goods) {
            $set = $sets[$id];
            $collections[] = ['id' => $id, 'code' => $set->code, 'name' => $set->name,
                'count' => count($goods), 'min' => min(array_column($goods, 'paid_price')),
                'cover' => Bindings::covers($set, collect($goods))];
        }

        return ['slots' => Profile::slots($profile), 'version' => $profile->id, 'items' => $items,
            'collections' => $collections, 'balance' => $student->balance];
    }

    public function buy(Request $request): array
    {
        $data = $request->validate(['items' => 'required|array|min:1|max:3', 'items.*' => 'array:item_id,quote',
            'items.*.item_id' => 'required|integer|min:1|distinct', 'items.*.quote' => 'required|string|size:64',
            'total' => 'required|integer|min:1', 'balance' => 'required|integer|min:1']);

        return Actions::run($request, 'shop.buy', $data, function ($class, $action, $digest, $owner) use ($data) {
            return $this->purchase($class, $action, $owner, $data);
        });
    }

    public function purchase(SchoolClass $class, int $action, object $owner, array $data): array
    {
        $period = SemesterService::current($class, true);
        $student = $class->activeStudents()->lockForUpdate()->find($owner->id);
        abort_unless($student->balance === (int) $data['balance'], 409);
        $catalog = array_column(self::catalog($class, $student)['items'], null, 'item_id');
        $lines = [];
        foreach ($data['items'] as $selected) {
            $item = $catalog[$selected['item_id']] ?? abort(409);
            abort_if(! $item['selling'] || $item['owned'] || ! $item['paid_price'] || isset($lines[$item['slot']])
                || ! hash_equals($item['quote'], $selected['quote']), 409);
            $lines[$item['slot']] = array_intersect_key($item, array_flip(['name', 'item_id', 'base_price', 'discount_id', 'percent_off', 'paid_price']));
        }
        $total = array_sum(array_column($lines, 'paid_price'));
        abort_unless($total === (int) $data['total'], 409);
        $tx = $this->ledger->post($class, $action, $period, $student, 'shop', -$total, ['version' => 1, 'lines' => array_values($lines)], 'Покупка в магазині');
        foreach ($lines as $line) {
            unset($line['name']);
            $lineId = $class->rows('order_lines')->insertGetId($class->fields() + $line + ['transaction_id' => $tx, 'student_id' => $student->id]);
            $key = ['class_id' => $class->class_id, 'student_id' => $student->id, 'item_id' => $line['item_id']];
            $right = ['source' => 'shop', 'action_id' => $action, 'line_id' => $lineId, 'acquired_at' => StarsClock::now(), 'revoked_at' => null];
            $old = $class->rows('inventory')->where($key)->lockForUpdate()->first();
            if ($old) {
                abort_unless($old->revoked_at && $old->source === 'shop', 409);
                $class->rows('inventory')->where('id', $old->id)->update($right + ['updated_at' => StarsClock::now()]);
            } else {
                $class->rows('inventory')->insert($class->fields() + $key + $right);
            }
        }

        return ['transaction_id' => $tx, 'balance' => $student->balance, 'total' => $total];
    }

    public function refund(Request $request, int $order): array
    {
        $data = $request->validate(['lines' => 'required|array|min:1|max:3', 'lines.*' => 'required|integer|distinct|min:1',
            'total' => 'required|integer|min:1', 'confirmed' => 'accepted']);

        return Actions::run($request, 'shop.refund', [$order, $data], function ($class, $action) use ($order, $data) {
            $period = SemesterService::current($class, true);
            $purchase = $class->rows('transactions')->where('kind', 'shop')->find($order) ?? abort(404);
            $id = $purchase->student_id;
            $student = $class->activeStudents()->lockForUpdate()->find($id) ?? abort(404);
            $query = $class->rows('order_lines')->where(['transaction_id' => $order, 'student_id' => $id])->whereNull('refund_id')->whereIn('id', $data['lines']);
            $lines = (clone $query)->orderBy('id')->lockForUpdate()->get();
            $total = $lines->sum('paid_price');
            abort_unless(count($data['lines']) === $lines->count() && $total === (int) $data['total'], 409);
            $items = $lines->pluck('item_id')->all();
            $detail = ['version' => 1, 'lines' => array_values(array_filter(json_decode($purchase->detail_json, true)['lines'], fn ($l) => in_array($l['item_id'], $items, true)))];
            $tx = $this->ledger->post($class, $action, $period, $student, 'shop_return', $total, $detail, 'Повернення покупки', $order);
            $now = StarsClock::now();
            $query->update(['refund_id' => $tx, 'updated_at' => $now]);
            $revoked = $class->rows('inventory')->where(['student_id' => $id, 'source' => 'shop'])->whereIn('line_id', $data['lines'])
                ->whereNull('revoked_at')->update(['revoked_at' => $now, 'updated_at' => $now]);
            abort_unless($revoked === $lines->count(), 409);
            Profile::replaceReturned($class, $id, $action, $items);

            return ['transaction_id' => $tx, 'total' => $total];
        });
    }
}

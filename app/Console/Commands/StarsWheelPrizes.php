<?php

namespace App\Console\Commands;

use App\Models\Stars\Product;
use App\Models\Stars\SchoolClass;
use App\Services\Stars\Actions;
use App\Services\Stars\ClassAccess;
use App\Services\Stars\StarsClock;
use App\Services\Stars\WheelAdapter;
use App\Services\Stars\WheelPrizePack;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class StarsWheelPrizes extends Command
{
    protected $signature = 'stars:wheel-prizes {--events} {--class=} {--event=} {--dry-run} {--apply}
                            {--map=* : key:product_id} {--withdraw : Зняти невикористаний резерв пакета}';

    protected $description = 'Перевірити або підключити фізичні призи 7-Г на 21.12.2026';

    private function date(SchoolClass $class, object $event): string
    {
        $time = $event->wheel_starts_at ?? $class->rows('exchanges')->where('event_id', $event->id)->value('closes_at');

        return $time ? CarbonImmutable::parse($time, 'UTC')->setTimezone(StarsClock::kyiv())->toDateString() : '—';
    }

    public function handle(WheelPrizePack $pack, WheelAdapter $adapter): int
    {
        try {
            $apply = $this->option('apply');
            $withdraw = $this->option('withdraw');
            if ($this->option('events') && ! $apply) {
                $class = ClassAccess::current();
                $this->line("Клас #$class->class_id · $class->code · $class->name");
                $this->table(['ID', 'Подія', 'Дата (Київ)', 'Стан'], $class->rows('wheel_events')->orderBy('id')->get()
                    ->map(fn ($e) => [$e->id, $e->name, $this->date($class, $e), $e->status])->all());

                return self::SUCCESS;
            }
            if ($this->option('events') || ($apply && $this->option('dry-run')) || ($withdraw && $this->option('map'))
                || ! preg_match('/^[1-9][0-9]*$/D', (string) $this->option('class'))
                || ! preg_match('/^[1-9][0-9]*$/D', (string) $this->option('event'))) {
                throw new RuntimeException('Задайте --class=ID --event=ID та один режим --dry-run або --apply. Список через --events');
            }

            $items = $pack->items();
            $map = [];
            foreach ($this->option('map') as $pair) {
                if (! preg_match('/^([a-z0-9_]+):([1-9][0-9]*)$/D', $pair, $parts) || ! isset($items[$parts[1]])
                    || isset($map[$parts[1]]) || in_array($parts[2], $map, true)) {
                    throw new RuntimeException("Перевірте --map=$pair");
                }
                $map[$parts[1]] = $parts[2];
            }
            if (! $withdraw && ! $apply) {
                $pack->images(false);
            }

            return DB::transaction(function () use ($items, $map, $withdraw, $apply, $pack, $adapter) {
                $class = ClassAccess::current($apply);
                if ((string) $class->class_id !== $this->option('class') || $class->code !== '7G-2026') {
                    throw new RuntimeException('Потрібен налаштований клас 7-Г (7G-2026)');
                }
                $query = $class->rows('wheel_events');
                $event = ($apply ? $query->lockForUpdate() : $query)->find($this->option('event'));
                if (! $event || (string) $event->id !== $this->option('event') || $this->date($class, $event) !== WheelPrizePack::DATE
                    || ! in_array($event->status, ['draft', 'planned', 'live'], true)) {
                    throw new RuntimeException('Перевірте клас, дату 21.12.2026 і стан події. Завершені події закриті.');
                }
                $this->line(($apply ? 'Застосування' : 'Перегляд без запису')." · $class->name · #$event->id $event->name · $event->status");
                $stock = $adapter->stock($class, $event->id, $apply)->keyBy('prize_key');
                $catalog = Product::catalog($class);
                $products = ($apply ? $catalog->lockForUpdate() : $catalog)->get()->keyBy('id');
                $wins = $class->rows('spins')->where('event_id', $event->id)->groupBy('prize_id')
                    ->selectRaw('prize_id, count(*) as total')->pluck('total', 'prize_id');
                $plan = [];
                $errors = [];
                $rows = [];
                $delta = 0;
                foreach ($items as $key => $item) {
                    $qty = $item['initial_stock'];
                    $prize = $stock->get(WheelPrizePack::PREFIX.$key);
                    $id = $map[$key] ?? null;
                    $row = [$key, $item['name'], $qty];
                    if ($prize) {
                        if ($prize->kind !== 'physical' || ($id && $id !== $prize->native_prize_key)) {
                            $errors[] = "$key · ключ уже зайнятий";
                            continue;
                        }
                        $won = $wins->get($prize->id, 0);
                        $note = "Є #$prize->native_prize_key · $prize->quantity/$prize->initial_qty · виграно $won";
                        if ($prize->initial_qty !== $qty || $prize->quantity + $won !== $qty) {
                            $note .= ' · розбіжність, без поповнення';
                        }
                        if ($withdraw && $prize->quantity) {
                            $plan[$key] = [$prize->native_prize_key, $prize];
                            $delta -= $prize->is_enabled ? $prize->quantity : 0;
                            $note .= ' · зняти резерв';
                        }
                        $rows[] = [...$row, $note];
                        continue;
                    }
                    if ($withdraw) {
                        $rows[] = [...$row, 'Відсутній'];
                        continue;
                    }
                    if ($event->status === 'live') {
                        $errors[] = "$key · додавання після старту заборонено";
                        continue;
                    }
                    $similar = $products->filter(fn ($p) => $this->similar($p->name, $item));
                    $existing = null;
                    if ($id) {
                        $product = $products->get($id);
                        $existing = $stock->firstWhere('native_prize_key', $id);
                        if (! $product || ($existing && ($existing->prize_key !== "physical/$id" || $existing->initial_qty !== $qty
                            || $existing->quantity !== $qty || $wins->has($existing->id)))
                            || $product->quantity - $product->reserved + ($existing->quantity ?? 0) < $qty) {
                            $errors[] = "$key · перевірте належність, резерв і кількість товару #$id (потрібно $qty)";
                            continue;
                        }
                        $note = "Зіставити #$id $product->name · вільно ".($product->quantity - $product->reserved);
                    } elseif ($similar->isNotEmpty()) {
                        $errors[] = "$key · схожі товари ".$similar->map(fn ($p) => "#$p->id $p->name (вільно ".($p->quantity - $p->reserved).')')->implode(', ')." · --map=$key:ID";
                        continue;
                    } else {
                        $note = 'Додати товар і резерв';
                    }
                    $plan[$key] = [$id, $existing];
                    $delta += $existing ? 0 : $qty;
                    $rows[] = [...$row, $note];
                }
                $this->table(['Ключ', 'Назва', 'Пакет', 'Дія / залишок'], $rows);
                foreach ($errors as $error) {
                    $this->error("Конфлікт · $error");
                }
                if ($errors) {
                    return self::FAILURE;
                }
                $tickets = $class->rows('tickets')->where('event_id', $event->id)->get();
                $capacity = $adapter->capacity($class, $event->id, $stock, $tickets);
                $available = $capacity['prizes'] + $delta;
                $this->line("Пакет 13 / 74 · змін ".count($plan)." · доступно з урахуванням змін $available · квитків ".$capacity['tickets']);
                if ($capacity['tickets'] > $available) {
                    $this->warn('Бракує призів · '.($capacity['tickets'] - $available));
                }
                if ($apply) {
                    if ($plan) {
                        $this->write($class, $event->id, $items, $plan, $withdraw);
                    }
                    if (! $withdraw) {
                        $pack->images(true);
                    }
                }

                return self::SUCCESS;
            });
        } catch (\Throwable $e) {
            $this->error('Імпорт не виконано. '.($e->getMessage() ?: 'Перевірте доступ до класу й цілісність складу.'));

            return self::FAILURE;
        }
    }

    private function similar(string $name, array $item): bool
    {
        $normalize = fn ($s) => preg_replace('/[^\pL\pN]/u', '', mb_strtolower($s));
        $name = $normalize($name);
        foreach ([$item['name'], $item['short_name'], $item['key']] as $title) {
            $title = $normalize($title);
            if (str_contains($name, $title) || (mb_strlen($name) >= 4 && str_contains($title, $name))) {
                return true;
            }
        }

        return false;
    }

    private function write(SchoolClass $class, int $event, array $items, array $plan, bool $withdraw): void
    {
        $changes = [];
        foreach ($plan as $key => [$id, $prize]) {
            $item = $items[$key];
            $qty = $item['initial_stock'];
            $created = ! $id;
            $id ??= $class->rows('products')->insertGetId($class->fields() + [
                'name' => $item['name'], 'quantity' => $qty, 'image_path' => ltrim($item['image_url'], '/'), 'value' => 0,
            ]);
            $prizeId = $prize?->id;
            if ($withdraw) {
                $class->rows('product_allocations')->where(['event_id' => $event, 'prize_id' => $prizeId])->update(['quantity' => 0]);
            } elseif ($prize) {
                $class->rows('wheel_prizes')->where('id', $prizeId)->update([
                    'prize_key' => WheelPrizePack::PREFIX.$key, 'updated_at' => StarsClock::now(),
                ]);
            } else {
                $prizeId = $class->rows('wheel_prizes')->insertGetId($class->fields() + [
                    'event_id' => $event, 'kind' => 'physical', 'prize_key' => WheelPrizePack::PREFIX.$key,
                    'native_prize_key' => (string) $id, 'label' => $item['name'], 'initial_qty' => $qty,
                ]);
                $class->rows('product_allocations')->insert(['class_id' => $class->class_id, 'product_id' => $id,
                    'event_id' => $event, 'prize_id' => $prizeId, 'quantity' => $qty]);
            }
            $changes[$key] = ['product_id' => $id, 'created' => $created, 'prize_id' => $prizeId,
                'before' => $prize->quantity ?? 0, 'after' => $withdraw ? 0 : $qty];
        }
        $action = Actions::system($class, $withdraw ? 'wheel.prizes.withdraw' : 'wheel.prizes.import', (string) Str::uuid());
        $class->rows('actions')->where('id', $action)->update(['result_json' => json_encode([
            'event_id' => $event, 'package' => WheelPrizePack::VERSION, 'changes' => $changes,
        ], JSON_THROW_ON_ERROR)]);
    }
}

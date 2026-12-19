<?php

namespace App\Console\Commands;

use App\Models\Stars\SchoolClass;
use App\Services\Stars\Catalog;
use App\Services\Stars\ClassAccess;
use App\Services\Stars\Design\Artwork;
use App\Services\Stars\Design\Bindings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class StarsDesign extends Command
{
    protected $signature = 'stars:design {--dry-run} {--apply} {--rollback}
        {--create-missing : Create verified missing items as inactive drafts}';

    protected $description = 'Verify and bind the Stars 1.0 masters, or restore their previous bindings';

    private const ROOT = 'docs/Stars_Design_Release_1.0/';

    // Explicit correspondence to Catalog::seed and the pilot winter event, independent of JSON order.
    private const MAP = [
        'avatar_01' => 'starter/avatar/0', 'avatar_02' => 'starter/avatar/1', 'avatar_03' => 'starter/avatar/2',
        'avatar_04' => 'starter/avatar/3', 'avatar_05' => 'starter/avatar/4', 'avatar_06' => 'starter/avatar/5',
        'frame_01_silver' => 'starter/frame/0', 'frame_02_wave' => 'starter/frame/1', 'frame_03_copper' => 'starter/frame/2',
        'bg_01_terrace' => 'starter/background/0', 'bg_02_river' => 'starter/background/1', 'bg_03_attic' => 'starter/background/2',
        'avatar_07' => 'orbit/avatar/0', 'avatar_08' => 'orbit/avatar/1', 'avatar_09' => 'orbit/avatar/2',
        'frame_04_saturn' => 'orbit/frame/0', 'frame_05_porthole' => 'orbit/frame/1',
        'bg_04_observatory' => 'orbit/background/0', 'bg_05_mars' => 'orbit/background/1',
        'avatar_10' => 'forest/avatar/0', 'avatar_11' => 'forest/avatar/1', 'avatar_12' => 'forest/avatar/2',
        'frame_06_fern' => 'forest/frame/0', 'frame_07_fireflies' => 'forest/frame/1',
        'bg_06_glade' => 'forest/background/0', 'bg_07_lake' => 'forest/background/1',
        'avatar_13' => 'neon/avatar/0', 'avatar_14' => 'neon/avatar/1', 'avatar_15' => 'neon/avatar/2',
        'frame_08_equalizer' => 'neon/frame/0', 'frame_09_lightning' => 'neon/frame/1',
        'bg_08_rooftop' => 'neon/background/0', 'bg_09_express' => 'neon/background/1',
        'avatar_16' => 'sea/avatar/0', 'avatar_17' => 'sea/avatar/1', 'avatar_18' => 'sea/avatar/2',
        'frame_10_coral' => 'sea/frame/0', 'frame_11_bubbles' => 'sea/frame/1',
        'bg_10_underwater' => 'sea/background/0', 'bg_11_shipwreck' => 'sea/background/1',
        'avatar_19' => 'wheel/{event}/avatar', 'frame_12_frost' => 'wheel/{event}/frame',
        'bg_12_aurora' => 'wheel/{event}/background',
    ];

    private function verify(): array
    {
        $root = base_path(self::ROOT);
        $catalog = str_replace("\r\n", "\n", file_get_contents($root.'catalog.json'));
        $manifest = str_replace("\r\n", "\n", file_get_contents($root.'manifest.csv'));
        if (hash('sha256', $catalog) !== '680381752c39c665e9384c11488763a3235f4affb08193b7f493348b1391b53d'
            || hash('sha256', $manifest) !== '6b9183f2e159cbaf72818a84cbb2fa56a9efa787114ec22b8fbe1775ed8acd05') {
            throw new RuntimeException('Unexpected Stars 1.0 catalog or manifest.');
        }
        $data = json_decode($catalog, true, flags: JSON_THROW_ON_ERROR);
        $paths = array_merge(array_column($data['items'], 'path'), array_values($data['graphics']));
        $hashes = [];
        foreach (array_slice(explode("\n", trim($manifest)), 1) as $line) {
            [$path, $w, $h, $mode, $bytes, $sha] = explode(',', $line);
            $file = $root.$path;
            if (! in_array($path, $paths, true) || ! is_file($file) || filesize($file) !== (int) $bytes
                || hash_file('sha256', $file) !== $sha || array_slice(getimagesize($file), 0, 2) !== [(int) $w, (int) $h]
                || ($mode === 'RGBA' && file_get_contents($file, false, null, 24, 2) !== "\x08\x06")) {
                throw new RuntimeException("Invalid master: $path");
            }
            $hashes[$path] = $sha;
        }
        if (count($hashes) !== 51 || count(self::MAP) !== 43 || array_diff(array_column($data['items'], 'key'), array_keys(self::MAP))) {
            throw new RuntimeException('Incomplete release map.');
        }
        $this->info('51 verified masters · 43 items · 6 UI · 2 bot');

        return [$data, $hashes];
    }

    public function handle(): int
    {
        if ($this->option('dry-run') && $this->option('apply')) {
            return self::INVALID;
        }
        $write = $this->option('apply');
        $package = $this->option('rollback') ? null : $this->verify();

        return DB::transaction(function () use ($package, $write) {
            $class = ClassAccess::current($write);
            $this->line(($write ? 'APPLY' : 'DRY RUN')." · $class->name · $class->bot_key");
            if (! $package) {
                return $this->restore($class, $write);
            }

            return $this->bind($class, $write, ...$package);
        });
    }

    private function bind(SchoolClass $class, bool $write, array $catalog, array $hashes): int
    {
        $event = $class->rows('wheel_events')->oldest('id')->first();
        $sets = $class->rows('collections')->get()->keyBy('code');
        $items = $class->rows('items')->get()->keyBy('sku');
        $skus = str_replace('{event}', (string) $event?->id, self::MAP);
        $missing = $changed = $skipped = $kept = 0;
        $bound = [];
        foreach ($catalog['items'] as $entry) {
            $key = $entry['key'];
            $sku = $skus[$key];
            $wheel = $entry['channel'] === 'wheel';
            $code = $wheel ? 'wheel/'.$event?->id : ($entry['group'] === 'ocean' ? 'sea' : $entry['group']);
            $set = $sets->get($code);
            $row = $items->get($sku);
            $slot = $entry['slot'];
            $label = "$key → $sku";
            $kinds = $entry['channel'] === 'shop' ? ['permanent', 'seasonal'] : [$entry['channel']];
            if (! $set || ! in_array($set->kind, $kinds, true) || ($wheel && (! $event || $event->status === 'live'))
                || ($row && ($row->collection_id !== $set->id || $row->slot !== $slot || $row->channel !== $entry['channel']))) {
                $this->warn("$label · SKIP ambiguous collection, channel, slot or live event");
                $skipped++;

                continue;
            }
            if (! $row) {
                $unknown = $items->contains(fn ($i) => ($i->collection_id === $set->id && $i->slot === $slot && ! in_array($i->sku, $skus, true))
                    || strcasecmp($i->sku, $sku) === 0 || $i->sku === $key);
                if ($unknown || ! $this->option('create-missing')) {
                    $this->warn("$label · SKIP ".($unknown ? 'ambiguous' : 'missing'));
                    $skipped++;

                    continue;
                }
                $this->line("$label · new inactive draft");
                $missing++;
                if (! $write) {
                    continue;
                }
                $id = $class->rows('items')->insertGetId($class->fields() + [
                    'sku' => $sku, 'collection_id' => $set->id, 'slot' => $slot, 'channel' => $entry['channel'],
                    'name' => $entry['name'], 'is_active' => 0,
                    'base_price' => $wheel ? null : ($code === 'starter' ? 0 : Catalog::PRICES[$slot]),
                ]);
                $row = $class->rows('items')->find($id);
            }
            $bound[$key] = $row;
            $legacy = 'assets/stars/'.($wheel ? "winter-$slot-0" : str_replace('/', '-', $sku)).'.svg';
            $last = $class->rows('design_changes')->where(['target' => 'items', 'target_id' => $row->id])->latest('id')->first();
            if (($last && $last->source !== 'rollback') || ($row->asset_path && $row->asset_path !== $legacy) || $row->effect_key !== 'none') {
                if (! Artwork::url($row->asset_path) || ($last?->source === 'orbit-1.0'
                    && hash_file('sha256', public_path($row->asset_path)) !== $hashes[$entry['path']])) {
                    $this->warn("$label · SKIP missing or modified file");
                    $skipped++;
                    unset($bound[$key]);
                } else {
                    $this->line("$label · preserved");
                    $kept++;
                }

                continue;
            }
            $this->line("$label · $row->asset_path → {$entry['path']}");
            $changed++;
            if ($write) {
                $raw = file_get_contents(base_path(self::ROOT.$entry['path']));
                if (hash('sha256', $raw) !== $hashes[$entry['path']]) {
                    throw new RuntimeException("Source changed: $key");
                }
                $path = Artwork::write($class, $slot, pathinfo($entry['path'], PATHINFO_EXTENSION), $raw);
                Bindings::change($class, 'items', $row, ['asset_path' => $path, 'effect_key' => $entry['effect_key']], 'orbit-1.0');
            }
        }
        $covers = 0;
        foreach ($catalog['covers'] as $cover) {
            $bg = $bound[$cover['background']] ?? null;
            $hero = $bound[$cover['hero']] ?? null;
            $set = $sets->get($cover['group'] === 'ocean' ? 'sea' : $cover['group']);
            if (! $set || ! $bg?->is_active || ! $hero?->is_active || $set->cover_background_item_id || $set->cover_avatar_item_id
                || $class->rows('design_changes')->where(['target' => 'collections', 'target_id' => $set->id, 'source' => 'teacher'])->exists()) {
                $this->line("Cover {$cover['group']} · unchanged");

                continue;
            }
            $this->line("Cover $set->code · $bg->sku + $hero->sku");
            $covers++;
            if ($write) {
                Bindings::change($class, 'collections', $set, ['cover_background_item_id' => $bg->id, 'cover_avatar_item_id' => $hero->id], 'orbit-1.0');
            }
        }
        $this->info("change=$changed preserved=$kept drafts=$missing skipped=$skipped covers=$covers");

        return $skipped ? self::FAILURE : self::SUCCESS;
    }

    private function restore(SchoolClass $class, bool $write): int
    {
        $rows = $class->rows('design_changes')->latest('id')->get()->unique(fn ($r) => "$r->target/$r->target_id");
        $count = $skipped = 0;
        foreach ($rows->where('source', 'orbit-1.0') as $change) {
            $row = $class->rows($change->target)->find($change->target_id);
            $before = json_decode($change->previous_json, true, flags: JSON_THROW_ON_ERROR);
            $after = json_decode($change->next_json, true, flags: JSON_THROW_ON_ERROR);
            if (! $row || array_intersect_key((array) $row, $after) != $after
                || (isset($before['asset_path']) && ! Artwork::url($before['asset_path']))) {
                $this->warn("SKIP $change->target/$change->target_id · changed or missing original");
                $skipped++;

                continue;
            }
            if (($row->channel ?? null) === 'wheel' && $class->rows('wheel_events')->where('status', 'live')->exists()) {
                throw new RuntimeException('Finish the draw before rollback.');
            }
            $count++;
            $this->line("Restore $change->target/$row->id");
            if ($write) {
                Bindings::change($class, $change->target, $row, $before, 'rollback');
            }
        }
        $this->info("restore=$count skipped=$skipped");

        return $skipped ? self::FAILURE : self::SUCCESS;
    }
}

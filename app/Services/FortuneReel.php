<?php

namespace App\Services;

use App\Models\Product;
use Illuminate\Support\Collection;

final class FortuneReel
{
    public const VISIBLE_SLOTS = 7;
    public const TARGET_START_INDEX = 34;

    public function pickUniquePrizes(Collection $products, int $count): Collection
    {
        return $products
            ->map(function (Product $product) {
                $random = random_int(1, PHP_INT_MAX) / PHP_INT_MAX;

                return [
                    'product' => $product,
                    'rank' => log($random) / max(1, (int) $product->quantity),
                ];
            })
            ->sortByDesc('rank')
            ->pluck('product')
            ->take($count)
            ->values();
    }

    public function buildReelItems(Collection $products, Collection $prizes, int $selectedCount): Collection
    {
        $items = collect();
        $beforeCount = self::TARGET_START_INDEX;
        $afterCount = 42;

        for ($i = 0; $i < $beforeCount; $i++) {
            $items->push($this->presentProduct($this->randomProduct($products)));
        }

        foreach ($prizes as $product) {
            $items->push($this->presentProduct($product));
        }

        for ($i = 0; $i < $afterCount; $i++) {
            $items->push($this->presentProduct($this->randomProduct($products)));
        }

        return $items->values();
    }

    public function randomProduct(Collection $products): Product
    {
        return $products->values()->get(random_int(0, $products->count() - 1));
    }

    public function arrowSlotIndexes(int $selectedCount): array
    {
        $center = intdiv(self::VISIBLE_SLOTS, 2);
        $start = $center - intdiv($selectedCount, 2);

        return range($start, $start + $selectedCount - 1);
    }

    public function presentProduct(Product $product): array
    {
        return [
            'id' => $product->id,
            'name' => $product->name,
            'image_url' => $product->image_url,
            'quantity' => $product->quantity,
            'value' => $product->value,
        ];
    }
}

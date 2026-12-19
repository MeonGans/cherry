<?php

namespace App\Http\Controllers;

use App\Models\Product;
use Illuminate\Http\Request;
use App\Services\FortuneReel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FortuneTwoController extends Controller
{
    private const PRIZE_COUNTS = [1, 3, 5];

    public function index(Request $request, FortuneReel $reel)
    {
        $selectedCount = (int) $request->query('prizes', 1);

        if (!in_array($selectedCount, self::PRIZE_COUNTS, true)) {
            $selectedCount = 1;
        }

        $products = Product::where('quantity', '>', 0)->orderBy('name')->get();
        $availableUnique = $products->count();
        $totalQuantity = $products->sum('quantity');
        $totalValue = $products->sum(fn (Product $product) => $product->quantity * $product->value);
        $averageValue = $totalQuantity > 0 ? $totalValue / $totalQuantity : 0;
        $canSpin = $availableUnique >= $selectedCount;
        $prizes = $canSpin ? $reel->pickUniquePrizes($products, $selectedCount) : collect();
        $reelItems = $canSpin ? $reel->buildReelItems($products, $prizes)->map([$reel, 'presentProduct']) : collect();
        $availableCounts = collect(self::PRIZE_COUNTS)
            ->filter(fn (int $count) => $availableUnique >= $count)
            ->values();

        return view('fortune-two', [
            'allowedCounts' => self::PRIZE_COUNTS,
            'availableCounts' => $availableCounts,
            'availableUnique' => $availableUnique,
            'averageValue' => $averageValue,
            'canSpin' => $canSpin,
            'selectedCount' => $selectedCount,
            'prizes' => $prizes->map(fn (Product $product) => $reel->presentProduct($product))->values(),
            'reelItems' => $reelItems,
            'targetStartIndex' => FortuneReel::TARGET_START_INDEX,
            'visibleSlots' => FortuneReel::VISIBLE_SLOTS,
            'arrowSlotIndexes' => $reel->arrowSlotIndexes($selectedCount),
        ]);
    }

    public function catch(Request $request)
    {
        $validated = $request->validate([
            'product_ids' => 'required|array|min:1|max:5',
            'product_ids.*' => 'required|integer|distinct|exists:products,id',
        ]);

        $productIds = array_map('intval', $validated['product_ids']);

        if (!in_array(count($productIds), self::PRIZE_COUNTS, true)) {
            throw ValidationException::withMessages([
                'product_ids' => 'Можна забрати тільки 1, 3 або 5 призів.',
            ]);
        }

        DB::transaction(function () use ($productIds) {
            $products = Product::whereIn('id', $productIds)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($productIds as $productId) {
                $product = $products->get($productId);

                if (!$product || $product->quantity <= 0) {
                    throw ValidationException::withMessages([
                        'product_ids' => 'Один із призів вже недоступний. Запустіть колесо ще раз.',
                    ]);
                }
            }

            foreach ($productIds as $productId) {
                $product = $products->get($productId);
                $product->decrement('quantity');
            }
        });

        return redirect()
            ->route('fortune.two', ['prizes' => count($productIds)])
            ->with('success', 'Призи списано з бази.');
    }
}

<?php

namespace App\Http\Controllers\Stars\Admin;

use App\Services\Stars\ClassAccess;
use App\Services\Stars\GameWeek;
use App\Services\Stars\Offers;
use App\Services\Stars\Shop;
use Illuminate\Http\Request;

final class ShopController
{
    public function index(Request $request)
    {
        $class = ClassAccess::teacher($request);

        return view('stars.admin.shop', [
            'class' => $class, 'students' => $class->rows('students')->pluck('display_name', 'id'),
            'items' => $class->rows('items')->where('channel', 'shop')->orderBy('id')->get()->keyBy('id'),
            'discounts' => $class->rows('discounts')->latest('starts_at')->get(),
            'orders' => $class->rows('order_lines')->latest('id')->get()->groupBy('transaction_id'),
            'collections' => $class->rows('collections')->pluck('name', 'id'),
            'design' => DesignController::catalog($class),
        ]);
    }

    public function games(Request $request)
    {
        $class = ClassAccess::teacher($request);

        return view('stars.admin.games', [
            'class' => $class,
            'weeks' => $class->rows('game_weeks')->latest('week_start')->get(),
        ]);
    }

    private function done(Request $request, array $result)
    {
        return $request->expectsJson() ? $result : redirect()->route($request->routeIs('stars.week') ? 'stars.games' : 'stars.shop')->with('success', 'Збережено');
    }

    public function refund(Request $request, int $order, Shop $shop)
    {
        return $this->done($request, $shop->refund($request, $order));
    }

    public function price(Request $request, int $item)
    {
        return $this->done($request, Offers::price($request, $item));
    }

    public function discount(Request $request)
    {
        return $this->done($request, Offers::schedule($request));
    }

    public function week(Request $request)
    {
        return $this->done($request, GameWeek::plan($request));
    }
}

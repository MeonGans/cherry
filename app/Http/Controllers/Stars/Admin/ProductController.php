<?php

namespace App\Http\Controllers\Stars\Admin;

use App\Models\Stars\Product;
use App\Services\Stars\Actions;
use App\Services\Stars\ClassAccess;
use App\Services\Stars\StarsClock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;

final class ProductController
{
    public function index(Request $request)
    {
        $class = ClassAccess::teacher($request);
        $event = $request->filled('event') ? $class->rows('wheel_events')->find($request->integer('event')) ?? abort(404) : null;

        return view('stars.admin.products', [
            'class' => $class, 'products' => Product::catalog($class)->get(), 'event' => $event,
        ]);
    }

    public function store(Request $request)
    {
        return $this->save($request, null);
    }

    public function update(Request $request, int $product)
    {
        return $this->save($request, $product);
    }

    private function save(Request $request, ?int $id)
    {
        ClassAccess::teacher($request);
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'value' => 'required|numeric|min:0|max:999999.99',
            'quantity' => 'required|integer|min:0|max:2147483647',
            'version' => $id === null ? 'prohibited' : 'required|integer|min:1',
            'image' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:4096',
        ]);
        $file = $request->file('image');
        unset($data['image']);
        if ($file) {
            $directory = config('stars.lab') ? 'assets/stars-test/products/' : 'assets/stars/products/';
            $data['image_path'] = $directory.hash_file('sha256', $file->getRealPath()).'.'.$file->extension();
        }

        $result = Actions::run($request, 'products.save', ['product_id' => $id] + $data, function ($class) use ($id, $file, $data) {
            $product = $id === null ? new Product : Product::catalog($class)->lockForUpdate()->find($id) ?? abort(404);
            abort_if($id !== null && (int) $data['version'] !== $product->version, 409);
            abort_if($data['quantity'] < ($product->reserved ?? 0), 422, 'stock_shortage');
            if ($file) {
                // Immutable images keep already recorded reel snapshots usable after edits.
                $target = public_path($data['image_path']);
                File::ensureDirectoryExists(dirname($target));
                if (! is_file($target) && ! File::copy($file->getRealPath(), $target)) {
                    throw new \RuntimeException('Cannot store Stars product image.');
                }
                $product->image_path = $data['image_path'];
            }
            $before = $product->quantity ?? 0;
            $product->class_id = $class->class_id;
            $product->name = $data['name'];
            $product->quantity = (int) $data['quantity'];
            $product->value = $data['value'];
            $product->version = ($product->version ?? 0) + 1;
            $product->save();
            if ($id !== null) {
                $class->rows('wheel_prizes')->where('kind', 'physical')->where('native_prize_key', (string) $id)
                    ->whereIn('event_id', $class->rows('wheel_events')->whereIn('status', ['draft', 'planned'])->select('id'))
                    ->update(['label' => mb_substr($product->name, 0, 160), 'updated_at' => StarsClock::now()]);
            }

            return ['product_id' => $product->id, 'version' => $product->version, 'before' => $before, 'after' => $product->quantity];
        });

        return $request->expectsJson() ? response()->json($result) :
            redirect()->route('stars.products', $request->only('event'))->with('success', 'Товар збережено.');
    }
}

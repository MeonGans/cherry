@extends('stars.admin.layout')
@section('content')
<div class="flex items-center justify-between gap-2">
    <a class="btn" href="{{ route('stars.wheel', ['event'=>$event?->id]) }}">← {{ $event?->name ?? 'Колесо фортуни' }}</a>
    <span class="badge">Доступно {{ $products->sum('quantity') - $products->sum('reserved') }} з {{ $products->sum('quantity') }}</span>
</div>
<section class="panel space-y-3">
    <h2>Новий товар</h2>
    @include('stars.admin.product-form', ['product'=>null])
</section>
<section class="panel space-y-3">
    <h2>Склад класу · {{ $products->count() }} позицій</h2>
    <p>Загальна кількість включає резерв усіх незавершених заходів. Після виграшу товар списується одразу. Назви призів у розпочатих розіграшах зберігаються.</p>
    @if($products->isNotEmpty())
        <input type="search" class="form-input max-w-md" placeholder="Пошук товару" data-table-search="#catalog">
        <div class="table-responsive">
            <table id="catalog">
                <thead><tr><th>Товар</th><th>Усього</th><th>У резерві</th><th>Доступно</th><th>Цінність</th></tr></thead>
                <tbody>
                @foreach($products as $product)
                    <tr>
                        <td>
                            <details>
                                <summary><img src="{{ $product->thumbnail_url }}" alt=""> {{ $product->name }} · Редагувати</summary>
                                @include('stars.admin.product-form')
                            </details>
                        </td>
                        <td>{{ $product->quantity }}</td>
                        <td>{{ $product->reserved }}</td>
                        <td><strong>{{ $product->quantity - $product->reserved }}</strong></td>
                        <td>{{ number_format($product->value,2,',',' ') }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>
@endsection

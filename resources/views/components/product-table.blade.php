@props(['bulk' => false, 'camp' => false])
<div class="mb-5 flex flex-wrap items-center justify-between gap-3">
    <input
        type="search"
        class="form-input max-w-md"
        placeholder="Пошук товару"
        data-table-search="#products-table"
    >
    @if($bulk)
        <button type="submit" form="bulk-update-products" class="btn btn-primary">
            Зберегти всі товари
        </button>
    @endif
</div>

<div class="table-responsive">
    <table id="products-table" class="table-hover table">
        <thead>
        @if($camp)
        <tr>
            <th class="w-20">#</th>
            <th>Товар</th>
            <th class="w-40">Кількість</th>
            <th class="w-40">Цінність</th>
            <th class="w-64 text-right">Дії</th>
        </tr>
        @else
        <tr><th>Товар або приз</th><th>На старті</th><th>Залишок</th><th>Змінити залишок</th></tr>
        @endif
        </thead>
        <tbody>
        {{ $slot }}
        </tbody>
    </table>
</div>

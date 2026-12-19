<form class="flex gap-3 items-end" method="post" enctype="multipart/form-data"
      action="{{ $product ? route('stars.products.update', $product) : route('stars.products.store') }}">
    @include('stars.admin.key')
    @if($event)<input type="hidden" name="event" value="{{ $event->id }}">@endif
    @if($product)
        @method('PUT')
        <input type="hidden" name="version" value="{{ $product->version }}">
    @endif
    <label>Назва<input class="form-input" required name="name" maxlength="255" value="{{ $product?->name }}"></label>
    <label>Усього<input class="form-input w-20" required type="number" min="{{ $product->reserved ?? 0 }}" max="2147483647" name="quantity" value="{{ $product->quantity ?? 1 }}"></label>
    <label>Цінність<input class="form-input w-20" required type="number" min="0" max="999999.99" step="0.01" name="value" value="{{ $product->value ?? 0 }}"></label>
    <label>Зображення до 4 МБ<input class="form-input" type="file" name="image" accept="image/png,image/jpeg,image/webp"></label>
    <button class="btn btn-primary">{{ $product ? 'Зберегти' : 'Додати товар' }}</button>
</form>

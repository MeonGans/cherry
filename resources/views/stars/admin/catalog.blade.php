@php
    $channels = ['starter'=>'Старт', 'shop'=>'Магазин', 'wheel'=>'Колесо', 'achievement'=>'Досягнення'];
    $slots = ['avatar'=>'Аватар','frame'=>'Рамка','background'=>'Фон'];
@endphp
<script>window.starsCatalog = {{ Illuminate\Support\Js::from($design) }};</script>
<section id="designer" class="panel space-y-3">
    <div class="flex gap-2">
        <button class="btn" id="sets">Колекції</button>
        <button class="btn" id="items">Предмети</button>
        <button class="btn btn-primary" id="create">+ Створити</button>
        <a class="btn" href="{{ route('stars.appearance') }}">Оформлення класу</a>
    </div>
    <div id="filters" class="flex gap-2">
        <input id="find" type="search" aria-label="Пошук" placeholder="Назва, код або SKU">
        <select aria-label="Колекція" id="bySet"><option value="">Усі колекції</option>
            @foreach($design['sets'] as $set)<option value="{{ $set->id }}">{{ $set->name }}</option>@endforeach
        </select>
        <select aria-label="Канал" id="byChannel"><option value="">Усі канали</option>
            @foreach($channels as $key=>$title)<option value="{{ $key }}">{{ $title }}</option>@endforeach
        </select>
        <select aria-label="Слот" id="bySlot"><option value="">Усі слоти</option>
            @foreach($slots as $key=>$title)<option value="{{ $key }}">{{ $title }}</option>@endforeach
        </select>
        <select aria-label="Стан" id="byState"><option value="">Усі стани</option><option value="1">Активні</option><option value="0">Приховані</option></select>
    </div>
    <div class="design-grid">
        <div id="catalogRows"></div>
        <div id="editors">
            <p id="placeholder">Виберіть запис або створіть новий.</p>
            @foreach(['collection'=>'Колекція','item'=>'Предмет'] as $type=>$title)
                <form class="design-form" method="post" action="{{ route('stars.design.'.$type) }}" enctype="multipart/form-data" id="{{ $type }}Editor" hidden>
                    @include('stars.admin.key')
                    <input name="id" type="hidden"><input name="design_version" type="hidden" value="0">
                    <h2>{{ $title }} <span class="code badge"></span></h2>
                    <label>Назва<input required name="name" maxlength="120"></label>
                    @if($type==='collection')
                        <label>Тип<select name="kind">
                            <option value="permanent">Постійна</option><option value="seasonal">Сезонна</option>
                            <option value="starter">Стартова</option><option value="wheel">Колесо</option><option value="achievement">Досягнення</option>
                        </select></label>
                        <div class="flex gap-2">
                            <label>Початок · Київ<input type="datetime-local" name="starts_at"></label>
                            <label>Завершення · Київ<input type="datetime-local" name="ends_at"></label>
                        </div>
                        <label>Фон картки<select name="cover_background_item_id"></select></label>
                        <label>Герой праворуч<select name="cover_avatar_item_id"></select></label>
                        <p id="coverWarning" class="text-danger"></p>
                        <div class="orbit" data-theme="night"><div id="coverPreview"></div></div>
                        <div id="chest" class="flex gap-2 items-center" hidden>
                            <img width="76" src="/assets/stars/ui/chest_winter.png" alt=""><b></b>
                        </div>
                    @else
                        <input type="hidden" name="price_version" value="0">
                        <label>Колекція<select required name="collection_id">
                            @foreach($design['sets'] as $set)<option value="{{ $set->id }}">{{ $set->name }}</option>@endforeach
                        </select></label>
                        <div class="flex gap-2">
                            <label>Слот<select name="slot">@foreach($slots as $key=>$label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select></label>
                            <label>Канал<select name="channel">@foreach($channels as $key=>$label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select></label>
                            <label>Ціна ★<input type="number" name="base_price" min="1" max="1000000"></label>
                        </div>
                        <label>Ефект<select name="effect_key">
                            @foreach(['none'=>'Без руху','stars'=>'Зорі','water'=>'Вода','dust'=>'Пил','mars'=>'Марс','forest'=>'Світлячки','neon'=>'Неон','bubbles'=>'Бульбашки','aurora'=>'Сяйво'] as $key=>$title)
                                <option value="{{ $key }}">{{ $title }}</option>
                            @endforeach
                        </select></label>
                        <b id="owners"></b>
                        <label><span id="fileLabel"></span><input name="artwork" type="file" accept=".png,.webp"></label>
                        <label hidden><input type="checkbox" name="restore_graphic" value="1"> Повернути попередню графіку</label>
                        <img id="checker" alt="Вигляд файлу" hidden>
                        <div class="orbit" data-theme="night"><div id="tryFirst"></div><div id="trySecond"></div></div>
                    @endif
                    <label>Стан<select name="is_active"><option value="0">Приховано · чернетка</option><option value="1">Опубліковано</option></select></label>
                    <p role="alert" class="text-danger"></p>
                    <div class="flex gap-2">
                        <button class="btn btn-primary">Зберегти</button>
                        <button type="button" class="btn hide">Приховати</button>
                        <button type="button" class="btn cancel">Скасувати</button>
                    </div>
                </form>
            @endforeach
        </div>
    </div>
</section>

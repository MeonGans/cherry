@extends('stars.admin.layout')
@section('content')
<script>window.starsCatalog = {{ Illuminate\Support\Js::from($design) }};</script>
<div class="flex gap-2"><a class="btn" href="{{ route('stars.settings') }}">‹ Налаштування</a><a class="btn" href="{{ route('stars.shop') }}">Каталог</a></div>
<section class="panel design-grid">
    <form class="design-form" id="appearanceEditor" action="{{ route('stars.design.publish') }}" method="post" enctype="multipart/form-data">
        @include('stars.admin.key')
        <input type="hidden" name="version" value="{{ $current['version'] }}">
        <h2>{{ $class->name }} · Версія {{ $current['version'] }}</h2>
        @if($current['version'])
            <p>Автор №{{ $current['updated_by'] }} · {{ \Carbon\CarbonImmutable::parse($current['created_at'],'UTC')->tz(\App\Services\Stars\StarsClock::kyiv())->format('d.m.Y H:i') }}</p>
        @endif
        <label>Тема<select name="theme_key">
            @foreach(\App\Services\Stars\Design\Appearance::THEMES as $key=>$name)
                <option value="{{ $key }}" @selected($current['theme_key']===$key)>{{ $name }}</option>
            @endforeach
        </select></label>
        <label>Привітання<select name="welcome_enabled"><option value="0">Вимкнено</option><option value="1" @selected($current['welcome_enabled'])>Увімкнено</option></select></label>
        <label>Заголовок<input name="welcome_title" maxlength="36" value="{{ $current['welcome_title'] }}" placeholder="Привіт!"></label>
        <label>Підпис<input name="welcome_text" maxlength="80" value="{{ $current['welcome_text'] }}"></label>
        <p>Для заголовка можна використати {name} у називному відмінку. Для звертання підійде «Привіт!».</p>
        <label>Ілюстрація · WebP 1600 × 800 до 1 МіБ<input type="file" name="artwork" accept=".webp" data-current="{{ $current['welcome_path'] ? '/'.$current['welcome_path'] : '' }}"></label>
        <label><input type="checkbox" name="remove" value="1"> Прибрати ілюстрацію</label>
        <div class="flex gap-2">
            <label>Початок · Київ<input type="datetime-local" name="starts_at" value="{{ $current['starts_at'] }}"></label>
            <label>Завершення · Київ<input type="datetime-local" name="ends_at" value="{{ $current['ends_at'] }}"></label>
        </div>
        <p role="alert" class="text-danger"></p>
        <div class="flex gap-2">
            <button type="button" class="btn" id="review">Переглянути</button>
            <button class="btn btn-primary" id="publish" hidden>Опублікувати для {{ $class->name }}</button>
            <button type="button" class="btn cancel">Скасувати</button>
            @if($current['version'])<button class="btn" name="restore" value="1">Повернути попереднє оформлення</button>@endif
        </div>
    </form>
    <div class="space-y-3">
        <h2>Попередній перегляд</h2>
        <div class="flex gap-2" id="screens">
            <button class="btn" data-screen="home">Головна</button>
            <button class="btn" data-screen="account">Профіль</button>
            <button class="btn" data-screen="shop">Магазин</button>
        </div>
        <div class="orbit" id="sample" data-theme="night"></div>
    </div>
</section>
@endsection

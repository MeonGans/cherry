@extends('stars.admin.layout')
@section('page-title', 'Stars · Токен HUMAN')
@section('content')
    <div class="panel">
        <h1 class="text-xl font-bold">Скопіюйте токен у розширення HUMAN</h1>
        <p class="my-4">Це єдиний показ. Токен діє 30 днів або до відкликання.</p>
        <input aria-label="Токен HUMAN" class="form-input" readonly onclick="this.select()" value="{{ $token }}" autocomplete="off">
        <a class="btn btn-primary mt-4" href="{{ route('stars.settings') }}">Готово</a>
    </div>
@endsection

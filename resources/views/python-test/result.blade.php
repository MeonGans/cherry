@extends('python-test.layout')

@section('title', 'Результат · Тест з Python')

@section('content')
    <main class="panel result">
        <img src="{{ asset('assets/python-test/python.png') }}" width="198" height="132" alt="">
        <h1>Тест завершено!</h1>
        <p>Правильних відповідей <strong>{{ $result->score }} із {{ $result->total }}</strong></p>
        <div class="score">{{ str_replace('.', ',', $result->grade) }} <span>/ 12</span></div>
        <p class="saved">
            <svg class="icon" aria-hidden="true" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><path d="m7 12 3 3 7-7"/></svg>
            Результат збережено
        </p>
        <a href="{{ route('python-test.index') }}" class="primary">На початок</a>
    </main>
    <script>
        try { sessionStorage.removeItem('python-test-{{ $result->attempt_id }}'); } catch {}
    </script>
@endsection

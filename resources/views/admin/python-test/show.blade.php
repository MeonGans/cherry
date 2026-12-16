@extends('layouts.app')

@section('title', 'Відповіді на тест з Python · CHERRY CAMP')
@section('page-title', 'Тестування · 9 клас')

@push('styles')
    <style>
        .python-review { overflow-wrap: anywhere; }
        .python-review dd { white-space: pre-wrap; }
        .python-review li + li { border-top: 1px solid #888ea83d; }
        .python-review .is-correct { background: #ddf5f0; color: #09624a; }
        .python-review .is-incorrect { background: #ffeded; color: #aa2631; }
    </style>
@endpush

@section('content')
    <div class="python-review" x-data="{ errorsOnly: false }">
        <div class="mb-5 flex flex-wrap items-center justify-between gap-3">
            <h1 class="text-2xl font-bold text-black dark:text-white">Відповіді на тест з Python</h1>
            <a href="{{ route('admin.python-test.index', request()->only('school_class', 'subgroup', 'page')) }}"
               class="btn btn-outline-primary">До результатів</a>
        </div>

        <div class="panel mb-5 flex flex-wrap items-center justify-between gap-4">
            <div>
                <h2 class="text-xl font-bold text-black dark:text-white">{{ $result->student_name }}</h2>
                <p class="mt-1">
                    {{ $result->school_class }} · Підгрупа {{ $result->subgroup }} ·
                    {{ $result->created_at->timezone('Europe/Kyiv')->format('d.m.Y H:i') }} (Київ)
                </p>
            </div>
            <dl class="flex flex-wrap gap-6">
                <div>
                    <dt>Тривалість</dt>
                    <dd class="text-xl font-bold text-black dark:text-white">{{ $result->duration }}</dd>
                </div>
                <div>
                    <dt>Правильні відповіді</dt>
                    <dd class="text-xl font-bold text-black dark:text-white">{{ $result->score }} / {{ $result->total }}</dd>
                </div>
                <div>
                    <dt>Оцінка</dt>
                    <dd class="text-xl font-bold text-black dark:text-white">{{ str_replace('.', ',', $result->grade) }} / 12</dd>
                </div>
            </dl>
        </div>

        <section class="panel">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h2 class="text-lg font-bold text-black dark:text-white">Запитання й відповіді</h2>
                @if($result->score < $result->total)
                    <label class="flex cursor-pointer items-center gap-2">
                        <input type="checkbox" class="form-checkbox" x-model="errorsOnly">
                        Лише помилки ({{ $result->total - $result->score }})
                    </label>
                @endif
            </div>
            <ol>
                @foreach($result->answers as $answer)
                    @php($isCorrect = $answer['selected'] === $answer['correct'])
                    <li class="py-5" @if($isCorrect) x-show="!errorsOnly" @endif>
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h3 class="text-base font-bold text-black dark:text-white">
                                {{ $loop->iteration }}. {{ $answer['question'] }}
                            </h3>
                            <span class="badge {{ $isCorrect ? 'is-correct' : 'is-incorrect' }}">
                                {{ $isCorrect ? 'Правильно' : 'Помилка' }}
                            </span>
                        </div>
                        @if($answer['code'] !== null)
                            <pre class="mt-3 overflow-x-auto rounded bg-black p-3 text-white"><code>{{ $answer['code'] }}</code></pre>
                        @endif
                        <dl class="mt-3 grid gap-3 sm:grid-cols-2">
                            <div>
                                <dt>Вибрана відповідь</dt>
                                <dd class="mt-1 font-bold text-black dark:text-white">{{ $answer['selected'] }}</dd>
                            </div>
                            @unless($isCorrect)
                                <div>
                                    <dt>Правильна відповідь</dt>
                                    <dd class="mt-1 font-bold text-black dark:text-white">{{ $answer['correct'] }}</dd>
                                </div>
                            @endunless
                        </dl>
                    </li>
                @endforeach
            </ol>
        </section>
    </div>
@endsection

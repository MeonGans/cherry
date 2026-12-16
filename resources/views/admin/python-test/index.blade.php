@extends('layouts.app')

@section('title', 'Результати тесту з Python · CHERRY CAMP')
@section('page-title', 'Тестування · 9 клас')

@push('styles')
    <style>
        .python-results td:first-child { overflow-wrap: anywhere; min-width: 9rem; }
        .python-filters select { min-width: 10rem; padding-right: 2rem; }
        @media (max-width: 820px) {
            .python-filters > div { flex: 1 1 10rem; }
            .python-results thead { display: none; }
            .python-results tbody tr {
                display: grid;
                grid-template-columns: repeat(2, minmax(0, 1fr));
                align-items: center;
                gap: 12px;
                padding: 16px 0;
            }
            .python-results td { padding: 0; }
            .python-results td:first-child { grid-column: 1 / -1; font-size: 1rem; }
            .python-results td[data-label]::before {
                content: attr(data-label);
                display: block;
                font-size: .8rem;
                font-weight: 400;
            }
        }
    </style>
@endpush

@section('content')
    <div class="mb-6 flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-2xl font-bold text-black dark:text-white">Результати тесту з Python</h1>
            <p class="mt-1">Завершених спроб — {{ $results->total() }}</p>
        </div>
        <a href="{{ route('python-test.index') }}" target="_blank" rel="noopener" class="btn btn-primary">
            Відкрити тест ↗
        </a>
    </div>

    <div class="panel">
        <form method="get" action="{{ route('admin.python-test.index') }}" class="python-filters mb-5 flex flex-wrap items-end gap-3">
            <div>
                <label for="school_class">Клас</label>
                <select id="school_class" name="school_class" class="form-select">
                    <option value="">Усі класи</option>
                    @foreach($classes as $class)
                        <option value="{{ $class }}" @selected(($filters['school_class'] ?? null) === $class)>{{ $class }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="subgroup">Підгрупа</label>
                <select id="subgroup" name="subgroup" class="form-select">
                    <option value="">Усі підгрупи</option>
                    @foreach($subgroups as $subgroup)
                        <option value="{{ $subgroup }}" @selected(($filters['subgroup'] ?? null) == $subgroup)>{{ $subgroup }}</option>
                    @endforeach
                </select>
            </div>
            <button type="submit" class="btn btn-primary">Показати</button>
            @if($filters)
                <a class="btn btn-outline-primary" href="{{ route('admin.python-test.index') }}">Скинути фільтри</a>
            @endif
        </form>

        @if($errors->any())
            <p class="mb-5 text-danger" role="alert">{{ $errors->first() }}</p>
        @endif

        <div class="table-responsive">
            <table class="python-results table-hover">
                <thead>
                <tr>
                    <th scope="col">Ім’я</th>
                    <th scope="col">Клас</th>
                    <th scope="col">Підгрупа</th>
                    <th scope="col">Правильні відповіді</th>
                    <th scope="col">Оцінка</th>
                    <th scope="col">Тривалість</th>
                    <th scope="col">Завершено (Київ)</th>
                    <th scope="col">Деталі</th>
                </tr>
                </thead>
                <tbody>
                @forelse($results as $result)
                    <tr>
                        <td class="font-bold text-black dark:text-white">{{ $result->student_name }}</td>
                        <td data-label="Клас">{{ $result->school_class }}</td>
                        <td data-label="Підгрупа">{{ $result->subgroup }}</td>
                        <td data-label="Правильні відповіді">{{ $result->score }} / {{ $result->total }}</td>
                        <td data-label="Оцінка" class="whitespace-nowrap font-bold">{{ str_replace('.', ',', $result->grade) }} / 12</td>
                        <td data-label="Тривалість" class="whitespace-nowrap">{{ $result->duration }}</td>
                        <td data-label="Завершено (Київ)">{{ $result->created_at->timezone('Europe/Kyiv')->format('d.m.Y H:i') }}</td>
                        <td>
                            <a class="btn btn-sm btn-outline-primary"
                               href="{{ route('admin.python-test.show', ['result' => $result, ...$filters, 'page' => request('page')]) }}"
                               aria-label="Відповіді · {{ $result->student_name }}">Відповіді</a>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="py-6">
                            {{ $filters ? 'За вибраними фільтрами немає результатів.' : 'Ще ніхто не завершив тест.' }}
                        </td>
                    </tr>
                @endforelse
                </tbody>
            </table>
        </div>

        @if($results->hasPages())
            <nav aria-label="Сторінки результатів" class="mt-5 flex flex-wrap items-center justify-center gap-3">
                @if($results->previousPageUrl())
                    <a href="{{ $results->previousPageUrl() }}" rel="prev" class="btn btn-sm btn-outline-primary">Попередня</a>
                @endif
                <span>Сторінка {{ $results->currentPage() }} з {{ $results->lastPage() }}</span>
                @if($results->nextPageUrl())
                    <a href="{{ $results->nextPageUrl() }}" rel="next" class="btn btn-sm btn-outline-primary">Наступна</a>
                @endif
            </nav>
        @endif
    </div>
@endsection

@extends('stars.admin.layout')
@section('content')
<section class="panel space-y-3">
    <h1 class="text-xl font-bold">Звірка HUMAN</h1>
    <p>ID класу {{ $class->class_id }} · список {{ $class->roster_version }} · курси {{ $term->config_version }} · знімок {{ $term->sync_version }}</p>
    @if($recent->isNotEmpty())
        <details><summary>Останні звірки</summary>
            @foreach($recent as $item)
                <p><a class="text-primary" href="{{ route('stars.learning', ['run' => $item->id]) }}">№{{ $item->id }} · {{ \Carbon\Carbon::parse($item->received_at, 'UTC')->tz(\App\Services\Stars\StarsClock::kyiv())->format('d.m.Y H:i') }}</a></p>
            @endforeach
        </details>
    @endif
    <a href="{{ route('stars.settings') }}">Керувати токеном HUMAN →</a>
    <form method="post" action="{{ route('stars.file') }}" enctype="multipart/form-data" class="flex flex-wrap gap-3">
        @csrf
        <input type="file" name="file" aria-label="Знімок HUMAN" accept=".json" required>
        <button class="btn btn-primary">Синхронізувати з JSON</button>
    </form>
    <p>Коли в учня вперше з’явиться тематична оцінка з курсу класу, Stars додасть курс і підгрупу під час повної звірки.</p>
    <p>Після першої публікації повний знімок автоматично зарахує додатну різницю.</p>
    <details><summary>Курси й усі їхні підгрупи</summary>
        @foreach($courses as $course)
            <form class="flex items-center justify-between gap-2 py-2" method="post" action="{{ route('stars.toggle', $course->id) }}">
                @include('stars.admin.key')
                @method('PUT')
                <input type="hidden" name="config_version" value="{{ $term->config_version }}">
                <input type="hidden" name="is_enabled" value="{{ (int)!$course->is_enabled }}">
                <span>{{ $course->title }} · {{ $course->course_code }}</span>
                <button class="btn btn-sm btn-outline-primary">{{ $course->is_enabled ? 'Вимкнути' : 'Увімкнути' }}</button>
            </form>
        @endforeach
    </details>
</section>
@if($run)
    <section class="panel space-y-3">
        <h2 class="text-lg font-bold">Знімок №{{ $run->id }} · {{ ['preview'=>'попередній перегляд','review'=>'потрібна звірка','applied'=>'опрацьовано','superseded'=>'замінено'][$run->status] }}</h2>
        <p>UUID <code>{{ $run->run_uuid }}</code> · список {{ $run->roster_version }} · курси {{ $run->config_version }} · версія знімка {{ $summary['sync_version'] }}</p>
        <p>{{ $summary['reason'] ?? '' }} Оцінок · {{ $summary['numeric'] }}. Розраховано · {{ $summary['total'] }} ⭐. На перевірці · {{ $summary['review_count'] }}.</p>
        @if(!empty($summary['added_courses']))
            <details open>
                <summary>Додані курси учнів · {{ count($summary['added_courses']) }}</summary>
                @foreach($summary['added_courses'] as $link)
                    <p>{{ $students[$link['student_id']]->full_name ?? 'Неактивний учень' }} · {{ $link['title'] }} · {{ $link['course_code'] }}@if($link['subgroup'] !== '') · підгрупа {{ $link['subgroup'] }}@endif</p>
                @endforeach
            </details>
        @endif
        @if(count($preview) && count($preview) === $students->count())
            <p>База {{ $preview->sum('base_points') }} · прогрес {{ $preview->sum('progress_points') }} · серії {{ $preview->sum('streak_points') }}</p>
        @endif
        @foreach($preview as $row)
            @php($detail = json_decode($row->breakdown_json, true))
            <details>
                <summary>{{ $students[$row->student_id]->full_name ?? 'Неактивний учень' }} · {{ $detail['numeric'] }} оц. · {{ $row->base_points }} + {{ $row->progress_points }} + {{ $row->streak_points }} = {{ $detail['total'] }} ⭐ ({{ sprintf('%+d', $row->diff) }})</summary>
                @include('stars.admin.detail')
            </details>
        @endforeach
        @if($run->status === 'preview')
            <form method="post" action="{{ route('stars.publish', $run->id) }}">
                @include('stars.admin.key')
                <label><input type="checkbox" required> Звірено всіх учнів ({{ count($preview) }}/{{ $students->count() }}), курси та порядок оцінок</label>
                <button class="btn btn-primary mt-3">Опублікувати {{ $summary['total'] }} ⭐</button>
            </form>
        @endif
    </section>
@endif

@endsection

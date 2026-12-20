@extends('stars.admin.layout')
@section('content')
<section class="panel space-y-3" style="border-top:4px solid #e9a321">
    <h2>РЕПЕТИЦІЯ · {{ $row->name }}</h2>
    <p>Один тестовий квиток. Використовуємо номер першого доступного квитка учня або Т-1, якщо квитків немає. Приз обирається з доступного фонду без списань і нарахувань.</p>
    <p>Тільки вибраний учень побачить тест у «Моїх квитках» після оновлення. Репетиція зникне через годину без дій ведучого.</p>
    @if(!$run)
        <form method="post" action="{{ route('stars.rehearsal.update',[$row->id,'start']) }}" class="space-y-3">
            @csrf
            <label>Учасник
                <select class="form-select" name="student_id" required>
                    <option value="">Виберіть учня</option>
                    @foreach($students as $id => $name)
                        <option value="{{ $id }}">{{ $name }}</option>
                    @endforeach
                </select>
            </label>
            <button class="btn btn-primary">Почати репетицію</button>
        </form>
    @elseif($run['event'] !== $row->id)
        <a class="btn" href="{{ route('stars.rehearsal',$run['event']) }}">Перейти до активної репетиції іншого заходу</a>
    @else
        <h3>{{ $students[$run['student']] ?? 'Учасник недоступний' }} · №{{ $run['ticket']['number'] }}</h3>
        <a class="btn btn-outline-primary" target="_blank" rel="noopener" href="{{ route('stars.rehearsal.screen',$row->id) }}">Відкрити проєктор репетиції ↗</a>
        @if($run['result'])
            <p>
                @isset($run['result']['thumbnail'])<img width="64" height="64" src="{{ $run['result']['thumbnail'] }}" alt="">@endisset
                Тестовий виграш · <strong>{{ $run['result']['label'] }}</strong>
                @isset($run['result']['unit']) · {{ $run['result']['unit'] }} @endisset
            </p>
        @endif
        @if($run['phase'] === 'spin')<p>Дочекайтеся завершення анімації на проєкторі. Після підтвердження учень зможе побачити результат.</p>@endif
        @if($run['phase'] === 'claim')<p>Тестову видачу підтверджено.</p>@endif
        @php
            $next = match($run['phase']) {
                'ready' => ['spin', 'Крутити тестове колесо'],
                'spin' => ['shown', 'Показано на проєкторі'],
                'shown' => ['claim', 'Підтвердити тестову видачу'],
                default => null,
            };
        @endphp
        <div class="flex flex-wrap gap-3">
            @foreach(array_filter([$next, ['finish','Завершити репетицію']]) as [$step,$label])
                <form method="post" action="{{ route('stars.rehearsal.update',[$row->id,$step]) }}">
                    @csrf
                    <input type="hidden" name="run" value="{{ $run['id'] }}">
                    <button class="btn {{ $step === 'finish' ? '' : 'btn-primary' }}">{{ $label }}</button>
                </form>
            @endforeach
        </div>
    @endif
</section>
<a href="{{ route('stars.wheel',['event'=>$row->id]) }}">← До реального колеса</a>
@endsection

@extends('python-test.layout')

@section('title', 'Запитання · Тест з Python')

@section('content')
    <main class="quiz">
        <aside class="panel tracker" hidden>
            <div class="student">
                <strong>{{ $student['student_name'] }}</strong>
                <span>{{ $student['school_class'] }} · Підгрупа {{ $student['subgroup'] }}</span>
            </div>
            <div class="counter">
                <span>Відповідей</span>
                <strong><span id="answered">0</span> / {{ count($questions) }}</strong>
            </div>
            <progress id="progress" value="0" max="{{ count($questions) }}" aria-label="Кількість відповідей"></progress>
            <details open>
                <summary>Усі запитання</summary>
                <nav class="numbers" aria-label="Перейти до запитання">
                    @foreach($questions as $question)
                        <button type="button">{{ $loop->iteration }}</button>
                    @endforeach
                </nav>
            </details>
        </aside>
        <form class="panel exam" method="post" action="{{ route('python-test.submit') }}" autocomplete="off">
            @csrf
            <input type="hidden" name="attempt_id" value="{{ $attemptId }}">
            @if($errors->any())
                <p role="alert" class="error">Вибери по одній відповіді на кожне запитання.</p>
            @endif
            @foreach($questions as $i => $question)
                <section class="question" aria-labelledby="title-{{ $i }}">
                    <p class="subject">Запитання {{ $loop->iteration }} із {{ count($questions) }}</p>
                    <h1 id="title-{{ $i }}" tabindex="-1">{{ $question['question'] }}</h1>
                    @if($question['code'] !== null)
                        <pre><code>{{ $question['code'] }}</code></pre>
                    @endif
                    <fieldset>
                        <legend>Вибери одну відповідь</legend>
                        @foreach($question['options'] as $k => $option)
                            <label class="option">
                                <input type="radio" name="answers[{{ $i }}]" value="{{ $k }}"
                                       @checked(old("answers.$i") === (string) $k) required>
                                <span><b aria-hidden="true">{{ ['А', 'Б', 'В', 'Г'][$k] }}</b><span>{{ $option }}</span></span>
                            </label>
                        @endforeach
                    </fieldset>
                </section>
            @endforeach
            <div class="actions">
                <button type="button" class="secondary" id="back" hidden>
                    <svg class="icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M21 12H4m7-7-7 7 7 7"/></svg>
                    Назад
                </button>
                <button type="button" class="primary" id="next" hidden>
                    Далі
                    <svg class="icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M3 12h17m-7-7 7 7-7 7"/></svg>
                </button>
                <button type="submit" class="primary" id="finish">Завершити тест</button>
            </div>
        </form>
        <dialog class="panel" id="confirm" aria-labelledby="confirm-heading">
            <h2 id="confirm-heading">Завершити тест?</h2>
            <p>Після надсилання змінити відповіді вже не вийде.</p>
            <form method="dialog" class="actions">
                <button class="secondary" value="cancel" autofocus>Назад</button>
                <button class="primary" value="send">Надіслати</button>
            </form>
        </dialog>
    </main>
    <script src="{{ asset('assets/python-test/test.js') }}"></script>
@endsection

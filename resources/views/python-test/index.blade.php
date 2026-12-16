@extends('python-test.layout')

@section('content')
    <main class="landing">
        <section class="intro">
            <p class="subject">
                <svg class="icon" aria-hidden="true" viewBox="0 0 24 24"><path d="m6 7-5 5 5 5M18 7l5 5-5 5M14 4l-4 16"/></svg>
                Інформатика <span>·</span> 9 клас
            </p>
            <h1>Тест з <em>Python</em></h1>
            <p class="topics">Списки, пошук, сортування та рядки</p>
            <div class="facts">
                <span>
                    <svg class="icon" aria-hidden="true" viewBox="0 0 24 24">
                        <rect x="8" y="2" width="8" height="5" rx="1.5"/><path d="M8 4.5H6a2 2 0 0 0-2 2V20a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V6.5a2 2 0 0 0-2-2h-2M8 12h8m-8 5h5"/>
                    </svg>{{ $total }} запитання
                </span>
                <span>
                    <svg class="icon" aria-hidden="true" viewBox="0 0 24 24">
                        <path d="M7 3h10v6a5 5 0 0 1-10 0V3Zm0 2H3v2a5 5 0 0 0 5 5m9-7h4v2a5 5 0 0 1-5 5m-4 2v4m-4 3h8m-6-3h4l2 3H8z"/>
                    </svg>12 балів
                </span>
            </div>
            <img class="mascot" src="{{ asset('assets/python-test/python.png') }}" width="1536" height="1024" alt="">
        </section>

        <form class="panel signup" method="post" action="{{ route('python-test.start') }}" autocomplete="off">
            @csrf
            <h2>Дані учня</h2>
            @error('attempt') <p role="alert" class="error">{{ $message }}</p> @enderror
            <div>
                <label class="field-title" for="student-name">Ім’я</label>
                <div class="name-box">
                    <svg class="icon" aria-hidden="true" viewBox="0 0 24 24">
                        <circle cx="12" cy="7.5" r="4"/><path d="M4.5 21v-1a6 6 0 0 1 6-6h3a6 6 0 0 1 6 6v1"/>
                    </svg>
                    <input id="student-name" name="student_name" type="text" placeholder="Введи своє ім’я"
                           value="{{ is_string(old('student_name')) ? old('student_name') : '' }}" maxlength="100" required>
                </div>
                @error('student_name') <p role="alert" class="error">{{ $message }}</p> @enderror
            </div>
            <fieldset>
                <legend class="field-title">Клас</legend>
                <div class="choices">
                    @foreach($classes as $class)
                        <label>
                            <input type="radio" name="school_class" value="{{ $class }}" @checked(old('school_class') === $class) required>
                            <span>{{ $class }}</span>
                        </label>
                    @endforeach
                </div>
                @error('school_class') <p role="alert" class="error">{{ $message }}</p> @enderror
            </fieldset>
            <fieldset>
                <legend class="field-title">Підгрупа</legend>
                <div class="choices">
                    @foreach($subgroups as $subgroup)
                        <label>
                            <input type="radio" name="subgroup" value="{{ $subgroup }}" @checked(old('subgroup') == $subgroup) required>
                            <span>{{ $subgroup }}</span>
                        </label>
                    @endforeach
                </div>
                @error('subgroup') <p role="alert" class="error">{{ $message }}</p> @enderror
            </fieldset>
            <button class="primary">
                Почати тест
                <svg class="icon" aria-hidden="true" viewBox="0 0 24 24"><path d="M3 12h17m-7-7 7 7-7 7"/></svg>
            </button>
        </form>
    </main>
@endsection

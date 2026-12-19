@extends('stars.admin.layout')
@section('content')
<section class="panel space-y-3">
    <div class="flex items-center justify-between gap-2">
        <h2>Надіслати собі в Telegram</h2>
        <span class="badge {{ $enabled ? 'ok' : 'wait' }}">&#64;{{ config('stars.username') }}</span>
    </div>
    <p>Кожна кнопка надсилає один приклад у твій тестовий чат, навіть у тихі години. Суми й призи умовні. Баланс, квитки, час класу та черга сповіщень залишаються без змін.</p>
    <p>Кнопки переходу в повідомленнях відкривають сторінку перевірки TEST. Щоб перевірити справжні операції, відкрий <a href="{{ route('stars.lab') }}#notifications">Баланс і сповіщення</a>.</p>
    @unless($enabled)
        <p class="text-danger">Надсилання недоступне. Перевір, чи увімкнено доставку для тестового бота.</p>
    @endunless
    <div class="flex gap-2" aria-label="Категорії повідомлень">
        @foreach($groups as $name => $samples)
            <a class="btn btn-sm" href="#category-{{ $loop->iteration }}">{{ $name }} · {{ count($samples) }}</a>
        @endforeach
    </div>
</section>
@foreach($groups as $name => $samples)
    <section class="space-y-3" id="category-{{ $loop->iteration }}">
        <h2>{{ $name }}</h2>
        <div class="sample-grid">
            @foreach($samples as $key => [$title, $body])
                @php
                    $result = session('sampleResult.key') === $key ? session('sampleResult') : null;
                    $button = $body['reply_markup']['inline_keyboard'][0][0]['text'] ?? null;
                    $missingPhoto = isset($body['caption']) && !$photo;
                @endphp
                <article class="panel sample-card" id="sample-{{ $key }}">
                    <h3>{{ $title }}</h3>
                    <div class="sample-chat">
                        @if(isset($body['caption']) && $photo)
                            <img src="data:image/png;base64,{{ $photo }}" alt="Вітальна картинка Stars">
                        @endif
                        {{-- Only the server's fixed samples and their bold tags are rendered here. --}}
                        <div class="sample-text">{!! strip_tags($body['text'] ?? $body['caption'], '<b>') !!}</div>
                        @if($button)<div class="sample-link">{{ $button }} ↗</div>@endif
                    </div>
                    <form method="post" action="{{ route('stars.lab.messages.send', $key) }}" data-sample>
                        @csrf
                        <button type="submit" class="btn btn-primary" aria-label="Надіслати собі · {{ $title }}" @disabled(!$enabled || $missingPhoto)>Надіслати собі</button>
                        <p role="status" class="{{ ($result['sent'] ?? false) ? 'text-success' : 'text-danger' }}">{{ $missingPhoto ? 'Немає вітального зображення.' : ($result['message'] ?? '') }}</p>
                    </form>
                </article>
            @endforeach
        </div>
    </section>
@endforeach
<script>
    for (const form of document.querySelectorAll('form[data-sample]')) {
        form.addEventListener('submit', async event => {
            event.preventDefault();
            const button = form.querySelector('button'), status = form.querySelector('[role=status]');
            if (button.disabled) return;
            button.disabled = true;
            status.className = 'muted';
            status.textContent = 'Надсилаємо…';
            try {
                const response = await fetch(form.action, {
                    method: 'POST', body: new FormData(form), headers: {Accept: 'application/json'}
                });
                if (response.redirected || response.status === 419) {
                    status.className = 'text-danger';
                    status.textContent = 'Онови сторінку й увійди в TEST знову.';
                    return;
                }
                const result = await response.json();
                status.className = result.sent ? 'text-success' : 'text-danger';
                status.textContent = response.status === 429 ? 'Забагато запитів. Спробуй за хвилину.' : result.message;
            } catch {
                status.className = 'text-danger';
                status.textContent = 'Немає підтвердження. Перевір чат перед повтором.';
            } finally {
                button.disabled = false;
            }
        });
    }
</script>
@endsection

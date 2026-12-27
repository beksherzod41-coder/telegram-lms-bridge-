{{-- Xodimda “Bugun nima qilish kerak” paneli boʻlsa, eslatma oʻsha panel ichida chiqadi (alohida blok boʻlmasin) --}}
@if (filled(config('telegram.token')) && ! auth()->user()->telegram_chat_id
    && request()->routeIs('student.dashboard', 'teacher.dashboard', 'teacher.mine', 'head.dashboard', 'admin.dashboard')
    && empty($todo['items'] ?? null))
    <div class="note flash-toast" role="status">
        <span class="flash-ico" aria-hidden="true">✈</span>
        <span class="flash-text stack" style="gap:8px"><b>{{ __('Telegram botini ulang') }}</b><span>@include('partials.telegram-why')</span>
            <form method="POST" action="{{ route('telegram.link') }}" target="_blank" class="inline-form">@csrf
                <button class="btn sm">{{ __('Telegram’ni ulash') }}</button>
            </form>
        </span>
        <button type="button" class="flash-close" data-flash-close aria-label="{{ __('Yopish') }}">×</button>
    </div>
@endif

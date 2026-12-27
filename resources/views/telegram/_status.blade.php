{{-- Telegram bot holati: ulangan / ulash tugmasi. Kerak: $enabled, $user, $bot --}}
@if (! $enabled)
    <div class="note warn">{{ __('Telegram bot hali sozlanmagan. Administrator bilan bogʻlaning.') }}</div>
@elseif ($user->telegram_chat_id)
    <div class="note ok">
        {{ __('Telegram akkauntingiz ulangan') }}@if ($user->telegram_username): <b>{{ '@'.$user->telegram_username }}</b>@endif.
        @if ($user->telegram_linked_at)<span class="small muted">({{ $user->telegram_linked_at->format('d.m.Y H:i') }})</span>@endif
    </div>
    <p>{{ __('Muhim xabarlar endi Telegram’ga keladi. Til va xabarnomalarni botdagi «Sozlamalar» boʻlimida oʻzgartirasiz.') }}</p>
    <div class="row">
        <a class="btn" href="https://t.me/{{ $bot }}" target="_blank" rel="noopener">{{ __('Botni ochish') }}</a>
        <form method="POST" action="{{ route('telegram.unlink') }}" class="inline-form">@csrf
            <button class="btn danger" onclick="return confirm({{ json_encode(__('Telegram akkauntini uzasizmi?')) }})">{{ __('Uzish') }}</button>
        </form>
    </div>
@else
    <p>@include('partials.telegram-why')</p>
    <ol class="small" style="margin:0;padding-left:18px;line-height:1.7">
        <li>{{ __('Pastdagi tugmani bosing — Telegram’da bot ochiladi.') }}</li>
        <li>{{ __('Botda «Start» (Boshlash) tugmasini bosing. Akkauntingiz avtomatik taniladi — kod yozish shart emas.') }}</li>
    </ol>
    <form method="POST" action="{{ route('telegram.link') }}" target="_blank">@csrf
        <button class="btn lg">✈️ {{ __('Telegram’ni ulash') }}</button>
    </form>
    <p class="small muted">{{ __('Havola 15 daqiqa amal qiladi va faqat bir marta ishlaydi. Bot hech qachon parolingizni soʻramaydi.') }}</p>
@endif

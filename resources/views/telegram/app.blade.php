@extends('layouts.guest')
@section('title', __('Telegram ilovasi'))

@push('head')
<script src="https://telegram.org/js/telegram-web-app.js"></script>
@endpush

@section('content')
<section class="card stack" id="tg-box" style="max-width:520px;margin:24px auto;text-align:center">
    <h2 style="margin:0">{{ __('Mustaqil taʼlim platformasi') }}</h2>
    <p class="muted" id="tg-status">{{ __('Telegram orqali kirilmoqda…') }}</p>
    <div class="row" style="justify-content:center;gap:8px;flex-wrap:wrap" id="tg-actions" hidden>
        <a class="btn" id="tg-login" href="{{ route('login') }}">{{ __('Login va parol bilan kirish') }}</a>
        <a class="btn secondary" href="https://t.me/{{ config('telegram.username') }}">{{ __('Botni ochish') }}</a>
    </div>
</section>
@endsection

@push('scripts')
<script>
(function () {
    var status = document.getElementById('tg-status');
    var actions = document.getElementById('tg-actions');
    function fail(text) {
        status.textContent = text;
        actions.hidden = false;
    }
    var app = window.Telegram && window.Telegram.WebApp;
    if (!app || !app.initData) {
        fail(@json(__('Bu sahifa Telegram bot ichida ochiladi. Botda “Ilovani ochish” tugmasini bosing.')));
        return;
    }
    app.ready();
    app.expand();
    // Telegram Web (brauzerdagi Telegram) mini ilovani iframe ichida ochadi — u yerda sessiya saqlanmaydi
    if (window.top !== window.self) {
        fail(@json(__('Telegram’ning brauzer versiyasida mini ilova ishlamaydi. Telefondagi yoki kompyuterdagi Telegram ilovasidan oching yoki saytga login bilan kiring.')));
        return;
    }
    fetch(@json(route('tg.auth')), {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
            'Content-Type': 'application/json',
            'Accept': 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
        },
        body: JSON.stringify({ init_data: app.initData })
    }).then(function (r) {
        return r.json().then(function (data) { return { ok: r.ok, data: data }; });
    }).then(function (res) {
        if (res.ok && res.data.redirect) {
            location.replace(res.data.redirect);
        } else {
            fail(res.data.message || @json(__('Xatolik yuz berdi. Qayta urinib koʻring.')));
        }
    }).catch(function () {
        fail(@json(__('Internet aloqasini tekshirib, qayta urinib koʻring.')));
    });
})();
</script>
@endpush

{{-- Telegram mini ilovasida: imtihon brauzerda ochiladi (bir martalik havola, parol soʻralmaydi) --}}
<div class="card row between" style="flex-wrap:wrap;gap:10px">
    <span class="small muted">{{ __('Vazifa kamera nazorati ostida topshiriladi, shuning uchun u Telegram ichida emas, brauzerda ochiladi. Parol soʻralmaydi.') }}</span>
    <button type="button" class="btn lg" data-tg-handoff="{{ $to }}" data-url="{{ route('tg.handoff') }}"
            data-error="{{ __('Havolani olib boʻlmadi. Qayta urinib koʻring.') }}">🌐 {{ __('Brauzerda ochish') }}</button>
</div>

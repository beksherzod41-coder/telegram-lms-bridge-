{{-- Telegram bot nima beradi — faol rolga mos matn (eslatma va ulash sahifasida bir xil) --}}
{{ match (auth()->user()->role) {
    \App\Enums\Role::Student => __('Yangi vazifalar, muddat eslatmalari, natijalar va sertifikatlar darhol telefoningizga keladi.'),
    \App\Enums\Role::Teacher => __('Tekshiriladigan va shubhali ishlar, talabalarning eʼtirozlari va mudir qarorlari darhol telefoningizga keladi.'),
    \App\Enums\Role::Head => __('Tasdiqlashni kutayotgan vazifalar, qayta topshirish soʻrovlari, kunlik va haftalik hisobotlar telefoningizga keladi.'),
    default => __('Kunlik va haftalik hisobotlar, soʻrovlar va server xatolari haqidagi xabarlar telefoningizga keladi.'),
} }}
{{ __('Bot orqali saytga parolsiz kirasiz, parolni unutsangiz — oʻzingiz tiklaysiz.') }}

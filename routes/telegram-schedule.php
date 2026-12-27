<?php

use Illuminate\Support\Facades\Schedule;

// Telegram schedule, taken from the host application's routes/console.php.
// Server cron: * * * * * php /path/artisan schedule:run

// ── Telegram ────────────────────────────────────────────────
// Navbatdagi xabarlarni yuborish (sayt sekinlashmasligi uchun xabarlar navbatga qoʻyiladi).
// Ishchi ~50 soniya tirik turadi va navbatni har soniyada tekshiradi — xabar 1–2 soniyada ketadi.
Schedule::command('queue:work --max-time=50 --tries=4 --sleep=1')
    ->everyMinute()->name('queue:telegram')->withoutOverlapping(5)->runInBackground();
// Polling rejimi (SSL boʻlmasa): ~55 soniya davomida botga kelgan xabarlarga javob beradi
Schedule::command('telegram:poll')
    ->everyMinute()->name('telegram:poll')->withoutOverlapping(3)->runInBackground()
    ->when(fn () => config('telegram.mode') === 'polling' && filled(config('telegram.token')));
// Vaqtga bogʻliq xabarlar: vazifa ochildi, 24 soat qoldi, muddat tugadi, mudirga va oʻqituvchiga umumlashma
Schedule::command('telegram:tick')->everyMinute()->name('telegram:tick')->withoutOverlapping(5);
// Mudir: shubhali ishlar 3 kundan beri koʻrilmagan — har kuni 09:00
Schedule::command('telegram:report stale')->dailyAt('09:00')->name('telegram:stale');
// Oʻqituvchi: baholash muddati (standart 7 kun) oʻtgan ishlar — har kuni 09:05, baholanguncha
Schedule::command('telegram:report grading')->dailyAt('09:05')->name('telegram:grading');
// Oʻqituvchi: fanida talabalar uchun vazifa yoʻq — mudir nomidan, har kuni 09:10 (yakshanbadan tashqari), vazifa qoʻshilguncha
Schedule::command('telegram:report empty')->days([1, 2, 3, 4, 5, 6])->at('09:10')->name('telegram:empty-courses');
// Mudir: haftalik kafedra hisoboti — dushanba 08:00
Schedule::command('telegram:report daily')->dailyAt('20:00')->name('telegram:daily');
Schedule::command('telegram:report weekly')->weeklyOn(1, '08:00')->name('telegram:weekly');
// Talaba: shu hafta muddati tugaydigan vazifalar — dushanba 08:30
Schedule::command('telegram:report student-week')->weeklyOn(1, '08:30')->name('telegram:student-week');
// Oʻqituvchi: guruh jurnalidagi ogohlantirishlar (faol emas, muddat oʻtkazib yuborgan) — dushanba 08:40
Schedule::command('telegram:report risk')->weeklyOn(1, '08:40')->name('telegram:risk');
// Super admin: kunlik statistika — har kecha 22:00
Schedule::command('telegram:report nightly')->dailyAt('22:00')->name('telegram:nightly');
// Super admin: disk 80% — har soat tekshiriladi, kuniga bir marta ogohlantiradi
Schedule::command('telegram:report disk')->hourly()->name('telegram:disk');

<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\User;
use App\Telegram\Bot;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class TelegramController extends Controller
{
    /** “Telegram’ni ulash” sahifasi */
    public function show(Request $request)
    {
        // Talabada Telegram “Xavfsizlik” boʻlimining ichida (botdagi “Saytni ochish” havolasi ham shu yerga olib keladi)
        if ($request->user()->role === Role::Student) {
            return redirect()->to(route('student.security').'#telegram');
        }

        return view('telegram.show', [
            'user' => $request->user(),
            'enabled' => filled(config('telegram.token')),
            'bot' => config('telegram.username'),
        ]);
    }

    /** Bir martalik havola: bot ochiladi va akkauntni taniydi (kod yozish shart emas) */
    public function link(Request $request)
    {
        abort_unless(filled(config('telegram.token')), 503);
        $token = Str::random(32);
        Cache::put("tg-link:{$token}", $request->user()->id, now()->addMinutes(15));

        return redirect()->away('https://t.me/'.config('telegram.username').'?start='.$token);
    }

    public function unlink(Request $request)
    {
        $user = $request->user();
        if ($user->telegram_chat_id) {
            AuditLog::record('telegram.unlinked', $user);
            $user->forceFill(['telegram_chat_id' => null, 'telegram_username' => null, 'telegram_linked_at' => null])->save();
        }

        return back()->with('success', __('Telegram akkaunti uzildi.'));
    }

    public function webhook(Request $request, string $secret, Bot $bot)
    {
        $expected = (string) config('telegram.webhook_secret');
        abort_unless($expected !== '' && hash_equals($expected, $secret), 404);
        abort_unless(hash_equals(substr(hash('sha256', $expected), 0, 64), (string) $request->header('X-Telegram-Bot-Api-Secret-Token')), 403);

        $update = $request->json()->all();
        // Telegram bir yangilanishni qayta yuborsa — ikki marta ishlanmaydi
        if (isset($update['update_id']) && Cache::add('tg-upd:'.$update['update_id'], 1, now()->addHour())) {
            $bot->handle($update);
        }

        return response()->json(['ok' => true]);
    }

    /** Botda yaratilgan vaqtinchalik parol — faqat saytda, bir marta koʻrsatiladi */
    public function tempPassword(Request $request, string $token)
    {
        $payload = Cache::pull("temp-password:{$token}");
        $data = $payload ? decrypt($payload) : null;
        abort_unless($data && $request->user()->hasRole(Role::SuperAdmin) && (int) $data['admin_id'] === (int) $request->user()->id, 404);

        return view('telegram.temp-password', [
            'target' => User::query()->findOrFail($data['user_id']),
            'password' => $data['password'],
        ]);
    }
}

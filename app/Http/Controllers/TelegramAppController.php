<?php

namespace App\Http\Controllers;

use App\Enums\UserStatus;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\AttemptService;
use App\Telegram\WebAppAuth;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Telegram mini ilovasi: bot ichida saytning oʻzi ochiladi, kirish Telegram orqali (parolsiz).
 * Imtihon (kamera nazorati) mini ilovada boshlanmaydi — bir martalik havola bilan brauzerda ochiladi.
 */
class TelegramAppController extends Controller
{
    /** Mini ilova kirish sahifasi: skript Telegram maʼlumotini (initData) serverga yuboradi */
    public function show()
    {
        return view('telegram.app');
    }

    public function auth(Request $request)
    {
        $tg = WebAppAuth::user((string) $request->input('init_data'));
        if (! $tg) {
            return response()->json(['message' => __('Telegram maʼlumotini tekshirib boʻlmadi. Mini ilovani bot ichidan qayta oching.')], 422);
        }

        // Shaxsiy chatda chat_id = Telegram foydalanuvchi id si
        $user = User::query()->where('telegram_chat_id', $tg['id'])->first();
        if (! $user) {
            return response()->json([
                'message' => __('Bu Telegram akkaunti saytga ulanmagan. Avval login va parol bilan kiring, soʻng “Telegram’ni ulash” tugmasini bosing.'),
                'login' => route('login'),
            ], 404);
        }
        if ($user->status === UserStatus::Blocked) {
            return response()->json(['message' => __('Akkauntingiz bloklangan. Kafedraga murojaat qiling.')], 403);
        }

        if ((int) $request->user()?->id !== (int) $user->id || ! $request->session()->get('tg_app')) {
            // “Bitta qurilma” qoidasi: bu yerda kirish brauzerdagi sessiyani yopadi — imtihon paytida bunga yoʻl qoʻyilmaydi
            $attempt = app(AttemptService::class)->activeAttempt($user);
            if ($attempt && $attempt->deadline_at?->isFuture()) {
                return response()->json(['message' => __('Sizda brauzerda boshlangan vazifa bor. Avval uni yakunlang, keyin mini ilovani oching.')], 409);
            }
            if ($request->user()) {
                Auth::guard('web')->logout();
            }
            $this->login($request, $user);
            $request->session()->put('tg_app', true);
            AuditLog::record('auth.telegram_app', $user);
        }

        return response()->json(['redirect' => route($user->role->homeRoute())]);
    }

    /** Mini ilovadan brauzerga oʻtish uchun bir martalik havola (2 daqiqa amal qiladi) */
    public function handoff(Request $request)
    {
        $data = $request->validate(['to' => ['required', 'string', 'max:200', 'regex:~^/(?:[A-Za-z0-9_-]+/?)*$~']]);
        $token = Str::random(48);
        Cache::put("tg-handoff:{$token}", ['user_id' => $request->user()->id, 'to' => $data['to']], now()->addMinutes(2));

        return response()->json(['url' => route('tg.go', $token)]);
    }

    public function go(Request $request, string $token)
    {
        $data = preg_match('/^[A-Za-z0-9]{48}$/', $token) ? Cache::pull("tg-handoff:{$token}") : null;
        $user = $data ? User::query()->find($data['user_id']) : null;
        if (! $user || $user->status === UserStatus::Blocked) {
            return redirect()->route('login')->with('error', __('Havola eskirgan. Mini ilovada tugmani qayta bosing.'));
        }

        if ((int) $request->user()?->id !== (int) $user->id || $request->session()->get('tg_app')) {
            if ($request->user()) {
                Auth::guard('web')->logout();
            }
            $this->login($request, $user);
            $request->session()->forget('tg_app');
            AuditLog::record('auth.telegram_handoff', $user);
        }

        return redirect($data['to']);
    }

    private function login(Request $request, User $user): void
    {
        Auth::login($user);
        $request->session()->regenerate();
        $user->forceFill(['current_session_id' => $request->session()->getId(), 'last_login_at' => now()])->save();
        $request->session()->put('locale', $user->locale);
    }
}

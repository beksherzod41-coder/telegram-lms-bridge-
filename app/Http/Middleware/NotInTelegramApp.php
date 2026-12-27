<?php

namespace App\Http\Middleware;

use App\Models\Attempt;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Imtihon (kamera nazorati) Telegram mini ilovasi ichida ishlamaydi: u yerda kamera va oynadan chiqishni
 * kuzatish ishonchsiz. Talaba vazifa sahifasiga qaytariladi va u yerdan brauzerda ochadi.
 */
class NotInTelegramApp
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->session()->get('tg_app')) {
            return $next($request);
        }

        $message = __('Vazifa Telegram ichida topshirilmaydi. “Brauzerda ochish” tugmasini bosing.');
        if ($request->expectsJson()) {
            return response()->json(['message' => $message], 409);
        }
        $attempt = $request->route('attempt');
        $task = $request->route('task') ?? ($attempt instanceof Attempt ? $attempt->task_id : null);

        return ($task ? redirect()->route('student.tasks.intro', $task) : redirect()->route('student.dashboard'))
            ->with('error', $message);
    }
}

<?php

namespace App\Telegram;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Server xatosi — super adminga Telegram’da (bir xil xato 30 daqiqada bir marta).
 * Navbat emas, toʻgʻridan-toʻgʻri yuboriladi: navbatning oʻzi buzilgan boʻlishi mumkin.
 */
class ErrorAlert
{
    private static bool $sending = false;

    public static function report(Throwable $e): void
    {
        if (self::$sending || ! filled(config('telegram.token')) || app()->runningUnitTests()) {
            return;
        }
        self::$sending = true;
        try {
            $where = str_replace(base_path().DIRECTORY_SEPARATOR, '', $e->getFile()).':'.$e->getLine();
            if (! Cache::add('tg-err:'.md5(get_class($e).$where), 1, now()->addMinutes(30))) {
                return;
            }
            $url = app()->runningInConsole() ? 'console' : request()->method().' '.request()->path();
            $errorId = \App\Ai\ErrorExplainer::capture($e, $url);
            $api = app(Api::class);
            foreach (Messages::admins() as $admin) {
                $t = Notify::translator($admin->botLocale());
                [$text] = Messages::systemError($t, $admin->botLocale(), class_basename($e), $e->getMessage(), $where.' · '.$url);
                $markup = \App\Ai\DeepSeek::enabled() ? Api::inline([[Api::button('🤖 '.$t('btn_explain_error'), 'ad:ex:'.$errorId)]]) : null;
                $api->call('sendMessage', ['chat_id' => $admin->telegram_chat_id, 'text' => $text, 'parse_mode' => 'HTML', 'reply_markup' => $markup], 5);
            }
        } catch (Throwable) {
            // xabar yuborilmasa ham asosiy xato jurnalga yoziladi
        } finally {
            self::$sending = false;
        }
    }
}

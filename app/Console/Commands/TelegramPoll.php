<?php

namespace App\Console\Commands;

use App\Telegram\Api;
use App\Telegram\Bot;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Polling rejimi (SSL boʻlmasa ham ishlaydi): cron har daqiqa ishga tushiradi,
 * buyruq ~55 soniya davomida Telegram’dan yangilanishlarni kutib, darhol javob beradi.
 */
class TelegramPoll extends Command
{
    protected $signature = 'telegram:poll {--seconds=55 : qancha vaqt ishlashi}';

    protected $description = 'Telegram yangilanishlarini olish (long polling)';

    public function handle(Api $api, Bot $bot): int
    {
        if (! $api->enabled() || config('telegram.mode') !== 'polling') {
            return self::SUCCESS;
        }
        $until = microtime(true) + (int) $this->option('seconds');

        while (($left = (int) floor($until - microtime(true))) > 3) {
            $offset = (int) Cache::get('telegram:offset', 0);
            $updates = $api->call('getUpdates', [
                'offset' => $offset ?: null,
                'timeout' => min(25, $left - 2),
                'allowed_updates' => ['message', 'callback_query'],
            ], min(25, $left - 2) + 10);

            if ($updates === null) {
                if (str_contains((string) $api->lastError, 'webhook')) {
                    $this->warn('Webhook oʻrnatilgan — polling ishlamaydi. `php artisan telegram:setup` ni ishga tushiring.');

                    return self::FAILURE;
                }
                sleep(3);

                continue;
            }
            foreach ($updates as $update) {
                // Avval offset saqlanadi: xato boʻlsa ham bir yangilanish qayta-qayta ishlanmaydi
                Cache::forever('telegram:offset', $update['update_id'] + 1);
                $bot->handle($update);
            }
        }

        return self::SUCCESS;
    }
}

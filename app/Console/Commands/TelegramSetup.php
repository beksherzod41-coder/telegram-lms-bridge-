<?php

namespace App\Console\Commands;

use App\Telegram\Api;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class TelegramSetup extends Command
{
    protected $signature = 'telegram:setup';

    protected $description = 'Bot buyruqlari, webhook yoki polling rejimini sozlash';

    public function handle(Api $api): int
    {
        if (! $api->enabled()) {
            $this->error('.env da TELEGRAM_BOT_TOKEN yoʻq.');

            return self::FAILURE;
        }
        $me = $api->call('getMe');
        if (! $me) {
            $this->error('Token notoʻgʻri yoki Telegram’ga ulanib boʻlmadi: '.$api->lastError);

            return self::FAILURE;
        }
        $this->info('Bot: @'.$me['username']);

        $commands = [
            'uz' => ['menu' => 'Bosh menyu', 'help' => 'Yordam: bot nima qila oladi', 'settings' => 'Sozlamalar: til va xabarnomalar'],
            'ru' => ['menu' => 'Главное меню', 'help' => 'Помощь: что умеет бот', 'settings' => 'Настройки: язык и уведомления'],
            'en' => ['menu' => 'Main menu', 'help' => 'Help: what the bot can do', 'settings' => 'Settings: language and notifications'],
        ];
        foreach ($commands as $lang => $list) {
            $api->call('setMyCommands', [
                'commands' => collect($list)->map(fn ($d, $c) => ['command' => $c, 'description' => $d])->values()->all(),
                'language_code' => $lang === 'uz' ? null : $lang,
            ]);
        }
        // Tavsif: botni birinchi ochganda koʻrinadi — Telegram ilovasi tiliga qarab
        foreach (['uz' => null, 'ru' => 'ru', 'en' => 'en'] as $lang => $code) {
            $api->call('setMyDescription', ['description' => __('bot.bot_description', [], $lang), 'language_code' => $code]);
            $api->call('setMyShortDescription', ['short_description' => __('bot.bot_short_description', [], $lang), 'language_code' => $code]);
        }

        // Chat pastidagi “Ilova” tugmasi — mini ilovani ochadi (HTTPS kerak)
        $appUrl = route('tg.app');
        if (str_starts_with($appUrl, 'https://')) {
            $ok = $api->call('setChatMenuButton', ['menu_button' => ['type' => 'web_app', 'text' => __('bot.menu_button_app', [], 'uz'), 'web_app' => ['url' => $appUrl]]]);
            $ok !== null ? $this->info('Mini ilova tugmasi: '.$appUrl) : $this->warn('Mini ilova tugmasini oʻrnatib boʻlmadi: '.$api->lastError);
        } else {
            $api->call('setChatMenuButton', ['menu_button' => ['type' => 'commands']]);
            $this->warn('Mini ilova uchun APP_URL https:// bilan boshlanishi kerak.');
        }

        if (config('telegram.mode') === 'webhook') {
            $secret = config('telegram.webhook_secret');
            if (! $secret || strlen($secret) < 24) {
                $this->error('.env da TELEGRAM_WEBHOOK_SECRET kamida 24 belgi boʻlsin. Masalan: '.Str::random(40));

                return self::FAILURE;
            }
            $ok = $api->call('setWebhook', [
                'url' => route('telegram.webhook', $secret),
                'allowed_updates' => ['message', 'callback_query'],
                'drop_pending_updates' => false,
                'max_connections' => 20,
                'secret_token' => substr(hash('sha256', $secret), 0, 64),
            ]);
            $ok ? $this->info('Webhook oʻrnatildi.') : $this->error('Webhook xatosi: '.$api->lastError);
        } else {
            $api->call('deleteWebhook', ['drop_pending_updates' => false]);
            $this->info('Polling rejimi: cron har daqiqa `telegram:poll` ni ishga tushiradi.');
        }
        $info = $api->call('getWebhookInfo');
        $this->line('Webhook: '.(($info['url'] ?? '') ?: '— (polling)').(isset($info['last_error_message']) ? ' | oxirgi xato: '.$info['last_error_message'] : ''));

        return self::SUCCESS;
    }
}

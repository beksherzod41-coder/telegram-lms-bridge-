<?php

namespace App\Telegram;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Telegram Bot API bilan ishlash uchun yupqa qatlam.
 */
class Api
{
    /** Oxirgi xato: null | 'blocked' | 'network' | Telegram tavsifi */
    public ?string $lastError = null;

    public function enabled(): bool
    {
        return filled(config('telegram.token'));
    }

    private function url(string $method): string
    {
        return 'https://api.telegram.org/bot'.config('telegram.token').'/'.$method;
    }

    /**
     * @return array|null Telegram javobidagi `result`, xato boʻlsa null
     */
    public function call(string $method, array $params = [], int $timeout = 15): ?array
    {
        $this->lastError = null;
        if (! $this->enabled()) {
            return null;
        }
        try {
            $res = Http::timeout($timeout)->connectTimeout(5)->asJson()->post($this->url($method), $this->clean($params));

            return $this->handle($method, $res->json());
        } catch (Throwable $e) {
            Log::warning("Telegram {$method}: ".$this->redact($e->getMessage()));
            $this->lastError = 'network';

            return null;
        }
    }

    /** Fayl yuborish (sendPhoto, sendDocument) */
    public function upload(string $method, string $field, string $contents, string $filename, array $params = []): ?array
    {
        $this->lastError = null;
        if (! $this->enabled()) {
            return null;
        }
        try {
            $req = Http::timeout(60)->connectTimeout(5)->attach($field, $contents, $filename);
            foreach ($this->clean($params) as $k => $v) {
                $req = $req->attach($k, is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : (string) $v);
            }

            return $this->handle($method, $req->post($this->url($method))->json());
        } catch (Throwable $e) {
            Log::warning("Telegram {$method}: ".$this->redact($e->getMessage()));
            $this->lastError = 'network';

            return null;
        }
    }

    private function handle(string $method, mixed $json): ?array
    {
        if (is_array($json) && ($json['ok'] ?? false)) {
            return is_array($json['result']) ? $json['result'] : ['value' => $json['result']];
        }
        $desc = is_array($json) ? ($json['description'] ?? 'unknown') : 'bad response';
        // “message is not modified” — xato emas; foydalanuvchi botni bloklagani — kutilgan holat
        if (! str_contains($desc, 'message is not modified') && ! str_contains($desc, 'query is too old')) {
            Log::info("Telegram {$method}: {$desc}");
        }
        if (str_contains($desc, 'bot was blocked by the user') || str_contains($desc, 'user is deactivated') || str_contains($desc, 'chat not found')) {
            $this->lastError = 'blocked';
        } else {
            $this->lastError = $desc;
        }

        return null;
    }

    private function clean(array $params): array
    {
        return array_filter($params, fn ($v) => $v !== null);
    }

    // ── Qisqa yoʻllar ────────────────────────────────────────

    public function sendMessage(int|string $chatId, string $text, ?array $keyboard = null): ?array
    {
        return $this->call('sendMessage', [
            'chat_id' => $chatId,
            'text' => mb_substr($text, 0, 4096),
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
            'reply_markup' => $keyboard,
        ]);
    }

    public function editMessage(int|string $chatId, int $messageId, string $text, ?array $keyboard = null): ?array
    {
        return $this->call('editMessageText', [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'text' => mb_substr($text, 0, 4096),
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
            'reply_markup' => $keyboard,
        ]);
    }

    public function answerCallback(string $callbackId, ?string $text = null, bool $alert = false): void
    {
        $this->call('answerCallbackQuery', ['callback_query_id' => $callbackId, 'text' => $text, 'show_alert' => $alert], 5);
    }

    public function sendPhoto(int|string $chatId, string $contents, string $caption = '', ?array $keyboard = null): ?array
    {
        return $this->upload('sendPhoto', 'photo', $contents, 'photo.jpg', [
            'chat_id' => $chatId, 'caption' => mb_substr($caption, 0, 1024), 'parse_mode' => 'HTML', 'reply_markup' => $keyboard,
        ]);
    }

    public function sendDocument(int|string $chatId, string $contents, string $filename, string $caption = ''): ?array
    {
        return $this->upload('sendDocument', 'document', $contents, $filename, [
            'chat_id' => $chatId, 'caption' => mb_substr($caption, 0, 1024), 'parse_mode' => 'HTML',
        ]);
    }

    public function editCaption(int|string $chatId, int $messageId, string $caption, ?array $keyboard = null): ?array
    {
        return $this->call('editMessageCaption', [
            'chat_id' => $chatId, 'message_id' => $messageId, 'caption' => mb_substr($caption, 0, 1024),
            'parse_mode' => 'HTML', 'reply_markup' => $keyboard,
        ]);
    }

    /** Inline tugmalar: [[['text'=>..,'callback_data'=>..], ...], ...] */
    public static function inline(array $rows): array
    {
        return ['inline_keyboard' => array_values(array_filter($rows))];
    }

    /**
     * Pastki tugmalar: [['matn', 'matn'], ['matn']] — bosilganda shu matn xabar boʻlib keladi.
     * Doimiy emas: yozish maydonidagi ⌨️ belgisi bitta bosishda ochadi/yopadi,
     * tugma tanlangach panel oʻzi yigʻiladi (chat ekrani band boʻlmaydi).
     */
    public static function reply(array $rows, string $placeholder = ''): array
    {
        return array_filter([
            'keyboard' => array_map(fn ($row) => array_map(fn ($text) => ['text' => $text], array_values($row)), array_values(array_filter($rows))),
            'resize_keyboard' => true,
            'is_persistent' => false,
            'one_time_keyboard' => true,
            'input_field_placeholder' => mb_substr($placeholder, 0, 64) ?: null,
        ], fn ($v) => $v !== null);
    }

    public static function button(string $text, string $data): array
    {
        return ['text' => $text, 'callback_data' => mb_substr($data, 0, 64)];
    }

    /** Mini ilovani ochadigan tugma (faqat shaxsiy chatda) */
    public static function webApp(string $text, string $url): array
    {
        return ['text' => $text, 'web_app' => ['url' => $url]];
    }

    public static function link(string $text, string $url): array
    {
        return ['text' => $text, 'url' => $url];
    }

    public static function e(?string $s): string
    {
        return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Xato matnidan bot tokenini olib tashlaydi (token faqat .env da qolishi kerak, logga tushmasin) */
    private function redact(string $text): string
    {
        return (string) preg_replace('~bot\d+:[A-Za-z0-9_-]+~', 'bot<TOKEN>', $text);
    }
}

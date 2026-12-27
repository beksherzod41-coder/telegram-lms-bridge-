<?php

namespace App\Telegram;

use App\Jobs\TelegramMessage;
use App\Models\User;
use Closure;
use Throwable;

/**
 * Xabarni foydalanuvchining tilida tuzib, navbatga qoʻyadi.
 *
 * $build — fn (Closure $t, string $locale): array{0: string, 1?: ?array}
 *   $t('key', [...]) — lang/{locale}/bot.php dan tarjima
 */
class Notify
{
    public static function translator(string $locale): Closure
    {
        return fn (string $key, array $params = []) => __('bot.'.$key, $params, $locale);
    }

    /**
     * @param  bool  $force  foydalanuvchi xabarnomalarni oʻchirgan boʻlsa ham yuborish (masalan, admin ogohlantirishi)
     */
    public static function send(?User $user, Closure $build, bool $force = false, ?string $photoPath = null, ?int $certificateId = null, ?string $documentPath = null): void
    {
        // Talabaga — saytdagi 🔔 xabarlarga ham (Telegram ulanmagan boʻlsa ham)
        if ($user && $user->role === \App\Enums\Role::Student) {
            self::store($user, $build);
        }
        if (! $user || ! $user->telegram_chat_id || ! filled(config('telegram.token'))) {
            return;
        }
        if (! $force && ! $user->telegram_notify) {
            return;
        }
        try {
            $locale = $user->botLocale();
            $result = $build(self::translator($locale), $locale);
            [$text, $keyboard] = [$result[0], $result[1] ?? null];
            TelegramMessage::dispatch($user->id, $text, $keyboard, $photoPath, $certificateId, $documentPath);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Sayt ichidagi nusxa: foydalanuvchining sayt tilida, birinchi havola tugmasi — “Ochish” */
    private static function store(User $user, Closure $build): void
    {
        try {
            $locale = array_key_exists((string) $user->locale, config('telegram.locales')) ? $user->locale : 'uz';
            $result = $build(self::translator($locale), $locale);
            $url = null;
            foreach ($result[1]['inline_keyboard'] ?? [] as $row) {
                foreach ($row as $btn) {
                    $url ??= $btn['url'] ?? null;
                }
            }
            \App\Models\Notice::create(['user_id' => $user->id, 'text' => mb_substr((string) $result[0], 0, 4000), 'url' => $url ? mb_substr($url, 0, 500) : null]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** @param iterable<User> $users */
    public static function many(iterable $users, Closure $build, bool $force = false, ?string $documentPath = null): int
    {
        $n = 0;
        foreach ($users as $user) {
            $viaTelegram = $user->telegram_chat_id && ($force || $user->telegram_notify);
            if ($user->role === \App\Enums\Role::Student && ! $viaTelegram) {
                self::store($user, $build); // Telegramsiz (yoki xabarnomani oʻchirgan) talaba ham xabarni saytda koʻradi
            }
            if ($viaTelegram) {
                self::send($user, $build, $force, documentPath: $documentPath);
                $n++;
            }
        }

        return $n;
    }
}

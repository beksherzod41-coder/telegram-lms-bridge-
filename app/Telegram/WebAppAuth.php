<?php

namespace App\Telegram;

/**
 * Telegram mini ilovasi yuborgan `initData` ni tekshiradi.
 * Imzo bot tokeni bilan HMAC-SHA256 orqali tekshiriladi: soxta yoki eskirgan maʼlumot qabul qilinmaydi.
 * https://core.telegram.org/bots/webapps#validating-data-received-via-the-mini-app
 */
class WebAppAuth
{
    /**
     * @return array|null Telegram foydalanuvchisi (`id`, `first_name`, `username`, `language_code` ...), xato boʻlsa null
     */
    public static function user(string $initData, int $maxAgeSeconds = 86400): ?array
    {
        $token = (string) config('telegram.token');
        if ($token === '' || $initData === '' || strlen($initData) > 4096) {
            return null;
        }

        $fields = [];
        foreach (explode('&', $initData) as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $fields[urldecode($key)] = urldecode($value);
        }
        $hash = $fields['hash'] ?? '';
        unset($fields['hash']);
        if (! preg_match('/^[a-f0-9]{64}$/', $hash)) {
            return null;
        }

        ksort($fields, SORT_STRING);
        $check = implode("\n", array_map(fn ($k, $v) => "{$k}={$v}", array_keys($fields), $fields));
        $secret = hash_hmac('sha256', $token, 'WebAppData', true);
        if (! hash_equals(hash_hmac('sha256', $check, $secret), $hash)) {
            return null;
        }

        $authDate = (int) ($fields['auth_date'] ?? 0);
        if ($authDate <= 0 || $authDate > time() + 60 || time() - $authDate > $maxAgeSeconds) {
            return null;
        }

        $user = json_decode($fields['user'] ?? '', true);

        return is_array($user) && isset($user['id']) && is_int($user['id']) ? $user : null;
    }
}

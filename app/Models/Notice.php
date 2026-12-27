<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Talabaning sayt ichidagi xabari (🔔) */
class Notice extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'text', 'url', 'read_at'];

    protected function casts(): array
    {
        return ['read_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Telegram HTML matnidan xavfsiz qism: faqat qalin, kursiv, kod va qator ajratish */
    public function html(): string
    {
        $safe = strip_tags($this->text, '<b><i><code><strong><em>');
        $safe = preg_replace('/<(b|i|code|strong|em)\s[^>]*>/i', '<$1>', $safe);

        return nl2br($safe, false);
    }

    /** Birinchi qator — sarlavha (koʻpincha emoji bilan) */
    public function title(): string
    {
        return trim(strip_tags(strtok($this->text, "\n") ?: ''));
    }

    public function body(): string
    {
        $pos = strpos($this->text, "\n");
        $rest = $pos === false ? '' : ltrim(substr($this->text, $pos));
        $safe = strip_tags($rest, '<b><i><code><strong><em>');

        return nl2br(preg_replace('/<(b|i|code|strong|em)\s[^>]*>/i', '<$1>', $safe), false);
    }
}

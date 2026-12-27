<?php

namespace App\Jobs;

use App\Models\Certificate;
use App\Models\User;
use App\Services\CertificateService;
use App\Telegram\Api;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Storage;

/**
 * Bitta foydalanuvchiga Telegram xabari (navbat orqali — sayt sekinlashmasin).
 */
class TelegramMessage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 4;

    public array $backoff = [10, 60, 300];

    public function __construct(
        public int $userId,
        public string $text,
        public ?array $keyboard = null,
        public ?string $photoPath = null,      // storage/app/private dagi rasm (masalan, yuz rasmi)
        public ?int $certificateId = null,     // sertifikat PDF fayli ilova qilinadi
        public ?string $documentPath = null,   // storage/app/private dagi fayl (masalan, haftalik Excel) — matndan keyin yuboriladi
    ) {}

    public function handle(Api $api): void
    {
        $user = User::query()->find($this->userId);
        if (! $user || ! $user->telegram_chat_id) {
            return;
        }
        $chat = $user->telegram_chat_id;

        if ($this->certificateId) {
            $cert = Certificate::query()->find($this->certificateId);
            if ($cert && ! $cert->revoked_at) {
                $pdf = app(CertificateService::class)->pdfContent($cert);
                $result = $api->sendDocument($chat, $pdf, $cert->serial.'.pdf', $this->text);
            } else {
                return;
            }
        } elseif ($this->photoPath && Storage::disk('local')->exists($this->photoPath)) {
            $result = $api->sendPhoto($chat, Storage::disk('local')->get($this->photoPath), $this->text, $this->keyboard);
        } else {
            $result = $api->sendMessage($chat, $this->text, $this->keyboard);
            if ($result !== null && $this->documentPath && Storage::disk('local')->exists($this->documentPath)) {
                $api->sendDocument($chat, Storage::disk('local')->get($this->documentPath), basename($this->documentPath));
            }
        }

        if ($result === null) {
            if ($api->lastError === 'blocked') {
                // Foydalanuvchi botni bloklagan — bogʻlanishni uzamiz, saytdan qayta ulashi mumkin
                $user->forceFill(['telegram_chat_id' => null, 'telegram_linked_at' => null])->save();

                return;
            }
            if ($api->lastError && str_contains($api->lastError, 'Too Many Requests')) {
                $this->release(5);

                return;
            }
            if ($api->lastError === 'network' && $this->attempts() < $this->tries) {
                $this->release($this->backoff[$this->attempts() - 1] ?? 300);
            }
        }
    }
}

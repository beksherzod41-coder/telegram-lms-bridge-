<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Enums\UserStatus;
use App\Models\AcademicGroup;
use App\Models\User;
use App\Telegram\Bot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Pastki (reply) klaviaturaning har bir tugmasi bosilganda javob kelishi kerak — har rol va har tilda */
class TelegramReplyKeyboardTest extends TestCase
{
    use RefreshDatabase;

    private int $upd = 1;

    private function fake(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 77]])]);
        (fn () => $this->recorded = [])->call(Http::getFacadeRoot());
    }

    private function send(int $chat, string $text): array
    {
        $this->fake();
        app()->forgetInstance(Bot::class);
        app(Bot::class)->handle(['update_id' => $this->upd++, 'message' => ['message_id' => 5, 'chat' => ['id' => $chat, 'type' => 'private'], 'from' => ['id' => $chat], 'text' => $text]]);

        return collect(Http::recorded())->map(fn ($p) => [basename(parse_url($p[0]->url(), PHP_URL_PATH)), $p[0]->isMultipart() ? [] : $p[0]->data()])->all();
    }

    public function test_every_reply_button_answers(): void
    {
        config(['telegram.token' => '123:TEST', 'telegram.username' => 'b', 'telegram.mode' => 'polling']);
        Queue::fake();
        $g = AcademicGroup::create(['name' => 'G-1']);
        $roles = [1001 => Role::SuperAdmin, 1002 => Role::Head, 1003 => Role::Teacher, 1004 => Role::Student];
        foreach ($roles as $chat => $role) {
            User::create(['role' => $role, 'status' => UserStatus::Active, 'username' => 'u'.$chat, 'last_name' => 'K', 'first_name' => 'A',
                'password' => Str::random(20), 'consent_at' => now(), 'telegram_chat_id' => $chat, 'telegram_linked_at' => now(),
                'academic_group_id' => $role === Role::Student ? $g->id : null]);
        }
        $dead = [];
        foreach (['uz', 'kaa', 'ru', 'en'] as $loc) {
            foreach ($roles as $chat => $role) {
                User::query()->where('telegram_chat_id', $chat)->update(['telegram_locale' => $loc]);
                \Illuminate\Support\Facades\Cache::flush();
                $sent = $this->send($chat, '/start');
                $kb = collect($sent)->map(fn ($x) => is_string($x[1]['reply_markup'] ?? null) ? json_decode($x[1]['reply_markup'], true) : ($x[1]['reply_markup'] ?? null))
                    ->first(fn ($m) => isset($m['keyboard']));
                $this->assertNotNull($kb, "$loc/{$role->value}: no reply keyboard");
                foreach (collect($kb['keyboard'])->flatten(1) as $b) {
                    $label = is_array($b) ? $b['text'] : $b;
                    $out = $this->send($chat, $label);
                    $answers = collect($out)->filter(fn ($x) => in_array($x[0], ['sendMessage', 'editMessageText', 'sendDocument', 'sendPhoto'], true));
                    $assistant = Queue::pushed(\App\Jobs\AssistantReply::class)->count();
                    if ($answers->isEmpty()) {
                        $dead[] = "$loc/{$role->value}: «{$label}» — javob yoʻq";
                    } elseif ($label !== '🤖 '.__('bot.menu_ask', [], $loc) && $assistant > 0) {
                        $dead[] = "$loc/{$role->value}: «{$label}» — AI yordamchiga ketdi";
                    }
                    Queue::fake();
                    $this->send($chat, '/menu');
                }
            }
        }
        $this->assertSame([], $dead, implode("\n", $dead));
    }

    public function test_stale_or_altered_reply_buttons_still_work(): void
    {
        config(['telegram.token' => '123:TEST', 'telegram.username' => 'b', 'telegram.mode' => 'polling']);
        Queue::fake();
        User::create(['role' => Role::Head, 'status' => UserStatus::Active, 'username' => 'head1', 'last_name' => 'K', 'first_name' => 'A',
            'password' => Str::random(20), 'consent_at' => now(), 'telegram_chat_id' => 2002, 'telegram_linked_at' => now(), 'telegram_locale' => 'ru']);
        $menuText = fn (array $out) => collect($out)->filter(fn ($x) => $x[0] === 'sendMessage')->pluck('1.text')->implode("\n");

        // Telefon emoji variant belgisini olib tashlagan: “⚠ …” (U+FE0F siz)
        $this->send(2002, '/start');
        $out = $this->send(2002, '⚠ '.__('bot.menu_reviews', [], 'ru'));
        $this->assertNotEmpty($menuText($out));
        Queue::assertNothingPushed();

        // Til almashgan, telefonda eski (oʻzbekcha) tugma qolgan
        $out = $this->send(2002, '📝 '.__('bot.menu_tasks_approval', [], 'uz'));
        $this->assertStringContainsString(__('bot.no_pending_tasks', [], 'ru'), $menuText($out));

        // Tugma nomi tarjimada oʻzgargan (eski nom) — belgi boʻyicha topiladi
        $out = $this->send(2002, '📝 Задачи на утверждении (старое)');
        $this->assertStringContainsString(__('bot.no_pending_tasks', [], 'ru'), $menuText($out));
        Queue::assertNotPushed(\App\Jobs\AssistantReply::class);
    }
}

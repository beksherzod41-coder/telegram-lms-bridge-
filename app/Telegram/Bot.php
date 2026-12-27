<?php

namespace App\Telegram;

use App\Enums\AttemptStatus;
use App\Enums\Role;
use App\Enums\TaskStatus;
use App\Enums\UserStatus;
use App\Models\AcademicGroup;
use App\Models\Attempt;
use App\Models\AuditLog;
use App\Models\Certificate;
use App\Models\Course;
use App\Models\Task;
use App\Models\User;
use App\Services\CertificateService;
use App\Services\GradeSheet;
use App\Services\OralDefense;
use App\Services\Settings;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Telegram yangilanishlarini qayta ishlaydi: buyruqlar, tugmalar va koʻp bosqichli suhbatlar.
 *
 * Tugma maʼlumoti (callback_data): “boʻlim:amal:id”
 *   m — bosh menyu, set/lang/nt/unl — sozlamalar,
 *   st — talaba, tc — oʻqituvchi, hd — kafedra mudiri, ad — super admin, x — bekor qilish
 */
class Bot
{
    private User $user;

    private int $chatId;

    private ?int $messageId = null;

    /** Tugma maʼlumotining boʻlaklari (masalan, hd:bt:all) */
    private array $cbParts = [];   // tugma bosilgan xabar (tahrirlash uchun)

    private bool $isPhoto = false;    // tugma rasmli xabarda bosilgan boʻlsa — tahrir oʻrniga yangi xabar

    private Closure $t;

    public function __construct(private Api $api, private Reports $reports) {}

    public function handle(array $update): void
    {
        try {
            if (isset($update['message'])) {
                $this->onMessage($update['message']);
            } elseif (isset($update['callback_query'])) {
                $this->onCallback($update['callback_query']);
            }
        } catch (Throwable $e) {
            report($e);
            if (isset($this->chatId, $this->t)) {
                $this->api->sendMessage($this->chatId, ($this->t)('error_generic'));
            }
        } finally {
            auth()->forgetUser();
        }
    }

    // ── Kirish nuqtalari ─────────────────────────────────────

    private function onMessage(array $m): void
    {
        if (($m['chat']['type'] ?? '') !== 'private') {
            return;
        }
        $this->chatId = (int) $m['chat']['id'];
        $text = trim((string) ($m['text'] ?? ''));
        $user = User::query()->where('telegram_chat_id', $this->chatId)->first();
        $this->t = Notify::translator($user?->botLocale() ?? $this->guessLocale($m['from']['language_code'] ?? null));

        if (str_starts_with($text, '/start')) {
            $payload = trim(substr($text, 6));
            if ($payload !== '') {
                $this->link($payload, $m['from'] ?? []);

                return;
            }
        }
        if (! $user) {
            $this->notLinked();

            return;
        }
        if (! $this->enter($user)) {
            return;
        }

        // Pastki tugma bosildi — matn tugma nomi boʻlib keladi
        if ($text !== '' && ($route = $this->keyboardRoute($text)) !== null) {
            $this->clearState();
            $this->ensureKeyboard();
            // Inline tugmada qisqa javob qalqib chiquvchi yozuv boʻladi; pastki tugmada uni xabar qilib yuboramiz
            if (is_string($toast = $this->route($route)) && $toast !== '') {
                $this->send($this->e($toast));
            }

            return;
        }

        $state = $this->state();
        if (in_array($text, ['/start', '/menu'], true) || ($text === '' && ! $state)) {
            $this->clearState();
            $this->ensureKeyboard($text === '/start');
            $this->menu();

            return;
        }
        if ($text === '/help') {
            $this->clearState();
            $this->ensureKeyboard();
            $this->help();

            return;
        }
        if ($text === '/settings' || $text === '/lang') {
            $this->clearState();
            $text === '/lang' ? $this->languageMenu() : $this->settings();

            return;
        }
        if ($state && $text !== '' && ! str_starts_with($text, '/')) {
            $this->onStateInput($state, $text);

            return;
        }
        if ($text !== '' && ! str_starts_with($text, '/')) {
            $this->askAssistant($text);

            return;
        }
        $this->clearState();
        $this->menu();
    }

    /** Erkin matn — yordamchiga savol (navbat orqali javob beriladi) */
    private function askAssistant(string $text): void
    {
        $assistant = app(\App\Ai\Assistant::class);
        if ($refusal = $assistant->refusal($this->user, $text)) {
            $this->send('🤖 '.$this->e($refusal), Api::inline([[Api::button('📋 '.$this->t('btn_menu'), 'm')]]));

            return;
        }
        if (! Cache::add("tg-ask:{$this->user->id}", 1, now()->addSeconds(10))) {
            $this->send($this->t('assistant_wait'));

            return;
        }
        $this->send('⏳ '.$this->t('assistant_thinking'));
        \App\Jobs\AssistantReply::dispatch($this->user->id, mb_substr($text, 0, 1000));
    }

    private function onCallback(array $cq): void
    {
        $msg = $cq['message'] ?? [];
        if (($msg['chat']['type'] ?? '') !== 'private') {
            return;
        }
        $this->chatId = (int) $msg['chat']['id'];
        $this->messageId = (int) ($msg['message_id'] ?? 0) ?: null;
        $this->isPhoto = isset($msg['photo']) || isset($msg['document']);
        $user = User::query()->where('telegram_chat_id', $this->chatId)->first();
        $this->t = Notify::translator($user?->botLocale() ?? 'uz');

        if (! $user) {
            $this->api->answerCallback($cq['id'], ($this->t)('not_linked_short'), true);

            return;
        }
        if (! $this->enter($user)) {
            $this->api->answerCallback($cq['id']);

            return;
        }

        $this->ensureKeyboard();
        $toast = $this->route((string) ($cq['data'] ?? ''));
        $this->api->answerCallback($cq['id'], is_string($toast) ? $toast : null);
    }

    /** “boʻlim:amal:id” → kerakli boʻlim (inline tugma ham, pastki tugma ham shu yerdan oʻtadi) */
    private function route(string $data): ?string
    {
        $parts = explode(':', $data);
        $this->cbParts = $parts;
        $section = $parts[0] ?? '';
        $action = $parts[1] ?? '';
        $id = isset($parts[2]) ? (int) $parts[2] : null;

        return match ($section) {
            'm' => $this->menu(),
            'cmd' => $this->commands(),
            'x' => $this->cancel(),
            'set' => $this->settings(),
            'rl' => $action !== '' ? $this->switchRole($action) : $this->roleMenu(),
            'lang' => $action !== '' ? $this->setLanguage($action) : $this->languageMenu(),
            'nt' => $this->toggleNotify(),
            'unl' => $action === 'ok' ? $this->unlink() : $this->unlinkConfirm(),
            'st' => $this->student($action, $id),
            'tc' => $this->teacher($action, $id),
            'hd' => $this->head($action, $id),
            'ad' => $this->admin($action, $id, $parts),
            'hlp' => $this->help(),
            'ask' => $this->askPrompt(),
            default => null,
        };
    }

    /** Foydalanuvchini joriy qiladi; bloklangan boʻlsa — toʻxtatadi */
    private function enter(User $user): bool
    {
        $this->user = $user;
        if ($user->status === UserStatus::Blocked) {
            $this->api->sendMessage($this->chatId, ($this->t)('blocked'));

            return false;
        }
        auth()->setUser($user);
        app()->setLocale($user->botLocale());

        return true;
    }

    private function guessLocale(?string $code): string
    {
        return match (substr((string) $code, 0, 2)) {
            'ru' => 'ru',
            'en' => 'en',
            default => 'uz',
        };
    }

    // ── Yordamchilar ─────────────────────────────────────────

    private function t(string $key, array $params = []): string
    {
        return ($this->t)($key, $params);
    }

    /** Tugma bosilgan matnli xabarni tahrirlaydi, aks holda yangi xabar yuboradi */
    private function show(string $text, ?array $keyboard = null): void
    {
        if ($this->messageId && ! $this->isPhoto) {
            if ($this->api->editMessage($this->chatId, $this->messageId, $text, $keyboard) !== null
                || str_contains((string) $this->api->lastError, 'not modified')) {
                return;
            }
        }
        $this->api->sendMessage($this->chatId, $text, $keyboard);
    }

    private function send(string $text, ?array $keyboard = null): void
    {
        $this->api->sendMessage($this->chatId, $text, $keyboard);
    }

    private function backRow(string $to = 'm'): array
    {
        return [Api::button('⬅️ '.$this->t('btn_back'), $to)];
    }

    private function e(?string $s): string
    {
        return Api::e($s);
    }

    private function num($v): string
    {
        return str_replace('.', ',', (string) (float) $v);
    }

    // Huquq tekshiruvi — barcha rollar boʻyicha (masalan, mudir oʻqituvchi rolida turib ham
    // eslatmadagi “Tasdiqlash” tugmasini bosa oladi). Menyu esa faqat faol rolga qarab chiziladi.
    private function isTeacher(): bool
    {
        return $this->user->hasAnyRole(Role::Teacher, Role::Head, Role::SuperAdmin) || $this->user->teachesAnything();
    }

    private function isHead(): bool
    {
        return $this->user->hasAnyRole(Role::Head, Role::SuperAdmin);
    }

    private function isAdmin(): bool
    {
        return $this->user->hasAnyRole(Role::SuperAdmin);
    }

    // ── Suhbat holati (masalan, “izoh yozing”) ───────────────

    private function state(): ?array
    {
        return Cache::get("tg-state:{$this->chatId}");
    }

    private function setState(array $state): void
    {
        Cache::put("tg-state:{$this->chatId}", $state, now()->addMinutes(20));
    }

    private function clearState(): void
    {
        Cache::forget("tg-state:{$this->chatId}");
    }

    private function cancel(): ?string
    {
        $this->clearState();
        $this->menu();

        return $this->t('cancelled');
    }

    private function cancelRow(): array
    {
        return [Api::button('✖️ '.$this->t('btn_cancel'), 'x')];
    }

    private function onStateInput(array $state, string $text): void
    {
        match ($state['t'] ?? '') {
            'def' => $this->sendOralDefense((int) $state['a'], $text),
            'ret' => $this->returnTask((int) $state['task'], $text),
            'find' => $this->findUsers($text),
            'bc' => $this->broadcastPreview($state, $text),
            default => $this->menu(),
        };
    }

    // ── Akkauntni bogʻlash ───────────────────────────────────

    private function notLinked(): void
    {
        // Pastki tugma: “Hisobni ulash” — bosilsa shu koʻrsatma qayta chiqadi
        if (Cache::get("tg-kb:{$this->chatId}") !== 'guest') {
            $this->send('⬇️', Api::reply([['🔗 '.$this->t('kb_link')]]));
            Cache::put("tg-kb:{$this->chatId}", 'guest', now()->addDays(60));
        }
        $this->send($this->t('welcome_not_linked'), Api::inline([[Api::link('🌐 '.$this->t('btn_open_site'), route('telegram.show'))]]));
    }

    private function link(string $token, array $from): void
    {
        $userId = preg_match('/^[A-Za-z0-9]{20,64}$/', $token) ? Cache::pull("tg-link:{$token}") : null;
        $user = $userId ? User::query()->find($userId) : null;
        if (! $user) {
            $this->send($this->t('link_expired'), Api::inline([[Api::link('🌐 '.$this->t('btn_open_site'), route('telegram.show'))]]));

            return;
        }
        // Bitta Telegram — bitta akkaunt
        User::query()->where('telegram_chat_id', $this->chatId)->where('id', '!=', $user->id)
            ->update(['telegram_chat_id' => null, 'telegram_linked_at' => null]);
        $user->forceFill([
            'telegram_chat_id' => $this->chatId,
            'telegram_username' => isset($from['username']) ? mb_substr($from['username'], 0, 64) : null,
            'telegram_locale' => $user->telegram_locale ?: $user->locale,
            'telegram_linked_at' => now(),
        ])->save();
        auth()->setUser($user);
        AuditLog::record('telegram.linked', $user);

        $this->t = Notify::translator($user->botLocale());
        if (! $this->enter($user)) {
            return;
        }
        $this->send($this->t('linked_ok', ['name' => $this->e($user->first_name)]));
        $this->ensureKeyboard(true);
        $this->menu();
    }

    // ── Pastki (doimiy) tugmalar ─────────────────────────────
    // Faol rolga qarab chiziladi; rol yoki til oʻzgarsa — yangisi yuboriladi.

    /** @return array<int, array<int, array{0: string, 1: string}>> qatorlar: [nom, marshrut] */
    private function keyboardLayout(?Role $role = null): array
    {
        $u = $this->user;
        $role ??= $u->role;
        $b = fn (string $icon, string $key, string $route) => [$icon.' '.$this->t($key), $route];

        $rows = match ($role) {
            Role::Student => [
                [$b('📋', 'menu_tasks', 'st:tasks'), $b('⏰', 'menu_deadlines', 'st:dl')],
                [$b('📊', 'menu_scores', 'st:scores'), $b('🎓', 'menu_certs', 'st:certs')],
                [$b('🤖', 'menu_ask', 'ask'), $b('❓', 'menu_help', 'hlp')],
            ],
            Role::Teacher => [
                [$b('👥', 'menu_pending_students', 'tc:pend'), $b('⚠️', 'menu_reviews', 'tc:rev')],
                [$b('📈', 'menu_group_stats', 'tc:stats'), $b('📥', 'menu_export', 'tc:xls')],
                [$b('🏠', 'menu_home', 'm'), $b('❓', 'menu_help', 'hlp')],
            ],
            Role::Head => [
                [$b('📝', 'menu_tasks_approval', 'hd:tasks'), $b('🔁', 'menu_retakes', 'hd:rq')],
                [$b('👨‍🏫', 'menu_teacher_stats', 'hd:stats'), $b('📅', 'menu_weekly', 'hd:wk')],
                [$b('⚠️', 'menu_reviews', 'tc:rev'), $b('📢', 'menu_broadcast', 'hd:bc')],
                [$b('🏠', 'menu_home', 'm'), $b('❓', 'menu_help', 'hlp')],
            ],
            Role::SuperAdmin => [
                [$b('📊', 'menu_overview', 'ad:stats'), $b('🔎', 'menu_users', 'ad:find')],
                [$b('📝', 'menu_tasks_approval', 'hd:tasks'), $b('🔁', 'menu_retakes', 'hd:rq')],
                [$b('📅', 'menu_weekly', 'hd:wk'), $b('📢', 'menu_broadcast', 'ad:bc')],
                [$b('🏠', 'menu_home', 'm'), $b('❓', 'menu_help', 'hlp')],
            ],
        };
        $last = [$b('/', 'kb_commands', 'cmd'), $b('⚙️', 'menu_settings', 'set')];
        if ($u->hasSeveralRoles() && $role === $u->role) {
            array_unshift($last, $b('🔄', 'kb_role', 'rl'));
        }
        $rows[] = $last;

        return $rows;
    }

    /** Bosilgan matn pastki tugmami? Boʻlsa — marshrut. Eski (boshqa rol) tugmasi — bosh menyu. */
    private function keyboardRoute(string $text): ?string
    {
        // Telefon emoji variant belgisini (U+FE0F) qoʻshishi yoki olib tashlashi mumkin
        $norm = fn (string $s) => mb_strtolower(trim(preg_replace('/\s+/u', ' ', str_replace("\u{FE0F}", '', $s))));
        $want = $norm($text);
        $prev = $this->t;
        try {
            // 1) Avval bot tilida, keyin boshqa tillarda (til saytda almashgan, telefonda eski tugmalar qolgan)
            foreach (array_unique(array_merge([$this->user->botLocale()], array_keys(config('telegram.locales')))) as $loc) {
                $this->t = Notify::translator($loc);
                foreach ($this->keyboardLayout() as $row) {
                    foreach ($row as [$label, $route]) {
                        if ($norm($label) === $want) {
                            return $route;
                        }
                    }
                }
                // Rol saytda almashtirilgan, telefonda boshqa rol tugmalari qolgan — bosh menyu
                foreach ($this->user->roleList() as $r) {
                    foreach ($this->keyboardLayout($r) as $row) {
                        foreach ($row as [$label]) {
                            if ($norm($label) === $want) {
                                return 'm';
                            }
                        }
                    }
                }
                if ($want === $norm('🔗 '.$this->t('kb_link'))) {
                    return 'm';
                }
            }
            // 2) Tugma nomi tarjimada oʻzgargan boʻlsa — boshidagi belgi boʻyicha (bitta rolda belgilar takrorlanmaydi)
            $this->t = $prev;
            $icon = explode(' ', $want, 2)[0];
            if ($icon !== $want && mb_strlen($want) <= 60 && ! preg_match('/[\p{L}\p{N}]/u', $icon)) {
                foreach ($this->keyboardLayout() as $row) {
                    foreach ($row as [$label, $route]) {
                        if (explode(' ', $norm($label), 2)[0] === $icon) {
                            return $route;
                        }
                    }
                }
            }

            return null;
        } finally {
            $this->t = $prev;
        }
    }

    /** Tugmalar eskirgan boʻlsa (rol, til, rollar soni) — yangisini yuboradi */
    private function ensureKeyboard(bool $force = false): void
    {
        $u = $this->user;
        $sig = implode('|', [$u->role->value, $u->botLocale(), $u->hasSeveralRoles() ? 'n' : '1', 'v4']); // v4: pastki tugmalar hammaga qayta yuboriladi (eski nomli tugmalar yangilansin)
        if (! $force && Cache::get("tg-kb:{$this->chatId}") === $sig) {
            return;
        }
        $rows = array_map(fn ($row) => array_map(fn ($b) => $b[0], $row), $this->keyboardLayout());
        $this->api->sendMessage($this->chatId, '⌨️ '.$this->t('kb_ready', ['role' => $this->e($u->role->label())]),
            Api::reply($rows, $this->t('kb_placeholder')));
        Cache::put("tg-kb:{$this->chatId}", $sig, now()->addDays(60));
        // Chat pastidagi “Ilova” tugmasi ham foydalanuvchi tilida
        if (str_starts_with(route('tg.app'), 'https://')) {
            $this->api->call('setChatMenuButton', ['chat_id' => $this->chatId,
                'menu_button' => ['type' => 'web_app', 'text' => $this->t('menu_button_app'), 'web_app' => ['url' => route('tg.app')]]], 5);
        }
    }

    /** “/ Buyruqlar” tugmasi: bosiladigan buyruqlar roʻyxati (Telegram /buyruqni havola qilib koʻrsatadi) */
    private function commands(): ?string
    {
        $this->send($this->t('commands_list'));

        return null;
    }

    /** Faol rolga mos qisqa yoʻriqnoma */
    private function help(): ?string
    {
        $key = match ($this->user->role) {
            Role::Student => 'help_student',
            Role::Teacher => 'help_teacher',
            Role::Head => 'help_head',
            Role::SuperAdmin => 'help_admin',
        };
        $text = '<b>❓ '.$this->t('menu_help').'</b>'."\n\n".$this->t($key)."\n\n".$this->t('help_common');
        $this->show($text, Api::inline([
            [Api::link('🌐 '.$this->t('btn_open_site'), url('/'))],
            $this->backRow(),
        ]));

        return null;
    }

    private function askPrompt(): ?string
    {
        $this->show($this->t('ask_prompt'), Api::inline([$this->backRow()]));

        return null;
    }

    /** Talaba: yaqin 14 kundagi muddatlar */
    private function studentDeadlines(): ?string
    {
        $u = $this->user;
        if ($u->status !== UserStatus::Active) {
            $this->show($this->t('student_pending'), Api::inline([$this->backRow()]));

            return null;
        }
        $tasks = Task::query()->with('course.subject')
            ->whereIn('course_id', Course::query()->where('academic_group_id', $u->academic_group_id)->pluck('id'))
            ->where('status', TaskStatus::Published->value)
            ->whereNotNull('due_at')->whereBetween('due_at', [now(), now()->addDays(14)])
            ->orderBy('due_at')->limit(15)->get();
        $done = Attempt::query()->where('user_id', $u->id)->whereIn('task_id', $tasks->pluck('id'))
            ->where('status', AttemptStatus::Graded)->pluck('task_id')->flip();

        $lines = $tasks->map(function (Task $task) use ($done) {
            $left = (int) ceil(now()->diffInHours($task->due_at, true) / 24);
            $icon = $done->has($task->id) ? '✅' : ($left <= 2 ? '🔴' : ($left <= 5 ? '🟡' : '🟢'));

            return $icon.' <b>'.$task->due_at->format('d.m H:i').'</b> — '.$this->e($task->course->subject->name).', '
                .$task->number.'. '.$this->e(Str::limit($task->title, 50))
                .($done->has($task->id) ? '' : ' ('.$this->t('days_left', ['n' => max($left, 0)]).')');
        })->implode("\n");

        $this->show('<b>⏰ '.$this->t('menu_deadlines').'</b>'."\n\n".($lines ?: $this->t('no_deadlines')),
            Api::inline([[Api::button('📋 '.$this->t('menu_tasks'), 'st:tasks')], $this->backRow()]));

        return null;
    }

    /** Mudir/admin: tasdiq kutayotgan qayta topshirish soʻrovlari */
    private function retakeRequests(): ?string
    {
        $q = \App\Models\AttemptGrant::query()->forHeads()->with(['task.course.subject', 'task.course.group', 'user', 'grantedBy'])->oldest();
        $total = (clone $q)->count();
        $grants = $q->limit(8)->get();
        if ($grants->isEmpty()) {
            $this->show('<b>🔁 '.$this->t('menu_retakes').'</b>'."\n\n".$this->t('no_retakes'), Api::inline([$this->backRow()]));

            return null;
        }
        $lines = [];
        $rows = [];
        foreach ($grants as $i => $g) {
            $c = $g->task->course;
            $lines[] = ($i + 1).'. <b>'.$this->e($g->user->full_name).'</b> · '.$this->e($c->group->name)
                ."\n   ".$this->e($c->subject->name).', '.$g->task->number.'. '.$this->e(Str::limit($g->task->title, 40))
                ."\n   ".$this->t('teacher').': '.$this->e($g->grantedBy?->short_name ?? '—').' · '.$this->t('retake_days', ['n' => $g->days])
                .($g->note ? "\n   💬 ".$this->e(Str::limit($g->note, 120)) : '');
            if (\App\Services\RetakeGrants::canDecide($g, $this->user)) {
                $rows[] = [Api::button('✅ '.($i + 1).'. '.Str::limit($g->user->last_name, 18), 'hd:ga:'.$g->id), Api::button('✖️ '.($i + 1), 'hd:gr:'.$g->id)];
            }
        }
        $rows[] = $this->backRow();
        $more = $total > $grants->count() ? "\n\n".$this->t('and_more', ['n' => $total - $grants->count()]) : '';
        $this->show('<b>🔁 '.$this->t('menu_retakes').'</b> ('.$total.')'."\n\n".implode("\n\n", $lines).$more, Api::inline($rows));

        return null;
    }


    // ── Bosh menyu ───────────────────────────────────────────

    private function menu(): ?string
    {
        $u = $this->user;
        $rows = [];
        $lines = ['<b>'.$this->e($u->full_name).'</b> · '.$this->e($u->role->label())];

        if ($u->hasRole(Role::Student)) {
            if ($u->status === UserStatus::Pending) {
                $lines[] = "\n".$this->t('student_pending');
            }
            $rows[] = [Api::button('📋 '.$this->t('menu_tasks'), 'st:tasks'), Api::button('📊 '.$this->t('menu_scores'), 'st:scores')];
            $rows[] = [Api::button('⏰ '.$this->t('menu_deadlines'), 'st:dl'), Api::button('🎓 '.$this->t('menu_certs'), 'st:certs')];
        }

        // Faol rol menyusi: rollar bitta menyuda aralashmaydi (saytdagi bilan bir xil)
        $activeHead = $u->hasRole(Role::Head, Role::SuperAdmin);
        $activeAdmin = $u->hasRole(Role::SuperAdmin);
        if ($u->hasRole(Role::Teacher, Role::Head, Role::SuperAdmin)) {
            $pending = $this->reports->pendingStudentsQuery($u)->count();
            $reviews = $this->reports->openReviewsQuery($u)->count();
            $rows[] = [Api::button('👥 '.$this->t('menu_pending_students').($pending ? " ({$pending})" : ''), 'tc:pend')];
            $rows[] = [Api::button('📈 '.$this->t('menu_group_stats'), 'tc:stats'), Api::button('📥 '.$this->t('menu_export'), 'tc:xls')];
            $rows[] = [Api::button('⚠️ '.$this->t('menu_reviews').($reviews ? " ({$reviews})" : ''), 'tc:rev')];
        }

        if ($activeHead) {
            $pendingTasks = Task::query()->where('status', TaskStatus::Pending->value)->count();
            $rows[] = [Api::button('📝 '.$this->t('menu_tasks_approval').($pendingTasks ? " ({$pendingTasks})" : ''), 'hd:tasks')];
            $retakes = \App\Models\AttemptGrant::query()->forHeads()->count();
            $rows[] = [Api::button('🔁 '.$this->t('menu_retakes').($retakes ? " ({$retakes})" : ''), 'hd:rq')];
            $rows[] = [Api::button('👨‍🏫 '.$this->t('menu_teacher_stats'), 'hd:stats'), Api::button('📅 '.$this->t('menu_weekly'), 'hd:wk')];
            if (! $activeAdmin) {
                $rows[] = [Api::button('📢 '.$this->t('menu_broadcast'), 'hd:bc')];
            }
        }

        if ($activeAdmin) {
            $rows[] = [Api::button('📊 '.$this->t('menu_overview'), 'ad:stats'), Api::button('🔎 '.$this->t('menu_users'), 'ad:find')];
            $rows[] = [Api::button('📢 '.$this->t('menu_broadcast'), 'ad:bc')];
        }

        if ($u->hasSeveralRoles()) {
            $rows[] = [Api::button('🔄 '.$this->t('menu_role', ['role' => $u->role->label()]), 'rl')];
        }
        $rows[] = [Api::button('⚙️ '.$this->t('menu_settings'), 'set'), Api::button('❓ '.$this->t('menu_help'), 'hlp')];
        // Mini ilova: saytning oʻzi bot ichida, Telegram orqali kirish (faqat HTTPS da ishlaydi)
        if (str_starts_with(route('tg.app'), 'https://')) {
            array_unshift($rows, [Api::webApp('📱 '.$this->t('btn_open_app'), route('tg.app'))]);
        }
        $this->show(implode("\n", $lines)."\n\n".$this->t('menu_hint'), Api::inline($rows));

        return null;
    }

    // ── Rolni almashtirish (sayt bilan bitta faol rol) ────────

    private function roleMenu(): ?string
    {
        $u = $this->user;
        $rows = [];
        foreach ($u->roleList() as $r) {
            $rows[] = [Api::button(($r === $u->role ? '✅ ' : '').$r->label(), 'rl:'.$r->value)];
        }
        $rows[] = $this->backRow();
        $this->show('<b>'.$this->t('role_pick').'</b>', Api::inline($rows));

        return null;
    }

    private function switchRole(string $value): ?string
    {
        $role = Role::tryFrom($value);
        if (! $role || ! $this->user->switchRole($role)) {
            return $this->t('role_not_yours');
        }
        AuditLog::record('role.switched', $this->user, ['to' => $role->value, 'via' => 'telegram']);
        $this->ensureKeyboard(true);
        $this->menu();

        return $this->t('role_switched', ['role' => $role->label()]);
    }

    // ── Sozlamalar ───────────────────────────────────────────

    private function settings(): ?string
    {
        $u = $this->user;
        $text = '<b>'.$this->t('settings_title').'</b>'
            ."\n\n".$this->t('settings_lang').': '.config('telegram.locales')[$u->botLocale()]
            ."\n".$this->t('settings_notify').': '.($u->telegram_notify ? '🔔 '.$this->t('on') : '🔕 '.$this->t('off'));

        $this->show($text, Api::inline([
            // Til va chiqish yonma-yon; chiqish (botni akkauntdan uzish) tasdiq soʻraydi
            [Api::button('🌐 '.$this->t('btn_language'), 'lang'), Api::button('🚪 '.$this->t('btn_logout'), 'unl')],
            [Api::button($u->telegram_notify ? '🔕 '.$this->t('btn_notify_off') : '🔔 '.$this->t('btn_notify_on'), 'nt')],
            $this->backRow(),
        ]));

        return null;
    }

    private function languageMenu(): ?string
    {
        $rows = collect(config('telegram.locales'))->map(fn ($label, $code) => [Api::button(($code === $this->user->botLocale() ? '✅ ' : '').$label, 'lang:'.$code)])->values()->all();
        $rows[] = $this->backRow('set');
        $this->show($this->t('choose_language'), Api::inline($rows));

        return null;
    }

    private function setLanguage(string $code): ?string
    {
        if (! array_key_exists($code, config('telegram.locales'))) {
            return null;
        }
        $this->user->forceFill(['telegram_locale' => $code])->save();
        $this->t = Notify::translator($code);
        app()->setLocale($code);
        $this->ensureKeyboard(true);
        $this->settings();

        return $this->t('saved');
    }

    private function toggleNotify(): ?string
    {
        $this->user->forceFill(['telegram_notify' => ! $this->user->telegram_notify])->save();
        $this->settings();

        return $this->user->telegram_notify ? $this->t('notify_on_done') : $this->t('notify_off_done');
    }

    private function unlinkConfirm(): ?string
    {
        $this->show('🚪 '.$this->t('unlink_confirm'), Api::inline([
            [Api::button('✅ '.$this->t('btn_yes_unlink'), 'unl:ok'), Api::button('✖️ '.$this->t('btn_cancel'), 'set')],
        ]));

        return null;
    }

    private function unlink(): ?string
    {
        AuditLog::record('telegram.unlinked', $this->user);
        $this->user->forceFill(['telegram_chat_id' => null, 'telegram_linked_at' => null])->save();
        $this->clearState();
        $this->show($this->t('unlinked'));
        $this->api->sendMessage($this->chatId, '🔌', ['remove_keyboard' => true]);
        Cache::forget("tg-kb:{$this->chatId}");

        return null;
    }

    // ── Talaba ───────────────────────────────────────────────

    private function student(string $action, ?int $id): ?string
    {
        if (! $this->user->hasRole(Role::Student)) {
            return $this->t('no_access');
        }

        return match ($action) {
            'tasks' => $this->studentTasks(),
            'scores' => $this->studentScores(),
            'certs' => $this->studentCertificates(),
            'dl' => $this->studentDeadlines(),
            'cert' => $this->sendCertificate($id),
            default => null,
        };
    }

    private function studentTasks(): ?string
    {
        $u = $this->user;
        if ($u->status !== UserStatus::Active) {
            $this->show($this->t('student_pending'), Api::inline([$this->backRow()]));

            return null;
        }
        $courses = Course::query()->with('subject')->where('academic_group_id', $u->academic_group_id)->get();
        $taskIds = Task::query()->whereIn('course_id', $courses->pluck('id'))->where('status', TaskStatus::Published->value)->pluck('id');
        $attempts = Attempt::query()->where('user_id', $u->id)->whereIn('task_id', $taskIds)->orderByDesc('id')->get()->groupBy('task_id');

        $lines = [];
        $buttons = [];
        foreach ($courses as $course) {
            $tasks = $course->publishedTasks()->get();
            if ($tasks->isEmpty()) {
                continue;
            }
            $lines[] = "\n<b>".$this->e($course->subject->name).'</b>';
            foreach ($tasks as $task) {
                $mine = $attempts->get($task->id, collect());
                $best = $mine->where('status', AttemptStatus::Graded)->max('final_score');
                $used = $mine->count();
                $inReview = $mine->whereIn('status', [AttemptStatus::Flagged, AttemptStatus::NeedsGrading, AttemptStatus::Verifying])->isNotEmpty();
                $active = $mine->first(fn ($a) => $a->status === AttemptStatus::InProgress && $a->deadline_at->isFuture());
                $canStart = ! $active && app(\App\Services\AttemptService::class)->cannotStartReason($task, $this->user) === null;

                if ($best !== null) {
                    $icon = '✅';
                    $info = $this->num($best).'/'.$this->num($task->max_score);
                } elseif ($inReview) {
                    $icon = '⏳';
                    $info = $this->t('in_review');
                } elseif ($active) {
                    $icon = '▶️';
                    $info = $this->t('in_progress');
                } elseif ($canStart) {
                    $icon = '🟢';
                    $info = $task->due_at?->isPast() && $task->lateUntil()
                        ? $this->t('late_until', ['d' => $task->lateUntil()->format('d.m H:i'), 'p' => $task->latePenaltyPercent()])
                        : ($task->due_at ? $this->t('until', ['d' => $task->due_at->format('d.m H:i')]) : $this->t('open'));
                } elseif ($task->opens_at && $task->opens_at->isFuture()) {
                    $icon = '🕒';
                    $info = $this->t('opens', ['d' => $task->opens_at->format('d.m H:i')]);
                } else {
                    $icon = '🔒';
                    $info = $this->t('closed');
                }
                $lines[] = "{$icon} {$task->number}. ".$this->e(Str::limit($task->title, 60)).' — '.$info;

                if (($active || (! $inReview && $canStart)) && count($buttons) < 8) {
                    $url = $active ? route('student.attempts.show', $active) : route('student.tasks.intro', $task);
                    $buttons[] = [Api::link('🌐 '.$this->t('btn_start_task', ['n' => $task->number, 's' => Str::limit($course->subject->name, 18)]), $url)];
                }
            }
        }

        $text = '<b>'.$this->t('menu_tasks').'</b>'
            .($lines ? implode("\n", $lines) : "\n\n".$this->t('no_tasks'))
            .($buttons ? "\n\n".$this->t('camera_note') : '');
        $buttons[] = $this->backRow();
        $this->show(mb_substr($text, 0, 4000), Api::inline($buttons));

        return null;
    }

    private function studentScores(): ?string
    {
        $u = $this->user;
        $service = app(CertificateService::class);
        $scale = app(Settings::class)->scale();
        $courses = Course::query()->with('subject')->where('academic_group_id', $u->academic_group_id)->get();

        $lines = [];
        foreach ($courses as $course) {
            $s = $service->status($u, $course);
            $grade = $scale->grade($s['total']);
            $done = $course->publishedTasks()->count() - $s['missing'];
            $lines[] = '<b>'.$this->e($course->subject->name).'</b>'
                ."\n".$this->t('total_score', ['s' => $this->num($s['total']), 'g' => $this->e(__($grade['label'], [], $u->botLocale())), 'm' => $grade['mark']])
                ."\n".$this->t('tasks_done', ['d' => $done, 'n' => $course->publishedTasks()->count()])
                .($s['pending'] ? ' · '.$this->t('in_review_n', ['n' => $s['pending']]) : '')
                ."\n".$this->t('pass_mark', ['p' => $this->num($s['pass'])]);
        }
        $this->show('<b>'.$this->t('menu_scores').'</b>'."\n\n".($lines ? implode("\n\n", $lines) : $this->t('no_courses')),
            Api::inline([[Api::link('🌐 '.$this->t('btn_open_site'), route('student.dashboard'))], $this->backRow()]));

        return null;
    }

    private function studentCertificates(): ?string
    {
        $u = $this->user;
        $service = app(CertificateService::class);
        Course::query()->where('academic_group_id', $u->academic_group_id)->get()->each(fn (Course $c) => $service->maybeIssue($u, $c));
        $certs = $u->certificates()->with('course.subject')->whereNull('revoked_at')->get();

        if ($certs->isEmpty()) {
            $this->show('<b>'.$this->t('menu_certs').'</b>'."\n\n".$this->t('no_certs'), Api::inline([$this->backRow()]));

            return null;
        }
        $lines = $certs->map(fn (Certificate $c) => '🎓 <b>'.$this->e($c->course->subject->name).'</b>'
            ."\n".$this->e($c->serial).' · '.$this->num($c->score).' · '.$this->e($c->grade))->implode("\n\n");
        $rows = $certs->map(fn (Certificate $c) => [Api::button('📄 '.$this->t('btn_pdf').' — '.Str::limit($c->course->subject->name, 30), 'st:cert:'.$c->id)])->all();
        $rows[] = $this->backRow();
        $this->show('<b>'.$this->t('menu_certs').'</b>'."\n\n".$lines, Api::inline($rows));

        return null;
    }

    private function sendCertificate(?int $id): ?string
    {
        $cert = Certificate::query()->where('user_id', $this->user->id)->whereNull('revoked_at')->find($id);
        if (! $cert) {
            return $this->t('not_found');
        }
        $this->api->call('sendChatAction', ['chat_id' => $this->chatId, 'action' => 'upload_document'], 5);
        $pdf = app(CertificateService::class)->pdfContent($cert);
        $this->api->sendDocument($this->chatId, $pdf, $cert->serial.'.pdf', $this->e($cert->course->subject->name));

        return null;
    }

    // ── Oʻqituvchi ───────────────────────────────────────────

    private function teacher(string $action, ?int $id): ?string
    {
        if (! $this->isTeacher() && ! $this->isHead()) {
            return $this->t('no_access');
        }

        return match ($action) {
            'pend' => $this->pendingStudents(),
            'ap' => $this->decideStudent($id, true),
            'rj' => $this->rejectStudentConfirm($id),
            'rjc' => $this->decideStudent($id, false),
            'rjn' => $this->restoreStudentButtons($id),
            'stats' => $this->chooseCourse('tc:sc', 'menu_group_stats'),
            'sc' => $this->courseStats($id),
            'xls' => $this->chooseCourse('tc:xc', 'menu_export'),
            'xc' => $this->exportCourse($id),
            'rev' => $this->openReviews(),
            'def' => $this->askOralDefense($id),
            'ra' => $this->reviewCard($id),
            'rac' => $this->confirmApproveAttempt($id),
            'raok' => $this->approveAttempt($id),
            default => null,
        };
    }

    private function pendingStudents(): ?string
    {
        $q = $this->reports->pendingStudentsQuery($this->user);
        $total = (clone $q)->count();
        if ($total === 0) {
            $this->show($this->t('no_pending_students'), Api::inline([$this->backRow()]));

            return null;
        }
        $this->show($this->t('pending_students_title', ['n' => $total]).($total > 10 ? "\n".$this->t('showing_first', ['n' => 10]) : ''),
            Api::inline([[Api::link('🌐 '.$this->t('btn_open_site'), route('teacher.roster.index'))], $this->backRow()]));

        foreach ($q->limit(10)->get() as $s) {
            $caption = Messages::studentCard($this->t, $s);
            $keyboard = Messages::studentButtons($this->t, $s);
            if ($s->face_photo_path && Storage::disk('local')->exists($s->face_photo_path)) {
                $this->api->sendPhoto($this->chatId, Storage::disk('local')->get($s->face_photo_path), $caption, $keyboard);
            } else {
                $this->send($caption."\n<i>".$this->t('no_photo').'</i>', $keyboard);
            }
        }

        return null;
    }

    private function findPendingStudent(?int $id): ?User
    {
        return $id ? $this->reports->pendingStudentsQuery($this->user)->find($id) : null;
    }

    /** Rasm ostidagi yozuvni yoki matnli xabarni yangilash */
    private function updateCard(string $text, ?array $keyboard = null): void
    {
        if ($this->messageId && $this->isPhoto) {
            $this->api->editCaption($this->chatId, $this->messageId, $text, $keyboard);
        } else {
            $this->show($text, $keyboard);
        }
    }

    private function rejectStudentConfirm(?int $id): ?string
    {
        $s = $this->findPendingStudent($id);
        if (! $s) {
            return $this->t('already_decided');
        }
        $this->updateCard(Messages::studentCard($this->t, $s)."\n\n<b>".$this->t('reject_confirm').'</b>', Api::inline([
            [Api::button('❌ '.$this->t('btn_yes_reject'), 'tc:rjc:'.$s->id), Api::button('⬅️ '.$this->t('btn_back'), 'tc:rjn:'.$s->id)],
        ]));

        return null;
    }

    private function restoreStudentButtons(?int $id): ?string
    {
        $s = $this->findPendingStudent($id);
        if (! $s) {
            return $this->t('already_decided');
        }
        $this->updateCard(Messages::studentCard($this->t, $s), Messages::studentButtons($this->t, $s));

        return null;
    }

    private function decideStudent(?int $id, bool $approve): ?string
    {
        $s = $id ? User::query()->with('group')->find($id) : null;
        if (! $s || ! $s->hasRole(Role::Student) || ! $this->reports->coursesFor($this->user)->pluck('academic_group_id')->contains($s->academic_group_id)) {
            return $this->t('no_access');
        }
        if ($s->status !== UserStatus::Pending) {
            $this->updateCard(Messages::studentCard($this->t, $s)."\n\n".$this->t('already_decided_status', ['s' => $this->e($s->status->label())]));

            return $this->t('already_decided');
        }
        if ($approve) {
            $s->update(['status' => UserStatus::Active, 'approved_by' => $this->user->id, 'approved_at' => now()]);
            AuditLog::record('student.approved', $s, ['via' => 'telegram']);
            $result = '✅ '.$this->t('student_approved', ['by' => $this->e($this->user->short_name)]);
        } else {
            $s->update(['status' => UserStatus::Blocked]);
            AuditLog::record('student.rejected', $s, ['via' => 'telegram']);
            $result = '❌ '.$this->t('student_rejected', ['by' => $this->e($this->user->short_name)]);
        }
        $this->updateCard(Messages::studentCard($this->t, $s)."\n\n<b>".$result.'</b>');

        return $approve ? $this->t('done_approved') : $this->t('done_rejected');
    }

    private function chooseCourse(string $prefix, string $titleKey): ?string
    {
        $courses = $this->reports->coursesFor($this->user);
        if ($courses->isEmpty()) {
            $this->show($this->t('no_courses'), Api::inline([$this->backRow()]));

            return null;
        }
        if ($courses->count() === 1) {
            return $prefix === 'tc:sc' ? $this->courseStats($courses->first()->id) : $this->exportCourse($courses->first()->id);
        }
        $rows = $courses->take(40)->map(fn (Course $c) => [Api::button(Str::limit($c->subject->name, 28).' · '.$c->group->name, $prefix.':'.$c->id)])->all();
        $rows[] = $this->backRow();
        $this->show('<b>'.$this->t($titleKey).'</b>'."\n\n".$this->t('choose_course'), Api::inline($rows));

        return null;
    }

    private function course(?int $id): ?Course
    {
        return $id ? $this->reports->coursesFor($this->user)->firstWhere('id', $id) : null;
    }

    private function courseStats(?int $id): ?string
    {
        $course = $this->course($id);
        if (! $course) {
            return $this->t('no_access');
        }
        $s = $this->reports->courseSummary($course);
        $d = $s['distribution'];
        $tasks = $s['tasks']->filter(fn ($t) => $t['avg'] !== null)->sortBy(fn ($t) => $t['max'] > 0 ? $t['avg'] / $t['max'] : 1)->take(3)
            ->map(fn ($t) => '• '.$t['number'].'. '.$this->e(Str::limit($t['title'], 40)).' — '.$this->num($t['avg']).'/'.$this->num($t['max']))->implode("\n");

        $text = '<b>'.$this->e($course->subject->name).' · '.$this->e($course->group->name).'</b>'
            ."\n\n".$this->t('stats_body', [
                'students' => $s['students'], 'avg' => $this->num($s['avg']), 'below' => $s['below_pass'],
                'flagged' => $s['flagged'], 'pending' => $s['pending'],
            ])
            ."\n\n".$this->t('distribution', ['a' => $d['excellent'], 'b' => $d['good'], 'c' => $d['satisfactory'], 'd' => $d['fail']])
            .($tasks ? "\n\n".$this->t('hardest_tasks')."\n".$tasks : '');

        $this->show($text, Api::inline([
            [Api::button('📥 '.$this->t('menu_export'), 'tc:xc:'.$course->id), Api::link('🌐 '.$this->t('btn_open_site'), route('teacher.dashboard', ['course' => $course->id]))],
            $this->backRow('tc:stats'),
        ]));

        return null;
    }

    private function exportCourse(?int $id): ?string
    {
        $course = $this->course($id);
        if (! $course) {
            return $this->t('no_access');
        }
        $this->api->call('sendChatAction', ['chat_id' => $this->chatId, 'action' => 'upload_document'], 5);
        $sheet = app(GradeSheet::class);
        $this->api->sendDocument($this->chatId, $sheet->xlsx($course), $sheet->filename($course),
            '📥 '.$this->e($course->subject->name).' · '.$this->e($course->group->name));
        AuditLog::record('course.exported', $course, ['via' => 'telegram']);

        return null;
    }

    private function openReviews(): ?string
    {
        $q = $this->reports->openReviewsQuery($this->user);
        $total = (clone $q)->count();
        if ($total === 0) {
            $this->show($this->t('no_reviews'), Api::inline([$this->backRow()]));

            return null;
        }
        $rows = [];
        $lines = [];
        foreach ($q->limit(10)->get() as $a) {
            $icon = $a->status === AttemptStatus::Flagged ? '⚠️' : '✏️';
            $lines[] = $icon.' '.$this->e($a->user->short_name).' · '.$this->e($a->user->group?->name).' — '.$a->task->number.'-'.$this->t('task_short')
                .' ('.$a->submitted_at?->format('d.m').')';
            $rows[] = [$a->status === AttemptStatus::Flagged
                ? Api::button($icon.' '.Str::limit($a->user->short_name, 22).' — '.$a->task->number, 'tc:ra:'.$a->id)
                : Api::link($icon.' '.Str::limit($a->user->short_name, 22).' — '.$a->task->number, route('teacher.attempts.show', $a))];
        }
        $rows[] = $this->backRow();
        $this->show('<b>'.$this->t('menu_reviews').'</b> ('.$total.')'."\n\n".implode("\n", $lines)."\n\n".$this->t('reviews_hint'), Api::inline($rows));

        return null;
    }

    /** Shubhali ish kartasi: qisqa maʼlumot va qaror tugmalari */
    private function reviewCard(?int $id): ?string
    {
        $a = $this->reviewableAttempt($id);
        if (! $a) {
            return $this->t('no_access');
        }
        $a->loadMissing('user.group');
        $text = '⚠️ <b>'.$this->e($a->user->full_name).'</b> · '.$this->e($a->user->group?->name)
            ."\n".$this->e($a->task->course->subject->name).' · '.$a->task->number.'. '.$this->e($a->task->title)
            ."\n\n".$this->t('review_card', [
                'reason' => $this->e($a->flag_reason ?: '—'), 'warn' => $a->warnings_count,
                'score' => $a->auto_score !== null ? $this->num($a->auto_score) : '—', 'max' => $this->num($a->task->max_score),
                'd' => $a->submitted_at?->format('d.m H:i') ?? '—',
            ]);
        $rows = [];
        if ($a->status === AttemptStatus::Flagged && ! $a->answers()->whereNull('score')->exists()) {
            $rows[] = [Api::button('✅ '.$this->t('btn_approve_score'), 'tc:rac:'.$a->id)];
        }
        $rows[] = [Api::button('🎤 '.$this->t('btn_oral_defense'), 'tc:def:'.$a->id)];
        $rows[] = [Api::link('🌐 '.$this->t('btn_open_evidence'), route('teacher.attempts.show', $a))];
        $rows[] = $this->backRow('tc:rev');
        $this->show($text."\n\n".$this->t('review_card_hint'), Api::inline($rows));

        return null;
    }

    private function confirmApproveAttempt(?int $id): ?string
    {
        $a = $this->reviewableAttempt($id);
        if (! $a || $a->status !== AttemptStatus::Flagged) {
            return $this->t('retake_already');
        }
        $this->show($this->t('confirm_approve_attempt', ['name' => $this->e($a->user->full_name), 'score' => $a->auto_score !== null ? $this->num($a->auto_score) : '—']),
            Api::inline([[Api::button('✅ '.$this->t('btn_yes'), 'tc:raok:'.$a->id), Api::button('✖️ '.$this->t('btn_cancel'), 'tc:ra:'.$a->id)]]));

        return null;
    }

    private function approveAttempt(?int $id): ?string
    {
        $a = $this->reviewableAttempt($id);
        if (! $a || $a->status !== AttemptStatus::Flagged) {
            return $this->t('retake_already');
        }
        try {
            app(\App\Services\AttemptService::class)->review($a, $this->user, 'approve', note: 'Telegram');
        } catch (\RuntimeException $e) {
            return mb_substr($e->getMessage(), 0, 190);
        }
        $a->refresh();
        $this->show('✅ '.$this->t('attempt_approved', ['name' => $this->e($a->user->full_name), 'score' => $this->num($a->final_score)]),
            Api::inline([[Api::button('⬅️ '.$this->t('menu_reviews'), 'tc:rev')]]));

        return null;
    }

    private function reviewableAttempt(?int $id): ?Attempt
    {
        $a = $id ? Attempt::query()->with(['user', 'task.course.subject'])->find($id) : null;
        if (! $a || ! $this->reports->coursesFor($this->user)->contains('id', $a->task->course_id)) {
            return null;
        }

        return $a;
    }

    private function askOralDefense(?int $id): ?string
    {
        $a = $this->reviewableAttempt($id);
        if (! $a) {
            return $this->t('no_access');
        }
        $this->setState(['t' => 'def', 'a' => $a->id]);
        $this->send($this->t('ask_defense', ['name' => $this->e($a->user->full_name)]), Api::inline([$this->cancelRow()]));

        return null;
    }

    private function sendOralDefense(int $attemptId, string $note): void
    {
        $a = $this->reviewableAttempt($attemptId);
        $this->clearState();
        if (! $a) {
            $this->send($this->t('no_access'));

            return;
        }
        app(OralDefense::class)->call($a, $this->user, $note, 'telegram');
        $this->send('✅ '.$this->t('defense_sent', ['name' => $this->e($a->user->full_name)])
            .($a->user->telegram_chat_id ? '' : "\n".$this->t('student_not_linked')), Api::inline([$this->backRow()]));
    }

    // ── Kafedra mudiri ───────────────────────────────────────

    private function head(string $action, ?int $id): ?string
    {
        if (! $this->isHead()) {
            return $this->t('no_access');
        }

        return match ($action) {
            'tasks' => $this->pendingTask($id ?? 0),
            'ap' => $this->approveTask($id),
            'rt' => $this->askReturnTask($id),
            'stats' => $this->teacherStats(),
            'wk' => $this->weeklyNow(),
            'ga', 'gr' => $this->decideRetake($id, $action === 'ga'),
            'rq' => $this->retakeRequests(),
            'bc' => $this->broadcastTarget(),
            'bg' => $this->broadcastGroups($id ?? 0),
            'bt' => $this->askBroadcastText((string) ($this->cbParts[2] ?? '')),
            'btr' => $this->broadcastTranslate(),
            'bs' => $this->broadcastSend(),
            default => null,
        };
    }

    /** Qayta urinish soʻrovi: tasdiqlash yoki rad etish */
    private function decideRetake(?int $id, bool $approve): ?string
    {
        $grant = $id ? \App\Models\AttemptGrant::query()->with('task.course.subject', 'user')->find($id) : null;
        if (! $grant || ! $grant->isPending()) {
            $this->show($this->t('retake_already'), Api::inline([$this->backRow('hd:rq')]));

            return null;
        }
        $service = app(\App\Services\RetakeGrants::class);
        try {
            $approve ? $service->approve($grant, $this->user) : $service->reject($grant, $this->user);
        } catch (\RuntimeException $e) {
            return $this->e($e->getMessage());
        }
        $this->show(($approve ? '✅ ' : '✖️ ').$this->t($approve ? 'retake_approved_done' : 'retake_rejected_done', [
            'student' => $this->e($grant->user->full_name), 'n' => $grant->task->number, 'title' => $this->e($grant->task->title),
        ]), Api::inline([$this->backRow('hd:rq')]));

        return null;
    }

    /** Haftalik hisobotni hozir oʻziga yuborish (soatiga bir marta) */
    private function weeklyNow(): ?string
    {
        if (! \Illuminate\Support\Facades\Cache::add('tg-weekly-now:'.$this->user->id, 1, now()->addHour())) {
            return $this->t('weekly_wait');
        }
        // AI xulosasi 20–40 soniya olishi mumkin — bot javobini ushlab turmaslik uchun navbatda
        \App\Jobs\WeeklyReportTo::dispatch($this->user->id);

        return $this->t('weekly_sent');
    }

    private function pendingTask(int $skip): ?string
    {
        $q = Task::query()->with(['course.subject', 'course.group', 'course.teacher'])->withCount('activeQuestions')
            ->where('status', TaskStatus::Pending->value)->orderBy('course_id')->orderBy('number');
        $total = (clone $q)->count();
        if ($total === 0) {
            $this->show($this->t('no_pending_tasks'), Api::inline([$this->backRow()]));

            return null;
        }
        $skip = $skip % $total;
        $task = $q->skip($skip)->first();
        $c = $task->course;

        $text = $this->t('task_of', ['i' => $skip + 1, 'n' => $total])
            ."\n\n<b>".$this->e($c->subject->name).'</b> · '.$this->e($c->group->name)
            ."\n".$this->t('teacher').': '.$this->e($c->teacher->full_name)
            ."\n\n<b>".$task->number.'. '.$this->e($task->title).'</b>'
            .($task->description ? "\n".$this->e(Str::limit($task->description, 600)) : '')
            ."\n\n".$this->t('task_params', [
                'q' => $task->active_questions_count, 'per' => $task->questions_per_attempt,
                'min' => $task->time_limit_minutes, 'score' => $this->num($task->max_score), 'tries' => $task->max_attempts,
            ])
            ."\n".$this->t('due').': '.($task->due_at?->format('d.m.Y H:i') ?? '—');

        $rows = [
            [Api::button('✅ '.$this->t('btn_approve'), 'hd:ap:'.$task->id), Api::button('↩️ '.$this->t('btn_return'), 'hd:rt:'.$task->id)],
            [Api::link('🌐 '.$this->t('btn_view_questions'), route('head.tasks.show', $task))],
        ];
        if ($total > 1) {
            $rows[] = [Api::button('➡️ '.$this->t('btn_next'), 'hd:tasks:'.($skip + 1))];
        }
        $rows[] = $this->backRow();
        $this->show($text, Api::inline($rows));

        return null;
    }

    private function approveTask(?int $id): ?string
    {
        $task = $id ? Task::query()->find($id) : null;
        if (! $task || $task->status !== TaskStatus::Pending) {
            $this->pendingTask(0);

            return $this->t('already_decided');
        }
        $task->update(['status' => TaskStatus::Published, 'approved_by' => $this->user->id, 'approved_at' => now(), 'review_note' => null]);
        AuditLog::record('task.approved', $task, ['via' => 'telegram']);
        $this->pendingTask(0);

        return $this->t('task_approved', ['n' => $task->number]);
    }

    private function askReturnTask(?int $id): ?string
    {
        $task = $id ? Task::query()->with('course.subject')->find($id) : null;
        if (! $task || $task->status !== TaskStatus::Pending) {
            return $this->t('already_decided');
        }
        $this->setState(['t' => 'ret', 'task' => $task->id]);
        $this->send($this->t('ask_return_note', ['n' => $task->number, 'title' => $this->e($task->title)]), Api::inline([$this->cancelRow()]));

        return null;
    }

    private function returnTask(int $taskId, string $note): void
    {
        $this->clearState();
        $task = Task::query()->find($taskId);
        if (! $task || $task->status !== TaskStatus::Pending) {
            $this->send($this->t('already_decided'));

            return;
        }
        $note = mb_substr($note, 0, 2000);
        $task->update(['status' => TaskStatus::Rejected, 'review_note' => $note]);
        AuditLog::record('task.rejected', $task, ['note' => $note, 'via' => 'telegram']);
        $this->send('↩️ '.$this->t('task_returned', ['n' => $task->number]));
        $this->messageId = null;
        $this->pendingTask(0);
    }

    private function teacherStats(): ?string
    {
        $rows = $this->reports->teacherBreakdown();
        $lines = $rows->map(fn ($r) => '👤 <b>'.$this->e($r['teacher']->short_name).'</b>'
            ."\n".$this->t('teacher_line', [
                'c' => $r['courses'], 's' => $r['students'], 'avg' => $this->num($r['avg']),
                'p' => $r['published'], 't' => $r['tasks'], 'f' => $r['flagged'], 'g' => $r['pending'],
            ]))->implode("\n\n");

        $this->show('<b>'.$this->t('menu_teacher_stats').'</b>'."\n\n".($lines ?: $this->t('no_courses')),
            Api::inline([[Api::link('🌐 '.$this->t('btn_open_site'), route('head.dashboard'))], $this->backRow()]));

        return null;
    }

    // ── Super admin ──────────────────────────────────────────

    private function admin(string $action, ?int $id, array $parts): ?string
    {
        if (! $this->isAdmin()) {
            return $this->t('no_access');
        }

        return match ($action) {
            'stats' => $this->overview(),
            'find' => $this->askFind(),
            'u' => $this->userCard($id),
            'bl' => $this->confirmUserAction($id, 'blc', 'confirm_block'),
            'blc' => $this->blockUser($id),
            'ub' => $this->unblockUser($id),
            'pw' => $this->confirmUserAction($id, 'pwc', 'confirm_password'),
            'pwc' => $this->tempPassword($id),
            'bc' => $this->broadcastTarget(),
            'bg' => $this->broadcastGroups($id ?? 0),
            'bt' => $this->askBroadcastText($parts[2] ?? ''),
            'bs' => $this->broadcastSend(),
            'btr' => $this->broadcastTranslate(),
            'ex' => $this->explainError($id),
            default => null,
        };
    }

    /** Xatoni AI tushuntiradi — navbatda (20–40 soniya), javob alohida xabar boʻlib keladi */
    private function explainError(?int $id): ?string
    {
        if (! $id || ! \App\Ai\ErrorExplainer::get($id)) {
            return $this->t('error_expired');
        }
        if (! \Illuminate\Support\Facades\Cache::add("tg-ex:{$this->user->id}:{$id}", 1, now()->addMinutes(10))) {
            return $this->t('error_explaining');
        }
        \App\Jobs\ExplainError::dispatch($this->user->id, $id);

        return $this->t('error_explaining');
    }

    private function overview(): ?string
    {
        $o = $this->reports->adminOverview();
        $disk = $o['disk'] ? $this->t('disk_line', ['p' => $o['disk']['percent'], 'used' => $o['disk']['used_mb'], 'limit' => $o['disk']['limit_mb']]) : '';
        unset($o['disk']);
        $this->show('<b>'.$this->t('menu_overview').'</b>'."\n\n".$this->t('overview_body', $o).($disk ? "\n".$disk : ''),
            Api::inline([[Api::button('🔄 '.$this->t('btn_refresh'), 'ad:stats')], [Api::link('🌐 '.$this->t('btn_open_site'), route('admin.dashboard'))], $this->backRow()]));

        return null;
    }

    private function askFind(): ?string
    {
        $this->setState(['t' => 'find']);
        $this->send($this->t('ask_find'), Api::inline([$this->cancelRow()]));

        return null;
    }

    private function findUsers(string $query): void
    {
        $q = trim($query);
        if (mb_strlen($q) < 2) {
            $this->send($this->t('ask_find'), Api::inline([$this->cancelRow()]));

            return;
        }
        $users = User::query()->with('group')
            ->where(fn ($w) => $w->where('last_name', 'like', "%{$q}%")->orWhere('first_name', 'like', "%{$q}%")
                ->orWhere('username', 'like', "%{$q}%")->orWhere('hemis_id', 'like', "%{$q}%")->orWhere('phone', 'like', "%{$q}%"))
            ->orderBy('last_name')->limit(10)->get();
        if ($users->isEmpty()) {
            $this->send($this->t('nothing_found'), Api::inline([$this->cancelRow()]));

            return;
        }
        // Qidiruv holati saqlanadi — yana yozsa, qayta qidiriladi
        $rows = $users->map(fn (User $u) => [Api::button(
            ($u->status === UserStatus::Blocked ? '🚫 ' : '').Str::limit($u->full_name, 30).' · '.($u->group?->name ?? $u->role->label()),
            'ad:u:'.$u->id
        )])->all();
        $rows[] = $this->cancelRow();
        $this->send($this->t('found_users', ['n' => $users->count()]), Api::inline($rows));
    }

    private function userCardText(User $u): string
    {
        return '<b>'.$this->e($u->full_name).'</b>'
            ."\n".$this->t('role').': '.$this->e($u->role->label())
            ."\n".$this->t('status').': '.$this->e($u->status->label())
            ."\n".$this->t('login').': <code>'.$this->e($u->username).'</code>'
            .($u->group ? "\n".$this->t('group').': '.$this->e($u->group->name) : '')
            .($u->hemis_id ? "\nHEMIS ID: ".$this->e($u->hemis_id) : '')
            .($u->phone ? "\n".$this->t('phone').': '.$this->e($u->phone) : '')
            ."\n".$this->t('last_login').': '.($u->last_login_at?->format('d.m.Y H:i') ?? '—')
            ."\nTelegram: ".($u->telegram_chat_id ? '✅'.($u->telegram_username ? ' @'.$this->e($u->telegram_username) : '') : '—');
    }

    private function userCard(?int $id): ?string
    {
        $u = $id ? User::query()->with('group')->find($id) : null;
        if (! $u) {
            return $this->t('not_found');
        }
        $rows = [];
        if ($u->id !== $this->user->id) {
            $rows[] = [$u->status === UserStatus::Blocked
                ? Api::button('✅ '.$this->t('btn_unblock'), 'ad:ub:'.$u->id)
                : Api::button('🚫 '.$this->t('btn_block'), 'ad:bl:'.$u->id)];
            $rows[] = [Api::button('🔑 '.$this->t('btn_temp_password'), 'ad:pw:'.$u->id)];
        }
        $rows[] = [Api::link('🌐 '.$this->t('btn_open_site'), route('admin.users.edit', $u))];
        $rows[] = [Api::button('🔎 '.$this->t('btn_search_again'), 'ad:find'), Api::button('⬅️ '.$this->t('btn_menu'), 'm')];
        $this->show($this->userCardText($u), Api::inline($rows));

        return null;
    }

    private function confirmUserAction(?int $id, string $confirmAction, string $questionKey): ?string
    {
        $u = $id ? User::query()->with('group')->find($id) : null;
        if (! $u || $u->id === $this->user->id) {
            return $this->t('no_access');
        }
        $this->show($this->userCardText($u)."\n\n<b>".$this->t($questionKey).'</b>', Api::inline([
            [Api::button('✅ '.$this->t('btn_yes'), 'ad:'.$confirmAction.':'.$u->id), Api::button('✖️ '.$this->t('btn_no'), 'ad:u:'.$u->id)],
        ]));

        return null;
    }

    private function blockUser(?int $id): ?string
    {
        $u = $id ? User::query()->find($id) : null;
        if (! $u || $u->id === $this->user->id) {
            return $this->t('no_access');
        }
        // current_session_id oʻzgaradi — “bitta qurilma” qoidasi foydalanuvchini saytdan chiqaradi
        $u->forceFill(['status' => UserStatus::Blocked, 'current_session_id' => 'blocked-'.Str::random(8)])->save();
        AuditLog::record('user.blocked', $u, ['via' => 'telegram']);
        $this->userCard($u->id);

        return $this->t('user_blocked');
    }

    private function unblockUser(?int $id): ?string
    {
        $u = $id ? User::query()->find($id) : null;
        if (! $u || $u->status !== UserStatus::Blocked) {
            return $this->t('not_found');
        }
        $u->update(['status' => UserStatus::Active]);
        AuditLog::record('user.unblocked', $u, ['via' => 'telegram']);
        $this->userCard($u->id);

        return $this->t('user_unblocked');
    }

    private function tempPassword(?int $id): ?string
    {
        $u = $id ? User::query()->find($id) : null;
        if (! $u || $u->id === $this->user->id) {
            return $this->t('no_access');
        }
        // Parol Telegram orqali yuborilmaydi: u saytda, admin akkauntiga kirgan holda, bir marta koʻrsatiladi
        $password = Str::password(10, symbols: false);
        $u->forceFill(['password' => $password, 'must_change_password' => true, 'current_session_id' => 'reset-'.Str::random(8), 'remember_token' => Str::random(60)])->save();
        $token = Str::random(40);
        Cache::put("temp-password:{$token}", encrypt(['user_id' => $u->id, 'admin_id' => $this->user->id, 'password' => $password]), now()->addMinutes(15));
        AuditLog::record('user.temp_password', $u, ['via' => 'telegram']);
        $this->show($this->userCardText($u)."\n\n".$this->t('temp_password_done'),
            Api::inline([[Api::link('🔑 '.$this->t('btn_view_password'), route('admin.temp-password', $token))], [Api::button('⬅️ '.$this->t('btn_menu'), 'm')]]));

        return null;
    }

    /** Eʼlon tugmalari prefiksi: admin — ad, mudir — hd */
    private function bp(): string
    {
        return $this->isAdmin() ? 'ad' : 'hd';
    }

    private function broadcastTarget(): ?string
    {
        $this->clearState();
        $p = $this->bp();
        $this->show('<b>'.$this->t('menu_broadcast').'</b>'."\n\n".$this->t('broadcast_choose'), Api::inline([
            [Api::button('👥 '.$this->t('btn_all_students'), $p.':bt:all')],
            [Api::button('🎓 '.$this->t('btn_choose_group'), $p.':bg:0')],
            [Api::button('👨‍🏫 '.$this->t('btn_all_staff'), $p.':bt:staff')],
            $this->backRow(),
        ]));

        return null;
    }

    private function broadcastGroups(int $page): ?string
    {
        $per = 12;
        $p = $this->bp();
        $groups = AcademicGroup::query()->orderBy('name')->get();
        $chunk = $groups->slice($page * $per, $per);
        $rows = $chunk->chunk(2)->map(fn ($pair) => $pair->map(fn ($g) => Api::button($g->name, $p.':bt:'.$g->id))->values()->all())->values()->all();
        $nav = [];
        if ($page > 0) {
            $nav[] = Api::button('⬅️', $p.':bg:'.($page - 1));
        }
        if (($page + 1) * $per < $groups->count()) {
            $nav[] = Api::button('➡️', $p.':bg:'.($page + 1));
        }
        if ($nav) {
            $rows[] = $nav;
        }
        $rows[] = $this->backRow($p.':bc');
        $this->show($this->t('choose_group'), Api::inline($rows));

        return null;
    }

    private function broadcastAudience(string $target)
    {
        if ($target === 'staff') {
            return User::query()->whereIn('role', [Role::Teacher->value, Role::Head->value, Role::SuperAdmin->value])
                ->where('status', UserStatus::Active->value)->whereKeyNot($this->user->id);
        }
        $q = User::query()->where('role', Role::Student->value)->where('status', UserStatus::Active->value);
        if ($target !== 'all') {
            $q->where('academic_group_id', (int) $target);
        }

        return $q;
    }

    private function targetName(string $target): string
    {
        return match ($target) {
            'all' => $this->t('all_students'),
            'staff' => $this->t('all_staff'),
            default => AcademicGroup::query()->find((int) $target)?->name ?? '?',
        };
    }

    private function askBroadcastText(string $target): ?string
    {
        if (! in_array($target, ['all', 'staff'], true) && ! AcademicGroup::query()->whereKey((int) $target)->exists()) {
            return $this->t('not_found');
        }
        $this->setState(['t' => 'bc', 'target' => $target]);
        $this->send($this->t('ask_broadcast', ['to' => $this->e($this->targetName($target))]), Api::inline([$this->cancelRow()]));

        return null;
    }

    private function broadcastPreview(array $state, string $text): void
    {
        $target = (string) ($state['target'] ?? 'all');
        $text = mb_substr($text, 0, 3500);
        $this->setState(['t' => 'bc', 'target' => $target, 'text' => $text]);
        $this->sendBroadcastPreview($target, $text, null);
    }

    /** Oldindan koʻrish: tarjima qilingan boʻlsa — 4 tilda */
    private function sendBroadcastPreview(string $target, string $text, ?array $tr): void
    {
        $all = $this->broadcastAudience($target)->count();
        $linked = $this->broadcastAudience($target)->whereNotNull('telegram_chat_id')->count();
        $p = $this->bp();
        $body = $tr
            ? collect($tr)->map(fn ($v, $l) => '<b>'.strtoupper($l === 'kaa' ? 'qq' : $l).':</b> '.$this->e($v))->implode("\n\n")
            : $this->e($text);
        $buttons = [[Api::button('📢 '.$this->t('btn_send'), $p.':bs'), Api::button('✖️ '.$this->t('btn_cancel'), 'x')]];
        if (! $tr && \App\Ai\DeepSeek::enabled()) {
            array_unshift($buttons, [Api::button('🌐 '.$this->t('btn_translate_4'), $p.':btr')]);
        }
        $this->send($this->t('broadcast_preview', ['to' => $this->e($this->targetName($target)), 'linked' => $linked, 'all' => $all])
            ."\n\n———\n".$body."\n———\n\n".($tr ? $this->t('broadcast_translated_hint') : $this->t('broadcast_edit_hint')),
            Api::inline($buttons));
    }

    private function broadcastTranslate(): ?string
    {
        $state = $this->state();
        if (($state['t'] ?? '') !== 'bc' || blank($state['text'] ?? null)) {
            return $this->t('broadcast_expired');
        }
        try {
            $tr = app(\App\Ai\Announcement::class)->translate($state['text'], $this->user);
        } catch (\App\Ai\AiException $e) {
            return mb_substr($e->getMessage(), 0, 190);
        }
        $this->setState($state + ['tr' => $tr]);
        $this->sendBroadcastPreview((string) $state['target'], $state['text'], $tr);

        return null;
    }

    private function broadcastSend(): ?string
    {
        $state = $this->state();
        if (($state['t'] ?? '') !== 'bc' || blank($state['text'] ?? null)) {
            return $this->t('broadcast_expired');
        }
        $this->clearState();
        $target = (string) $state['target'];
        $original = $state['text'];
        $tr = $state['tr'] ?? null;
        $from = $this->e($this->user->short_name);
        $n = 0;
        $this->broadcastAudience($target)->whereNotNull('telegram_chat_id')->chunkById(200, function ($users) use (&$n, $original, $tr, $from) {
            // Eʼlon xabarnomalar oʻchirilgan boʻlsa ham yetkaziladi; har kim oʻz tilida oladi
            $n += Notify::many($users, fn ($t, $loc) => ['📢 <b>'.$t('announcement').'</b>'."\n\n".Api::e($tr[$loc] ?? $original)."\n\n— ".$from], force: true);
        });
        AuditLog::record('telegram.broadcast', null, ['target' => $target, 'sent' => $n, 'translated' => (bool) $tr, 'text' => mb_substr($original, 0, 500)]);
        $this->show('✅ '.$this->t('broadcast_done', ['n' => $n]), Api::inline([[Api::button('⬅️ '.$this->t('btn_menu'), 'm')]]));

        return null;
    }
}

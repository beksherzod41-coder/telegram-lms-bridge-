<?php

namespace Tests\Feature;

use App\Enums\AttemptStatus;
use App\Enums\QuestionKind;
use App\Enums\Role;
use App\Enums\TaskStatus;
use App\Enums\UserStatus;
use App\Models\AcademicGroup;
use App\Models\Attempt;
use App\Models\Course;
use App\Models\Subject;
use App\Models\Task;
use App\Models\User;
use App\Telegram\Bot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class TelegramBotTest extends TestCase
{
    use RefreshDatabase;

    private int $updateId = 1;

    private AcademicGroup $group;

    private Course $course;

    private Task $task;

    private User $admin;

    private User $head;

    private User $teacher;

    private User $student;

    protected function setUp(): void
    {
        parent::setUp();
        config(['telegram.token' => '123:TEST', 'telegram.username' => 'example_bot', 'telegram.mode' => 'polling']);
        Storage::fake('local');
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 77]])]);

        $mk = fn (string $u, Role $r, int $chat, array $extra = []) => User::create(array_merge([
            'role' => $r, 'status' => UserStatus::Active, 'username' => $u, 'last_name' => ucfirst($u), 'first_name' => 'Test',
            'password' => Str::random(20), 'consent_at' => now(), 'telegram_chat_id' => $chat, 'telegram_linked_at' => now(),
        ], $extra));

        $this->group = AcademicGroup::create(['name' => 'ENG-101-25']);
        $this->admin = $mk('admin', Role::SuperAdmin, 1001);
        $this->head = $mk('mudir', Role::Head, 1002);
        $this->teacher = $mk('teacher', Role::Teacher, 1003);
        $this->student = $mk('student', Role::Student, 1004, ['academic_group_id' => $this->group->id, 'hemis_id' => '111']);

        $subject = Subject::create(['name' => 'Nazariy mexanika']);
        $this->course = Course::create(['subject_id' => $subject->id, 'academic_group_id' => $this->group->id, 'teacher_id' => $this->teacher->id]);
        $this->task = $this->course->tasks()->create(['number' => 1, 'title' => 'Muvozanat', 'type' => 'calculation', 'max_score' => 5,
            'questions_per_attempt' => 1, 'time_limit_minutes' => 30, 'max_attempts' => 1, 'status' => TaskStatus::Draft]);
        $this->task->questions()->create(['kind' => QuestionKind::Numeric, 'body' => 'F={F}', 'answer_formula' => 'F*2',
            'params' => ['F' => ['min' => 10, 'max' => 50, 'step' => 5]], 'points' => 1]);
    }

    // ── Yordamchilar ─────────────────────────────────────────

    private function message(int $chat, string $text): void
    {
        app(Bot::class)->handle(['update_id' => $this->updateId++, 'message' => [
            'message_id' => 5, 'chat' => ['id' => $chat, 'type' => 'private'], 'from' => ['id' => $chat, 'username' => 'u'.$chat], 'text' => $text,
        ]]);
    }

    private function press(int $chat, string $data, bool $photo = false): void
    {
        $msg = ['message_id' => 50, 'chat' => ['id' => $chat, 'type' => 'private'], 'text' => 'x'];
        if ($photo) {
            $msg['photo'] = [['file_id' => 'p']];
        }
        app(Bot::class)->handle(['update_id' => $this->updateId++, 'callback_query' => [
            'id' => 'cb'.$this->updateId, 'from' => ['id' => $chat], 'message' => $msg, 'data' => $data,
        ]]);
    }

    /** Telegram’ga yuborilgan soʻrovlar: [method, params] */
    private function sent(?int $chat = null, ?string $method = null): array
    {
        return collect(Http::recorded())->map(function ($pair) {
            /** @var Request $req */
            $req = $pair[0];
            $method = basename(parse_url($req->url(), PHP_URL_PATH));
            $data = $req->isMultipart()
                ? collect($req->data())->mapWithKeys(fn ($p) => [$p['name'] => is_string($p['contents']) ? $p['contents'] : '[file]'])->all()
                : $req->data();

            return [$method, $data];
        })->filter(fn ($x) => ($chat === null || (string) ($x[1]['chat_id'] ?? '') === (string) $chat)
            && ($method === null || $x[0] === $method))->values()->all();
    }

    private function lastText(int $chat): string
    {
        $all = array_filter($this->sent($chat), fn ($x) => isset($x[1]['text']) || isset($x[1]['caption']));
        $last = end($all);

        return $last ? ($last[1]['text'] ?? $last[1]['caption']) : '';
    }

    private function buttons(int $chat): array
    {
        $all = array_filter($this->sent($chat), fn ($x) => isset($x[1]['reply_markup']));
        $last = end($all);
        $markup = $last[1]['reply_markup'] ?? null;
        $markup = is_string($markup) ? json_decode($markup, true) : $markup;

        return collect($markup['inline_keyboard'] ?? [])->flatten(1)->map(fn ($b) => $b['callback_data'] ?? $b['url'] ?? null)->filter()->values()->all();
    }

    private function fresh(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 77]])]);
        // Http::fake ichidagi yozuvlarni tozalash
        (fn () => $this->recorded = [])->call(Http::getFacadeRoot());
    }

    // ── Testlar ──────────────────────────────────────────────

    public function test_account_linking_by_deep_link(): void
    {
        $user = User::create(['role' => Role::Student, 'status' => UserStatus::Active, 'username' => 'new', 'last_name' => 'Yangi',
            'first_name' => 'Ali', 'password' => Str::random(20), 'academic_group_id' => $this->group->id]);

        $response = $this->actingAs($user)->post('/telegram/link');
        $response->assertRedirect();
        $this->assertStringStartsWith('https://t.me/example_bot?start=', $response->headers->get('Location'));
        $token = substr($response->headers->get('Location'), strlen('https://t.me/example_bot?start='));

        $this->message(5555, '/start '.$token);
        $this->assertSame(5555, (int) $user->fresh()->telegram_chat_id);
        $this->assertStringContainsString('Ali', implode(' ', array_column(array_column($this->sent(5555), 1), 'text')));
        $this->assertContains('st:tasks', $this->buttons(5555));

        // Token bir martalik
        $this->message(6666, '/start '.$token);
        $this->assertNull(User::where('telegram_chat_id', 6666)->first());
        $this->assertStringContainsString('eskirgan', $this->lastText(6666));

        // Ulanmagan foydalanuvchi
        $this->message(7777, 'salom');
        $this->assertStringContainsString('Telegram’ni ulash', $this->lastText(7777));
    }

    public function test_menus_per_role(): void
    {
        $this->message(1004, '/menu');
        $this->assertSame(['st:tasks', 'st:scores', 'st:dl', 'st:certs', 'set', 'hlp'], $this->buttons(1004));

        $this->message(1003, '/menu');
        $this->assertSame(['tc:pend', 'tc:stats', 'tc:xls', 'tc:rev', 'set', 'hlp'], $this->buttons(1003));

        $this->message(1002, '/menu');
        $this->assertContains('hd:tasks', $this->buttons(1002));
        $this->assertContains('tc:pend', $this->buttons(1002));
        $this->assertNotContains('ad:stats', $this->buttons(1002));

        $this->message(1001, '/menu');
        $this->assertContains('ad:stats', $this->buttons(1001));
        $this->assertContains('ad:bc', $this->buttons(1001));

        // Talaba oʻqituvchi tugmasini bossa — ruxsat yoʻq
        $this->fresh();
        $this->press(1004, 'tc:pend');
        $this->assertSame([], $this->sent(1004, 'sendPhoto'));
    }

    public function test_bottom_keyboard_is_collapsible_and_has_commands_button(): void
    {
        $this->message(1004, '/start');
        $kb = collect($this->sent(1004, 'sendMessage'))->map(fn ($x) => is_string($x[1]['reply_markup'] ?? null) ? json_decode($x[1]['reply_markup'], true) : ($x[1]['reply_markup'] ?? null))
            ->first(fn ($m) => isset($m['keyboard']));
        $this->assertNotNull($kb);
        $this->assertFalse($kb['is_persistent']);
        $this->assertTrue($kb['one_time_keyboard']);
        $labels = collect($kb['keyboard'])->flatten(1)->pluck('text')->all();
        $this->assertContains('/ Buyruqlar', $labels);

        $this->fresh();
        $this->message(1004, '/ Buyruqlar');
        $this->assertStringContainsString('/settings', $this->lastText(1004));
        $this->assertStringContainsString('⌨️', $this->lastText(1004));
    }

    public function test_language_and_notification_settings(): void
    {
        $this->press(1004, 'lang:ru');
        $this->assertSame('ru', $this->student->fresh()->telegram_locale);
        $this->assertStringContainsString('Настройки', $this->lastText(1004));

        $this->press(1004, 'nt');
        $this->assertFalse($this->student->fresh()->telegram_notify);

        // Xabarnomalar oʻchiq — natija xabari kelmaydi
        $this->fresh();
        $attempt = $this->makeAttempt(AttemptStatus::NeedsGrading);
        $attempt->update(['status' => AttemptStatus::Graded, 'final_score' => 4]);
        $this->assertSame([], $this->sent(1004));

        $this->press(1004, 'lang:kaa');
        $this->assertStringContainsString('Sazlawlar', $this->lastText(1004));
    }

    private function makeAttempt(AttemptStatus $status): Attempt
    {
        $this->task->update(['status' => TaskStatus::Published]);

        return Attempt::create(['task_id' => $this->task->id, 'user_id' => $this->student->id, 'variant_seed' => 1,
            'status' => $status, 'started_at' => now()->subMinutes(20), 'deadline_at' => now()->addMinutes(10),
            'submitted_at' => now(), 'auto_score' => 5, 'flag_reason' => 'Juda tez']);
    }

    public function test_student_tasks_scores_and_result_notification(): void
    {
        $this->task->update(['status' => TaskStatus::Published, 'due_at' => now()->addDays(3)]);
        $this->fresh();
        $this->press(1004, 'st:tasks');
        $this->assertStringContainsString('Muvozanat', $this->lastText(1004));
        $this->assertContains(route('student.tasks.intro', $this->task), $this->buttons(1004));

        $this->press(1004, 'st:scores');
        $this->assertStringContainsString('Nazariy mexanika', $this->lastText(1004));

        $this->press(1004, 'st:certs');
        $this->assertStringContainsString('sertifikat yoʻq', $this->lastText(1004));

        $this->fresh();
        $attempt = $this->makeAttempt(AttemptStatus::NeedsGrading);
        $attempt->update(['status' => AttemptStatus::Graded, 'final_score' => 4.5]);
        $this->assertStringContainsString('4,5 / 5', $this->lastText(1004));
    }

    public function test_teacher_gets_flagged_and_calls_oral_defense(): void
    {
        $attempt = $this->makeAttempt(AttemptStatus::InProgress);
        $this->fresh();
        $attempt->update(['status' => AttemptStatus::Flagged]);
        $this->assertStringContainsString('Shubhali ish', $this->lastText(1003));
        $this->assertContains('tc:def:'.$attempt->id, $this->buttons(1003));

        $this->press(1003, 'tc:def:'.$attempt->id);
        $this->fresh();
        $this->message(1003, '5-dekabr, 312-xona');
        $this->assertStringContainsString('ogʻzaki himoyaga', $this->lastText(1004));
        $this->assertStringContainsString('312-xona', $this->lastText(1004));
        $this->assertDatabaseHas('audit_logs', ['action' => 'attempt.oral_defense']);

        // Begona oʻqituvchi chaqira olmaydi
        $other = User::create(['role' => Role::Teacher, 'status' => UserStatus::Active, 'username' => 'o', 'last_name' => 'O', 'first_name' => 'O',
            'password' => Str::random(20), 'telegram_chat_id' => 2000]);
        Course::create(['subject_id' => Subject::create(['name' => 'Boshqa'])->id, 'academic_group_id' => AcademicGroup::create(['name' => 'X-1'])->id, 'teacher_id' => $other->id]);
        $this->press(2000, 'tc:def:'.$attempt->id);
        $this->assertNull(Cache::get('tg-state:2000'));
    }

    public function test_pending_student_photo_and_approval_from_bot(): void
    {
        Storage::disk('local')->put('faces/x.jpg', 'JPEGDATA');
        $this->fresh();
        $new = User::create(['role' => Role::Student, 'status' => UserStatus::Pending, 'username' => 'p', 'last_name' => 'Pending',
            'first_name' => 'Talaba', 'password' => Str::random(20), 'academic_group_id' => $this->group->id, 'face_photo_path' => 'faces/x.jpg',
            'telegram_chat_id' => 3000]);
        $photo = $this->sent(1003, 'sendPhoto');
        $this->assertCount(1, $photo);
        $this->assertStringContainsString('Pending Talaba', $photo[0][1]['caption']);

        $this->press(1003, 'tc:rj:'.$new->id, photo: true);
        $this->assertSame(UserStatus::Pending, $new->fresh()->status); // faqat tasdiqlash soʻraldi
        $this->fresh();
        $this->press(1003, 'tc:ap:'.$new->id, photo: true);
        $this->assertSame(UserStatus::Active, $new->fresh()->status);
        $this->assertNotEmpty($this->sent(1003, 'editMessageCaption'));
        $this->assertStringContainsString('tasdiqlandi', $this->lastText(3000));

        // Qayta bosish — qaror qabul qilingan
        $this->press(1003, 'tc:rjc:'.$new->id, photo: true);
        $this->assertSame(UserStatus::Active, $new->fresh()->status);
    }

    public function test_head_approves_and_returns_tasks_and_teacher_gets_digest(): void
    {
        $t2 = $this->course->tasks()->create(['number' => 2, 'title' => 'Ishqalanish', 'type' => 'calculation', 'max_score' => 5,
            'questions_per_attempt' => 1, 'time_limit_minutes' => 30, 'max_attempts' => 1, 'status' => TaskStatus::Draft]);
        $this->task->update(['status' => TaskStatus::Pending]);
        $t2->update(['status' => TaskStatus::Pending]);

        $this->fresh();
        $this->artisan('telegram:tick')->assertSuccessful();
        $this->assertStringContainsString('Tasdiqqa 2 ta vazifa', $this->lastText(1002));
        $this->assertStringContainsString('Tasdiqqa 2 ta vazifa', $this->lastText(1001));   // adminga ham

        $this->press(1002, 'hd:tasks');
        $this->assertStringContainsString('Muvozanat', $this->lastText(1002));
        $this->press(1002, 'hd:ap:'.$this->task->id);
        $this->assertSame(TaskStatus::Published, $this->task->fresh()->status);

        $this->press(1002, 'hd:rt:'.$t2->id);
        $this->message(1002, 'Savollar kam');
        $this->assertSame(TaskStatus::Rejected, $t2->fresh()->status);
        $this->assertSame('Savollar kam', $t2->fresh()->review_note);

        $this->fresh();
        $this->artisan('telegram:tick')->assertSuccessful();
        $teacherText = $this->lastText(1003);
        $this->assertStringContainsString('1 ta vazifani tasdiqladi', $teacherText);
        $this->assertStringContainsString('Savollar kam', $teacherText);
        // Yangi vazifa ochildi — talabaga
        $this->assertStringContainsString('Yangi vazifa ochildi', implode("\n", array_map(fn ($x) => $x[1]['text'] ?? '', $this->sent(1004))));

        // Ikkinchi marta yuborilmaydi
        $this->fresh();
        $this->artisan('telegram:tick')->assertSuccessful();
        $this->assertSame([], $this->sent(1004));

        $this->press(1002, 'hd:stats');
        $this->assertStringContainsString('Teacher', $this->lastText(1002));
    }

    public function test_deadline_reminders(): void
    {
        $this->task->update(['status' => TaskStatus::Published, 'due_at' => now()->addHours(20)]);
        $this->fresh();
        $this->artisan('telegram:tick');
        $texts = implode("\n", array_map(fn ($x) => $x[1]['text'] ?? '', $this->sent(1004)));
        $this->assertStringContainsString('Yangi vazifa ochildi', $texts);
        $this->assertStringContainsString('24 soatdan kam', $texts);

        $this->travel(21)->hours();
        $this->fresh();
        $this->artisan('telegram:tick');
        $this->assertStringContainsString('Topshirmaganlar: <b>1</b> / 1', $this->lastText(1003));
    }

    public function test_admin_block_temp_password_and_broadcast(): void
    {
        $this->press(1001, 'ad:stats');
        $this->assertStringContainsString('Talabalar', $this->lastText(1001));

        $this->press(1001, 'ad:find');
        $this->message(1001, 'Student');
        $this->assertContains('ad:u:'.$this->student->id, $this->buttons(1001));

        $this->press(1001, 'ad:bl:'.$this->student->id);
        $this->assertSame(UserStatus::Active, $this->student->fresh()->status);
        $this->press(1001, 'ad:blc:'.$this->student->id);
        $this->assertSame(UserStatus::Blocked, $this->student->fresh()->status);
        $this->message(1004, '/menu');
        $this->assertStringContainsString('bloklangan', $this->lastText(1004));
        $this->press(1001, 'ad:ub:'.$this->student->id);
        $this->assertSame(UserStatus::Active, $this->student->fresh()->status);

        // Vaqtinchalik parol: Telegram’da koʻrsatilmaydi, faqat saytda bir marta
        $oldHash = $this->student->fresh()->password;
        $this->fresh();
        $this->press(1001, 'ad:pwc:'.$this->student->id);
        $this->assertNotSame($oldHash, $this->student->fresh()->password);
        $link = collect($this->buttons(1001))->first(fn ($b) => str_contains($b, '/admin/temp-password/'));
        $this->assertNotNull($link);
        foreach ($this->sent() as [, $params]) {
            $this->assertDoesNotMatchRegularExpression('/<code>[A-Za-z0-9]{10}<\/code>/', (string) ($params['text'] ?? ''));
        }
        $page = $this->actingAs($this->admin)->get(parse_url($link, PHP_URL_PATH));
        $page->assertOk();
        preg_match('/font-size:20px">([A-Za-z0-9]{10})</', $page->getContent(), $m);
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check($m[1], $this->student->fresh()->password));
        $this->actingAs($this->admin)->get(parse_url($link, PHP_URL_PATH))->assertNotFound(); // bir martalik
        $this->actingAs($this->head)->get('/admin/temp-password/x')->assertForbidden();

        // Eʼlon guruhga
        $this->press(1001, 'ad:bt:'.$this->group->id);
        $this->message(1001, 'Ertaga dars yoʻq');
        $this->assertStringContainsString('1</b> / 1', $this->lastText(1001));
        $this->fresh();
        $this->press(1001, 'ad:bs');
        $this->assertStringContainsString('Ertaga dars yoʻq', $this->lastText(1004));
        $this->assertDatabaseHas('audit_logs', ['action' => 'telegram.broadcast']);

        // Oddiy talaba admin buyrugʻini ishlata olmaydi
        $this->press(1004, 'ad:blc:'.$this->admin->id);
        $this->assertSame(UserStatus::Active, $this->admin->fresh()->status);
    }

    public function test_teacher_stats_and_excel_export(): void
    {
        $this->press(1003, 'tc:stats');
        $this->assertStringContainsString('Talabalar: 1', $this->lastText(1003));
        $this->fresh();
        $this->press(1003, 'tc:xls');
        $doc = $this->sent(1003, 'sendDocument');
        $this->assertCount(1, $doc);
    }

    public function test_reports_and_webhook(): void
    {
        $this->fresh();
        $this->artisan('telegram:report nightly')->assertSuccessful();
        $this->assertStringContainsString('Kunlik statistika', $this->lastText(1001));
        $this->fresh();
        $this->artisan('telegram:report weekly')->assertSuccessful();
        foreach ([1001, 1002] as $chat) {
            $this->assertStringContainsString('Haftalik', collect($this->sent($chat, 'sendMessage'))->last()[1]['text']);
            $doc = collect($this->sent($chat, 'sendDocument'))->last();
            $this->assertNotNull($doc, 'Excel yuborilmadi');
        }
        $this->assertNotEmpty(Storage::disk('local')->files('reports'));
        $this->assertSame([], $this->sent(1003)); // oddiy oʻqituvchiga hisobot ketmaydi

        $this->fresh();
        $this->artisan('telegram:report daily')->assertSuccessful();
        $this->assertStringContainsString('Kunlik kafedra hisoboti', $this->lastText(1002));
        $this->assertStringContainsString('Kunlik kafedra hisoboti', $this->lastText(1001));

        $attempt = $this->makeAttempt(AttemptStatus::Flagged);
        Attempt::whereKey($attempt->id)->update(['submitted_at' => now()->subDays(4)]);
        $this->artisan('telegram:report stale')->assertSuccessful();
        $this->assertStringContainsString('3 kundan beri', $this->lastText(1002));

        // Webhook: maxfiy kalitsiz — rad etiladi
        config(['telegram.webhook_secret' => str_repeat('s', 30)]);
        $this->postJson('/telegram/webhook/wrong', [])->assertNotFound();
        $this->postJson('/telegram/webhook/'.str_repeat('s', 30), [])->assertForbidden();
        $this->fresh();
        $this->postJson('/telegram/webhook/'.str_repeat('s', 30),
            ['update_id' => 999, 'message' => ['message_id' => 1, 'chat' => ['id' => 1004, 'type' => 'private'], 'text' => '/menu']],
            ['X-Telegram-Bot-Api-Secret-Token' => substr(hash('sha256', str_repeat('s', 30)), 0, 64)])->assertOk();
        $this->assertContains('st:tasks', $this->buttons(1004));
    }

    public function test_weekly_report_ai_summary_is_anonymous_and_on_demand(): void
    {
        config(['ai.key' => 'sk-test']);
        $attempt = $this->makeAttempt(AttemptStatus::Graded);
        Attempt::whereKey($attempt->id)->update(['submitted_at' => now()->subDays(2), 'final_score' => 4]);

        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 77]]),
            'api.deepseek.com/*' => Http::response(['choices' => [['message' => ['content' => json_encode([
                'uz' => ['T1 guruhida faollik yuqori.', 'Shubhali ishlar yoʻq.'],
            ])], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 500, 'completion_tokens' => 300]]),
        ]);

        $this->artisan('telegram:report weekly')->assertSuccessful();
        $text = collect($this->sent(1002, 'sendMessage'))->last()[1]['text'];
        $this->assertStringContainsString('AI Ustoz xulosasi', $text);
        $this->assertStringContainsString($this->teacher->short_name.' guruhida faollik yuqori.', $text); // T1 → ism serverda

        Http::assertSent(function ($r) {
            if (! str_contains($r->url(), 'deepseek')) {
                return false;
            }
            $b = $r->body();

            return str_contains($b, 'T1') && ! str_contains($b, 'Teacher') && ! str_contains($b, 'Student')
                && ! str_contains($b, '111') && str_contains($b, 'ENG-101-25');
        });
        $this->assertSame(1, \App\Models\AiUsage::where('feature', 'report')->count());

        // Botdagi tugma: mudir oʻziga hozir oladi, xulosa keshdan (AI qayta chaqirilmaydi)
        $this->fresh();
        $this->press(1002, 'hd:wk');
        $this->assertStringContainsString('AI Ustoz xulosasi', collect($this->sent(1002, 'sendMessage'))->last()[1]['text']);
        $this->assertNotEmpty($this->sent(1002, 'sendDocument'));
        $this->assertSame(1, \App\Models\AiUsage::where('feature', 'report')->count());
        $this->press(1002, 'hd:wk');
        $this->assertSame(1, count($this->sent(1002, 'sendDocument'))); // soatiga bir marta
        $this->press(1003, 'hd:wk');
        $this->assertSame([], $this->sent(1003, 'sendDocument'));
    }

    public function test_site_pages_render(): void
    {
        // Talabada Telegram “Xavfsizlik” boʻlimining ichida
        $this->actingAs($this->student)->get('/telegram')->assertRedirect(route('student.security').'#telegram');
        $this->actingAs($this->student)->get(route('student.security'))->assertOk()->assertSee('Uzish');
        $fresh = User::create(['role' => Role::Teacher, 'status' => UserStatus::Active, 'username' => 'nt', 'last_name' => 'N', 'first_name' => 'T', 'password' => Str::random(20)]);
        $this->actingAs($fresh)->get('/telegram')->assertOk()->assertSee('Telegram’ni ulash');
        $this->actingAs($fresh)->get('/teacher')->assertOk()->assertSee('Telegram’ni ulash');

        $attempt = $this->makeAttempt(AttemptStatus::Flagged);
        $this->actingAs($this->teacher)->get(route('teacher.attempts.show', $attempt))->assertOk()->assertSee('Ogʻzaki himoyaga chaqirish');
        $this->fresh();
        $this->actingAs($this->teacher)->post(route('teacher.attempts.review', $attempt), ['action' => 'defense', 'note' => 'Dushanba 10.00'])
            ->assertSessionHas('success');
        $this->assertStringContainsString('Dushanba 10.00', $this->lastText(1004));
        $this->assertSame(AttemptStatus::Flagged, $attempt->fresh()->status);
    }

    // ── 7-bosqich: yordamchi, 4 tilli eʼlon, shubhali ish tugmalari ──

    private function fakeAi(array $json): void
    {
        config(['ai.key' => 'sk-test']);
        Http::fake(['api.deepseek.com/*' => Http::response(['choices' => [['message' => ['content' => json_encode($json, JSON_UNESCAPED_UNICODE)], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 300, 'completion_tokens' => 80]])]);
    }

    private function aiCalls(): int
    {
        return collect(Http::recorded())->filter(fn ($p) => str_contains($p[0]->url(), 'deepseek'))->count();
    }

    public function test_assistant_answers_platform_questions_but_never_solves_tasks(): void
    {
        $this->fakeAi(['answer' => 'Muddat vazifa roʻyxatida koʻrsatilgan.']);
        $this->task->update(['status' => TaskStatus::Published, 'due_at' => now()->addDays(3)]);

        $this->message(1004, 'Vazifa muddati qachon tugaydi?');
        $this->assertStringContainsString('Muddat vazifa roʻyxatida koʻrsatilgan.', $this->lastText(1004));
        $this->assertStringContainsString('vazifa masalalarini yechmaydi', $this->lastText(1004));
        Http::assertSent(fn ($r) => str_contains($r->url(), 'deepseek') && str_contains($r->body(), 'Muvozanat')
            && ! str_contains($r->body(), 'Student Test') && ! str_contains($r->body(), '"Student"'));
        $this->assertSame(1, \App\Models\AiUsage::where('feature', 'assistant')->count());

        // Masala yechishni soʻrash — AI’ga umuman yuborilmaydi
        $this->fresh();
        $this->fakeAi(['answer' => 'X']);
        $this->message(1004, 'F=20 kN va L=6 m boʻlsa momentni toping');
        $this->assertStringContainsString('yechmaydi va javob aytmaydi', $this->lastText(1004));
        $this->assertSame(0, $this->aiCalls());

        // Vazifa bajarilayotganda — yordamchi oʻchadi
        $this->makeAttempt(AttemptStatus::InProgress);
        Cache::flush();
        $this->message(1004, 'Kamera nima uchun kerak?');
        $this->assertStringContainsString('Vazifa bajarilayotgan paytda yordamchi ishlamaydi', $this->lastText(1004));
        $this->assertSame(0, $this->aiCalls());
    }

    public function test_head_sends_announcement_in_each_users_language(): void
    {
        $this->student->update(['telegram_locale' => 'ru']);
        $this->fakeAi(['uz' => 'Ertaga dars yoʻq.', 'kaa' => 'Erteń sabaq joq.', 'ru' => 'Завтра занятий нет.', 'en' => 'No class tomorrow.']);

        $this->press(1002, 'hd:bc');
        $this->assertContains('hd:bt:staff', $this->buttons(1002));
        $this->press(1002, 'hd:bt:all');
        $this->message(1002, 'Ertaga dars yoʻq.');
        $this->assertContains('hd:btr', $this->buttons(1002));
        $this->press(1002, 'hd:btr');
        $this->assertStringContainsString('Завтра занятий нет.', $this->lastText(1002));
        $this->assertStringContainsString('Erteń sabaq joq.', $this->lastText(1002));
        $this->press(1002, 'hd:bs');

        $this->assertStringContainsString('Завтра занятий нет.', $this->lastText(1004));
        $this->assertStringNotContainsString('Ertaga dars', $this->lastText(1004));
        $this->assertSame(1, \App\Models\AuditLog::where('action', 'telegram.broadcast')->count());

        // Oddiy oʻqituvchi eʼlon yubora olmaydi
        $this->press(1003, 'hd:bc');
        $this->assertNotContains('hd:bt:all', $this->buttons(1003));
    }

    public function test_teacher_approves_flagged_work_from_bot(): void
    {
        $attempt = $this->makeAttempt(AttemptStatus::Flagged);
        $this->press(1003, 'tc:rev');
        $this->assertContains('tc:ra:'.$attempt->id, $this->buttons(1003));
        $this->press(1003, 'tc:ra:'.$attempt->id);
        $this->assertStringContainsString('Juda tez', $this->lastText(1003));
        $this->assertContains('tc:rac:'.$attempt->id, $this->buttons(1003));
        $this->assertContains('tc:def:'.$attempt->id, $this->buttons(1003));
        $this->press(1003, 'tc:rac:'.$attempt->id);
        $this->press(1003, 'tc:raok:'.$attempt->id);
        $this->assertSame(AttemptStatus::Graded, $attempt->fresh()->status);
        $this->assertSame($this->teacher->id, $attempt->fresh()->reviewed_by);

        // Boshqa fan oʻqituvchisi koʻra olmaydi
        $other = User::create(['role' => Role::Teacher, 'status' => UserStatus::Active, 'username' => 'o', 'last_name' => 'O', 'first_name' => 'O',
            'password' => Str::random(20), 'telegram_chat_id' => 1009, 'telegram_linked_at' => now()]);
        Course::create(['subject_id' => Subject::create(['name' => 'Boshqa'])->id, 'academic_group_id' => $this->group->id, 'teacher_id' => $other->id]);
        $second = $this->makeAttempt(AttemptStatus::Flagged);
        $this->press(1009, 'tc:raok:'.$second->id);
        $this->assertSame(AttemptStatus::Flagged, $second->fresh()->status);
    }

    /** Pastki tugmalar: [[matn, ...], ...] — oxirgi yuborilgan reply keyboard */
    private function replyKeyboard(int $chat): array
    {
        foreach (array_reverse($this->sent($chat)) as [, $p]) {
            $m = $p['reply_markup'] ?? null;
            $m = is_string($m) ? json_decode($m, true) : $m;
            if (isset($m['keyboard'])) {
                return array_map(fn ($row) => array_column($row, 'text'), $m['keyboard']);
            }
        }

        return [];
    }

    public function test_bottom_keyboard_follows_active_role_and_routes_presses(): void
    {
        // Talaba: tugmalar bir marta yuboriladi, keyin qayta yuborilmaydi
        $this->fresh();
        $this->message(1004, '/menu');
        $kb = $this->replyKeyboard(1004);
        $this->assertSame(['📋 Vazifalarim', '⏰ Muddatlar'], $kb[0]);
        $this->assertContains('🤖 Savol berish', $kb[2]);
        $this->fresh();
        $this->message(1004, '/menu');
        $this->assertSame([], $this->replyKeyboard(1004), 'oʻzgarmagan boʻlsa qayta yuborilmaydi');

        // Tugma bosish = matn; yordamchiga ketmaydi, boʻlim ochiladi
        $this->task->update(['status' => TaskStatus::Published, 'due_at' => now()->addDays(3)]);
        $this->message(1004, '⏰ Muddatlar');
        $this->assertStringContainsString('Muvozanat', $this->lastText(1004));
        $this->assertStringContainsString('3 kun qoldi', $this->lastText(1004));
        $this->message(1004, '❓ Yordam');
        $this->assertStringContainsString('Vazifalar faqat saytda', $this->lastText(1004));

        // Mudir: qayta topshirish soʻrovlari roʻyxati va tasdiqlash
        \App\Models\AttemptGrant::create(['task_id' => $this->task->id, 'user_id' => $this->student->id, 'granted_by' => $this->teacher->id, 'note' => 'Kasal edi', 'days' => 2]);
        $this->fresh();
        $this->message(1002, '/menu');
        $this->assertContains('🔁 Qayta topshirish soʻrovlari', array_merge(...$this->replyKeyboard(1002)));
        $this->message(1002, '🔁 Qayta topshirish soʻrovlari');
        $this->assertStringContainsString('Kasal edi', $this->lastText(1002));
        $grant = \App\Models\AttemptGrant::sole();
        $this->assertContains('hd:ga:'.$grant->id, $this->buttons(1002));
        $this->press(1002, 'hd:ga:'.$grant->id);
        $this->assertFalse($grant->fresh()->isPending());

        // Ikki rolli foydalanuvchi: rol almashsa — tugmalar ham almashadi
        $this->head->forceFill(['roles' => ['head', 'teacher']])->save();
        $this->fresh();
        $this->message(1002, '/menu');
        $this->assertContains('🔄 Rolni almashtirish', array_merge(...$this->replyKeyboard(1002)));
        $this->press(1002, 'rl:teacher');
        $this->assertSame(Role::Teacher, $this->head->fresh()->role);
        $this->assertContains('👥 Tasdiq kutayotgan talabalar', array_merge(...$this->replyKeyboard(1002)));
        $this->assertNotContains('📢 Eʼlon yuborish', array_merge(...$this->replyKeyboard(1002)));

        // Eski (mudir) tugmasi bosilsa — huquq berilmaydi, bosh menyu va yangi tugmalar
        $this->fresh();
        $this->message(1002, '📢 Eʼlon yuborish');
        $this->assertSame([], array_filter($this->buttons(1002), fn ($b) => str_starts_with($b, 'hd:b')));
        $this->assertStringContainsString('Kerakli boʻlimni tanlang', $this->lastText(1002));

        // Oddiy savol hali ham yordamchiga boradi
        $this->fakeAi(['answer' => 'Kamera halollik uchun.']);
        $this->message(1004, 'Kamera nima uchun kerak?');
        $this->assertStringContainsString('Kamera halollik uchun.', $this->lastText(1004));
    }
}

<?php

namespace Tests\Feature;

use App\Enums\QuestionKind;
use App\Enums\Role;
use App\Enums\TaskStatus;
use App\Enums\UserStatus;
use App\Models\AcademicGroup;
use App\Models\Course;
use App\Models\Subject;
use App\Models\Task;
use App\Models\User;
use App\Telegram\Bot;
use App\Telegram\WebAppAuth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class TelegramMiniAppTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = '123456:TEST-token_abc';

    private User $student;

    private Task $task;

    protected function setUp(): void
    {
        parent::setUp();
        config(['telegram.token' => self::TOKEN, 'telegram.username' => 'example_bot', 'telegram.mode' => 'polling']);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);

        $group = AcademicGroup::create(['name' => 'ENG-101-25']);
        $teacher = User::create(['role' => Role::Teacher, 'status' => UserStatus::Active, 'username' => 'teacher', 'last_name' => 'T',
            'first_name' => 'T', 'password' => Str::random(20), 'consent_at' => now()]);
        $this->student = User::create(['role' => Role::Student, 'status' => UserStatus::Active, 'username' => 'student', 'last_name' => 'S',
            'first_name' => 'Talaba', 'password' => Str::random(20), 'consent_at' => now(), 'academic_group_id' => $group->id,
            'hemis_id' => '111', 'telegram_chat_id' => 5005, 'telegram_linked_at' => now()]);

        $subject = Subject::create(['name' => 'Nazariy mexanika']);
        $course = Course::create(['subject_id' => $subject->id, 'academic_group_id' => $group->id, 'teacher_id' => $teacher->id]);
        $this->task = $course->tasks()->create(['number' => 1, 'title' => 'Muvozanat', 'type' => 'calculation', 'max_score' => 5,
            'questions_per_attempt' => 1, 'time_limit_minutes' => 30, 'max_attempts' => 1, 'status' => TaskStatus::Published]);
        $this->task->questions()->create(['kind' => QuestionKind::Numeric, 'body' => 'F={F}', 'answer_formula' => 'F*2',
            'params' => ['F' => ['min' => 10, 'max' => 50, 'step' => 5]], 'points' => 1]);
    }

    /** Telegram kabi imzolangan initData */
    private function initData(int $tgId, ?int $authDate = null, string $token = self::TOKEN): string
    {
        $fields = [
            'auth_date' => (string) ($authDate ?? time()),
            'query_id' => 'AAH',
            'user' => json_encode(['id' => $tgId, 'first_name' => 'Talaba', 'language_code' => 'uz']),
        ];
        ksort($fields);
        $check = implode("\n", array_map(fn ($k, $v) => "{$k}={$v}", array_keys($fields), $fields));
        $fields['hash'] = hash_hmac('sha256', $check, hash_hmac('sha256', $token, 'WebAppData', true));

        return http_build_query($fields, '', '&', PHP_QUERY_RFC3986);
    }

    public function test_signature_is_checked(): void
    {
        $this->assertSame(5005, WebAppAuth::user($this->initData(5005))['id']);
        $this->assertNull(WebAppAuth::user($this->initData(5005, token: '999:OTHER')), 'boshqa token bilan imzolangan');
        $this->assertNull(WebAppAuth::user(str_replace('5005', '6006', $this->initData(5005))), 'id almashtirilgan');
        $this->assertNull(WebAppAuth::user($this->initData(5005, time() - 2 * 86400)), 'eskirgan');
        $this->assertNull(WebAppAuth::user(''));
    }

    public function test_linked_user_signs_in_without_password(): void
    {
        $this->postJson(route('tg.auth'), ['init_data' => $this->initData(5005)])
            ->assertOk()->assertJson(['redirect' => route('student.dashboard')]);
        $this->assertAuthenticatedAs($this->student);
        $this->assertTrue(session('tg_app'));
    }

    public function test_bad_or_unlinked_or_blocked_is_refused(): void
    {
        $this->postJson(route('tg.auth'), ['init_data' => $this->initData(5005, token: '999:OTHER')])->assertStatus(422);
        $this->postJson(route('tg.auth'), ['init_data' => $this->initData(7777)])->assertStatus(404);
        $this->student->update(['status' => UserStatus::Blocked]);
        $this->postJson(route('tg.auth'), ['init_data' => $this->initData(5005)])->assertStatus(403);
        $this->assertGuest();
    }

    public function test_exam_does_not_start_inside_mini_app_but_opens_in_browser(): void
    {
        // Test mijozi soʻrovlar orasida sessiya cookie’sini saqlamaydi — “bitta qurilma” qoidasi bu yerda oʻchiriladi
        config(['platform.defaults.single_session' => false]);
        $this->postJson(route('tg.auth'), ['init_data' => $this->initData(5005)])->assertOk();

        $this->get(route('student.tasks.intro', $this->task))->assertOk()->assertSee('data-tg-handoff', false);
        $this->post(route('student.tasks.start', $this->task))->assertRedirect(route('student.tasks.intro', $this->task));
        $this->assertSame(0, $this->student->attempts()->count());

        // Bir martalik havola: brauzerda parolsiz kiradi, mini ilova belgisi yoʻq — imtihonni boshlash mumkin
        $to = parse_url(route('student.tasks.intro', $this->task), PHP_URL_PATH);
        $url = $this->postJson(route('tg.handoff'), ['to' => $to])->assertOk()->json('url');
        $this->flushSession();
        $this->get($url)->assertRedirect($to);
        $this->assertAuthenticatedAs($this->student);
        $this->assertNull(session('tg_app'));
        $this->get(route('student.tasks.intro', $this->task))->assertOk()->assertDontSee('data-tg-handoff', false);

        // Havola bir marta ishlaydi
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->get($url)->assertRedirect(route('login'));
    }

    public function test_mini_app_does_not_kick_out_a_running_exam(): void
    {
        $attempt = app(\App\Services\AttemptService::class)->start($this->task, $this->student);
        $this->assertTrue($attempt->deadline_at->isFuture());

        $this->postJson(route('tg.auth'), ['init_data' => $this->initData(5005)])->assertStatus(409);
        $this->assertGuest();
    }

    public function test_handoff_only_to_own_site_paths(): void
    {
        $this->actingAs($this->student);
        $this->postJson(route('tg.handoff'), ['to' => 'https://evil.example/x'])->assertStatus(422);
        $this->postJson(route('tg.handoff'), ['to' => '//evilexample'])->assertStatus(422);
    }

    public function test_bot_menu_has_app_button_on_https(): void
    {
        config(['app.url' => 'https://example.test']);
        url()->forceRootUrl('https://example.test');
        app(Bot::class)->handle(['update_id' => 1, 'message' => [
            'message_id' => 5, 'chat' => ['id' => 5005, 'type' => 'private'], 'from' => ['id' => 5005], 'text' => '/menu',
        ]]);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'sendMessage')
            && str_contains(json_encode($r['reply_markup'] ?? []), '"web_app":{"url":"https:\/\/example.test\/tg"}'));
    }
}

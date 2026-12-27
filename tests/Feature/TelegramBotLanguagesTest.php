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
use App\Models\User;
use App\Telegram\Bot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Bot har bir tilda: har bir rol uchun barcha tugmalar bosib chiqiladi.
 * Xato boʻlmasligi, tarjima qilinmagan kalit va boshqa til matni qolmasligi kerak.
 */
class TelegramBotLanguagesTest extends TestCase
{
    use RefreshDatabase;

    private int $updateId = 1;

    /** Foydalanuvchi kiritgan maʼlumotlar — tarjima qilinmaydi, tekshiruvdan chiqariladi */
    private array $userData = [];

    private ?string $lastSource = null;

    private array $sources = [];

    /** Bosilmaydigan (qaytarib boʻlmaydigan yoki holatni buzadigan) tugmalar */
    private const SKIP = ['/^unl:ok$/', '/^ad:blc:/', '/^lang:/', '/^rl:/', '/^hd:bs$/', '/^ad:bs$/', '/^tc:rjc:/', '/^ad:pwc:/'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['telegram.token' => '123:TEST', 'telegram.username' => 'example_bot', 'telegram.mode' => 'polling']);
        Storage::fake('local');
        Storage::disk('local')->put('faces/x.jpg', 'JPEGDATA');
        $this->fake();

        $mk = fn (string $u, Role $r, int $chat, array $extra = []) => User::create(array_merge([
            'role' => $r, 'status' => UserStatus::Active, 'username' => $u, 'last_name' => 'Demoyev', 'first_name' => 'Demobek',
            'password' => Str::random(20), 'consent_at' => now(), 'telegram_chat_id' => $chat, 'telegram_linked_at' => now(),
        ], $extra));

        $group = AcademicGroup::create(['name' => 'ENG-101-25']);
        $mk('admin', Role::SuperAdmin, 1001);
        $head = $mk('mudir', Role::Head, 1002);
        $teacher = $mk('teacher', Role::Teacher, 1003);
        $student = $mk('student', Role::Student, 1004, ['academic_group_id' => $group->id, 'hemis_id' => '111']);
        User::create(['role' => Role::Student, 'status' => UserStatus::Pending, 'username' => 'pend', 'last_name' => 'Demoyev',
            'first_name' => 'Demobek', 'password' => Str::random(20), 'academic_group_id' => $group->id, 'face_photo_path' => 'faces/x.jpg']);

        $course = Course::create(['subject_id' => Subject::create(['name' => 'Nazariy mexanika'])->id, 'academic_group_id' => $group->id, 'teacher_id' => $teacher->id]);
        $mkTask = fn (int $n, TaskStatus $s) => tap($course->tasks()->create(['number' => $n, 'title' => 'Muvozanat', 'type' => 'calculation',
            'max_score' => 5, 'questions_per_attempt' => 1, 'time_limit_minutes' => 30, 'max_attempts' => 1, 'status' => $s,
            'due_at' => now()->addDays(3)]), fn ($t) => $t->questions()->create(['kind' => QuestionKind::Numeric, 'body' => 'F={F}',
                'answer_formula' => 'F*2', 'params' => ['F' => ['min' => 10, 'max' => 50, 'step' => 5]], 'points' => 1]));
        $published = $mkTask(1, TaskStatus::Published);
        $mkTask(2, TaskStatus::Pending);
        Attempt::create(['task_id' => $published->id, 'user_id' => $student->id, 'variant_seed' => 1, 'status' => AttemptStatus::Flagged,
            'started_at' => now()->subMinutes(20), 'deadline_at' => now()->addMinutes(10), 'submitted_at' => now(), 'auto_score' => 4, 'flag_reason' => 'Juda tez']);
        \App\Models\AttemptGrant::create(['task_id' => $published->id, 'user_id' => $student->id, 'granted_by' => $teacher->id, 'note' => 'Kasal edi', 'days' => 2]);

        $this->userData = ['Nazariy mexanika', 'Muvozanat', 'ENG-101-25', 'Demoyev', 'Demobek', 'Juda tez', 'Kasal edi', 'F={F}', 'example_bot', 'Mustaqil', 'Ertaga yigʻilish boʻladi', 'Mavzuni aniqlashtiring', 'Ertaga 10:00 da keling'];
    }

    private function fake(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 77]])]);
        (fn () => $this->recorded = [])->call(Http::getFacadeRoot());
    }

    private function update(int $chat, ?string $text = null, ?string $data = null): array
    {
        $this->fake();
        app()->forgetInstance(Bot::class);
        $u = $data === null
            ? ['message' => ['message_id' => 5, 'chat' => ['id' => $chat, 'type' => 'private'], 'from' => ['id' => $chat], 'text' => $text]]
            : ['callback_query' => ['id' => 'cb'.$this->updateId, 'from' => ['id' => $chat], 'data' => $data,
                'message' => ['message_id' => 50, 'chat' => ['id' => $chat, 'type' => 'private'], 'text' => 'x']]];
        app(Bot::class)->handle(['update_id' => $this->updateId++] + $u);
        $this->lastSource = $data ?? $text;

        // [matnlar, callback tugmalar, pastki tugmalar]
        $texts = [];
        $cbs = [];
        $replies = [];
        foreach (Http::recorded() as [$req]) {
            /** @var Request $req */
            $p = $req->isMultipart()
                ? collect($req->data())->mapWithKeys(fn ($x) => [$x['name'] => is_string($x['contents']) ? $x['contents'] : ''])->all()
                : $req->data();
            foreach (['text', 'caption'] as $k) {
                if (! empty($p[$k])) {
                    $texts[] = (string) $p[$k];
                }
            }
            $markup = is_string($p['reply_markup'] ?? null) ? json_decode($p['reply_markup'], true) : ($p['reply_markup'] ?? null);
            foreach (($markup['inline_keyboard'] ?? []) as $row) {
                foreach ($row as $b) {
                    $texts[] = $b['text'];
                    if (isset($b['callback_data'])) {
                        $cbs[] = $b['callback_data'];
                    }
                }
            }
            foreach (($markup['keyboard'] ?? []) as $row) {
                foreach ($row as $b) {
                    $t = is_array($b) ? $b['text'] : $b;
                    $texts[] = $t;
                    $replies[] = $t;
                }
            }
        }

        $this->sources[] = [$this->lastSource, $texts];

        return [$texts, $cbs, $replies];
    }

    /** Boshqa tildagi (oʻzbekcha) matn yoki tarjima qilinmagan kalit */
    private function problems(string $loc, array $texts): array
    {
        $bad = [];
        foreach ($texts as $s) {
            // Til menyusida tillar oʻz nomi bilan yoziladi
            $clean = strip_tags(str_replace(array_merge($this->userData, array_values(config('telegram.locales'))), ' ', $s));
            $clean = preg_replace('~https?://\S+~', ' ', $clean);
            if (preg_match('/\bbot\.[a-z_]+|\b(menu|btn|kb|n|confirm|ask)_[a-z_]+\b/', $clean)) {
                $bad[] = 'KEY: '.$s;
            } elseif ($loc !== 'uz' && preg_match('/[ʻʼ‘]|\b(va|uchun|boʻyicha|kerak|yoʻq|talaba|talabalar|vazifa|vazifalar|oʻqituvchi|guruh|muddat|tanlang|bosing|qiling|yuborish|tasdiqlash|baho|ball toʻplagan)\b/iu', $clean)) {
                $bad[] = 'UZ: '.$s;
            } elseif ($loc === 'en' && preg_match('/\p{Cyrillic}/u', $clean)) {
                $bad[] = 'RU: '.$s;
            } elseif ($loc !== 'ru' && $loc !== 'uz' && preg_match('/\p{Cyrillic}{3,}/u', $clean) && ! preg_match('/Русский/u', $clean)) {
                $bad[] = 'RU: '.$s;
            }
        }

        return $bad;
    }

    public function test_every_bot_screen_in_every_language(): void
    {
        Exceptions::fake();
        $report = [];
        foreach (['uz', 'kaa', 'ru', 'en'] as $loc) {
            foreach ([1001, 1002, 1003, 1004] as $chat) {
                \Illuminate\Support\Facades\DB::beginTransaction();   // har til va rol — bir xil boshlangʻich maʼlumot
                \Illuminate\Support\Facades\Cache::flush();
                $this->update($chat, data: 'lang:uz');
                $this->sources = [];
                // Tilni bot orqali almashtirish
                [$texts] = $this->update($chat, data: 'lang:'.$loc);
                // Bildirishnoma oladigan boshqa foydalanuvchilar ham shu tilda
                User::query()->where('telegram_chat_id', '!=', $chat)->update(['telegram_locale' => $loc]);
                $this->assertSame($loc, User::query()->where('telegram_chat_id', $chat)->value('telegram_locale'));
                $all = $texts;
                $queue = [];
                foreach (['/start', '/menu', '/help', '/settings', '/lang'] as $cmd) {
                    [$t, $c, $r] = $this->update($chat, $cmd);
                    array_push($all, ...$t);
                    array_push($queue, ...$c);
                }
                $seen = [];
                $replies = [];
                for ($i = 0; $i < count($queue) && $i < 400; $i++) {
                    $data = $queue[$i];
                    $key = preg_replace('/\d+/', 'N', $data);
                    if (isset($seen[$key]) || array_filter(self::SKIP, fn ($re) => preg_match($re, $data))) {
                        continue;
                    }
                    $seen[$key] = 1;
                    [$t, $c, $r] = $this->update($chat, data: $data);
                    array_push($all, ...$t);
                    array_push($queue, ...$c);
                    array_push($replies, ...$r);
                    // matn kutayotgan holatni bekor qilamiz
                    $this->update($chat, data: 'x');
                }
                // Matn kutadigan holatlar: qidiruv, vazifani qaytarish, ogʻzaki himoya, eʼlon (faqat koʻrib chiqish)
                $inputs = [1001 => [['ad:find', 'Demoyev'], ['ad:bc', 'Ertaga yigʻilish boʻladi']],
                    1002 => [['hd:rt:2', 'Mavzuni aniqlashtiring'], ['hd:bc', 'Ertaga yigʻilish boʻladi']],
                    1003 => [['tc:def:1', 'Ertaga 10:00 da keling']]];
                foreach ($inputs[$chat] ?? [] as [$cb, $text]) {
                    [$t, $c] = $this->update($chat, data: $cb);
                    array_push($all, ...$t);
                    if ($bt = collect($c)->first(fn ($d) => preg_match('/^(hd|ad):bt:/', $d))) {
                        [$t] = $this->update($chat, data: $bt);
                        array_push($all, ...$t);
                    }
                    [$t, $c] = $this->update($chat, $text);
                    array_push($all, ...$t);
                    $this->update($chat, data: 'x');
                }
                // Pastki (reply) klaviatura tugmalari ham ishlashi kerak
                foreach (array_unique($replies) as $label) {
                    [$t] = $this->update($chat, $label);
                    array_push($all, ...$t);
                    $this->update($chat, data: 'x');
                }
                $generic = __('bot.error_generic', [], $loc);
                foreach (array_unique($all) as $s) {
                    if ($s === $generic) {
                        $report[] = "$loc/$chat: ERROR_GENERIC";
                    }
                }
                foreach ($this->sources as [$src, $tx]) {
                    foreach (array_unique($this->problems($loc, $tx)) as $p) {
                        $report[] = "$loc/$chat [$src]: ".mb_substr(str_replace("\n", ' ⏎ ', $p), 0, 220);
                    }
                }
                $this->sources = [];
                $report[] = "$loc/$chat: screens=".count($seen);
                $report[] = "$loc/$chat: texts=".count(array_unique($all));
                \Illuminate\Support\Facades\DB::rollBack();
            }
        }
        Exceptions::assertNothingReported();
        $this->assertSame([], array_values(array_filter($report, fn ($l) => ! preg_match('/: (screens|texts)=/', $l))), implode("\n", $report));
    }
}

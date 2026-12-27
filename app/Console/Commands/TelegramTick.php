<?php

namespace App\Console\Commands;

use App\Enums\AttemptStatus;
use App\Enums\Role;
use App\Enums\TaskStatus;
use App\Enums\UserStatus;
use App\Models\Attempt;
use App\Models\Task;
use App\Models\User;
use App\Observers\TaskObserver;
use App\Telegram\Messages;
use App\Telegram\Notify;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Har daqiqa: yangi ochilgan vazifalar, “24 soat qoldi”, muddat tugadi,
 * mudirga tasdiqqa kelgan vazifalar, oʻqituvchiga mudir qarori.
 */
class TelegramTick extends Command
{
    protected $signature = 'telegram:tick';

    protected $description = 'Vaqtga bogʻliq Telegram xabarnomalari';

    public function handle(): int
    {
        // Token boʻlmasa ham ishlaydi: talabalarning sayt ichidagi 🔔 xabarlari shu yerdan
        $this->tasksOpened();
        $this->deadlineSoon();
        $this->deadlineEnded();
        self::pendingDigest();
        self::decisionsDigest();

        return self::SUCCESS;
    }

    /** Kalitni band qiladi; avval yuborilgan boʻlsa — false */
    private function once(string $key): bool
    {
        return DB::table('telegram_sent')->insertOrIgnore(['key' => $key, 'sent_at' => now()]) > 0;
    }

    private function wasSent(string $key): bool
    {
        return DB::table('telegram_sent')->where('key', $key)->exists();
    }

    private function students(Task $task)
    {
        return User::query()->where('role', Role::Student->value)->where('status', UserStatus::Active->value)
            ->where('academic_group_id', $task->course->academic_group_id); // Telegramsizlar — saytdagi 🔔 ga
    }

    private function tasksOpened(): void
    {
        $tasks = Task::query()->with(['course.subject', 'course.group'])
            ->where('status', TaskStatus::Published->value)
            ->where(fn ($q) => $q->whereNull('opens_at')->orWhere('opens_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('due_at')->orWhere('due_at', '>', now()))
            ->get();
        $sent = DB::table('telegram_sent')->whereIn('key', $tasks->map(fn ($t) => "task_open:{$t->id}"))->pluck('key')->flip();

        foreach ($tasks as $task) {
            if ($sent->has("task_open:{$task->id}") || ! $this->once("task_open:{$task->id}")) {
                continue;
            }
            Notify::many($this->students($task)->get(), fn ($t, $l) => Messages::taskOpened($t, $l, $task));
        }
    }

    private function deadlineSoon(): void
    {
        $tasks = Task::query()->with(['course.subject'])
            ->where('status', TaskStatus::Published->value)
            ->whereBetween('due_at', [now(), now()->addHours(24)])
            ->where(fn ($q) => $q->whereNull('opens_at')->orWhere('opens_at', '<=', now()))
            ->get();

        foreach ($tasks as $task) {
            // Vazifa endigina ochilgan boʻlsa (24 soatdan kam muddat bilan) — “ochildi” xabarida muddat bor
            if ($task->due_at->diffInHours(now(), true) < 2 || ! $this->once("due24:{$task->id}")) {
                continue;
            }
            $done = Attempt::query()->where('task_id', $task->id)
                ->where('status', '!=', AttemptStatus::Annulled->value)->pluck('user_id');
            Notify::many($this->students($task)->whereNotIn('id', $done)->get(), fn ($t, $l) => Messages::deadlineSoon($t, $l, $task));
        }
    }

    private function deadlineEnded(): void
    {
        $tasks = Task::query()->with(['course.subject', 'course.group', 'course.teacher'])
            ->where('status', TaskStatus::Published->value)
            ->whereBetween('due_at', [now()->subDays(2), now()])
            ->get();

        foreach ($tasks as $task) {
            if ($this->wasSent("task_closed:{$task->id}") || ! $this->once("task_closed:{$task->id}")) {
                continue;
            }
            $students = User::query()->where('role', Role::Student->value)->where('status', UserStatus::Active->value)
                ->where('academic_group_id', $task->course->academic_group_id)->pluck('id');
            $submitted = Attempt::query()->where('task_id', $task->id)->whereIn('user_id', $students)
                ->where('status', '!=', AttemptStatus::Annulled->value)->distinct()->count('user_id');
            $missing = $students->count() - $submitted;
            Notify::send($task->course->teacher, fn ($t, $l) => Messages::deadlineEnded($t, $l, $task, $missing, $students->count()));
        }
    }

    /** Sayt soʻrovi tugagach darhol chaqiriladi (TaskObserver) — daqiqani kutmasdan */
    public static function flushDigests(): void
    {
        if (! filled(config('telegram.token'))) {
            return;
        }
        self::pendingDigest();
        self::decisionsDigest();
    }

    private static function pendingDigest(): void
    {
        $ids = TaskObserver::pull(TaskObserver::PENDING_KEY);
        if (! $ids) {
            return;
        }
        $tasks = Task::query()->with(['course.subject', 'course.group', 'course.teacher'])
            ->whereIn('id', $ids)->where('status', TaskStatus::Pending->value)->get();
        if ($tasks->isEmpty()) {
            return;
        }
        Notify::many(Messages::headsAndAdmins(), fn ($t, $l) => Messages::tasksForApproval($t, $l, $tasks));
    }

    private static function decisionsDigest(): void
    {
        $ids = TaskObserver::pull(TaskObserver::DECIDED_KEY);
        if (! $ids) {
            return;
        }
        $tasks = Task::query()->with(['course.subject', 'course.group', 'course.teacher'])
            ->whereIn('id', $ids)->whereIn('status', [TaskStatus::Published->value, TaskStatus::Rejected->value])->get();
        // Oʻz fanini oʻzi tasdiqlagan mudir/admin ham xabar oladi (qaytarishdagi kabi)

        foreach ($tasks->groupBy(fn (Task $t) => $t->course->teacher_id) as $items) {
            $teacher = $items->first()->course->teacher;
            Notify::send($teacher, fn ($t, $l) => $items->count() === 1
                ? Messages::taskDecision($t, $l, $items->first())
                : Messages::taskDecisions($t, $l, $items));
        }
    }
}

<?php

namespace App\Telegram;

use App\Enums\AttemptStatus;
use App\Enums\Role;
use App\Enums\TaskStatus;
use App\Enums\UserStatus;
use App\Models\Attempt;
use App\Models\Certificate;
use App\Models\Course;
use App\Models\Task;
use App\Models\User;
use App\Services\Analytics;
use App\Services\DiskUsage;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Bot va rejalashtirilgan hisobotlar uchun koʻrsatkichlar.
 */
class Reports
{
    public function __construct(private Analytics $analytics, private DiskUsage $disk) {}

    /** Foydalanuvchi koʻra oladigan kurslar: oʻqituvchi — oʻziniki, mudir va admin — hammasi */
    public function coursesFor(User $user): Collection
    {
        $q = Course::query()->with(['subject', 'group', 'teacher'])->orderBy('id');
        if (! $user->hasRole(Role::SuperAdmin, Role::Head)) {
            $q->where('teacher_id', $user->id);
        }

        return $q->get();
    }

    /** Faqat oʻziga biriktirilgan kurslar (oʻqituvchi menyusi uchun) */
    public function ownCourses(User $user): Collection
    {
        return Course::query()->with(['subject', 'group'])->where('teacher_id', $user->id)->orderBy('id')->get();
    }

    public function pendingStudentsQuery(User $user)
    {
        return User::query()->with('group')
            ->where('role', Role::Student->value)->where('status', UserStatus::Pending->value)
            ->whereIn('academic_group_id', $this->coursesFor($user)->pluck('academic_group_id'))
            ->orderBy('created_at');
    }

    public function openReviewsQuery(User $user)
    {
        $taskIds = Task::query()->whereIn('course_id', $this->coursesFor($user)->pluck('id'))->pluck('id');

        return Attempt::query()->with(['user.group', 'task.course.subject'])
            ->whereIn('task_id', $taskIds)
            ->whereIn('status', [AttemptStatus::Flagged->value, AttemptStatus::NeedsGrading->value])
            ->orderBy('submitted_at');
    }

    public function courseSummary(Course $course): array
    {
        return $this->analytics->courseSummary($course) + [
            'tasks' => $this->analytics->taskAverages($course),
        ];
    }

    /** Oʻqituvchilar kesimi (mudir uchun) */
    public function teacherBreakdown(): Collection
    {
        $courses = Course::query()->with(['subject', 'group', 'teacher'])->get();

        return $courses->groupBy('teacher_id')->map(function (Collection $items) {
            $summaries = $items->map(fn (Course $c) => $this->analytics->courseSummary($c));
            $students = $summaries->sum('students');
            $taskQuery = Task::query()->whereIn('course_id', $items->pluck('id'));

            return [
                'teacher' => $items->first()->teacher,
                'courses' => $items->count(),
                'students' => $students,
                'avg' => $students ? round($summaries->sum(fn ($s) => $s['avg'] * $s['students']) / $students, 1) : 0,
                'flagged' => $summaries->sum('flagged'),
                'pending' => $summaries->sum('pending'),
                'published' => (clone $taskQuery)->where('status', TaskStatus::Published->value)->count(),
                'tasks' => (clone $taskQuery)->count(),
            ];
        })->sortBy(fn ($r) => $r['teacher']->last_name)->values();
    }

    public function adminOverview(): array
    {
        $byRole = User::query()->selectRaw('role, status, COUNT(*) as n')->groupBy('role', 'status')->get();
        $count = fn (string $role, ?string $status = null) => (int) $byRole->where('role', $role)
            ->when($status, fn ($c) => $c->where('status', $status))->sum('n');
        $today = Carbon::today();

        return [
            'students' => $count(Role::Student->value),
            'students_pending' => $count(Role::Student->value, UserStatus::Pending->value),
            'blocked' => (int) $byRole->where('status', UserStatus::Blocked->value)->sum('n'),
            'teachers' => User::query()->withRole(Role::Teacher)->count(),
            'heads' => User::query()->withRole(Role::Head)->count(),
            'linked' => User::query()->whereNotNull('telegram_chat_id')->count(),
            'courses' => Course::query()->count(),
            'published' => Task::query()->where('status', TaskStatus::Published->value)->count(),
            'pending_tasks' => Task::query()->where('status', TaskStatus::Pending->value)->count(),
            'attempts_today' => Attempt::query()->where('started_at', '>=', $today)->count(),
            'graded' => Attempt::query()->where('status', AttemptStatus::Graded->value)->count(),
            'flagged' => Attempt::query()->whereIn('status', [AttemptStatus::Flagged->value, AttemptStatus::NeedsGrading->value])->count(),
            'certificates' => Certificate::query()->whereNull('revoked_at')->count(),
            'disk' => $this->disk->quota(),
        ];
    }

    public function nightly(Carbon $day): array
    {
        $from = $day->copy()->startOfDay();
        $to = $day->copy()->endOfDay();

        return [
            'date' => $day->format('d.m.Y'),
            'registered' => User::query()->where('role', Role::Student->value)->whereBetween('created_at', [$from, $to])->count(),
            'pending' => User::query()->where('role', Role::Student->value)->where('status', UserStatus::Pending->value)->count(),
            'submitted' => Attempt::query()->whereBetween('submitted_at', [$from, $to])->count(),
            'graded' => Attempt::query()->where('status', AttemptStatus::Graded->value)->whereBetween('updated_at', [$from, $to])->count(),
            'flagged' => Attempt::query()->where('status', AttemptStatus::Flagged->value)->whereBetween('submitted_at', [$from, $to])->count(),
            'certificates' => Certificate::query()->whereBetween('issued_at', [$from, $to])->count(),
            'linked' => User::query()->whereNotNull('telegram_chat_id')->count(),
            'disk' => ($q = $this->disk->quota(true)) ? $q['percent'].'%' : '—',
        ];
    }

    /** Kunlik kafedra hisoboti (mudir va admin, kechqurun) */
    public function daily(Carbon $day): array
    {
        $from = $day->copy()->startOfDay();
        $to = $day->copy()->endOfDay();
        $open = [AttemptStatus::Flagged->value, AttemptStatus::NeedsGrading->value];
        $courses = Course::query()->with('teacher')->get();

        $teachers = $courses->groupBy('teacher_id')->map(function (Collection $items) use ($from, $to, $open) {
            $taskIds = Task::query()->whereIn('course_id', $items->pluck('id'))->pluck('id');

            return [
                'name' => (string) $items->first()->teacher?->short_name,
                'submitted' => Attempt::query()->whereIn('task_id', $taskIds)->whereBetween('submitted_at', [$from, $to])->count(),
                'open' => Attempt::query()->whereIn('task_id', $taskIds)->whereIn('status', $open)->count(),
            ];
        })->filter(fn ($r) => $r['submitted'] || $r['open'])->sortBy('name')->values()->all();

        return [
            'date' => $day->format('d.m.Y'),
            'submitted' => Attempt::query()->whereBetween('submitted_at', [$from, $to])->count(),
            'students' => Attempt::query()->whereBetween('submitted_at', [$from, $to])->distinct()->count('user_id'),
            'graded' => Attempt::query()->where('status', AttemptStatus::Graded->value)->whereBetween('updated_at', [$from, $to])->count(),
            'flagged_new' => Attempt::query()->where('status', AttemptStatus::Flagged->value)->whereBetween('submitted_at', [$from, $to])->count(),
            'open' => Attempt::query()->whereIn('status', $open)->count(),
            'pending_tasks' => Task::query()->where('status', TaskStatus::Pending->value)->count(),
            'pending_students' => User::query()->where('role', Role::Student->value)->where('status', UserStatus::Pending->value)->count(),
            'due_tomorrow' => Task::query()->where('status', TaskStatus::Published->value)
                ->whereBetween('due_at', [$from->copy()->addDay(), $to->copy()->addDay()])->count(),
            'teachers' => $teachers,
        ];
    }

    /** Haftalik kafedra hisoboti: soʻnggi 7 kun, oldingi hafta bilan solishtirib */
    public function weekly(?Carbon $today = null): array
    {
        $to = ($today ?? Carbon::today())->copy()->startOfDay();
        $from = $to->copy()->subDays(7);
        $prevFrom = $from->copy()->subDays(7);
        $pass = (float) app(\App\Services\Settings::class)->get('pass_mark');
        $courses = Course::query()->with(['teacher', 'subject', 'group'])->get();
        $summaries = $courses->mapWithKeys(fn (Course $c) => [$c->id => $this->analytics->courseSummary($c)]);

        $teachers = $courses->groupBy('teacher_id')->map(function (Collection $items) use ($from, $to, $summaries) {
            $taskIds = Task::query()->whereIn('course_id', $items->pluck('id'))->pluck('id');
            $s = $items->map(fn (Course $c) => $summaries[$c->id]);
            $students = $s->sum('students');

            return [
                'id' => (int) $items->first()->teacher_id,
                'name' => (string) $items->first()->teacher?->short_name,
                'published' => Task::query()->whereIn('id', $taskIds)->whereBetween('approved_at', [$from, $to])->count(),
                'graded' => Attempt::query()->whereIn('task_id', $taskIds)->where('status', AttemptStatus::Graded->value)->whereBetween('updated_at', [$from, $to])->count(),
                'flagged' => Attempt::query()->whereIn('task_id', $taskIds)->where('status', AttemptStatus::Flagged->value)->count(),
                'needs_grading' => Attempt::query()->whereIn('task_id', $taskIds)->where('status', AttemptStatus::NeedsGrading->value)->count(),
                'avg' => $students ? round($s->sum(fn ($x) => $x['avg'] * $x['students']) / $students, 1) : 0,
            ];
        })->sortBy('name')->values()->all();

        $groups = $courses->map(function (Course $c) use ($from, $to, $summaries) {
            $s = $summaries[$c->id];
            $taskIds = $c->tasks()->pluck('id');
            $active = $taskIds->isEmpty() ? 0 : Attempt::query()->whereIn('task_id', $taskIds)->whereBetween('submitted_at', [$from, $to])->distinct()->count('user_id');

            return [
                'subject' => (string) $c->subject?->name,
                'group' => (string) $c->group?->name,
                'teacher_id' => (int) $c->teacher_id,
                'teacher' => (string) $c->teacher?->short_name,
                'students' => $s['students'],
                'avg' => $s['avg'],
                'below_pass' => $s['below_pass'],
                'active' => $active,
                'activity' => $s['students'] ? (int) round(100 * min($active, $s['students']) / $s['students']) : 0,
                'flagged' => $s['flagged'],
            ];
        })->filter(fn ($g) => $g['students'] > 0)->sortBy('avg')->values()->all();

        // Eng qiyin vazifalar: oʻrtacha ball / maksimal ball eng past (kamida 3 ta baholangan ish)
        $hard = $courses->flatMap(fn (Course $c) => $this->analytics->taskAverages($c)
            ->filter(fn ($t) => $t['count'] >= 3 && $t['avg'] !== null && $t['max'] > 0)
            ->map(fn ($t) => $t + ['subject' => (string) $c->subject?->name, 'group' => (string) $c->group?->name, 'ratio' => $t['avg'] / $t['max']]))
            ->sortBy('ratio')->take(3)->values()->all();

        $count = fn ($a, $b, $col = 'submitted_at') => Attempt::query()->whereBetween($col, [$a, $b])->count();

        return [
            'from' => $from->format('d.m'),
            'to' => $to->copy()->subDay()->format('d.m.Y'),
            'key' => $to->format('Y-m-d'),
            'pass_mark' => $pass,
            'submitted' => $count($from, $to),
            'prev_submitted' => $count($prevFrom, $from),
            'graded' => Attempt::query()->where('status', AttemptStatus::Graded->value)->whereBetween('updated_at', [$from, $to])->count(),
            'prev_graded' => Attempt::query()->where('status', AttemptStatus::Graded->value)->whereBetween('updated_at', [$prevFrom, $from])->count(),
            'active_students' => Attempt::query()->whereBetween('submitted_at', [$from, $to])->distinct()->count('user_id'),
            'students' => User::query()->where('role', Role::Student->value)->where('status', UserStatus::Active->value)->count(),
            'flagged' => Attempt::query()->where('status', AttemptStatus::Flagged->value)->count(),
            'pending_tasks' => Task::query()->where('status', TaskStatus::Pending->value)->count(),
            'teachers' => $teachers,
            'groups' => $groups,
            'hard' => $hard,
        ];
    }

    /** Shubhali ishlarni N kundan beri koʻrmagan oʻqituvchilar */
    /** Oʻqituvchilar boʻyicha: :days kundan beri baholanmagan ishlar (topshiriqlar, chizmalar, shubhalilar) */
    /**
     * Talabaga dushanba: shu hafta (7 kun ichida) muddati tugaydigan, hali topshirilmagan vazifalar.
     *
     * @return Collection<int, array{user: User, tasks: Collection}>
     */
    public function studentWeek(): Collection
    {
        $tasks = \App\Models\Task::query()->with('course.subject')
            ->where('status', TaskStatus::Published->value)
            ->whereBetween('due_at', [now(), now()->addDays(7)])
            ->orderBy('due_at')->get();
        if ($tasks->isEmpty()) {
            return collect();
        }
        $byGroup = $tasks->groupBy(fn ($t) => $t->course->academic_group_id);
        $students = User::query()->where('role', \App\Enums\Role::Student->value)->where('status', \App\Enums\UserStatus::Active->value)
            ->whereNotNull('telegram_chat_id')->whereIn('academic_group_id', $byGroup->keys())->get();
        $done = Attempt::query()->whereIn('task_id', $tasks->pluck('id'))->whereIn('user_id', $students->pluck('id'))
            ->where('status', '!=', AttemptStatus::Annulled->value)->get(['user_id', 'task_id'])
            ->groupBy('user_id')->map(fn ($g) => $g->pluck('task_id')->flip());

        return $students->map(fn (User $u) => [
            'user' => $u,
            'tasks' => $byGroup->get($u->academic_group_id, collect())->reject(fn ($t) => isset($done[$u->id][$t->id]))->values(),
        ])->filter(fn ($r) => $r['tasks']->isNotEmpty())->values();
    }

    /**
     * Oʻqituvchiga dushanba: oʻz guruhlaridagi eʼtibor talab qiladigan talabalar (guruh jurnali ogohlantirishlari).
     * Talaba roʻyxatga kiradi: uzoq vaqt faol emas YOKI aynan shu oʻqituvchi fanida muddat oʻtkazib yuborgan.
     *
     * @return Collection<int, array{teacher: User, groups: list<array{group: string, students: list<array{name: string, alerts: list<string>, missed: int}>}>}>
     */
    public function atRiskByTeacher(): Collection
    {
        $journal = app(\App\Services\GroupJournal::class);
        $courses = Course::query()->with(['group', 'teacher'])->whereNotNull('teacher_id')->get()
            ->filter(fn (Course $c) => $c->group && $c->teacher && $c->teacher->status === \App\Enums\UserStatus::Active);
        $out = [];
        foreach ($courses->groupBy('academic_group_id') as $groupCourses) {
            $group = $groupCourses->first()->group;
            $termKey = $journal->pickTerm($group, $journal->terms($group), null);
            $data = $journal->build($group, $termKey);
            foreach ($groupCourses as $c) {
                if ($c->academic_year.'_'.$c->semester !== $termKey) {
                    continue; // faqat joriy semestr fanlari
                }
                $list = [];
                foreach ($data['students'] as $r) {
                    $missedHere = (int) ($r['cells'][$c->id]['missed'] ?? 0);
                    if (in_array('inactive', $r['alerts'], true) || ($missedHere > 0 && in_array('missed', $r['alerts'], true))) {
                        $list[] = ['name' => $r['user']->full_name, 'alerts' => $r['alerts'], 'missed' => $missedHere];
                    }
                }
                if ($list) {
                    $out[$c->teacher_id]['teacher'] = $c->teacher;
                    $out[$c->teacher_id]['groups'][$group->id] ??= ['group' => $group->name, 'group_id' => $group->id, 'students' => []];
                    foreach ($list as $row) {
                        $out[$c->teacher_id]['groups'][$group->id]['students'][$row['name']] = $row;
                    }
                }
            }
        }

        return collect($out)->map(fn ($t) => ['teacher' => $t['teacher'],
            'groups' => array_values(array_map(fn ($g) => $g + ['students' => array_values($g['students'])], $t['groups']))])->values();
    }

    public function overdueGrading(int $days): Collection
    {
        return Attempt::query()->with('task.course.teacher')
            ->whereIn('status', [AttemptStatus::NeedsGrading->value, AttemptStatus::Flagged->value])
            ->where('submitted_at', '<', now()->subDays($days))
            ->get()
            ->filter(fn (Attempt $a) => $a->task->course->teacher)
            ->groupBy(fn (Attempt $a) => $a->task->course->teacher_id)
            ->map(fn (Collection $items) => [
                'teacher' => $items->first()->task->course->teacher,
                'count' => $items->count(),
                'oldest' => $items->min('submitted_at'),
            ])->values();
    }

    /**
     * Talabalar uchun hali vazifa yoʻq fan-guruhlar (mudir tasdiqlagan vazifa yoʻq; tasdiqqa yuborilgani hali hisoblanmaydi), oʻqituvchi kesimida.
     *
     * @return Collection<int, array{teacher: User, courses: Collection<int, Course>, drafts: int, pending: int}>
     */
    public function emptyCourses(): Collection
    {
        return Course::query()->with(['subject', 'group', 'teacher'])->whereNotNull('teacher_id')
            ->whereDoesntHave('tasks', fn ($q) => $q->where('status', TaskStatus::Published->value))
            ->withCount(['tasks as drafts_count' => fn ($q) => $q->whereIn('status', [TaskStatus::Draft->value, TaskStatus::Rejected->value]),
                'tasks as pending_count' => fn ($q) => $q->where('status', TaskStatus::Pending->value)])
            ->get()
            ->filter(fn (Course $c) => $c->teacher && $c->teacher->status === UserStatus::Active)
            ->groupBy('teacher_id')
            ->map(fn (Collection $items) => [
                'teacher' => $items->first()->teacher,
                'courses' => $items->sortBy(fn (Course $c) => mb_strtolower($c->subject->name).' '.$c->group->name)->values(),
                'drafts' => (int) $items->sum('drafts_count'),
                'pending' => (int) $items->sum('pending_count'),
            ])
            ->sortByDesc(fn ($r) => $r['courses']->count())->values();
    }

    /** “Nazariy mexanika (K-GTS-402-25, MG-402-25); Chizma (QXM-427-25)” — bir xil nomli fanlar bitta yoziladi */
    public static function courseList(Collection $courses, int $limit = 0): string
    {
        $groups = $courses->groupBy(fn (Course $c) => mb_strtolower(trim($c->subject->name)))
            ->map(fn (Collection $g) => $g->first()->subject->name.' ('.$g->map(fn (Course $c) => $c->group->name)->implode(', ').')')->values();
        $more = $limit && $groups->count() > $limit ? $groups->count() - $limit : 0;

        return ($limit ? $groups->take($limit) : $groups)->implode('; ').($more ? ' … +'.$more : '');
    }

    public function staleReviews(int $days): Collection
    {
        $limit = now()->subDays($days);

        return Attempt::query()->with('task.course.teacher')
            ->where('status', AttemptStatus::Flagged->value)
            ->where('submitted_at', '<', $limit)
            ->get()
            ->groupBy(fn (Attempt $a) => $a->task->course->teacher_id)
            ->map(fn (Collection $items) => [
                'teacher' => $items->first()->task->course->teacher,
                'count' => $items->count(),
                'oldest' => $items->min('submitted_at'),
            ])->values();
    }
}

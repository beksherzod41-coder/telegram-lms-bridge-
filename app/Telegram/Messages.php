<?php

namespace App\Telegram;

use App\Enums\AttemptStatus;
use App\Enums\Role;
use App\Enums\UserStatus;
use App\Models\Attempt;
use App\Models\Certificate;
use App\Models\Task;
use App\Models\User;
use Closure;
use Illuminate\Support\Collection;

/**
 * Xabarnoma matnlari. Har bir metod [matn, tugmalar] qaytaradi.
 */
class Messages
{
    private static function e(?string $s): string
    {
        return Api::e($s);
    }

    private static function num(float|int|string|null $v): string
    {
        return str_replace('.', ',', (string) (float) $v);
    }

    private static function when($date, string $locale): string
    {
        return $date ? $date->copy()->locale($locale)->translatedFormat('d.m.Y H:i') : '—';
    }

    private static function taskLine(Task $task): string
    {
        return '<b>'.self::e($task->course->subject->name).'</b>'."\n".$task->number.'. '.self::e($task->title);
    }

    // ── Talaba ───────────────────────────────────────────────

    public static function taskOpened(Closure $t, string $loc, Task $task): array
    {
        $text = $t('n_task_opened')."\n\n".self::taskLine($task)
            ."\n".$t('due').': '.self::when($task->due_at, $loc)
            ."\n".$t('time_limit', ['m' => $task->time_limit_minutes]);

        return [$text, Api::inline([[Api::link($t('btn_start_browser'), route('student.tasks.intro', $task))]])];
    }

    public static function deadlineSoon(Closure $t, string $loc, Task $task): array
    {
        $text = $t('n_deadline_soon')."\n\n".self::taskLine($task)."\n".$t('due').': <b>'.self::when($task->due_at, $loc).'</b>';

        return [$text, Api::inline([[Api::link($t('btn_start_browser'), route('student.tasks.intro', $task))]])];
    }

    public static function attemptResult(Closure $t, string $loc, Attempt $attempt): array
    {
        $task = $attempt->task;
        if ($attempt->status === AttemptStatus::Annulled) {
            // Qoidabuzarlik: ogohlantirish, sabablar va qolgan urinishlar
            $text = $t('n_result_annulled')."\n\n".self::taskLine($task);
            if ($violations = $attempt->violationLabels()) {
                $text .= "\n\n".$t('violations').":\n".collect($violations)->take(8)->map(fn ($v) => '• '.self::e($v))->implode("\n");
            }
            if ($attempt->review_note) {
                $text .= "\n\n".$t('teacher_note').': <i>'.self::e($attempt->review_note).'</i>';
            }
            if ($task->isAssignment()) {
                $text .= "\n\n".$t('resubmit_assignment');
                $next = route('student.tasks.intro', $task);
            } else {
                $used = $attempt->attemptsUsed();
                $left = max(0, (int) $task->max_attempts - $used);
                $text .= "\n\n".($left > 0
                    ? $t('attempts_left_warn', ['used' => $used, 'max' => (int) $task->max_attempts, 'left' => $left])
                    : $t('attempts_over_warn', ['max' => (int) $task->max_attempts]));
                $next = $left > 0 && $task->acceptsWork() ? route('student.tasks.intro', $task) : route('student.attempts.result', $attempt);
            }

            return [$text, Api::inline([[Api::link($t('btn_open_site'), $next)]])];
        } else {
            $text = $t('n_result')."\n\n".self::taskLine($task)
                ."\n".$t('score').': <b>'.self::num($attempt->final_score).' / '.self::num($task->max_score).'</b>'
                .($attempt->review_note ? "\n".$t('teacher_note').': <i>'.self::e($attempt->review_note).'</i>' : '');
        }

        return [$text, Api::inline([[Api::link($t('btn_open_site'), route('student.attempts.result', $attempt))]])];
    }

    /** Parolni tiklash havolasi (parolning oʻzi emas) */
    public static function passwordResetLink(Closure $t, string $loc, string $url, int $minutes): array
    {
        return [$t('n_password_reset', ['m' => $minutes]), Api::inline([[Api::link($t('btn_set_password'), $url)]])];
    }

    public static function accountApproved(Closure $t, string $loc, User $user): array
    {
        return [$t('n_account_approved'), Api::inline([[Api::button($t('menu_tasks'), 'st:tasks')]])];
    }

    /** Talabaga: yangi yuz rasmi oʻqituvchi tomonidan tasdiqlandi yoki rad etildi */
    public static function faceDecision(Closure $t, string $loc, bool $approved): array
    {
        return [$t($approved ? 'n_face_approved' : 'n_face_rejected')];
    }

    /** Oʻqituvchiga: talaba yangi yuz rasmi yubordi — tasdiqlash kerak */
    public static function facePending(Closure $t, string $loc, string $name, string $group): array
    {
        return [$t('n_face_pending', ['name' => e($name), 'group' => e($group)]),
            Api::inline([[Api::link($t('btn_face_review'), route('teacher.faces.index'))]])];
    }

    public static function oralDefense(Closure $t, string $loc, Attempt $attempt, User $teacher, string $note): array
    {
        $text = $t('n_oral_defense')."\n\n".self::taskLine($attempt->task)
            ."\n".$t('teacher').': '.self::e($teacher->full_name)
            ."\n\n".'<i>'.self::e($note).'</i>';

        return [$text];
    }

    public static function certificateRevoked(Closure $t, string $loc, Certificate $cert): array
    {
        $cert->loadMissing('course.subject');
        $text = $t('n_certificate_revoked', ['subject' => self::e($cert->course->subject->name), 'serial' => self::e($cert->serial)])
            .($cert->revoke_reason ? "\n\n".$t('reason').': <i>'.self::e($cert->revoke_reason).'</i>' : '')
            ."\n\n".$t('certificate_revoked_hint');

        return [$text, Api::inline([[Api::link($t('btn_open_site'), route('student.certificates'))]])];
    }

    public static function certificateRestored(Closure $t, string $loc, Certificate $cert): array
    {
        $cert->loadMissing('course.subject');

        return [$t('n_certificate_restored', [
            'subject' => self::e($cert->course->subject->name),
            'score' => self::num($cert->score),
            'grade' => self::e($cert->grade),
            'serial' => self::e($cert->serial),
        ]), Api::inline([[Api::link($t('btn_open_site'), route('student.certificates'))]])];
    }

    public static function certificateReady(Closure $t, string $loc, Certificate $cert): array
    {
        return [$t('n_certificate', [
            'subject' => self::e($cert->course->subject->name),
            'score' => self::num($cert->score),
            'grade' => self::e($cert->grade),
            'serial' => self::e($cert->serial),
        ])];
    }

    // ── Oʻqituvchi ───────────────────────────────────────────

    private static function attemptHead(Closure $t, Attempt $attempt): string
    {
        $u = $attempt->user;

        return self::e($u->full_name).' · '.self::e($u->group?->name)."\n".self::taskLine($attempt->task);
    }

    public static function flagged(Closure $t, string $loc, Attempt $attempt): array
    {
        $text = $t('n_flagged')."\n\n".self::attemptHead($t, $attempt)
            ."\n".$t('auto_score').': '.self::num($attempt->auto_score).' / '.self::num($attempt->task->max_score)
            .($attempt->flag_reason ? "\n".$t('reason').': <i>'.self::e(mb_substr($attempt->flag_reason, 0, 500)).'</i>' : '');

        return [$text, Api::inline([
            [Api::link($t('btn_review_site'), route('teacher.attempts.show', $attempt))],
            [Api::button($t('btn_oral_defense'), 'tc:def:'.$attempt->id)],
        ])];
    }

    public static function appeal(Closure $t, string $loc, Attempt $attempt): array
    {
        $text = $t('n_appeal')."\n\n".self::attemptHead($t, $attempt)
            ."\n".$t('ai_score').': '.self::num($attempt->final_score).' / '.self::num($attempt->task->max_score)
            ."\n".$t('reason').': <i>'.self::e(mb_substr((string) $attempt->appeal_text, 0, 600)).'</i>';

        return [$text, Api::inline([[Api::link($t('btn_review_site'), route('teacher.attempts.show', $attempt))]])];
    }

    public static function independentReview(Closure $t, string $loc, Attempt $attempt): array
    {
        $text = $t('n_independent_review')."\n\n".self::attemptHead($t, $attempt)
            ."\n".$t('reason').': <i>'.self::e(mb_substr((string) $attempt->appeal_text, 0, 600)).'</i>';

        return [$text, Api::inline([[Api::link($t('btn_review_site'), route('teacher.attempts.show', $attempt))]])];
    }

    public static function appealResult(Closure $t, string $loc, Attempt $attempt): array
    {
        $text = $t('n_appeal_result')."\n\n".self::taskLine($attempt->task)
            ."\n".$t('appeal_stage').': <b>'.self::e($t('appeal_stage_'.$attempt->appeal_stage)).'</b>';
        if ($attempt->review_note) {
            $text .= "\n".$t('teacher_note').': <i>'.self::e(mb_substr($attempt->review_note, 0, 600)).'</i>';
        }

        return [$text, Api::inline([[Api::link($t('btn_open_site'), route('student.attempts.result', $attempt))]])];
    }

    public static function needsGrading(Closure $t, string $loc, Attempt $attempt): array
    {
        $text = $t('n_needs_grading')."\n\n".self::attemptHead($t, $attempt);

        return [$text, Api::inline([[Api::link($t('btn_review_site'), route('teacher.attempts.show', $attempt))]])];
    }

    public static function pendingStudent(Closure $t, string $loc, User $student): array
    {
        return [self::studentCard($t, $student, $t('n_pending_student')), self::studentButtons($t, $student)];
    }

    public static function studentCard(Closure $t, User $s, string $title = ''): string
    {
        return ($title ? $title."\n\n" : '')
            .'<b>'.self::e($s->full_name).'</b>'
            ."\n".$t('group').': '.self::e($s->group?->name)
            .($s->hemis_id ? "\n".'HEMIS ID: '.self::e($s->hemis_id) : '')
            ."\n".$t('phone').': '.self::e($s->phone)
            ."\n".($s->roster_matched ? $t('roster_yes') : $t('roster_no'));
    }

    public static function studentButtons(Closure $t, User $s): array
    {
        return Api::inline([[Api::button('✅ '.$t('btn_approve'), 'tc:ap:'.$s->id), Api::button('❌ '.$t('btn_reject'), 'tc:rj:'.$s->id)]]);
    }

    public static function taskDecision(Closure $t, string $loc, Task $task): array
    {
        $approved = $task->status === \App\Enums\TaskStatus::Published;
        $text = ($approved ? $t('n_task_approved') : $t('n_task_returned'))."\n\n".self::taskLine($task)
            ."\n".$t('group').': '.self::e($task->course->group->name)
            .(! $approved && $task->review_note ? "\n\n".$t('head_note').': <i>'.self::e($task->review_note).'</i>' : '');

        return [$text, Api::inline([[Api::link($t('btn_open_site'), route('teacher.tasks.edit', $task))]])];
    }

    /** @param Collection<int, Task> $tasks bir oʻqituvchining bir nechta vazifasi */
    public static function taskDecisions(Closure $t, string $loc, Collection $tasks): array
    {
        $approved = $tasks->where('status', \App\Enums\TaskStatus::Published);
        $returned = $tasks->where('status', \App\Enums\TaskStatus::Rejected);
        $line = fn (Task $x) => '• '.self::e($x->course->subject->name).' · '.self::e($x->course->group->name).' — '.$x->number.'. '.self::e($x->title);
        $text = '';
        if ($approved->isNotEmpty()) {
            $text .= $t('n_tasks_approved', ['n' => $approved->count()])."\n".$approved->map($line)->implode("\n");
        }
        if ($returned->isNotEmpty()) {
            $text .= ($text ? "\n\n" : '').$t('n_tasks_returned', ['n' => $returned->count()])."\n"
                .$returned->map(fn (Task $x) => $line($x).($x->review_note ? "\n   <i>".self::e($x->review_note).'</i>' : ''))->implode("\n");
        }

        return [$text, Api::inline([[Api::link($t('btn_open_site'), route('teacher.tasks.index'))]])];
    }

    public static function deadlineEnded(Closure $t, string $loc, Task $task, int $missing, int $total): array
    {
        $text = $t('n_deadline_ended')."\n\n".self::taskLine($task)
            ."\n".$t('group').': '.self::e($task->course->group->name)
            ."\n".$t('not_submitted', ['n' => $missing, 'total' => $total]);

        return [$text, Api::inline([[Api::link($t('btn_open_site'), route('teacher.dashboard', ['course' => $task->course_id]))]])];
    }

    // ── Kafedra mudiri ───────────────────────────────────────

    /** @param Collection<int, Task> $tasks */
    public static function tasksForApproval(Closure $t, string $loc, Collection $tasks): array
    {
        $lines = $tasks->groupBy('course_id')->map(function ($items) {
            $c = $items->first()->course;

            return '• '.self::e($c->teacher->short_name).' — '.self::e($c->subject->name).' · '.self::e($c->group->name).': '.$items->count();
        })->implode("\n");

        return [$t('n_tasks_for_approval', ['n' => $tasks->count()])."\n\n".$lines,
            Api::inline([[Api::button($t('btn_review_tasks'), 'hd:tasks')]])];
    }

    /** @param Collection<int, array{teacher: User, count: int, oldest: \Carbon\Carbon}> $rows */
    public static function staleReviews(Closure $t, string $loc, Collection $rows, int $days): array
    {
        $lines = $rows->map(fn ($r) => '• '.self::e($r['teacher']->full_name).': '.$t('stale_line', ['n' => $r['count'], 'd' => $r['oldest']->diffInDays(now(), true) >= 1 ? (int) $r['oldest']->diffInDays(now(), true) : 1]))->implode("\n");

        return [$t('n_stale_reviews', ['d' => $days])."\n\n".$lines];
    }

    /** Oʻqituvchiga: baholash muddati oʻtgan ishlar */
    /** Oʻqituvchiga: fanlarida talabalar uchun vazifa yoʻq — mudir nomidan, vazifa qoʻshilguncha har kuni */
    public static function emptyCoursesReminder(Closure $t, string $loc, Collection $courses, ?User $head, int $drafts, int $pending = 0): array
    {
        $lines = $courses->groupBy(fn ($c) => mb_strtolower(trim($c->subject->name)))
            ->map(fn ($g) => '• <b>'.self::e($g->first()->subject->name).'</b> — '.self::e($g->map(fn ($c) => $c->group->name)->implode(', ')))->implode("\n");
        $text = $t('n_empty_courses', ['head' => self::e($head?->short_name ?? $t('head_generic')), 'n' => $courses->count()])
            ."\n\n".$lines."\n\n".($drafts || ! $pending ? $t($drafts ? 'empty_courses_drafts' : 'empty_courses_todo', ['n' => $drafts]) : '')
            .($pending ? ($drafts ? "\n\n" : '').$t('empty_courses_pending', ['n' => $pending]) : '');

        return [$text, Api::inline([[Api::link('➕ '.$t('btn_add_task'), route('teacher.mine'))]])];
    }

    /** Talabaga dushanba: shu hafta muddati tugaydigan vazifalar */
    public static function studentWeek(Closure $t, string $loc, \Illuminate\Support\Collection $tasks): array
    {
        $lines = $tasks->map(fn (Task $task) => '• '.self::when($task->due_at, $loc).' — <b>'.self::e($task->course->subject->name).'</b>, '
            .$task->number.'. '.self::e($task->title))->implode("\n");

        return [$t('n_student_week', ['n' => $tasks->count()])."\n\n".$lines,
            Api::inline([[Api::link($t('btn_open_site'), route('student.journal'))]])];
    }

    /** Oʻqituvchiga dushanba: eʼtibor talab qiladigan talabalar */
    public static function atRisk(Closure $t, string $loc, array $groups): array
    {
        $parts = [];
        $total = 0;
        foreach ($groups as $g) {
            $rows = array_map(function ($s) use ($t) {
                $why = [];
                if (in_array('inactive', $s['alerts'], true)) {
                    $why[] = $t('risk_inactive', ['d' => \App\Services\GroupJournal::INACTIVE_DAYS]);
                }
                if ($s['missed'] > 0) {
                    $why[] = $t('risk_missed', ['n' => $s['missed']]);
                }

                return '• '.self::e($s['name']).' — '.implode(', ', $why);
            }, array_slice($g['students'], 0, 15));
            $more = count($g['students']) > 15 ? "\n… +".(count($g['students']) - 15) : '';
            $total += count($g['students']);
            $parts[] = '<b>'.self::e($g['group']).'</b>'."\n".implode("\n", $rows).$more;
        }
        $first = $groups[0]['group_id'] ?? null;

        return [$t('n_at_risk', ['n' => $total])."\n\n".implode("\n\n", $parts)."\n\n".$t('risk_hint'),
            Api::inline([[Api::link($t('btn_open_site'), route('teacher.journal', array_filter(['group' => $first])))]])];
    }

    public static function gradingOverdue(Closure $t, string $loc, int $count, \Carbon\CarbonInterface $oldest, int $days): array
    {
        return [$t('n_grading_overdue', ['n' => $count, 'days' => $days, 'd' => max($days, (int) $oldest->diffInDays(now(), true))]),
            Api::inline([[Api::link($t('btn_review_site'), route('teacher.reviews.index'))]])];
    }

    public static function retakeGranted(Closure $t, string $loc, \App\Models\Task $task, \App\Models\AttemptGrant $grant): array
    {
        return [$t('n_retake', ['subject' => self::e($task->course->subject->name), 'n' => $task->number, 'title' => self::e($task->title),
            'd' => $grant->open_until->format('d.m.Y H:i')]).($grant->note ? "\n\n💬 ".self::e($grant->note) : ''),
            Api::inline([[Api::link('🌐 '.$t('btn_open_site'), route('student.tasks.intro', $task))]])];
    }

    /** Mudir/adminga: oʻqituvchi qayta urinish soʻradi */
    public static function retakeRequest(Closure $t, string $loc, \App\Models\AttemptGrant $g): array
    {
        $c = $g->task->course;
        $text = $t('n_retake_request', [
            'teacher' => self::e($g->grantedBy?->short_name ?? '—'),
            'student' => self::e($g->user->full_name), 'group' => self::e($c->group->name),
            'subject' => self::e($c->subject->name), 'n' => $g->task->number, 'title' => self::e($g->task->title), 'days' => $g->days,
        ]).($g->note ? "\n\n💬 ".self::e($g->note) : '');

        return [$text, Api::inline([[Api::button('✅ '.$t('btn_approve'), 'hd:ga:'.$g->id), Api::button('✖️ '.$t('btn_reject'), 'hd:gr:'.$g->id)]])];
    }

    /** Oʻqituvchiga: talabaning oʻzi qayta urinish soʻradi (saytda hal qilinadi) */
    public static function retakeStudentRequest(Closure $t, string $loc, \App\Models\AttemptGrant $g): array
    {
        $c = $g->task->course;
        $text = $t('n_retake_student_request', [
            'student' => self::e($g->user->full_name), 'group' => self::e($c->group->name),
            'subject' => self::e($c->subject->name), 'n' => $g->task->number, 'title' => self::e($g->task->title),
        ]).($g->note ? "\n\n💬 ".self::e($g->note) : '')
            ."\n\n".route('teacher.students.show', [$c, $g->user]);

        return [$text];
    }

    /** Oʻqituvchiga: soʻrovi boʻyicha qaror */
    public static function retakeDecision(Closure $t, string $loc, \App\Models\AttemptGrant $g, bool $approved, User $by, ?string $reason = null): array
    {
        $text = $t($approved ? 'n_retake_approved' : 'n_retake_rejected', [
            'student' => self::e($g->user->full_name), 'n' => $g->task->number, 'title' => self::e($g->task->title),
            'by' => self::e($by->short_name), 'd' => $g->open_until?->format('d.m.Y') ?? '',
        ]).($reason ? "\n\n💬 ".self::e($reason) : '');

        return [$text];
    }

    public static function dailyReport(Closure $t, string $loc, array $d): array
    {
        $lines = collect($d['teachers'])->take(15)->map(fn ($r) => '• '.self::e($r['name']).': '.$t('daily_teacher_line', ['submitted' => $r['submitted'], 'open' => $r['open']]))->implode("\n");

        return [$t('n_daily', ['date' => $d['date']])."\n\n".$t('daily_body', array_filter($d, 'is_scalar')).($lines ? "\n\n".$lines : ''),
            Api::inline([[Api::link('🌐 '.$t('btn_open_site'), route('head.dashboard'))]])];
    }

    /** @param  array<string, string[]>|null  $ai  AI Ustoz xulosasi (tillar boʻyicha) */
    public static function weeklyReport(Closure $t, string $loc, array $data, ?array $ai = null): array
    {
        $delta = function (int $now, int $prev): string {
            if ($prev === 0) {
                return '';
            }
            $p = (int) round(100 * ($now - $prev) / $prev);

            return $p === 0 ? ' (=)' : ($p > 0 ? " (↑{$p}%)" : ' (↓'.abs($p).'%)');
        };

        $text = $t('n_weekly', ['from' => $data['from'], 'to' => $data['to']])
            ."\n\n".$t('weekly_totals', [
                'submitted' => $data['submitted'].$delta($data['submitted'], $data['prev_submitted']),
                'graded' => $data['graded'].$delta($data['graded'], $data['prev_graded']),
                'active' => $data['active_students'], 'students' => $data['students'],
                'flagged' => $data['flagged'], 'pending' => $data['pending_tasks'],
            ]);

        $points = $ai[$loc] ?? $ai['uz'] ?? null;
        if ($points) {
            $text .= "\n\n🤖 <b>".$t('weekly_ai_title').'</b>'."\n".collect($points)->map(fn ($p) => '• '.self::e($p))->implode("\n")
                ."\n<i>".$t('weekly_ai_note').'</i>';
        }

        $groups = collect($data['groups'])->filter(fn ($g) => $g['avg'] < $data['pass_mark'] || $g['activity'] < 50)->take(5);
        if ($groups->isNotEmpty()) {
            $text .= "\n\n📉 <b>".$t('weekly_groups_title').'</b>'."\n".$groups->map(fn ($g) => '• '.self::e($g['group']).' — '.self::e(mb_strimwidth($g['subject'], 0, 40, '…'))
                ."\n   ".$t('weekly_group_line', ['avg' => self::num($g['avg']), 'below' => $g['below_pass'], 'students' => $g['students'], 'activity' => $g['activity']]))->implode("\n");
        }

        if ($data['hard']) {
            $text .= "\n\n🧩 <b>".$t('weekly_hard_title').'</b>'."\n".collect($data['hard'])->map(fn ($h) => '• '.self::e($h['group']).', '.$h['number'].'. '.self::e(mb_strimwidth($h['title'], 0, 50, '…'))
                .' — '.self::num($h['avg']).' / '.self::num($h['max']))->implode("\n");
        }

        $lines = collect($data['teachers'])->take(15)->map(fn ($r) => '• <b>'.self::e($r['name']).'</b>'
            ."\n   ".$t('weekly_line', ['tasks' => $r['published'], 'graded' => $r['graded'], 'flagged' => $r['flagged'], 'avg' => self::num($r['avg'])]))->implode("\n");
        if ($lines) {
            $text .= "\n\n👨‍🏫 <b>".$t('weekly_teachers_title').'</b>'."\n".$lines;
        }
        $text .= "\n\n📎 ".$t('weekly_excel');

        return [mb_substr($text, 0, 4000)];
    }

    // ── Super admin ──────────────────────────────────────────

    public static function nightly(Closure $t, string $loc, array $d): array
    {
        return [$t('n_nightly', ['date' => $d['date']])."\n\n".$t('nightly_body', $d)];
    }

    public static function systemError(Closure $t, string $loc, string $class, string $message, string $where): array
    {
        return ['⚠️ '.$t('n_system_error')."\n\n<b>".self::e($class).'</b>'."\n".self::e(mb_substr($message, 0, 900))."\n\n<code>".self::e($where).'</code>'];
    }

    public static function errorExplanation(Closure $t, string $loc, array $x): array
    {
        $u = ['low' => '🟢', 'medium' => '🟡', 'high' => '🔴'][$x['urgency']] ?? '🟡';

        $parts = ['🤖 <b>'.$t('error_ex_title').'</b>',
            '<b>'.$t('error_ex_what').'</b> '.self::e($x['what']),
            '<b>'.$t('error_ex_why').'</b> '.self::e($x['why']),
            '<b>'.$t('error_ex_impact').'</b> '.self::e($x['impact']),
            $u.' <b>'.$t('error_ex_urgency_'.$x['urgency']).'</b>'];
        if ($x['fix']) {
            $parts[] = '<b>'.$t('error_ex_fix').'</b>'.PHP_EOL.collect($x['fix'])->map(fn ($f, $i) => ($i + 1).'. '.self::e($f))->implode(PHP_EOL);
        }
        $parts[] = '<i>'.$t('error_ex_note').'</i>';

        return [implode(PHP_EOL.PHP_EOL, $parts)];
    }

    public static function diskAlert(Closure $t, string $loc, array $q): array
    {
        return ['💾 '.$t('n_disk', ['p' => $q['percent'], 'used' => $q['used_mb'], 'limit' => $q['limit_mb']])];
    }

    // ── Qabul qiluvchilar ────────────────────────────────────

    public static function linked()
    {
        return User::query()->whereNotNull('telegram_chat_id')->where('status', UserStatus::Active->value);
    }

    public static function heads(): Collection
    {
        return self::linked()->withRole(Role::Head)->get();
    }

    public static function headsAndAdmins(): Collection
    {
        return self::linked()->withRole(Role::Head, Role::SuperAdmin)->get();
    }

    public static function admins(): Collection
    {
        return self::linked()->withRole(Role::SuperAdmin)->get();
    }
}

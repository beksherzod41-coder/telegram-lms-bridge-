<?php

namespace App\Console\Commands;

use App\Ai\ReportSummary;
use App\Services\DiskUsage;
use App\Services\WeeklySheet;
use App\Telegram\Messages;
use App\Telegram\Notify;
use App\Telegram\Reports;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Rejalashtirilgan hisobotlar:
 *   nightly — super adminga kunlik statistika (har kecha)
 *   daily   — mudir va adminga kunlik kafedra hisoboti (har kuni kechqurun)
 *   weekly  — mudir va adminga haftalik hisobot + Excel + AI Ustoz xulosasi (dushanba ertalab)
 *   stale   — shubhali ishlarni 3 kundan beri koʻrmagan oʻqituvchilar (har kuni ertalab, mudirga)
 *   disk    — disk 80% ga yetsa super adminga (har soat; kuniga bir marta)
 */
class TelegramReport extends Command
{
    protected $signature = 'telegram:report {type : nightly|daily|weekly|stale|grading|empty|disk}';

    protected $description = 'Telegram hisobotlari';

    public function handle(Reports $reports, DiskUsage $disk, WeeklySheet $sheet, ReportSummary $summary): int
    {
        if (! filled(config('telegram.token'))) {
            return self::SUCCESS;
        }

        switch ($this->argument('type')) {
            case 'nightly':
                $data = $reports->nightly(now());
                Notify::many(Messages::admins(), fn ($t, $l) => Messages::nightly($t, $l, $data), force: true);
                break;

            case 'daily':
                $data = $reports->daily(now());
                Notify::many(Messages::headsAndAdmins(), fn ($t, $l) => Messages::dailyReport($t, $l, $data));
                break;

            case 'weekly':
                self::sendWeekly(Messages::headsAndAdmins(), $reports, $sheet, $summary);
                break;

            case 'stale':
                $days = (int) config('telegram.stale_review_days', 3);
                $rows = $reports->staleReviews($days);
                if ($rows->isNotEmpty()) {
                    Notify::many(Messages::heads(), fn ($t, $l) => Messages::staleReviews($t, $l, $rows, $days));
                }
                break;

            case 'grading':
                // Oʻqituvchiga: belgilangan kundan beri baholanmagan ishlar (har kuni, baholanguncha)
                $days = (int) app(\App\Services\Settings::class)->get('grading_days', 7);
                foreach ($reports->overdueGrading($days) as $row) {
                    Notify::send($row['teacher'], fn ($t, $l) => Messages::gradingOverdue($t, $l, $row['count'], $row['oldest'], $days));
                }
                break;

            case 'empty':
                // Oʻqituvchiga mudir nomidan: talabalar uchun vazifasi yoʻq fanlar (har kuni, vazifa qoʻshilguncha)
                $head = \App\Models\User::query()->withRole(\App\Enums\Role::Head)->where('status', \App\Enums\UserStatus::Active->value)->orderBy('id')->first();
                foreach ($reports->emptyCourses() as $row) {
                    Notify::send($row['teacher'], fn ($t, $l) => Messages::emptyCoursesReminder($t, $l, $row['courses'], $head, $row['drafts'], $row['pending']));
                }
                break;

            case 'student-week':
                // Talabaga dushanba: shu hafta muddati tugaydigan, hali topshirilmagan vazifalar
                foreach ($reports->studentWeek() as $row) {
                    Notify::send($row['user'], fn ($t, $l) => Messages::studentWeek($t, $l, $row['tasks']));
                }
                break;

            case 'risk':
                // Oʻqituvchiga dushanba: faol boʻlmagan yoki muddat oʻtkazib yuborgan talabalar
                foreach ($reports->atRiskByTeacher() as $row) {
                    Notify::send($row['teacher'], fn ($t, $l) => Messages::atRisk($t, $l, $row['groups']));
                }
                break;

            case 'disk':
                $q = $disk->quota(true);
                $limit = (int) config('telegram.disk_alert_percent', 80);
                if ($q && max($q['percent'], $q['inodes_percent']) >= $limit && Cache::add('telegram:disk-alert', 1, now()->addDay())) {
                    $q['percent'] = max($q['percent'], $q['inodes_percent']);
                    Notify::many(Messages::admins(), fn ($t, $l) => Messages::diskAlert($t, $l, $q), force: true);
                }
                break;

            default:
                $this->error('Nomaʼlum tur');

                return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /** Haftalik hisobot: matn (AI xulosasi bilan) va Excel ilova. Botdagi tugma ham shuni chaqiradi. */
    public static function sendWeekly(iterable $users, Reports $reports, WeeklySheet $sheet, ReportSummary $summary, bool $force = false): int
    {
        $users = collect($users)->filter(fn ($u) => $u->telegram_chat_id && ($force || $u->telegram_notify));
        if ($users->isEmpty()) {
            return 0;
        }
        $data = $reports->weekly();
        $ai = $summary->weekly($data, $users->map(fn ($u) => $u->botLocale())->unique()->values()->all());
        // Excel ilova — har kim oʻz tilida
        $prev = app()->getLocale();
        $n = 0;
        foreach ($users->groupBy(fn ($u) => $u->botLocale()) as $loc => $group) {
            app()->setLocale($loc);
            $path = $sheet->store($data);
            app()->setLocale($prev);
            $n += Notify::many($group, fn ($t, $l) => Messages::weeklyReport($t, $l, $data, $ai), $force, $path);
        }

        return $n;
    }
}

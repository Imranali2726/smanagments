<?php

namespace App\Services;

use App\Jobs\NotifyParents;
use App\Models\Exam;
use App\Models\FeeInvoice;
use App\Models\Guardian;
use App\Models\Mark;
use App\Models\Notice;
use App\Models\Setting;
use App\Models\Student;
use App\Support\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Automatic messages to parents of the current school. Every message has a "ref", so running
 * the same trigger again (attendance saved twice, a retried job) does not message a parent twice.
 * Only new events are sent: records entered for an earlier date, and records from before the day
 * WhatsApp was switched on for the school (SmsService::whatsappSince), never message anyone.
 */
class ParentNotifier
{
    public function __construct(protected SmsService $sms, protected ResultService $results)
    {
    }

    /** Queue a bigger batch after the current transaction, when the school has switched this message on. */
    public static function later(string $event, array $ids, ?int $sentBy = null): void
    {
        $school = Tenant::school();
        if (! $school || ! $ids || ! $school->moduleEnabled('sms') || ! MessageTemplates::enabled($event)) {
            return;
        }
        foreach (array_chunk($ids, 200) as $chunk) {
            // rescue(): the notice / exam / invoice is already saved, so a queue problem is only reported.
            DB::afterCommit(fn () => rescue(function () use ($school, $event, $chunk, $sentBy) {
                NotifyParents::dispatch($school->id, $event, $chunk, $sentBy);
            }));
        }
    }

    /** Absent today. Attendance entered or corrected for an earlier day sends nothing. @return int number of parents messaged */
    public function absent(Collection $studentIds, string $date, ?int $sentBy, ?string $channel = null): int
    {
        $day = Carbon::parse($date);
        if (! $day->isToday()) {
            return 0;
        }
        $render = MessageTemplates::renderer('absent');
        $n = 0;
        foreach ($this->students($studentIds) as $s) {
            [$text, $meta] = $render($this->studentVars($s) + ['date' => $day->format('d-M-Y')]);
            $n += $this->sms->send($s->guardian?->phone, $text, $sentBy, $channel, 'absent', "absent:{$s->id}:".$day->toDateString(), $meta);
        }

        return $n;
    }

    /** New fee invoices, except those entered for an earlier month. */
    public function voucher(array $invoiceIds, ?int $sentBy = null): int
    {
        $render = MessageTemplates::renderer('voucher');
        $n = 0;
        $invoices = FeeInvoice::outstanding()->with('student.guardian', 'student.schoolClass:id,name', 'student.section:id,name')->whereIn('id', $invoiceIds)->where('month', '>=', now()->format('Y-m'))->get();
        foreach ($invoices as $i) {
            if (! $i->student) {
                continue;
            }
            [$text, $meta] = $render($this->studentVars($i->student) + [
                'fee_amount' => number_format($i->balance), 'invoice_no' => $i->invoice_no,
                'month' => Carbon::createFromFormat('Y-m-d', $i->month.'-01')->format('F Y'), 'due_date' => $i->due_date->format('d-M-Y'),
            ]);
            $n += $this->sms->send($i->student->guardian?->phone, $text, $sentBy, null, 'voucher', "voucher:{$i->id}", $meta);
        }

        return $n;
    }

    /** Published exams: one message per student who has marks. Not for exams held before WhatsApp was switched on. */
    public function result(array $examIds, ?int $sentBy = null): int
    {
        $render = MessageTemplates::renderer('result');
        $since = $this->sms->whatsappSince();
        $n = 0;
        foreach (Exam::where('is_published', true)->whereIn('id', $examIds)->get() as $exam) {
            if ($since && Carbon::parse($exam->end_date ?? $exam->start_date ?? $exam->created_at)->toDateString() < $since) {
                continue;
            }
            $students = $this->students(Mark::where('exam_id', $exam->id)->distinct()->pluck('student_id'));
            foreach ($students->groupBy('section_id') as $sectionId => $group) {
                $rows = $this->results->sectionResult($exam, (int) $sectionId);
                foreach ($group as $s) {
                    $r = $rows->get($s->id);
                    if (! $r || $r['subjects']->isEmpty()) {
                        continue;
                    }
                    [$text, $meta] = $render($this->studentVars($s) + [
                        'exam_name' => $exam->name, 'obtained_marks' => $r['obtained_marks'] + 0, 'total_marks' => $r['total_marks'] + 0,
                        'percentage' => $r['percentage'], 'grade' => $r['grade'] ?? '-', 'result' => $r['result'], 'position' => $r['position'] ?? '-',
                    ]);
                    $n += $this->sms->send($s->guardian?->phone, $text, $sentBy, null, 'result', "result:{$exam->id}:{$s->id}", $meta);
                }
            }
        }

        return $n;
    }

    /** Notices for parents, once per phone number. */
    public function notice(array $noticeIds, ?int $sentBy = null): int
    {
        $render = MessageTemplates::renderer('notice');
        $n = 0;
        foreach ($this->dueNotices()->whereIn('id', $noticeIds)->get() as $notice) {
            $guardianIds = Student::active()->when($notice->section_id, fn ($q, $v) => $q->inSection($v))->whereNotNull('guardian_id')->select('guardian_id');
            $phones = Guardian::whereIn('id', $guardianIds)->pluck('phone')->all();
            [$text, $meta] = $render(['title' => $notice->title, 'body' => mb_strimwidth(trim(strip_tags($notice->body)), 0, 900, '…')]);
            $n += $this->sms->send($phones, $text, $sentBy, null, 'notice', "notice:{$notice->id}", $meta);
        }

        return $n;
    }

    /** Published notices for parents that are visible today. */
    protected function dueNotices()
    {
        return Notice::where('is_published', true)->whereIn('audience', ['all', 'parents'])
            ->whereDate('publish_date', '<=', today())
            ->where(fn ($q) => $q->whereNull('expiry_date')->orWhereDate('expiry_date', '>=', today()));
    }

    /**
     * Daily run (messages:daily): notices dated today, and overdue fees on the chosen days after the due date.
     * Fees that were due before WhatsApp was switched on are left out, also from the amount.
     */
    public function daily(): void
    {
        self::later('notice', $this->dueNotices()->whereDate('publish_date', today())->pluck('id')->all());

        if (! MessageTemplates::enabled('reminder')) {
            return;
        }
        $days = array_map('intval', explode(',', (string) Setting::get('overdue_reminder_days')));
        $render = MessageTemplates::renderer('reminder');
        $since = $this->sms->whatsappSince();
        $overdue = FeeInvoice::outstanding()->whereDate('due_date', '<', today())
            ->when($since, fn ($q) => $q->whereDate('due_date', '>=', $since))
            ->whereHas('student', fn ($q) => $q->active())
            ->with('student.guardian', 'student.schoolClass:id,name', 'student.section:id,name')->get()->groupBy('student_id');
        foreach ($overdue as $studentId => $invoices) {
            $today = $invoices->contains(fn ($i) => in_array((int) $i->due_date->copy()->startOfDay()->diffInDays(today()), $days, true));
            if (! $today || $invoices->sum('balance') <= 0) {
                continue;
            }
            [$text, $meta] = $render($this->studentVars($invoices[0]->student) + [
                'fee_amount' => number_format($invoices->sum('balance')), 'due_date' => $invoices->min('due_date')->format('d-M-Y'),
            ]);
            $this->sms->send($invoices[0]->student->guardian?->phone, $text, null, null, 'reminder', "overdue:{$studentId}:".today()->toDateString(), $meta);
        }
    }

    protected function students(iterable $ids): Collection
    {
        return Student::with('guardian:id,name,phone', 'schoolClass:id,name', 'section:id,name')->whereIn('id', $ids)->get();
    }

    public function studentVars(Student $s): array
    {
        return [
            'student_name' => $s->full_name, 'parent_name' => $s->guardian?->name, 'class_name' => $s->schoolClass?->name,
            'section_name' => $s->section?->name, 'admission_no' => $s->admission_no,
        ];
    }
}

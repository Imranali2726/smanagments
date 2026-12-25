<?php

namespace App\Services;

use App\Models\AcademicSession;
use App\Models\Enrollment;
use App\Models\SchoolClass;
use App\Support\Tenant;
use App\Models\FeeInvoice;
use App\Models\FeeStructure;
use App\Models\Setting;
use App\Models\Student;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class FeeService
{
    /**
     * Generate monthly invoices for many students from the class fee structure.
     *
     * @param  array  $options  month (Y-m), due_date, school_class_id?, section_id?, student_ids?,
     *                          fee_type_ids? (include non-monthly fees e.g. admission/exam fee),
     *                          include_transport (bool), include_hostel (bool), created_by
     * @return array{created:int, skipped:int, invoice_ids:array}
     */
    public function generate(array $options): array
    {
        $month = $options['month'];
        $session = AcademicSession::current();
        $dueDate = $options['due_date']
            ?? Carbon::createFromFormat('Y-m-d', $month.'-01')->day(min(28, (int) Setting::get('invoice_due_day', 10)))->toDateString();

        $students = Student::active()
            ->with('transportRoute', 'activeHostelAllocation.room.hostel', 'section:id,name')
            ->when($options['school_class_id'] ?? null, fn ($q, $v) => $q->inClass($v))
            ->when($options['section_id'] ?? null, fn ($q, $v) => $q->inSection($v))
            ->when($options['student_ids'] ?? null, fn ($q, $v) => $q->whereIn('id', $v))
            ->get();

        $isAcademy = (bool) Tenant::school()?->isAcademy();
        $monthStart = Carbon::createFromFormat('Y-m-d', $month.'-01')->startOfDay();
        $monthEnd = $monthStart->copy()->endOfMonth();
        // Academy: every course a student has joined (own course + extra enrollments) is billed separately.
        $enrollments = $isAcademy
            ? Enrollment::with('section:id,name')->whereIn('student_id', $students->pluck('id'))->where('status', 'active')
                ->where(fn ($q) => $q->whereNull('start_date')->orWhere('start_date', '<=', $monthEnd->toDateString()))
                ->where(fn ($q) => $q->whereNull('end_date')->orWhere('end_date', '>=', $monthStart->toDateString()))
                ->get()->groupBy('student_id')
            : collect();
        $classIds = $students->pluck('school_class_id')->merge($enrollments->flatten()->pluck('school_class_id'))->unique();
        $courses = $isAcademy ? SchoolClass::whereIn('id', $classIds)->get()->keyBy('id') : collect();

        $structures = FeeStructure::with('feeType')
            ->whereIn('school_class_id', $classIds)
            ->where(fn ($q) => $q->whereNull('academic_session_id')->orWhere('academic_session_id', $session?->id))
            ->get()
            ->groupBy('school_class_id');

        $extraTypeIds = $options['fee_type_ids'] ?? [];

        $alreadyInvoiced = FeeInvoice::where('month', $month)
            ->where('status', '!=', 'cancelled')
            ->whereIn('student_id', $students->pluck('id'))
            ->pluck('student_id')
            ->flip();

        $created = 0;
        $skipped = 0;
        $ids = [];

        DB::transaction(function () use ($students, $structures, $extraTypeIds, $alreadyInvoiced, $month, $dueDate, $session, $options, $isAcademy, $enrollments, $courses, $monthStart, &$created, &$skipped, &$ids) {
            foreach ($students as $student) {
                if ($alreadyInvoiced->has($student->id)) {
                    $skipped++;

                    continue;
                }

                $items = [];
                if ($isAcademy) {
                    $items = $this->academyItems($student, $enrollments->get($student->id, collect()), $courses, $structures, $extraTypeIds, $monthStart);
                }
                foreach ($isAcademy ? [] : $structures->get($student->school_class_id, collect()) as $structure) {
                    $isMonthly = $structure->feeType->frequency === 'monthly';
                    if ($isMonthly || in_array($structure->fee_type_id, $extraTypeIds)) {
                        $items[] = [
                            'fee_type_id' => $structure->fee_type_id,
                            'description' => $structure->feeType->name,
                            'amount' => (float) $structure->amount,
                        ];
                    }
                }

                if (($options['include_transport'] ?? true) && $student->transportRoute && $student->transportRoute->fare > 0) {
                    $items[] = [
                        'fee_type_id' => null,
                        'description' => 'Transport Fee ('.$student->transportRoute->name.')',
                        'amount' => (float) $student->transportRoute->fare,
                    ];
                }

                $room = $student->activeHostelAllocation?->room;
                if (($options['include_hostel'] ?? true) && $room && $room->cost_per_month > 0) {
                    $items[] = [
                        'fee_type_id' => null,
                        'description' => 'Hostel Fee ('.$room->hostel->name.', Room '.$room->room_no.')',
                        'amount' => (float) $room->cost_per_month,
                    ];
                }

                if (! $items) {
                    $skipped++;

                    continue;
                }

                $invoice = $this->createInvoice($student, $month, $dueDate, $items, (float) $student->monthly_discount, $session?->id, $options['created_by'] ?? null);
                $ids[] = $invoice->id;
                $created++;
            }
        });

        ParentNotifier::later('voucher', $ids, $options['created_by'] ?? null);

        return ['created' => $created, 'skipped' => $skipped, 'invoice_ids' => $ids];
    }

    /**
     * Academy invoice lines: one line per course. A course with its own fee uses it (monthly, or once in
     * the month the student joined); otherwise the course's fee structure is used, like a school class.
     */
    protected function academyItems(Student $student, $enrollments, $courses, $structures, array $extraTypeIds, Carbon $monthStart): array
    {
        $list = collect([['class_id' => $student->school_class_id, 'section_id' => $student->section_id, 'fee' => null,
            'start' => $student->admission_date ? Carbon::parse($student->admission_date) : null, 'batch' => $student->section?->name]]);
        foreach ($enrollments as $e) {
            if ((int) $e->section_id === (int) $student->section_id) {
                $list[0]['fee'] = $e->fee; // own course with a custom fee

                continue;
            }
            $list->push(['class_id' => $e->school_class_id, 'section_id' => $e->section_id, 'fee' => $e->fee,
                'start' => $e->start_date ?? $e->created_at, 'batch' => $e->section?->name]);
        }

        $items = [];
        foreach ($list as $c) {
            $course = $courses->get($c['class_id']);
            if (! $course) {
                continue;
            }
            $label = $course->name.($c['batch'] ? ' ('.$c['batch'].')' : '');
            if ($c['fee'] !== null || $course->course_fee !== null) {
                $amount = (float) ($c['fee'] ?? $course->course_fee);
                $once = $course->fee_frequency === 'one_time';
                $startsThisMonth = $c['start'] && Carbon::parse($c['start'])->format('Y-m') === $monthStart->format('Y-m');
                if ($amount > 0 && (! $once || $startsThisMonth)) {
                    $items[] = ['fee_type_id' => null, 'description' => ($once ? 'Course fee – ' : 'Monthly fee – ').$label, 'amount' => $amount];
                }

                continue;
            }
            foreach ($structures->get($c['class_id'], collect()) as $structure) {
                if ($structure->feeType->frequency === 'monthly' || in_array($structure->fee_type_id, $extraTypeIds)) {
                    $items[] = ['fee_type_id' => $structure->fee_type_id, 'description' => $structure->feeType->name.' – '.$label, 'amount' => (float) $structure->amount];
                }
            }
        }

        return $items;
    }

    public function createInvoice(Student $student, string $month, string $dueDate, array $items, float $discount = 0, ?int $sessionId = null, ?int $createdBy = null, ?string $notes = null): FeeInvoice
    {
        $invoice = FeeInvoice::create([
            'student_id' => $student->id,
            'academic_session_id' => $sessionId ?? AcademicSession::current()?->id,
            'month' => $month,
            'issue_date' => today()->toDateString(),
            'due_date' => $dueDate,
            'discount' => $discount,
            'fine' => 0,
            'notes' => $notes,
            'created_by' => $createdBy,
        ]);

        $invoice->items()->createMany($items);

        return $invoice->recalculate();
    }

    /** Adds the flat late fee (settings.late_fee_amount) to overdue invoices that have no fine yet. */
    public function applyLateFines(): int
    {
        $fine = (float) Setting::get('late_fee_amount', 0);
        if ($fine <= 0) {
            return 0;
        }

        $count = 0;
        FeeInvoice::outstanding()
            ->whereDate('due_date', '<', today())
            ->where('fine', 0)
            ->chunkById(200, function ($invoices) use ($fine, &$count) {
                foreach ($invoices as $invoice) {
                    $invoice->fine = $fine;
                    $invoice->recalculate();
                    $count++;
                }
            });

        return $count;
    }
}

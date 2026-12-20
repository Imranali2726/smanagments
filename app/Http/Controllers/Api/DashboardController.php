<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\Expense;
use App\Models\FeeInvoice;
use App\Models\FeePayment;
use App\Models\AdmissionApplication;
use App\Models\AdmissionEnquiry;
use App\Models\Complaint;
use App\Models\Guardian;
use App\Models\Income;
use App\Models\InventoryItem;
use App\Models\LeaveRequest;
use App\Models\PaymentSubmission;
use App\Models\Notice;
use App\Models\SalaryPayment;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\BookIssue;
use App\Models\ExamSchedule;
use App\Models\Homework;
use App\Models\StaffAttendance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $today = today();
        $monthStart = $today->copy()->startOfMonth();
        $monthEnd = $today->copy()->endOfMonth();

        $attendanceToday = Attendance::whereDate('date', $today)
            ->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');
        $marked = (int) $attendanceToday->sum();
        $present = (int) ($attendanceToday['present'] ?? 0) + (int) ($attendanceToday['late'] ?? 0);

        $outstanding = FeeInvoice::outstanding()->selectRaw('COALESCE(SUM(total - paid),0) as due, COUNT(DISTINCT student_id) as students')->first();

        // Last 12 months: fee income vs expenses vs salaries
        $chart = [];
        for ($i = 11; $i >= 0; $i--) {
            $start = $today->copy()->startOfMonth()->subMonths($i);
            $end = $start->copy()->endOfMonth();
            $chart[] = [
                'month' => $start->format('Y-m'),
                'label' => $start->format('M Y'),
                'fee_collected' => (float) FeePayment::whereBetween('paid_on', [$start, $end])->sum('amount'),
                'other_income' => (float) Income::whereBetween('income_date', [$start, $end])->sum('amount'),
                'expenses' => (float) Expense::whereBetween('expense_date', [$start, $end])->sum('amount'),
                'salaries' => (float) SalaryPayment::where('status', 'paid')->where('month', $start->format('Y-m'))->sum('net_salary'),
            ];
        }

        return response()->json([
            'counts' => [
                'students' => Student::active()->count(),
                'male_students' => Student::active()->where('gender', 'male')->count(),
                'female_students' => Student::active()->where('gender', 'female')->count(),
                'teachers' => Teacher::where('status', 'active')->count(),
                'guardians' => Guardian::count(),
                'classes' => SchoolClass::count(),
                'sections' => Section::count(),
                'new_admissions_this_month' => Student::whereBetween('admission_date', [$monthStart, $monthEnd])->count(),
            ],
            'attendance_today' => [
                'marked' => $marked,
                'present' => (int) ($attendanceToday['present'] ?? 0),
                'absent' => (int) ($attendanceToday['absent'] ?? 0),
                'late' => (int) ($attendanceToday['late'] ?? 0),
                'leave' => (int) ($attendanceToday['leave'] ?? 0),
                'percentage' => $marked ? round($present / $marked * 100, 1) : null,
            ],
            'finance' => [
                'collected_today' => (float) FeePayment::whereDate('paid_on', $today)->sum('amount'),
                'collected_this_month' => (float) FeePayment::whereBetween('paid_on', [$monthStart, $monthEnd])->sum('amount'),
                'billed_this_month' => (float) FeeInvoice::where('month', $today->format('Y-m'))->where('status', '!=', 'cancelled')->sum('total'),
                'outstanding_dues' => (float) $outstanding->due,
                'defaulter_students' => (int) $outstanding->students,
                'other_income_this_month' => (float) Income::whereBetween('income_date', [$monthStart, $monthEnd])->sum('amount'),
                'expenses_this_month' => (float) Expense::whereBetween('expense_date', [$monthStart, $monthEnd])->sum('amount'),
                'salaries_paid_this_month' => (float) SalaryPayment::where('status', 'paid')->where('month', $today->format('Y-m'))->sum('net_salary'),
            ],
            'pending' => [
                'admission_applications' => AdmissionApplication::where('status', 'pending')->count(),
                'enquiries_follow_up' => AdmissionEnquiry::whereIn('status', ['open', 'follow_up'])->count(),
                'leave_requests' => LeaveRequest::where('status', 'pending')->count(),
                'online_payments' => PaymentSubmission::where('status', 'pending')->count(),
                'complaints' => Complaint::whereIn('status', ['open', 'in_progress'])->count(),
                'low_stock_items' => InventoryItem::whereColumn('quantity', '<=', 'reorder_level')->count(),
            ],
            'monthly_chart' => $chart,
            'class_strength' => SchoolClass::withCount(['students' => fn ($q) => $q->where('status', 'active')])
                ->orderBy('numeric_level')->get(['id', 'name']),
            'recent_payments' => FeePayment::with('invoice.student:id,first_name,last_name,admission_no')
                ->latest()->limit(8)->get(),
            'notices' => Notice::visibleTo($request->user())->orderByDesc('publish_date')->limit(5)->get(['id', 'title', 'publish_date', 'audience']),
        ] + $this->insights());
    }

    /** Extra numbers for the dashboard charts: the week's attendance, classes today, staff, exams, library. */
    protected function insights(): array
    {
        $today = today();

        // Last 7 school days (Sundays skipped): attendance by status.
        $days = [];
        for ($d = $today->copy(); count($days) < 7; $d->subDay()) {
            if (! $d->isSunday()) {
                array_unshift($days, $d->copy());
            }
        }
        $byDay = Attendance::whereBetween('date', [$days[0]->toDateString(), $today->toDateString()])
            ->selectRaw('DATE(date) as d, status, COUNT(*) as n')->groupBy('d', 'status')->get()
            ->groupBy('d');
        $week = array_map(function ($d) use ($byDay) {
            $rows = collect($byDay->get($d->toDateString(), []))->pluck('n', 'status');

            return ['date' => $d->toDateString(), 'label' => $d->format('D'), 'present' => (int) ($rows['present'] ?? 0),
                'late' => (int) ($rows['late'] ?? 0), 'absent' => (int) ($rows['absent'] ?? 0), 'leave' => (int) ($rows['leave'] ?? 0)];
        }, $days);

        // Every section today: strength, marked, present (late counts as present).
        $marks = Attendance::whereDate('date', $today)
            ->selectRaw("section_id, COUNT(*) as marked, SUM(status IN ('present','late')) as present")
            ->groupBy('section_id')->get()->keyBy('section_id');
        $sections = Section::with('schoolClass:id,name,numeric_level', 'classTeacher:id,name')
            ->withCount(['students' => fn ($q) => $q->where('status', 'active')])->get()
            ->filter(fn ($s) => $s->students_count > 0)
            ->sortBy(fn ($s) => [(int) $s->schoolClass?->numeric_level, $s->schoolClass?->name, $s->name])
            ->map(function ($s) use ($marks) {
                $m = $marks->get($s->id);

                return ['id' => $s->id, 'name' => trim(($s->schoolClass?->name ?? '').' – '.$s->name, ' –'), 'students' => $s->students_count,
                    'marked' => (int) ($m->marked ?? 0), 'present' => (int) ($m->present ?? 0),
                    'percentage' => $m && $m->marked ? round($m->present / $m->marked * 100) : null,
                    'class_teacher' => $s->classTeacher?->name];
            })->values();

        // Teachers today: attendance status, and their homework this week.
        $staffToday = StaffAttendance::whereDate('date', $today)->pluck('status', 'teacher_id');
        $weekStart = $today->copy()->startOfWeek();
        $hw = Homework::where('assigned_date', '>=', $weekStart->toDateString())->selectRaw('teacher_id, COUNT(*) as n')->groupBy('teacher_id')->pluck('n', 'teacher_id');
        $markedBy = Attendance::whereDate('date', $today)->whereNotNull('marked_by')->selectRaw('marked_by, COUNT(DISTINCT section_id) as n')->groupBy('marked_by')->pluck('n', 'marked_by');
        $teachers = Teacher::where('status', 'active')->orderBy('name')->get(['id', 'user_id', 'name', 'designation', 'staff_type'])
            ->map(fn ($t) => ['id' => $t->id, 'name' => $t->name, 'designation' => $t->designation, 'today' => $staffToday->get($t->id),
                'homework_week' => (int) ($hw[$t->id] ?? 0), 'attendance_sections_today' => (int) ($t->user_id ? ($markedBy[$t->user_id] ?? 0) : 0)]);

        // Admissions per month (last 6) and fee collection per day (last 30).
        $admissions = [];
        for ($i = 5; $i >= 0; $i--) {
            $m = $today->copy()->startOfMonth()->subMonths($i);
            $admissions[] = ['label' => $m->format('M'), 'value' => Student::whereBetween('admission_date', [$m, $m->copy()->endOfMonth()])->count()];
        }
        $feeDays = FeePayment::where('paid_on', '>=', $today->copy()->subDays(29)->toDateString())
            ->selectRaw('DATE(paid_on) as d, SUM(amount) as total')->groupBy('d')->pluck('total', 'd');
        $feeDaily = [];
        for ($i = 29; $i >= 0; $i--) {
            $d = $today->copy()->subDays($i)->toDateString();
            $feeDaily[] = ['date' => $d, 'value' => (float) ($feeDays[$d] ?? 0)];
        }

        return [
            'attendance_week' => $week,
            'sections_today' => $sections,
            'staff_today' => [
                'total' => $teachers->count(),
                'marked' => $staffToday->count(),
                'present' => $staffToday->filter(fn ($s) => in_array($s, ['present', 'late'], true))->count(),
                'absent' => $staffToday->filter(fn ($s) => $s === 'absent')->count(),
                'leave' => $staffToday->filter(fn ($s) => $s === 'leave')->count(),
            ],
            'teachers' => $teachers,
            'admissions_monthly' => $admissions,
            'fee_daily' => $feeDaily,
            'exams_upcoming' => ExamSchedule::with('exam:id,name', 'schoolClass:id,name', 'subject:id,name')
                ->whereBetween('exam_date', [$today->toDateString(), $today->copy()->addDays(14)->toDateString()])
                ->orderBy('exam_date')->orderBy('start_time')->limit(6)->get(['id', 'exam_id', 'school_class_id', 'subject_id', 'exam_date', 'start_time']),
            'library_overdue' => BookIssue::whereNull('return_date')->whereDate('due_date', '<', $today)->count(),
        ];
    }
}

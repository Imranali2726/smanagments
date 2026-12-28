<?php

use App\Http\Controllers\Api\AcademicSessionController;
use App\Http\Controllers\Api\AdmissionApplicationController;
use App\Http\Controllers\Api\AdmissionEnquiryController;
use App\Http\Controllers\Api\AssetController;
use App\Http\Controllers\Api\AttendanceController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BookController;
use App\Http\Controllers\Api\ClassSubjectController;
use App\Http\Controllers\Api\ComplaintController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\EnrollmentController;
use App\Http\Controllers\Api\EventController;
use App\Http\Controllers\Api\ExamController;
use App\Http\Controllers\Api\ExamScheduleController;
use App\Http\Controllers\Api\ExpenseController;
use App\Http\Controllers\Api\FeeController;
use App\Http\Controllers\Api\FeeStructureController;
use App\Http\Controllers\Api\FeeTypeController;
use App\Http\Controllers\Api\GradeController;
use App\Http\Controllers\Api\LandingController;
use App\Http\Controllers\Api\StaffActivityController;
use App\Http\Controllers\Api\GuardianController;
use App\Http\Controllers\Api\HomeworkController;
use App\Http\Controllers\Api\HomeworkSubmissionController;
use App\Http\Controllers\Api\HostelAllocationController;
use App\Http\Controllers\Api\HostelController;
use App\Http\Controllers\Api\HostelRoomController;
use App\Http\Controllers\Api\IncomeController;
use App\Http\Controllers\Api\InventoryController;
use App\Http\Controllers\Api\InventoryItemController;
use App\Http\Controllers\Api\LeaveRequestController;
use App\Http\Controllers\Api\LeaveTypeController;
use App\Http\Controllers\Api\LibraryController;
use App\Http\Controllers\Api\MessageController;
use App\Http\Controllers\Api\NoticeController;
use App\Http\Controllers\Api\OnlineTestController;
use App\Http\Controllers\Api\OwnerController;
use App\Http\Controllers\Api\PaymentMethodController;
use App\Http\Controllers\Api\PaymentSubmissionController;
use App\Http\Controllers\Api\PlatformController;
use App\Http\Controllers\Api\PayrollController;
use App\Http\Controllers\Api\PhoneCallController;
use App\Http\Controllers\Api\PortalController;
use App\Http\Controllers\Api\PostalRecordController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\ResultController;
use App\Http\Controllers\Api\SchoolClassController;
use App\Http\Controllers\Api\SectionController;
use App\Http\Controllers\Api\SchoolWhatsappController;
use App\Http\Controllers\Api\SettingController;
use App\Http\Controllers\Api\SmsController;
use App\Http\Controllers\Api\StudentController;
use App\Http\Controllers\Api\StudentRemarkController;
use App\Http\Controllers\Api\StudyMaterialController;
use App\Http\Controllers\Api\SubjectController;
use App\Http\Controllers\Api\SupplierController;
use App\Http\Controllers\Api\TeacherController;
use App\Http\Controllers\Api\TimetableController;
use App\Http\Controllers\Api\TransportRouteController;
use App\Http\Controllers\Api\TwoFactorController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\WebsiteController;
use App\Http\Controllers\Api\VehicleController;
use App\Http\Controllers\Api\VisitorController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| School Management System API  (all routes are prefixed with /api)
|--------------------------------------------------------------------------
| Roles: admin, teacher, student, parent, accountant, librarian, receptionist
| "role:x,y" allows those roles; admin is always allowed, and so is the principal
| unless the route also lists "!principal".
*/

// Numeric IDs only, so /students/bulk or /students/import-template never hit /students/{student}.
Route::pattern('student', '[0-9]+');
Route::pattern('id', '[0-9]+');

Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
Route::post('/login/two-factor', [AuthController::class, 'loginTwoFactor'])->middleware('throttle:10,1');

// ---------- Public (no login): online admission ----------
// Each school's public website (on its own sub-domain).
Route::get('/public/landing', [LandingController::class, 'publicContent'])->middleware('throttle:120,1');
Route::post('/public/landing/event', [LandingController::class, 'event'])->middleware('throttle:30,1');
Route::get('/public/site', [WebsiteController::class, 'site'])->middleware('throttle:120,1');
// Mobile app: check a school code before login
Route::get('/public/app', [\App\Http\Controllers\Api\MobileController::class, 'config'])->middleware('throttle:60,1');

Route::prefix('public')->middleware('throttle:20,1')->group(function () {
    Route::get('/admission-form', [AdmissionApplicationController::class, 'formOptions']);
    Route::post('/admission-applications', [AdmissionApplicationController::class, 'apply']);
    Route::get('/admission-applications/status', [AdmissionApplicationController::class, 'status']);
});

// ---------- Platform super admin (main domain only) ----------
Route::middleware(['auth:sanctum', 'tenant.user', 'superadmin'])->prefix('platform')->group(function () {
    Route::get('/overview', [PlatformController::class, 'overview']);
    Route::get('/modules', [PlatformController::class, 'modules']);
    Route::get('/schools', [PlatformController::class, 'index']);
    Route::post('/schools', [PlatformController::class, 'store']);
    Route::get('/schools/{school}', [PlatformController::class, 'show']);
    Route::put('/schools/{school}', [PlatformController::class, 'update']);
    Route::post('/schools/{school}/admin-password', [PlatformController::class, 'resetAdmin']);
    Route::put('/schools/{school}/admin-login', [PlatformController::class, 'updateAdminLogin']);
    Route::get('/schools/{school}/sms', [PlatformController::class, 'smsHistory']);
    Route::post('/schools/{school}/sms', [PlatformController::class, 'smsCredit']);
    Route::get('/schools/{school}/whatsapp', [PlatformController::class, 'whatsapp']);
    Route::put('/schools/{school}/whatsapp', [PlatformController::class, 'updateWhatsapp']);
    Route::get('/schools/{school}/whatsapp/bills', [\App\Http\Controllers\Api\WhatsappUsageController::class, 'bills']);
    Route::get('/whatsapp', [\App\Http\Controllers\Api\WhatsappUsageController::class, 'index']);
    Route::put('/whatsapp/bills/{bill}', [\App\Http\Controllers\Api\WhatsappUsageController::class, 'update']);

    // Main landing page content (aasschoolmanager.com)
    Route::get('/landing', [LandingController::class, 'show']);
    Route::put('/landing', [LandingController::class, 'update']);
    Route::get('/landing/stats', [LandingController::class, 'stats']);

    // Platform services: SMS gateway, WhatsApp, email (SMTP), support contact
    Route::get('/services', [\App\Http\Controllers\Api\PlatformServiceController::class, 'index']);
    Route::put('/services/{section}', [\App\Http\Controllers\Api\PlatformServiceController::class, 'update']);
    Route::post('/services/{section}/test', [\App\Http\Controllers\Api\PlatformServiceController::class, 'test'])->middleware('throttle:10,1');

    // Multi-campus school groups
    Route::get('/groups', [PlatformController::class, 'groups']);
    Route::post('/groups', [PlatformController::class, 'storeGroup']);
    Route::put('/groups/{group}', [PlatformController::class, 'updateGroup']);
    Route::post('/groups/{group}/owners', [PlatformController::class, 'addOwner']);
    Route::delete('/groups/{group}/owners/{owner}', [PlatformController::class, 'removeOwner']);
});

// ---------- Group owner: all campuses (main domain) ----------
Route::middleware(['auth:sanctum', 'tenant.user', 'owner'])->prefix('owner')->group(function () {
    Route::get('/campuses', [OwnerController::class, 'campuses']);
    Route::get('/overview', [OwnerController::class, 'overview']);
});

Route::middleware(['auth:sanctum', 'tenant.user'])->group(function () {

    // ---------- Account (every role) ----------
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::post('/logout-all', [AuthController::class, 'logoutAll']);
    Route::get('/profile', [AuthController::class, 'profile']);
    Route::put('/profile', [AuthController::class, 'updateDetails']);
    Route::post('/profile', [AuthController::class, 'updateProfile']);
    Route::post('/change-password', [AuthController::class, 'changePassword']);
    Route::get('/two-factor', [TwoFactorController::class, 'status']);
    Route::post('/two-factor/enable', [TwoFactorController::class, 'enable'])->middleware('throttle:10,1');
    Route::post('/two-factor/confirm', [TwoFactorController::class, 'confirm'])->middleware('throttle:10,1');
    Route::post('/two-factor/recovery-codes', [TwoFactorController::class, 'recoveryCodes'])->middleware('throttle:10,1');
    Route::post('/two-factor/disable', [TwoFactorController::class, 'disable'])->middleware('throttle:10,1');
    Route::get('/notices/feed', [NoticeController::class, 'feed']);
    Route::get('/events/feed', [EventController::class, 'feed']);
    Route::get('/settings', [SettingController::class, 'index']);
    Route::get('/payment-methods/active', [PaymentSubmissionController::class, 'methods']);

    // Messages (two-way communication)
    Route::get('/messages', [MessageController::class, 'index']);
    Route::get('/messages/contacts', [MessageController::class, 'contacts']);
    Route::get('/messages/unread-count', [MessageController::class, 'unreadCount']);
    Route::get('/messages/{message}', [MessageController::class, 'show']);
    Route::post('/messages', [MessageController::class, 'store']);

    // Leave requests (staff apply for themselves, parents for their children)
    Route::get('/leave-requests', [LeaveRequestController::class, 'index']);
    Route::post('/leave-requests', [LeaveRequestController::class, 'store']);
    Route::post('/leave-requests/{id}/cancel', [LeaveRequestController::class, 'cancel']);
    Route::get('/leave-types', [LeaveTypeController::class, 'index']);

    // ---------- School admin only (not the principal) ----------
    Route::middleware('role:admin,!principal')->group(function () {
        Route::put('/settings', [SettingController::class, 'update']);
        Route::post('/settings', [SettingController::class, 'update']); // for multipart (logo upload)
        // The school's own WhatsApp account and message texts
        Route::get('/sms/whatsapp', [SchoolWhatsappController::class, 'show']);
        Route::put('/sms/whatsapp', [SchoolWhatsappController::class, 'update']);
        Route::delete('/sms/whatsapp', [SchoolWhatsappController::class, 'destroy']);
        Route::post('/sms/whatsapp/test', [SchoolWhatsappController::class, 'test'])->middleware('throttle:10,1');
        Route::put('/sms/templates', [SchoolWhatsappController::class, 'templates']);
        Route::post('/users/{user}/reset-two-factor', [TwoFactorController::class, 'resetForUser']);
        Route::get('/website', [WebsiteController::class, 'show']);
        Route::put('/website', [WebsiteController::class, 'update']);
        Route::post('/website/image', [WebsiteController::class, 'upload']);

        Route::apiResource('users', UserController::class);
        Route::post('/users/bulk', [UserController::class, 'bulk']);
        Route::apiResource('payment-methods', PaymentMethodController::class);
        Route::post('/payment-methods/bulk', [PaymentMethodController::class, 'bulk']);
        Route::delete('/fee-payments/{payment}', [FeeController::class, 'deletePayment']);
    });

    // ---------- Admin & principal ----------
    Route::middleware('role:admin')->group(function () {
        // Staff tracking
        Route::get('/staff-activity/logs', [StaffActivityController::class, 'logs']);
        Route::get('/staff-activity/users', [StaffActivityController::class, 'users']);
        Route::get('/staff-activity/performance', [StaffActivityController::class, 'performance']);

        Route::apiResource('academic-sessions', AcademicSessionController::class);
        Route::post('/academic-sessions/bulk', [AcademicSessionController::class, 'bulk']);
        Route::apiResource('classes', SchoolClassController::class)->except(['index', 'show']);
        Route::post('/classes/bulk', [SchoolClassController::class, 'bulk']);
        Route::apiResource('sections', SectionController::class)->except(['index', 'show']);
        Route::post('/sections/bulk', [SectionController::class, 'bulk']);
        Route::apiResource('subjects', SubjectController::class)->except(['index', 'show']);
        Route::post('/subjects/bulk', [SubjectController::class, 'bulk']);
        Route::apiResource('class-subjects', ClassSubjectController::class)->except(['index', 'show']);
        Route::post('/class-subjects/bulk', [ClassSubjectController::class, 'bulk']);
        Route::apiResource('teachers', TeacherController::class)->except(['index', 'show']);
        Route::post('/teachers/bulk', [TeacherController::class, 'bulk']);
        Route::apiResource('guardians', GuardianController::class)->except(['index', 'show']);
        Route::post('/guardians/bulk', [GuardianController::class, 'bulk']);
        Route::apiResource('students', StudentController::class)->except(['index', 'show']);
        Route::post('/students/bulk', [StudentController::class, 'bulk']);
        Route::post('/students/promote', [StudentController::class, 'promote']);
        Route::patch('/students/bulk', [StudentController::class, 'bulkUpdate']);
        Route::post('/students/import', [StudentController::class, 'import']);
        Route::get('/students/import-template', [StudentController::class, 'importTemplate']);
        Route::post('/students/{student}', [StudentController::class, 'update']); // multipart update (photo)
        // Academy: extra courses / batches of a student
        Route::get('/enrollments', [EnrollmentController::class, 'index']);
        Route::post('/enrollments', [EnrollmentController::class, 'store']);
        Route::put('/enrollments/{enrollment}', [EnrollmentController::class, 'update']);
        Route::delete('/enrollments/{enrollment}', [EnrollmentController::class, 'destroy']);

        Route::get('/admission-applications', [AdmissionApplicationController::class, 'index']);
        Route::get('/admission-applications/{id}', [AdmissionApplicationController::class, 'show']);
        Route::post('/admission-applications', [AdmissionApplicationController::class, 'store']);
        Route::delete('/admission-applications/{id}', [AdmissionApplicationController::class, 'destroy']);
        Route::post('/admission-applications/{id}/approve', [AdmissionApplicationController::class, 'approve']);
        Route::post('/admission-applications/{id}/reject', [AdmissionApplicationController::class, 'reject']);

        Route::apiResource('exam-schedules', ExamScheduleController::class)->except(['index', 'show']);
        Route::post('/exam-schedules/bulk', [ExamScheduleController::class, 'bulk']);
        Route::apiResource('leave-types', LeaveTypeController::class)->except(['index']);
        Route::post('/leave-types/bulk', [LeaveTypeController::class, 'bulk']);
        Route::post('/leave-requests/{id}/approve', [LeaveRequestController::class, 'approve']);
        Route::post('/leave-requests/{id}/reject', [LeaveRequestController::class, 'reject']);

        Route::apiResource('vehicles', VehicleController::class);
        Route::post('/vehicles/bulk', [VehicleController::class, 'bulk']);

        // Hostel
        Route::apiResource('hostels', HostelController::class);
        Route::post('/hostels/bulk', [HostelController::class, 'bulk']);
        Route::apiResource('hostel-rooms', HostelRoomController::class);
        Route::post('/hostel-rooms/bulk', [HostelRoomController::class, 'bulk']);
        Route::get('/hostels-occupancy', [HostelAllocationController::class, 'occupancy']);
        Route::get('/hostel-allocations', [HostelAllocationController::class, 'index']);
        Route::post('/hostel-allocations', [HostelAllocationController::class, 'store']);
        Route::post('/hostel-allocations/{allocation}/vacate', [HostelAllocationController::class, 'vacate']);
        Route::apiResource('timetables', TimetableController::class)->except(['index', 'show']);
        Route::post('/timetables/bulk', [TimetableController::class, 'bulk']);
        Route::apiResource('exams', ExamController::class)->except(['index', 'show']);
        Route::post('/exams/bulk', [ExamController::class, 'bulk']);
        Route::apiResource('grades', GradeController::class)->except(['index', 'show']);
        Route::post('/grades/bulk', [GradeController::class, 'bulk']);
        Route::apiResource('transport-routes', TransportRouteController::class);
        Route::post('/transport-routes/bulk', [TransportRouteController::class, 'bulk']);
        Route::apiResource('notices', NoticeController::class);
        Route::post('/notices/bulk', [NoticeController::class, 'bulk']);
        Route::apiResource('events', EventController::class);
        Route::post('/events/bulk', [EventController::class, 'bulk']);
        Route::put('/student-remarks/{id}', [StudentRemarkController::class, 'update']);
        Route::delete('/student-remarks/{id}', [StudentRemarkController::class, 'destroy']);

        Route::get('/staff-attendance', [AttendanceController::class, 'staffSheet']);
        Route::post('/staff-attendance', [AttendanceController::class, 'staffStore']);
        Route::get('/staff-attendance/report', [AttendanceController::class, 'staffReport']);


        Route::post('/sms/send', [SmsController::class, 'send']);
        Route::get('/sms/logs', [SmsController::class, 'logs']);
        Route::get('/sms/balance', [SmsController::class, 'balance']);

        Route::get('/reports/student-strength', [ReportController::class, 'studentStrength']);
    });

    // ---------- Staff (read access to master data) ----------
    Route::middleware('role:teacher,accountant,librarian,receptionist')->group(function () {
        Route::apiResource('classes', SchoolClassController::class)->only(['index', 'show']);
        Route::apiResource('sections', SectionController::class)->only(['index', 'show']);
        Route::apiResource('subjects', SubjectController::class)->only(['index', 'show']);
        Route::apiResource('class-subjects', ClassSubjectController::class)->only(['index', 'show']);
        Route::apiResource('teachers', TeacherController::class)->only(['index', 'show']);
        Route::apiResource('guardians', GuardianController::class)->only(['index', 'show']);
        Route::apiResource('students', StudentController::class)->only(['index', 'show']);
        Route::apiResource('timetables', TimetableController::class)->only(['index', 'show']);
        Route::apiResource('exams', ExamController::class)->only(['index', 'show']);
        Route::apiResource('grades', GradeController::class)->only(['index', 'show']);
        Route::apiResource('exam-schedules', ExamScheduleController::class)->only(['index', 'show']);
        Route::get('/students/{id}/history', [StudentController::class, 'history']);
    });

    // ---------- Dashboard ----------
    Route::get('/dashboard', [DashboardController::class, 'index'])->middleware('role:accountant');

    // ---------- Academics: teachers ----------
    Route::middleware('role:teacher')->group(function () {
        // Online tests: quizzes & assignments (admin: all, teacher: own)
        Route::get('/online-tests', [OnlineTestController::class, 'index']);
        Route::post('/online-tests', [OnlineTestController::class, 'store']);
        Route::get('/online-tests/{id}', [OnlineTestController::class, 'show'])->whereNumber('id');
        Route::put('/online-tests/{id}', [OnlineTestController::class, 'update'])->whereNumber('id');
        Route::delete('/online-tests/{id}', [OnlineTestController::class, 'destroy'])->whereNumber('id');
        Route::post('/online-tests/{id}/publish', [OnlineTestController::class, 'publish'])->whereNumber('id');
        Route::post('/online-tests/{id}/attachment', [OnlineTestController::class, 'attachment'])->whereNumber('id');
        Route::get('/online-tests/{id}/results', [OnlineTestController::class, 'results'])->whereNumber('id');
        Route::get('/online-tests/{id}/attempts/{attempt}', [OnlineTestController::class, 'attempt'])->whereNumber(['id', 'attempt']);
        Route::put('/online-tests/{id}/attempts/{attempt}/grade', [OnlineTestController::class, 'grade'])->whereNumber(['id', 'attempt']);

        Route::get('/attendance', [AttendanceController::class, 'sheet']);
        Route::post('/attendance', [AttendanceController::class, 'store']);
        Route::get('/attendance/report', [AttendanceController::class, 'monthlyReport']);
        Route::get('/attendance/students/{student}', [AttendanceController::class, 'student']);
        Route::get('/reports/attendance-summary', [ReportController::class, 'attendanceSummary']);

        Route::get('/marks/sheet', [ResultController::class, 'sheet']);
        Route::post('/marks', [ResultController::class, 'store']);
        Route::get('/results/section', [ResultController::class, 'section']);
        Route::get('/results/report-card', [ResultController::class, 'reportCard']);
        Route::get('/results/subject-performance', [ResultController::class, 'subjectPerformance']);
        Route::get('/results/student-progress', [ResultController::class, 'studentProgress']);

        Route::apiResource('homework', HomeworkController::class);
        Route::post('/homework/bulk', [HomeworkController::class, 'bulk']);
        Route::post('/homework/{homework}', [HomeworkController::class, 'update']); // multipart update
        Route::get('/homework/{homework}/submissions', [HomeworkSubmissionController::class, 'index']);
        Route::post('/homework-submissions/{submission}/evaluate', [HomeworkSubmissionController::class, 'evaluate']);

        // Download center
        Route::apiResource('study-materials', StudyMaterialController::class);
        Route::post('/study-materials/bulk', [StudyMaterialController::class, 'bulk']);
        Route::post('/study-materials/{study_material}', [StudyMaterialController::class, 'update']); // multipart update

        // Report-card comments of the class teacher (AI drafts or by hand)
        Route::get('/result-comments', [\App\Http\Controllers\Api\ResultCommentController::class, 'index']);
        Route::put('/result-comments', [\App\Http\Controllers\Api\ResultCommentController::class, 'update']);
        Route::post('/result-comments/generate', [\App\Http\Controllers\Api\ResultCommentController::class, 'generate'])->middleware('throttle:30,1');

        Route::get('/student-remarks', [StudentRemarkController::class, 'index']);
        Route::post('/student-remarks', [StudentRemarkController::class, 'store']);

        Route::get('/teacher/classes', [PortalController::class, 'teacherClasses']);
        Route::get('/teacher/timetable', [PortalController::class, 'teacherTimetable']);
    });

    // ---------- Finance: accountants ----------
    Route::middleware('role:accountant')->group(function () {
        Route::apiResource('fee-types', FeeTypeController::class);
        Route::post('/fee-types/bulk', [FeeTypeController::class, 'bulk']);
        Route::apiResource('fee-structures', FeeStructureController::class);
        Route::post('/fee-structures/bulk', [FeeStructureController::class, 'bulk']);

        Route::get('/fee-invoices', [FeeController::class, 'index']);
        Route::post('/fee-invoices', [FeeController::class, 'store']);
        Route::post('/fee-invoices/generate', [FeeController::class, 'generate']);
        Route::post('/fee-invoices/apply-late-fines', [FeeController::class, 'applyLateFines']);
        Route::post('/fee-invoices/vouchers', [FeeController::class, 'vouchers']);
        Route::get('/fee-invoices/{invoice}', [FeeController::class, 'show']);
        Route::put('/fee-invoices/{invoice}', [FeeController::class, 'update']);
        Route::post('/fee-invoices/{invoice}/cancel', [FeeController::class, 'cancel']);
        Route::post('/fee-invoices/{invoice}/payments', [FeeController::class, 'pay']);
        Route::get('/fee-invoices/{invoice}/voucher', [FeeController::class, 'voucher']);
        Route::get('/fee-payments/{payment}/receipt', [FeeController::class, 'receipt']);

        Route::get('/payment-submissions', [PaymentSubmissionController::class, 'index']);
        Route::post('/payment-submissions/{submission}/approve', [PaymentSubmissionController::class, 'approve']);
        Route::post('/payment-submissions/{submission}/reject', [PaymentSubmissionController::class, 'reject']);

        Route::get('/fees/defaulters', [FeeController::class, 'defaulters']);
        Route::post('/fees/send-reminders', [FeeController::class, 'sendReminders']);
        Route::get('/fees/students/{student}/ledger', [FeeController::class, 'ledger']);
        Route::get('/fees/collection-report', [FeeController::class, 'collectionReport']);
        Route::get('/fees/reconciliation', [FeeController::class, 'reconciliation']);

        Route::get('/payroll', [PayrollController::class, 'index']);
        Route::post('/payroll/generate', [PayrollController::class, 'generate']);
        Route::put('/payroll/{salary}', [PayrollController::class, 'update']);
        Route::delete('/payroll/{salary}', [PayrollController::class, 'destroy']);
        Route::post('/payroll/{salary}/pay', [PayrollController::class, 'pay']);
        Route::get('/payroll/{salary}/slip', [PayrollController::class, 'slip']);

        Route::apiResource('expenses', ExpenseController::class);
        Route::post('/expenses/bulk', [ExpenseController::class, 'bulk']);
        Route::apiResource('incomes', IncomeController::class);
        Route::post('/incomes/bulk', [IncomeController::class, 'bulk']);
        Route::get('/reports/income-expense', [ReportController::class, 'incomeExpense']);

        // Inventory & assets (store)
        Route::apiResource('suppliers', SupplierController::class);
        Route::post('/suppliers/bulk', [SupplierController::class, 'bulk']);
        Route::apiResource('inventory-items', InventoryItemController::class);
        Route::post('/inventory-items/bulk', [InventoryItemController::class, 'bulk']);
        Route::get('/stock-movements', [InventoryController::class, 'movements']);
        Route::post('/stock-movements', [InventoryController::class, 'store']);
        Route::get('/inventory/report', [InventoryController::class, 'report']);
        Route::apiResource('assets', AssetController::class);
        Route::post('/assets/bulk', [AssetController::class, 'bulk']);
    });

    // ---------- Front office: receptionists ----------
    Route::middleware('role:receptionist')->group(function () {
        Route::apiResource('admission-enquiries', AdmissionEnquiryController::class);
        Route::post('/admission-enquiries/bulk', [AdmissionEnquiryController::class, 'bulk']);
        Route::apiResource('visitors', VisitorController::class);
        Route::post('/visitors/bulk', [VisitorController::class, 'bulk']);
        Route::apiResource('phone-calls', PhoneCallController::class);
        Route::post('/phone-calls/bulk', [PhoneCallController::class, 'bulk']);
        Route::apiResource('postal-records', PostalRecordController::class);
        Route::post('/postal-records/bulk', [PostalRecordController::class, 'bulk']);
        Route::post('/postal-records/{postal_record}', [PostalRecordController::class, 'update']); // multipart update
        Route::apiResource('complaints', ComplaintController::class);
        Route::post('/complaints/bulk', [ComplaintController::class, 'bulk']);
    });

    // ---------- Library: librarians ----------
    Route::middleware('role:librarian')->group(function () {
        Route::apiResource('books', BookController::class);
        Route::post('/books/bulk', [BookController::class, 'bulk']);
        Route::get('/book-issues', [LibraryController::class, 'index']);
        Route::post('/book-issues', [LibraryController::class, 'issue']);
        Route::post('/book-issues/{issue}/return', [LibraryController::class, 'returnBook']);
    });

    // ---------- Student & parent portal ----------
    Route::middleware('role:student,parent')->prefix('portal')->group(function () {
        Route::get('/children', [PortalController::class, 'children']);
        Route::get('/online-tests/students/{student}', [OnlineTestController::class, 'studentList']);
        Route::get('/online-tests/students/{student}/{test}', [OnlineTestController::class, 'studentShow'])->whereNumber('test');
        Route::post('/online-tests/students/{student}/{test}/start', [OnlineTestController::class, 'start'])->whereNumber('test');
        Route::post('/online-tests/students/{student}/{test}/save', [OnlineTestController::class, 'save'])->whereNumber('test')->middleware('throttle:60,1');
        Route::post('/online-tests/students/{student}/{test}/submit', [OnlineTestController::class, 'submit'])->whereNumber('test');
        Route::get('/students/{student}/attendance', [PortalController::class, 'attendance']);
        Route::get('/students/{student}/fees', [PortalController::class, 'fees']);
        Route::get('/students/{student}/invoices/{invoice}/voucher', [PortalController::class, 'voucher']);
        Route::get('/students/{student}/exams', [PortalController::class, 'exams']);
        Route::get('/students/{student}/results/{exam}', [PortalController::class, 'result']);
        Route::get('/students/{student}/timetable', [PortalController::class, 'timetable']);
        Route::get('/students/{student}/homework', [PortalController::class, 'homework']);
        Route::post('/students/{student}/homework/{homework}/submit', [HomeworkSubmissionController::class, 'submit']);
        Route::get('/students/{student}/downloads', [PortalController::class, 'downloads']);
        Route::get('/students/{student}/exam-schedule', [PortalController::class, 'examSchedule']);
        Route::get('/students/{student}/progress', [PortalController::class, 'progress']);
        Route::get('/students/{student}/remarks', [PortalController::class, 'remarks']);
        Route::post('/students/{student}/invoices/{invoice}/pay-online', [PaymentSubmissionController::class, 'submit']);
        Route::get('/students/{student}/payment-submissions', [PortalController::class, 'paymentSubmissions']);
        Route::get('/students/{student}/payments/{payment}/receipt', [PortalController::class, 'receipt']);
    });
});

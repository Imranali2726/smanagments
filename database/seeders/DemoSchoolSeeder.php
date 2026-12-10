<?php

namespace Database\Seeders;

use App\Models\AcademicSession;
use App\Models\Attendance;
use App\Models\ClassSubject;
use App\Models\Exam;
use App\Models\FeeInvoice;
use App\Models\FeeStructure;
use App\Models\FeeType;
use App\Models\Guardian;
use App\Models\Homework;
use App\Models\Mark;
use App\Models\Notice;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\Timetable;
use App\Models\User;
use App\Services\FeeService;
use App\Support\SchoolSetup;
use App\Support\Tenant;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Fills ONE school (default: sub-domain "demo") with realistic sample data, so the mobile app,
 * portal and admin panel can be shown and reviewed (e.g. by the Google Play review team).
 *
 *   php artisan db:seed --class=DemoSchoolSeeder --force
 *
 * Options (.env, optional):
 *   DEMO_SCHOOL=demo              sub-domain of the school to fill
 *   DEMO_PASSWORD=AasDemo@2026    password for the demo logins
 *
 * Safe to run again: nothing is duplicated, and no other school is touched.
 * The school admin's own login is never changed.
 */
class DemoSchoolSeeder extends Seeder
{
    /** Demo logins (password = DEMO_PASSWORD). */
    public const LOGINS = [
        'teacher' => 'teacher.demo@aasschoolmanager.com',
        'parent' => 'parent.demo@aasschoolmanager.com',
        'student' => 'student.demo@aasschoolmanager.com',
    ];

    public function run(): void
    {
        $code = env('DEMO_SCHOOL', 'demo');
        $password = env('DEMO_PASSWORD', 'AasDemo@2026');

        $school = School::where('subdomain', $code)->first();
        if (! $school) {
            throw new RuntimeException("No school with the code \"{$code}\". Create it in Super Admin first, or set DEMO_SCHOOL.");
        }
        // The demo logins must not belong to another school (emails are unique across the platform).
        foreach (self::LOGINS as $email) {
            $owner = User::withoutGlobalScopes()->where('email', $email)->value('school_id');
            if ($owner && $owner !== $school->id) {
                throw new RuntimeException("{$email} already belongs to another school (id {$owner}). Change the email in DemoSchoolSeeder::LOGINS.");
            }
        }

        Tenant::set($school);
        mt_srand(2026);

        // 1) Starter data (settings, session, grades, fee types, classes, subjects, leave types)
        SchoolSetup::defaults($school->name);
        $session = AcademicSession::current();

        // 2) Teachers. The first one has the demo teacher login.
        $staff = [
            ['Ayesha Khan', 'female', 'M.A English', 'Senior Teacher'],
            ['Muhammad Usman', 'male', 'M.Sc Mathematics', 'Teacher'],
            ['Fatima Noor', 'female', 'M.Sc Physics', 'Teacher'],
            ['Ali Raza', 'male', 'B.Ed', 'Teacher'],
            ['Sana Tariq', 'female', 'M.A Urdu', 'Teacher'],
            ['Bilal Ahmed', 'male', 'MCS', 'Computer Teacher'],
        ];
        $teachers = collect();
        foreach ($staff as $i => [$name, $gender, $qualification, $designation]) {
            $userId = null;
            if ($i === 0) {
                $userId = $this->login(self::LOGINS['teacher'], $name, 'teacher', $password, $school)->id;
            }
            $teachers->push(Teacher::updateOrCreate(['employee_no' => 'DEMO-T'.str_pad($i + 1, 3, '0', STR_PAD_LEFT)], [
                'user_id' => $userId,
                'name' => $name,
                'email' => $i === 0 ? self::LOGINS['teacher'] : null,
                'phone' => '0300'.str_pad((string) (5100000 + $i * 1111), 7, '0', STR_PAD_LEFT),
                'gender' => $gender,
                'qualification' => $qualification,
                'designation' => $designation,
                'joining_date' => now()->subYears(1 + $i % 5)->toDateString(),
                'basic_salary' => 45000 + $i * 5000,
                'status' => 'active',
            ]));
        }

        // 3) Classes 1-5: class teacher, subjects (with teachers), fees, timetable
        $classes = SchoolClass::whereIn('name', ['Class 1', 'Class 2', 'Class 3', 'Class 4', 'Class 5'])->with('sections')->orderBy('numeric_level')->get();
        $subjects = Subject::whereIn('code', ['ENG', 'URD', 'MATH', 'SCI', 'ISL', 'SST'])->get()->values();
        $tuition = FeeType::where('name', 'Tuition Fee')->first();
        $computer = FeeType::where('name', 'Computer Lab Fee')->first();
        $periods = ['08:00', '08:40', '09:20', '10:20', '11:00', '11:40'];   // break 10:00-10:20
        $days = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];

        foreach ($classes as $ci => $class) {
            $section = $class->sections->first() ?? $class->sections()->create(['name' => 'A', 'capacity' => 40]);
            // The demo teacher is class teacher of Class 1 - A.
            $section->update(['class_teacher_id' => $teachers[$ci % $teachers->count()]->id]);

            $subjectTeacher = [];
            foreach ($subjects as $si => $subject) {
                // The demo teacher teaches English in every class, so her timetable is full.
                $t = $subject->code === 'ENG' ? $teachers[0] : $teachers[1 + ($ci + $si) % ($teachers->count() - 1)];
                ClassSubject::updateOrCreate(['school_class_id' => $class->id, 'subject_id' => $subject->id], ['teacher_id' => $t->id]);
                $subjectTeacher[$subject->id] = $t->id;
            }

            foreach ([[$tuition, 3000 + $ci * 500], [$computer, 500]] as [$type, $amount]) {
                if ($type) {
                    FeeStructure::firstOrCreate(
                        ['school_class_id' => $class->id, 'fee_type_id' => $type->id, 'academic_session_id' => $session?->id],
                        ['amount' => $amount]
                    );
                }
            }

            foreach ($days as $d => $day) {
                $count = $day === 'saturday' ? 4 : 6;
                for ($p = 0; $p < $count; $p++) {
                    $subject = $subjects[($p + $d + $ci) % $subjects->count()];
                    $start = $periods[$p];
                    Timetable::updateOrCreate(
                        ['section_id' => $section->id, 'day' => $day, 'start_time' => $start.':00'],
                        [
                            'subject_id' => $subject->id,
                            'teacher_id' => $subjectTeacher[$subject->id],
                            'end_time' => date('H:i:s', strtotime($start) + 40 * 60),
                            'room' => (string) (101 + $ci),
                        ]
                    );
                }
            }
        }

        // 4) Parents & students: 8 per class
        $boys = ['Ahmed', 'Hamza', 'Abdullah', 'Hassan', 'Saad', 'Rayyan', 'Umar', 'Zain'];
        $girls = ['Zainab', 'Maryam', 'Aiman', 'Hoorain', 'Eman', 'Anaya', 'Fatima', 'Hania'];
        $last = ['Khan', 'Malik', 'Butt', 'Chaudhry', 'Qureshi', 'Sheikh', 'Siddiqui', 'Mirza'];
        $fathers = ['Tariq', 'Naveed', 'Shahid', 'Kashif', 'Asif', 'Rashid', 'Zahid', 'Javed'];
        $n = 0;
        foreach ($classes as $class) {
            $section = $class->sections()->first();
            for ($k = 1; $k <= 8; $k++) {
                $n++;
                $lastName = $last[$n % count($last)];
                $guardian = Guardian::firstOrCreate(['cnic' => '35201-'.str_pad((string) (7000000 + $n), 7, '0', STR_PAD_LEFT).'-3'], [
                    'name' => $fathers[$n % count($fathers)].' '.$lastName,
                    'relation' => 'Father',
                    'phone' => '0322'.str_pad((string) (3000000 + $n * 41), 7, '0', STR_PAD_LEFT),
                    'occupation' => ['Businessman', 'Engineer', 'Doctor', 'Teacher', 'Banker'][$n % 5],
                    'address' => 'House '.$n.', Street '.(($n % 9) + 1).', Lahore',
                ]);
                $girl = $k % 2 === 0;
                Student::firstOrCreate(['admission_no' => 'DEMO-'.str_pad((string) $n, 4, '0', STR_PAD_LEFT)], [
                    'roll_no' => (string) $k,
                    'first_name' => $girl ? $girls[($n + $k) % 8] : $boys[($n + $k) % 8],
                    'last_name' => $lastName,
                    'gender' => $girl ? 'female' : 'male',
                    'date_of_birth' => now()->subYears(6 + $class->numeric_level - 3)->subDays(mt_rand(0, 300))->toDateString(),
                    'admission_date' => now()->subMonths(mt_rand(3, 30))->toDateString(),
                    'school_class_id' => $class->id,
                    'section_id' => $section->id,
                    'academic_session_id' => $session?->id,
                    'guardian_id' => $guardian->id,
                    'status' => 'active',
                ]);
            }
        }

        // 5) Demo parent: father of two children (Class 1 and Class 3), so the child switcher can be seen.
        $kid1 = Student::where('admission_no', 'DEMO-0001')->first();
        $kid2 = Student::where('admission_no', 'DEMO-0017')->first();
        $parentGuardian = $kid1->guardian;
        $parentGuardian->update(['email' => self::LOGINS['parent']]);
        $kid1->update(['first_name' => 'Abdullah', 'gender' => 'male']);
        $kid2->update(['guardian_id' => $parentGuardian->id, 'first_name' => 'Maryam', 'last_name' => $kid1->last_name, 'gender' => 'female']);
        $parentUser = $this->login(self::LOGINS['parent'], $parentGuardian->name, 'parent', $password, $school);
        $parentGuardian->update(['user_id' => $parentUser->id]);

        // Demo student login: the Class 1 child
        $studentUser = $this->login(self::LOGINS['student'], trim($kid1->first_name.' '.$kid1->last_name), 'student', $password, $school);
        $kid1->update(['user_id' => $studentUser->id]);

        // 6) Attendance for the last 20 school days (Mon-Sat, today left for the teacher to mark)
        $students = Student::active()->get();
        $date = today()->subDay();
        $marked = 0;
        while ($marked < 20) {
            if (! $date->isSunday()) {
                foreach ($students as $s) {
                    $r = mt_rand(1, 100);
                    Attendance::firstOrCreate(['student_id' => $s->id, 'section_id' => $s->section_id, 'date' => $date->toDateString()], [
                        'status' => $r <= 86 ? 'present' : ($r <= 92 ? 'absent' : ($r <= 97 ? 'late' : 'leave')),
                    ]);
                }
                $marked++;
            }
            $date = $date->copy()->subDay();
        }

        // 7) A published exam with marks for every student
        $exam = Exam::firstOrCreate(['name' => 'First Term Examination', 'academic_session_id' => $session?->id], [
            'start_date' => now()->subMonths(2)->toDateString(),
            'end_date' => now()->subMonths(2)->addDays(7)->toDateString(),
            'is_published' => true,
        ]);
        foreach ($students as $s) {
            foreach ($subjects as $subject) {
                Mark::firstOrCreate(['exam_id' => $exam->id, 'student_id' => $s->id, 'subject_id' => $subject->id], [
                    'total_marks' => 100,
                    'obtained_marks' => mt_rand(45, 98),
                ]);
            }
        }

        // 8) Fees: last month fully paid, this month about half paid (the demo parent has one paid, one due)
        $fees = app(FeeService::class);
        foreach ([now()->subMonth()->format('Y-m'), now()->format('Y-m')] as $i => $month) {
            $fees->generate(['month' => $month]);
            $invoices = FeeInvoice::where('month', $month)->orderBy('id')->get();
            foreach ($invoices as $j => $invoice) {
                // Demo parent: the first child still owes this month's fee, the second child has paid.
                $pay = $i === 0 || $invoice->student_id === $kid2->id || ($j % 2 === 0 && $invoice->student_id !== $kid1->id);
                if ($pay && (float) $invoice->paid < (float) $invoice->total) {
                    $invoice->payments()->create([
                        'amount' => (float) $invoice->total - (float) $invoice->paid,
                        'method' => ['cash', 'bank', 'jazzcash'][$j % 3],
                        'paid_on' => $i === 0 ? now()->subMonth()->day(8)->toDateString() : today()->toDateString(),
                    ]);
                    $invoice->recalculate();
                }
            }
        }

        // 9) Homework for each class (recent and upcoming)
        $hw = [
            ['ENG', 'Write a paragraph on "My School"', 'Write 10 to 12 lines in your notebook. Use neat handwriting.'],
            ['MATH', 'Exercise 4.2: questions 1 to 10', 'Solve in the class work copy and show all working.'],
            ['SCI', 'Draw and label a plant', 'Draw a plant and label the root, stem, leaf and flower.'],
            ['URD', 'Learn the poem by heart', 'Learn the first two stanzas for recitation on Monday.'],
        ];
        foreach ($classes as $class) {
            $section = $class->sections()->first();
            foreach ($hw as $h => [$codeName, $title, $desc]) {
                $subject = $subjects->firstWhere('code', $codeName);
                $teacherId = ClassSubject::where('school_class_id', $class->id)->where('subject_id', $subject->id)->value('teacher_id');
                Homework::firstOrCreate(['section_id' => $section->id, 'subject_id' => $subject->id, 'title' => $title], [
                    'teacher_id' => $teacherId,
                    'description' => $desc,
                    'assigned_date' => today()->subDays(6 - $h * 2)->toDateString(),
                    'due_date' => today()->addDays($h - 1)->toDateString(),
                ]);
            }
        }

        // 10) Notices
        $notices = [
            ['Parent-Teacher Meeting', 'The parent-teacher meeting for all classes will be held on Saturday from 9:00 am to 12:00 pm. Please bring your child\'s diary.', 'parents', 2],
            ['Winter Vacation', 'The school will remain closed for winter vacation from 22 December to 2 January. Classes resume on 3 January.', 'all', 5],
            ['Sports Week', 'Sports week starts next Monday. Students should come in sports uniform. Races, cricket and badminton will be held.', 'all', 9],
            ['Staff Meeting', 'All teachers please attend a short meeting in the staff room on Friday after school.', 'teachers', 1],
        ];
        foreach ($notices as [$title, $body, $audience, $ago]) {
            Notice::firstOrCreate(['title' => $title], [
                'body' => $body,
                'audience' => $audience,
                'publish_date' => today()->subDays($ago)->toDateString(),
                'is_published' => true,
            ]);
        }

        $this->command?->info("Demo school \"{$school->name}\" ({$code}) is ready.");
        $this->command?->table(['Role', 'Email', 'Password'], [
            ['Teacher', self::LOGINS['teacher'], $password],
            ['Parent (2 children)', self::LOGINS['parent'], $password],
            ['Student', self::LOGINS['student'], $password],
        ]);
        $this->command?->line("School code in the app: {$code}");
    }

    /** Create or refresh a demo login (no 2-step verification, active). */
    protected function login(string $email, string $name, string $role, string $password, School $school): User
    {
        $user = User::withoutGlobalScopes()->firstOrNew(['email' => $email]);
        $user->forceFill([
            'school_id' => $school->id,
            'name' => $name,
            'role' => $role,
            'password' => $password,
            'is_active' => true,
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();

        return $user;
    }
}

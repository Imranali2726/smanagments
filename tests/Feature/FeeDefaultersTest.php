<?php

namespace Tests\Feature;

use App\Models\FeeInvoice;
use App\Models\Guardian;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\SmsLog;
use App\Models\Student;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FeeDefaultersTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    protected function setUp(): void
    {
        parent::setUp();
        $this->addMysqlFunctions();

        $this->school = School::create(['name' => 'School A', 'subdomain' => 'school-a']);
        $other = School::create(['name' => 'School B', 'subdomain' => 'school-b']);

        // School A: one student owes 5,500 + 3,000 (partly paid), one has paid in full.
        $ali = $this->student($this->school, 'A-1', '03001234567');
        $this->invoice($ali, '2026-11', 5500, 0, 'unpaid');
        $this->invoice($ali, '2026-12', 5500, 2500, 'partial');
        $this->invoice($this->student($this->school, 'A-2', '03001234568'), '2026-12', 5500, 5500, 'paid');

        // School B must never appear in school A's list.
        $this->invoice($this->student($other, 'B-1', '03001234569'), '2026-12', 9000, 0, 'unpaid');

        Tenant::set(null);
        $admin = User::create([
            'name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'not-a-real-password',
            'role' => 'admin', 'is_active' => true, 'school_id' => $this->school->id,
        ]);
        $this->withToken($admin->createToken('test')->plainTextToken);
    }

    protected function tearDown(): void
    {
        Tenant::set(null);
        parent::tearDown();
    }

    public function test_defaulters_show_the_real_balance_of_their_own_school_only(): void
    {
        $this->getJson('/api/fees/defaulters')
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('data.0.student.admission_no', 'A-1')
            ->assertJsonPath('data.0.invoices', 2)
            ->assertJsonPath('data.0.balance', fn ($v) => (float) $v === 8500.0)
            ->assertJsonPath('total_due', fn ($v) => (float) $v === 8500.0);
    }

    public function test_min_balance_filter_uses_the_real_balance(): void
    {
        $this->getJson('/api/fees/defaulters?min_balance=8500')->assertOk()->assertJsonPath('count', 1);
        $this->getJson('/api/fees/defaulters?min_balance=8501')->assertOk()->assertJsonPath('count', 0);
    }

    public function test_reminder_message_contains_the_real_balance(): void
    {
        $this->postJson('/api/fees/send-reminders', ['channel' => 'sms'])->assertOk();

        $messages = SmsLog::withoutGlobalScopes()->pluck('message');
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('8,500', $messages[0]);
    }

    private function student(School $school, string $admissionNo, string $phone): Student
    {
        Tenant::set($school);
        $class = SchoolClass::firstOrCreate(['name' => 'Class 1 '.$school->id]);
        $section = Section::firstOrCreate(['school_class_id' => $class->id, 'name' => 'A']);
        $guardian = Guardian::create(['name' => 'Guardian '.$admissionNo, 'phone' => $phone]);

        return Student::create([
            'admission_no' => $admissionNo, 'first_name' => 'Student', 'last_name' => $admissionNo, 'gender' => 'male',
            'school_class_id' => $class->id, 'section_id' => $section->id, 'guardian_id' => $guardian->id,
            'admission_date' => '2026-04-01', 'status' => 'active',
        ]);
    }

    private function invoice(Student $student, string $month, float $total, float $paid, string $status): void
    {
        FeeInvoice::create([
            'student_id' => $student->id, 'month' => $month, 'issue_date' => $month.'-01', 'due_date' => $month.'-10',
            'subtotal' => $total, 'total' => $total, 'paid' => $paid, 'status' => $status,
        ]);
    }
}

<?php

namespace Tests\Feature;

use App\Models\Guardian;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SelfProfileTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    protected function setUp(): void
    {
        parent::setUp();
        $this->school = School::create(['name' => 'School A', 'subdomain' => 'school-a']);
        Tenant::set($this->school);
    }

    protected function tearDown(): void
    {
        Tenant::set(null);
        parent::tearDown();
    }

    public function test_student_sees_the_complete_profile_and_changes_only_own_contact_details(): void
    {
        $student = $this->student();
        $this->signIn($student->user);

        $fields = $this->fields();
        $this->assertSame('ADM-1', $fields['admission_no']['value']);
        $this->assertSame('Class 1', $fields['school_class_id']['value']);
        $this->assertSame('Guardian', $fields['guardian_id']['value']);
        $this->assertEqualsCanonicalizing(['phone', 'email', 'address', 'blood_group'], $this->editable($fields));
        $this->assertArrayNotHasKey('notes', $fields);
        $this->assertArrayNotHasKey('monthly_discount', $fields);

        $this->putJson('/api/profile', ['phone' => '03001112223', 'address' => 'New street', 'blood_group' => 'O+'])->assertOk();

        $student->refresh();
        $this->assertSame(['03001112223', 'New street', 'O+'], [$student->phone, $student->address, $student->blood_group]);
        $this->assertSame('03001112223', $student->user->fresh()->phone);
    }

    public function test_every_view_only_field_is_refused_for_every_role(): void
    {
        foreach ([$this->student()->user, $this->teacher()->user, $this->guardian()->user] as $user) {
            $this->signIn($user);
            $before = $this->fields();
            foreach ($before as $key => $field) {
                if (! $field['editable']) {
                    $this->putJson('/api/profile', [$key => 'hacked', 'address' => 'must not be saved'])
                        ->assertStatus(422)->assertJsonValidationErrors($key);
                }
            }
            $this->assertSame($before, $this->fields());
        }
    }

    public function test_columns_that_are_not_in_the_profile_are_ignored(): void
    {
        $teacher = $this->teacher();
        $this->signIn($teacher->user);

        $this->putJson('/api/profile', ['phone' => '03001112223', 'basic_salary' => 999999, 'school_id' => 99, 'role' => 'admin', 'user_id' => 99])->assertOk();

        $teacher->refresh();
        $this->assertSame('50000.00', $teacher->basic_salary);
        $this->assertSame($this->school->id, (int) $teacher->school_id);
        $this->assertSame('teacher', $teacher->user->fresh()->role);
        $this->assertSame('03001112223', $teacher->phone);
    }

    public function test_parent_changes_own_details_but_cannot_empty_the_phone(): void
    {
        $guardian = $this->guardian();
        $this->signIn($guardian->user);

        $this->assertEqualsCanonicalizing(['phone', 'alternate_phone', 'email', 'address', 'occupation'], $this->editable($this->fields()));
        $this->putJson('/api/profile', ['phone' => ''])->assertStatus(422)->assertJsonValidationErrors('phone');
        $this->putJson('/api/profile', ['phone' => 'abc'])->assertStatus(422)->assertJsonValidationErrors('phone');
        $this->putJson('/api/profile', ['occupation' => 'Engineer', 'alternate_phone' => ''])->assertOk();

        $guardian->refresh();
        $this->assertSame(['Engineer', null, '03001234567'], [$guardian->occupation, $guardian->alternate_phone, $guardian->phone]);
    }

    public function test_a_user_never_reaches_a_record_of_another_school(): void
    {
        $user = $this->user('teacher', 'moved@example.test');
        $other = School::create(['name' => 'School B', 'subdomain' => 'school-b']);
        Tenant::set($other);
        $foreign = Teacher::create(['user_id' => $user->id, 'employee_no' => 'B-1', 'name' => 'Foreign', 'phone' => '03009999999']);

        $this->signIn($user);
        $this->assertArrayNotHasKey('employee_no', $this->fields());
        $this->putJson('/api/profile', ['phone' => '03001112223'])->assertOk();

        $this->assertSame('03009999999', Teacher::withoutGlobalScopes()->find($foreign->id)->phone);
    }

    public function test_only_the_school_admin_can_change_the_own_name(): void
    {
        $teacher = $this->teacher();
        $this->signIn($teacher->user);
        // The web portal sends the unchanged name with the photo and phone: that must keep working.
        $this->postJson('/api/profile', ['name' => 'Teacher', 'phone' => '03001112223'])->assertOk();
        $this->postJson('/api/profile', ['name' => 'Someone Else'])->assertStatus(422)->assertJsonValidationErrors('name');

        $admin = $this->user('admin', 'admin@example.test');
        $this->signIn($admin);
        $this->putJson('/api/profile', ['name' => 'New Admin'])->assertOk()->assertJsonPath('data.name', 'New Admin');
        $this->assertSame('New Admin', $admin->fresh()->name);
    }

    public function test_uploaded_photo_is_shown_and_the_school_record_photo_is_kept(): void
    {
        Storage::fake('public');
        $teacher = $this->teacher();
        $teacher->update(['photo' => 'teachers/office.jpg']);
        $this->signIn($teacher->user);
        $this->getJson('/api/profile')->assertJsonPath('data.photo', 'teachers/office.jpg');

        // 1x1 PNG, so the test does not need the GD extension.
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        $this->post('/api/profile', ['avatar' => UploadedFile::fake()->createWithContent('me.png', $png)], ['Accept' => 'application/json'])->assertOk();

        $photo = $this->getJson('/api/profile')->json('data.photo');
        $this->assertStringStartsWith('avatars/', $photo);
        Storage::disk('public')->assertExists($photo);
        $this->assertSame('teachers/office.jpg', $teacher->fresh()->photo);
    }

    public function test_sign_in_is_required(): void
    {
        $this->getJson('/api/profile')->assertUnauthorized();
        $this->putJson('/api/profile', ['phone' => '03001112223'])->assertUnauthorized();
    }

    private function signIn(User $user): void
    {
        $this->app['auth']->forgetGuards();
        $this->withToken($user->createToken('test')->plainTextToken);
    }

    /** Fields of GET /profile by key. */
    private function fields(): array
    {
        return collect($this->getJson('/api/profile')->assertOk()->json('data.sections'))->flatMap(fn ($s) => $s['fields'])->keyBy('key')->all();
    }

    private function editable(array $fields): array
    {
        return array_keys(array_filter($fields, fn ($f) => $f['editable']));
    }

    private function user(string $role, string $email, string $name = 'User'): User
    {
        Tenant::set($this->school);

        return User::create(['name' => $name, 'email' => $email, 'password' => 'not-a-real-password', 'role' => $role, 'is_active' => true, 'school_id' => $this->school->id]);
    }

    private function teacher(): Teacher
    {
        $user = $this->user('teacher', 'teacher@example.test', 'Teacher');

        return Teacher::create(['user_id' => $user->id, 'employee_no' => 'EMP-1', 'name' => 'Teacher', 'basic_salary' => 50000, 'joining_date' => '2026-01-01']);
    }

    private function guardian(): Guardian
    {
        $user = $this->user('parent', 'parent@example.test', 'Guardian');

        return Guardian::create(['user_id' => $user->id, 'name' => 'Guardian', 'phone' => '03001234567', 'cnic' => '35202-1234567-1']);
    }

    private function student(): Student
    {
        $user = $this->user('student', 'student@example.test', 'Ali Khan');
        $class = SchoolClass::create(['name' => 'Class 1']);
        $section = Section::create(['school_class_id' => $class->id, 'name' => 'A']);

        return Student::create([
            'user_id' => $user->id, 'admission_no' => 'ADM-1', 'first_name' => 'Ali', 'last_name' => 'Khan', 'gender' => 'male', 'notes' => 'Internal',
            'school_class_id' => $class->id, 'section_id' => $section->id, 'status' => 'active',
            'guardian_id' => Guardian::create(['name' => 'Guardian', 'phone' => '03007654321'])->id,
        ]);
    }
}

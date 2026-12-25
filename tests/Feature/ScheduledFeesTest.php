<?php

namespace Tests\Feature;

use App\Models\FeeInvoice;
use App\Models\FeeStructure;
use App\Models\FeeType;
use App\Models\Guardian;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Setting;
use App\Models\Student;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/** The scheduled fee commands run without a logged-in school and must keep every school's data apart. */
class ScheduledFeesTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Tenant::set(null);
        parent::tearDown();
    }

    public function test_monthly_invoices_belong_to_their_own_school_and_are_not_repeated(): void
    {
        $a = $this->school('a', 5000);
        $b = $this->school('b', 7000);
        $this->school('suspended', 9000, ['status' => 'suspended']);
        $this->school('expired', 9000, ['expires_at' => today()->subDay()->toDateString()]);

        Artisan::call('fees:generate', ['month' => '2027-01']);
        Artisan::call('fees:generate', ['month' => '2027-01']);

        $rows = FeeInvoice::withoutGlobalScopes()->orderBy('school_id')->get();
        $this->assertSame([[$a->id, 5000.0], [$b->id, 7000.0]], $rows->map(fn ($i) => [$i->school_id, $i->total])->all());
        $this->assertNull(Tenant::id());
    }

    public function test_late_fine_is_the_one_set_by_the_same_school(): void
    {
        $a = $this->school('a', 5000, [], '100');
        $b = $this->school('b', 7000, [], '250');
        $c = $this->school('c', 7000, [], '0');
        $this->travelTo('2027-01-05');
        Artisan::call('fees:generate');
        $this->travelTo('2027-01-20');

        Artisan::call('fees:apply-late-fines');

        $this->assertSame([$a->id => 100.0, $b->id => 250.0, $c->id => 0.0], FeeInvoice::withoutGlobalScopes()->orderBy('school_id')->pluck('fine', 'school_id')->all());
    }

    private function school(string $name, float $fee, array $extra = [], string $lateFee = '0'): School
    {
        $school = School::create(['name' => "School $name", 'subdomain' => $name] + $extra);
        Tenant::run($school, function () use ($fee, $lateFee) {
            Setting::put('late_fee_amount', $lateFee);
            $class = SchoolClass::create(['name' => 'Class 1']);
            $section = Section::create(['school_class_id' => $class->id, 'name' => 'A']);
            $type = FeeType::create(['name' => 'Tuition', 'frequency' => 'monthly']);
            FeeStructure::create(['school_class_id' => $class->id, 'fee_type_id' => $type->id, 'amount' => $fee]);
            Student::create(['admission_no' => '1', 'first_name' => 'Ali', 'last_name' => 'Khan', 'gender' => 'male', 'school_class_id' => $class->id, 'section_id' => $section->id,
                'guardian_id' => Guardian::create(['name' => 'Parent', 'phone' => '03001234567'])->id, 'admission_date' => '2026-04-01', 'status' => 'active']);
        });

        return $school;
    }
}

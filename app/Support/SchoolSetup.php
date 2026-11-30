<?php

namespace App\Support;

use App\Models\AcademicSession;
use App\Models\FeeType;
use App\Models\Grade;
use App\Models\LeaveType;
use App\Models\PaymentMethod;
use App\Models\SchoolClass;
use App\Models\Setting;
use App\Models\Subject;

/** Starter data for a new school. Call with Tenant::set($school) active. */
class SchoolSetup
{
    public static function defaults(string $schoolName, array $settings = []): void
    {
        foreach (Setting::DEFAULTS as $key => $value) {
            Setting::firstOrCreate(['key' => $key], ['value' => $value]);
        }
        Setting::put('school_name', $schoolName);
        foreach ($settings as $key => $value) {
            if ($value !== null && array_key_exists($key, Setting::DEFAULTS)) {
                Setting::put($key, $value);
            }
        }

        $year = (int) now()->format('Y');
        $startYear = now()->month >= 4 ? $year : $year - 1;   // Pakistani schools usually start in April
        AcademicSession::firstOrCreate(['name' => $startYear.'-'.($startYear + 1)], [
            'start_date' => "{$startYear}-04-01",
            'end_date' => ($startYear + 1).'-03-31',
            'is_current' => true,
        ]);

        foreach ([['A+', 90, 100, 4.0, 'Outstanding'], ['A', 80, 89.99, 4.0, 'Excellent'], ['B', 70, 79.99, 3.0, 'Very Good'],
            ['C', 60, 69.99, 2.5, 'Good'], ['D', 50, 59.99, 2.0, 'Satisfactory'], ['E', 33, 49.99, 1.0, 'Needs Improvement'], ['F', 0, 32.99, 0.0, 'Fail']]
            as [$name, $min, $max, $gp, $remarks]) {
            Grade::firstOrCreate(['name' => $name], ['min_percentage' => $min, 'max_percentage' => $max, 'grade_point' => $gp, 'remarks' => $remarks]);
        }

        $academy = (bool) Tenant::school()?->isAcademy();

        if ($academy) {
            // Academy: course fees are set on each course; these are for extra charges.
            foreach ([['Course Fee', 'monthly'], ['Registration Fee', 'one_time'], ['Test / Exam Fee', 'one_time'], ['Notes & Material', 'one_time']] as [$name, $frequency]) {
                FeeType::firstOrCreate(['name' => $name], ['frequency' => $frequency]);
            }
            // Two example courses (rename or delete them)
            foreach ([['Matric Tuition (9th & 10th)', 1, 'Evening Batch', 'Mon–Sat 4:00–6:00 PM', 3000], ['Spoken English', 2, 'Morning Batch', 'Mon–Fri 10:00–11:00 AM', 2500]] as [$name, $level, $batch, $timing, $fee]) {
                $class = SchoolClass::firstOrCreate(['name' => $name], ['numeric_level' => $level, 'course_fee' => $fee, 'fee_frequency' => 'monthly', 'duration' => '3 months']);
                $class->sections()->firstOrCreate(['name' => $batch], ['capacity' => 30, 'timing' => $timing]);
            }
        } else {
            foreach ([['Tuition Fee', 'monthly'], ['Admission Fee', 'one_time'], ['Annual Charges', 'yearly'], ['Exam Fee', 'yearly'], ['Computer Lab Fee', 'monthly']] as [$name, $frequency]) {
                FeeType::firstOrCreate(['name' => $name], ['frequency' => $frequency]);
            }

            foreach (['Play Group', 'Nursery', 'Prep', 'Class 1', 'Class 2', 'Class 3', 'Class 4', 'Class 5', 'Class 6', 'Class 7', 'Class 8', 'Class 9', 'Class 10'] as $level => $name) {
                $class = SchoolClass::firstOrCreate(['name' => $name], ['numeric_level' => $level]);
                $class->sections()->firstOrCreate(['name' => 'A'], ['capacity' => 40]);
            }
        }

        foreach ([['Casual Leave', 10, 'staff'], ['Sick Leave', 8, 'both'], ['Annual Leave', 14, 'staff'], ['Other', 0, 'both']] as [$name, $days, $for]) {
            LeaveType::firstOrCreate(['name' => $name], ['days_allowed' => $days, 'applies_to' => $for]);
        }

        PaymentMethod::firstOrCreate(['name' => 'Bank Transfer'], [
            'account_title' => ($academy ? 'Academy' : 'School').' Account (edit me)',
            'account_number' => 'PK00XXXX0000000000000000',
            'instructions' => 'Transfer the fee, then submit the transaction ID and a screenshot from the parent portal.',
        ]);
        PaymentMethod::firstOrCreate(['name' => 'JazzCash'], ['account_title' => 'School (edit me)', 'account_number' => '03XXXXXXXXX']);
        PaymentMethod::firstOrCreate(['name' => 'EasyPaisa'], ['account_title' => 'School (edit me)', 'account_number' => '03XXXXXXXXX']);

        foreach ([['English', 'ENG'], ['Urdu', 'URD'], ['Mathematics', 'MATH'], ['General Science', 'SCI'], ['Islamiat', 'ISL'], ['Social Studies', 'SST'],
            ['Computer Science', 'CS'], ['Physics', 'PHY'], ['Chemistry', 'CHEM'], ['Biology', 'BIO'], ['Pakistan Studies', 'PST'], ...($academy ? [['Quran', 'QRN'], ['Spoken English', 'SPK']] : [])] as [$name, $code]) {
            Subject::firstOrCreate(['code' => $code], ['name' => $name]);
        }
    }
}

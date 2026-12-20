<?php

namespace Database\Seeders;

use App\Models\School;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Staff logins of the demo school (principal, accountant, receptionist, librarian),
 * as listed on the "Demo Login Credentials" sheet. Each one signs in at /admin and
 * sees only the part of the panel that belongs to that role.
 *
 *   php artisan db:seed --class=DemoStaffSeeder --force
 *
 * Options (.env, optional): DEMO_SCHOOL=demo, DEMO_STAFF_PASSWORD=demo123
 * Safe to run again. Only the demo school is touched; no other login is changed.
 */
class DemoStaffSeeder extends Seeder
{
    public const STAFF = [
        ['principal', 'Mrs. Iram Shahzadi', 'principal@demo.aasschoolmanager.com'],
        ['accountant', 'Mr. Imran Aslam', 'accountant@demo.aasschoolmanager.com'],
        ['receptionist', 'Ms. Iqra Yaseen', 'receptionist@demo.aasschoolmanager.com'],
        ['librarian', 'Mr. Ali Hassan', 'librarian@demo.aasschoolmanager.com'],
    ];

    public function run(): void
    {
        $code = env('DEMO_SCHOOL', 'demo');
        $password = env('DEMO_STAFF_PASSWORD', 'demo123');

        $school = School::where('subdomain', $code)->first();
        if (! $school) {
            throw new RuntimeException("No school with the code \"{$code}\".");
        }
        Tenant::set($school);

        foreach (self::STAFF as [$role, $name, $email]) {
            $user = User::withoutGlobalScopes()->where('email', $email)->first();
            if ($user && (int) $user->school_id !== (int) $school->id) {
                $this->command?->warn("Skipped {$email}: it belongs to another school.");
                continue;
            }
            $user ??= new User(['email' => $email, 'school_id' => $school->id]);
            $user->forceFill(['school_id' => $school->id, 'name' => $name, 'role' => $role, 'is_active' => true, 'password' => $password])->save();
            $this->command?->info(str_pad(ucfirst($role), 13)." {$email}");
        }

        Tenant::set(null);
    }
}

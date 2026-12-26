<?php

use App\Models\School;
use App\Services\FeeService;
use App\Services\ParentNotifier;
use App\Support\Tenant;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

// The scheduler has no school of its own, so every command works through the active schools one by one.
// Without this, records are saved with no school and one school's settings are used for all.
$eachSchool = function (callable $work): void {
    foreach (School::where('status', 'active')->orderBy('id')->get() as $school) {
        if ($school->isExpired()) {
            continue;
        }
        try {
            Tenant::run($school, fn () => $work($school));
        } catch (Throwable $e) {
            report($e);   // one school's problem must not stop the others
        }
    }
};

Artisan::command('fees:apply-late-fines', function () use ($eachSchool) {
    $eachSchool(function (School $school) {
        $count = app(FeeService::class)->applyLateFines();
        $this->info("{$school->name}: late fine applied to {$count} overdue invoice(s).");
    });
})->purpose('Add each school\'s late fee to its overdue unpaid invoices');

Artisan::command('fees:generate {month?}', function (?string $month = null) use ($eachSchool) {
    $eachSchool(function (School $school) use ($month) {
        $result = app(FeeService::class)->generate(['month' => $month ?? now()->format('Y-m')]);
        $this->info("{$school->name}: {$result['created']} invoice(s) created, {$result['skipped']} skipped.");
    });
})->purpose('Generate monthly fee invoices for all active students of every school');

// Run with: php artisan schedule:work   (or a cron calling schedule:run every minute)
Schedule::command('fees:generate')->monthlyOn(1, '06:00');
Schedule::command('fees:apply-late-fines')->dailyAt('01:00');

// Automatic messages of the day, school by school: notices dated today and overdue fee reminders.
Artisan::command('messages:daily', function () use ($eachSchool) {
    $eachSchool(function (School $school) {
        if ($school->moduleEnabled('sms')) {
            app(ParentNotifier::class)->daily();
        }
    });
})->purpose('Send notices dated today and overdue fee reminders for every school');
Schedule::command('messages:daily')->dailyAt('10:00');

// WhatsApp fees of last month (common number). Daily, so a missed run is made up; an existing bill is never changed.
Artisan::command('whatsapp:bills', function () {
    $month = now()->startOfMonth()->subMonth()->format('Y-m');
    $this->info(\App\Services\WhatsappBilling::close($month)." WhatsApp bill(s) made for {$month}.");
})->purpose('Write the WhatsApp bills of the month that ended');
Schedule::command('whatsapp:bills')->dailyAt('02:00');

// Shared hosting has no permanent worker: every minute, send what is waiting in the queue and stop.
Schedule::command('queue:work --stop-when-empty --max-time=50 --sleep=1')->everyMinute()->withoutOverlapping(10)
    ->when(fn () => ! in_array(config('queue.default'), ['sync', 'null'], true));

// Lost phone and no recovery codes (e.g. the super admin): turn two-factor login off from the server.
Artisan::command('user:reset-2fa {email}', function (string $email) {
    $user = \App\Models\User::withoutGlobalScopes()->where('email', $email)->first();
    if (! $user) {
        $this->error("No user with email {$email}.");

        return 1;
    }
    $user->clearTwoFactor();
    $this->info("Two-factor login turned off for {$user->name} ({$user->email}).");
})->purpose('Turn off two-factor login for a user who lost their authenticator app');

<?php

namespace App\Jobs;

use App\Models\School;
use App\Services\PlatformServices;
use App\Services\SmsService;
use App\Support\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Delivers one stored message (sms_logs row). It carries only ids: the school's credentials
 * are read when it runs and never written into the jobs table.
 */
class DeliverMessage implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public int $timeout = 60;

    public function __construct(public int $logId, public ?int $schoolId)
    {
    }

    /** Seconds before the next try, by attempt. */
    private const WAIT = [1 => 30, 2 => 120, 3 => 600];

    public function handle(SmsService $sms): void
    {
        PlatformServices::flush();   // a long-running worker must see new settings
        $canRetry = $this->job && $this->job->getConnectionName() !== 'sync' && $this->attempts() < $this->tries;

        $again = $this->inSchool(fn () => $sms->process($this->logId, $canRetry, $this->attempts() > 1));
        if ($again) {
            $this->release(self::WAIT[$this->attempts()] ?? 600);
        }
    }

    public function failed(?Throwable $e): void
    {
        $this->inSchool(fn () => app(SmsService::class)->giveUp($this->logId, 'Sending stopped: '.($e?->getMessage() ?? 'unknown error')));
    }

    private function inSchool(callable $work): mixed
    {
        $school = $this->schoolId === Tenant::id() ? Tenant::school() : School::find($this->schoolId);

        return Tenant::run($school, $work);
    }
}

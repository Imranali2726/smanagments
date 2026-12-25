<?php

namespace App\Jobs;

use App\Models\School;
use App\Services\ParentNotifier;
use App\Support\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Prepares the messages of a notice, a published exam or new fee vouchers, inside the right school. */
class NotifyParents implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    public int $timeout = 80;

    /** @param string $event notice | result | voucher */
    public function __construct(public int $schoolId, public string $event, public array $ids, public ?int $sentBy = null)
    {
    }

    public function handle(ParentNotifier $notifier): void
    {
        $school = School::find($this->schoolId);
        if ($school) {
            Tenant::run($school, fn () => $notifier->{$this->event}($this->ids, $this->sentBy));
        }
    }
}

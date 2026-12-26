<?php

namespace App\Services;

use App\Models\School;
use App\Models\SmsLog;
use Illuminate\Support\Facades\DB;

/**
 * Use of the platform's common WhatsApp number, decided per school by the super admin.
 *  - wa_common false => the school cannot use the common number
 *  - wa_limit NULL   => no limit, otherwise messages per calendar month
 * A school's own WhatsApp account never comes here: the school pays its provider itself.
 */
class WhatsappQuota
{
    public const OFF = 'WhatsApp through the common number is not switched on for this school.';

    public const FULL = 'Monthly WhatsApp limit reached.';

    public static function month(): string
    {
        return now()->format('Y-m');
    }

    public static function enabled(?School $school): bool
    {
        return ! $school || (bool) $school->wa_common;
    }

    public static function balance(?School $school): array
    {
        $limit = $school?->wa_limit === null ? null : (int) $school->wa_limit;
        $used = $school && $school->wa_month === self::month() ? (int) $school->wa_used : 0;

        return [
            'enabled' => self::enabled($school),
            'limit' => $limit,
            'used' => $used,
            'remaining' => $limit === null ? null : max(0, $limit - $used),
            'unlimited' => $limit === null,
            'month' => self::month(),
        ];
    }

    /** Reserve one message atomically. Returns null, or the reason why it may not be sent. */
    public static function take(?School $school): ?string
    {
        if (! $school) {
            return null;
        }
        if (! self::enabled($school)) {
            return self::OFF;
        }
        $row = fn () => DB::table('schools')->where('id', $school->id);
        $row()->where(fn ($q) => $q->whereNull('wa_month')->orWhere('wa_month', '<>', self::month()))
            ->update(['wa_month' => self::month(), 'wa_used' => 0]);
        $ok = $row()->where('wa_common', true)
            ->where(fn ($q) => $q->whereNull('wa_limit')->orWhereColumn('wa_used', '<', 'wa_limit'))
            ->increment('wa_used');

        return $ok > 0 ? null : self::FULL;
    }

    /** Give a message back that was not sent. One reserved last month does not change this month's count. */
    public static function refund(?School $school, SmsLog $log): void
    {
        if ($school && $log->credits > 0) {
            DB::table('schools')->where('id', $school->id)->where('wa_month', $log->created_at->format('Y-m'))
                ->where('wa_used', '>', 0)->decrement('wa_used');
        }
    }

    /** Tell the school admins once a month that the limit is used up. */
    public static function notify(?School $school): void
    {
        if (! $school) {
            return;
        }
        $school->refresh();
        if (! $school->wa_common || self::balance($school)['remaining'] !== 0 || $school->wa_out_month === self::month()) {
            return;
        }
        $school->forceFill(['wa_out_month' => self::month()])->save();
        SmsQuota::message($school, 'WhatsApp limit reached',
            "Your limit of {$school->wa_limit} WhatsApp messages for this month is used up, so no more WhatsApp messages are sent until next month. "
            .'To raise the limit, '.lcfirst(PlatformServices::contactLine()).'. You can also connect your own WhatsApp account under WhatsApp & messages.');
    }
}

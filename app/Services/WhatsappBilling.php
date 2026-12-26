<?php

namespace App\Services;

use App\Models\School;
use App\Models\SmsLog;
use App\Models\WhatsappBill;
use Illuminate\Support\Carbon;

/**
 * The WhatsApp fee of schools on the common number: monthly fee + sent messages x rate, both set
 * per school by the super admin. After a month ends, every school gets one row that no longer
 * changes when the fee is changed later. Messages through a school's own account are never charged.
 */
class WhatsappBilling
{
    /** @return array<int, array{sent:int, failed:int, blocked:int, waiting:int, own_sent:int}> messages of one month per school */
    public static function counts(string $month): array
    {
        $from = Carbon::createFromFormat('!Y-m', $month);
        $out = [];
        SmsLog::withoutGlobalScopes()->where('channel', 'whatsapp')->whereNotNull('school_id')
            ->where('created_at', '>=', $from)->where('created_at', '<', $from->copy()->addMonth())
            ->selectRaw('school_id, account, status, COUNT(*) as n')->groupBy('school_id', 'account', 'status')->toBase()->get()
            ->each(function ($r) use (&$out) {
                $out[$r->school_id] ??= self::none();
                $key = match (true) {
                    $r->account === 'school' => $r->status === 'sent' ? 'own_sent' : null,
                    in_array($r->status, ['queued', 'sending'], true) => 'waiting',
                    in_array($r->status, ['sent', 'failed', 'blocked'], true) => $r->status,
                    default => null,
                };
                if ($key) {
                    $out[$r->school_id][$key] += (int) $r->n;
                }
            });

        return $out;
    }

    public static function none(): array
    {
        return ['sent' => 0, 'failed' => 0, 'blocked' => 0, 'waiting' => 0, 'own_sent' => 0];
    }

    /** Amount for a month, in whole rupees. */
    public static function amount(School $school, string $month, int $sent): float
    {
        $used = $sent > 0 || ($school->wa_common && $school->wa_since && substr((string) $school->wa_since, 0, 7) <= $month);

        return $used ? round((float) $school->wa_fee + $sent * (float) $school->wa_rate) : 0.0;
    }

    /** Write the bills of a finished month. Safe to run again: an existing bill is never changed. */
    public static function close(string $month): int
    {
        if ($month >= now()->format('Y-m')) {
            return 0;
        }
        $counts = self::counts($month);
        $end = Carbon::createFromFormat('!Y-m', $month)->addMonth();
        $made = 0;
        foreach (School::where('created_at', '<', $end)->get() as $school) {
            $sent = $counts[$school->id]['sent'] ?? 0;
            $bill = WhatsappBill::firstOrCreate(['school_id' => $school->id, 'month' => $month], [
                'sent' => $sent, 'fee' => $school->wa_fee ?? 0, 'rate' => $school->wa_rate ?? 0,
                'amount' => self::amount($school, $month, $sent),
            ]);
            $made += $bill->wasRecentlyCreated && $bill->amount > 0 ? 1 : 0;
        }

        return $made;
    }
}

<?php

namespace App\Services;

use App\Models\Message;
use App\Models\School;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Per-school SMS quota set by the super admin.
 *  - sms_limit NULL  => no limit
 *  - one SMS part (160 chars, or 70 for Urdu) or one WhatsApp message = 1 credit
 *  - when the balance runs out nothing more is sent and the school admins get a message
 */
class SmsQuota
{
    /** Warn when this share of the quota is left. */
    public const LOW_SHARE = 0.1;

    /** Credits needed for one message on one channel. */
    public static function credits(string $message, string $channel = 'sms'): int
    {
        if ($channel === 'whatsapp') {
            return 1;
        }
        $len = mb_strlen($message);
        $unicode = (bool) preg_match('/[^\x00-\x7F]/', $message);
        [$single, $multi] = $unicode ? [70, 67] : [160, 153];

        return $len <= $single ? 1 : (int) ceil($len / $multi);
    }

    public static function balance(?School $school): array
    {
        if (! $school) {
            return ['limit' => null, 'used' => 0, 'remaining' => null, 'unlimited' => true];
        }
        $limit = $school->sms_limit;

        return [
            'limit' => $limit,
            'used' => (int) $school->sms_used,
            'remaining' => $limit === null ? null : max(0, $limit - (int) $school->sms_used),
            'unlimited' => $limit === null,
        ];
    }

    /** Reserve credits atomically. False when the school does not have enough left. */
    public static function take(?School $school, int $credits): bool
    {
        if (! $school) {
            return true;
        }
        $ok = DB::table('schools')->where('id', $school->id)
            ->where(fn ($q) => $q->whereNull('sms_limit')->orWhereRaw('sms_used + ? <= sms_limit', [$credits]))
            ->increment('sms_used', $credits);

        return $ok > 0;
    }

    /** Give credits back (the gateway failed). */
    public static function refund(?School $school, int $credits): void
    {
        if ($school && $credits > 0) {
            DB::table('schools')->where('id', $school->id)->update(['sms_used' => DB::raw('GREATEST(sms_used - '.(int) $credits.', 0)')]);
        }
    }

    /** After sending: tell the school admins once when the balance is low or used up. */
    public static function notify(?School $school): void
    {
        if (! $school) {
            return;
        }
        $school->refresh();
        if ($school->sms_limit === null) {
            return;
        }
        $left = max(0, $school->sms_limit - $school->sms_used);

        if ($left === 0 && ! $school->sms_out_notified_at) {
            $school->forceFill(['sms_out_notified_at' => now()])->save();
            self::message($school, 'SMS limit reached',
                "Your SMS limit of {$school->sms_limit} messages is used up, so no more SMS / WhatsApp messages will be sent "
                .'(attendance alerts, fee reminders and messages to parents are paused). '
                .'To add more SMS, '.lcfirst(PlatformServices::contactLine()).'.', true);
        } elseif ($left > 0 && $left <= max(1, (int) floor($school->sms_limit * self::LOW_SHARE)) && ! $school->sms_low_notified_at) {
            $school->forceFill(['sms_low_notified_at' => now()])->save();
            self::message($school, 'SMS balance is low',
                "Only {$left} of your {$school->sms_limit} SMS are left. When they finish, no more SMS / WhatsApp messages will be sent. "
                .'To add more SMS, '.lcfirst(PlatformServices::contactLine()).'.');
        }
    }

    /** Super admin changes the quota. */
    public static function change(School $school, string $type, int $amount, ?string $note, ?int $by): void
    {
        DB::transaction(function () use ($school, $type, $amount, $note, $by) {
            $fields = match ($type) {
                'add' => ['sms_limit' => (int) ($school->sms_limit ?? $school->sms_used) + $amount],
                'set' => ['sms_limit' => $amount],
                'unlimited' => ['sms_limit' => null],
                'reset' => ['sms_used' => 0],
            };
            $school->forceFill($fields + ['sms_low_notified_at' => null, 'sms_out_notified_at' => null])->save();
            \App\Models\SmsCredit::create([
                'school_id' => $school->id, 'amount' => $type === 'unlimited' ? 0 : $amount, 'type' => $type,
                'note' => $note, 'added_by' => $by,
            ]);
        });
    }

    /** In-app message to every admin of the school, from the platform. */
    protected static function message(School $school, string $subject, string $body, bool $alertPlatform = false): void
    {
        // email too, when the super admin has set up SMTP
        $emails = User::withoutGlobalScopes()->where('school_id', $school->id)->where('role', 'admin')->where('is_active', true)->pluck('email')->all();
        PlatformServices::mail($emails, "{$subject} · {$school->name}", "Assalam o Alaikum,\n\n{$body}\n\nAAS School Manager");
        if ($alertPlatform && ($to = PlatformServices::get('mail')['alert_email'])) {
            PlatformServices::mail($to, "SMS used up: {$school->name}", "{$school->name} ({$school->subdomain}) has used all {$school->sms_limit} SMS. Add more from Super Admin > Schools > Edit > SMS quota.");
        }

        $from = User::withoutGlobalScopes()->where('role', User::SUPER_ADMIN)->orderBy('id')->value('id');
        if (! $from) {
            return;
        }
        $admins = User::withoutGlobalScopes()->where('school_id', $school->id)->where('role', 'admin')->where('is_active', true)->pluck('id');
        foreach ($admins as $id) {
            Message::withoutGlobalScopes()->create([
                'school_id' => $school->id, 'sender_id' => $from, 'receiver_id' => $id, 'subject' => $subject, 'body' => $body,
            ]);
        }
    }
}

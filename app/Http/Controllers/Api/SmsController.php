<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Guardian;
use App\Models\SmsLog;
use App\Models\Student;
use App\Models\Teacher;
use App\Services\SmsQuota;
use App\Services\SmsService;
use App\Services\WhatsappQuota;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SmsController extends Controller
{
    /**
     * POST /sms/send
     * { audience: all_parents|class|section|teachers|custom, school_class_id?, section_id?, numbers?[], message, channel?: sms|whatsapp|both }
     */
    public function send(Request $request, SmsService $sms): JsonResponse
    {
        $data = $request->validate([
            'audience' => 'required|in:all_parents,class,section,teachers,custom',
            'school_class_id' => 'required_if:audience,class|nullable|exists:school_classes,id',
            'section_id' => 'required_if:audience,section|nullable|exists:sections,id',
            'numbers' => 'required_if:audience,custom|nullable|array',
            'numbers.*' => 'string|max:30',
            'message' => 'required|string|max:600',
            'channel' => 'nullable|in:sms,whatsapp,both',
        ]);

        $guardianPhones = fn ($studentQuery) => Guardian::whereIn('id', $studentQuery->whereNotNull('guardian_id')->pluck('guardian_id'))->pluck('phone')->all();

        $numbers = match ($data['audience']) {
            'all_parents' => $guardianPhones(Student::active()),
            'class' => $guardianPhones(Student::active()->inClass($data['school_class_id'])),
            'section' => $guardianPhones(Student::active()->inSection($data['section_id'])),
            'teachers' => Teacher::where('status', 'active')->pluck('phone')->all(),
            'custom' => $data['numbers'],
        };

        $own = (bool) $sms->ownWhatsapp();
        $channels = $sms->channels($data['channel'] ?? \App\Models\Setting::get('notification_channel', 'sms'));
        $contact = lcfirst(\App\Services\PlatformServices::contactLine());
        $balance = SmsQuota::balance(Tenant::school());
        abort_if(in_array('sms', $channels, true) && $balance['remaining'] === 0, 422, "Your SMS limit is used up, so the message was not sent. To add more SMS, {$contact}.");
        if ($channels === ['whatsapp'] && ! $own && \App\Services\PlatformServices::whatsappLive()) {
            $wa = WhatsappQuota::balance(Tenant::school());
            abort_unless($wa['enabled'], 422, "WhatsApp is not switched on for your school, so the message was not sent. To use it, {$contact}, or connect your own account under WhatsApp & messages.");
            abort_if($wa['remaining'] === 0, 422, "Your WhatsApp limit for this month is used up, so the message was not sent. To raise it, {$contact}.");
        }

        $count = $sms->send($numbers, $data['message'], $request->user()->id, $data['channel'] ?? null);
        $live = $own || \App\Services\PlatformServices::smsLive() || $sms->commonWhatsapp();
        $msg = $live ? "Sent to {$count} number(s)." : "Saved {$count} message(s), but they were NOT delivered: the SMS service is not set up yet. ".\App\Services\PlatformServices::contactLine().'.';
        if ($sms->queued) {
            $msg = "{$sms->queued} message(s) are being sent in the background. See the log for their status.";
        }
        if ($sms->failed) {
            $msg .= " {$sms->failed} message(s) failed at the SMS gateway (see the log below). They were not charged.";
        }
        if ($sms->blocked) {
            $msg .= " {$sms->blocked} message(s) were not sent: ".implode(' ', $sms->blockedReasons);
        }

        return response()->json(['message' => $msg, 'sent' => $count, 'blocked' => $sms->blocked, 'failed' => $sms->failed, 'queued' => $sms->queued, 'balance' => SmsQuota::balance(Tenant::school()?->refresh())]);
    }

    /** GET /sms/balance */
    public function balance(SmsService $sms): JsonResponse
    {
        $own = (bool) $sms->ownWhatsapp();

        return response()->json(SmsQuota::balance(Tenant::school()?->refresh()) + [
            'gateway' => ['sms' => \App\Services\PlatformServices::smsLive(), 'whatsapp' => $own || $sms->commonWhatsapp()],
            'own_whatsapp' => $own,
            'common_whatsapp' => WhatsappQuota::balance(Tenant::school()),
            'contact' => \App\Services\PlatformServices::contactLine(),
        ]);
    }

    /** GET /sms/logs?status=&search= */
    public function logs(Request $request): JsonResponse
    {
        return response()->json(SmsLog::query()
            ->when($request->query('status'), fn ($q, $v) => $q->where('status', $v))
            ->when($request->query('channel'), fn ($q, $v) => $q->where('channel', $v))
            ->when($request->query('search'), fn ($q, $v) => $q->where(fn ($w) => $w->where('to', 'like', "%{$v}%")->orWhere('message', 'like', "%{$v}%")))
            ->latest()
            ->paginate(min((int) $request->query('per_page', 30), 200)));
    }
}

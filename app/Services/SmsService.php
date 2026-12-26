<?php

namespace App\Services;

use App\Jobs\DeliverMessage;
use App\Models\Setting;
use App\Models\SmsLog;
use App\Models\WhatsappAccount;
use App\Support\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Sends notifications by SMS and/or WhatsApp.
 *
 * Channel is chosen per call, or from settings.notification_channel (sms | whatsapp | both).
 *  - SMS:      SMS_DRIVER=log (just store) | http (generic gateway, see sendSms())
 *  - WhatsApp: the school's own account (WhatsappAccount) when connected, otherwise the platform's
 *              WHATSAPP_DRIVER=log | cloud (Meta WhatsApp Cloud API)
 * Every message is stored in sms_logs with its channel and delivery status, and sent by a queue job.
 * Urdu text is supported (sent as unicode).
 */
class SmsService
{
    /** Messages not sent in the last send() call: limit reached, or WhatsApp not switched on for the school. */
    public int $blocked = 0;

    /** Why they were blocked (each reason once). */
    public array $blockedReasons = [];

    /** Messages the gateway rejected in the last send() call. */
    public int $failed = 0;

    /** Messages waiting in the queue after the last send() call. */
    public int $queued = 0;

    /**
     * Stores a message for every number and hands each one to a queue job (see process()).
     * WhatsApp goes through the school's own account when it has connected one, without any limit here.
     * Otherwise it uses the common number, if the super admin allows that (WhatsappQuota). SMS uses SmsQuota.
     * What is not allowed or is over the limit is stored as "blocked" and not sent.
     *
     * @param  string|null  $event  absent | voucher | reminder | payment | result | notice
     * @param  string|null  $ref  the same ref is never sent twice to one number on one channel
     * @param  array|null  $meta  approved Meta template and its values
     * @return int number of recipients that got (or will get) at least one message
     */
    public function send(array|string|null $numbers, string $message, ?int $sentBy = null, ?string $channel = null,
        ?string $event = null, ?string $ref = null, ?array $meta = null): int
    {
        $channel ??= Setting::get('notification_channel', 'sms');
        $channels = $this->channels($channel);
        $numbers = array_values(array_unique(array_filter(array_map([$this, 'normalize'], (array) $numbers))));
        $school = Tenant::school();
        $own = $this->ownWhatsapp();
        $this->blocked = 0;
        $this->blockedReasons = [];
        $this->failed = 0;
        $this->queued = 0;
        $reached = 0;
        $charged = [];

        foreach ($numbers as $number) {
            $got = false;
            foreach ($channels as $ch) {
                if ($ref && SmsLog::where('ref', $ref)->where('to', $number)->where('channel', $ch)->whereIn('status', ['queued', 'sending', 'sent'])->exists()) {
                    continue;
                }
                $viaSchool = $ch === 'whatsapp' && $own;
                $common = $ch === 'whatsapp' && ! $own && PlatformServices::whatsappLive();
                $credits = $ch === 'sms' ? SmsQuota::credits($message) : ($common ? 1 : 0);
                $row = ['to' => $number, 'channel' => $ch, 'message' => $message, 'sent_by' => $sentBy, 'event' => $event, 'ref' => $ref,
                    'account' => $viaSchool ? 'school' : 'platform'];
                $refused = match (true) {
                    $common => WhatsappQuota::take($school),
                    $ch === 'sms' => SmsQuota::take($school, $credits) ? null : 'SMS limit reached.',
                    default => null,
                };
                if ($credits) {
                    $charged[$ch] = true;
                }
                if ($refused) {
                    $this->blocked++;
                    $this->blockedReasons[$refused] = $refused;
                    SmsLog::create($row + ['status' => 'blocked', 'response' => $refused]);

                    continue;
                }

                $log = SmsLog::create($row + ['status' => 'queued', 'credits' => $credits, 'meta' => $meta]);
                DeliverMessage::dispatch($log->id, $school?->id);

                // Without a background queue (QUEUE_CONNECTION=sync) the result is known already.
                $status = $log->refresh()->status;
                $got = $got || $status !== 'failed';
                $this->failed += $status === 'failed' ? 1 : 0;
                $this->queued += $status === 'queued' ? 1 : 0;
            }
            $reached += $got ? 1 : 0;
        }

        if (isset($charged['sms'])) {
            SmsQuota::notify($school);
        }
        if (isset($charged['whatsapp'])) {
            WhatsappQuota::notify($school);
        }

        return $reached;
    }

    /** The current school's own WhatsApp account, when it is switched on and complete. */
    public function ownWhatsapp(): ?WhatsappAccount
    {
        $account = WhatsappAccount::current();

        return $account?->isLive() ? $account : null;
    }

    /**
     * The day WhatsApp started for the current school (Y-m-d): switched on by the super admin, or own account
     * connected. Automatic messages about older records are not sent. Null when messages do not go by WhatsApp.
     */
    public function whatsappSince(): ?string
    {
        if (! in_array('whatsapp', $this->channels(Setting::get('notification_channel', 'sms')), true)) {
            return null;
        }
        $since = ($own = $this->ownWhatsapp()) ? $own->created_at : Tenant::school()?->wa_since;

        return $since ? Carbon::parse($since)->toDateString() : null;
    }

    /** The common number is set up and the super admin has switched it on for the current school. */
    public function commonWhatsapp(): bool
    {
        return PlatformServices::whatsappLive() && WhatsappQuota::enabled(Tenant::school());
    }

    /**
     * Queue job: deliver one stored message of the current school.
     *
     * @return bool true when the provider was not reachable and the message should be tried again
     */
    public function process(int $logId, bool $canRetry, bool $isRetry): bool
    {
        // Only one worker can take the message, and only inside its own school.
        $query = fn () => SmsLog::withoutGlobalScopes()->where('id', $logId)->where('school_id', Tenant::id());
        if (! $query()->where('status', 'queued')->update(['status' => 'sending', 'updated_at' => now()])) {
            if ($isRetry) {
                $this->giveUp($logId, 'Sending was interrupted. The message may have been delivered, so it was not sent again.');
            }

            return false;
        }
        $log = $query()->first();

        [$status, $response, $retry] = $this->attempt($log);
        if ($retry && $canRetry) {
            $log->update(['status' => 'queued', 'response' => $response]);

            return true;
        }
        $this->finish($log, $status, $response);

        return false;
    }

    /** Mark an unfinished message as failed and give its credits back. */
    public function giveUp(int $logId, string $reason): void
    {
        $log = SmsLog::withoutGlobalScopes()->where('id', $logId)->where('school_id', Tenant::id())->whereIn('status', ['queued', 'sending'])->first();
        if ($log) {
            $this->finish($log, 'failed', mb_substr($reason, 0, 1000));
        }
    }

    protected function finish(SmsLog $log, string $status, ?string $response): void
    {
        // Only messages the gateway accepted use the quota.
        if ($status !== 'sent') {
            $log->channel === 'whatsapp'
                ? WhatsappQuota::refund(Tenant::school(), $log)
                : SmsQuota::refund(Tenant::school(), (int) $log->credits);
        }
        $log->update(['status' => $status, 'response' => $response, 'credits' => $status === 'sent' ? $log->credits : 0]);
    }

    /** @return array{0: string, 1: ?string, 2: bool} status, response, may be tried again */
    protected function attempt(SmsLog $log): array
    {
        // The queue stood still (e.g. cron was off): do not surprise parents with yesterday's news.
        if ($log->event && $log->created_at->lt(now()->subDay())) {
            return ['blocked', 'Not sent: this automatic message waited for more than a day.', false];
        }
        if ($log->account === 'school') {
            // Never through another account: a disconnected school's message fails instead.
            $own = $this->ownWhatsapp();

            return $own
                ? app(WhatsappGateway::class)->viaSchool($own, $log->to, $log->message, $log->meta)
                : ['failed', 'The WhatsApp account of the school was disconnected before this message was sent.', false];
        }

        // Switched off by the super admin while the message was waiting.
        if ($log->channel === 'whatsapp' && PlatformServices::whatsappLive() && ! WhatsappQuota::enabled(Tenant::school()?->refresh())) {
            return ['blocked', WhatsappQuota::OFF, false];
        }

        return [...$this->deliver($log->channel, $log->to, $log->message), false];
    }

    /**
     * Channels that will really be used. A channel the platform has not set up falls back to
     * the other one when that one is live (e.g. school picked WhatsApp, only SMS is set up).
     */
    public function channels(string $channel): array
    {
        $sms = PlatformServices::smsLive();
        $wa = $this->ownWhatsapp() || $this->commonWhatsapp();
        $want = $channel === 'both' ? ['sms', 'whatsapp'] : [$channel];
        $live = array_values(array_filter($want, fn ($c) => $c === 'sms' ? $sms : $wa));
        if ($live) {
            return $live;
        }
        if ($sms || $wa) {
            return [$sms ? 'sms' : 'whatsapp'];
        }

        return $want;   // nothing set up: messages are only stored (status "logged")
    }

    /** Send one message on one channel through the platform's account. Returns [status, response]: sent | failed | logged. */
    public function deliver(string $channel, string $number, string $message): array
    {
        return $channel === 'whatsapp' ? $this->sendWhatsApp($number, $message) : $this->sendSms($number, $message);
    }

    /**
     * Generic HTTP SMS gateway, configured by the super admin (Services & integrations).
     * Works with most Pakistani SMS providers: URL, GET/POST and the parameter names are all set there.
     */
    protected function sendSms(string $number, string $message): array
    {
        $g = PlatformServices::get('sms');
        if ($g['driver'] !== 'http') {
            return ['logged', 'SMS gateway is not set up yet (super admin > Services)'];
        }
        if (! $g['url']) {
            return ['failed', 'SMS gateway URL is not set'];
        }

        $to = match ($g['number_format']) {
            '0' => '0'.substr($number, 2),
            '+92' => '+'.$number,
            default => $number,
        };
        $params = [];
        foreach (['api_key', 'username', 'password', 'sender'] as $k) {
            if ($g['p_'.$k] !== '' && $g[$k] !== '') {
                $params[$g['p_'.$k]] = $g[$k];
            }
        }
        $params[$g['p_to'] ?: 'to'] = $to;
        $params[$g['p_message'] ?: 'message'] = $message;
        if ($g['p_unicode'] !== '') {
            $params[$g['p_unicode']] = $this->isUnicode($message) ? 1 : 0;   // Urdu SMS
        }
        foreach (preg_split('/\r?\n/', (string) $g['extra']) as $line) {
            if (str_contains($line, '=')) {
                [$k, $v] = array_map('trim', explode('=', $line, 2));
                if ($k !== '') {
                    $params[$k] = $v;
                }
            }
        }

        try {
            $http = Http::timeout(20);
            $res = strtoupper($g['method']) === 'GET'
                ? $http->get($g['url'], $params)
                : ($g['body'] === 'json' ? $http->asJson()->post($g['url'], $params) : $http->asForm()->post($g['url'], $params));
            $body = mb_substr($res->body(), 0, 1000);
            $ok = $res->successful() && ($g['success_text'] === '' || stripos($body, $g['success_text']) !== false);

            return [$ok ? 'sent' : 'failed', $body];
        } catch (Throwable $e) {
            return ['failed', mb_substr($e->getMessage(), 0, 1000)];
        }
    }

    /** The platform's WhatsApp (super admin > Services), for schools that may use the common number. */
    protected function sendWhatsApp(string $number, string $message): array
    {
        $w = PlatformServices::get('whatsapp');
        if ($w['driver'] !== 'cloud') {
            return ['logged', 'WhatsApp is not set up yet (super admin > Services)'];
        }
        if (! $w['token'] || ! $w['phone_number_id']) {
            return ['failed', 'WhatsApp credentials are not set'];
        }

        return array_slice(app(WhatsappGateway::class)->cloud($w, $number, $message), 0, 2);
    }

    protected function isUnicode(string $text): bool
    {
        return (bool) preg_match('/[^\x00-\x7F]/', $text);
    }

    /** 03001234567 / +92 300 1234567 -> 923001234567 */
    public function normalize(?string $number): ?string
    {
        if (! $number) {
            return null;
        }
        $digits = preg_replace('/\D+/', '', $number);
        if (str_starts_with($digits, '0')) {
            $digits = '92'.substr($digits, 1);
        }

        return strlen($digits) >= 10 ? $digits : null;
    }
}

<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\SmsLog;
use App\Support\Tenant;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Sends notifications by SMS and/or WhatsApp.
 *
 * Channel is chosen per call, or from settings.notification_channel (sms | whatsapp | both).
 *  - SMS:      SMS_DRIVER=log (just store) | http (generic gateway, see sendSms())
 *  - WhatsApp: WHATSAPP_DRIVER=log | cloud (Meta WhatsApp Cloud API)
 * Every message is stored in sms_logs with its channel and delivery status.
 * Urdu text is supported (sent as unicode).
 */
class SmsService
{
    /** Messages not sent in the last send() call because the SMS limit was reached. */
    public int $blocked = 0;

    /** Messages the gateway rejected in the last send() call. */
    public int $failed = 0;

    /**
     * Sends to every number, using the school's SMS quota (see SmsQuota).
     * When the quota runs out the rest are stored as "blocked" and not sent.
     *
     * @return int number of recipients that got at least one message
     */
    public function send(array|string|null $numbers, string $message, ?int $sentBy = null, ?string $channel = null): int
    {
        $channel ??= Setting::get('notification_channel', 'sms');
        $channels = $this->channels($channel);
        $numbers = array_values(array_unique(array_filter(array_map([$this, 'normalize'], (array) $numbers))));
        $school = Tenant::school();
        $this->blocked = 0;
        $this->failed = 0;
        $reached = 0;

        foreach ($numbers as $number) {
            $got = false;
            foreach ($channels as $ch) {
                $credits = SmsQuota::credits($message, $ch);
                if (! SmsQuota::take($school, $credits)) {
                    $this->blocked++;
                    SmsLog::create(['to' => $number, 'channel' => $ch, 'message' => $message, 'status' => 'blocked',
                        'response' => 'SMS limit reached', 'sent_by' => $sentBy]);

                    continue;
                }

                [$status, $response] = $this->deliver($ch, $number, $message);

                // Only messages the gateway accepted use the quota.
                if ($status === 'sent') {
                    $got = true;
                } else {
                    SmsQuota::refund($school, $credits);
                    $got = $got || $status === 'logged';
                    $this->failed += $status === 'failed' ? 1 : 0;
                }

                SmsLog::create([
                    'to' => $number,
                    'channel' => $ch,
                    'message' => $message,
                    'status' => $status,
                    'response' => $response,
                    'sent_by' => $sentBy,
                ]);
            }
            $reached += $got ? 1 : 0;
        }

        if ($numbers) {
            SmsQuota::notify($school);
        }

        return $reached;
    }

    /**
     * Channels that will really be used. A channel the platform has not set up falls back to
     * the other one when that one is live (e.g. school picked WhatsApp, only SMS is set up).
     */
    public function channels(string $channel): array
    {
        $sms = PlatformServices::smsLive();
        $wa = PlatformServices::whatsappLive();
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

    /** Send one message on one channel. Returns [status, response]: sent | failed | logged. */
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

    /**
     * WhatsApp Cloud API. Free-form text is delivered only inside the 24-hour customer window;
     * outside it Meta requires an approved template (one body variable; the message is sent as that variable).
     */
    protected function sendWhatsApp(string $number, string $message): array
    {
        $w = PlatformServices::get('whatsapp');
        if ($w['driver'] !== 'cloud') {
            return ['logged', 'WhatsApp is not set up yet (super admin > Services)'];
        }
        if (! $w['token'] || ! $w['phone_number_id']) {
            return ['failed', 'WhatsApp credentials are not set'];
        }

        $payload = $w['template']
            ? ['messaging_product' => 'whatsapp', 'to' => $number, 'type' => 'template', 'template' => [
                'name' => $w['template'],
                'language' => ['code' => $w['language'] ?: 'en'],
                'components' => [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => $message]]]],
            ]]
            : ['messaging_product' => 'whatsapp', 'to' => $number, 'type' => 'text', 'text' => ['body' => $message]];

        try {
            $res = Http::timeout(20)->withToken($w['token'])
                ->post('https://graph.facebook.com/'.($w['version'] ?: 'v21.0')."/{$w['phone_number_id']}/messages", $payload);

            return [$res->successful() ? 'sent' : 'failed', mb_substr($res->body(), 0, 1000)];
        } catch (Throwable $e) {
            return ['failed', mb_substr($e->getMessage(), 0, 1000)];
        }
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

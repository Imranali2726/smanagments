<?php

namespace App\Services;

use App\Models\WhatsappAccount;
use App\Support\OutboundUrl;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Throwable;

/**
 * Sends one WhatsApp message through one account.
 * Returns [status, response, retry]: status is sent | failed; retry is true only when the
 * provider certainly did not take the message, so sending again cannot deliver it twice.
 */
class WhatsappGateway
{
    /** @param array|null $meta ['template' => approved template name, 'params' => [values in order]] */
    public function viaSchool(WhatsappAccount $a, string $number, string $message, ?array $meta = null): array
    {
        if (! $a->isConfigured()) {
            return ['failed', 'The WhatsApp account of the school is not complete (API URL / ID / token).', false];
        }

        return $a->driver === 'cloud'
            ? $this->cloud([
                'token' => $a->plainToken(), 'phone_number_id' => $a->instance_id, 'template' => $a->option('template'),
                'language' => $a->option('language'), 'version' => $a->option('version'),
            ], $number, $message, $meta)
            : $this->http($a, $number, $message);
    }

    /**
     * Meta WhatsApp Cloud API. Free text reaches the parent only within 24 hours of their last message;
     * otherwise Meta needs an approved template: the event's own one, or the general one with a single variable.
     */
    public function cloud(array $w, string $number, string $message, ?array $meta = null): array
    {
        $template = ($meta['template'] ?? '') ?: ($w['template'] ?? '');
        $params = ($meta['template'] ?? '') ? ($meta['params'] ?? []) : [$message];
        $payload = ['messaging_product' => 'whatsapp', 'to' => $number];
        if ($template) {
            $tpl = ['name' => $template, 'language' => ['code' => $w['language'] ?: 'en']];
            if ($params) {
                // Meta refuses line breaks, tabs, long spaces and empty values inside template variables.
                $tpl['components'] = [['type' => 'body', 'parameters' => array_map(fn ($v) => [
                    'type' => 'text', 'text' => trim(preg_replace('/\s+/u', ' ', (string) $v)) ?: '-',
                ], array_values($params))]];
            }
            $payload += ['type' => 'template', 'template' => $tpl];
        } else {
            $payload += ['type' => 'text', 'text' => ['body' => $message]];
        }

        $url = 'https://graph.facebook.com/'.($w['version'] ?: 'v25.0').'/'.rawurlencode($w['phone_number_id']).'/messages';

        return $this->call($w['token'], fn () => Http::timeout(20)->connectTimeout(10)->withToken($w['token'])->post($url, $payload));
    }

    /**
     * Ask Meta whose number an ID is, before it is saved. Returns [state, detail]:
     * ok (detail: "+92 3xx ..., Name") | bad_id | bad_token | unknown (Meta gave no clear answer).
     */
    public function checkCloudNumber(string $token, string $id, ?string $version = null): array
    {
        $url = 'https://graph.facebook.com/'.($version ?: 'v25.0').'/'.rawurlencode($id);
        try {
            $res = Http::timeout(15)->connectTimeout(8)->withToken($token)->get($url, ['fields' => 'display_phone_number,verified_name']);
        } catch (Throwable $e) {
            return ['unknown', ''];
        }
        if ($res->successful() && $res->json('display_phone_number')) {
            return ['ok', implode(', ', array_filter([$res->json('display_phone_number'), $res->json('verified_name')]))];
        }

        return match ((int) $res->json('error.code')) {
            100 => ['bad_id', ''],
            190 => ['bad_token', ''],
            default => ['unknown', ''],
        };
    }

    /** Any other gateway that takes an HTTP request (API URL + instance ID + token + sender number). */
    protected function http(WhatsappAccount $a, string $number, string $message): array
    {
        $token = $a->plainToken();
        $url = str_replace('{instance_id}', rawurlencode((string) $a->instance_id), $a->api_url);
        try {
            $options = OutboundUrl::check($url);
        } catch (InvalidArgumentException $e) {
            return ['failed', $e->getMessage(), false];
        }

        $params = [];
        foreach (preg_split('/\r?\n/', $a->option('extra')) as $line) {
            if (str_contains($line, '=')) {
                [$k, $v] = array_map('trim', explode('=', $line, 2));
                if ($k !== '') {
                    $params[$k] = $v;
                }
            }
        }
        if ($a->option('p_instance') !== '') {
            $params[$a->option('p_instance')] = (string) $a->instance_id;
        }
        if ($a->option('p_sender') !== '' && $a->sender) {
            $params[$a->option('p_sender')] = $this->format($a->sender, $a->option('number_format'));
        }
        $params[$a->option('p_to') ?: 'to'] = $this->format($number, $a->option('number_format'));
        $params[$a->option('p_message') ?: 'body'] = $message;

        $http = Http::timeout(20)->connectTimeout(10)->withOptions($options);
        if ($a->option('auth') === 'bearer') {
            $http = $http->withToken($token);
        } else {
            $params[$a->option('p_token') ?: 'token'] = $token;
        }

        return $this->call($token, fn () => match (true) {
            $a->option('method') === 'GET' => $http->get($url, $params),
            $a->option('body') === 'json' => $http->asJson()->post($url, $params),
            default => $http->asForm()->post($url, $params),
        }, $a->option('success_text'));
    }

    protected function call(string $token, callable $request, string $successText = ''): array
    {
        try {
            /** @var Response $res */
            $res = $request();
            $ok = $res->successful() && $this->accepted($res, $successText);

            return [$ok ? 'sent' : 'failed', $this->clean($res->body(), $token) ?: 'HTTP '.$res->status(), in_array($res->status(), [429, 503], true)];
        } catch (Throwable $e) {
            // cURL 6 / 7: no connection was made. A timeout (28) may have been delivered, so it is not repeated.
            return ['failed', $this->clean($e->getMessage(), $token), (bool) preg_match('/cURL error (6|7):/', $e->getMessage())];
        }
    }

    /** Many gateways answer 200 even when the message was refused. */
    protected function accepted(Response $res, string $successText): bool
    {
        if ($successText !== '') {
            return stripos($res->body(), $successText) !== false;
        }
        $json = $res->json();
        if (! is_array($json)) {
            return true;
        }
        foreach (['sent', 'success'] as $k) {
            if (array_key_exists($k, $json) && in_array($json[$k], [false, 0, '0', 'false'], true)) {
                return false;
            }
        }

        return empty($json['error']) || in_array($json['error'], ['false', '0'], true);
    }

    /** The reply is stored in the log and shown to the school: never with the token in it. */
    protected function clean(string $text, string $token): string
    {
        return mb_substr(str_replace([$token, rawurlencode($token), urlencode($token)], '***', mb_scrub($text)), 0, 1000);
    }

    /** 923001234567 in the format the gateway wants. */
    protected function format(string $number, string $format): string
    {
        $digits = preg_replace('/\D+/', '', $number);
        $digits = str_starts_with($digits, '0') ? '92'.substr($digits, 1) : $digits;

        return match ($format) {
            '0' => str_starts_with($digits, '92') ? '0'.substr($digits, 2) : $digits,
            '+92' => '+'.$digits,
            default => $digits,
        };
    }
}

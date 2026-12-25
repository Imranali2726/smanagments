<?php

namespace App\Services;

use App\Models\PlatformSetting;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * Platform-wide service settings, managed only by the super admin
 * (SMS gateway, WhatsApp Cloud API, email / SMTP, support contact, AI).
 *
 * Stored in platform_settings as JSON; secret fields are encrypted with APP_KEY and are
 * never sent back to the browser. When a section was never saved, the .env values are used.
 */
class PlatformServices
{
    public const SECTIONS = ['sms', 'whatsapp', 'mail', 'support', 'ai'];

    /** Fields that are stored encrypted and never returned. */
    public const SECRETS = [
        'sms' => ['api_key', 'password'],
        'whatsapp' => ['token'],
        'mail' => ['password'],
        'support' => [],
        'ai' => ['api_key'],
    ];

    protected static array $cache = [];

    public static function defaults(string $section): array
    {
        return match ($section) {
            'sms' => [
                'driver' => config('services.sms.driver', 'log'),   // log | http
                'provider' => '',
                'method' => 'POST',                                  // GET | POST
                'body' => 'form',                                    // form | json
                'url' => (string) config('services.sms.url'),
                'api_key' => (string) config('services.sms.api_key'),
                'username' => '',
                'password' => '',
                'sender' => (string) config('services.sms.sender', 'SCHOOL'),
                'p_api_key' => 'api_key',
                'p_username' => '',
                'p_password' => '',
                'p_sender' => 'sender',
                'p_to' => 'to',
                'p_message' => 'message',
                'p_unicode' => 'unicode',
                'number_format' => '92',                             // 92 | 0 | +92
                'extra' => '',                                       // key=value per line
                'success_text' => '',
            ],
            'whatsapp' => [
                'driver' => config('services.whatsapp.driver', 'log'),   // log | cloud
                'token' => (string) config('services.whatsapp.token'),
                'phone_number_id' => (string) config('services.whatsapp.phone_number_id'),
                'template' => (string) config('services.whatsapp.template'),
                'language' => (string) config('services.whatsapp.language', 'en'),
                'version' => (string) config('services.whatsapp.version', 'v25.0'),
            ],
            'mail' => [
                'enabled' => false,
                'host' => '',
                'port' => 465,
                'encryption' => 'ssl',                               // ssl | tls | none
                'username' => '',
                'password' => '',
                'from_address' => '',
                'from_name' => 'AAS School Manager',
                'alert_email' => '',                                 // platform alerts go here
            ],
            'ai' => [
                'driver' => 'off',                                   // off | claude
                'api_key' => '',
                'model' => 'claude-haiku-5-5',
                'monthly_limit' => 1000,                             // AI comments per school per month (0 = no limit)
            ],
            'support' => [
                'phone' => '',
                'whatsapp' => '',
                'email' => '',
            ],
        };
    }

    /** Full settings with secrets decrypted (server side only). */
    public static function get(string $section): array
    {
        if (isset(static::$cache[$section])) {
            return static::$cache[$section];
        }
        $def = static::defaults($section);
        $stored = [];
        try {
            $stored = (array) PlatformSetting::getJson('svc_'.$section, []);
        } catch (Throwable $e) {
            // table missing before migration: use defaults
        }
        foreach (static::SECRETS[$section] as $k) {
            if (! empty($stored[$k])) {
                try {
                    $stored[$k] = Crypt::decryptString($stored[$k]);
                } catch (Throwable $e) {
                    $stored[$k] = '';
                }
            }
        }

        $merged = array_merge($def, array_intersect_key($stored, $def));
        foreach ($def as $k => $d) {
            if ($merged[$k] === null && is_string($d)) {
                $merged[$k] = '';
            }
        }

        return static::$cache[$section] = $merged;
    }

    /** Settings for the browser: secrets replaced by "is set" flags. */
    public static function forView(string $section): array
    {
        $v = static::get($section);
        foreach (static::SECRETS[$section] as $k) {
            $v[$k.'_set'] = $v[$k] !== '' && $v[$k] !== null;
            $v[$k] = '';
        }

        return $v;
    }

    /** Save. An empty secret keeps the current one; "clear_<field>" removes it. */
    public static function save(string $section, array $data): void
    {
        $current = static::get($section);
        $def = static::defaults($section);
        $out = [];
        foreach ($def as $k => $d) {
            $out[$k] = array_key_exists($k, $data) ? $data[$k] : $current[$k];
            if ($out[$k] === null && is_string($d)) {
                $out[$k] = '';   // empty form fields arrive as null
            }
        }
        foreach (static::SECRETS[$section] as $k) {
            if (! empty($data['clear_'.$k])) {
                $out[$k] = '';
            } elseif (($data[$k] ?? '') === '' || $data[$k] === null) {
                $out[$k] = $current[$k];
            }
            $out[$k] = $out[$k] === '' || $out[$k] === null ? '' : Crypt::encryptString((string) $out[$k]);
        }
        PlatformSetting::putJson('svc_'.$section, $out);
        unset(static::$cache[$section]);
    }

    public static function smsLive(): bool
    {
        $s = static::get('sms');

        return $s['driver'] === 'http' && $s['url'] !== '';
    }

    public static function whatsappLive(): bool
    {
        $w = static::get('whatsapp');

        return $w['driver'] === 'cloud' && $w['token'] !== '' && $w['phone_number_id'] !== '';
    }

    public static function aiLive(): bool
    {
        $a = static::get('ai');

        return $a['driver'] === 'claude' && $a['api_key'] !== '';
    }

    public static function mailLive(): bool
    {
        $m = static::get('mail');

        return (bool) $m['enabled'] && $m['host'] !== '' && $m['from_address'] !== '';
    }

    /** Point Laravel's mailer at the saved SMTP settings. */
    public static function applyMail(): bool
    {
        if (! static::mailLive()) {
            return false;
        }
        $m = static::get('mail');
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp' => [
                'transport' => 'smtp',
                'scheme' => $m['encryption'] === 'ssl' ? 'smtps' : 'smtp',
                'host' => $m['host'],
                'port' => (int) $m['port'],
                'username' => $m['username'] ?: null,
                'password' => $m['password'] ?: null,
                'timeout' => 20,
            ],
            'mail.from' => ['address' => $m['from_address'], 'name' => $m['from_name'] ?: 'AAS School Manager'],
        ]);
        app()->forgetInstance('mail.manager');
        app()->forgetInstance('mailer');
        \Illuminate\Support\Facades\Mail::clearResolvedInstances();

        return true;
    }

    /** Send a plain email; false when mail is off or sending failed. */
    public static function mail(array|string $to, string $subject, string $body): bool
    {
        $to = array_values(array_filter((array) $to, fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL)));
        if (! $to || ! static::applyMail()) {
            return false;
        }
        try {
            \Illuminate\Support\Facades\Mail::raw($body, fn ($m) => $m->to($to)->subject($subject));

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /** "Contact AAS School Manager (WhatsApp 0300…, email …)" line for school-facing messages. */
    public static function contactLine(): string
    {
        $s = static::get('support');
        $bits = array_filter([
            $s['whatsapp'] ? 'WhatsApp '.$s['whatsapp'] : null,
            $s['phone'] && $s['phone'] !== $s['whatsapp'] ? 'call '.$s['phone'] : null,
            $s['email'] ? 'email '.$s['email'] : null,
        ]);

        return 'Contact AAS School Manager'.($bits ? ' ('.implode(', ', $bits).')' : '');
    }

    public static function flush(): void
    {
        static::$cache = [];
    }
}

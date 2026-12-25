<?php

namespace App\Models;

use App\Support\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/** The school's own WhatsApp account (one per school). The token is stored encrypted and never returned. */
class WhatsappAccount extends Model
{
    use Concerns\BelongsToSchool;

    public const DRIVERS = ['cloud', 'http'];

    /** Defaults of the "options" column. */
    public const OPTIONS = [
        // http gateway
        'method' => 'POST',             // GET | POST
        'body' => 'form',               // form | json
        'auth' => 'param',              // param (token sent as a field) | bearer (Authorization header)
        'p_token' => 'token',
        'p_instance' => '',             // empty = not sent (usually part of the URL)
        'p_sender' => '',
        'p_to' => 'to',
        'p_message' => 'body',
        'number_format' => '92',        // 92 | 0 | +92
        'extra' => '',                  // key=value per line
        'success_text' => '',
        // Meta Cloud API
        'template' => '',               // general approved template with one variable {{1}}
        'language' => 'en',
        'version' => 'v25.0',
    ];

    protected $guarded = ['id'];

    protected $hidden = ['token'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'options' => 'array', 'last_test_at' => 'datetime', 'last_test_ok' => 'boolean'];
    }

    /** Account of the current school. Without a school there is none (never another school's). */
    public static function current(): ?self
    {
        $id = Tenant::id();

        return $id ? static::withoutGlobalScopes()->where('school_id', $id)->first() : null;
    }

    public function setPlainToken(?string $token): void
    {
        $this->token = $token === null || $token === '' ? null : Crypt::encryptString($token);
    }

    /** Decrypted token, server side only. Empty when it cannot be read (e.g. APP_KEY changed). */
    public function plainToken(): string
    {
        try {
            return $this->token ? Crypt::decryptString($this->token) : '';
        } catch (Throwable) {
            return '';
        }
    }

    public function option(string $key): string
    {
        return (string) (($this->options ?? [])[$key] ?? self::OPTIONS[$key]);
    }

    /** All fields needed to send are filled in. */
    public function isConfigured(): bool
    {
        return $this->plainToken() !== '' && ($this->driver === 'cloud' ? (bool) $this->instance_id : (bool) $this->api_url);
    }

    /** Switched on and complete: the school's WhatsApp messages go through this account. */
    public function isLive(): bool
    {
        return $this->is_active && $this->isConfigured();
    }

    /** For the browser: everything except the token. */
    public function forView(): array
    {
        return $this->only('is_active', 'driver', 'api_url', 'instance_id', 'sender')
            + ['options' => array_merge(self::OPTIONS, $this->options ?? [])]
            + [
                'token_set' => $this->plainToken() !== '',
                'live' => $this->isLive(),
                'last_test_at' => $this->last_test_at?->toIso8601String(),
                'last_test_ok' => $this->last_test_ok,
            ];
    }
}

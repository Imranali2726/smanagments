<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\PlatformServices;
use App\Services\SmsService;
use App\Services\WhatsappGateway;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Super admin only (routes are in the "superadmin" group):
 * SMS gateway, WhatsApp Cloud API, email (SMTP) and support contact.
 */
class PlatformServiceController extends Controller
{
    /** GET /platform/services */
    public function index(): JsonResponse
    {
        $out = [];
        foreach (PlatformServices::SECTIONS as $s) {
            $out[$s] = PlatformServices::forView($s);
        }
        $out['status'] = [
            'sms' => PlatformServices::smsLive(),
            'whatsapp' => PlatformServices::whatsappLive(),
            'mail' => PlatformServices::mailLive(),
            'ai' => PlatformServices::aiLive(),
        ];
        $out['ai_usage_month'] = (int) \App\Models\AiUsage::withoutGlobalScopes()->where('ok', true)->where('created_at', '>=', now()->startOfMonth())->sum('items');

        return response()->json($out);
    }

    /** PUT /platform/services/{section} */
    public function update(Request $request, string $section): JsonResponse
    {
        abort_unless(in_array($section, PlatformServices::SECTIONS, true), 404);
        $data = $request->validate($this->rules($section));
        $note = $section === 'whatsapp' ? $this->checkWhatsapp($data) : '';
        PlatformServices::save($section, $data);

        $label = ['sms' => 'SMS gateway', 'whatsapp' => 'WhatsApp', 'mail' => 'Email', 'support' => 'Support contact', 'ai' => 'AI'][$section];

        return response()->json(['message' => "{$label} settings saved.{$note}", 'settings' => PlatformServices::forView($section)]);
    }

    /** POST /platform/services/{section}/test  { to } — nothing is charged to any school. */
    public function test(Request $request, SmsService $sms, string $section): JsonResponse
    {
        abort_unless(in_array($section, ['sms', 'whatsapp', 'mail', 'ai'], true), 404);

        if ($section === 'ai') {
            abort_unless(PlatformServices::aiLive(), 422, 'Choose "On: Claude", paste the API key and save first.');
            try {
                $r = app(\App\Services\AiService::class)->complete('Reply in one short sentence.', 'Say hello to a school principal in Pakistan.', 60);
            } catch (Throwable $e) {
                return response()->json(['message' => 'AI failed: '.mb_substr($e->getMessage(), 0, 400), 'ok' => false], 422);
            }

            return response()->json(['message' => 'AI is working.', 'ok' => true, 'response' => $r['text']]);
        }

        if ($section === 'mail') {
            $to = $request->validate(['to' => 'required|email'])['to'];
            abort_unless(PlatformServices::applyMail(), 422, 'Turn email on and fill in the SMTP host and "from" address first.');
            try {
                Mail::raw("This is a test email from AAS School Manager.\n\nIf you can read this, email sending works.", fn ($m) => $m->to($to)->subject('Test email · AAS School Manager'));
            } catch (Throwable $e) {
                return response()->json(['message' => 'Email failed: '.mb_substr($e->getMessage(), 0, 300), 'ok' => false], 422);
            }

            return response()->json(['message' => "Test email sent to {$to}. Check the inbox (and spam).", 'ok' => true]);
        }

        $data = $request->validate(['to' => 'required|string|max:20', 'message' => 'nullable|string|max:500']);
        $number = $sms->normalize($data['to']);
        abort_unless($number, 422, 'Enter a valid mobile number, e.g. 03001234567.');
        $text = ($data['message'] ?? null) ?: 'Test message from AAS School Manager. SMS is working.';
        [$status, $response] = $sms->deliver($section, $number, $text);

        $msg = match ($status) {
            'sent' => 'Sent. The gateway accepted the message; check the phone.',
            'logged' => ($section === 'sms' ? 'The SMS gateway is off' : 'WhatsApp is off').': choose the live option and save first.',
            default => 'Failed. See the gateway reply below.',
        };

        return response()->json(['message' => $msg, 'ok' => $status === 'sent', 'status' => $status, 'response' => $response]);
    }

    /**
     * A wrong ID (e.g. the system user's or the account's) stops every school on the common number,
     * so Meta is asked first. When Meta gives no clear answer the settings are saved with a note.
     */
    protected function checkWhatsapp(array $data): string
    {
        $token = ! empty($data['clear_token']) ? '' : (($data['token'] ?? null) ?: PlatformServices::get('whatsapp')['token']);
        if ($data['driver'] !== 'cloud' || $token === '') {
            return '';
        }
        [$state, $detail] = app(WhatsappGateway::class)->checkCloudNumber($token, $data['phone_number_id'], $data['version'] ?? null);

        return match ($state) {
            'ok' => " Connected number: {$detail}.",
            'bad_id' => throw ValidationException::withMessages(['phone_number_id' => 'Not saved. Meta does not know this as a Phone number ID, or the token has no access to it. Copy the "Phone number ID" from Meta: WhatsApp > API Setup, not the system user, app or account ID.']),
            'bad_token' => throw ValidationException::withMessages(['token' => 'Not saved. Meta refused the access token: it is wrong, expired or revoked.']),
            default => ' Meta could not be reached to check the number: please send a test message.',
        };
    }

    protected function rules(string $section): array
    {
        return match ($section) {
            'sms' => [
                'driver' => 'required|in:log,http',
                'provider' => 'nullable|string|max:80',
                'method' => 'required|in:GET,POST',
                'body' => 'required|in:form,json',
                'url' => 'required_if:driver,http|nullable|url|max:500',
                'api_key' => 'nullable|string|max:500',
                'username' => 'nullable|string|max:120',
                'password' => 'nullable|string|max:200',
                'sender' => 'nullable|string|max:40',
                'p_api_key' => 'nullable|string|max:40',
                'p_username' => 'nullable|string|max:40',
                'p_password' => 'nullable|string|max:40',
                'p_sender' => 'nullable|string|max:40',
                'p_to' => 'required|string|max:40',
                'p_message' => 'required|string|max:40',
                'p_unicode' => 'nullable|string|max:40',
                'number_format' => 'required|in:92,0,+92',
                'extra' => 'nullable|string|max:1000',
                'success_text' => 'nullable|string|max:100',
                'clear_api_key' => 'nullable|boolean',
                'clear_password' => 'nullable|boolean',
            ],
            'whatsapp' => [
                'driver' => 'required|in:log,cloud',
                'token' => 'nullable|string|max:1000',
                'phone_number_id' => 'required_if:driver,cloud|nullable|string|max:40|regex:/^\d+$/',
                'template' => 'nullable|string|max:100',
                'language' => 'nullable|string|max:10',
                'version' => 'nullable|string|max:10|regex:/^v\d+\.\d+$/',
                'clear_token' => 'nullable|boolean',
            ],
            'mail' => [
                'enabled' => 'required|boolean',
                'host' => 'required_if:enabled,true,1|nullable|string|max:150',
                'port' => 'required|integer|min:1|max:65535',
                'encryption' => 'required|in:ssl,tls,none',
                'username' => 'nullable|string|max:150',
                'password' => 'nullable|string|max:200',
                'from_address' => 'required_if:enabled,true,1|nullable|email|max:150',
                'from_name' => 'nullable|string|max:80',
                'alert_email' => 'nullable|email|max:150',
                'clear_password' => 'nullable|boolean',
            ],
            'ai' => [
                'driver' => 'required|in:off,claude',
                'api_key' => 'nullable|string|max:300',
                'model' => 'required|string|max:60|regex:/^[a-z0-9.\-]+$/',
                'monthly_limit' => 'required|integer|min:0|max:1000000',
                'clear_api_key' => 'nullable|boolean',
            ],
            'support' => [
                'phone' => 'nullable|string|max:30',
                'whatsapp' => 'nullable|string|max:30',
                'email' => 'nullable|email|max:150',
            ],
        };
    }
}

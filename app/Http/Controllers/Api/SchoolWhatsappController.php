<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\WhatsappAccountRequest;
use App\Models\MessageTemplate;
use App\Models\Setting;
use App\Models\SmsLog;
use App\Models\WhatsappAccount;
use App\Services\MessageTemplates;
use App\Services\SmsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** School admin: the school's own WhatsApp account and its message texts. The token is never sent back. */
class SchoolWhatsappController extends Controller
{
    /** GET /sms/whatsapp */
    public function show(): JsonResponse
    {
        $connection = config('queue.default');

        return response()->json([
            'account' => (WhatsappAccount::current() ?? new WhatsappAccount(['is_active' => false, 'driver' => 'http']))->forView(),
            'common' => \App\Services\WhatsappQuota::balance(\App\Support\Tenant::school()) + ['live' => \App\Services\PlatformServices::whatsappLive(), 'contact' => \App\Services\PlatformServices::contactLine()],
            'notification_channel' => Setting::get('notification_channel', 'sms'),
            'templates' => MessageTemplates::all(),
            'overdue_reminder_days' => Setting::get('overdue_reminder_days'),
            'queue' => [
                'background' => ! in_array($connection, ['sync', 'null'], true),
                'late' => SmsLog::where('status', 'queued')->where('created_at', '<', now()->subMinutes(15))->count(),
            ],
        ]);
    }

    /** PUT /sms/whatsapp : an empty token keeps the saved one. */
    public function update(WhatsappAccountRequest $request): JsonResponse
    {
        $data = $request->validated();
        $account = WhatsappAccount::current() ?? new WhatsappAccount;
        $account->fill([
            'is_active' => $request->boolean('is_active'),
            'driver' => $data['driver'],
            'api_url' => $data['driver'] === 'http' ? $data['api_url'] : null,
            'instance_id' => $data['instance_id'] ?? null,
            'sender' => $data['sender'] ?? null,
            'options' => array_merge(WhatsappAccount::OPTIONS, $account->options ?? [], array_map('strval', $data['options'] ?? [])),
        ]);
        if (! empty($data['token'])) {
            $account->setPlainToken($data['token']);
        }
        if ($account->isDirty(['driver', 'api_url', 'instance_id', 'token', 'options'])) {
            $account->fill(['last_test_at' => null, 'last_test_ok' => null]);
        }
        $account->save();
        if (! empty($data['notification_channel'])) {
            Setting::put('notification_channel', $data['notification_channel']);
        }

        return response()->json(['message' => 'WhatsApp settings saved.', 'account' => $account->forView()]);
    }

    /** DELETE /sms/whatsapp : disconnect and forget the token. */
    public function destroy(): JsonResponse
    {
        WhatsappAccount::current()?->delete();

        return response()->json(['message' => 'WhatsApp account disconnected.']);
    }

    /** POST /sms/whatsapp/test { to, event? } : sends now, with the saved settings, so the reply can be shown. */
    public function test(Request $request, SmsService $sms): JsonResponse
    {
        $data = $request->validate(['to' => 'required|string|max:20', 'event' => 'nullable|in:'.implode(',', array_keys(MessageTemplates::EVENTS))]);
        $number = $sms->normalize($data['to']);
        abort_unless($number, 422, 'Enter a valid mobile number, e.g. 03001234567.');
        $account = WhatsappAccount::current();
        abort_unless($account?->isConfigured(), 422, 'Save the API details and token first.');

        [$text, $meta] = empty($data['event'])
            ? ['Test message from '.Setting::get('school_name').'. WhatsApp is connected.', null]
            : MessageTemplates::renderer($data['event'])(MessageTemplates::SAMPLE);
        [$status, $response] = app(\App\Services\WhatsappGateway::class)->viaSchool($account, $number, $text, $meta);

        SmsLog::create(['to' => $number, 'channel' => 'whatsapp', 'event' => 'test', 'account' => 'school', 'message' => $text,
            'status' => $status, 'response' => $response, 'sent_by' => $request->user()->id]);
        $account->update(['last_test_at' => now(), 'last_test_ok' => $status === 'sent']);

        return response()->json([
            'ok' => $status === 'sent',
            'message' => $status === 'sent' ? 'Accepted by the provider. Check the phone.' : 'Not sent. See the reply of the provider below.',
            'response' => $response,
        ]);
    }

    /** PUT /sms/templates { templates: [{event, enabled, body, meta_template?}], overdue_reminder_days? } */
    public function templates(Request $request): JsonResponse
    {
        $data = $request->validate([
            'templates' => 'required|array|min:1',
            'templates.*.event' => 'required|distinct|in:'.implode(',', array_keys(MessageTemplates::EVENTS)),
            'templates.*.enabled' => 'required|boolean',
            'templates.*.body' => 'nullable|string|max:1000',
            'templates.*.meta_template' => 'nullable|string|max:100|regex:/^[a-z0-9_]+$/',
            'overdue_reminder_days' => ['nullable', 'string', 'max:50', 'regex:/^\s*\d{1,3}(\s*,\s*\d{1,3})*\s*$/'],
        ]);
        foreach ($data['templates'] as $i => $t) {
            if ($bad = MessageTemplates::unknown($t['event'], (string) ($t['body'] ?? ''))) {
                throw ValidationException::withMessages(["templates.$i.body" => MessageTemplates::EVENTS[$t['event']]['label'].': {'.implode('}, {', $bad).'} cannot be used in this message.']);
            }
        }

        DB::transaction(function () use ($data) {
            foreach ($data['templates'] as $t) {
                $default = MessageTemplates::EVENTS[$t['event']];
                MessageTemplate::updateOrCreate(['event' => $t['event']], [
                    'body' => trim((string) ($t['body'] ?? '')) ?: $default['body'],     // empty = back to the default text
                    'meta_template' => $t['meta_template'] ?? null,
                ]);
                Setting::put($default['setting'], (bool) $t['enabled']);
            }
            if (! empty($data['overdue_reminder_days'])) {
                Setting::put('overdue_reminder_days', preg_replace('/\s+/', '', $data['overdue_reminder_days']));
            }
        });

        return response()->json(['message' => 'Messages saved.', 'templates' => MessageTemplates::all()]);
    }
}

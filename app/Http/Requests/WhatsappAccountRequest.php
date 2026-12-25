<?php

namespace App\Http\Requests;

use App\Models\WhatsappAccount;
use App\Support\OutboundUrl;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use InvalidArgumentException;

class WhatsappAccountRequest extends FormRequest
{
    /** The route is already limited to the school admin (role:admin,!principal). */
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $name = 'nullable|string|max:40|regex:/^[A-Za-z0-9_.\-\[\]]+$/';

        return [
            'is_active' => 'required|boolean',
            'driver' => 'required|in:'.implode(',', WhatsappAccount::DRIVERS),
            'api_url' => 'required_if:driver,http|nullable|string|max:500',
            'instance_id' => 'required_if:driver,cloud|nullable|string|max:100|regex:/^[A-Za-z0-9_.\-]+$/',
            'token' => 'nullable|string|max:1000',
            'sender' => 'nullable|string|max:30|regex:/^[0-9+\-\s]+$/',
            'notification_channel' => 'nullable|in:sms,whatsapp,both',
            'options' => 'nullable|array:'.implode(',', array_keys(WhatsappAccount::OPTIONS)),
            'options.method' => 'nullable|in:GET,POST',
            'options.body' => 'nullable|in:form,json',
            'options.auth' => 'nullable|in:param,bearer',
            'options.p_token' => $name, 'options.p_instance' => $name, 'options.p_sender' => $name,
            'options.p_to' => $name, 'options.p_message' => $name,
            'options.number_format' => 'nullable|in:92,0,+92',
            'options.extra' => 'nullable|string|max:1000',
            'options.success_text' => 'nullable|string|max:100',
            'options.template' => 'nullable|string|max:100|regex:/^[a-z0-9_]+$/',
            'options.language' => 'nullable|string|max:10|regex:/^[A-Za-z_]+$/',
            'options.version' => 'nullable|string|regex:/^v\d{1,3}\.\d$/',
        ];
    }

    public function after(): array
    {
        return [function (Validator $v) {
            if ($v->errors()->isNotEmpty()) {
                return;
            }
            $saved = WhatsappAccount::current();
            $http = $this->input('driver') === 'http';
            $url = str_replace('{instance_id}', rawurlencode((string) $this->input('instance_id')), (string) $this->input('api_url'));
            if ($http) {
                if (str_contains((string) $this->input('api_url'), '{instance_id}') && ! $this->filled('instance_id')) {
                    $v->errors()->add('instance_id', 'This API URL needs an instance ID.');
                }
                try {
                    OutboundUrl::check($url);
                } catch (InvalidArgumentException $e) {
                    $v->errors()->add('api_url', $e->getMessage());
                }
            }
            if ($this->filled('token')) {
                return;
            }
            // A saved token is only ever sent to the provider it was entered for.
            $host = fn (?string $u) => strtolower((string) parse_url((string) $u, PHP_URL_HOST));
            if (! $saved || $saved->plainToken() === '') {
                if ($this->boolean('is_active')) {
                    $v->errors()->add('token', 'Enter the API token.');
                }
            } elseif ($saved->driver !== $this->input('driver') || ($http && $host($saved->api_url) !== $host($url))) {
                $v->errors()->add('token', 'The provider has changed, so enter its token.');
            }
        }];
    }
}

<?php

namespace App\Services;

use App\Models\AiUsage;
use App\Support\Tenant;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Talks to the AI (Anthropic Claude Messages API). The key and model are set by the
 * super admin (Platform → Services & integrations → AI). Every school has a monthly
 * limit of AI items (e.g. report-card comments); usage is kept in ai_usages.
 */
class AiService
{
    public const ENDPOINT = 'https://api.anthropic.com/v1/messages';

    public function live(): bool
    {
        return PlatformServices::aiLive();
    }

    /** Items used this month by the current school, and its limit (null = no limit). */
    public function usage(): array
    {
        $limit = (int) PlatformServices::get('ai')['monthly_limit'];
        $used = (int) AiUsage::where('ok', true)->where('created_at', '>=', now()->startOfMonth())->sum('items');

        return ['used' => $used, 'limit' => $limit ?: null, 'left' => $limit ? max(0, $limit - $used) : null, 'live' => $this->live()];
    }

    /**
     * One request. Returns ['text' => ..., 'input_tokens' => .., 'output_tokens' => .., 'model' => ..].
     * Throws RuntimeException with a readable message on any failure.
     */
    public function complete(string $system, string $prompt, int $maxTokens = 1500): array
    {
        $cfg = PlatformServices::get('ai');
        if (! $this->live()) {
            throw new RuntimeException('AI is not switched on.');
        }

        $res = Http::timeout(90)->connectTimeout(15)->acceptJson()
            ->withHeaders(['x-api-key' => $cfg['api_key'], 'anthropic-version' => '2023-06-01'])
            ->post(env('AI_ENDPOINT') ?: self::ENDPOINT, [   // AI_ENDPOINT: local testing only
                'model' => $cfg['model'] ?: 'claude-haiku-5-5',
                'max_tokens' => $maxTokens,
                'system' => $system,
                'messages' => [['role' => 'user', 'content' => $prompt]],
            ]);

        if (! $res->successful()) {
            $err = $res->json('error.message') ?: mb_substr($res->body(), 0, 300);
            throw new RuntimeException(match ($res->status()) {
                401 => 'The AI API key is not valid.',
                429 => 'The AI service is busy right now. Please try again in a minute.',
                529, 503 => 'The AI service is overloaded. Please try again shortly.',
                default => 'AI error ('.$res->status().'): '.$err,
            });
        }

        $text = collect($res->json('content', []))->where('type', 'text')->pluck('text')->implode('');

        return [
            'text' => $text,
            'input_tokens' => (int) $res->json('usage.input_tokens', 0),
            'output_tokens' => (int) $res->json('usage.output_tokens', 0),
            'model' => (string) $res->json('model', $cfg['model']),
            'stop_reason' => $res->json('stop_reason'),
        ];
    }

    public function record(string $feature, int $items, array $r = [], bool $ok = true): void
    {
        AiUsage::create([
            'school_id' => Tenant::id(),
            'user_id' => auth()->id(),
            'feature' => $feature,
            'items' => $ok ? $items : 0,
            'input_tokens' => $r['input_tokens'] ?? 0,
            'output_tokens' => $r['output_tokens'] ?? 0,
            'model' => $r['model'] ?? null,
            'ok' => $ok,
        ]);
    }

    /** First JSON object found in a reply (the model may wrap it in a code fence). */
    public static function json(string $text): ?array
    {
        $text = trim(preg_replace('/^```(?:json)?\s*|\s*```$/m', '', trim($text)));
        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        if ($start === false || $end === false) {
            return null;
        }
        $data = json_decode(substr($text, $start, $end - $start + 1), true);

        return is_array($data) ? $data : null;
    }
}

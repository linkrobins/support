<?php

namespace LinkRobins\Support\Ai;

use Flarum\Settings\SettingsRepositoryInterface;
use GuzzleHttp\Client;

/**
 * One call to the configured provider, over plain HTTPS.
 *
 * Anthropic-only options (each off unless set):
 *  - `chat_effort` (low, medium, high): sent as `output_config.effort`. Current Claude models accept it; older ones
 *    (such as Haiku 4.5 and Sonnet 4.5) reject the request, which is why it is unset by default. A short support
 *    answer does not need long deliberation, so `low` is the usual choice on a model that has it.
 *  - `chat_us_only` (1): sent as `inference_geo: "us"`, US-only processing, which Anthropic bills at 1.1 times the
 *    standard price (US_ONLY_MULTIPLIER). Supported on Opus 4.6 / Sonnet 4.6 and later models.
 * Prompt-cache tokens (`cache_read_input_tokens`, `cache_creation_input_tokens`) are priced when reported: reads at a
 * tenth of the input price, writes at 1.25 times it.
 *
 * `SUPPORT_CHAT_ANTHROPIC_URL` (https) points Anthropic calls at a gateway; `SUPPORT_CHAT_ANTHROPIC_GATEWAY_TOKEN`
 * is then sent as `cf-aig-authorization`, for Cloudflare AI Gateway. Both come from the server environment only.
 */
final class ProviderChatModel implements ChatModel
{
    public const EFFORTS = ['low', 'medium', 'high'];

    /** US-only inference is billed at this multiple of the standard price. */
    public const US_ONLY_MULTIPLIER = 1.1;

    public function __construct(
        private SettingsRepositoryInterface $settings,
        private ProviderKeys $keys,
        private Client $client
    ) {
    }

    private function option(string $name): string
    {
        return trim((string) $this->settings->get('linkrobins-support.chat_'.$name));
    }

    private function endpoint(string $provider): string
    {
        // Never send a built-in provider's key to an administrator-supplied URL.
        $url = match ($provider) {
            'anthropic' => trim((string) getenv('SUPPORT_CHAT_ANTHROPIC_URL')) ?: 'https://api.anthropic.com/v1/messages',
            'openai' => 'https://api.openai.com/v1/chat/completions',
            'gemini' => 'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions',
            'compatible' => trim((string) getenv('SUPPORT_CHAT_COMPATIBLE_URL')),
            default => '',
        };

        return str_starts_with($url, 'https://') && filter_var($url, FILTER_VALIDATE_URL) ? $url : '';
    }

    /**
     * What is still missing before replies can be written (empty = ready). Names only, for the admin panel:
     * `endpoint`, `model`, `key`, `prices`.
     *
     * @return list<string>
     */
    public function missing(): array
    {
        $provider = $this->option('provider');
        $missing = [];

        if ($this->endpoint($provider) === '') {
            $missing[] = 'endpoint';
        }
        if ($this->option('model') === '') {
            $missing[] = 'model';
        }
        if ($this->keys->get($provider) === '') {
            $missing[] = 'key';
        }
        if (! (is_numeric($this->option('input_price')) && (float) $this->option('input_price') > 0
            && is_numeric($this->option('output_price')) && (float) $this->option('output_price') > 0)) {
            $missing[] = 'prices';
        }

        return $missing;
    }

    public function available(): bool
    {
        return $this->option('ai') === '1' && $this->missing() === [];
    }

    public function complete(string $system, array $messages, int $maxTokens): ChatCompletion
    {
        if (! $this->available()) {
            throw new ChatModelFailure('provider unavailable');
        }

        $provider = $this->option('provider');
        $key = $this->keys->get($provider);
        $anthropic = $provider === 'anthropic';
        $body = ['model' => $this->option('model'), 'messages' => $messages];
        if ($anthropic) {
            $headers = ['x-api-key' => $key, 'anthropic-version' => '2023-06-01'];
            $body['system'] = $system;
            $body['max_tokens'] = $maxTokens;
            if (in_array($this->option('effort'), self::EFFORTS, true)) {
                $body['output_config'] = ['effort' => $this->option('effort')];
            }
            if ($this->option('us_only') === '1') {
                $body['inference_geo'] = 'us';
            }
            $gateway = trim((string) getenv('SUPPORT_CHAT_ANTHROPIC_GATEWAY_TOKEN'));
            if ($gateway !== '' && trim((string) getenv('SUPPORT_CHAT_ANTHROPIC_URL')) !== '') {
                $headers['cf-aig-authorization'] = 'Bearer '.$gateway;
            }
        } else {
            $headers = ['Authorization' => 'Bearer '.$key];
            array_unshift($body['messages'], ['role' => 'system', 'content' => $system]);
            $body[$provider === 'openai' ? 'max_completion_tokens' : 'max_tokens'] = $maxTokens;
        }

        try {
            $response = $this->client->post($this->endpoint($provider), [
                'headers' => $headers, 'json' => $body, 'allow_redirects' => false,
                'timeout' => 20, 'connect_timeout' => 5,
            ]);
            $data = json_decode((string) $response->getBody(), true, 64, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw new ChatModelFailure('provider request failed');
        }

        $usage = $data['usage'] ?? [];
        $input = $usage[$anthropic ? 'input_tokens' : 'prompt_tokens'] ?? null;
        $output = $usage[$anthropic ? 'output_tokens' : 'completion_tokens'] ?? null;
        if (! is_int($input) || ! is_int($output) || $input < 0 || $output < 0) {
            throw new ChatModelFailure('missing usage');
        }
        $in = (float) $this->option('input_price');
        $cacheRead = $cacheWrite = 0;
        if ($anthropic) {
            // Reported separately from input_tokens, so they are priced on top of it.
            $cacheRead = max(0, (int) ($usage['cache_read_input_tokens'] ?? 0));
            $cacheWrite = max(0, (int) ($usage['cache_creation_input_tokens'] ?? 0));
        }
        $multiplier = $anthropic && $this->option('us_only') === '1' ? self::US_ONLY_MULTIPLIER : 1.0;
        $cost = ($input * $in + $cacheRead * $in * 0.1 + $cacheWrite * $in * 1.25 + $output * (float) $this->option('output_price'))
            * $multiplier / 1_000_000;

        if ($anthropic) {
            // Models that think by default put a thinking block first: the answer is every text block.
            $ok = ($data['stop_reason'] ?? '') === 'end_turn';
            $text = null;
            foreach ((array) ($data['content'] ?? []) as $block) {
                if (is_array($block) && ($block['type'] ?? '') === 'text' && is_string($block['text'] ?? null)) {
                    $text = ($text ?? '').$block['text'];
                }
            }
        } else {
            $choice = $data['choices'][0] ?? [];
            $ok = ($choice['finish_reason'] ?? '') === 'stop' && empty($choice['message']['refusal']);
            $text = $choice['message']['content'] ?? null;
        }

        if (! $ok || ! is_string($text) || trim($text) === '') {
            throw new ChatModelFailure('incomplete response', $cost);
        }

        return new ChatCompletion($text, $cost);
    }
}

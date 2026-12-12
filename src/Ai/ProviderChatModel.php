<?php

namespace LinkRobins\Support\Ai;

use Flarum\Settings\SettingsRepositoryInterface;
use GuzzleHttp\Client;

final class ProviderChatModel implements ChatModel
{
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
            'anthropic' => 'https://api.anthropic.com/v1/messages',
            'openai' => 'https://api.openai.com/v1/chat/completions',
            'gemini' => 'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions',
            'compatible' => trim((string) getenv('SUPPORT_CHAT_COMPATIBLE_URL')),
            default => '',
        };

        return str_starts_with($url, 'https://') && filter_var($url, FILTER_VALIDATE_URL) ? $url : '';
    }

    public function available(): bool
    {
        $provider = $this->option('provider');

        return $this->option('ai') === '1' && $this->endpoint($provider) !== ''
            && $this->option('model') !== '' && $this->keys->get($provider) !== ''
            && is_numeric($this->option('input_price')) && (float) $this->option('input_price') > 0
            && is_numeric($this->option('output_price')) && (float) $this->option('output_price') > 0;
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
        $cost = ($input * (float) $this->option('input_price') + $output * (float) $this->option('output_price')) / 1_000_000;

        if ($anthropic) {
            $ok = ($data['stop_reason'] ?? '') === 'end_turn' && ($data['content'][0]['type'] ?? '') === 'text';
            $text = $data['content'][0]['text'] ?? null;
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

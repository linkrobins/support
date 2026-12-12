<?php

namespace LinkRobins\Support\Ai;

use Flarum\Settings\SettingsRepositoryInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;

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
 * One retry, once, for what is likely to pass on a second try: connection errors and timeouts, and a 408, 409, 429 or
 * 5xx answer. A `Retry-After` header is honored up to MAX_RETRY_AFTER seconds, otherwise the retry waits RETRY_DELAY.
 * The whole call, retry included, is held to TOTAL_SECONDS so a visitor never waits longer than that; a 4xx that
 * means the request itself is wrong (400, 401, 403, 404, 413, 422) is never retried. Only one attempt is ever
 * recorded as spend.
 *
 * When the request was sent but no usable usage came back (a timeout after connecting, a 5xx, a body that is not
 * JSON or has no usage) the call is charged as an estimate (see estimate()), so the budget errs high, never low.
 *
 * `SUPPORT_CHAT_ANTHROPIC_URL` (https) points Anthropic calls at a gateway; `SUPPORT_CHAT_ANTHROPIC_GATEWAY_TOKEN`
 * is then sent as `cf-aig-authorization`, for Cloudflare AI Gateway. Both come from the server environment only.
 */
final class ProviderChatModel implements ChatModel
{
    public const EFFORTS = ['low', 'medium', 'high'];

    /** US-only inference is billed at this multiple of the standard price. */
    public const US_ONLY_MULTIPLIER = 1.1;

    /** Seconds one attempt may take, and the most the whole call (retry included) may take. */
    public const ATTEMPT_SECONDS = 20;
    public const TOTAL_SECONDS   = 25;
    /** No retry is started with less than this much of the total left. */
    private const MIN_RETRY_SECONDS = 4;
    /** The longest a `Retry-After` is honored, and the wait when there is none. */
    public const MAX_RETRY_AFTER = 2.0;
    public const RETRY_DELAY     = 0.4;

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
        if (! ($this->price('input_price') && $this->price('output_price'))) {
            $missing[] = 'prices';
        }

        return $missing;
    }

    /** A price is usable when it is a real, positive number of dollars per million tokens (not "abc", "INF" or 1e999). */
    private function price(string $name): bool
    {
        $value = $this->option($name);

        return is_numeric($value) && is_finite((float) $value) && (float) $value > 0 && (float) $value <= 100000;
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

        $estimate = $this->estimate($system, $messages, $maxTokens, $anthropic);
        $data = $this->post($this->endpoint($provider), $headers, $body, $estimate);

        $usage = is_array($data['usage'] ?? null) ? $data['usage'] : [];
        $input = $usage[$anthropic ? 'input_tokens' : 'prompt_tokens'] ?? null;
        $output = $usage[$anthropic ? 'output_tokens' : 'completion_tokens'] ?? null;
        if (! is_int($input) || ! is_int($output) || $input < 0 || $output < 0) {
            throw new ChatModelFailure('missing usage', $estimate);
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

    /**
     * POST with one retry (see the class notes). Returns the decoded body of a 2xx answer; throws a ChatModelFailure
     * otherwise, carrying $estimate when the request may have been billed.
     *
     * @param array<string, string> $headers
     * @param array<string, mixed> $body
     * @return array<mixed>
     */
    private function post(string $url, array $headers, array $body, float $estimate): array
    {
        $started = microtime(true);
        $attempt = 0;

        while (true) {
            $attempt++;
            $left = self::TOTAL_SECONDS - (microtime(true) - $started);
            $timeout = max(1.0, min((float) self::ATTEMPT_SECONDS, $left));
            $retryAfter = null;
            $retry = false;
            $billed = false;

            try {
                $response = $this->client->post($url, [
                    'headers' => $headers, 'json' => $body, 'allow_redirects' => false,
                    'timeout' => $timeout, 'connect_timeout' => min(5.0, $timeout),
                ]);
                $status = $response->getStatusCode();
                if ($status < 200 || $status >= 300) {
                    // A redirect or an odd status: never followed, never billed.
                    throw new ChatModelFailure('provider request failed');
                }
                $data = json_decode((string) $response->getBody(), true, 64, JSON_THROW_ON_ERROR);
                if (! is_array($data)) {
                    throw new ChatModelFailure('provider reply unreadable', $estimate);
                }

                return $data;
            } catch (ChatModelFailure $e) {
                throw $e;
            } catch (ConnectException $e) {
                // Could not connect: nothing was sent, nothing billed. A timeout after connecting may have been.
                $retry = true;
                $billed = ($e->getHandlerContext()['errno'] ?? null) === 28
                    && ! preg_match('/connection timed out|resolving timed out|connect/i', $e->getMessage());
            } catch (RequestException $e) {
                $status = $e->getResponse()?->getStatusCode();
                $retry = $status === null || in_array($status, [408, 409, 429], true) || $status >= 500;
                $billed = $status === null || $status >= 500;
                $retryAfter = $e->getResponse()?->getHeaderLine('Retry-After');
            } catch (\JsonException) {
                throw new ChatModelFailure('provider reply unreadable', $estimate);
            } catch (\Throwable) {
                throw new ChatModelFailure('provider request failed');
            }

            if ($retry && $attempt === 1) {
                $wait = is_string($retryAfter) && is_numeric($retryAfter)
                    ? min(self::MAX_RETRY_AFTER, max(0.0, (float) $retryAfter)) : self::RETRY_DELAY;
                if (self::TOTAL_SECONDS - (microtime(true) - $started) - $wait >= self::MIN_RETRY_SECONDS) {
                    if ($wait > 0) {
                        usleep((int) ($wait * 1_000_000));
                    }
                    continue;
                }
            }

            throw new ChatModelFailure('provider request failed', $billed ? $estimate : 0.0);
        }
    }

    /**
     * What a call that may have been billed but reported no usage is charged: the text sent at about four
     * characters a token, plus the whole answer allowance, at the configured prices (US-only multiplier included).
     *
     * @param list<array{role: string, content: string}> $messages
     */
    private function estimate(string $system, array $messages, int $maxTokens, bool $anthropic): float
    {
        $chars = mb_strlen($system);
        foreach ($messages as $message) {
            $chars += mb_strlen((string) ($message['content'] ?? ''));
        }
        $multiplier = $anthropic && $this->option('us_only') === '1' ? self::US_ONLY_MULTIPLIER : 1.0;

        return (ceil($chars / 4) * (float) $this->option('input_price') + $maxTokens * (float) $this->option('output_price'))
            * $multiplier / 1_000_000;
    }
}

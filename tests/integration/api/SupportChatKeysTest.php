<?php

/*
 * This file is part of linkrobins/support.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace LinkRobins\Support\Tests\integration\api;

use Flarum\Settings\Event\Deserializing;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Events\Dispatcher;
use LinkRobins\Support\Ai\ProviderChatModel;
use LinkRobins\Support\Ai\ProviderKeys;
use PHPUnit\Framework\Attributes\Test;

/**
 * Provider keys on any host: sealed with the master key when there is one, kept as entered when there is not,
 * never sent back to the admin page, and a `sealed:` value from the Link Robins services extension is opened.
 */
class SupportChatKeysTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    public function setUp(): void
    {
        parent::setUp();
        $this->extension('linkrobins-support');
        putenv('SUPPORT_CHAT_MASTER_KEY');
        putenv('SUPPORT_CHAT_ANTHROPIC_KEY');
        putenv('SUPPORT_CHAT_OPENAI_KEY');
    }

    protected function tearDown(): void
    {
        putenv('SUPPORT_CHAT_MASTER_KEY');
        putenv('SUPPORT_CHAT_ANTHROPIC_KEY');
        parent::tearDown();
    }

    private function save(string $provider, string $key, bool $remove = false): int
    {
        return $this->send($this->request('POST', '/api/linkrobins-support-chat-key', [
            'authenticatedAs' => 1, 'json' => ['provider' => $provider, 'key' => $key, 'remove' => $remove],
        ]))->getStatusCode();
    }

    private function stored(string $provider): ?string
    {
        $v = $this->database()->table('settings')->where('key', 'linkrobins-support.chat_secret_' . $provider)->value('value');

        return $v === null ? null : (string) $v;
    }

    private function keys(): ProviderKeys
    {
        return $this->app()->getContainer()->make(ProviderKeys::class);
    }

    /** @return array<string, mixed> what the admin page is given */
    private function adminSettings(): array
    {
        $settings = $this->app()->getContainer()->make(\Flarum\Settings\SettingsRepositoryInterface::class)->all();
        $this->app()->getContainer()->make(Dispatcher::class)->dispatch(new Deserializing($settings));

        return $settings;
    }

    #[Test]
    public function without_a_master_key_the_key_is_saved_as_entered(): void
    {
        $this->assertSame(204, $this->save('openai', 'sk-test-plain-key'));

        $this->assertSame('sk-test-plain-key', $this->stored('openai'));
        $this->assertSame('sk-test-plain-key', $this->keys()->get('openai'));
        $this->assertSame('stored', $this->keys()->source('openai'));
    }

    #[Test]
    public function with_a_master_key_the_key_is_encrypted_and_read_back(): void
    {
        putenv('SUPPORT_CHAT_MASTER_KEY=' . base64_encode(random_bytes(32)));

        $this->assertSame(204, $this->save('openai', 'sk-test-sealed-key'));

        $this->assertStringStartsWith('enc:', (string) $this->stored('openai'));
        $this->assertStringNotContainsString('sk-test-sealed-key', (string) $this->stored('openai'));
        $this->assertSame('sk-test-sealed-key', $this->keys()->get('openai'));

        putenv('SUPPORT_CHAT_MASTER_KEY');
        $this->assertSame('', $this->keys()->get('openai'), 'an encrypted key cannot be read without the master key');
    }

    #[Test]
    public function the_environment_key_wins_and_a_removal_leaves_it(): void
    {
        $this->save('anthropic', 'sk-ant-stored');
        putenv('SUPPORT_CHAT_ANTHROPIC_KEY=sk-ant-env');

        $this->assertSame('sk-ant-env', $this->keys()->get('anthropic'));
        $this->assertSame('env', $this->keys()->source('anthropic'));

        $this->assertSame(204, $this->save('anthropic', '', true));
        $this->assertNull($this->stored('anthropic'));
        $this->assertSame('sk-ant-env', $this->keys()->get('anthropic'));
    }

    #[Test]
    public function a_stored_key_can_be_removed(): void
    {
        $this->save('openai', 'sk-test-plain-key');
        $this->assertSame(204, $this->save('openai', '', true));

        $this->assertNull($this->stored('openai'));
        $this->assertNull($this->keys()->source('openai'));
    }

    #[Test]
    public function the_admin_page_learns_only_whether_a_key_is_set(): void
    {
        $this->save('openai', 'sk-test-plain-key');
        putenv('SUPPORT_CHAT_ANTHROPIC_KEY=sk-ant-env');

        $settings = $this->adminSettings();

        $this->assertSame('stored', $settings['linkrobins-support.chat_key_state_openai']);
        $this->assertSame('env', $settings['linkrobins-support.chat_key_state_anthropic']);
        $this->assertSame('', $settings['linkrobins-support.chat_key_state_gemini']);
        foreach (ProviderKeys::PROVIDERS as $provider) {
            $this->assertArrayNotHasKey('linkrobins-support.chat_secret_' . $provider, $settings);
        }
        $this->assertStringNotContainsString('sk-test-plain-key', json_encode($settings));
        $this->assertStringNotContainsString('sk-ant-env', json_encode($settings));
    }

    #[Test]
    public function a_sealed_value_from_the_services_extension_is_opened_when_it_is_installed(): void
    {
        require_once __DIR__ . '/FakeSecrets.php';

        $this->setting('linkrobins-support.chat_secret_anthropic', 'sealed:abc123');

        $this->assertSame('sk-ant-from-services', $this->keys()->get('anthropic'));
        $this->assertSame('stored', $this->keys()->source('anthropic'));
        $this->assertStringNotContainsString('sealed:abc123', json_encode($this->adminSettings()));
    }

    #[Test]
    public function a_sealed_value_that_cannot_be_opened_is_no_key(): void
    {
        require_once __DIR__ . '/FakeSecrets.php';

        $this->setting('linkrobins-support.chat_secret_anthropic', 'sealed:broken');

        $this->assertSame('', $this->keys()->get('anthropic'));
        $this->assertNull($this->keys()->source('anthropic'));
    }

    #[Test]
    public function a_sealed_value_without_the_services_extension_is_never_sent_as_a_key(): void
    {
        $this->setting('linkrobins-support.chat_secret_anthropic', 'sealed:abc123');

        $this->assertSame('', $this->keys()->get('anthropic'));
    }

    #[Test]
    public function an_anthropic_key_is_cleaned_of_what_a_paste_leaves_behind(): void
    {
        $this->setting('linkrobins-support.chat_secret_anthropic', "  \"sk-ant-abc_123-x\"\n ");

        $this->assertSame('sk-ant-abc_123-x', $this->keys()->get('anthropic'));
    }

    #[Test]
    public function the_admin_page_is_told_what_is_missing_for_replies(): void
    {
        foreach (['ai' => '1', 'provider' => 'anthropic', 'model' => 'claude-haiku-5-5'] as $k => $v) {
            $this->setting('linkrobins-support.chat_' . $k, $v);
        }

        $this->assertSame('key,prices', $this->adminSettings()['linkrobins-support.chat_missing']);
    }

    #[Test]
    public function nothing_is_missing_once_key_model_and_prices_are_set(): void
    {
        foreach (['ai' => '1', 'provider' => 'anthropic', 'model' => 'claude-haiku-5-5', 'input_price' => '0.10', 'output_price' => '0.50'] as $k => $v) {
            $this->setting('linkrobins-support.chat_' . $k, $v);
        }
        $this->setting('linkrobins-support.chat_secret_anthropic', 'sk-ant-abc');

        $this->assertSame('', $this->adminSettings()['linkrobins-support.chat_missing']);
        $this->assertTrue($this->app()->getContainer()->make(ProviderChatModel::class)->available());
    }

    /**
     * @return array{0: array<string, mixed>, 1: array{request: \Psr\Http\Message\RequestInterface}[]}
     */
    private function callAnthropic(array $settings): array
    {
        foreach (['ai' => '1', 'provider' => 'anthropic', 'model' => 'claude-haiku-5-5', 'input_price' => '0.10', 'output_price' => '0.50'] + $settings as $k => $v) {
            $this->setting('linkrobins-support.chat_' . $k, $v);
        }
        putenv('SUPPORT_CHAT_ANTHROPIC_KEY=sk-ant-test');

        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], json_encode([
            'content' => [['type' => 'thinking', 'thinking' => ''], ['type' => 'text', 'text' => 'Hello']],
            'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => 1000, 'output_tokens' => 200, 'cache_read_input_tokens' => 4000, 'cache_creation_input_tokens' => 800],
        ]))]));
        $stack->push(Middleware::history($history));
        $container = $this->app()->getContainer();
        $container->instance(Client::class, new Client(['handler' => $stack]));
        $result = $container->make(ProviderChatModel::class)->complete('System', [['role' => 'user', 'content' => 'Q']], 600);

        return [['text' => $result->text, 'cost' => $result->costUsd, 'body' => json_decode((string) $history[0]['request']->getBody(), true)], $history];
    }

    #[Test]
    public function anthropic_options_are_off_unless_set(): void
    {
        [$r] = $this->callAnthropic([]);

        $this->assertSame('Hello', $r['text'], 'a thinking block before the text is skipped');
        $this->assertArrayNotHasKey('output_config', $r['body']);
        $this->assertArrayNotHasKey('inference_geo', $r['body']);
        // 1000 in, 4000 cache read at a tenth, 800 cache write at 1.25x, 200 out; no US-only multiplier.
        $this->assertEqualsWithDelta((1000 * 0.10 + 4000 * 0.10 * 0.1 + 800 * 0.10 * 1.25 + 200 * 0.50) / 1_000_000, $r['cost'], 1e-12);
    }

    #[Test]
    public function effort_and_us_only_are_sent_and_priced_like_the_site(): void
    {
        [$r] = $this->callAnthropic(['effort' => 'low', 'us_only' => '1']);

        $this->assertSame(['effort' => 'low'], $r['body']['output_config']);
        $this->assertSame('us', $r['body']['inference_geo']);
        $this->assertEqualsWithDelta((1000 * 0.10 + 4000 * 0.10 * 0.1 + 800 * 0.10 * 1.25 + 200 * 0.50) * 1.1 / 1_000_000, $r['cost'], 1e-12);
    }

    #[Test]
    public function an_unknown_effort_is_not_sent(): void
    {
        [$r] = $this->callAnthropic(['effort' => 'turbo']);

        $this->assertArrayNotHasKey('output_config', $r['body']);
    }

    #[Test]
    public function the_options_never_reach_another_provider(): void
    {
        putenv('SUPPORT_CHAT_OPENAI_KEY=sk-openai');
        foreach (['ai' => '1', 'provider' => 'openai', 'model' => 'demo', 'input_price' => '2', 'output_price' => '4', 'effort' => 'low', 'us_only' => '1'] as $k => $v) {
            $this->setting('linkrobins-support.chat_' . $k, $v);
        }
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], json_encode([
            'choices' => [['message' => ['content' => 'Hi'], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 20],
        ]))]));
        $stack->push(Middleware::history($history));
        $container = $this->app()->getContainer();
        $container->instance(Client::class, new Client(['handler' => $stack]));
        $result = $container->make(ProviderChatModel::class)->complete('S', [['role' => 'user', 'content' => 'Q']], 600);

        $body = json_decode((string) $history[0]['request']->getBody(), true);
        $this->assertArrayNotHasKey('output_config', $body);
        $this->assertArrayNotHasKey('inference_geo', $body);
        $this->assertEqualsWithDelta(0.00028, $result->costUsd, 1e-12);
    }
    /** @return array{0: int, 1: array<string, mixed>|null} */
    private function chatStatus(?int $actor): array
    {
        $response = $this->send($this->request('GET', '/api/linkrobins-support-chat-status', $actor ? ['authenticatedAs' => $actor] : []));

        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true)];
    }

    #[Test]
    public function the_chat_status_follows_a_saved_key_without_a_reload(): void
    {
        foreach (['provider' => 'openai', 'model' => 'demo', 'input_price' => '2', 'output_price' => '4'] as $k => $v) {
            $this->setting('linkrobins-support.chat_' . $k, $v);
        }

        [$code, $before] = $this->chatStatus(1);
        $this->assertSame(200, $code);
        $this->assertSame(['key'], $before['missing']);
        $this->assertSame('', $before['keyStates']['openai']);

        $this->save('openai', 'sk-test-plain-key');

        [, $after] = $this->chatStatus(1);
        $this->assertSame([], $after['missing']);
        $this->assertSame('stored', $after['keyStates']['openai']);
        $this->assertStringNotContainsString('sk-test-plain-key', json_encode($after));
    }

    #[Test]
    public function only_admins_can_read_the_chat_status(): void
    {
        $this->prepareDatabase(['users' => [$this->normalUser()]]);

        $this->assertSame(403, $this->chatStatus(null)[0]);
        $this->assertSame(403, $this->chatStatus(2)[0]);
    }
}

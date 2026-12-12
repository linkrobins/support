<?php

namespace LinkRobins\Support\Tests\integration\api;

use Flarum\Testing\integration\TestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use LinkRobins\Support\Ai\ChatModelFailure;
use LinkRobins\Support\Ai\ProviderChatModel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class SupportChatProviderTest extends TestCase
{
    public function setUp(): void
    {
        parent::setUp();
        $this->extension('linkrobins-support');
        putenv('SUPPORT_CHAT_MASTER_KEY='.base64_encode(random_bytes(32)));
    }

    #[Test]
    public function disabled_by_default(): void
    {
        $response = $this->send($this->request('POST', '/api/linkrobins-support-chat', ['authenticatedAs' => 1]));
        $this->assertSame(404, $response->getStatusCode());
    }

    #[Test]
    public function guests_need_explicit_access_and_cannot_write_keys(): void
    {
        $this->setting('linkrobins-support.chat_enabled', '1');
        foreach (['chat' => 404, 'chat-key' => 403] as $route => $status) {
            $request = $this->request('POST', '/api/linkrobins-support-'.$route)->withAttribute('bypassCsrfToken', true);
            $this->assertSame($status, $this->send($request)->getStatusCode());
        }
    }

    public static function providers(): array
    {
        return [
            ['anthropic', 'api.anthropic.com'],
            ['openai', 'api.openai.com'],
            ['gemini', 'generativelanguage.googleapis.com'],
            ['compatible', 'example.org'],
        ];
    }

    #[Test]
    #[DataProvider('providers')]
    public function request_and_key_lifecycle(string $provider, string $host): void
    {
        putenv('SUPPORT_CHAT_'.strtoupper($provider).'_KEY');
        putenv('SUPPORT_CHAT_COMPATIBLE_URL=https://example.org/v1/chat/completions');
        foreach (['ai' => '1', 'provider' => $provider, 'model' => 'demo', 'input_price' => '2', 'output_price' => '4'] as $name => $value) {
            $this->setting('linkrobins-support.chat_'.$name, $value);
        }
        $container = $this->app()->getContainer();
        $key = bin2hex(random_bytes(20));
        $save = fn ($value) => $this->send($this->request('POST', '/api/linkrobins-support-chat-key', [
            'authenticatedAs' => 1, 'json' => ['provider' => $provider, 'key' => $value, 'remove' => $value === ''],
        ]));
        $this->assertSame(204, $save($key)->getStatusCode());
        $stored = $this->database()->table('settings')->where('key', 'linkrobins-support.chat_secret_'.$provider)->value('value');
        $this->assertStringNotContainsString($key, $stored);
        $anthropic = $provider === 'anthropic';
        $reply = $anthropic ? [
            'content' => [['type' => 'text', 'text' => 'Hello']], 'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => 100, 'output_tokens' => 20],
        ] : [
            'choices' => [['message' => ['content' => 'Hello'], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 20],
        ];
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], json_encode($reply)), new Response(302, ['Location' => 'https://example.net/']),
        ]));
        $stack->push(Middleware::history($history));
        $container->instance(Client::class, new Client(['handler' => $stack]));
        $model = $container->make(ProviderChatModel::class);
        $messages = [['role' => 'user', 'content' => 'Question']];
        $result = $model->complete('Instructions', $messages, 600);
        $this->assertSame('Hello', $result->text);
        $this->assertSame(0.00028, $result->costUsd);
        $request = $history[0]['request'];
        $this->assertSame($host, $request->getUri()->getHost());
        $this->assertSame($anthropic ? $key : 'Bearer '.$key, $request->getHeaderLine($anthropic ? 'x-api-key' : 'Authorization'));
        $this->assertStringNotContainsString($key, (string) $request->getBody());
        try {
            $model->complete('Instructions', $messages, 600);
            $this->fail('Redirect was accepted');
        } catch (ChatModelFailure $e) {
            $this->assertStringNotContainsString($key, $e->getMessage());
            $this->assertCount(2, $history);
        }
        $this->assertSame(204, $save('')->getStatusCode());
        $this->assertFalse($model->available());
    }

    #[Test]
    public function tag_search_uses_the_visible_opening_post_without_wiki(): void
    {
        $this->extension('flarum-tags');
        $this->setting('linkrobins-support.chat_tags', 'general');
        $this->setting('linkrobins-support.chat_enabled', '1');
        $this->prepareDatabase([
            'discussions' => [['id' => 20, 'title' => 'Garden guide', 'slug' => 'garden-guide', 'created_at' => '2025-01-01 00:00:00', 'user_id' => 1]],
            'posts' => [['id' => 21, 'discussion_id' => 20, 'number' => 1, 'user_id' => 1, 'type' => 'comment', 'content' => '<t>Plant basil</t>', 'created_at' => '2025-01-01 00:00:00']],
            'discussion_tag' => [['discussion_id' => 20, 'tag_id' => 1]],
        ]);
        $this->app();
        $this->database()->table('discussions')->where('id', 20)->update(['first_post_id' => 21]);
        $search = fn () => $this->app()->getContainer()->make(\LinkRobins\Support\Knowledge\KnowledgeSearch::class)
            ->search('basil', \Flarum\User\User::findOrFail(1));
        $this->assertSame('Garden guide', $search()[0]['title']);
        $this->database()->table('posts')->where('id', 21)->update(['hidden_at' => '2025-02-01 00:00:00']);
        $this->assertSame([], $search());
    }
}

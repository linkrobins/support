<?php

/*
 * This file is part of linkrobins/support.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace LinkRobins\Support\Tests\integration\api;

use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use LinkRobins\Support\Ai\ChatCompletion;
use LinkRobins\Support\Ai\ChatModel;
use LinkRobins\Support\Extend\SupportChat;
use PHPUnit\Framework\Attributes\Test;

/** The sensitive-topic switches and extra words take effect on the chat, and the guidance line only appears when set. */
class SupportChatSensitiveSettingsTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private function boot(array $settings = []): void
    {
        $this->extension('linkrobins-support');
        $this->setting('linkrobins-support.chat_enabled', '1');
        $this->setting('linkrobins-support.chat_ai', '1');
        foreach ($settings as $k => $v) {
            $this->setting($k, $v);
        }
        $this->prepareDatabase(['users' => [$this->normalUser()]]);
    }

    /** @return array<string, mixed> */
    private function ask(string $question): array
    {
        $response = $this->send($this->request('POST', '/api/linkrobins-support-chat', [
            'authenticatedAs' => 2, 'json' => ['question' => $question],
        ]));
        $this->assertEquals(200, $response->getStatusCode());

        return json_decode((string) $response->getBody(), true)['data']['attributes'];
    }

    private function fake(): FakeChatModel
    {
        $fake = new FakeChatModel(fn () => new ChatCompletion('Sure.', 0.0));
        $this->app()->getContainer()->instance(ChatModel::class, $fake);

        return $fake;
    }

    #[Test]
    public function every_group_is_on_by_default(): void
    {
        $this->boot();

        $this->assertTrue($this->ask('I want a refund')['sensitive']);
        $this->assertTrue($this->ask('reset my password')['sensitive']);
        $this->assertTrue($this->ask('delete my account')['sensitive']);
    }

    #[Test]
    public function a_switched_off_group_reaches_the_model_and_the_others_do_not(): void
    {
        FakeContextSource::$items = [['title' => 'Plans', 'path' => '/plans', 'content' => 'Refund policy: ask within 30 days.']];
        $this->extend((new SupportChat())->contextSource(FakeContextSource::class));
        $this->boot(['linkrobins-support.chat_sensitive_payments' => '0']);
        $fake = $this->fake();

        $a = $this->ask('what is the refund policy');
        $this->assertFalse($a['sensitive']);
        $this->assertCount(1, $fake->calls);
        $this->assertSame('Sure.', $a['aiAnswer']);

        $this->assertTrue($this->ask('reset my password')['sensitive']);
        $this->assertCount(1, $fake->calls, 'a group still on never calls the model');
    }

    #[Test]
    public function extra_words_hand_the_question_to_a_person(): void
    {
        $this->boot(['linkrobins-support.chat_sensitive_extra' => "warranty claim\nlawyer"]);
        $fake = $this->fake();

        $this->assertTrue($this->ask('How do I start a Warranty Claim?')['sensitive']);
        $this->assertTrue($this->ask('my lawyer wrote')['sensitive']);
        $this->assertFalse($this->ask('how do I post a reply')['sensitive']);
        $this->assertSame([], $fake->calls);
    }

    #[Test]
    public function the_guidance_line_is_left_out_when_blank_and_kept_when_set(): void
    {
        FakeContextSource::$items = [['title' => 'Guide', 'path' => '/guide', 'content' => 'About galleries.']];
        $this->extend((new SupportChat())->contextSource(FakeContextSource::class));
        $this->boot(['linkrobins-support.chat_instructions' => '   ']);
        $fake = $this->fake();

        $this->ask('galleries');
        $this->assertStringNotContainsString('Forum guidance:', $fake->calls[0]['system']);

        $this->setting('linkrobins-support.chat_instructions', 'We are a garden club.');
        $this->app()->getContainer()->make(\Flarum\Settings\SettingsRepositoryInterface::class)->set('linkrobins-support.chat_instructions', 'We are a garden club.');
        $this->ask('galleries');
        $this->assertStringContainsString("Forum guidance: We are a garden club.", $fake->calls[1]['system']);
    }
}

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
use PHPUnit\Framework\Attributes\Test;

/**
 * The support extension must boot and answer when the wiki extension is not
 * enabled: the chat simply has no articles and offers a ticket.
 */
class SupportChatWithoutWikiTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    public function setUp(): void
    {
        parent::setUp();

        // Only support: the wiki's tables do not exist in this database.
        $this->extension('linkrobins-support');
        $this->setting('linkrobins-support.chat_enabled', '1');
        $this->setting('linkrobins-support.chat_guests', '1');

        $this->prepareDatabase([
            'users' => [
                $this->normalUser(), // id 2
            ],
        ]);
    }

    /** @return array<string, mixed> */
    private function ask(string $question): array
    {
        $response = $this->send(
            $this->request('POST', '/api/linkrobins-support-chat', [
                'authenticatedAs' => 2,
                'json' => ['question' => $question],
            ])
        );

        $this->assertEquals(200, $response->getStatusCode());

        return json_decode((string) $response->getBody(), true)['data']['attributes'];
    }

    #[Test]
    public function a_question_finds_no_articles_but_can_open_a_ticket(): void
    {
        $attributes = $this->ask('how do I reply to a post');

        $this->assertFalse($attributes['sensitive']);
        $this->assertEquals([], $attributes['articles']);
        $this->assertTrue($attributes['canOpenTicket']);
    }

    #[Test]
    public function the_opening_suggestions_are_empty(): void
    {
        $this->assertEquals([], $this->ask('')['articles']);
    }

    #[Test]
    public function a_sensitive_question_is_still_handed_to_a_person(): void
    {
        $attributes = $this->ask('I want a refund');

        $this->assertTrue($attributes['sensitive']);
        $this->assertEquals([], $attributes['articles']);
    }

    #[Test]
    public function the_knowledge_endpoint_is_gone(): void
    {
        $response = $this->send($this->request('GET', '/api/linkrobins-support-knowledge', ['authenticatedAs' => 1]));

        $this->assertEquals(404, $response->getStatusCode());
    }
}

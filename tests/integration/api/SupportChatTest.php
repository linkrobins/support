<?php

/*
 * This file is part of linkrobins/support.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace LinkRobins\Support\Tests\integration\api;

use Carbon\Carbon;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * The support chat's local assistant: published wiki articles answer guests and
 * members, drafts never answer, and sensitive topics are handed to a person.
 */
class SupportChatTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('linkrobins-wiki', 'linkrobins-support');
        $this->setting('linkrobins-support.chat_enabled', '1');
        $this->setting('linkrobins-support.chat_guests', '1');

        $now = Carbon::now();

        $this->prepareDatabase([
            'users' => [
                $this->normalUser(), // id 2
            ],
            'linkrobins_wiki_categories' => [
                ['id' => 1, 'name' => 'Help', 'slug' => 'help', 'position' => 0, 'created_at' => $now, 'updated_at' => $now],
            ],
            'linkrobins_wiki_articles' => [
                [
                    'id' => 1,
                    'category_id' => 1,
                    'user_id' => 1,
                    'title' => 'Change your email address',
                    'slug' => 'change-email',
                    'content' => '<t>Open Settings, choose Email, and follow the confirmation link.</t>',
                    'faq' => json_encode([
                        ['question' => 'Where is the login box?', 'answer' => '<t>Top right, next to Sign Up.</t>'],
                    ]),
                    'position' => 1,
                    'is_draft' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'id' => 2,
                    'category_id' => 1,
                    'user_id' => 1,
                    'title' => 'Post a reply',
                    'slug' => null,
                    'content' => '<r><p>Click the <STRONG><s>**</s>reply box<e>**</e></STRONG> under a discussion and write your post.</p></r>',
                    'faq' => null,
                    'position' => 2,
                    'is_draft' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'id' => 3,
                    'category_id' => 1,
                    'user_id' => 1,
                    'title' => 'Post a poll',
                    'slug' => 'post-poll',
                    'content' => '<t>Choose Poll when you start a discussion. A survey is a poll.</t>',
                    'faq' => null,
                    'position' => 3,
                    'is_draft' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                [
                    'id' => 4,
                    'category_id' => 1,
                    'user_id' => 1,
                    'title' => 'Archived tips',
                    'slug' => 'archived-tips',
                    'content' => '<t>Old advice about avatars.</t>',
                    'faq' => null,
                    'position' => 4,
                    'is_draft' => 0,
                    'deleted_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            ],
        ]);
    }

    /** @return array{int, mixed} */
    private function ask(string $question, ?int $actor = null): array
    {
        $options = [];
        if ($actor !== null) {
            $options['authenticatedAs'] = $actor;
        }

        $options['json'] = ['question' => $question];
        $request = $this->request('POST', '/api/linkrobins-support-chat', $options);

        // A guest has no remembered login, so the test request carries no
        // CSRF token. The browser sends the guest session token; bypass it
        // here, the same way Flarum's own unauthenticated POST tests do.
        if ($actor === null) {
            $request = $request->withAttribute('bypassCsrfToken', true);
        }

        $response = $this->send($request);

        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true)];
    }

    /** @return array<string, mixed> */
    private function attributes(array $body): array
    {
        return $body['data']['attributes'];
    }

    #[Test]
    public function a_guest_gets_an_article_answer_without_a_ticket(): void
    {
        [$status, $body] = $this->ask('how do I reply to a post');

        $this->assertEquals(200, $status);
        $attributes = $this->attributes($body);
        $this->assertFalse($attributes['sensitive']);
        $this->assertTrue($attributes['isGuest']);
        $this->assertFalse($attributes['canOpenTicket']);
        $this->assertEquals('Post a reply', $attributes['articles'][0]['title']);
    }

    #[Test]
    public function a_member_gets_an_article_and_ticket_permission_from_the_chat(): void
    {
        [, $body] = $this->ask('how do I reply to a post', 2);

        $attributes = $this->attributes($body);
        $this->assertTrue($attributes['canOpenTicket']);
        $this->assertFalse($attributes['isGuest']);
        $this->assertEquals('Post a reply', $attributes['articles'][0]['title']);
    }

    #[Test]
    public function account_detail_changes_are_handed_to_a_person(): void
    {
        foreach ([
            'how do I change my email',
            'update my email address',
            'I need to change my username',
            'how can I change my display name',
            'change the phone number on my account',
            'update my address',
            'how do I change the name on my account',
            'does my email address need to change',
            'my email address needs to be changed',
        ] as $question) {
            [, $body] = $this->ask($question);
            $attributes = $this->attributes($body);

            $this->assertTrue($attributes['sensitive'], $question);
            $this->assertEquals([], $attributes['articles'], $question);
        }
    }

    #[Test]
    public function a_draft_never_answers(): void
    {
        // "survey" appears only in the draft article's text.
        [, $body] = $this->ask('how do I create a survey');

        $attributes = $this->attributes($body);
        $this->assertFalse($attributes['sensitive']);
        $this->assertEquals([], $attributes['articles']);
    }

    #[Test]
    public function refunds_and_billing_are_handed_to_a_person(): void
    {
        foreach ([
            'I want a refund',
            'I want my money back',
            'why was I charged twice',
            'why do I see two charges',
            'I was billed twice',
            'I paid twice',
            'how do I pay',
            'I am refunding my order',
            'I was invoiced',
            'my card was declined',
            'are there any fees',
            'cancel my subscription',
            'I forgot my password',
        ] as $question) {
            [, $body] = $this->ask($question);
            $attributes = $this->attributes($body);

            $this->assertTrue($attributes['sensitive'], $question);
            $this->assertEquals([], $attributes['articles'], $question);
        }
    }

    #[Test]
    public function account_security_questions_are_handed_to_a_person(): void
    {
        foreach ([
            'someone hacked my account',
            "I'm locked out",
            'how do I reset MFA',
            'how do I set up the authenticator app',
            'two-step verification',
            '2-step verification',
            'I did not get my verification code',
            'my security code',
            'I need a login code',
        ] as $question) {
            [, $body] = $this->ask($question);
            $attributes = $this->attributes($body);

            $this->assertTrue($attributes['sensitive'], $question);
            $this->assertEquals([], $attributes['articles'], $question);
        }
    }

    #[Test]
    public function account_removal_questions_are_handed_to_a_person(): void
    {
        foreach ([
            'deactivate my account',
            'remove my account',
            'account deletion',
            'membership cancellation',
        ] as $question) {
            [, $body] = $this->ask($question);
            $attributes = $this->attributes($body);

            $this->assertTrue($attributes['sensitive'], $question);
            $this->assertEquals([], $attributes['articles'], $question);
        }
    }

    #[Test]
    public function a_deleted_article_never_answers(): void
    {
        [, $body] = $this->ask('tell me about avatars');

        $this->assertEquals([], $this->attributes($body)['articles']);
    }

    #[Test]
    public function an_article_links_to_its_wiki_page_and_shows_plain_text(): void
    {
        [, $body] = $this->ask('how do I reply to a post');

        $article = $this->attributes($body)['articles'][0];
        $this->assertEquals('2', $article['id']);
        $this->assertEquals('/wiki/2', $article['path']);
        $this->assertEquals('Click the reply box under a discussion and write your post.', $article['content']);

        [, $body] = $this->ask('where is the confirmation link');
        $this->assertEquals('/wiki/change-email', $this->attributes($body)['articles'][0]['path']);
    }

    #[Test]
    public function the_faq_field_is_searched_and_answers(): void
    {
        [, $body] = $this->ask('where is the login box');

        $article = $this->attributes($body)['articles'][0];
        $this->assertEquals('Change your email address', $article['title']);
        $this->assertEquals('Top right, next to Sign Up.', $article['content']);
    }

    #[Test]
    public function an_unknown_question_returns_no_articles(): void
    {
        [, $body] = $this->ask('xyzzy plugh');

        $attributes = $this->attributes($body);
        $this->assertFalse($attributes['sensitive']);
        $this->assertEquals([], $attributes['articles']);
    }

    #[Test]
    public function an_empty_question_lists_published_articles_by_position(): void
    {
        [, $body] = $this->ask('');

        $titles = array_map(fn ($article) => $article['title'], $this->attributes($body)['articles']);

        $this->assertEquals(['Change your email address', 'Post a reply'], $titles);
    }
}

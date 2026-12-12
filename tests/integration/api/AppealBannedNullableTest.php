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
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

/**
 * flarum/gdpr anonymizes an account by setting every users column it does not
 * know to NULL. support_appeal_banned must accept that, and NULL must read as
 * "not appeal-banned" everywhere, including the admin user filter.
 */
class AppealBannedNullableTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('linkrobins-support');

        $this->prepareDatabase([
            'users' => [
                $this->normalUser(), // id 2, not banned
                ['id' => 3, 'username' => 'banned', 'email' => 'banned@machine.local', 'is_email_confirmed' => 1, 'password' => 'too-obscure', 'support_appeal_banned' => true],
                ['id' => 4, 'username' => 'anonymized', 'email' => 'anon@machine.local', 'is_email_confirmed' => 1, 'password' => 'too-obscure', 'support_appeal_banned' => null],
            ],
        ]);
    }

    private function ids(string $value): array
    {
        $response = $this->send($this->request('GET', '/api/users', ['authenticatedAs' => 1])
            ->withQueryParams(['filter' => ['supportAppealBanned' => $value]]));

        $this->assertEquals(200, $response->getStatusCode());

        $ids = array_map(fn ($u) => (int) $u['id'], json_decode($response->getBody()->getContents(), true)['data']);
        sort($ids);

        return $ids;
    }

    #[Test]
    public function an_anonymized_account_can_store_null()
    {
        $this->app();

        $user = User::query()->findOrFail(2);
        $user->setAttribute('support_appeal_banned', null);
        $user->save();

        $this->assertNull(User::query()->findOrFail(2)->getAttribute('support_appeal_banned'));
    }

    #[Test]
    public function the_banned_filter_leaves_out_null()
    {
        $this->assertEquals([3], $this->ids('1'));
    }

    #[Test]
    public function the_not_banned_filter_counts_null_as_not_banned()
    {
        $ids = $this->ids('0');

        $this->assertContains(4, $ids);
        $this->assertContains(2, $ids);
        $this->assertNotContains(3, $ids);
    }
}

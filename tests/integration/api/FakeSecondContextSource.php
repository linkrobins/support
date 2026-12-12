<?php

/*
 * This file is part of linkrobins/support.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace LinkRobins\Support\Tests\integration\api;

use Flarum\User\User;
use LinkRobins\Support\Chat\ContextSource;

/** A second source that always works, to show one failing source does not take the others down. */
class FakeSecondContextSource implements ContextSource
{
    public function items(string $question, User $actor, int $limit): array
    {
        return [['title' => 'Second post', 'path' => '/second', 'content' => 'Second source content about gardens.']];
    }
}

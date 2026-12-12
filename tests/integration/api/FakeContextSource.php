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

/** A context source that serves a fixed list, or throws, and remembers who asked what. */
class FakeContextSource implements ContextSource
{
    /** @var list<array{question: string, actor: int|null}> */
    public static array $calls = [];

    /** @var list<array<string, mixed>> */
    public static array $items = [];

    public static bool $throw = false;

    public function items(string $question, User $actor, int $limit): array
    {
        self::$calls[] = ['question' => $question, 'actor' => $actor->isGuest() ? null : (int) $actor->id];

        if (self::$throw) {
            throw new \RuntimeException('secret detail that must not be logged');
        }

        return self::$items;
    }
}

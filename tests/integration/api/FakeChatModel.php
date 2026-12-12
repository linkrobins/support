<?php

/*
 * This file is part of linkrobins/support.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace LinkRobins\Support\Tests\integration\api;

use LinkRobins\Support\Ai\ChatCompletion;
use LinkRobins\Support\Ai\ChatModel;

/** Stands in for the model and remembers what it was asked. */
final class FakeChatModel implements ChatModel
{
    /** @var list<array{system: string, messages: array, maxTokens: int}> */
    public array $calls = [];

    public function __construct(private $respond = null)
    {
    }

    public function available(): bool
    {
        return true;
    }

    public function complete(string $system, array $messages, int $maxTokens): ChatCompletion
    {
        $this->calls[] = ['system' => $system, 'messages' => $messages, 'maxTokens' => $maxTokens];

        return $this->respond ? ($this->respond)() : new ChatCompletion('A fake answer.', 0.0);
    }
}

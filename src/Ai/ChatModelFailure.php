<?php

namespace LinkRobins\Support\Ai;

/**
 * A call that produced no usable answer. The message is safe to log: it never holds the key,
 * the question or the answer. `costUsd` is what the call still cost (a refused or cut-off answer is billed).
 */
class ChatModelFailure extends \RuntimeException
{
    public function __construct(string $message, public readonly float $costUsd = 0.0)
    {
        parent::__construct($message);
    }
}

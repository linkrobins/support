<?php

namespace LinkRobins\Support\Ai;

/** A finished answer and what it cost, in estimated US dollars. */
final class ChatCompletion
{
    public function __construct(
        public readonly string $text,
        public readonly float $costUsd = 0.0,
    ) {
    }
}

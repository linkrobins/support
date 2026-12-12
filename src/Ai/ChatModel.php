<?php

namespace LinkRobins\Support\Ai;

interface ChatModel
{
    /** True only when a model can actually be called right now (provider enabled and a key set). */
    public function available(): bool;

    /**
     * @param list<array{role: string, content: string}> $messages alternating user / assistant, starting and ending with user
     * @throws ChatModelFailure for any failure (timeout, 4xx/5xx, refusal, cut-off or empty answer)
     */
    public function complete(string $system, array $messages, int $maxTokens): ChatCompletion;
}

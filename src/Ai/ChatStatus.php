<?php

namespace LinkRobins\Support\Ai;

/**
 * What the admin page may know about the chat's provider setup: where each
 * provider's key comes from ('env', 'stored' or '') and what the AI still
 * lacks. Never the keys themselves.
 */
final class ChatStatus
{
    public function __construct(private ProviderKeys $keys, private ProviderChatModel $model)
    {
    }

    /** @return array{keyStates: array<string, string>, missing: list<string>} */
    public function toArray(): array
    {
        $states = [];
        foreach (ProviderKeys::PROVIDERS as $provider) {
            $states[$provider] = (string) $this->keys->source($provider);
        }

        return ['keyStates' => $states, 'missing' => array_values($this->model->missing())];
    }
}

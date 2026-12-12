<?php

namespace LinkRobins\Support\Ai;

use Flarum\Settings\SettingsRepositoryInterface;

/** Keep credentials separate per provider. The encryption key never enters Flarum's settings. */
final class ProviderKeys
{
    public const PROVIDERS = ['anthropic', 'openai', 'gemini', 'compatible'];

    public function __construct(private SettingsRepositoryInterface $settings)
    {
    }

    private function master(): ?string
    {
        $key = base64_decode((string) getenv('SUPPORT_CHAT_MASTER_KEY'), true);

        return is_string($key) && strlen($key) === 32 && function_exists('sodium_crypto_secretbox') ? $key : null;
    }

    public function store(string $provider, string $value): bool
    {
        $name = 'linkrobins-support.chat_secret_'.$provider;
        if ($value === '') {
            $this->settings->delete($name);

            return true;
        }
        $master = $this->master();
        if ($master === null) {
            return false;
        }

        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $sealed = sodium_crypto_secretbox($value, $nonce, hash_hmac('sha256', $provider, $master, true));
        $this->settings->set($name, base64_encode($nonce.$sealed));

        return true;
    }

    public function get(string $provider): string
    {
        if (! in_array($provider, self::PROVIDERS, true)) {
            return '';
        }

        $env = trim((string) getenv('SUPPORT_CHAT_'.strtoupper($provider).'_KEY'));
        if ($env !== '') {
            return $env;
        }

        $master = $this->master();
        $raw = base64_decode((string) $this->settings->get('linkrobins-support.chat_secret_'.$provider), true);
        if ($master === null || ! is_string($raw) || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            return '';
        }

        $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return (string) sodium_crypto_secretbox_open(substr($raw, strlen($nonce)), $nonce, hash_hmac('sha256', $provider, $master, true));
    }
}

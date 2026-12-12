<?php

namespace LinkRobins\Support\Ai;

use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Container\Container;

/**
 * Provider credentials, one per provider.
 *
 * Where a key can come from, first match wins:
 *  1. The environment: SUPPORT_CHAT_<PROVIDER>_KEY.
 *  2. The setting `linkrobins-support.chat_secret_<provider>`, in one of three shapes:
 *     - `enc:` + base64 sealed with SUPPORT_CHAT_MASTER_KEY (what the admin panel writes when that variable is set);
 *     - `sealed:` + ... sealed by Link Robins' own services extension (opened through its Secrets class when that
 *       is installed, so a value can be moved over from a site that already has one);
 *     - anything else is the key itself, as most Flarum extensions keep theirs (what the admin panel writes when
 *       there is no master key).
 *
 * The stored value is never sent to the admin frontend: AdminPayload (see extend.php) swaps it for a marker that
 * only says whether a key is set and where it comes from.
 */
final class ProviderKeys
{
    public const PROVIDERS = ['anthropic', 'openai', 'gemini', 'compatible'];

    private const SECRETS = 'LinkRobins\\Services\\Secrets';

    public function __construct(private SettingsRepositoryInterface $settings)
    {
    }

    public static function settingName(string $provider): string
    {
        return 'linkrobins-support.chat_secret_' . $provider;
    }

    private function master(): ?string
    {
        $key = base64_decode((string) getenv('SUPPORT_CHAT_MASTER_KEY'), true);

        return is_string($key) && strlen($key) === 32 && function_exists('sodium_crypto_secretbox') ? $key : null;
    }

    public function store(string $provider, string $value): void
    {
        $name = self::settingName($provider);
        if ($value === '') {
            $this->settings->delete($name);

            return;
        }

        $master = $this->master();
        if ($master === null) {
            $this->settings->set($name, $value);

            return;
        }

        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $sealed = sodium_crypto_secretbox($value, $nonce, hash_hmac('sha256', $provider, $master, true));
        $this->settings->set($name, 'enc:' . base64_encode($nonce . $sealed));
    }

    /** Where the key in use comes from: 'env', 'stored' or null when there is none. */
    public function source(string $provider): ?string
    {
        if (! in_array($provider, ProviderKeys::PROVIDERS, true)) {
            return null;
        }
        if (trim((string) getenv('SUPPORT_CHAT_' . strtoupper($provider) . '_KEY')) !== '') {
            return 'env';
        }

        return $this->stored($provider) !== '' ? 'stored' : null;
    }

    public function get(string $provider): string
    {
        if (! in_array($provider, self::PROVIDERS, true)) {
            return '';
        }

        $env = trim((string) getenv('SUPPORT_CHAT_' . strtoupper($provider) . '_KEY'));

        return $env !== '' ? $env : $this->stored($provider);
    }

    private function stored(string $provider): string
    {
        $value = trim((string) $this->settings->get(self::settingName($provider)));

        if (str_starts_with($value, 'enc:')) {
            $key = $this->open($provider, substr($value, 4));
        } elseif (str_starts_with($value, 'sealed:')) {
            try {
                $key = class_exists(self::SECRETS) ? (string) Container::getInstance()->make(self::SECRETS)->open($value) : '';
            } catch (\Throwable) {
                $key = '';
            }
        } else {
            $key = $value;
        }

        // Anthropic keys are letters, digits, "_" and "-": drop what a paste leaves behind (quotes, newlines,
        // non-breaking spaces), as the site's own copy does. Other providers keep theirs, minus whitespace.
        $key = $provider === 'anthropic'
            ? preg_replace('/[^A-Za-z0-9_-]/', '', $key)
            : preg_replace('/[\s[:cntrl:]]/u', '', $key);

        return (string) $key;
    }

    private function open(string $provider, string $encoded): string
    {
        $master = $this->master();
        $raw = base64_decode($encoded, true);
        if ($master === null || ! is_string($raw) || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            return '';
        }

        $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return (string) sodium_crypto_secretbox_open(substr($raw, strlen($nonce)), $nonce, hash_hmac('sha256', $provider, $master, true));
    }
}

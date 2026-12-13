<?php

namespace LinkRobins\Support\Ai;

use Carbon\Carbon;
use Flarum\Settings\SettingsRepositoryInterface;

/**
 * Estimated spend in USD for the current calendar month, plus an optional daily cap per visitor
 * (the member, or the address for a guest).
 */
class ChatBudget
{
    public const BUDGET_KEY = 'linkrobins-support.chat_ai_budget_usd';
    public const SPEND_KEY  = 'linkrobins-support.chat_ai_spend';
    public const DEFAULT_USD = 5.0;
    public const VISITOR_KEY = 'linkrobins-support.chat_ai_visitor_daily_usd';
    public const VISITOR_DEFAULT_USD = 0.25;

    public function __construct(private SettingsRepositoryInterface $settings, private \Illuminate\Database\ConnectionInterface $db, private ?\Illuminate\Contracts\Cache\Repository $cache = null)
    {
    }

    public function limitUsd(): float
    {
        $raw = $this->settings->get(self::BUDGET_KEY);

        // Never set or left blank = the default; 0 turns the AI off. Same reading as the site's own copy.
        return $raw === null || trim((string) $raw) === '' ? self::DEFAULT_USD : (is_numeric($raw) && is_finite((float) $raw) ? max(0.0, (float) $raw) : 0.0);
    }

    public function spentUsd(): float
    {
        $data = json_decode((string) $this->db->table('settings')->where('key', self::SPEND_KEY)->value('value'), true);

        if (! is_array($data) || ($data['month'] ?? null) !== $this->month()) {
            return 0.0;
        }

        return is_numeric($data['usd'] ?? null) ? max(0.0, (float) $data['usd']) : 0.0;
    }

    /** The most one visitor can spend in a day; 0 = no per-visitor cap. */
    public function visitorLimitUsd(): float
    {
        $raw = $this->settings->get(self::VISITOR_KEY);

        return $raw === null || trim((string) $raw) === '' ? self::VISITOR_DEFAULT_USD : (is_numeric($raw) && is_finite((float) $raw) ? max(0.0, (float) $raw) : 0.0);
    }

    /** Estimated spend today (UTC) by one visitor. */
    public function visitorSpentUsd(string $visitor): float
    {
        return max(0, (int) $this->cache()->get($this->visitorKey($visitor), 0)) / 1_000_000;
    }

    /** Is there room for another answer this month, and for this visitor today? */
    public function hasRoom(?string $visitor = null): bool
    {
        if (! ($this->limitUsd() > 0 && $this->spentUsd() < $this->limitUsd())) {
            return false;
        }

        $cap = $this->visitorLimitUsd();

        return $visitor === null || $cap <= 0 || $this->visitorSpentUsd($visitor) < $cap;
    }

    public function record(float $usd, ?string $visitor = null): void
    {
        if (! is_finite($usd) || $usd <= 0) {
            return;
        }

        if ($visitor !== null) {
            // Whole millionths of a dollar, so the cache can add them atomically.
            $key = $this->visitorKey($visitor);
            $this->cache()->add($key, 0, 172800);
            $this->cache()->increment($key, (int) ceil($usd * 1_000_000));
        }

        // Serialize increments, including the first pair of replies in a new installation.
        // Never hold a database lock while waiting on a provider.
        $this->db->transaction(function () use ($usd) {
            $this->db->table('settings')->insertOrIgnore(['key' => self::SPEND_KEY, 'value' => '{}']);
            $row = $this->db->table('settings')->where('key', self::SPEND_KEY);
            $data = json_decode((string) $row->lockForUpdate()->value('value'), true);
            // A row that is not the expected object (hand-edited, truncated) counts as nothing spent yet.
            $month = $this->month();
            $previous = is_array($data) && ($data['month'] ?? null) === $month && is_numeric($data['usd'] ?? null)
                ? max(0.0, (float) $data['usd']) : 0.0;
            $row->update(['value' => json_encode([
                'month' => $month,
                'usd' => round($previous + $usd, 9),
            ], JSON_THROW_ON_ERROR)]);
        }, 3);
    }

    private function cache(): \Illuminate\Contracts\Cache\Repository
    {
        return $this->cache ??= resolve('cache.store');
    }

    private function visitorKey(string $visitor): string
    {
        return 'lr-support-chat-spend:' . Carbon::now('UTC')->format('Y-m-d') . ':' . hash('sha256', $visitor);
    }

    private function month(): string
    {
        return Carbon::now()->format('Y-m');
    }
}

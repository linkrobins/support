<?php

namespace LinkRobins\Support\Ai;

use Carbon\Carbon;
use Flarum\Settings\SettingsRepositoryInterface;

/** Estimated spend in USD for the current calendar month. */
class ChatBudget
{
    public const BUDGET_KEY = 'linkrobins-support.chat_ai_budget_usd';
    public const SPEND_KEY  = 'linkrobins-support.chat_ai_spend';
    public const DEFAULT_USD = 5.0;

    public function __construct(private SettingsRepositoryInterface $settings, private \Illuminate\Database\ConnectionInterface $db)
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

    /** Is there room for another answer this month? */
    public function hasRoom(): bool
    {
        return $this->limitUsd() > 0 && $this->spentUsd() < $this->limitUsd();
    }

    public function record(float $usd): void
    {
        if (! is_finite($usd) || $usd <= 0) {
            return;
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

    private function month(): string
    {
        return Carbon::now()->format('Y-m');
    }
}

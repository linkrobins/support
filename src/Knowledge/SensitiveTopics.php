<?php

namespace LinkRobins\Support\Knowledge;

use Flarum\Settings\SettingsRepositoryInterface;

/**
 * Topics the support chat must never answer on its own.
 *
 * A site owner reads every ticket, but a refund or an account-security
 * problem is not something an automated answer should touch: the customer is
 * owed a person, and the request may contain payment details. When one of
 * these matches, the chat offers to open a ticket (or to sign in) instead of
 * showing an article.
 *
 * Three groups of patterns, each with its own switch (all on by default), plus a free list of extra
 * words and phrases the site owner adds. Kept deliberately narrow. "Account" on its own is not sensitive; asking to
 * change its email or other details, or to cancel or delete it, is.
 */
class SensitiveTopics
{
    public const SETTING_PREFIX = 'linkrobins-support.chat_sensitive_';
    public const EXTRA_SETTING  = 'linkrobins-support.chat_sensitive_extra';
    public const MAX_EXTRA      = 100;
    public const MAX_EXTRA_LENGTH = 100;

    /**
     * Pattern groups, keyed by the name used in the setting `chat_sensitive_<group>`.
     *
     * @var array<string, list<string>>
     */
    public const GROUPS = [
        // Money: refunds, charges, invoices, plans, the plain wordings customers use ("money back", "billed",
        // "paid", "declined"), and card and bank details.
        'payments' => [
            '/\b(refund\w*|reimburs\w*|chargebacks?|disputes?|bill(?:s|ed|ing|ings)?|invoic(?:e|es|ed|ing)|payments?|pa(?:y|id|ying)|money\s+back|overcharg\w*|charged?|charges?|fees?|transactions?|pricing|subscriptions?|declin(?:e|es|ed|ing))\b/iu',
            '/\b(cards?|(credit|debit)\s+cards?|card\s+(number|details)|cvv|cvc|iban|bank\s+(account|transfer)|paypal|stripe|wise|venmo|cash\s+app)\b/iu',
        ],
        // Credentials, two-factor secrets and account-security worries.
        'security' => [
            '/\b(passwords?|passphrases?|two[-\s]?factor|2fa|mfa|authenticator|hack\w*|locked\s+out|(two|2)[-\s]?step|(verification|security|login)\s+codes?|one[-\s]?time\s+(code|password)|otp|recovery\s+codes?|api\s+keys?|access\s+tokens?)\b/iu',
        ],
        // Changing the details that identify an account, and acting on an account or personal data.
        'account' => [
            '/\b(change|update|edit|remove|add|verify|confirm|reset|switch)\b[^\n]{0,40}\b((e-?mail)(\s+address)?|username|display\s+name|phone(\s+number)?)\b/iu',
            '/\b(change|update|edit|remove|add|verify|confirm|reset|switch)\b[^\n]{0,40}\b((postal|home|shipping)\s+address|my\s+(postal\s+|home\s+|shipping\s+)?address)\b/iu',
            '/\b(change|update|edit|remove|add|verify|confirm|reset|switch)\b[^\n]{0,40}\b(my\s+(full\s+)?name|name\s+on\s+(my|the)\s+account|account\s+(details?|info|information|settings?)|profile\s+(details?|info|information|settings?))\b/iu',
            '/\b((e-?mail)(\s+address)?|username|display\s+name|phone(\s+number)?|(postal|home|shipping)\s+address|my\s+(postal\s+|home\s+|shipping\s+)?address|my\s+(full\s+)?name|name\s+on\s+(my|the)\s+account|account\s+(details?|info|information|settings?)|profile\s+(details?|info|information|settings?))\b[^\n]{0,40}\b(chang(?:e[sd]?|ing)|updat(?:e[sd]?|ing)|edit(?:s|ed|ing)?|remov(?:e[sd]?|ing)|add(?:s|ed|ing)?|verif(?:y|ies|ied|ying)|confirm(?:s|ed|ing)?|reset(?:s|ting)?|switch(?:es|ed|ing)?)\b/iu',
            '/\b(cancel|close|delete|terminate|suspend|deactivate|remove)\b[^\n]{0,40}\b(account|subscription|membership|plan)\b/iu',
            '/\b(account|membership|subscription)\s+(deletion|cancellation|deactivation)\b/iu',
            '/\b(gdpr|personal\s+data|data\s+(export|deletion)|delete\s+(my\s+)?data)\b/iu',
        ],
    ];

    public function __construct(private SettingsRepositoryInterface $settings)
    {
    }

    /** @return list<string> the groups that are switched on (a group never set is on) */
    public function enabledGroups(): array
    {
        $on = [];
        foreach (array_keys(self::GROUPS) as $group) {
            $value = $this->settings->get(self::SETTING_PREFIX . $group);
            if ($value === null || ! in_array((string) $value, ['', '0'], true)) {
                $on[] = $group;
            }
        }

        return $on;
    }

    /** @return list<string> the extra words and phrases, one per line in the setting */
    public function extraTerms(): array
    {
        $terms = [];
        foreach (preg_split('/\R/u', (string) $this->settings->get(self::EXTRA_SETTING)) ?: [] as $line) {
            $line = trim(preg_replace('/\s+/u', ' ', $line) ?? '');
            if ($line !== '' && mb_strlen($line) <= self::MAX_EXTRA_LENGTH && ! in_array(mb_strtolower($line), array_map('mb_strtolower', $terms), true)) {
                $terms[] = $line;
            }
        }

        return array_slice($terms, 0, self::MAX_EXTRA);
    }

    public function matches(string $text): bool
    {
        foreach ($this->enabledGroups() as $group) {
            foreach (self::GROUPS[$group] as $pattern) {
                if (preg_match($pattern, $text) === 1) {
                    return true;
                }
            }
        }

        foreach ($this->extraTerms() as $term) {
            // Whole words, case-insensitive, and the term is escaped: it is text, never a pattern.
            $words = implode('\s+', array_map(fn (string $w) => preg_quote($w, '/'), preg_split('/\s+/u', $term) ?: []));
            if (preg_match('/(?<![\p{L}\p{N}_])' . $words . '(?![\p{L}\p{N}_])/iu', $text) === 1) {
                return true;
            }
        }

        return false;
    }
}

<?php

namespace LinkRobins\Support\Knowledge;

/**
 * Topics the support chat must never answer on its own.
 *
 * A site owner reads every ticket, but a refund or an account-security
 * problem is not something an automated answer should touch: the customer is
 * owed a person, and the request may contain payment details. When one of
 * these matches, the chat offers to open a ticket (or to sign in) instead of
 * showing an article.
 *
 * Kept deliberately narrow. "Account" on its own is not sensitive; asking to
 * change its email or other details, or to cancel or delete it, is.
 */
class SensitiveTopics
{
    /** @var list<string> */
    private const PATTERNS = [
        // Money: refunds, charges, invoices, plans, and the plain wordings
        // customers use ("money back", "billed", "paid", "declined").
        '/\b(refund\w*|reimburs\w*|chargebacks?|disputes?|bill(?:s|ed|ing|ings)?|invoic(?:e|es|ed|ing)|payments?|pa(?:y|id|ying)|money\s+back|overcharg\w*|charged?|charges?|fees?|transactions?|pricing|subscriptions?|declin(?:e|es|ed|ing))\b/iu',
        // Card and bank details.
        '/\b(cards?|(credit|debit)\s+cards?|card\s+(number|details)|cvv|cvc|iban|bank\s+(account|transfer)|paypal|stripe|wise|venmo|cash\s+app)\b/iu',
        // Credentials, two-factor secrets and account-security worries.
        '/\b(passwords?|passphrases?|two[-\s]?factor|2fa|mfa|authenticator|hack\w*|locked\s+out|(two|2)[-\s]?step|(verification|security|login)\s+codes?|one[-\s]?time\s+(code|password)|otp|recovery\s+codes?|api\s+keys?|access\s+tokens?)\b/iu',
        // Changing the details that identify an account.
        '/\b(change|update|edit|remove|add|verify|confirm|reset|switch)\b[^\n]{0,40}\b((e-?mail)(\s+address)?|username|display\s+name|phone(\s+number)?)\b/iu',
        '/\b(change|update|edit|remove|add|verify|confirm|reset|switch)\b[^\n]{0,40}\b((postal|home|shipping)\s+address|my\s+(postal\s+|home\s+|shipping\s+)?address)\b/iu',
        '/\b(change|update|edit|remove|add|verify|confirm|reset|switch)\b[^\n]{0,40}\b(my\s+(full\s+)?name|name\s+on\s+(my|the)\s+account|account\s+(details?|info|information|settings?)|profile\s+(details?|info|information|settings?))\b/iu',
        // The same request with the detail first: "does my email address need to change?".
        '/\b((e-?mail)(\s+address)?|username|display\s+name|phone(\s+number)?|(postal|home|shipping)\s+address|my\s+(postal\s+|home\s+|shipping\s+)?address|my\s+(full\s+)?name|name\s+on\s+(my|the)\s+account|account\s+(details?|info|information|settings?)|profile\s+(details?|info|information|settings?))\b[^\n]{0,40}\b(chang(?:e[sd]?|ing)|updat(?:e[sd]?|ing)|edit(?:s|ed|ing)?|remov(?:e[sd]?|ing)|add(?:s|ed|ing)?|verif(?:y|ies|ied|ying)|confirm(?:s|ed|ing)?|reset(?:s|ting)?|switch(?:es|ed|ing)?)\b/iu',
        // Acting on an account or personal data.
        '/\b(cancel|close|delete|terminate|suspend|deactivate|remove)\b[^\n]{0,40}\b(account|subscription|membership|plan)\b/iu',
        '/\b(account|membership|subscription)\s+(deletion|cancellation|deactivation)\b/iu',
        '/\b(gdpr|personal\s+data|data\s+(export|deletion)|delete\s+(my\s+)?data)\b/iu',
    ];

    public static function matches(string $text): bool
    {
        foreach (self::PATTERNS as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return true;
            }
        }

        return false;
    }
}

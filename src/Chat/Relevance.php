<?php

namespace LinkRobins\Support\Chat;

/**
 * The keyword scoring the chat uses to rank wiki articles. A ContextSource may use the same one, so its items
 * rank the way the wiki's do.
 */
final class Relevance
{
    /** @var list<string> */
    public const STOPWORDS = [
        'the', 'and', 'for', 'with', 'that', 'this', 'from', 'have', 'has', 'had',
        'was', 'were', 'are', 'you', 'your', 'yours', 'our', 'ours', 'but', 'not',
        'can', 'could', 'would', 'should', 'will', 'shall', 'may', 'might', 'must',
        'how', 'what', 'when', 'where', 'which', 'who', 'why', 'does', 'did',
        'get', 'got', 'getting', 'into', 'about', 'there', 'here', 'they', 'them',
        'their', 'its', 'it', 'is', 'be', 'been', 'being', 'my', 'me', 'we', 'us',
        'a', 'an', 'to', 'of', 'in', 'on', 'at', 'by', 'as', 'or', 'if', 'so',
        'do', 'i', 'im', 'ive', 'dont', 'doesnt', 'cant', 'wont', 'please', 'help',
    ];

    /** "What's new", "any updates", "recent changes", "announcements" and the like. */
    private const WHATS_NEW = '/\b(what\W?s|whats|anything|any|latest|recent|new)\b.{0,30}\b(new|news|updates?|changes?|changed|announcements?|released?|releases?)\b'
        . '|\b(recent|latest|new)\s+(updates?|changes|announcements?|posts?|releases?|features?)\b'
        . '|\bannouncements?\b|\bchangelog\b|\bwhat\W?s\s+new\b|\bwhat\s+changed\b|\bwhat\s+is\s+new\b/iu';

    public static function asksWhatsNew(string $query): bool
    {
        return preg_match(self::WHATS_NEW, $query) === 1;
    }

    /**
     * @return list<string> the words of a question worth matching on (3+ letters, no stopwords, at most 12)
     */
    public static function tokens(string $query): array
    {
        $parts = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($query), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $tokens = [];

        foreach ($parts as $part) {
            if (mb_strlen($part) < 3 || in_array($part, self::STOPWORDS, true)) {
                continue;
            }
            if (! in_array($part, $tokens, true)) {
                $tokens[] = $part;
            }
        }

        return array_slice($tokens, 0, 12);
    }

    /**
     * How well a title, body and optional FAQ text fit a question: a phrase hit is a strong signal, then each
     * token in the title, FAQ and body.
     *
     * @param list<string>|null $tokens from tokens(); worked out when null
     */
    public static function score(string $title, string $text, string $query, ?array $tokens = null, string $faq = ''): int
    {
        $tokens ??= self::tokens($query);
        $title   = mb_strtolower($title);
        $content = mb_strtolower($text);
        $faq     = mb_strtolower($faq);
        $phrase  = mb_strtolower($query);

        $score = 0;

        if ($phrase !== '' && mb_strpos($title, $phrase) !== false) {
            $score += 12;
        }
        if ($phrase !== '' && mb_strpos($faq, $phrase) !== false) {
            $score += 10;
        }
        if ($phrase !== '' && mb_strpos($content, $phrase) !== false) {
            $score += 5;
        }

        foreach ($tokens as $token) {
            if (mb_strpos($title, $token) !== false) {
                $score += 4;
            }
            if (mb_strpos($faq, $token) !== false) {
                $score += 3;
            }
            if (mb_strpos($content, $token) !== false) {
                $score += 1;
            }
        }

        return $score;
    }
}

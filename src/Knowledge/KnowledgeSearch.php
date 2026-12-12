<?php

namespace LinkRobins\Support\Knowledge;

use Flarum\Extension\ExtensionManager;
use Flarum\Http\UrlGenerator;
use Flarum\User\User;
use Illuminate\Support\Collection;
use s9e\TextFormatter\Utils as TextFormatterUtils;

/**
 * Finds wiki articles for a support-chat question.
 *
 * Sources are optional. Match content locally before sending excerpts to a configured provider.
 */
class KnowledgeSearch
{
    public const MAX_ARTICLES = 3;
    public const MAX_QUERY    = 500;

    /** @var list<string> */
    private const STOPWORDS = [
        'the', 'and', 'for', 'with', 'that', 'this', 'from', 'have', 'has', 'had',
        'was', 'were', 'are', 'you', 'your', 'yours', 'our', 'ours', 'but', 'not',
        'can', 'could', 'would', 'should', 'will', 'shall', 'may', 'might', 'must',
        'how', 'what', 'when', 'where', 'which', 'who', 'why', 'does', 'did',
        'get', 'got', 'getting', 'into', 'about', 'there', 'here', 'they', 'them',
        'their', 'its', 'it', 'is', 'be', 'been', 'being', 'my', 'me', 'we', 'us',
        'a', 'an', 'to', 'of', 'in', 'on', 'at', 'by', 'as', 'or', 'if', 'so',
        'do', 'i', 'im', 'ive', 'dont', 'doesnt', 'cant', 'wont', 'please', 'help',
    ];

    public const SNIPPET_LENGTH = 400;

    /** For the model: more articles, and each one in fuller text than a snippet. */
    public const AI_ARTICLES      = 5;
    public const AI_TEXT_LENGTH   = 3000;
    public const AI_FAQ_LENGTH    = 1500;

    /** Recent Updates posts the model may also draw on (see updatesForAi). */
    public const UPDATES_DAYS        = 90;
    public const AI_UPDATES          = 3;
    public const AI_UPDATE_LENGTH    = 1500;

    /** "What's new", "any updates", "recent changes", "announcements" and the like. */
    private const WHATS_NEW = '/\b(what\W?s|whats|anything|any|latest|recent|new)\b.{0,30}\b(new|news|updates?|changes?|changed|announcements?|released?|releases?)\b'
        . '|\b(recent|latest|new)\s+(updates?|changes|announcements?|posts?|releases?|features?)\b'
        . '|\bannouncements?\b|\bchangelog\b|\bwhat\W?s\s+new\b|\bwhat\s+changed\b|\bwhat\s+is\s+new\b/iu';

    public function __construct(
        protected ExtensionManager $extensions,
        protected \Flarum\Settings\SettingsRepositoryInterface $settings,
        protected UrlGenerator $url,
    ) {
    }

    /**
     * Whether the wiki extension is installed and enabled.
     */
    public function available(): bool
    {
        return ! $this->settings->get('linkrobins-support.chat_disable_wiki')
            && $this->extensions->isEnabled('linkrobins-wiki')
            && class_exists(\LinkRobins\Wiki\WikiArticle::class);
    }

    /**
     * Published wiki articles that fit the question, best first, each as
     * id, title, content (a short plain-text snippet) and path (the article's
     * address on the forum). An empty question returns the first few articles
     * by wiki position, for the panel's opening suggestions.
     *
     * @return list<array{id: string, title: string, content: string, path: string}>
     */
    public function search(string $query, User $actor): array
    {
        $query = trim(mb_substr($query, 0, self::MAX_QUERY));
        [$rows, $tokens] = $this->ranked($query, $actor, self::MAX_ARTICLES);

        return array_map(fn (object $article) => $this->present($article, $query, $tokens), $rows);
    }

    /**
     * The same best-first articles, in the plain full text a model needs to
     * answer from: title, address, body and FAQ. Only published articles this
     * actor may open, like search().
     *
     * @return list<array{title: string, path: string, content: string, faq: string}>
     */
    public function searchForAi(string $query, User $actor, int $limit = self::AI_ARTICLES): array
    {
        $query = trim(mb_substr($query, 0, self::MAX_QUERY));
        if ($query === '') {
            return [];
        }

        [$rows] = $this->ranked($query, $actor, $limit);

        return array_map(function (object $article): array {
            $faq = implode("\n", array_map(
                fn (array $e) => 'Q: ' . $e['question'] . "\nA: " . $e['answer'],
                $article->faq
            ));

            return [
                'title'   => $article->title,
                'path'    => $this->path($article),
                'content' => mb_substr($article->text, 0, self::AI_TEXT_LENGTH),
                'faq'     => mb_substr($faq, 0, self::AI_FAQ_LENGTH),
            ];
        }, $rows);
    }

    /**
     * Whether the Updates blog extension (linkrobins/lr-updates) is installed and enabled.
     */
    public function updatesAvailable(): bool
    {
        return $this->settings->get('linkrobins-support.chat_updates')
            && $this->extensions->isEnabled('linkrobins-lr-updates');
    }

    public static function asksWhatsNew(string $query): bool
    {
        return preg_match(self::WHATS_NEW, $query) === 1;
    }

    /**
     * Recent Updates posts for the model: published (not hidden), visible to this
     * actor by lr-updates' own rule, no older than UPDATES_DAYS and not dated in
     * the future. The best AI_UPDATES by the same keyword scoring as the wiki;
     * for a "what's new" style question, the newest AI_UPDATES regardless of keywords.
     *
     * @return list<array{title: string, path: string, date: string, content: string}>
     */
    public function updatesForAi(string $query, User $actor, int $limit = self::AI_UPDATES): array
    {
        $query = trim(mb_substr($query, 0, self::MAX_QUERY));
        if ($query === '' || ! $this->updatesAvailable() || ! class_exists(\LinkRobins\Updates\UpdatePost::class)) {
            return [];
        }

        $builder = \LinkRobins\Updates\UpdatePost::query()
            ->select(['id', 'title', 'slug', 'content', 'created_at']);

        \LinkRobins\Updates\UpdatePost::scopeVisibleTo($builder, $actor);

        $now = \Carbon\Carbon::now();
        $posts = $builder
            // A post that is hidden is never shown, even to staff who may see it on the site.
            ->whereNull('lr_updates.hidden_at')
            ->where('lr_updates.created_at', '>=', $now->copy()->subDays(self::UPDATES_DAYS))
            ->where('lr_updates.created_at', '<=', $now)
            ->orderByDesc('lr_updates.created_at')
            ->orderByDesc('lr_updates.id')
            ->limit(200)
            ->get()
            ->map(fn ($post) => (object) [
                'id'    => (int) $post->id,
                'title' => (string) $post->title,
                'slug'  => $post->slug,
                'text'  => \LinkRobins\Updates\UpdatePost::plainText($post->getRawOriginal('content')),
                'faq'   => [],
                'date'  => $post->created_at,
            ]);

        if (self::asksWhatsNew($query)) {
            $picked = $posts->take($limit)->values()->all();
        } else {
            $tokens = $this->tokens($query);
            $scored = [];
            foreach ($posts as $post) {
                $score = $this->score($post, $query, $tokens);
                if ($score > 0) {
                    $scored[] = ['post' => $post, 'score' => $score];
                }
            }
            // Already newest first, and usort is stable: ties keep the newer post.
            usort($scored, fn (array $a, array $b): int => $b['score'] <=> $a['score']);
            $picked = array_map(fn (array $row) => $row['post'], array_slice($scored, 0, $limit));
        }

        return array_map(fn (object $post): array => [
            'title'   => $post->title,
            'path'    => (string) parse_url(
                $this->url->to('forum')->route('lr-updates.show', ['slug' => $post->slug ?: $post->id]),
                PHP_URL_PATH
            ),
            'date'    => $post->date->copy()->utc()->format('Y-m-d'),
            'content' => mb_substr($post->text, 0, self::AI_UPDATE_LENGTH),
        ], $picked);
    }

    /**
     * @return array{0: list<object>, 1: list<string>} the matching articles (best first) and the query's tokens
     */
    private function ranked(string $query, User $actor, int $limit): array
    {
        $articles = $this->available() ? $this->articles($actor) : collect();
        $articles = $articles->concat($this->discussions($actor));

        if ($query === '') {
            return [$articles->take($limit)->values()->all(), []];
        }

        $tokens = $this->tokens($query);
        $scored = [];

        foreach ($articles as $article) {
            $score = $this->score($article, $query, $tokens);
            if ($score > 0) {
                $scored[] = ['article' => $article, 'score' => $score];
            }
        }

        // $articles is already in wiki order (position, then title), and
        // usort is stable, so ties keep that order.
        usort($scored, fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        return [array_map(fn (array $row) => $row['article'], array_slice($scored, 0, $limit)), $tokens];
    }

    /** Only the opening comment of an explicitly selected, visible discussion. */
    private function discussions(User $actor): Collection
    {
        $tags = array_filter(array_map('trim', explode(',', (string) $this->settings->get('linkrobins-support.chat_tags'))));
        if (! $tags || ! $this->extensions->isEnabled('flarum-tags')) {
            return collect();
        }

        return \Flarum\Discussion\Discussion::query()
            ->whereVisibleTo($actor)
            ->whereNull('discussions.hidden_at')
            ->where('discussions.is_private', false)
            ->whereHas('tags', fn ($query) => $query->whereIn('tags.slug', $tags))
            ->with(['firstPost' => fn ($query) => $query->whereVisibleTo($actor)
                ->where('posts.type', 'comment')->whereNull('posts.hidden_at')->where('posts.is_private', false)])
            ->orderByDesc('discussions.id')->limit(100)->get()
            ->filter(fn ($discussion) => $discussion->firstPost !== null)
            ->map(fn ($discussion) => (object) [
                'id' => 'discussion-'.$discussion->id,
                'discussion' => $discussion->id,
                'title' => $discussion->title,
                'text' => $this->plain((string) $discussion->firstPost->getRawOriginal('content')),
                'faq' => [],
            ]);
    }

    private function path(object $article): string
    {
        if (isset($article->discussion)) {
            return (string) parse_url($this->url->to('forum')->route('discussion', ['id' => $article->discussion]), PHP_URL_PATH);
        }

        return (string) parse_url(
            $this->url->to('forum')->route('linkrobins-wiki.show', ['id' => $article->slug ?: $article->id]),
            PHP_URL_PATH
        );
    }

    /**
     * The published articles this actor can open, in wiki order. Uses the
     * wiki's own visibility rule (so the chat can never show what the article
     * page would refuse), then narrows to published and not deleted: an
     * editor's view includes drafts and trashed articles, a chat answer
     * should not.
     *
     * @return Collection<int, covariant object>
     */
    private function articles(User $actor): Collection
    {
        $query = \LinkRobins\Wiki\WikiArticle::query()
            ->select(['id', 'title', 'slug', 'content', 'faq', 'position']);

        \LinkRobins\Wiki\Access\WikiAbilities::scopeVisibleArticles($query, $actor);

        $articles = $query
            ->where('is_draft', false)
            ->whereNull('deleted_at')
            ->orderByRaw('CASE WHEN position IS NULL THEN 1 ELSE 0 END')
            ->orderBy('position')
            ->orderBy('title')
            // Bounds the per-question work. An article past 500 by wiki
            // position is not searched.
            ->limit(500)
            ->get();

        return $articles->map(function ($article): object {
            $faq = [];
            foreach (\LinkRobins\Wiki\Faq::fromStored($article->getRawOriginal('faq')) as $entry) {
                $faq[] = [
                    'question' => $entry['question'],
                    'answer'   => $this->plain($entry['answer']),
                ];
            }

            return (object) [
                'id'       => (int) $article->id,
                'title'    => (string) $article->title,
                'slug'     => $article->slug,
                'text'     => $this->plain((string) $article->getRawOriginal('content')),
                'faq'      => $faq,
                'position' => $article->getAttribute('position'),
            ];
        });
    }

    /**
     * @param list<string> $tokens
     */
    private function score(object $article, string $query, array $tokens): int
    {
        $title   = mb_strtolower($article->title);
        $content = mb_strtolower($article->text);
        $faq     = mb_strtolower(implode("\n", array_map(
            fn (array $e) => $e['question'] . "\n" . $e['answer'],
            $article->faq
        )));
        $phrase  = mb_strtolower($query);

        $score = 0;

        // A phrase hit anywhere is a strong signal.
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

    /**
     * @param list<string> $tokens
     * @return array{id: string, title: string, content: string, path: string}
     */
    private function present(object $article, string $query, array $tokens): array
    {
        $snippet = $article->text;

        // When one of the article's FAQ entries answers the question, show
        // that answer rather than the start of the article.
        $best = 0;
        foreach ($article->faq as $entry) {
            $question = mb_strtolower($entry['question']);
            $hits = ($query !== '' && mb_strpos($question, mb_strtolower($query)) !== false) ? 3 : 0;
            foreach ($tokens as $token) {
                if (mb_strpos($question, $token) !== false) {
                    $hits++;
                }
            }
            if ($hits > $best) {
                $best = $hits;
                $snippet = $entry['answer'];
            }
        }

        $path = $this->path($article);

        return [
            'id'      => (string) $article->id,
            'title'   => $article->title,
            'content' => $this->truncate($snippet),
            'path'    => $path,
        ];
    }

    /**
     * Plain text of a stored TextFormatter XML document (the wiki keeps
     * article bodies and FAQ answers parsed). A body that is not valid XML
     * falls back to its tags stripped.
     */
    private function plain(string $stored): string
    {
        if ($stored === '') {
            return '';
        }

        $previous = libxml_use_internal_errors(true);

        try {
            $dom = new \DOMDocument();
            $valid = $dom->loadXML($stored) && $dom->documentElement !== null;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        $text = $valid
            ? TextFormatterUtils::removeFormatting($stored)
            : html_entity_decode(strip_tags($stored), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    private function truncate(string $text): string
    {
        if (mb_strlen($text) <= self::SNIPPET_LENGTH) {
            return $text;
        }

        $cut = mb_substr($text, 0, self::SNIPPET_LENGTH);
        $space = mb_strrpos($cut, ' ');
        if ($space !== false && $space > self::SNIPPET_LENGTH / 2) {
            $cut = mb_substr($cut, 0, $space);
        }

        return rtrim($cut, " \t\n\r,;:-") . '…';
    }

    /**
     * @return list<string>
     */
    private function tokens(string $query): array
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
}

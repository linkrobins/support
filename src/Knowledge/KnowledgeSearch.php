<?php

namespace LinkRobins\Support\Knowledge;

use Flarum\Extension\ExtensionManager;
use Flarum\Http\UrlGenerator;
use Flarum\User\User;
use LinkRobins\Support\Chat\Relevance;
use Illuminate\Support\Collection;
use Psr\Log\LoggerInterface;
use s9e\TextFormatter\Utils as TextFormatterUtils;

/**
 * Finds wiki articles for a support-chat question.
 *
 * Sources are optional: the wiki and selected discussions are searched here; other extensions add theirs
 * through Chat\ContextSource. Match content locally before sending excerpts to a configured provider.
 */
class KnowledgeSearch
{
    public const MAX_ARTICLES = 3;
    public const MAX_QUERY    = 500;

    public const SNIPPET_LENGTH = 400;

    /** For the model: more articles, and each one in fuller text than a snippet. */
    public const AI_ARTICLES      = 5;
    public const AI_TEXT_LENGTH   = 3000;
    public const AI_FAQ_LENGTH    = 1500;

    /** @var array<string, mixed>|null the loaded rows and ranked results kept while scoped() runs, else null */
    private ?array $memo = null;

    public function __construct(
        protected ExtensionManager $extensions,
        protected \Flarum\Settings\SettingsRepositoryInterface $settings,
        protected UrlGenerator $url,
        protected ?LoggerInterface $log = null,
    ) {
    }

    /**
     * Runs $work with the loaded articles remembered per actor, and the ranking per actor and query. One chat
     * request searches the same question more than once (the article list, the model's text, a follow-up
     * with the previous question added); this loads and reads the articles once instead. The memory is dropped when $work ends, so nothing outlives the request and
     * a long-running process never serves stale rows.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function scoped(callable $work): mixed
    {
        $outer = $this->memo;
        $this->memo ??= [];

        try {
            return $work();
        } finally {
            $this->memo = $outer;
        }
    }

    /**
     * Whether the wiki extension is installed and enabled.
     */
    public function available(): bool
    {
        return ! $this->settings->get('linkrobins-support.chat_disable_wiki')
            && $this->extensions->isEnabled('linkrobins-wiki')
            && class_exists(\LinkRobins\Wiki\WikiArticle::class)
            // An older wiki without these (it is only suggested, not required) simply gives the chat no articles.
            && $this->has('LinkRobins\\Wiki\\Access\\WikiAbilities', 'scopeVisibleArticles')
            && $this->has('LinkRobins\\Wiki\\Faq', 'fromStored');
    }

    private function has(string $class, string $method): bool
    {
        return class_exists($class) && (new \ReflectionClass($class))->hasMethod($method);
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
     * @return array{0: list<object>, 1: list<string>} the matching articles (best first) and the query's tokens
     */
    private function ranked(string $query, User $actor, int $limit): array
    {
        [$rows, $tokens] = $this->rankedAll($query, $actor);

        return [array_slice($rows, 0, $limit), $tokens];
    }

    /**
     * Every match, best first (all articles in wiki order for an empty query).
     *
     * @return array{0: list<object>, 1: list<string>}
     */
    private function rankedAll(string $query, User $actor): array
    {
        return $this->remember('rank' . "\0" . ($actor->id ?? 0) . "\0" . $query, fn () => $this->rankAll($query, $actor));
    }

    /** What $make returns, kept under $key while scoped() runs. */
    private function remember(string $key, callable $make): mixed
    {
        if ($this->memo === null) {
            return $make();
        }

        return $this->memo[$key] ??= $make();
    }

    /** @return array{0: list<object>, 1: list<string>} */
    private function rankAll(string $query, User $actor): array
    {
        $articles = $this->remember('rows' . "\0" . ($actor->id ?? 0), function () use ($actor) {
            // A source that breaks (a missing table or column, a changed wiki) costs the chat that source, not the chat.
            $articles = $this->guarded('wiki', fn () => $this->available() ? $this->articles($actor) : collect());

            return $articles->concat($this->guarded('discussions', fn () => $this->discussions($actor)));
        });

        if ($query === '') {
            return [$articles->values()->all(), []];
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

        return [array_map(fn (array $row) => $row['article'], $scored), $tokens];
    }

    /**
     * @param callable(): Collection $load
     */
    private function guarded(string $source, callable $load): Collection
    {
        try {
            return $load();
        } catch (\Throwable $e) {
            $this->log?->warning('Support chat knowledge source skipped: ' . $source . ' (' . $e::class . ')');

            return collect();
        }
    }

    /** Only the opening comment of an explicitly selected, visible discussion. */
    protected function discussions(User $actor): Collection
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
    protected function articles(User $actor): Collection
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
        $faq = implode("\n", array_map(
            fn (array $e) => $e['question'] . "\n" . $e['answer'],
            $article->faq
        ));

        return Relevance::score($article->title, $article->text, $query, $tokens, $faq);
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
        return Relevance::tokens($query);
    }
}

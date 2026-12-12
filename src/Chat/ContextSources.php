<?php

namespace LinkRobins\Support\Chat;

use Flarum\User\User;
use Illuminate\Contracts\Container\Container;
use Psr\Log\LoggerInterface;

/**
 * The context sources registered through Extend\SupportChat, and the one place they are asked.
 */
class ContextSources
{
    /** What the chat keeps of each source: items per source, and characters per item. */
    public const MAX_ITEMS          = 3;
    public const MAX_CONTENT_LENGTH = 1500;

    /** @var list<class-string<ContextSource>|ContextSource> */
    private array $sources = [];

    public function __construct(private Container $container, private LoggerInterface $log)
    {
    }

    /** @param class-string<ContextSource>|ContextSource $source */
    public function register(string|ContextSource $source): void
    {
        $this->sources[] = $source;
    }

    public function any(): bool
    {
        return $this->sources !== [];
    }

    /**
     * Every source's items for this question, in registration order, cleaned up. A source that fails
     * (or returns nonsense) is skipped; only its class is logged, never the question or its content.
     *
     * @return list<array{title: string, path: string, content: string, date: string}>
     */
    public function items(string $question, User $actor): array
    {
        $all = [];

        foreach ($this->sources as $source) {
            $name = is_string($source) ? $source : $source::class;

            try {
                $instance = is_string($source) ? $this->container->make($source) : $source;
                if (! $instance instanceof ContextSource) {
                    throw new \UnexpectedValueException('not a ContextSource');
                }

                $items = [];
                foreach ($instance->items($question, $actor, self::MAX_ITEMS) as $item) {
                    $clean = $this->clean($item);
                    if ($clean !== null) {
                        $items[] = $clean;
                    }
                }
                array_push($all, ...array_slice($items, 0, self::MAX_ITEMS));
            } catch (\Throwable) {
                $this->log->warning('Support chat context source skipped: ' . $name);
            }
        }

        return $all;
    }

    /** @return array{title: string, path: string, content: string, date: string}|null */
    private function clean(mixed $item): ?array
    {
        if (! is_array($item)) {
            return null;
        }

        $title   = $item['title'] ?? null;
        $path    = $item['path'] ?? null;
        $content = $item['content'] ?? null;
        $date    = $item['date'] ?? '';

        // Only a site-relative path can be linked; anything else would let a source point the model off-site.
        if (! is_string($title) || ! is_string($path) || ! is_string($content) || ! is_string($date)
            || trim($title) === '' || ! preg_match('~^/(?![/\\\\])[^\s\\\\]*\z~D', $path)) {
            return null;
        }

        return [
            'title'   => trim($title),
            'path'    => $path,
            'content' => mb_substr(trim($content), 0, self::MAX_CONTENT_LENGTH),
            'date'    => mb_substr(trim($date), 0, 40),
        ];
    }
}

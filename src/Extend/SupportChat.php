<?php

namespace LinkRobins\Support\Extend;

use Flarum\Extend\ExtenderInterface;
use Flarum\Extension\Extension;
use Illuminate\Contracts\Container\Container;
use LinkRobins\Support\Chat\ContextSource;
use LinkRobins\Support\Chat\ContextSources;

/**
 * Extension point for the support chat.
 *
 *     (new \LinkRobins\Support\Extend\SupportChat())
 *         ->contextSource(\Acme\News\ChatNews::class)
 */
class SupportChat implements ExtenderInterface
{
    /** @var list<class-string<ContextSource>|ContextSource> */
    protected array $sources = [];

    /**
     * Let the chat draw on more content: $source implements Chat\ContextSource and is asked for items that fit
     * each question. Its items reach the model, and their paths become links the chat may use.
     *
     * @param class-string<ContextSource>|ContextSource $source
     */
    public function contextSource(string|ContextSource $source): self
    {
        $this->sources[] = $source;

        return $this;
    }

    public function extend(Container $container, ?Extension $extension = null): void
    {
        $container->resolving(ContextSources::class, function (ContextSources $registry) {
            foreach ($this->sources as $source) {
                $registry->register($source);
            }
        });
    }
}

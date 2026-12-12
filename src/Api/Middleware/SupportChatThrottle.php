<?php

namespace LinkRobins\Support\Api\Middleware;

use Illuminate\Contracts\Cache\Repository;
use Psr\Http\Message\ServerRequestInterface;

/**
 * A request budget per client address for the public support-chat endpoint.
 *
 * The chat route is open to guests, and every call loads the published
 * wiki articles, so it is the cheapest way to make the forum do work.
 * Thirty requests a minute is far above what a person typing a question
 * needs, even at a shared address; anyone past it gets Flarum's usual 429.
 *
 * Returns true to throttle and null otherwise, never false: false would
 * also switch off Flarum's own throttlers.
 */
class SupportChatThrottle
{
    public const LIMIT  = 30;
    public const WINDOW = 60;

    public function __construct(private Repository $cache)
    {
    }

    public function __invoke(ServerRequestInterface $request): ?bool
    {
        // ThrottleApi runs before routing, so match the path, not a route
        // name. The query string is irrelevant and never reaches here.
        if (! str_ends_with(rtrim($request->getUri()->getPath(), '/'), '/linkrobins-support-chat')) {
            return null;
        }

        $ip = $request->getAttribute('ipAddress')
            ?? ($request->getServerParams()['REMOTE_ADDR'] ?? null);
        if (! is_string($ip) || $ip === '') {
            return null;
        }

        $key = 'lr-support-chat:' . $ip . ':' . intdiv(time(), self::WINDOW);
        $this->cache->add($key, 0, self::WINDOW);
        $hits = (int) $this->cache->increment($key);

        return $hits > self::LIMIT ? true : null;
    }
}

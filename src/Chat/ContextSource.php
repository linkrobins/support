<?php

namespace LinkRobins\Support\Chat;

use Flarum\User\User;

/**
 * Something the support chat may draw on besides the wiki and tagged discussions, supplied by any extension.
 *
 * Register an implementation in extend.php:
 *
 *     (new \LinkRobins\Support\Extend\SupportChat())->contextSource(MyPosts::class)
 *
 * The chat asks every registered source for items that fit each question and hands them to the model as
 * `<posts>`, labelled with the title, path and (when given) date. The paths are the only links the model may
 * use. Rules for an implementation:
 *
 *  - Return only what this actor may see. The chat does not check again.
 *  - Return at most $limit items, best match first.
 *  - Keep `content` plain text and short (a couple of thousand characters is plenty); the chat cuts it anyway.
 *  - Throwing is allowed but pointless: a failing source is skipped and the chat carries on without it.
 */
interface ContextSource
{
    /**
     * @param  string  $question the visitor's question (the previous one is joined on for a short follow-up)
     * @return list<array{title: string, path: string, content: string, date?: string}>
     *         `path` is the site-relative address of the item, such as /updates/spring-release;
     *         `date` is shown to the model as is (for example 2026-12-01) so it can say when something happened
     */
    public function items(string $question, User $actor, int $limit): array;
}

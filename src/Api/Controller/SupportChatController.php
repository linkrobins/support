<?php

namespace LinkRobins\Support\Api\Controller;

use Flarum\Http\RequestUtil;
use Laminas\Diactoros\Response\JsonResponse;
use LinkRobins\Support\Ai\ChatAnswerer;
use LinkRobins\Support\Knowledge\KnowledgeSearch;
use LinkRobins\Support\Knowledge\SensitiveTopics;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * POST /api/linkrobins-support-chat with {"question": "...", "history": [{"role": "user|assistant", "text": "..."}]}
 *
 * A POST even though it only reads, so a customer's question never lands in
 * a URL, an access log or browser history.
 *
 * The support chat's assistant. It matches the question against the
 * published wiki articles and returns the best ones. When the question
 * touches money, account security or personal data, it returns no articles,
 * marks the answer sensitive and calls no model, so the panel hands the person
 * to a support ticket instead. Otherwise, when AI is on and within its monthly
 * budget, a model writes a short reply from those articles alone (ChatAnswerer);
 * if anything about that fails, the plain article list is returned as before.
 *
 * Open to guests as well as members. Guests get article answers and are
 * pointed at sign-in to open a ticket; nothing they type is stored.
 */
class SupportChatController implements RequestHandlerInterface
{
    public function __construct(
        protected \Flarum\Settings\SettingsRepositoryInterface $settings,
        protected KnowledgeSearch $search,
        protected ChatAnswerer $answerer,
        protected SensitiveTopics $sensitiveTopics,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        if (! $this->settings->get('linkrobins-support.chat_enabled')
            || ($actor->isGuest() && ! $this->settings->get('linkrobins-support.chat_guests'))) {
            throw new \Tobyz\JsonApiServer\Exception\NotFoundException();
        }

        $body = (array) $request->getParsedBody();
        $question = is_string($body['question'] ?? null) ? trim($body['question']) : '';
        $question = mb_substr($question, 0, KnowledgeSearch::MAX_QUERY);

        // The member, or the address for a guest: the key for the per-visitor daily spend cap.
        $address = $request->getAttribute('ipAddress') ?? ($request->getServerParams()['REMOTE_ADDR'] ?? null);
        $visitor = $actor->isGuest() ? (is_string($address) && $address !== '' ? 'ip:' . $address : null) : 'user:' . $actor->id;

        $sensitive = $question !== '' && $this->sensitiveTopics->matches($question);

        // The articles are loaded and ranked once for the whole request, however many searches it makes.
        [$articles, $ai] = $this->search->scoped(function () use ($sensitive, $question, $body, $actor, $visitor) {
            $articles = $sensitive ? [] : $this->search->search($question, $actor);

            // Sensitive topics never get a model call; ChatAnswerer checks again, on this turn and the history.
            return [$articles, $sensitive ? null : $this->answerer->answer($question, $body['history'] ?? null, $actor, $visitor)];
        });

        return new JsonResponse([
            'data' => [
                'type' => 'linkrobins-support-chat',
                'id'   => 'assistant',
                'attributes' => [
                    'question'      => $question,
                    'sensitive'     => $sensitive,
                    'articles'      => $articles,
                    'aiAnswer'      => $ai['text'] ?? null,
                    'aiSources'     => $ai['sources'] ?? [],
                    'canOpenTicket' => ! $actor->isGuest() && $actor->can('createTicket'),
                    'isGuest'       => $actor->isGuest(),
                ],
            ],
        ]);
    }
}

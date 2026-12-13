<?php

namespace LinkRobins\Support\Api\Controller;

use Flarum\Http\RequestUtil;
use Laminas\Diactoros\Response\JsonResponse;
use LinkRobins\Support\Ai\ChatStatus;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * GET /linkrobins-support-chat-status: the admin page re-reads this after a
 * key or the chat settings are saved, so its "still missing" notice and key
 * states match what was just saved instead of the page load.
 */
final class ChatStatusController implements RequestHandlerInterface
{
    public function __construct(private ChatStatus $status)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        RequestUtil::getActor($request)->assertAdmin();

        return new JsonResponse($this->status->toArray());
    }
}

<?php

namespace LinkRobins\Support\Api\Controller;

use Flarum\Http\RequestUtil;
use Laminas\Diactoros\Response\EmptyResponse;
use LinkRobins\Support\Ai\ProviderKeys;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class ChatKeyController implements RequestHandlerInterface
{
    public function __construct(private ProviderKeys $keys)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        RequestUtil::getActor($request)->assertAdmin();
        $input = (array) $request->getParsedBody();
        $provider = $input['provider'] ?? null;
        $key = $input['key'] ?? null;
        if (! in_array($provider, ProviderKeys::PROVIDERS, true) || ! is_string($key)
            || strlen($key) > 4096 || preg_match('/[[:cntrl:]]/', $key)
            || (trim($key) === '' && empty($input['remove']))) {
            return new EmptyResponse(400);
        }

        $this->keys->store($provider, trim($key));

        return new EmptyResponse(204);
    }
}

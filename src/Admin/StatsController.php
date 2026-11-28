<?php

namespace LukasTrkan\FlarumUploadOcr\Admin;

use Flarum\Http\RequestUtil;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

class StatsController implements RequestHandlerInterface
{
    public function __construct(protected Stats $stats)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        // Error messages and file names of every forum's uploads: admins only.
        RequestUtil::getActor($request)->assertAdmin();

        return new JsonResponse($this->stats->all());
    }
}

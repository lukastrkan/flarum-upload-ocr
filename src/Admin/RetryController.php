<?php

namespace LukasTrkan\FlarumUploadOcr\Admin;

use Flarum\Http\RequestUtil;
use Illuminate\Database\ConnectionInterface;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Forgets failed extractions so the next scheduled run tries them again from
 * attempt one (e.g. after Ollama was down or OCR_TIMEOUT was raised).
 */
class RetryController implements RequestHandlerInterface
{
    public function __construct(protected ConnectionInterface $db)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        RequestUtil::getActor($request)->assertAdmin();

        $reset = $this->db->table('upload_ocr_texts')->where('status', 'failed')->delete();

        return new JsonResponse(['reset' => $reset]);
    }
}

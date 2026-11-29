<?php

declare(strict_types=1);

namespace Nex\Security;

use Nex\Contracts\Http\MiddlewareInterface;
use Nex\Http\Responses\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Rejects requests with payloads exceeding the configured size limit.
 * Protects against memory exhaustion and DOS via large request bodies.
 */
final class RequestSizeLimitMiddleware implements MiddlewareInterface
{
    /**
     * @param int $maxBytes Maximum allowed payload in bytes (default 10 MB)
     */
    public function __construct(
        private readonly int $maxBytes = 10 * 1024 * 1024,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        // 1. Validate Content-Length header strictly if present
        if ($request->hasHeader('Content-Length')) {
            $contentLength = trim($request->getHeaderLine('Content-Length'));
            if (!preg_match('/^\d+\z/', $contentLength)) {
                return new JsonResponse([
                    'error'   => 'Bad Request',
                    'message' => 'Invalid Content-Length header.',
                ], 400);
            }
            if ((int) $contentLength > $this->maxBytes) {
                return $this->tooLargeResponse();
            }
        }

        // 2. Check stream size if known
        $body = $request->getBody();
        $size = $body->getSize();
        if ($size !== null && $size > $this->maxBytes) {
            return $this->tooLargeResponse();
        }

        // 3. Enforce stream read limit when size is unknown (e.g. chunked Transfer-Encoding)
        if ($size === null && $body->isReadable()) {
            $bytesRead = 0;
            if ($body->isSeekable()) {
                $body->rewind();
            }
            while (!$body->eof()) {
                $chunk = $body->read(min(8192, ($this->maxBytes - $bytesRead) + 1));
                $bytesRead += strlen($chunk);
                if ($bytesRead > $this->maxBytes) {
                    return $this->tooLargeResponse();
                }
                if ($chunk === '') {
                    break;
                }
            }
            if ($body->isSeekable()) {
                $body->rewind();
            }
        }

        return $handler->handle($request);
    }

    private function tooLargeResponse(): JsonResponse
    {
        return new JsonResponse([
            'error'     => 'Payload Too Large',
            'message'   => "Request body exceeds the maximum permitted size of {$this->maxBytes} bytes.",
            'max_bytes' => $this->maxBytes,
        ], 413);
    }
}

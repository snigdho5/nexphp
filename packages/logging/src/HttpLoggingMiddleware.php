<?php

declare(strict_types=1);

namespace Nex\Logging;

use Nex\Contracts\Http\MiddlewareInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;

/**
 * Access logging middleware that records structured HTTP request and response metrics.
 */
final class HttpLoggingMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly LoggerInterface $logger,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $start = microtime(true);
        $method = $request->getMethod();
        // Log path only — omit query strings and userinfo to prevent leaking ?token=... in access logs
        $path = $request->getUri()->getPath() ?: '/';
        $requestId = $request->getHeaderLine('X-Request-Id');
        $status = 500;

        try {
            $response = $handler->handle($request);
            $status = $response->getStatusCode();
            return $response;
        } finally {
            $durationMs = round((microtime(true) - $start) * 1000, 2);

            $context = [
                'http_method' => $method,
                'http_path'   => $path,
                'status_code' => $status,
                'duration_ms' => $durationMs,
            ];

            if ($requestId !== '') {
                $context['request_id'] = $requestId;
            }

            $level = match (true) {
                $status >= 500 => 'error',
                $status >= 400 => 'warning',
                default        => 'info',
            };

            $this->logger->log(
                $level,
                sprintf('HTTP %s %s %d (%.2fms)', $method, $path, $status, $durationMs),
                $context,
            );
        }
    }
}

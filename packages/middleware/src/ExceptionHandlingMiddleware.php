<?php

declare(strict_types=1);

namespace Nex\Middleware;

use Closure;
use Nex\Contracts\Http\MiddlewareInterface;
use Nex\Http\Responses\JsonResponse;
use Nex\Http\Responses\TextResponse;
use Nex\Routing\Exceptions\MethodNotAllowedException;
use Nex\Routing\Exceptions\RouteNotFoundException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

class ExceptionHandlingMiddleware implements MiddlewareInterface
{
    /**
     * @param bool|Closure():bool $debug
     */
    public function __construct(private bool|Closure $debug = false)
    {
    }

    private function isDebug(): bool
    {
        return $this->debug instanceof Closure ? (bool) ($this->debug)() : $this->debug;
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        try {
            return $handler->handle($request);
        } catch (Throwable $e) {
            return $this->handleException($e, $request);
        }
    }

    private function handleException(Throwable $e, ServerRequestInterface $request): ResponseInterface
    {
        $status = 500;
        $headers = [];

        if ($e instanceof RouteNotFoundException) {
            $status = 404;
        } elseif ($e instanceof MethodNotAllowedException) {
            $status = 405;
            $headers['Allow'] = implode(', ', $e->getAllowedMethods());
        } elseif ($e instanceof \Nex\Validation\Exceptions\ValidationException) {
            return new JsonResponse([
                'type' => 'validation_error',
                'message' => $e->getMessage(),
                'errors' => $e->getErrors(),
            ], status: 422);
        } elseif ($e instanceof \Nex\Auth\Exceptions\AuthenticationException) {
            $status = 401;
        } elseif ($e instanceof \Nex\Authorization\Exceptions\AuthorizationException) {
            $status = 403;
        }

        $debug = $this->isDebug();
        $wantsJson = stripos($request->getHeaderLine('Accept'), 'application/json') !== false
            || str_starts_with($request->getUri()->getPath(), '/api');

        if ($wantsJson) {
            $data = [
                'error' => [
                    'code' => $status,
                    'message' => ($status === 500 && !$debug) ? 'Internal Server Error' : $e->getMessage(),
                ],
            ];

            if ($debug && $status === 500) {
                $data['error']['exception'] = get_class($e);
                $data['error']['file'] = $e->getFile();
                $data['error']['line'] = $e->getLine();
                $data['error']['trace'] = explode("\n", $e->getTraceAsString());
            }

            return new JsonResponse($data, status: $status, headers: $headers);
        }

        $message = ($status === 500 && !$debug) ? '500 | Internal Server Error' : "{$status} | {$e->getMessage()}";
        return new TextResponse($message, status: $status, headers: $headers);
    }
}

<?php

declare(strict_types=1);

namespace Nex\Auth\Guards;

use Nex\Auth\Contracts\AuthenticatableInterface;
use Nex\Auth\Contracts\GuardInterface;
use Nex\Auth\Contracts\UserProviderInterface;
use Nex\Container\Container;
use Psr\Http\Message\ServerRequestInterface;

class TokenGuard implements GuardInterface
{
    private ?AuthenticatableInterface $user = null;
    private ?string $lastToken = null;
    private bool $manuallySetUser = false;

    public function __construct(
        private UserProviderInterface $provider,
        private ?ServerRequestInterface $request = null,
        private string $tokenField = 'api_token',
        private bool $allowQueryToken = false,
        private bool $hashTokens = false
    ) {
    }

    public function setRequest(ServerRequestInterface $request): static
    {
        $this->request = $request;
        $this->user = null;
        $this->lastToken = null;
        $this->manuallySetUser = false;
        return $this;
    }

    public function reset(): void
    {
        $this->user = null;
        $this->lastToken = null;
        $this->request = null;
        $this->manuallySetUser = false;
    }

    public function check(): bool
    {
        return $this->user() !== null;
    }

    public function guest(): bool
    {
        return !$this->check();
    }

    public function user(): ?AuthenticatableInterface
    {
        if ($this->manuallySetUser && $this->user !== null) {
            return $this->user;
        }

        $request = $this->resolveRequest();
        $token = $this->extractTokenFromRequest($request);

        if ($token === null || $token === '') {
            $this->user = null;
            $this->lastToken = null;
            return null;
        }

        if ($this->user !== null && $this->lastToken !== null && hash_equals($this->lastToken, $token)) {
            return $this->user;
        }

        $this->lastToken = $token;
        $lookupToken = $this->hashTokens ? hash('sha256', $token) : $token;
        return $this->user = $this->provider->retrieveByCredentials([$this->tokenField => $lookupToken]);
    }

    public function id(): string|int|null
    {
        return $this->user()?->getAuthIdentifier();
    }

    public function setUser(AuthenticatableInterface $user): void
    {
        $this->user = $user;
        $this->manuallySetUser = true;
    }

    public function extractToken(): ?string
    {
        return $this->extractTokenFromRequest($this->resolveRequest());
    }

    private function resolveRequest(): ?ServerRequestInterface
    {
        // Prefer explicitly injected request, falling back to current scoped container request
        if ($this->request !== null) {
            return $this->request;
        }

        if (Container::getInstance()->has(ServerRequestInterface::class)) {
            return Container::getInstance()->make(ServerRequestInterface::class);
        }

        return null;
    }

    private function extractTokenFromRequest(?ServerRequestInterface $request): ?string
    {
        if ($request === null) {
            return null;
        }

        $header = $request->getHeaderLine('Authorization');
        if (stripos($header, 'bearer ') === 0) {
            $token = trim(substr($header, 7));
            return $token !== '' ? $token : null;
        }

        if ($this->allowQueryToken) {
            $params = $request->getQueryParams();
            $param = $params[$this->tokenField] ?? null;
            return is_string($param) && $param !== '' ? $param : null;
        }

        return null;
    }
}

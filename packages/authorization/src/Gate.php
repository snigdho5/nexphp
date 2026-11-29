<?php

declare(strict_types=1);

namespace Nex\Authorization;

use Nex\Auth\Contracts\AuthenticatableInterface;
use Nex\Auth\Contracts\AuthManagerInterface;
use Nex\Authorization\Contracts\GateInterface;
use Nex\Authorization\Exceptions\AuthorizationException;
use Nex\Container\Container;

class Gate implements GateInterface
{
    /**
     * @var array<string, callable>
     */
    private array $abilities = [];

    /**
     * @var array<string, class-string|object>
     */
    private array $policies = [];

    private mixed $resolvedUser = null;
    private bool $hasCustomUser = false;

    public function __construct(
        private ?AuthManagerInterface $auth = null
    ) {
    }

    public function forUser(mixed $user): static
    {
        $clone = clone $this;
        $clone->resolvedUser = $user;
        $clone->hasCustomUser = true;
        return $clone;
    }

    public function define(string $ability, callable $callback): static
    {
        $this->abilities[$ability] = $callback;
        return $this;
    }

    public function policy(string $class, string|object $policy): static
    {
        $this->policies[$class] = $policy;
        return $this;
    }

    public function allows(string $ability, mixed ...$arguments): bool
    {
        $user = $this->resolveUser();

        // Check if an ability callback was defined
        if (isset($this->abilities[$ability])) {
            $callback = $this->abilities[$ability];
            if ($user === null && !$this->callbackAllowsGuest($callback)) {
                return false;
            }
            return (bool) ($callback)($user, ...$arguments);
        }

        // Check policy for object or class-string target (with parent/interface inheritance)
        if (!empty($arguments) && (is_object($arguments[0]) || (is_string($arguments[0]) && class_exists($arguments[0])))) {
            $targetClass = is_object($arguments[0]) ? get_class($arguments[0]) : $arguments[0];
            $policyDef = $this->findPolicyForClass($targetClass);
            if ($policyDef !== null && !str_starts_with($ability, '__')) {
                $policy = $this->resolvePolicy($policyDef);
                if (is_callable([$policy, $ability])) {
                    if ($user === null && !$this->methodAllowsGuest($policy, $ability)) {
                        return false;
                    }
                    return (bool) $policy->$ability($user, ...$arguments);
                }
            }
        }

        // Deny by default
        return false;
    }

    private function findPolicyForClass(string $class): string|object|null
    {
        if (isset($this->policies[$class])) {
            return $this->policies[$class];
        }

        foreach (class_parents($class) ?: [] as $parent) {
            if (isset($this->policies[$parent])) {
                return $this->policies[$parent];
            }
        }

        foreach (class_implements($class) ?: [] as $iface) {
            if (isset($this->policies[$iface])) {
                return $this->policies[$iface];
            }
        }

        return null;
    }

    private function callbackAllowsGuest(callable $callback): bool
    {
        $reflector = is_array($callback)
            ? new \ReflectionMethod($callback[0], $callback[1])
            : (is_object($callback) && !$callback instanceof \Closure
                ? new \ReflectionMethod($callback, '__invoke')
                : new \ReflectionFunction($callback));

        $params = $reflector->getParameters();
        if (empty($params)) {
            return false;
        }
        $type = $params[0]->getType();
        return $type !== null && $type->allowsNull();
    }

    private function methodAllowsGuest(object $policy, string $method): bool
    {
        $reflector = new \ReflectionMethod($policy, $method);
        $params = $reflector->getParameters();
        if (empty($params)) {
            return false;
        }
        $type = $params[0]->getType();
        return $type !== null && $type->allowsNull();
    }

    public function denies(string $ability, mixed ...$arguments): bool
    {
        return !$this->allows($ability, ...$arguments);
    }

    public function authorize(string $ability, mixed ...$arguments): void
    {
        if ($this->denies($ability, ...$arguments)) {
            throw new AuthorizationException();
        }
    }

    private function resolveUser(): mixed
    {
        if ($this->hasCustomUser) {
            return $this->resolvedUser;
        }

        return $this->auth?->user();
    }

    private function resolvePolicy(string|object $policy): object
    {
        if (is_object($policy)) {
            return $policy;
        }

        return Container::getInstance()->make($policy);
    }
}

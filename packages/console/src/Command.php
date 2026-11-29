<?php

declare(strict_types=1);

namespace Nex\Console;

use Nex\Foundation\Application;

abstract class Command
{
    protected string $name = '';
    protected string $description = '';
    protected Application $app;
    protected Output $output;

    public function __construct(Application $app, ?Output $output = null)
    {
        $this->app = $app;
        $this->output = $output ?? new Output();
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getDescription(): string
    {
        return $this->description;
    }

    /**
     * @param list<string> $args
     */
    abstract public function execute(array $args = []): int;

    /**
     * Parse positional arguments and --option=value / --option value flags from argv slices.
     *
     * @param list<string|int> $args
     * @return array{options: array<string, string|true>, arguments: list<string>}
     */
    protected function parseOptions(array $args): array
    {
        $options = [];
        $arguments = [];
        $count = count($args);

        for ($i = 0; $i < $count; $i++) {
            $arg = (string) $args[$i];
            if (str_starts_with($arg, '--')) {
                $body = substr($arg, 2);
                if (str_contains($body, '=')) {
                    [$key, $val] = explode('=', $body, 2);
                    $options[$key] = $val;
                } elseif (isset($args[$i + 1]) && !str_starts_with((string) $args[$i + 1], '--')) {
                    $options[$body] = (string) $args[++$i];
                } else {
                    $options[$body] = true;
                }
            } else {
                $arguments[] = $arg;
            }
        }

        return ['options' => $options, 'arguments' => $arguments];
    }

    protected function isValidClassName(string $name): bool
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*\z/', $name) === 1;
    }

    protected function isValidMigrationName(string $name): bool
    {
        return preg_match('/^[a-z0-9_]+\z/', $name) === 1;
    }

    protected function isValidProjectName(string $name): bool
    {
        return preg_match('/^[a-z0-9][a-z0-9._\-]*\z/', $name) === 1 && !str_contains($name, '..');
    }
}

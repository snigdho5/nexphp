<?php

declare(strict_types=1);

namespace Nex\Console\Commands;

use Nex\Console\Command;

class ServeCommand extends Command
{
    protected string $name = 'serve';
    protected string $description = 'Start the local development server';

    public function execute(array $args = []): int
    {
        $parsed = $this->parseOptions($args);
        $host = (string) ($args['host'] ?? $parsed['options']['host'] ?? '127.0.0.1');
        $port = (string) ($args['port'] ?? $parsed['options']['port'] ?? '8000');

        if ($host === '' || preg_match('/[\s\r\n\0]/', $host) === 1) {
            $this->output->error("Invalid host [{$host}]. Host must not be empty or contain whitespace.");
            return 1;
        }

        if (!ctype_digit($port) || (int) $port < 1 || (int) $port > 65535) {
            $this->output->error("Invalid port [{$port}]. Port must be an integer between 1 and 65535.");
            return 1;
        }

        $publicPath = $this->app->basePath('public');

        if (!is_dir($publicPath)) {
            $publicPath = $this->app->basePath();
        }

        $this->output->info("Starting NexPHP development server at http://{$host}:{$port}");
        $this->output->writeln("Press Ctrl+C to stop.");

        passthru(sprintf(
            '%s -S %s -t %s',
            escapeshellarg(PHP_BINARY),
            escapeshellarg("{$host}:{$port}"),
            escapeshellarg($publicPath)
        ));

        return 0;
    }
}

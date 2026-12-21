<?php

declare(strict_types=1);

namespace Nex\Console\Commands;

use Nex\Console\Command;

class TestCommand extends Command
{
    protected string $name = 'test';
    protected string $description = 'Run the application test suite with PHPUnit';

    public function execute(array $args = []): int
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $phpunitBat = $this->app->basePath('vendor/bin/phpunit.bat');
            $phpunitScript = $this->app->basePath('vendor/phpunit/phpunit/phpunit');
            $phpunitBin = $this->app->basePath('vendor/bin/phpunit');

            if (file_exists($phpunitBat)) {
                $cmd = escapeshellarg($phpunitBat);
            } elseif (file_exists($phpunitScript)) {
                $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($phpunitScript);
            } elseif (file_exists($phpunitBin)) {
                $cmd = escapeshellarg($phpunitBin);
            } else {
                $cmd = escapeshellarg('phpunit');
            }
        } else {
            $phpunitBin = $this->app->basePath('vendor/bin/phpunit');
            if (!file_exists($phpunitBin)) {
                $phpunitBin = 'phpunit';
            }
            $cmd = escapeshellarg($phpunitBin);
        }

        if (!empty($args)) {
            $cmd .= ' ' . implode(' ', array_map('escapeshellarg', $args));
        }
        $this->output->info("Running tests: {$cmd}");

        passthru($cmd, $exitCode);
        return $exitCode;
    }
}

<?php

declare(strict_types=1);

namespace Nex\Database\Migrations;

use InvalidArgumentException;
use Nex\Database\Contracts\ConnectionInterface;
use Nex\Database\Migrations\Schema\Blueprint;
use Nex\Database\Migrations\Schema\Schema;
use RuntimeException;

class Migrator
{
    private Schema $schema;

    public function __construct(
        private ConnectionInterface $connection,
        private string $migrationTable = 'migrations'
    ) {
        Blueprint::assertValidIdentifier($this->migrationTable);
        $this->schema = new Schema($connection);
    }

    public function ensureMigrationTable(): void
    {
        $this->schema->create($this->migrationTable, function (Blueprint $table) {
            $table->id();
            $table->string('migration');
            $table->integer('batch');
        });
    }

    /**
     * Run all pending migrations found in the given directory.
     *
     * @return list<string> Names of migrated files
     */
    public function run(string $migrationPath): array
    {
        $this->ensureMigrationTable();

        $ranMigrations = $this->getRan();
        $batch = $this->getNextBatchNumber();
        $files = $this->getMigrationFiles($migrationPath);

        $migrated = [];

        foreach ($files as $file) {
            $name = basename($file, '.php');

            if (in_array($name, $ranMigrations, true)) {
                continue;
            }

            $migration = require $file;
            if (!$migration instanceof Migration) {
                throw new RuntimeException("Migration file [$file] must return an instance of " . Migration::class . '.');
            }
            $migration->up($this->schema);

            $this->connection->table($this->migrationTable)->insert([
                'migration' => $name,
                'batch' => $batch,
            ]);

            $migrated[] = $name;
        }

        return $migrated;
    }

    /**
     * Rollback the last migration batch.
     *
     * @return list<string> Names of rolled back files
     */
    public function rollback(string $migrationPath): array
    {
        $this->ensureMigrationTable();

        $lastBatch = $this->getLastBatchNumber();
        if ($lastBatch === 0) {
            return [];
        }

        $realDir = realpath($migrationPath);
        if ($realDir === false || !is_dir($realDir)) {
            throw new RuntimeException("Migration directory [$migrationPath] does not exist.");
        }

        $records = $this->connection->table($this->migrationTable)
            ->where('batch', $lastBatch)
            ->orderBy('id', 'desc')
            ->get();

        $rolledBack = [];

        foreach ($records as $record) {
            $name = (string) $record['migration'];
            if (!preg_match('/^[a-zA-Z0-9_\-]+\z/', $name)) {
                throw new InvalidArgumentException("Invalid migration name in database: [{$name}]");
            }

            $file = $realDir . DIRECTORY_SEPARATOR . $name . '.php';
            $realFile = realpath($file);

            if ($realFile === false || !str_starts_with($realFile, $realDir . DIRECTORY_SEPARATOR)) {
                throw new RuntimeException("Migration file for [$name] not found or resolves outside migration directory.");
            }

            $migration = require $realFile;
            if (!$migration instanceof Migration) {
                throw new RuntimeException("Migration file [$realFile] must return an instance of " . Migration::class . '.');
            }
            $migration->down($this->schema);

            $this->connection->table($this->migrationTable)
                ->where('id', $record['id'])
                ->delete();

            $rolledBack[] = $name;
        }

        return $rolledBack;
    }

    /**
     * @return list<string>
     */
    public function getRan(): array
    {
        $records = $this->connection->table($this->migrationTable)->get();
        return array_column($records, 'migration');
    }

    public function getNextBatchNumber(): int
    {
        return $this->getLastBatchNumber() + 1;
    }

    public function getLastBatchNumber(): int
    {
        $record = $this->connection->table($this->migrationTable)
            ->orderBy('batch', 'desc')
            ->first();

        return (int) ($record['batch'] ?? 0);
    }

    /**
     * @return list<string>
     */
    private function getMigrationFiles(string $path): array
    {
        if (!is_dir($path)) {
            return [];
        }

        $files = glob(rtrim($path, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '*.php') ?: [];
        sort($files);

        return $files;
    }
}

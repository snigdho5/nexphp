<?php

declare(strict_types=1);

namespace Nex\Scheduler;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;

/**
 * A single scheduled task.
 *
 * Example:
 *   $task = ScheduledTask::command(['php', 'bin/nex', 'reports:daily'])
 *       ->dailyAt('02:00')
 *       ->timezone('Asia/Kolkata')
 *       ->withoutOverlapping();
 */
final class ScheduledTask
{
    private string $cronExpression = '* * * * *';
    private ?DateTimeZone $timezone = null;
    private bool $withoutOverlapping = false;
    private string $lockDir;
    /** @var callable|null */
    private $callback = null;
    /** @var string|list<string> */
    private string|array $command = '';
    private string $description = '';

    private function __construct(string $lockDir)
    {
        $this->lockDir = $lockDir !== '' ? rtrim($lockDir, DIRECTORY_SEPARATOR) : sys_get_temp_dir();
    }

    /**
     * @param string|list<string> $command Command argument array (preferred) or simple command string
     */
    public static function command(string|array $command, string $lockDir = ''): static
    {
        $task = new static($lockDir);
        $task->command = $command;
        $desc = is_array($command) ? implode(' ', $command) : $command;
        $task->description = "command:{$desc}";
        return $task;
    }

    public static function call(callable $callback, string $description = 'closure', string $lockDir = ''): static
    {
        $task = new static($lockDir);
        $task->callback = $callback;
        $task->description = $description;
        return $task;
    }

    public function cron(string $expression): static
    {
        $this->cronExpression = trim($expression);
        return $this;
    }

    public function everyMinute(): static
    {
        return $this->cron('* * * * *');
    }

    public function everyFiveMinutes(): static
    {
        return $this->cron('*/5 * * * *');
    }

    public function hourly(): static
    {
        return $this->cron('0 * * * *');
    }

    public function hourlyAt(int $minute): static
    {
        return $this->cron("{$minute} * * * *");
    }

    public function daily(): static
    {
        return $this->cron('0 0 * * *');
    }

    public function dailyAt(string $time): static
    {
        [$hour, $minute] = explode(':', $time, 2) + [0, '00'];
        return $this->cron("{$minute} {$hour} * * *");
    }

    public function weekly(): static
    {
        return $this->cron('0 0 * * 0');
    }

    public function weeklyOn(int $dayOfWeek, string $time = '00:00'): static
    {
        [$hour, $minute] = explode(':', $time, 2) + [0, '00'];
        return $this->cron("{$minute} {$hour} * * {$dayOfWeek}");
    }

    public function monthly(): static
    {
        return $this->cron('0 0 1 * *');
    }

    public function timezone(string $tz): static
    {
        $this->timezone = new DateTimeZone($tz);
        return $this;
    }

    public function withoutOverlapping(string $lockDir = ''): static
    {
        $this->withoutOverlapping = true;
        if ($lockDir !== '') {
            $this->lockDir = rtrim($lockDir, DIRECTORY_SEPARATOR);
        }
        return $this;
    }

    public function getDescription(): string
    {
        return $this->description;
    }

    public function getLockPath(): string
    {
        return $this->lockDir . '/nex_scheduler_' . hash('sha256', $this->description . '|' . $this->cronExpression) . '.lock';
    }

    public function isDue(DateTimeImmutable $now): bool
    {
        $checkTime = $this->timezone !== null
            ? $now->setTimezone($this->timezone)
            : $now;

        return $this->matchesCron($checkTime);
    }

    public function run(): void
    {
        $lockHandle = null;

        if ($this->withoutOverlapping) {
            $lockHandle = $this->acquireFlock();
            if ($lockHandle === null) {
                return;
            }
        }

        try {
            if ($this->callback !== null) {
                ($this->callback)();
            } elseif ($this->command !== '' && $this->command !== []) {
                $this->executeCommand($this->command);
            }
        } finally {
            if ($lockHandle !== null) {
                flock($lockHandle, LOCK_UN);
                fclose($lockHandle);
            }
        }
    }

    // -------------------------------------------------------------------------
    // Command execution (no shell invocation)
    // -------------------------------------------------------------------------

    /**
     * @param string|list<string> $command
     */
    private function executeCommand(string|array $command): void
    {
        $argv = is_array($command) ? $command : $this->parseSafeCommandString($command);

        if (empty($argv)) {
            throw new InvalidArgumentException('Scheduled command cannot be empty.');
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open($argv, $descriptors, $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Failed to start scheduled command process.');
        }

        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[2]);

        $exitCode = proc_close($process);
        if ($exitCode !== 0) {
            throw new RuntimeException(
                "Scheduled command [{$this->description}] exited with code {$exitCode}: " . trim((string) $stderr)
            );
        }
    }

    /**
     * Parse a command string into an argument array without passing through /bin/sh.
     * Rejects shell metacharacters to prevent OS command injection.
     *
     * @return list<string>
     */
    private function parseSafeCommandString(string $command): array
    {
        if (preg_match('/[;|&`$><\r\n]/', $command) === 1) {
            throw new InvalidArgumentException(
                'Shell metacharacters are forbidden in scheduled command strings. Pass an explicit argument array instead.'
            );
        }

        $tokens = preg_split('/\s+/', trim($command));
        return $tokens !== false ? array_values(array_filter($tokens, static fn (string $t): bool => $t !== '')) : [];
    }

    // -------------------------------------------------------------------------
    // Cron matching
    // -------------------------------------------------------------------------

    private function matchesCron(DateTimeImmutable $time): bool
    {
        $parts = preg_split('/\s+/', trim($this->cronExpression));
        if ($parts === false || count($parts) !== 5) {
            return false;
        }

        [$minute, $hour, $day, $month, $weekday] = $parts;
        $dow = (int) $time->format('w');

        return $this->matchField($minute, (int) $time->format('i'))
            && $this->matchField($hour, (int) $time->format('G'))
            && $this->matchField($day, (int) $time->format('j'))
            && $this->matchField($month, (int) $time->format('n'))
            && $this->matchField($weekday, $dow, isWeekday: true);
    }

    private function matchField(string $field, int $value, bool $isWeekday = false): bool
    {
        $field = trim($field);

        if ($field === '*') {
            return true;
        }

        // Handle lists first (e.g. "1-3,5,*/15")
        if (str_contains($field, ',')) {
            foreach (explode(',', $field) as $item) {
                if ($this->matchField($item, $value, $isWeekday)) {
                    return true;
                }
            }
            return false;
        }

        // Handle step syntax (e.g. "*/5", "1-10/2")
        $step = 1;
        if (str_contains($field, '/')) {
            [$rangeExpr, $stepStr] = explode('/', $field, 2);
            if (!ctype_digit($stepStr) || (int) $stepStr <= 0) {
                return false;
            }
            $step = (int) $stepStr;
            $field = $rangeExpr;
        }

        if ($field === '*') {
            return $value % $step === 0;
        }

        // Ranges: "1-5" (with optional step)
        if (str_contains($field, '-')) {
            [$fromStr, $toStr] = explode('-', $field, 2);
            if (!ctype_digit($fromStr) || !ctype_digit($toStr)) {
                return false;
            }
            $from = (int) $fromStr;
            $to = (int) $toStr;
            if ($isWeekday && $to === 7 && $value === 0) {
                $value = 7;
            }
            if ($value < $from || $value > $to) {
                return false;
            }
            return ($value - $from) % $step === 0;
        }

        if (!ctype_digit($field)) {
            return false;
        }

        $num = (int) $field;
        if ($isWeekday && $num === 7) {
            $num = 0;
        }

        return $num === $value;
    }

    // -------------------------------------------------------------------------
    // Lock management (atomic flock, symlink-safe)
    // -------------------------------------------------------------------------

    /** @return resource|null */
    private function acquireFlock(): mixed
    {
        if (!is_dir($this->lockDir) && !mkdir($this->lockDir, 0700, true) && !is_dir($this->lockDir)) {
            throw new RuntimeException("Failed to create scheduler lock directory [{$this->lockDir}].");
        }

        $lockPath = $this->getLockPath();
        if (is_link($lockPath)) {
            throw new RuntimeException("Refusing to follow symlink at lock path [{$lockPath}].");
        }

        $handle = @fopen($lockPath, 'c+');
        if ($handle === false) {
            throw new RuntimeException("Failed to open scheduler lock file [{$lockPath}].");
        }

        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return null;
        }

        ftruncate($handle, 0);
        fwrite($handle, (string) getmypid());
        fflush($handle);

        return $handle;
    }
}

<?php

declare(strict_types=1);

namespace Nex\Metrics;

use InvalidArgumentException;

/**
 * In-memory application metrics collector.
 *
 * Supports Counters, Gauges, and Histograms with validated label support.
 * Designed to avoid unbounded label cardinality and memory growth in persistent workers.
 * Exports to Prometheus exposition format.
 */
final class MetricsCollector
{
    /**
     * @var array<string, array<string, float|int>> counters [metric_name => [label_key => value]]
     */
    private array $counters = [];

    /**
     * @var array<string, array<string, float|int>> gauges [metric_name => [label_key => value]]
     */
    private array $gauges = [];

    /**
     * @var array<string, array<string, array{count: int, sum: float, samples: list<float>}>>
     */
    private array $histograms = [];

    public function __construct(
        private readonly int $maxHistogramSamples = 1000,
    ) {}

    /**
     * Increment a monotonic counter.
     *
     * @param array<string, string> $labels
     */
    public function incrementCounter(string $name, int $amount = 1, array $labels = []): void
    {
        $this->assertValidMetricName($name);
        $key = $this->formatLabels($labels);
        $this->counters[$name][$key] = ($this->counters[$name][$key] ?? 0) + $amount;
    }

    /**
     * Set a gauge value (can go up or down).
     *
     * @param array<string, string> $labels
     */
    public function setGauge(string $name, float|int $value, array $labels = []): void
    {
        $this->assertValidMetricName($name);
        $key = $this->formatLabels($labels);
        $this->gauges[$name][$key] = $value;
    }

    /**
     * Record a duration or observation in a histogram.
     *
     * @param array<string, string> $labels
     */
    public function observeHistogram(string $name, float $value, array $labels = []): void
    {
        $this->assertValidMetricName($name);
        $key = $this->formatLabels($labels);

        if (!isset($this->histograms[$name][$key])) {
            $this->histograms[$name][$key] = ['count' => 0, 'sum' => 0.0, 'samples' => []];
        }

        $this->histograms[$name][$key]['count']++;
        $this->histograms[$name][$key]['sum'] += $value;

        if ($this->maxHistogramSamples > 0) {
            if (count($this->histograms[$name][$key]['samples']) >= $this->maxHistogramSamples) {
                array_shift($this->histograms[$name][$key]['samples']);
            }
            $this->histograms[$name][$key]['samples'][] = $value;
        }
    }

    /**
     * Get a counter's current value.
     */
    public function getCounter(string $name, array $labels = []): int
    {
        $key = $this->formatLabels($labels);
        return (int) ($this->counters[$name][$key] ?? 0);
    }

    /**
     * Get a gauge's current value.
     */
    public function getGauge(string $name, array $labels = []): float|int
    {
        $key = $this->formatLabels($labels);
        return $this->gauges[$name][$key] ?? 0;
    }

    /**
     * Get recent histogram samples for a metric.
     *
     * @return list<float>
     */
    public function getHistogramSamples(string $name, array $labels = []): array
    {
        $key = $this->formatLabels($labels);
        return $this->histograms[$name][$key]['samples'] ?? [];
    }

    /**
     * Export all metrics in Prometheus text exposition format.
     */
    public function toPrometheus(): string
    {
        $lines = [];

        // Counters
        foreach ($this->counters as $name => $values) {
            $lines[] = "# TYPE {$name} counter";
            foreach ($values as $labelKey => $val) {
                $lines[] = $name . $labelKey . ' ' . $val;
            }
        }

        // Gauges
        foreach ($this->gauges as $name => $values) {
            $lines[] = "# TYPE {$name} gauge";
            foreach ($values as $labelKey => $val) {
                $lines[] = $name . $labelKey . ' ' . $val;
            }
        }

        // Histograms (bucket +Inf, count, sum)
        foreach ($this->histograms as $name => $series) {
            $lines[] = "# TYPE {$name} histogram";
            foreach ($series as $labelKey => $entry) {
                $count = $entry['count'];
                $sum = $entry['sum'];
                $bucketLabels = $labelKey === ''
                    ? '{le="+Inf"}'
                    : substr($labelKey, 0, -1) . ',le="+Inf"}';
                $lines[] = "{$name}_bucket{$bucketLabels} {$count}";
                $lines[] = "{$name}_count{$labelKey} {$count}";
                $lines[] = "{$name}_sum{$labelKey} " . sprintf('%.4f', $sum);
            }
        }

        return implode("\n", $lines) . "\n";
    }

    public function reset(): void
    {
        $this->counters = [];
        $this->gauges = [];
        $this->histograms = [];
    }

    private function assertValidMetricName(string $name): void
    {
        if (!preg_match('/^[a-zA-Z_:][a-zA-Z0-9_:]*\z/', $name)) {
            throw new InvalidArgumentException("Invalid Prometheus metric name: [{$name}].");
        }
    }

    /**
     * @param array<string, string> $labels
     */
    private function formatLabels(array $labels): string
    {
        if (empty($labels)) {
            return '';
        }

        $pairs = [];
        ksort($labels);
        foreach ($labels as $k => $v) {
            if (!is_string($k) || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*\z/', $k)) {
                throw new InvalidArgumentException("Invalid Prometheus label key: [{$k}].");
            }
            $escaped = str_replace(["\\", '"', "\n", "\r"], ['\\\\', '\"', '\n', '\r'], (string) $v);
            $pairs[] = sprintf('%s="%s"', $k, $escaped);
        }

        return '{' . implode(',', $pairs) . '}';
    }
}

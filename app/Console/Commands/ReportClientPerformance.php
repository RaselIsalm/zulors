<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class ReportClientPerformance extends Command
{
    protected $signature = 'performance:summary {--days=1} {--metric=} {--build=} {--network=}';

    protected $description = 'Summarize sampled client latency by frontend build, network, and platform';

    public function handle(): int
    {
        $days = min(7, max(1, (int) $this->option('days')));
        $filters = [
            'metric' => $this->option('metric'),
            'build_version' => $this->option('build'),
            'network' => $this->option('network'),
        ];
        $groups = [];
        $marker = 'client_performance_batch ';

        foreach (range(0, $days - 1) as $offset) {
            $path = storage_path('logs/performance-'.now()->subDays($offset)->toDateString().'.log');
            if (! File::isFile($path)) {
                continue;
            }

            foreach (File::lines($path) as $line) {
                $start = strpos($line, $marker);
                if ($start === false) {
                    continue;
                }
                $json = trim(substr($line, $start + strlen($marker)));
                // The standard daily logger appends an optional Monolog context array.
                $json = preg_replace('/\s+\[\]$/', '', $json);
                $batch = json_decode($json, true);
                foreach (($batch['events'] ?? []) as $event) {
                    if (! is_array($event) || ! is_numeric($event['value'] ?? null)
                        || ! $this->matchesFilters($event, $filters)) {
                        continue;
                    }
                    $dimensions = array_map(
                        fn ($name) => (string) ($event[$name] ?? 'unknown'),
                        ['metric', 'build_version', 'variant', 'network', 'launch_context', 'category']
                    );
                    $key = implode('|', $dimensions);
                    $groups[$key]['dimensions'] = $dimensions;
                    $groups[$key]['values'][] = (float) $event['value'];
                    if (array_key_exists('status', $event)) {
                        $groups[$key]['requests'] = ($groups[$key]['requests'] ?? 0) + 1;
                        if ((int) $event['status'] === 0 || (int) $event['status'] >= 400) {
                            $groups[$key]['failures'] = ($groups[$key]['failures'] ?? 0) + 1;
                        }
                    }
                }
            }
        }

        if (empty($groups)) {
            $this->info('No sampled performance events matched the selected period and filters.');

            return self::SUCCESS;
        }

        ksort($groups);
        $rows = [];
        foreach ($groups as $group) {
            $values = $group['values'];
            sort($values, SORT_NUMERIC);
            $count = count($values);
            $percentile = fn ($percent) => round($values[(int) ceil($count * $percent) - 1], 2);
            $requests = $group['requests'] ?? 0;
            $rows[] = [
                ...$group['dimensions'], $count, $percentile(.50), $percentile(.75), $percentile(.95),
                $requests ? round(100 * ($group['failures'] ?? 0) / $requests, 2).'%' : '—',
            ];
        }

        $this->table(['Metric', 'Build', 'Platform', 'Network', 'Launch', 'Category', 'Samples', 'p50', 'p75', 'p95', 'API failures'], $rows);

        return self::SUCCESS;
    }

    private function matchesFilters(array $event, array $filters): bool
    {
        foreach ($filters as $key => $value) {
            if (filled($value) && (string) ($event[$key] ?? '') !== (string) $value) {
                return false;
            }
        }

        return true;
    }
}

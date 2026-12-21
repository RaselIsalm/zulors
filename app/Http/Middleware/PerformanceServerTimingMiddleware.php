<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PerformanceServerTimingMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('api/performance/events')) {
            return $next($request);
        }

        $startedAt = hrtime(true);
        $databaseStartedAt = $this->databaseDuration();
        $response = $next($request);
        $durationMs = round((hrtime(true) - $startedAt) / 1_000_000, 3);
        $existing = trim((string) $response->headers->get('Server-Timing', ''));
        $timing = 'app;dur='.$durationMs;
        foreach ($request->attributes->get('feed_timing', []) as $stage => $milliseconds) {
            $timing .= ', '.$stage.';dur='.round($milliseconds, 3);
        }
        $databaseMs = round($this->databaseDuration() - $databaseStartedAt, 3);
        if ($databaseMs > 0) {
            $timing .= ', db;dur='.$databaseMs;
        }

        $response->headers->set('Server-Timing', $existing === '' ? $timing : $existing.', '.$timing);
        $body = $response->getContent();
        if (is_string($body)) {
            $response->headers->set('X-Zulors-Response-Bytes', (string) strlen($body));
        }
        return $response;
    }

    private function databaseDuration(): float
    {
        $duration = 0.0;
        if (app()->bound('db')) {
            foreach (app('db')->getConnections() as $connection) {
                $duration += $connection->totalQueryDuration();
            }
        }

        return $duration;
    }
}

<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class MessengerTelemetry
{
    public function handle(Request $request, Closure $next)
    {
        $id = Str::isUuid($request->header('X-Request-ID', '')) ? $request->header('X-Request-ID') : (string) Str::uuid();
        $started = hrtime(true);
        $status = 500;
        try {
            $response = $next($request);
            $status = $response->getStatusCode();
            $response->headers->set('X-Request-ID', $id);
            return $response;
        } catch (\Throwable $error) {
            $status = method_exists($error, 'getStatusCode') ? $error->getStatusCode() : 500;
            throw $error;
        } finally {
            $duration = round((hrtime(true) - $started) / 1e6, 2);
            if ($status >= 400 || $duration >= 1000 || random_int(1, 100) <= 10) {
                logger()->channel('chat')->log($status >= 500 ? 'error' : 'info', 'Messenger request completed.', [
                    'request_id' => $id, 'route' => $request->route()?->uri(),
                    'method' => $request->method(), 'status' => $status, 'duration_ms' => $duration,
                    'actor_id' => $request->user()?->id,
                ]);
            }
        }
    }
}

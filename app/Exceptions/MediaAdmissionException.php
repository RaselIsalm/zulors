<?php

namespace App\Exceptions;

use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class MediaAdmissionException extends HttpException
{
    public function __construct(public readonly string $reason, string $message, int $retryAfter = 60)
    {
        parent::__construct(429, $message, null, ['Retry-After' => (string) $retryAfter]);
    }

    public function render(Request $request)
    {
        if (! $request->expectsJson() && ! $request->is('api/*')) {
            return null;
        }

        $headers = $this->getHeaders();

        return response()->json([
            'message' => $this->getMessage(),
            'code' => $this->reason,
            'retry_after' => (int) ($headers['Retry-After'] ?? 60),
        ], 429, $headers);
    }
}

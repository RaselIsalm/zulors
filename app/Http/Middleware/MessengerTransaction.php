<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class MessengerTransaction
{
    public function handle(Request $request, Closure $next)
    {
        if ($request->isMethod('GET')) return $next($request);
        app(\App\Services\Chat\ConversationAccess::class)->assertExpectedActor($request);
        try {
            return DB::transaction(function () use ($next, $request) {
                $response = $next($request);
                if ($response->getStatusCode() >= 400) throw new MessengerRejectedResponse($response);
                return $response;
            }, 3);
        } catch (MessengerRejectedResponse $rejected) {
            return $rejected->response;
        }
    }
}

final class MessengerRejectedResponse extends \RuntimeException
{
    public function __construct(public \Symfony\Component\HttpFoundation\Response $response) { parent::__construct('Messenger mutation rolled back.'); }
}

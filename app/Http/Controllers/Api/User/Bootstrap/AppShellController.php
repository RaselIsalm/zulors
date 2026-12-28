<?php

namespace App\Http\Controllers\Api\User\Bootstrap;

use App\Http\Controllers\Controller;
use App\Services\Timeline\FeedPolicy;
use App\Support\Bootstrap\AuthenticatedUserData;
use App\Support\Bootstrap\RuntimeEmbeds;
use Illuminate\Http\JsonResponse;

final class AppShellController extends Controller
{
    public function __invoke(RuntimeEmbeds $embeds): JsonResponse
    {
        $user = auth()->user();
        // Match protected-page admission; suspended users cannot revive cached auth.
        if ($user && in_array($user->status, [\App\Enums\User\UserStatus::BLOCKED, \App\Enums\User\UserStatus::SUSPENDED], true)) {
            return response()->json(['message'=>'Account is unavailable.'], 403, ['Cache-Control'=>'private, no-store']);
        }
        if ($user && $user->requiresOnboarding()) {
            return response()->json(['redirect'=>route('user.onboarding.index', 'profile')], 409, ['Cache-Control'=>'private, no-store']);
        }
        $reverb = config('realtime.reverb', []);
        return response()->json(['data'=>[
            'schema'=>1,
            'enabled'=>(bool) config('app.packaged_shell_enabled', true),
            'embeds'=>$embeds->toArray(),
            'auth'=>['status'=>(bool) $user, 'user'=>$user ? app(AuthenticatedUserData::class)->from($user) : null],
            'feed_policy_version'=>app(FeedPolicy::class)->cacheVersion($user),
            'realtime'=>['reverb'=>[
                'enabled'=>(bool) ($reverb['enabled'] ?? false) && filled($reverb['app_key'] ?? null),
                'app_key'=>$reverb['app_key'] ?? null, 'host'=>($reverb['host'] ?? null) ?: request()->getHost(),
                'scheme'=>($reverb['scheme'] ?? null) ?: 'https', 'port'=>(int) (($reverb['port'] ?? null) ?: 443),
            ]],
        ]], 200, ['Cache-Control'=>'private, no-store', 'Vary'=>'Cookie, Origin']);
    }
}

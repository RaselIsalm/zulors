<?php

namespace App\Http\Controllers\Api\User\Device;

use App\Http\Controllers\Controller;
use App\Models\UserPushToken;
use App\Traits\Http\Api\SupportsApiResponses;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;

class PushTokenController extends Controller
{
    use SupportsApiResponses;

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'token' => ['required', 'string', 'max:4096'],
            'provider' => ['nullable', 'string', 'in:fcm'],
            'platform' => ['nullable', 'string', 'in:android,web,ios'],
            'device_id' => ['nullable', 'string', 'max:128'],
            'device_name' => ['nullable', 'string', 'max:120'],
            'app_version' => ['nullable', 'string', 'max:60'],
        ]);

        if($validator->fails()) {
            $this->throwValidationError($validator);
        }

        $token = trim($request->string('token')->toString());
        $tokenHash = hash('sha256', $token);

        $pushToken = DB::transaction(function () use ($request, $token, $tokenHash) {
            $pushToken = UserPushToken::query()->updateOrCreate([
                'token_hash' => $tokenHash,
            ], [
                'user_id' => me()->id,
                'provider' => $request->string('provider', 'fcm')->toString(),
                'platform' => $request->string('platform', 'android')->toString(),
                'token' => $token,
                'device_id' => $request->input('device_id'),
                'device_name' => $request->input('device_name'),
                'app_version' => $request->input('app_version'),
                'last_used_at' => now(),
                'revoked_at' => null,
            ]);

            if(filled($pushToken->device_id)) {
                me()->pushTokens()->active()
                    ->where('provider', $pushToken->provider)
                    ->where('platform', $pushToken->platform)
                    ->where('device_id', $pushToken->device_id)
                    ->whereKeyNot($pushToken->id)
                    ->update(['revoked_at' => now()]);
            }

            return $pushToken;
        });

        if($request->hasSession()) {
            $request->session()->put('push_token_hash', $tokenHash);
        }

        logger()->channel('push')->info('Push token registered.', [
            'user_id' => me()->id,
            'token_id' => $pushToken->id,
            'platform' => $pushToken->platform,
            'app_version' => $pushToken->app_version,
        ]);

        return $this->responseSuccess([
            'data' => [
                'id' => $pushToken->id,
                'platform' => $pushToken->platform,
                'provider' => $pushToken->provider,
            ],
        ]);
    }

    public function destroy(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'token' => ['required', 'string', 'max:4096'],
        ]);

        if($validator->fails()) {
            $this->throwValidationError($validator);
        }

        me()->pushTokens()
            ->where('token_hash', hash('sha256', trim($request->string('token')->toString())))
            ->delete();

        return $this->responseSuccess([
            'data' => null,
        ]);
    }
}

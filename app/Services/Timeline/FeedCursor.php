<?php

namespace App\Services\Timeline;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

class FeedCursor
{
    public function encode(int $userId, string $type, string $sessionId, int $page): string
    {
        return Crypt::encryptString(json_encode([
            'user_id' => $userId,
            'type' => $type,
            'session_id' => $sessionId,
            'page' => $page,
        ]));
    }

    public function decode(string $cursor, int $userId, string $type, string $sessionId): ?int
    {
        try {
            $payload = json_decode(Crypt::decryptString($cursor), true);
        }
        catch (DecryptException|\JsonException $error) {
            return null;
        }

        if(! is_array($payload)
            || (int) ($payload['user_id'] ?? 0) !== $userId
            || ($payload['type'] ?? null) !== $type
            || ($payload['session_id'] ?? null) !== $sessionId
            || ! is_int($payload['page'] ?? null)
            || $payload['page'] < 2
            || $payload['page'] > 1000) {
            return null;
        }

        return $payload['page'];
    }
}

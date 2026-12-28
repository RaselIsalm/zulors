<?php

namespace App\Services\Timeline;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

class FeedCursor
{
    public function encode(int $userId, string $type, string $sessionId, int $page, ?int $offset = null): string
    {
        return Crypt::encryptString(json_encode([
            'user_id' => $userId,
            'type' => $type,
            'session_id' => $sessionId,
            'page' => $page,
            ...($offset === null ? [] : ['offset' => $offset]),
        ]));
    }

    public function decode(string $cursor, int $userId, string $type, string $sessionId): ?int
    {
        return $this->decodePayload($cursor, $userId, $type, $sessionId)['page'] ?? null;
    }

    /** @return array{page: int, offset: int}|null */
    public function decodeOffset(string $cursor, int $userId, string $type, string $sessionId): ?array
    {
        $payload = $this->decodePayload($cursor, $userId, $type, $sessionId);
        $offset = $payload['offset'] ?? null;

        return is_int($offset) && $offset > 0
            ? ['page' => $payload['page'], 'offset' => $offset]
            : null;
    }

    private function decodePayload(string $cursor, int $userId, string $type, string $sessionId): ?array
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
            || $payload['page'] > 100000) {
            return null;
        }

        return $payload;
    }
}

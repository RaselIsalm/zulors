<?php

namespace App\Services\Ad;

use InvalidArgumentException;

class AdUrlNormalizer
{
    public function normalize(?string $url): ?string
    {
        $url = trim((string) $url);

        if($url === '') {
            return null;
        }

        // Keep server validation in sync with the builder: a bare host such as
        // example.com is normalized to HTTPS before it is persisted.
        if (! preg_match('/^[a-z][a-z0-9+.-]*:\/\//i', $url)) {
            if (str_starts_with($url, '/')) throw new InvalidArgumentException('Enter a valid destination URL.');
            $url = 'https://'.$url;
        }

        if(! filter_var($url, FILTER_VALIDATE_URL)) {
            throw new InvalidArgumentException('Enter a valid destination URL.');
        }

        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');

        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new InvalidArgumentException('Destination URL must use http or https.');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException('Enter a destination URL without a username or password.');
        }

        return $url;
    }
}

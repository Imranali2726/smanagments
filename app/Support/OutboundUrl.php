<?php

namespace App\Support;

use Closure;
use InvalidArgumentException;

/**
 * Checks a URL typed in by a school before the server calls it: https only, and never an
 * address inside our own network (localhost, 10.x, 192.168.x, cloud metadata…).
 */
class OutboundUrl
{
    /** Host => list of IPv4 addresses. Replaced in tests. */
    public static ?Closure $resolver = null;

    /**
     * @return array Guzzle options that pin the connection to the checked address and refuse redirects
     *
     * @throws InvalidArgumentException when the URL may not be called
     */
    public static function check(string $url): array
    {
        $p = parse_url($url);
        $host = strtolower($p['host'] ?? '');
        if (($p['scheme'] ?? '') !== 'https' || $host === '' || isset($p['user']) || isset($p['pass'])) {
            throw new InvalidArgumentException('The API URL must start with https:// and contain no username or password.');
        }

        $ips = filter_var(trim($host, '[]'), FILTER_VALIDATE_IP)
            ? [trim($host, '[]')]
            : (static::$resolver ? (static::$resolver)($host) : (gethostbynamel($host) ?: []));
        if (! $ips) {
            throw new InvalidArgumentException("The address {$host} was not found. Check the API URL.");
        }
        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new InvalidArgumentException('This API URL points to a private address and cannot be used.');
            }
        }

        return ['allow_redirects' => false, 'curl' => [
            CURLOPT_RESOLVE => [$host.':'.($p['port'] ?? 443).':'.$ips[0]],
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
        ]];
    }
}

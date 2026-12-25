<?php

/**
 * The address of the browser making this request, for rate limiting.
 *
 * Behind a reverse proxy (the normal Docker setup) REMOTE_ADDR is the proxy, so every visitor would share
 * one address. X-Forwarded-For is therefore read, but only when the request really comes from a proxy we
 * trust, and then from the right: the proxy appends the address it saw, anything further left is
 * client-supplied and can be forged.
 *
 * Trusted proxies: MATHUB_TRUSTED_PROXIES (comma-separated IPs or CIDRs; "none" trusts nobody). When unset,
 * private and loopback addresses count as proxies (Docker networks, localhost).
 */
final class ClientIp
{
    public static function get(): string
    {
        $remote = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        if ($remote === '' || !self::trusted($remote)) {
            return $remote;
        }
        $xff = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
        if ($xff === '') {
            return $remote;
        }
        $hops = array_reverse(array_map('trim', explode(',', $xff)));
        foreach (array_slice($hops, 0, 10) as $hop) {
            if (filter_var($hop, FILTER_VALIDATE_IP) === false) {
                return $remote; // garbage: do not guess
            }
            if (!self::trusted($hop)) {
                return $hop;
            }
        }
        return $remote;
    }

    private static function trusted(string $ip): bool
    {
        $conf = getenv('MATHUB_TRUSTED_PROXIES');
        if (is_string($conf) && trim($conf) !== '') {
            foreach (array_map('trim', explode(',', $conf)) as $entry) {
                if ($entry !== '' && $entry !== 'none' && self::inRange($ip, $entry)) {
                    return true;
                }
            }
            return false;
        }
        return filter_var($ip, FILTER_VALIDATE_IP) !== false
            && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    private static function inRange(string $ip, string $entry): bool
    {
        [$net, $bits] = array_pad(explode('/', $entry, 2), 2, null);
        $a = @inet_pton($ip);
        $b = @inet_pton((string)$net);
        if ($a === false || $b === false || strlen($a) !== strlen($b)) {
            return false;
        }
        $bits = $bits === null ? strlen($a) * 8 : max(0, min(strlen($a) * 8, (int)$bits));
        $bytes = intdiv($bits, 8);
        if (substr($a, 0, $bytes) !== substr($b, 0, $bytes)) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;
        return (ord($a[$bytes]) & $mask) === (ord($b[$bytes]) & $mask);
    }
}

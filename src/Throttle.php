<?php

/**
 * Small sliding-window rate limiter backed by files in data/throttle/ (one file per bucket, locked).
 *
 * Limits are meant to be generous: a whole classroom shares one public address, so per-address limits on
 * things students do together (starting an attempt, typing the code) must stay well above class size.
 * Keys are hashed before they are stored.
 */
final class Throttle
{
    private const MAX_KEYS = 5000;

    private static function file(string $bucket): string
    {
        return Config::dataDir() . '/throttle/' . preg_replace('/[^a-z0-9_-]/i', '_', $bucket) . '.json';
    }

    /** @return mixed whatever $fn returns; $fn(array &$hits) works on [keyHash => [timestamps]] */
    private static function with(string $bucket, int $window, callable $fn)
    {
        $file = self::file($bucket);
        if (!is_dir(dirname($file))) {
            @mkdir(dirname($file), 0770, true);
        }
        $fh = @fopen($file, 'c+');
        if ($fh === false) {
            $none = [];
            return $fn($none); // cannot store state: fail open rather than lock everybody out
        }
        flock($fh, LOCK_EX);
        try {
            $hits = json_decode((string)stream_get_contents($fh), true);
            $hits = is_array($hits) ? $hits : [];
            $cut = time() - $window;
            foreach ($hits as $k => $list) {
                $hits[$k] = array_values(array_filter((array)$list, fn($t) => $t > $cut));
                if ($hits[$k] === []) {
                    unset($hits[$k]);
                }
            }
            if (count($hits) > self::MAX_KEYS) {
                $hits = array_slice($hits, -self::MAX_KEYS, null, true);
            }
            $result = $fn($hits);
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, json_encode($hits));
            return $result;
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    private static function k(string $key): string
    {
        return substr(hash('sha256', $key), 0, 24);
    }

    /** Counts this request and says whether it is still within $limit per $window seconds. */
    public static function allow(string $bucket, string $key, int $limit, int $window): bool
    {
        return (bool)self::with($bucket, $window, function (array &$hits) use ($key, $limit): bool {
            $k = self::k($key);
            $hits[$k][] = time();
            return count($hits[$k]) <= $limit;
        });
    }

    /** True while $key already has $limit or more recorded hits in the window (does not count). */
    public static function exceeded(string $bucket, string $key, int $limit, int $window): bool
    {
        return (bool)self::with($bucket, $window, function (array &$hits) use ($key, $limit): bool {
            return count($hits[self::k($key)] ?? []) >= $limit;
        });
    }

    /** Records one event (a failure) for $key. */
    public static function record(string $bucket, string $key, int $window): void
    {
        self::with($bucket, $window, function (array &$hits) use ($key): void {
            $hits[self::k($key)][] = time();
        });
    }

    public static function clear(string $bucket, string $key, int $window = 3600): void
    {
        self::with($bucket, $window, function (array &$hits) use ($key): void {
            unset($hits[self::k($key)]);
        });
    }
}

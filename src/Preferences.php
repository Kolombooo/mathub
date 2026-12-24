<?php

/**
 * The teacher's interface preferences (language, theme, shortcuts, default tabs...).
 * Kept on the server in data/preferences.json so they follow the teacher to any browser.
 * Only whitelisted keys with validated shapes are stored.
 */
final class Preferences
{
    private const THEMES = ['system', 'light', 'dark'];
    private const LANGS = ['en', 'cs'];

    private static function file(): string
    {
        return Config::dataDir() . '/preferences.json';
    }

    public static function all(): array
    {
        $path = self::file();
        if (!is_file($path)) {
            return [];
        }
        $data = json_decode((string)file_get_contents($path), true);
        return is_array($data) ? $data : [];
    }

    /** Merges a patch of known keys into the stored preferences and returns the result. */
    public static function update(array $patch): array
    {
        $current = self::all();
        foreach ($patch as $key => $value) {
            $clean = self::clean((string)$key, $value);
            if ($clean !== null) {
                $current[$key] = $clean;
            }
        }
        $dir = Config::dataDir();
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $tmp = self::file() . '.' . bin2hex(random_bytes(4)) . '.tmp';
        file_put_contents($tmp, json_encode($current, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
        rename($tmp, self::file());
        return $current;
    }

    private static function clean(string $key, mixed $v): mixed
    {
        switch ($key) {
            case 'lang':
                return is_string($v) && in_array($v, self::LANGS, true) ? $v : null;
            case 'theme':
                return is_string($v) && in_array($v, self::THEMES, true) ? $v : null;
            case 'markingByQuestion':
                return is_bool($v) ? $v : null;
            case 'defaultTabs':
                return self::stringMap($v, 40);
            case 'shortcuts':
                if (!is_array($v)) {
                    return null;
                }
                $keys = self::stringMap($v['keys'] ?? [], 40) ?? [];
                $hiddenRaw = is_array($v['hidden'] ?? null) ? $v['hidden'] : [];
                $hidden = [];
                foreach ($hiddenRaw as $k => $on) {
                    if (is_string($k) && strlen($k) <= 40 && count($hidden) < 100) {
                        $hidden[$k] = (bool)$on;
                    }
                }
                return ['show' => ($v['show'] ?? true) !== false, 'keys' => (object)$keys, 'hidden' => (object)$hidden];
        }
        return null;
    }

    private static function stringMap(mixed $v, int $maxLen): ?array
    {
        if (!is_array($v)) {
            return null;
        }
        $out = [];
        foreach ($v as $k => $val) {
            if (is_string($k) && is_string($val) && strlen($k) <= $maxLen && strlen($val) <= $maxLen && count($out) < 100) {
                $out[$k] = $val;
            }
        }
        return $out;
    }
}

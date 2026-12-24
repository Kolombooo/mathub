<?php

final class I18n
{
    /** Search key: lowercase with diacritics removed (Czech "Říha" == "riha"). Works without ext-intl. */
    public static function fold(string $x): string
    {
        $x = mb_strtolower($x);
        if (class_exists('Normalizer')) {
            $x = preg_replace('/\p{Mn}+/u', '', Normalizer::normalize($x, Normalizer::FORM_D)) ?? $x;
        }
        return strtr($x, [
            'á' => 'a', 'ä' => 'a', 'č' => 'c', 'ď' => 'd', 'é' => 'e', 'ě' => 'e', 'ë' => 'e', 'í' => 'i', 'ľ' => 'l', 'ĺ' => 'l',
            'ł' => 'l', 'ň' => 'n', 'ń' => 'n', 'ó' => 'o', 'ö' => 'o', 'ô' => 'o', 'ř' => 'r', 'ŕ' => 'r', 'š' => 's', 'ś' => 's',
            'ť' => 't', 'ú' => 'u', 'ů' => 'u', 'ü' => 'u', 'ý' => 'y', 'ž' => 'z', 'ź' => 'z', 'ż' => 'z', 'ą' => 'a', 'ę' => 'e',
        ]);
    }

    private const DEFAULT_LANG = 'en';

    /** @var array<string, array<string, string>> */
    private static array $cache = [];

    public static function dir(): string
    {
        return dirname(__DIR__) . '/lang';
    }

    /** Edited copies of language files live in the data volume so they survive redeploys. */
    private static function customDir(): string
    {
        return Config::dataDir() . '/lang';
    }

    private static function pathFor(string $code): ?string
    {
        $code = basename($code);
        foreach ([self::customDir(), self::dir()] as $dir) {
            if (is_file($dir . '/' . $code . '.json')) {
                return $dir . '/' . $code . '.json';
            }
        }
        return null;
    }

    /** Raw JSON text of a language file (edited copy if there is one). */
    public static function raw(string $code): ?string
    {
        $path = self::pathFor($code);
        return $path === null ? null : (string)file_get_contents($path);
    }

    public static function isCustomized(string $code): bool
    {
        return is_file(self::customDir() . '/' . basename($code) . '.json');
    }

    /**
     * Save an edited language file. Returns an error message, or null on success.
     * The text must be a JSON object of strings with a "_name".
     */
    public static function saveRaw(string $code, string $json): ?string
    {
        if (!self::isAvailable($code)) {
            return self::ui('Unknown language.');
        }
        $data = json_decode($json, true);
        if (!is_array($data) || array_is_list($data) && $data !== []) {
            return self::ui('The text is not valid JSON (an object is expected).');
        }
        foreach ($data as $k => $v) {
            if (!is_string($v)) {
                return self::ui('Every value must be a string: {key}', ['key' => (string)$k]);
            }
        }
        if (trim($data['_name'] ?? '') === '') {
            return self::ui('"_name" is required.');
        }
        $dir = self::customDir();
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            return self::ui('Could not save.');
        }
        $out = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $tmp = $dir . '/' . basename($code) . '.' . bin2hex(random_bytes(4)) . '.tmp';
        file_put_contents($tmp, $out, LOCK_EX);
        rename($tmp, $dir . '/' . basename($code) . '.json');
        unset(self::$cache[basename($code)]);
        return null;
    }

    /** Drop the edited copy and go back to the shipped file. */
    public static function resetCustom(string $code): void
    {
        $path = self::customDir() . '/' . basename($code) . '.json';
        if (is_file($path)) {
            unlink($path);
        }
        unset(self::$cache[basename($code)]);
    }

    /** Language used for the teacher UI and as default for new classes/topics (env MATHUB_LANG, default Czech). */
    public static function defaultLang(): string
    {
        $lang = getenv('MATHUB_LANG') ?: 'cs';
        return self::isAvailable($lang) ? basename($lang) : self::DEFAULT_LANG;
    }

    /**
     * Translate an interface string whose key is its English text.
     * Placeholders like {n} are replaced from $params. Falls back to the English text.
     *
     * @param array<string, string|int|float> $params
     */
    public static function ui(string $text, array $params = []): string
    {
        $out = self::t(self::defaultLang(), $text);
        foreach ($params as $k => $v) {
            $out = str_replace('{' . $k . '}', (string)$v, $out);
        }
        return $out;
    }

    /** @return list<array{code: string, name: string}> */
    public static function available(): array
    {
        $out = [];
        foreach (glob(self::dir() . '/*.json') ?: [] as $file) {
            $code = basename($file, '.json');
            $data = self::load($code);
            $out[] = ['code' => $code, 'name' => $data['_name'] ?? $code];
        }
        usort($out, fn($a, $b) => strcasecmp($a['name'], $b['name']));
        return $out;
    }

    public static function isAvailable(string $code): bool
    {
        return is_file(self::dir() . '/' . basename($code) . '.json');  // custom copies only override shipped languages
    }

    /** @return array<string, string> */
    public static function load(string $code): array
    {
        $code = basename($code);
        if (isset(self::$cache[$code])) {
            return self::$cache[$code];
        }
        $path = self::pathFor($code);
        $data = $path !== null ? (json_decode((string)file_get_contents($path), true) ?: []) : [];
        return self::$cache[$code] = $data;
    }

    public static function t(string $code, string $key): string
    {
        $data = self::load($code);
        if (isset($data[$key])) {
            return $data[$key];
        }
        if ($code !== self::DEFAULT_LANG) {
            $fallback = self::load(self::DEFAULT_LANG);
            if (isset($fallback[$key])) {
                return $fallback[$key];
            }
        }
        return $key;
    }

    /** All strings whose key starts with $prefix (English fallback merged in). */
    public static function group(string $code, string $prefix): array
    {
        $merged = array_merge(self::load(self::DEFAULT_LANG), self::load($code));
        return array_filter($merged, fn($k) => strpos($k, $prefix) === 0, ARRAY_FILTER_USE_KEY);
    }
}

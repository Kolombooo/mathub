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
        $dir = self::dir();
        if (!is_dir($dir)) {
            return [];
        }
        $out = [];
        foreach (glob($dir . '/*.json') as $file) {
            $code = basename($file, '.json');
            $data = self::load($code);
            $out[] = ['code' => $code, 'name' => $data['_name'] ?? $code];
        }
        usort($out, fn($a, $b) => strcasecmp($a['name'], $b['name']));
        return $out;
    }

    public static function isAvailable(string $code): bool
    {
        return is_file(self::dir() . '/' . basename($code) . '.json');
    }

    /** @return array<string, string> */
    public static function load(string $code): array
    {
        $code = basename($code);
        if (isset(self::$cache[$code])) {
            return self::$cache[$code];
        }
        $path = self::dir() . '/' . $code . '.json';
        $data = is_file($path) ? (json_decode((string)file_get_contents($path), true) ?: []) : [];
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

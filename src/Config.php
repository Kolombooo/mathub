<?php

final class Config
{
    public static function contentDir(): string
    {
        return rtrim((string)(getenv('MATHUB_CONTENT_DIR') ?: dirname(__DIR__) . '/content'), '/');
    }

    public static function dataDir(): string
    {
        return rtrim((string)(getenv('MATHUB_DATA_DIR') ?: dirname(__DIR__) . '/data'), '/');
    }

    public static function usersFile(): string
    {
        return self::dataDir() . '/users.json';
    }
}

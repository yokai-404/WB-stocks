<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Маскирование секретов перед записью в лог.
 * Заголовки пишем «как есть», но токен авторизации в лог попадать не должен.
 */
final class Masker
{
    private const SENSITIVE_HEADERS = [
        'authorization',
        'proxy-authorization',
        'cookie',
        'set-cookie',
        'x-api-key',
    ];

    public const MASK = '***';

    /**
     * @param  array<string, string|array<int, string>>  $headers
     * @return array<string, string>
     */
    public static function headers(array $headers): array
    {
        $out = [];

        foreach ($headers as $name => $value) {
            $value = is_array($value) ? implode(', ', $value) : (string) $value;
            $out[(string) $name] = in_array(strtolower((string) $name), self::SENSITIVE_HEADERS, true)
                ? self::MASK
                : $value;
        }

        return $out;
    }

    /** Убирает токен из произвольного текста (URL, тело ответа, текст исключения). */
    public static function text(string $text, ?string $token): string
    {
        if ($token === null || $token === '') {
            return $text;
        }

        return str_replace($token, self::MASK, $text);
    }
}

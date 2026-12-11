<?php

declare(strict_types=1);

namespace App\Services\Wb;

/** Ответ WB (или сетевая ошибка, если status === null). */
final class WbResult
{
    /**
     * @param  array<string, mixed>|null  $json
     * @param  array<string, mixed>  $headers
     */
    public function __construct(
        public readonly ?int $status,
        public readonly ?array $json,
        public readonly string $body,
        public readonly ?string $transportError = null,
        public readonly array $headers = [],
    ) {
    }

    public function ok(): bool
    {
        return $this->status !== null && $this->status >= 200 && $this->status < 300;
    }

    /** Временная ошибка: сеть, 429, 5xx. Только такие запросы имеет смысл повторять. */
    public function isTransient(): bool
    {
        return $this->status === null || $this->status === 429 || $this->status >= 500;
    }

    /** Ошибка, которая не пройдёт от повторов и деления пачки: токен, права, склад. */
    public function isFatal(): bool
    {
        return in_array($this->status, [401, 403, 404], true);
    }

    public function summary(): string
    {
        if ($this->status === null) {
            return 'сетевая ошибка: ' . ($this->transportError ?? 'нет ответа');
        }

        $body = trim($this->body);
        if (mb_strlen($body) > 300) {
            $body = mb_substr($body, 0, 300) . '…';
        }

        return "HTTP {$this->status}" . ($body !== '' ? ": {$body}" : '');
    }

    /** Секунд до повтора по заголовкам WB, если они есть. */
    public function retryAfterSeconds(): ?int
    {
        foreach ($this->headers as $name => $value) {
            if (in_array(strtolower((string) $name), ['retry-after', 'x-ratelimit-retry'], true)) {
                $value = is_array($value) ? (string) ($value[0] ?? '') : (string) $value;
                if (ctype_digit($value)) {
                    return (int) $value;
                }
            }
        }

        return null;
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Wb;

use App\Support\Masker;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Тонкий клиент API продавца Wildberries.
 *
 *  - адреса и токен только из настроек;
 *  - в лог пишется каждый запрос и ответ целиком, токен маскируется;
 *  - повторяются только временные ошибки (сеть, 429, 5xx), остальное возвращается как есть.
 *
 * Формат запросов и ответов нужно сверить с учебным WB, как только придёт токен.
 */
final class WbClient
{
    /** @param array<string, mixed> $cfg содержимое config('wb') */
    public function __construct(private readonly array $cfg)
    {
    }

    /** Склады продавца (только чтение): GET /api/v3/warehouses */
    public function warehouses(): WbResult
    {
        return $this->request('GET', 'marketplace', '/api/v3/warehouses');
    }

    /**
     * Страница карточек: POST /content/v2/get/cards/list.
     *
     * @param  array{updatedAt:?string,nmID:?int}|null  $cursor
     */
    public function cardsPage(?array $cursor, int $limit): WbResult
    {
        $cursorBody = ['limit' => $limit];
        if ($cursor !== null && ($cursor['updatedAt'] ?? null) !== null) {
            $cursorBody['updatedAt'] = $cursor['updatedAt'];
            $cursorBody['nmID'] = $cursor['nmID'];
        }

        return $this->request('POST', 'content', '/content/v2/get/cards/list', [
            'settings' => [
                'cursor' => $cursorBody,
                'filter' => ['withPhoto' => -1],
            ],
        ]);
    }

    /**
     * Обновить остатки: PUT /api/v3/stocks/{warehouseId}.
     *
     * @param  list<array{chrtId:int,amount:int}>  $stocks  до 1000 записей
     */
    public function putStocks(int $warehouseId, array $stocks): WbResult
    {
        return $this->request('PUT', 'marketplace', "/api/v3/stocks/{$warehouseId}", ['stocks' => $stocks]);
    }

    /**
     * Прочитать остатки: POST /api/v3/stocks/{warehouseId}.
     *
     * @param  list<int>  $chrtIds
     */
    public function getStocks(int $warehouseId, array $chrtIds): WbResult
    {
        return $this->request('POST', 'marketplace', "/api/v3/stocks/{$warehouseId}", ['chrtIds' => $chrtIds]);
    }

    /**
     * Поиск карточек по тексту (артикул, nmID, баркод): POST /content/v2/get/cards/list
     * или, для корзины карточек, POST /content/v2/get/cards/trash.
     */
    public function cardsSearch(string $text, bool $trash = false): WbResult
    {
        $path = $trash ? '/content/v2/get/cards/trash' : '/content/v2/get/cards/list';

        return $this->request('POST', 'content', $path, [
            'settings' => [
                'sort'   => ['ascending' => false],
                'cursor' => ['limit' => 100],
                'filter' => ['textSearch' => $text, 'withPhoto' => -1],
            ],
        ]);
    }

    /** @param  array<string, mixed>|null  $json */
    private function request(string $method, string $api, string $path, ?array $json = null): WbResult
    {
        $token = (string) ($this->cfg['token'] ?? '');
        if ($token === '') {
            throw new RuntimeException('Не задан WB_TOKEN в .env');
        }

        $url = rtrim((string) $this->cfg[$api . '_url'], '/') . $path;
        $headers = ['Authorization' => $token, 'Accept' => 'application/json'];

        $attempts = max(1, (int) $this->cfg['http']['retries']);
        $delayMs = max(0, (int) $this->cfg['http']['retry_delay_ms']);
        $maxDelayMs = (int) $this->cfg['http']['retry_max_delay_ms'];

        for ($attempt = 1; ; $attempt++) {
            $result = $this->sendOnce($method, $url, $headers, $json, $attempt, $token);

            if (! $result->isTransient() || $attempt >= $attempts) {
                return $result;
            }

            $wait = $delayMs * (2 ** ($attempt - 1));
            $hinted = $result->retryAfterSeconds();
            if ($hinted !== null) {
                $wait = max($wait, $hinted * 1000);
            }
            $wait = min($wait, $maxDelayMs);

            $this->log()->warning('WB: временная ошибка, повтор запроса', [
                'attempt' => $attempt,
                'wait_ms' => $wait,
                'result'  => Masker::text($result->summary(), $token),
            ]);

            usleep($wait * 1000);
        }
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>|null  $json
     */
    private function sendOnce(string $method, string $url, array $headers, ?array $json, int $attempt, string $token): WbResult
    {
        $this->log()->info('WB запрос', [
            'attempt' => $attempt,
            'method'  => $method,
            'url'     => Masker::text($url, $token),
            'headers' => Masker::headers($headers),
            'body'    => $this->bodyForLog($json === null ? '' : (string) json_encode($json, JSON_UNESCAPED_UNICODE), $token),
        ]);

        $startedAt = microtime(true);

        try {
            $response = Http::withHeaders($headers)
                ->timeout((int) $this->cfg['http']['timeout'])
                ->connectTimeout((int) $this->cfg['http']['connect_timeout'])
                ->send($method, $url, $json === null ? [] : ['json' => $json]);
        } catch (ConnectionException $e) {
            $message = Masker::text($e->getMessage(), $token);

            $this->log()->error('WB сетевая ошибка', [
                'method'     => $method,
                'url'        => Masker::text($url, $token),
                'elapsed_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                'error'      => $message,
            ]);

            return new WbResult(null, null, '', $message);
        }

        $body = $response->body();
        $decoded = $response->json();
        $responseHeaders = $response->headers();

        $this->log()->info('WB ответ', [
            'method'     => $method,
            'url'        => Masker::text($url, $token),
            'status'     => $response->status(),
            'elapsed_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            'headers'    => Masker::headers($responseHeaders),
            'body'       => $this->bodyForLog($body, $token),
        ]);

        return new WbResult(
            $response->status(),
            is_array($decoded) ? $decoded : null,
            $body,
            null,
            $responseHeaders,
        );
    }

    private function bodyForLog(string $body, string $token): string
    {
        $body = Masker::text($body, $token);
        $limit = (int) ($this->cfg['http']['log_body_limit'] ?? 0);

        if ($limit > 0 && mb_strlen($body) > $limit) {
            return mb_substr($body, 0, $limit) . '… [обрезано, всего ' . mb_strlen($body) . ' симв.]';
        }

        return $body;
    }

    private function log(): LoggerInterface
    {
        return Log::channel('wb');
    }
}

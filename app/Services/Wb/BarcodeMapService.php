<?php

declare(strict_types=1);

namespace App\Services\Wb;

use App\Models\BarcodeMap;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Карта «баркод → chrtId».
 *
 * WB принимает остатки по chrtId (ID размера), а склад отдаёт баркоды. Соответствие берём
 * из Content API (POST /content/v2/get/cards/list: cards[].sizes[].chrtID и .skus[])
 * и кэшируем в БД, чтобы не листать все карточки каждую минуту.
 *
 * Перезагрузка карты: когда она пуста, когда истёк TTL, либо когда в файле появились
 * неизвестные баркоды (не чаще min_refresh_minutes).
 *
 * ВНИМАНИЕ: ключи массивов с баркодами PHP превращает в int. Доступ по $map[$barcode]
 * работает, а при переборе ключ нужно приводить к (string).
 */
final class BarcodeMapService
{
    private const REFRESHED_AT_KEY = 'wb:map:refreshed_at';

    /** @param array<string, mixed> $cfg содержимое config('wb') */
    public function __construct(
        private readonly WbClient $wb,
        private readonly array $cfg,
    ) {
    }

    /**
     * @param  list<string>  $barcodes
     * @return array<int|string, int> баркод => chrtId (только найденные)
     */
    public function resolve(array $barcodes): array
    {
        $map = $this->lookup($barcodes);
        $missing = count($barcodes) - count($map);

        if ($this->shouldRefresh($missing)) {
            $this->refresh();
            $map = $this->lookup($barcodes);
        }

        return $map;
    }

    /**
     * Все известные chrtId (нужно для режима «файл устарел»).
     *
     * @return list<int>
     */
    public function allChrtIds(): array
    {
        if ($this->shouldRefresh(0)) {
            $this->refresh();
        }

        return BarcodeMap::query()->distinct()->pluck('chrt_id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * @param  list<string>  $barcodes
     * @return array<int|string, int>
     */
    private function lookup(array $barcodes): array
    {
        $map = [];

        // SQLite ограничивает число параметров в запросе, поэтому порциями.
        foreach (array_chunk($barcodes, 500) as $chunk) {
            $rows = BarcodeMap::query()->whereIn('barcode', $chunk)->pluck('chrt_id', 'barcode');
            foreach ($rows as $barcode => $chrtId) {
                $map[(string) $barcode] = (int) $chrtId;
            }
        }

        return $map;
    }

    /** Привязка к адресу и токену: при смене окружения карту обязательно перезагружаем. */
    private function refreshKey(): string
    {
        return self::REFRESHED_AT_KEY . ':' . md5(($this->cfg['content_url'] ?? '') . '|' . ($this->cfg['token'] ?? ''));
    }

    private function shouldRefresh(int $missing): bool
    {
        $refreshedAt = Cache::get($this->refreshKey());

        if ($refreshedAt === null || ! BarcodeMap::query()->exists()) {
            return true;
        }

        $ageMinutes = (time() - (int) $refreshedAt) / 60;

        if ($ageMinutes >= (int) $this->cfg['map']['ttl_minutes']) {
            return true;
        }

        return $missing > 0 && $ageMinutes >= (int) $this->cfg['map']['min_refresh_minutes'];
    }

    /** Полная перезагрузка карты из Content API. Возвращает число пар «баркод → chrtId». */
    public function refresh(): int
    {
        $log = Log::channel('wb');
        $startedAt = now();
        $limit = (int) $this->cfg['map']['page_limit'];
        $maxPages = (int) $this->cfg['map']['max_pages'];

        $cursor = null;
        $pages = 0;
        $seen = 0;

        do {
            $result = $this->wb->cardsPage($cursor, $limit);

            if (! $result->ok() || $result->json === null) {
                throw new WbApiException('Content API: не удалось получить карточки — ' . $result->summary());
            }

            $cards = $result->json['cards'] ?? [];
            $rows = [];

            foreach ($cards as $card) {
                foreach (($card['sizes'] ?? []) as $size) {
                    $chrtId = $size['chrtID'] ?? null;
                    if (! $chrtId) {
                        continue;
                    }

                    foreach (($size['skus'] ?? []) as $sku) {
                        $rows[] = [
                            'barcode'     => (string) $sku,
                            'chrt_id'     => (int) $chrtId,
                            'nm_id'       => $card['nmID'] ?? null,
                            'vendor_code' => $card['vendorCode'] ?? null,
                            'synced_at'   => $startedAt->toDateTimeString(),
                        ];
                    }
                }
            }

            // 5 колонок × 150 строк = 750 параметров, в пределах лимита SQLite (999).
            foreach (array_chunk($rows, 150) as $chunk) {
                BarcodeMap::query()->upsert($chunk, ['barcode'], ['chrt_id', 'nm_id', 'vendor_code', 'synced_at']);
            }

            $seen += count($rows);
            $pages++;

            $next = $result->json['cursor'] ?? [];
            $cursor = [
                'updatedAt' => $next['updatedAt'] ?? null,
                'nmID'      => $next['nmID'] ?? null,
            ];
        } while (count($cards) >= $limit && $cursor['updatedAt'] !== null && $pages < $maxPages);

        if ($seen === 0) {
            // Пустой ответ не должен стирать рабочую карту.
            $log->warning('WB: Content API вернул 0 баркодов, карта не обновлена');
            Cache::forever($this->refreshKey(), time());

            return 0;
        }

        // Удаляем только после полного успешного обхода: баркоды, которых больше нет в WB.
        BarcodeMap::query()->where('synced_at', '<', $startedAt->toDateTimeString())->delete();
        Cache::forever($this->refreshKey(), time());

        $log->info('WB: карта баркод→chrtId обновлена', ['pairs' => $seen, 'pages' => $pages]);

        return $seen;
    }
}

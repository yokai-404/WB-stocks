<?php

namespace App\Console\Commands;

use App\Services\Stocks\CsvStockReader;
use App\Services\Wb\BarcodeMapService;
use App\Services\Wb\WbClient;
use Illuminate\Console\Command;
use Throwable;

/**
 * Проверка без записи в WB: только запросы на чтение.
 * Полные запросы и ответы при этом пишутся в storage/logs/wb-*.log.
 */
class WbCheckCommand extends Command
{
    protected $signature = 'wb:check {--no-map : Не перезагружать карту баркод→chrtId}';

    protected $description = 'Проверить токен, склад, карточки и сопоставление баркодов (без изменения остатков)';

    public function handle(WbClient $wb, BarcodeMapService $map, CsvStockReader $reader): int
    {
        if (! filled(config('wb.token'))) {
            $this->error('Не задан WB_TOKEN в .env');

            return self::FAILURE;
        }

        try {
            // 1. Склады
            $this->info('1. Склады (GET /api/v3/warehouses)');
            $result = $wb->warehouses();
            $this->line('   ' . ($result->ok() ? 'HTTP ' . $result->status : $result->summary()));

            if (! $result->ok() || $result->json === null) {
                return self::FAILURE;
            }

            $warehouses = array_values($result->json);
            $this->table(
                ['id', 'name', 'другие поля'],
                array_map(fn ($w) => [
                    $w['id'] ?? '?',
                    $w['name'] ?? '?',
                    implode(', ', array_diff(array_keys((array) $w), ['id', 'name'])),
                ], $warehouses),
            );

            $warehouseId = config('wb.warehouse_id') ?: (count($warehouses) === 1 ? ($warehouses[0]['id'] ?? null) : null);
            if (! $warehouseId) {
                $this->warn('   Складов несколько — укажите нужный в WB_WAREHOUSE_ID.');
            }

            // 2. Карточки: формат ответа
            $this->info('2. Карточки (POST /content/v2/get/cards/list), первые 3');
            $result = $wb->cardsPage(null, 3);
            $this->line('   ' . ($result->ok() ? 'HTTP ' . $result->status : $result->summary()));

            if (! $result->ok() || $result->json === null) {
                return self::FAILURE;
            }

            $cards = $result->json['cards'] ?? [];
            $this->line('   Карточек в ответе: ' . count($cards) . '; cursor: ' . json_encode($result->json['cursor'] ?? null));

            if ($cards !== []) {
                $sample = [
                    'nmID'       => $cards[0]['nmID'] ?? null,
                    'vendorCode' => $cards[0]['vendorCode'] ?? null,
                    'sizes'      => $cards[0]['sizes'] ?? null,
                ];
                $this->line('   Пример (нужны sizes[].chrtID и sizes[].skus):');
                $this->line(json_encode($sample, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            }

            // 3. Карта баркод → chrtId
            if (! $this->option('no-map')) {
                $this->info('3. Загрузка карты баркод → chrtId');
                $this->line('   Пар загружено: ' . $map->refresh());
            }

            // 4. CSV и сопоставление
            $path = (string) config('wb.stocks_csv');
            $this->info("4. Файл {$path}");

            if (! is_file($path)) {
                $this->warn('   Файла нет — положите stocks.csv в эту папку.');

                return self::FAILURE;
            }

            $read = $reader->read($path);
            $this->line("   Строк данных: {$read->dataRows}, принято баркодов: {$read->acceptedRows}");

            $counts = $read->issueCounts();
            if ($counts !== []) {
                $this->table(['замечание', 'сколько'], array_map(fn ($c, $n) => [$c, $n], array_keys($counts), $counts));
            }

            $pairs = $read->pairs();
            $chrt = $map->resolve(array_column($pairs, 0));
            $unmatched = [];
            $matched = [];

            foreach ($pairs as [$barcode, $amount]) {
                if (isset($chrt[$barcode])) {
                    $matched[] = [$barcode, $amount, $chrt[$barcode]];
                } else {
                    $unmatched[] = $barcode;
                }
            }

            $this->line('   Найдено в WB: ' . count($matched) . ', не найдено: ' . count($unmatched));

            $inFile = array_flip(array_column($pairs, 0));
            $wbOnly = \App\Models\BarcodeMap::query()->get(['barcode', 'chrt_id', 'vendor_code'])
                ->filter(fn ($row) => ! isset($inFile[(string) $row->barcode]))
                ->map(fn ($row) => "{$row->barcode};{$row->chrt_id};{$row->vendor_code}")
                ->values()->all();

            file_put_contents(storage_path('exchange/unmatched_in_file.txt'), implode("\n", $unmatched));
            file_put_contents(storage_path('exchange/only_in_wb.txt'), implode("\n", $wbOnly));
            $this->line('   Только в WB (нет в файле): ' . count($wbOnly)
                . '. Списки: storage/exchange/unmatched_in_file.txt и only_in_wb.txt');

            if ($unmatched !== []) {
                $this->line('   Примеры ненайденных: ' . implode(', ', array_slice($unmatched, 0, 10)));
            }

            // 5. Текущие остатки на WB для первых товаров
            if ($warehouseId && $matched !== []) {
                $this->info('5. Текущие остатки на WB (POST /api/v3/stocks/{warehouseId}), первые 5');
                $sample = array_slice($matched, 0, 5);
                $result = $wb->getStocks((int) $warehouseId, array_column($sample, 2));
                $this->line('   ' . ($result->ok() ? 'HTTP ' . $result->status : $result->summary()));
                $this->line('   Ответ WB: ' . mb_substr($result->body, 0, 600));
                $this->table(
                    ['баркод', 'остаток в файле', 'chrtId'],
                    $sample,
                );
            }
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->newLine();
        $this->info('Готово. Остатки в WB не менялись. Подробности запросов: storage/logs/wb-*.log');

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Models\BarcodeMap;
use App\Services\Wb\WbClient;
use App\Services\Wb\WbResult;
use Illuminate\Console\Command;
use Throwable;

/**
 * Диагностика без записи: где находится баркод — в локальной карте, среди карточек WB, в корзине.
 * Пример: php artisan wb:find 2022396771904 2091048754152
 */
class WbFindCommand extends Command
{
    protected $signature = 'wb:find {barcode* : Один или несколько баркодов}';

    protected $description = 'Найти баркод в карточках WB и в корзине карточек (только чтение)';

    public function handle(WbClient $wb): int
    {
        if (! filled(config('wb.token'))) {
            $this->error('Не задан WB_TOKEN в .env');

            return self::FAILURE;
        }

        try {
            foreach ((array) $this->argument('barcode') as $barcode) {
                $barcode = (string) $barcode;
                $this->newLine();
                $this->info("Баркод {$barcode}");

                $local = BarcodeMap::query()->find($barcode);
                $this->line('  локальная карта: ' . ($local
                    ? "есть (chrtId {$local->chrt_id}, nmID {$local->nm_id}, артикул {$local->vendor_code})"
                    : 'нет'));

                $this->report('  карточки WB', $wb->cardsSearch($barcode), $barcode);
                $this->report('  корзина карточек', $wb->cardsSearch($barcode, true), $barcode);
            }
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->newLine();
        $this->info('Готово. Ничего не изменено. Запросы и ответы: storage/logs/wb-*.log');

        return self::SUCCESS;
    }

    private function report(string $title, WbResult $result, string $barcode): void
    {
        if (! $result->ok() || $result->json === null) {
            $this->line("{$title}: " . $result->summary());

            return;
        }

        $cards = $result->json['cards'] ?? [];
        $this->line("{$title}: найдено карточек — " . count($cards));

        foreach ($cards as $card) {
            $skus = [];
            foreach (($card['sizes'] ?? []) as $size) {
                foreach (($size['skus'] ?? []) as $sku) {
                    $skus[] = ($sku === $barcode ? '[' . $sku . ']' : $sku) . '→' . ($size['chrtID'] ?? '?');
                }
            }

            $this->line('    nmID ' . ($card['nmID'] ?? '?') . ', артикул ' . ($card['vendorCode'] ?? '?')
                . ', баркоды→chrtId: ' . implode(', ', $skus));
        }
    }
}

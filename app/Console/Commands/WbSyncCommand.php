<?php

namespace App\Console\Commands;

use App\Services\Stocks\StockSyncService;
use Illuminate\Console\Command;

class WbSyncCommand extends Command
{
    protected $signature = 'wb:sync {--by=manual : Кто запустил (для истории)}';

    protected $description = 'Один проход: прочитать stocks.csv и отправить остатки в Wildberries';

    public function handle(StockSyncService $service): int
    {
        if (! filled(config('wb.token'))) {
            $this->error('Не задан WB_TOKEN. Укажите его в .env и повторите.');

            return self::FAILURE;
        }

        $run = $service->run((string) $this->option('by'));

        if ($run === null) {
            $this->warn('Предыдущий проход ещё выполняется — пропущено.');

            return self::SUCCESS;
        }

        $line = sprintf(
            'Проход #%d: %s | в файле %d, к отправке %d, обновлено %d, не прошло %d, пропущено %d',
            $run->id, $run->status, $run->rows_total, $run->items_total,
            $run->items_updated, $run->items_failed, $run->items_skipped,
        );

        if ($run->status === 'failed') {
            $this->error($line);
            if ($run->error_message) {
                $this->error($run->error_message);
            }

            return self::FAILURE;
        }

        $this->info($line);

        return self::SUCCESS;
    }
}

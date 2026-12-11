<?php

namespace App\Providers;

use App\Services\Stocks\CsvStockReader;
use App\Services\Stocks\StockSyncService;
use App\Services\Wb\BarcodeMapService;
use App\Services\Wb\WbClient;
use Illuminate\Support\ServiceProvider;

class WbServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Отдельный лог WB: каждый запрос и ответ целиком (токен маскируется в WbClient).
        config(['logging.channels.wb' => [
            'driver'               => 'daily',
            'path'                 => storage_path('logs/wb.log'),
            'level'                => 'debug',
            'days'                 => (int) config('wb.log.days', 14),
            'replace_placeholders' => true,
        ]]);

        $this->app->singleton(WbClient::class, fn () => new WbClient(config('wb')));

        $this->app->singleton(CsvStockReader::class, fn () => new CsvStockReader(config('wb.csv')));

        $this->app->singleton(BarcodeMapService::class, fn ($app) => new BarcodeMapService(
            $app->make(WbClient::class),
            config('wb'),
        ));

        $this->app->singleton(StockSyncService::class, fn ($app) => new StockSyncService(
            $app->make(CsvStockReader::class),
            $app->make(WbClient::class),
            $app->make(BarcodeMapService::class),
            config('wb'),
        ));
    }
}

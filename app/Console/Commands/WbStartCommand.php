<?php

namespace App\Console\Commands;

use App\Services\Stocks\StockSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Запуск сервиса одной командой: подготовка → веб-страница статуса → проход каждую минуту.
 * Никаких вопросов и подтверждений: миграции выполняются с --force, ключ создаётся сам.
 */
class WbStartCommand extends Command
{
    protected $signature = 'wb:start
        {--host=127.0.0.1 : Адрес страницы статуса}
        {--port=8000 : Порт страницы статуса}
        {--once : Подготовиться, сделать один проход и выйти}
        {--no-server : Без страницы статуса, только проходы}';

    protected $description = 'Подготовить окружение, запустить страницу статуса и синхронизацию раз в минуту';

    public function handle(StockSyncService $service): int
    {
        if (! $this->prepare()) {
            return self::FAILURE;
        }

        if ($this->option('once')) {
            return $this->pass($service) ? self::SUCCESS : self::FAILURE;
        }

        $server = null;

        if (! $this->option('no-server')) {
            $server = $this->startServer();
            if ($server === null) {
                return self::FAILURE;
            }
        }

        $this->info('Синхронизация каждую минуту. Остановка: Ctrl+C');

        try {
            while (true) {
                $this->pass($service);

                $now = time();
                sleep(((intdiv($now, 60) + 1) * 60) - $now);

                if ($server !== null && ! $server->isRunning()) {
                    $this->error('Веб-сервер страницы статуса остановился.');

                    return self::FAILURE;
                }
            }
        } finally {
            $server?->stop(2);
        }
    }

    private function prepare(): bool
    {
        if (! filled(config('wb.token'))) {
            $this->error('Не задан WB_TOKEN. Укажите его в .env (см. env.wb.example) и запустите снова.');

            return false;
        }

        $database = config('database.connections.sqlite.database');
        if (config('database.default') === 'sqlite' && $database && $database !== ':memory:' && ! file_exists($database)) {
            File::ensureDirectoryExists(dirname($database));
            touch($database);
        }

        if (! filled(config('app.key'))) {
            $this->call('key:generate', ['--force' => true]);
        }

        File::ensureDirectoryExists(storage_path('exchange'));

        $this->call('migrate', ['--force' => true]);

        return true;
    }

    private function pass(StockSyncService $service): bool
    {
        try {
            $run = $service->run('loop');
        } catch (Throwable $e) {
            $this->error('Проход не выполнен: ' . $e->getMessage());

            return false;
        }

        if ($run === null) {
            $this->warn('Предыдущий проход ещё выполняется — пропущено.');

            return true;
        }

        $line = sprintf(
            '[%s] #%d %s: к отправке %d, обновлено %d, не прошло %d, пропущено %d',
            now()->format('H:i:s'), $run->id, $run->status,
            $run->items_total, $run->items_updated, $run->items_failed, $run->items_skipped,
        );

        $run->status === 'failed' ? $this->error($line . ($run->error_message ? " — {$run->error_message}" : '')) : $this->line($line);

        return $run->status !== 'failed';
    }

    private function startServer(): ?Process
    {
        $host = (string) $this->option('host');
        $port = (string) $this->option('port');

        $process = new Process([PHP_BINARY, 'artisan', 'serve', "--host={$host}", "--port={$port}"], base_path());
        $process->setTimeout(null);
        $process->disableOutput();
        $process->start();

        sleep(1);

        if (! $process->isRunning()) {
            $this->error("Не удалось запустить страницу статуса на {$host}:{$port} (порт занят?).");

            return null;
        }

        $this->info("Страница статуса: http://{$host}:{$port}");

        return $process;
    }
}

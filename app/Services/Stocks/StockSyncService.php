<?php

declare(strict_types=1);

namespace App\Services\Stocks;

use App\Models\SyncRun;
use App\Models\SyncRunIssue;
use App\Services\Wb\BarcodeMapService;
use App\Services\Wb\WbApiException;
use App\Services\Wb\WbClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Один проход синхронизации:
 *   файл → разбор → баркод → chrtId → пачки PUT в WB → отчёт в БД.
 *
 * Принципы:
 *  - битые или пустые данные никогда не превращаются в «обнулить всё»;
 *  - повторяем только временные ошибки; постоянные ошибки видны на странице статуса;
 *  - следующий проход через минуту отправляет файл целиком заново, поэтому «досылка
 *    после ошибки» происходит сама и без бесконечного цикла внутри прохода.
 *
 * @phpstan-type Issue array{level:string,code:string,line:?int,barcode:?string,chrt_id:?int,message:string,context:?array}
 */
final class StockSyncService
{
    /** @param array<string, mixed> $cfg содержимое config('wb') */
    public function __construct(
        private readonly CsvStockReader $reader,
        private readonly WbClient $wb,
        private readonly BarcodeMapService $map,
        private readonly array $cfg,
    ) {
    }

    /** Возвращает null, если предыдущий проход ещё не закончился. */
    public function run(string $triggeredBy = 'manual'): ?SyncRun
    {
        $lock = Cache::lock('wb:sync', 300);

        if (! $lock->get()) {
            Log::channel('wb')->warning('Проход пропущен: предыдущий ещё выполняется');

            return null;
        }

        try {
            return $this->execute($triggeredBy);
        } finally {
            $lock->release();
        }
    }

    private function execute(string $triggeredBy): SyncRun
    {
        $log = Log::channel('wb');
        $path = (string) $this->cfg['stocks_csv'];

        $run = SyncRun::create([
            'started_at'   => now(),
            'status'       => 'running',
            'triggered_by' => $triggeredBy,
            'csv_path'     => $path,
        ]);

        $log->info('Проход начат', ['run_id' => $run->id, 'csv' => $path, 'by' => $triggeredBy]);

        $issues = [];
        $counts = [
            'rows_total' => 0, 'rows_valid' => 0, 'items_total' => 0,
            'items_sent' => 0, 'items_updated' => 0, 'items_failed' => 0, 'items_skipped' => 0,
        ];
        $mode = 'normal';
        $status = 'failed';
        $error = null;

        try {
            $warehouseId = $this->resolveWarehouseId();
            $file = $this->inspectFile($path);
            $run->csv_modified_at = $file['mtime'] !== null ? date('Y-m-d H:i:s', $file['mtime']) : null;

            $items = null;

            if (! $file['exists'] || $file['stale']) {
                $reason = ! $file['exists']
                    ? 'Файл выгрузки не найден'
                    : sprintf('Файл не обновлялся больше %d мин.', $this->cfg['stale_after_minutes']);

                if ($this->cfg['stale_action'] === 'one') {
                    $mode = 'stale_fallback';
                    $items = $this->fallbackItems();
                    $this->addIssue($issues, 'warning', 'stale_fallback',
                        "{$reason}: всем известным товарам ({$this->count($items)}) выставлен остаток {$this->cfg['stale_amount']}");
                } else {
                    // Решение владельца: файл старый или его нет — на WB ничего не менять и позвать человека.
                    $error = "{$reason}: остатки на WB не менялись. Нужен человек: проверьте выгрузку складской программы";
                    $this->addIssue($issues, 'error', $file['exists'] ? 'file_stale' : 'file_missing', $error);
                    $log->error($error, ['run_id' => $run->id]);
                }
            } else {
                $items = $this->itemsFromCsv($path, $issues, $counts);
            }

            if ($items === null) {
                $status = 'failed';
            } else {
                $counts['items_total'] = count($items);
                $this->send($warehouseId, $items, $issues, $counts);

                $status = match (true) {
                    $counts['items_failed'] === 0 => 'success',
                    $counts['items_updated'] > 0  => 'partial',
                    default                       => 'failed',
                };
            }
        } catch (Throwable $e) {
            $error = $e->getMessage();
            $status = 'failed';
            $log->error('Проход завершился ошибкой', ['run_id' => $run->id, 'error' => $error]);
        }

        $run->fill($counts + [
            'status'        => $status,
            'mode'          => $mode,
            'finished_at'   => now(),
            'error_message' => $error,
        ])->save();

        $this->storeIssues($run, $issues);
        $this->prune();

        $log->info('Проход завершён', ['run_id' => $run->id, 'status' => $status] + $counts);

        return $run;
    }

    /**
     * Разбор файла и сопоставление с chrtId.
     *
     * @return list<array{chrt_id:int,amount:int,barcodes:list<string>}>|null
     */
    private function itemsFromCsv(string $path, array &$issues, array &$counts): ?array
    {
        $read = $this->reader->read($path);

        $counts['rows_total'] = $read->dataRows;
        $counts['rows_valid'] = $read->acceptedRows;

        // Баркоды, исключённые из-за ошибок в данных (по ним на WB ничего не отправляем).
        $excluded = [];

        foreach ($read->issues as $issue) {
            $this->addIssue($issues, $issue['level'], $issue['code'], $issue['message'], $issue['line'], $issue['barcode']);

            if ($issue['level'] === 'error' && $issue['barcode'] !== null) {
                $excluded[(string) $issue['barcode']] = true;
            }
        }

        // Пустой или целиком битый файл никогда не должен приводить к обнулению остатков.
        if ($read->acceptedRows === 0) {
            $this->addIssue($issues, 'error', 'file_no_rows',
                'В файле нет ни одной пригодной строки: ничего не отправлено, остатки на WB не менялись');

            throw new WbApiException('Файл выгрузки пуст или не содержит корректных строк');
        }

        $pairs = $read->pairs();
        $excludedBarcodes = array_map('strval', array_keys($excluded));
        $chrtByBarcode = $this->map->resolve(array_merge(array_column($pairs, 0), $excludedBarcodes));

        // Размеры WB, у которых хотя бы один баркод исключён: сумму по неполным данным не отправляем.
        $tainted = [];
        foreach ($excludedBarcodes as $badBarcode) {
            if (isset($chrtByBarcode[$badBarcode])) {
                $tainted[$chrtByBarcode[$badBarcode]] = $badBarcode;
            }
        }

        /** @var array<int, array{amounts:list<int>,barcodes:list<string>}> $groups */
        $groups = [];
        $unmatched = 0;

        foreach ($pairs as [$barcode, $amount]) {
            $chrtId = $chrtByBarcode[$barcode] ?? null;

            if ($chrtId === null) {
                $unmatched++;
                $counts['items_skipped']++;
                $this->addIssue($issues, 'warning', 'barcode_unmatched',
                    'Баркода нет среди карточек WB — остаток не отправлен', null, $barcode);
                continue;
            }

            if (isset($tainted[$chrtId])) {
                $counts['items_skipped']++;
                $this->addIssue($issues, 'error', 'chrt_incomplete',
                    "Баркод {$barcode} пропущен: у того же размера WB есть баркод {$tainted[$chrtId]} с ошибкой в данных — остаток размера не отправлен",
                    null, $barcode, (int) $chrtId);
                continue;
            }

            $groups[$chrtId]['amounts'][] = $amount;
            $groups[$chrtId]['barcodes'][] = $barcode;
        }

        // Владелец: баркодов без карточки WB должно быть «не больше двадцати». Больше — аномалия:
        // остальное отправляем как обычно, но громко показываем на странице.
        $expectedMax = (int) ($this->cfg['unmatched_expected_max'] ?? 20);
        if ($unmatched > $expectedMax) {
            $this->addIssue($issues, 'error', 'unmatched_over_limit',
                "Баркодов без карточки WB: {$unmatched}, ожидалось не больше {$expectedMax}. Проверьте кабинет WB и выгрузку склада");
        }

        $items = [];

        foreach ($groups as $chrtId => $group) {
            if (count($group['amounts']) === 1) {
                $amount = $group['amounts'][0];
            } else {
                // Несколько баркодов одного размера: по ответу владельца это один товар,
                // лежащий вместе, поэтому остатки складываются.
                $rule = (string) ($this->cfg['chrt_merge'] ?? 'sum');
                $list = implode(' / ', $group['amounts']);
                $barcodes = implode(', ', $group['barcodes']);

                switch ($rule) {
                    case 'skip':
                        $counts['items_skipped']++;
                        $this->addIssue($issues, 'error', 'chrt_conflict',
                            "Баркоды {$barcodes} относятся к одному размеру WB, остатки ({$list}) — пропущен",
                            null, null, (int) $chrtId);
                        continue 2;
                    case 'min':
                        $amount = min($group['amounts']);
                        break;
                    case 'max':
                        $amount = max($group['amounts']);
                        break;
                    case 'last':
                        $amount = end($group['amounts']);
                        break;
                    case 'sum':
                    default:
                        $amount = array_sum($group['amounts']);
                }

                $amount = min($amount, (int) $this->cfg['csv']['max_amount']);

                $this->addIssue($issues, 'warning', 'chrt_merged',
                    "Баркоды {$barcodes} — один размер WB, остатки ({$list}) объединены: {$amount} (правило: {$rule})",
                    null, null, (int) $chrtId);
            }

            $items[] = ['chrt_id' => (int) $chrtId, 'amount' => $amount, 'barcodes' => $group['barcodes']];
        }

        if ($items === []) {
            throw new WbApiException('Ни один баркод из файла не найден среди карточек WB');
        }

        return $items;
    }

    /**
     * Режим «файл устарел»: всем известным товарам фиксированный остаток (по ТЗ — 1).
     *
     * @return list<array{chrt_id:int,amount:int,barcodes:list<string>}>
     */
    private function fallbackItems(): array
    {
        $items = [];

        foreach ($this->map->allChrtIds() as $chrtId) {
            $items[] = ['chrt_id' => $chrtId, 'amount' => (int) $this->cfg['stale_amount'], 'barcodes' => []];
        }

        if ($items === []) {
            throw new WbApiException('Нет известных товаров для режима «файл устарел»');
        }

        return $items;
    }

    /**
     * Отправка пачками. Временные ошибки уже повторил клиент; ошибки данных (4xx)
     * делим пополам, чтобы найти конкретный отклонённый товар, но не выходя за
     * потолок запросов max_requests_per_run (4xx у WB «дорогие» по лимитам).
     *
     * @param  list<array{chrt_id:int,amount:int,barcodes:list<string>}>  $items
     */
    private function send(int $warehouseId, array $items, array &$issues, array &$counts): void
    {
        $budget = (int) $this->cfg['max_requests_per_run'];

        foreach (array_chunk($items, (int) $this->cfg['batch_size']) as $chunk) {
            $counts['items_sent'] += count($chunk);
            $this->sendChunk($warehouseId, $chunk, $issues, $counts, $budget);
        }
    }

    /** @param  list<array{chrt_id:int,amount:int,barcodes:list<string>}>  $chunk */
    private function sendChunk(int $warehouseId, array $chunk, array &$issues, array &$counts, int &$budget): void
    {
        if ($budget <= 0) {
            $this->failChunk($chunk, 'request_budget_exceeded',
                'Превышен потолок запросов за проход (WB_MAX_REQUESTS_PER_RUN) — часть остатков не отправлена', $issues, $counts);

            return;
        }

        $budget--;

        $payload = array_map(
            static fn (array $item): array => ['chrtId' => $item['chrt_id'], 'amount' => $item['amount']],
            $chunk,
        );

        $result = $this->wb->putStocks($warehouseId, $payload);

        if ($result->ok()) {
            $counts['items_updated'] += count($chunk);

            return;
        }

        if ($result->isFatal()) {
            throw new WbApiException('WB отклонил запрос остатков: ' . $result->summary());
        }

        if ($result->isTransient()) {
            $this->failChunk($chunk, 'wb_transient',
                'Временная ошибка WB после повторов (' . $result->summary() . '). Остатки будут отправлены в следующем проходе',
                $issues, $counts);

            return;
        }

        if (count($chunk) === 1) {
            $item = $chunk[0];
            $counts['items_failed']++;
            $this->addIssue($issues, 'error', 'wb_rejected',
                'WB не принял остаток: ' . $result->summary(),
                null, $item['barcodes'][0] ?? null, $item['chrt_id'],
                ['amount' => $item['amount'], 'response' => $result->json ?? $result->body]);

            return;
        }

        [$left, $right] = array_chunk($chunk, (int) ceil(count($chunk) / 2));
        $this->sendChunk($warehouseId, $left, $issues, $counts, $budget);
        $this->sendChunk($warehouseId, $right, $issues, $counts, $budget);
    }

    /** @param  list<array{chrt_id:int,amount:int,barcodes:list<string>}>  $chunk */
    private function failChunk(array $chunk, string $code, string $message, array &$issues, array &$counts): void
    {
        $counts['items_failed'] += count($chunk);

        $this->addIssue($issues, 'error', $code, $message . ' (товаров: ' . count($chunk) . ')', null, null, null, [
            'chrt_ids_sample' => array_slice(array_column($chunk, 'chrt_id'), 0, 20),
        ]);
    }

    /**
     * Склад: явный WB_WAREHOUSE_ID, иначе единственный склад продавца, иначе склад с названием
     * WB_WAREHOUSE_NAME («Основной склад» — по ответу владельца; второй склад «под другой проект»).
     * Кэш привязан к адресу и токену, чтобы после смены окружения не остался чужой id.
     */
    private function resolveWarehouseId(): int
    {
        if (! empty($this->cfg['warehouse_id'])) {
            return (int) $this->cfg['warehouse_id'];
        }

        $name = trim((string) ($this->cfg['warehouse_name'] ?? ''));
        $cacheKey = 'wb:warehouse_id:' . md5($this->cfg['marketplace_url'] . '|' . $this->cfg['token'] . '|' . $name);

        $cached = Cache::get($cacheKey);
        if ($cached !== null) {
            return (int) $cached;
        }

        $result = $this->wb->warehouses();

        if (! $result->ok() || $result->json === null) {
            throw new WbApiException('Не удалось получить список складов: ' . $result->summary());
        }

        $warehouses = array_values($result->json);
        $chosen = null;

        if (count($warehouses) === 1) {
            $chosen = $warehouses[0];
        } elseif ($name !== '') {
            $matches = array_values(array_filter(
                $warehouses,
                static fn ($w): bool => mb_strtolower(trim((string) ($w['name'] ?? ''))) === mb_strtolower($name),
            ));

            if (count($matches) === 1) {
                $chosen = $matches[0];
            }
        }

        if ($chosen === null) {
            $names = implode('; ', array_map(
                static fn ($w): string => (($w['name'] ?? '?') . ' (id ' . ($w['id'] ?? '?') . ')'),
                $warehouses,
            ));

            throw new WbApiException(
                'Складов у продавца: ' . count($warehouses) . ', склад «' . $name . '» не определён однозначно. '
                . "Задайте WB_WAREHOUSE_ID или WB_WAREHOUSE_NAME. Доступно: {$names}"
            );
        }

        $id = (int) ($chosen['id'] ?? 0);
        if ($id <= 0) {
            throw new WbApiException('В ответе WB нет id склада');
        }

        Cache::put($cacheKey, $id, 3600);

        return $id;
    }

    /** @return array{exists:bool,mtime:?int,stale:bool} */
    private function inspectFile(string $path): array
    {
        clearstatcache(true, $path);

        if (! is_file($path)) {
            return ['exists' => false, 'mtime' => null, 'stale' => true];
        }

        $mtime = (int) filemtime($path);

        // Файл могут дописывать прямо сейчас — подождём, пока он «устоится».
        $age = time() - $mtime;
        $minAge = (int) $this->cfg['min_file_age_seconds'];
        if ($age >= 0 && $age < $minAge) {
            sleep($minAge - $age);
            clearstatcache(true, $path);
            $mtime = (int) filemtime($path);
        }

        $stale = (time() - $mtime) > ((int) $this->cfg['stale_after_minutes']) * 60;

        return ['exists' => true, 'mtime' => $mtime, 'stale' => $stale];
    }

    /**
     * @param  list<array<string, mixed>>  $issues
     * @param  array<string, mixed>|null  $context
     */
    private function addIssue(
        array &$issues,
        string $level,
        string $code,
        string $message,
        ?int $line = null,
        ?string $barcode = null,
        ?int $chrtId = null,
        ?array $context = null,
    ): void {
        $issues[] = compact('level', 'code', 'line', 'barcode', 'message') + [
            'chrt_id' => $chrtId,
            'context' => $context,
        ];
    }

    private function count(?array $items): int
    {
        return $items === null ? 0 : count($items);
    }

    /** @param  list<array<string, mixed>>  $issues */
    private function storeIssues(SyncRun $run, array $issues): void
    {
        $limit = (int) $this->cfg['issues_store_limit'];

        // Ошибки важнее предупреждений: при обрезке сохраняем их первыми.
        usort($issues, static fn (array $a, array $b): int => ($a['level'] === 'error' ? 0 : 1) <=> ($b['level'] === 'error' ? 0 : 1));

        $total = count($issues);
        if ($total > $limit) {
            $issues = array_slice($issues, 0, $limit);
            $issues[] = [
                'level' => 'info', 'code' => 'issues_truncated', 'line' => null, 'barcode' => null, 'chrt_id' => null,
                'message' => "Показаны первые {$limit} из {$total} замечаний, остальные в логе", 'context' => null,
            ];
        }

        $now = now()->toDateTimeString();

        $rows = array_map(static fn (array $i): array => [
            'sync_run_id' => $run->id,
            'level'       => $i['level'],
            'code'        => $i['code'],
            'line'        => $i['line'],
            'barcode'     => $i['barcode'],
            'chrt_id'     => $i['chrt_id'],
            'message'     => $i['message'],
            'context'     => $i['context'] === null ? null : json_encode($i['context'], JSON_UNESCAPED_UNICODE),
            'created_at'  => $now,
        ], $issues);

        // 9 колонок × 100 строк = 900 параметров, в пределах лимита SQLite (999).
        foreach (array_chunk($rows, 100) as $chunk) {
            SyncRunIssue::query()->insert($chunk);
        }
    }

    private function prune(): void
    {
        SyncRun::query()
            ->where('started_at', '<', now()->subDays((int) $this->cfg['keep_days']))
            ->delete();
    }
}

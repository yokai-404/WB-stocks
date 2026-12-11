<?php

/*
|--------------------------------------------------------------------------
| Настройки синхронизации остатков Wildberries FBS
|--------------------------------------------------------------------------
| Все адреса и токен задаются через .env — в коде ничего не зашито.
*/

return [
    // Токен продавца (заголовок Authorization). Только в .env, не в git.
    'token' => env('WB_TOKEN'),

    // Адреса API (учебный WB по умолчанию).
    'content_url'     => env('WB_CONTENT_URL', 'https://content-api.essentq.ru'),
    'marketplace_url' => env('WB_MARKETPLACE_URL', 'https://marketplace-api.essentq.ru'),
    'common_url'      => env('WB_COMMON_URL', 'https://common-api.essentq.ru'),

    // ID склада FBS. Если не задан — берём из GET /api/v3/warehouses
    // (при единственном складе). Склады сервис не создаёт и не меняет.
    'warehouse_id' => env('WB_WAREHOUSE_ID') !== null && env('WB_WAREHOUSE_ID') !== ''
        ? (int) env('WB_WAREHOUSE_ID')
        : null,

    // Если складов несколько — берём склад с этим названием (ответ владельца: «Наш — Основной склад»).
    'warehouse_name' => env('WB_WAREHOUSE_NAME', 'Основной склад'),

    // Файл выгрузки складской программы.
    'stocks_csv' => env('WB_STOCKS_CSV', storage_path('exchange/stocks.csv')),

    // Файл старше N минут (или отсутствует) считается устаревшим.
    'stale_after_minutes' => (int) env('WB_STALE_AFTER_MINUTES', 60),

    // Что делать с устаревшим/отсутствующим файлом:
    //   skip — ничего не отправлять, показать на странице (безопасно);
    //   one  — поставить всем известным товарам остаток 1 (как в ТЗ).
    // ВНИМАНИЕ: режим «one» может привести к продаже товара, которого нет на складе.
    'stale_action' => env('WB_STALE_ACTION', 'skip'),
    'stale_amount' => (int) env('WB_STALE_AMOUNT', 1),

    // Не читать файл, пока его только что не дописали (секунд с последнего изменения).
    'min_file_age_seconds' => (int) env('WB_MIN_FILE_AGE', 2),

    // Размер пачки для PUT /api/v3/stocks/{warehouseId} (максимум у WB — 1000).
    'batch_size' => max(1, min(1000, (int) env('WB_BATCH_SIZE', 1000))),

    // Потолок запросов остатков за один проход (защита от лимитов WB при ошибках).
    'max_requests_per_run' => (int) env('WB_MAX_REQUESTS_PER_RUN', 25),

    'http' => [
        'timeout'         => (int) env('WB_HTTP_TIMEOUT', 20),
        'connect_timeout' => (int) env('WB_HTTP_CONNECT_TIMEOUT', 5),
        // Повторы только для временных ошибок: сеть, 429, 5xx.
        'retries'         => (int) env('WB_HTTP_RETRIES', 3),
        'retry_delay_ms'  => (int) env('WB_HTTP_RETRY_DELAY_MS', 1000),
        'retry_max_delay_ms' => 30000,
        // 0 — писать тела запросов и ответов в лог целиком.
        'log_body_limit'  => (int) env('WB_LOG_BODY_LIMIT', 0),
    ],

    // Карта «баркод → chrtId» берётся из Content API и кэшируется в БД.
    'map' => [
        'ttl_minutes'          => (int) env('WB_MAP_TTL_MINUTES', 60),
        // Не чаще чем раз в N минут перезагружать карту из-за неизвестных баркодов.
        'min_refresh_minutes'  => (int) env('WB_MAP_MIN_REFRESH_MINUTES', 5),
        'page_limit'           => 100,
        'max_pages'            => 200,
    ],

    // Сколько баркодов без карточки WB считается нормой (слова владельца: «не больше двадцати»).
    // Если больше — на странице статуса появляется ошибка.
    'unmatched_expected_max' => (int) env('WB_UNMATCHED_EXPECTED_MAX', 20),

    // Несколько баркодов у одного размера WB (chrtId): по ответу владельца — складывать.
    // sum | min | max | last | skip
    'chrt_merge' => env('WB_CHRT_MERGE', 'sum'),

    // Правила разбора CSV (решения по спорным случаям).
    'csv' => [
        'delimiter'  => ';',
        // Решения владельца магазина:
        // Один и тот же баркод в двух строках с разными остатками. Ответ владельца на конкретный случай:
        // «не знаю, какая строка верная, пропусти и покажи» (skip). На общий вопрос позже ответ был
        // «складывай» (sum); толкование неоднозначно, поэтому режим выбирается настройкой: skip | sum | min | max | last.
        'conflict'   => env('WB_CSV_CONFLICT', 'skip'),
        // Ошибки учёта (дробный, «н/д», пустой, отрицательный остаток) — товара, скорее всего, нет: 0 + показать.
        'fractional' => env('WB_CSV_FRACTIONAL', 'zero'),   // zero | floor | skip
        'invalid'    => env('WB_CSV_INVALID', 'zero'),      // zero | skip
        'negative'   => env('WB_CSV_NEGATIVE', 'zero'),     // zero | skip
        'max_amount' => 100000,
    ],

    // Хранение истории проходов.
    'keep_days'          => (int) env('WB_KEEP_DAYS', 7),
    'issues_store_limit' => 2000,

    'log' => [
        'days' => (int) env('WB_LOG_DAYS', 14),
    ],
];

<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta http-equiv="refresh" content="30">
    <title>Остатки WB — состояние</title>
    <style>
        :root {
            --paper: #f5f6f4; --ink: #1c2321; --muted: #5d6965; --line: #d9ddd9; --panel: #ffffff;
            --ok: #1f7a4d; --ok-bg: #e3f2e9; --warn: #8a5a00; --warn-bg: #fbf0d4;
            --bad: #a4262c; --bad-bg: #f9e0e0; --idle: #4b5563; --idle-bg: #e8eaed;
        }
        @media (prefers-color-scheme: dark) {
            :root {
                --paper: #151a18; --ink: #e6ebe8; --muted: #93a09a; --line: #2c3532; --panel: #1c2321;
                --ok: #6fd3a0; --ok-bg: #173325; --warn: #f0c35c; --warn-bg: #3a2e10;
                --bad: #ff8e92; --bad-bg: #3e1c1e; --idle: #aab3bd; --idle-bg: #262d33;
            }
        }
        * { box-sizing: border-box; }
        body { margin: 0; background: var(--paper); color: var(--ink);
               font: 16px/1.5 "Segoe UI", system-ui, -apple-system, "Helvetica Neue", Arial, sans-serif; }
        main { max-width: 1040px; margin: 0 auto; padding: 32px 20px 64px; }
        h1 { font-size: 1.5rem; margin: 0 0 4px; }
        h2 { font-size: 1.1rem; margin: 40px 0 12px; }
        .sub { color: var(--muted); margin: 0 0 24px; }
        .banner { border-left: 6px solid var(--idle); background: var(--idle-bg); padding: 16px 20px; border-radius: 4px; }
        .banner.success { border-color: var(--ok); background: var(--ok-bg); }
        .banner.partial, .banner.skipped, .banner.running { border-color: var(--warn); background: var(--warn-bg); }
        .banner.failed { border-color: var(--bad); background: var(--bad-bg); }
        .banner strong { display: block; font-size: 1.25rem; }
        .banner span { color: var(--muted); }
        .alert { margin: 12px 0 0; padding: 10px 14px; border-radius: 4px; background: var(--bad-bg); color: var(--bad); }
        .nums { display: flex; flex-wrap: wrap; gap: 8px 40px; margin: 24px 0 0; padding: 0; list-style: none; }
        .nums li { min-width: 120px; }
        .nums b { display: block; font-size: 1.9rem; line-height: 1.1; font-variant-numeric: tabular-nums; }
        .nums span { color: var(--muted); font-size: .9rem; }
        .nums .bad b { color: var(--bad); }
        .nums .ok b { color: var(--ok); }
        .scroll { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; background: var(--panel); border: 1px solid var(--line); }
        th, td { text-align: left; padding: 8px 12px; border-bottom: 1px solid var(--line); vertical-align: top; font-size: .93rem; }
        th { font-weight: 600; background: var(--paper); }
        td.n { font-variant-numeric: tabular-nums; white-space: nowrap; }
        .tag { display: inline-block; padding: 1px 8px; border-radius: 10px; font-size: .82rem; background: var(--idle-bg); color: var(--idle); }
        .tag.success { background: var(--ok-bg); color: var(--ok); }
        .tag.partial, .tag.skipped, .tag.running, .tag.warning { background: var(--warn-bg); color: var(--warn); }
        .tag.failed, .tag.error { background: var(--bad-bg); color: var(--bad); }
        .muted { color: var(--muted); }
        dl { display: grid; grid-template-columns: max-content 1fr; gap: 4px 20px; margin: 0; }
        dt { color: var(--muted); } dd { margin: 0; overflow-wrap: anywhere; }
        code { font: .88em Consolas, "Courier New", monospace; }
        :focus-visible { outline: 2px solid var(--ok); outline-offset: 2px; }
    </style>
</head>
<body>
@php
    $statusText = [
        'success' => 'Все остатки обновлены',
        'partial' => 'Обновлено частично',
        'failed'  => 'Проход не удался',
        'skipped' => 'Отправка пропущена',
        'running' => 'Идёт проход',
    ];
    $statusTag = [
        'success' => 'успешно', 'partial' => 'частично', 'failed' => 'ошибка',
        'skipped' => 'пропущен', 'running' => 'идёт',
    ];
    $codeText = [
        'amount_invalid' => 'Остаток не число', 'amount_fractional' => 'Дробный остаток',
        'amount_negative' => 'Отрицательный остаток', 'amount_too_large' => 'Слишком большой остаток',
        'duplicate_same' => 'Дубль баркода (одинаковый остаток)', 'duplicate_conflict' => 'Дубль баркода с разными остатками',
        'chrt_conflict' => 'Один размер WB с разными остатками', 'barcode_unmatched' => 'Баркода нет в карточках WB',
        'barcode_empty' => 'Пустой баркод', 'barcode_scientific' => 'Баркод в научной нотации',
        'barcode_whitespace' => 'Пробелы в баркоде', 'bad_columns' => 'Строка без второй колонки',
        'wb_rejected' => 'WB не принял остаток', 'wb_transient' => 'Временная ошибка WB',
        'request_budget_exceeded' => 'Превышен потолок запросов', 'file_stale' => 'Файл устарел',
        'file_missing' => 'Файл не найден', 'file_no_rows' => 'В файле нет пригодных строк',
        'stale_fallback' => 'Файл устарел: выставлен запасной остаток',
        'unmatched_over_limit' => 'Слишком много баркодов без карточки WB',
        'chrt_merged' => 'Несколько баркодов одного размера: остатки сложены',
        'chrt_incomplete' => 'Размер WB пропущен из-за ошибки в данных', 'issues_truncated' => 'Список обрезан',
    ];
    $fmt = fn ($d) => $d ? $d->format('d.m.Y H:i:s') : '—';
@endphp
<main>
    <h1>Остатки Wildberries FBS</h1>
    <p class="sub">Страница обновляется сама каждые 30 секунд.</p>

    @if ($last === null)
        <div class="banner">
            <strong>Проходов пока не было</strong>
            <span>Запустите сервис: <code>php artisan wb:start</code></span>
        </div>
    @else
        @php
            $needsLook = $last->status === 'success' && ($last->items_skipped > 0 || $issueTotals->contains('level', 'error'));
        @endphp
        <div class="banner {{ $needsLook ? 'partial' : $last->status }}">
            <strong>{{ $needsLook ? 'Обновлено, но часть позиций не отправлена' : ($statusText[$last->status] ?? $last->status) }}</strong>
            <span>
                Последний проход {{ $fmt($last->started_at) }}
                @if ($last->durationSeconds() !== null), длился {{ $last->durationSeconds() }} с @endif
                @if ($last->mode === 'stale_fallback'), режим «файл устарел» @endif
            </span>
            @if ($last->error_message)
                <p class="alert">{{ $last->error_message }}</p>
            @endif
        </div>

        @if ($silent)
            <p class="alert">Новых проходов нет больше 3 минут. Проверьте, что сервис запущен.</p>
        @endif

        <ul class="nums">
            <li><b>{{ $last->rows_total }}</b><span>строк в файле</span></li>
            <li class="ok"><b>{{ $last->items_updated }}</b><span>товаров обновлено</span></li>
            <li class="{{ $last->items_failed ? 'bad' : '' }}"><b>{{ $last->items_failed }}</b><span>не прошло в WB</span></li>
            <li><b>{{ $last->items_skipped }}</b><span>пропущено до отправки</span></li>
        </ul>

        <p class="muted">
            Последний успешный проход: {{ $lastDone ? $fmt($lastDone->started_at) : 'ещё не было' }}.
            Файл изменён: {{ $fmt($last->csv_modified_at) }}.
        </p>

        <h2>Что не прошло</h2>
        @if ($issues->isEmpty())
            <p class="muted">Замечаний нет.</p>
        @else
            <div class="scroll">
                <table>
                    <thead><tr><th>Причина</th><th>Сколько</th></tr></thead>
                    <tbody>
                    @foreach ($issueTotals as $row)
                        <tr>
                            <td><span class="tag {{ $row->level }}">{{ $row->level === 'error' ? 'ошибка' : ($row->level === 'warning' ? 'замечание' : 'инфо') }}</span>
                                {{ $codeText[$row->code] ?? $row->code }}</td>
                            <td class="n">{{ $row->n }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>

            <h2>Подробности (первые {{ $issues->count() }})</h2>
            <div class="scroll">
                <table>
                    <thead><tr><th>Строка</th><th>Баркод</th><th>chrtId</th><th>Что случилось</th></tr></thead>
                    <tbody>
                    @foreach ($issues as $issue)
                        <tr>
                            <td class="n">{{ $issue->line ?? '—' }}</td>
                            <td class="n">{{ $issue->barcode ?? '—' }}</td>
                            <td class="n">{{ $issue->chrt_id ?? '—' }}</td>
                            <td><span class="tag {{ $issue->level }}">{{ $codeText[$issue->code] ?? $issue->code }}</span> {{ $issue->message }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    @endif

    <h2>Последние проходы</h2>
    <div class="scroll">
        <table>
            <thead><tr><th>Начало</th><th>Итог</th><th>Товаров</th><th>Обновлено</th><th>Не прошло</th><th>Пропущено</th></tr></thead>
            <tbody>
            @forelse ($runs as $run)
                <tr>
                    <td class="n">{{ $fmt($run->started_at) }}</td>
                    <td><span class="tag {{ $run->status }}">{{ $statusTag[$run->status] ?? $run->status }}</span></td>
                    <td class="n">{{ $run->items_total }}</td>
                    <td class="n">{{ $run->items_updated }}</td>
                    <td class="n">{{ $run->items_failed }}</td>
                    <td class="n">{{ $run->items_skipped }}</td>
                </tr>
            @empty
                <tr><td colspan="6" class="muted">Пока пусто</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    <h2>Настройки</h2>
    <dl>
        @foreach ($settings as $name => $value)
            <dt>{{ $name }}</dt><dd>{{ $value }}</dd>
        @endforeach
    </dl>
</main>
</body>
</html>

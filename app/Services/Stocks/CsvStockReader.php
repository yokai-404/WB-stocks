<?php

declare(strict_types=1);

namespace App\Services\Stocks;

use RuntimeException;

/**
 * Читает stocks.csv складской программы: «баркод;остаток».
 *
 * Читалка ничего не знает про Laravel и WB. Она возвращает принятые строки и
 * подробный список проблем, а решения по спорным случаям берёт из настроек
 * (config/wb.php → csv): дубли, дробные, нечисловые и отрицательные остатки.
 */
final class CsvStockReader
{
    /** @var array{delimiter:string,conflict:string,fractional:string,invalid:string,negative:string,max_amount:int} */
    private array $opt;

    /** @param array<string, mixed> $options */
    public function __construct(array $options = [])
    {
        $this->opt = array_replace([
            'delimiter'  => ';',
            'conflict'   => 'min',
            'fractional' => 'floor',
            'invalid'    => 'skip',
            'negative'   => 'zero',
            'max_amount' => 100000,
        ], $options);
    }

    public function read(string $path): CsvReadResult
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException("Не удалось открыть файл {$path}");
        }

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException("Не удалось открыть файл {$path}");
        }

        $issues = [];
        /** @var array<int|string, list<array{0:int,1:int}>> $occurrences баркод => [[строка, остаток], ...] */
        $occurrences = [];
        $dataRows = 0;
        $lineNo = 0;
        $firstContentLine = true;

        try {
            while (($raw = fgets($handle)) !== false) {
                $lineNo++;
                $line = rtrim($raw, "\r\n");

                if ($lineNo === 1 && str_starts_with($line, "\xEF\xBB\xBF")) {
                    $line = substr($line, 3);
                }

                if (! mb_check_encoding($line, 'UTF-8')) {
                    $line = mb_convert_encoding($line, 'UTF-8', 'Windows-1251');
                }

                if (trim($line) === '') {
                    continue;
                }

                $cells = str_getcsv($line, $this->opt['delimiter'], '"', '');

                // Первая непустая строка — заголовок, если она не начинается с цифры.
                if ($firstContentLine) {
                    $firstContentLine = false;
                    if (! preg_match('/^\s*\d/', (string) ($cells[0] ?? ''))) {
                        continue;
                    }
                }

                $dataRows++;

                if (count($cells) < 2) {
                    $this->issue($issues, 'error', 'bad_columns', $lineNo, null, 'В строке меньше двух колонок — пропущена');
                    continue;
                }

                $barcode = trim((string) $cells[0]);
                $rawAmount = trim((string) $cells[1]);

                if ($barcode === '') {
                    $this->issue($issues, 'error', 'barcode_empty', $lineNo, null, 'Пустой баркод — строка пропущена');
                    continue;
                }

                if (preg_match('/^\d+(?:[.,]\d+)?e[+-]?\d+$/i', $barcode)) {
                    $this->issue($issues, 'error', 'barcode_scientific', $lineNo, $barcode,
                        "Баркод «{$barcode}» записан в научной нотации (похоже на Excel) — строка пропущена");
                    continue;
                }

                if (preg_match('/\s/', $barcode)) {
                    $this->issue($issues, 'error', 'barcode_whitespace', $lineNo, $barcode,
                        'Пробелы внутри баркода — строка пропущена');
                    continue;
                }

                $amount = $this->parseAmount($rawAmount, $lineNo, $barcode, $issues);
                if ($amount === null) {
                    continue;
                }

                $occurrences[$barcode][] = [$lineNo, $amount];
            }
        } finally {
            fclose($handle);
        }

        [$amounts, $accepted] = $this->resolveDuplicates($occurrences, $issues);

        return new CsvReadResult($amounts, $issues, $dataRows, $accepted);
    }

    /**
     * @param  list<array{level:string,code:string,line:?int,barcode:?string,message:string}>  $issues
     */
    private function parseAmount(string $raw, int $line, string $barcode, array &$issues): ?int
    {
        if (! preg_match('/^[+-]?\d+(?:[.,]\d+)?$/', $raw)) {
            if ($this->opt['invalid'] === 'zero') {
                $this->issue($issues, 'warning', 'amount_invalid', $line, $barcode,
                    'Остаток «' . $raw . '» не число — принят как 0');

                return 0;
            }

            $this->issue($issues, 'error', 'amount_invalid', $line, $barcode,
                'Остаток «' . $raw . '» не число — строка пропущена, на WB остаётся прежний остаток');

            return null;
        }

        $normalized = str_replace(',', '.', $raw);

        if (str_contains($normalized, '.')) {
            [$int, $fraction] = explode('.', $normalized, 2);

            if (trim($fraction, '0') !== '') {
                if ($this->opt['fractional'] === 'skip') {
                    $this->issue($issues, 'error', 'amount_fractional', $line, $barcode,
                        "Дробный остаток «{$raw}» — строка пропущена");

                    return null;
                }

                if ($this->opt['fractional'] === 'zero') {
                    $this->issue($issues, 'warning', 'amount_fractional', $line, $barcode,
                        "Дробный остаток «{$raw}» — ошибка учёта, принят как 0");

                    return 0;
                }

                $value = (int) floor((float) $normalized);
                $this->issue($issues, 'warning', 'amount_fractional', $line, $barcode,
                    "Дробный остаток «{$raw}» округлён вниз до {$value}");
            } else {
                $value = (int) $int;
            }
        } else {
            $value = (int) $normalized;
        }

        if ($value < 0) {
            if ($this->opt['negative'] === 'skip') {
                $this->issue($issues, 'error', 'amount_negative', $line, $barcode,
                    "Отрицательный остаток {$value} — строка пропущена");

                return null;
            }

            $this->issue($issues, 'warning', 'amount_negative', $line, $barcode,
                "Отрицательный остаток {$value} принят как 0");

            return 0;
        }

        if ($value > $this->opt['max_amount']) {
            $this->issue($issues, 'warning', 'amount_too_large', $line, $barcode,
                "Остаток {$value} больше допустимого, принят как {$this->opt['max_amount']}");

            return (int) $this->opt['max_amount'];
        }

        return $value;
    }

    /**
     * @param  array<int|string, list<array{0:int,1:int}>>  $occurrences
     * @param  list<array{level:string,code:string,line:?int,barcode:?string,message:string}>  $issues
     * @return array{0: array<int|string,int>, 1: int}
     */
    private function resolveDuplicates(array $occurrences, array &$issues): array
    {
        $amounts = [];
        $accepted = 0;

        foreach ($occurrences as $key => $entries) {
            $barcode = (string) $key;
            $values = array_column($entries, 1);

            if (count($entries) === 1) {
                $amounts[$barcode] = $values[0];
                $accepted++;
                continue;
            }

            $lines = implode(', ', array_column($entries, 0));
            $first = $entries[0][0];

            if (count(array_unique($values)) === 1) {
                $amounts[$barcode] = $values[0];
                $accepted++;
                $this->issue($issues, 'warning', 'duplicate_same', $first, $barcode,
                    "Баркод повторяется в строках {$lines} с одинаковым остатком {$values[0]} — объединён");
                continue;
            }

            $list = implode(' / ', $values);

            switch ($this->opt['conflict']) {
                case 'sum':
                    $chosen = min(array_sum($values), (int) $this->opt['max_amount']);
                    break;
                case 'max':
                    $chosen = max($values);
                    break;
                case 'last':
                    $chosen = end($values);
                    break;
                case 'skip':
                    $this->issue($issues, 'error', 'duplicate_conflict', $first, $barcode,
                        "Баркод в строках {$lines} с разными остатками ({$list}) — пропущен, на WB остаётся прежний остаток");
                    continue 2;
                case 'min':
                default:
                    $chosen = min($values);
            }

            $amounts[$barcode] = $chosen;
            $accepted++;
            $this->issue($issues, 'warning', 'duplicate_conflict', $first, $barcode,
                "Баркод в строках {$lines} с разными остатками ({$list}) — принят {$chosen} (правило: {$this->opt['conflict']})");
        }

        return [$amounts, $accepted];
    }

    /**
     * @param  list<array{level:string,code:string,line:?int,barcode:?string,message:string}>  $issues
     */
    private function issue(array &$issues, string $level, string $code, ?int $line, ?string $barcode, string $message): void
    {
        $issues[] = [
            'level'   => $level,
            'code'    => $code,
            'line'    => $line,
            'barcode' => $barcode,
            'message' => $message,
        ];
    }
}

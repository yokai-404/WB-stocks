<?php

declare(strict_types=1);

namespace App\Services\Stocks;

/**
 * Результат чтения stocks.csv.
 *
 * ВАЖНО: PHP превращает числовые строковые ключи массива в int, поэтому
 * баркоды наружу отдаются списком пар pairs(), а не массивом «баркод => остаток».
 */
final class CsvReadResult
{
    /**
     * @param  array<int|string, int>  $amounts  баркод => остаток (после разбора дублей)
     * @param  list<array{level:string,code:string,line:?int,barcode:?string,message:string}>  $issues
     */
    public function __construct(
        private readonly array $amounts,
        public readonly array $issues,
        public readonly int $dataRows,
        public readonly int $acceptedRows,
    ) {
    }

    /** @return list<array{0:string,1:int}> пары [баркод, остаток] в порядке файла */
    public function pairs(): array
    {
        $pairs = [];

        foreach ($this->amounts as $barcode => $amount) {
            $pairs[] = [(string) $barcode, $amount];
        }

        return $pairs;
    }

    /** @return array<string, int> код проблемы => сколько раз встретилась */
    public function issueCounts(): array
    {
        $counts = [];

        foreach ($this->issues as $issue) {
            $counts[$issue['code']] = ($counts[$issue['code']] ?? 0) + 1;
        }

        arsort($counts);

        return $counts;
    }
}

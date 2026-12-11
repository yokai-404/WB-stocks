<?php

namespace Tests\Unit;

use App\Services\Stocks\CsvStockReader;
use PHPUnit\Framework\TestCase;

class CsvStockReaderTest extends TestCase
{
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    private function csv(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'stk');
        file_put_contents($path, $content);
        $this->files[] = $path;

        return $path;
    }

    /** @return array<string,int> */
    private function amounts(\App\Services\Stocks\CsvReadResult $result): array
    {
        $map = [];
        foreach ($result->pairs() as [$barcode, $amount]) {
            $map[$barcode] = $amount;
        }

        return $map;
    }

    public function testReadsRealFormatWithCrlfAndCyrillicHeader(): void
    {
        $path = $this->csv("баркод;остаток\r\n2051248338897;131\r\n2034193144515;0\r\n");

        $result = (new CsvStockReader())->read($path);

        $this->assertSame(2, $result->dataRows);
        $this->assertSame(2, $result->acceptedRows);
        $this->assertSame([['2051248338897', 131], ['2034193144515', 0]], $result->pairs());
        $this->assertSame([], $result->issues);
    }

    public function testBarcodesStayStringsAndKeepLeadingZeros(): void
    {
        $path = $this->csv("баркод;остаток\r\n0012345678905;5\r\n");

        $pairs = (new CsvStockReader())->read($path)->pairs();

        $this->assertSame('0012345678905', $pairs[0][0]);
    }

    public function testHandlesBomAndWindows1251(): void
    {
        $utf8 = "баркод;остаток\r\n2051248338897;7\r\n";
        $path = $this->csv("\xEF\xBB\xBF" . $utf8);
        $this->assertSame([['2051248338897', 7]], (new CsvStockReader())->read($path)->pairs());

        $path = $this->csv(mb_convert_encoding($utf8, 'Windows-1251', 'UTF-8'));
        $this->assertSame([['2051248338897', 7]], (new CsvStockReader())->read($path)->pairs());
    }

    public function testFileWithoutHeaderIsAccepted(): void
    {
        $result = (new CsvStockReader())->read($this->csv("2051248338897;3\r\n"));

        $this->assertSame(1, $result->acceptedRows);
    }

    public function testFullDuplicatesAreMerged(): void
    {
        $path = $this->csv("баркод;остаток\r\n2094626170849;193\r\n2094626170849;193\r\n");

        $result = (new CsvStockReader())->read($path);

        $this->assertSame([['2094626170849', 193]], $result->pairs());
        $this->assertSame(['duplicate_same' => 1], $result->issueCounts());
    }

    public function testConflictingDuplicateUsesConfiguredRule(): void
    {
        $content = "баркод;остаток\r\n2012406876569;201\r\n2012406876569;161\r\n";

        $min = (new CsvStockReader(['conflict' => 'min']))->read($this->csv($content));
        $this->assertSame([['2012406876569', 161]], $min->pairs());

        $max = (new CsvStockReader(['conflict' => 'max']))->read($this->csv($content));
        $this->assertSame([['2012406876569', 201]], $max->pairs());

        $last = (new CsvStockReader(['conflict' => 'last']))->read($this->csv($content));
        $this->assertSame([['2012406876569', 161]], $last->pairs());

        $sum = (new CsvStockReader(['conflict' => 'sum']))->read($this->csv($content));
        $this->assertSame([['2012406876569', 362]], $sum->pairs());

        $skip = (new CsvStockReader(['conflict' => 'skip']))->read($this->csv($content));
        $this->assertSame([], $skip->pairs());
        $this->assertSame(0, $skip->acceptedRows);
        $this->assertSame('error', $skip->issues[0]['level']);
    }

    public function testFractionalInvalidAndNegativeAmounts(): void
    {
        $path = $this->csv(implode("\r\n", [
            'баркод;остаток',
            '2044170117869;12,5',
            '2027463256285;н/д',
            '2026639046033;',
            '2084681058633;-1',
            '2082187794550;-3',
            '2000000000001;10',
        ]) . "\r\n");

        $result = (new CsvStockReader())->read($path);

        $this->assertSame(6, $result->dataRows);
        $this->assertSame(
            ['2044170117869' => 12, '2084681058633' => 0, '2082187794550' => 0, '2000000000001' => 10],
            $this->amounts($result),
        );

        $counts = $result->issueCounts();
        $this->assertSame(2, $counts['amount_invalid']);   // н/д и пустой — пропущены
        $this->assertSame(1, $counts['amount_fractional']);
        $this->assertSame(2, $counts['amount_negative']);
    }

    public function testInvalidAndNegativeCanBeConfigured(): void
    {
        $content = "баркод;остаток\r\n2027463256285;н/д\r\n2084681058633;-1\r\n2044170117869;12,5\r\n";

        $result = (new CsvStockReader(['invalid' => 'zero', 'negative' => 'skip', 'fractional' => 'skip']))
            ->read($this->csv($content));

        $this->assertSame([['2027463256285', 0]], $result->pairs());
    }

    public function testBrokenBarcodes(): void
    {
        $path = $this->csv(implode("\r\n", [
            'баркод;остаток',
            ';5',
            '2,05E+12;5',
            '205 1248338897;5',
            '2051248338897',
        ]) . "\r\n");

        $result = (new CsvStockReader())->read($path);

        $this->assertSame(0, $result->acceptedRows);
        $this->assertSame(
            ['barcode_empty' => 1, 'barcode_scientific' => 1, 'barcode_whitespace' => 1, 'bad_columns' => 1],
            $result->issueCounts(),
        );
    }

    public function testEmptyAndHeaderOnlyFilesHaveNoRows(): void
    {
        $this->assertSame(0, (new CsvStockReader())->read($this->csv(''))->acceptedRows);
        $this->assertSame(0, (new CsvStockReader())->read($this->csv("баркод;остаток\r\n"))->acceptedRows);
    }

    public function testMissingFileThrows(): void
    {
        $this->expectException(\RuntimeException::class);

        (new CsvStockReader())->read(sys_get_temp_dir() . '/definitely-missing-stocks.csv');
    }
    public function testFractionalCanBeTreatedAsAccountingErrorZero(): void
    {
        $result = (new CsvStockReader(['fractional' => 'zero']))
            ->read($this->csv("баркод;остаток\r\n2044170117869;12,5\r\n"));

        $this->assertSame([['2044170117869', 0]], $result->pairs());
        $this->assertSame(['amount_fractional' => 1], $result->issueCounts());
    }
}

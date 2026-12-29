<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Test\Unit;

use KramKit\EuProductSafety\Model\Import\Csv;
use KramKit\EuProductSafety\Model\ProfileInput;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

class ImportCsvTest extends TestCase
{
    public function testMapsHeadersAndKeepsExactIdentifiers(): void
    {
        $result = $this->read(
            "\xEF\xBB\xBFmodel,ignored,article\r\n"
                . "000214,spare,SKU-001\r\n"
                . "\"Édition, \"\"chêne\"\"\",,SKU-002\r\n"
                . "cannot,have,a,fourth column\r\n",
            'article',
            'model'
        );
        [$first, $second, $third] = $result['rows'];
        self::assertSame('000214', $first['identifier']);
        self::assertSame('SKU-002', $second['sku']);
        self::assertSame('Édition, "chêne"', $second['identifier']);
        self::assertSame('invalid_csv_record', $third['issue']);
        self::assertSame(4, $third['row_number']);
    }

    public function testFoldedDuplicateKeyPreservesTheSkuForDisplay(): void
    {
        $rows = $this->read("sku,identifier\nÉté,001\nÉTÉ,002\n", 'sku', 'identifier')['rows'];
        self::assertSame($rows[0]['sku_key'], $rows[1]['sku_key']);
        self::assertNotSame($rows[0]['sku'], $rows[1]['sku']);
    }

    public function testInvalidUploadHeaderDoesNotCreateMappedRows(): void
    {
        $this->expectException(LocalizedException::class);
        $this->read("sku,sku,identifier\n001,002,004\n", 'sku', 'identifier');
    }

    public function testUnclosedQuotesDoNotConsumeAnAdjacentRow(): void
    {
        $rows = $this->read("sku,identifier\nSKU-1,\"warning\nSKU-2,002\n", 'sku', 'identifier')['rows'];
        self::assertSame('invalid_csv_record', $rows[0]['issue']);
        self::assertSame('SKU-2', $rows[1]['sku']);
    }

    public function testAcceptsTenThousandRowsAndRejectsTheNextOne(): void
    {
        $source = "sku,identifier\n" . str_repeat("SKU-01,0001\n", 10000);
        self::assertCount(10000, $this->read($source, 'sku', 'identifier')['rows']);

        $this->expectException(LocalizedException::class);
        $this->read($source . "SKU-02,0002\n", 'sku', 'identifier');
    }

    public function testEscapesSpreadsheetOperatorsInIssueExport(): void
    {
        self::assertSame("'=sample", Csv::spreadsheetCell('=sample'));
        self::assertSame("'@test", Csv::spreadsheetCell('@test'));
        self::assertSame('000214', Csv::spreadsheetCell('000214'));
    }

    private function read(string $content, string $sku, string $identifier): array
    {
        $path = tempnam(sys_get_temp_dir(), 'csv-');
        try {
            file_put_contents($path, $content);
            return (new Csv(new ProfileInput()))->read($path, $sku, $identifier);
        } finally {
            unlink($path);
        }
    }
}

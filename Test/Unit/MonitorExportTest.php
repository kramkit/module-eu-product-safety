<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Test\Unit;

use KramKit\EuProductSafety\Model\Monitor\Export;
use KramKit\EuProductSafety\Model\Monitor\Reports;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

class MonitorExportTest extends TestCase
{
    private function row(int $id): array
    {
        return [
            'product_id' => $id, 'sku' => '=SUM(1,2)', 'outcome' => 'open', 'transition' => 'changed',
            'issues' => 'missing_document', 'prior_sku' => '  @old"sku', 'prior_issues' => 'old_issue',
            'components' => '["part"]', 'profile_id' => 7, 'revision' => 2, 'until_date' => null,
            'notes' => 'Private review', 'document_url' => 'https://example.com/private',
        ];
    }

    public function testQuotesAndNeutralizesEvidenceWithoutExportingPrivateFields(): void
    {
        $reports = $this->createMock(Reports::class);
        $run = ['phase' => 'done', 'baseline_id' => 4, 'started_at' => '2026-01-01', 'ended_at' => '2026-01-02'];
        $reports->expects(self::exactly(2))->method('get')->with(3, 9)->willReturn($run);
        $filters = ['filter' => 'changed', 'issue' => 'missing_document', 'sku' => '=SUM(1,2)'];
        $reports->expects(self::once())->method('rows')->with(9, $filters, 0, 500)->willReturn([$this->row(12)]);

        $chunks = iterator_to_array((new Export($reports))->chunks(3, 9, $filters));
        self::assertCount(1, $chunks);
        self::assertStringContainsString('"[""part""]"', $chunks[0]);
        self::assertStringContainsString("\"'=SUM(1,2)\"", $chunks[0]);
        self::assertStringContainsString("\"'  @old\"\"sku\"", $chunks[0]);
        self::assertStringNotContainsString('Private review', $chunks[0]);
        self::assertStringNotContainsString('example.com', $chunks[0]);
        $lines = explode("\r\n", trim($chunks[0]));
        self::assertCount(2, $lines);
        $header = str_getcsv($lines[0], ',', '"', '');
        $values = str_getcsv($lines[1], ',', '"', '');
        self::assertCount(16, $header);
        self::assertSame("'=SUM(1,2)", array_combine($header, $values)['sku']);
        self::assertSame('["part"]', array_combine($header, $values)['components']);
        self::assertSame('4', array_combine($header, $values)['baseline_id']);
    }

    public function testPageBoundariesUseTheLastProductIdAndFetchTheFinalEmptyPage(): void
    {
        foreach ([0, 499, 500, 501, 1000] as $count) {
            $reports = $this->createMock(Reports::class);
            $reports->expects(self::exactly(2))->method('get')->with(3, 9)->willReturn([
                'phase' => 'done', 'baseline_id' => null, 'started_at' => 'start', 'ended_at' => 'end',
            ]);
            $rows = [];
            for ($i = 1; $i <= $count; ++$i) {
                $rows[] = $this->row($i * 2);
            }
            $cursor = 0;
            $reports->expects(self::exactly(intdiv($count, 500) + 1))->method('rows')
                ->willReturnCallback(static function (int $run, array $filters, int $after, int $limit) use (
                    &$cursor, $rows
                ): array {
                    self::assertSame(9, $run);
                    self::assertSame([], $filters);
                    self::assertSame($cursor, $after);
                    self::assertSame(500, $limit);
                    $page = array_slice($rows, intdiv($cursor, 2), $limit);
                    if ($page) {
                        $cursor = $page[count($page) - 1]['product_id'];
                    }
                    return $page;
                });
            $chunks = iterator_to_array((new Export($reports))->chunks(3, 9, []));
            self::assertCount(max(1, (int)ceil($count / 500)), $chunks);
            self::assertSame($count + 1, substr_count(implode('', $chunks), "\r\n"));
        }
    }

    public function testIncompleteRunCannotExport(): void
    {
        $reports = $this->createMock(Reports::class);
        $reports->method('get')->with(3, 9)->willReturn(['phase' => 'scan']);
        $reports->expects(self::never())->method('rows');
        $this->expectException(LocalizedException::class);
        iterator_to_array((new Export($reports))->chunks(3, 9, []));
    }

    public function testPurgeDuringExportIsReported(): void
    {
        $reports = $this->createMock(Reports::class);
        $calls = 0;
        $reports->expects(self::exactly(2))->method('get')->with(3, 9)->willReturnCallback(
            static function () use (&$calls): array {
                if (++$calls === 2) {
                    throw new LocalizedException(__('This audit is unavailable in the selected store view.'));
                }
                return ['phase' => 'done', 'baseline_id' => null, 'started_at' => 'start', 'ended_at' => 'end'];
            }
        );
        $reports->method('rows')->willReturn([]);
        $this->expectException(LocalizedException::class);
        iterator_to_array((new Export($reports))->chunks(3, 9, []));
    }
}

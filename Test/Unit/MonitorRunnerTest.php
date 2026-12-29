<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Test\Unit;

use KramKit\EuProductSafety\Model\Coverage;
use KramKit\EuProductSafety\Model\Inventory;
use KramKit\EuProductSafety\Model\Monitor\Changes;
use KramKit\EuProductSafety\Model\Monitor\Reports;
use KramKit\EuProductSafety\Model\Monitor\Runner;
use KramKit\EuProductSafety\Model\Scope;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Store\Api\Data\StoreInterface;
use PHPUnit\Framework\TestCase;

class MonitorRunnerTest extends TestCase
{
    private function checkpoint(): array
    {
        return [
            'run_id' => 9, 'store_id' => 2, 'active_store' => 2, 'baseline_id' => 8, 'phase' => 'scan',
            'cursor_id' => 0, 'ceiling' => 901, 'started_at' => '2026-09-30 23:57:00', 'ended_at' => null,
            'summary' => (new Changes())->emptySummary(),
            'context' => ['website' => 1, 'active' => true, 'locale' => 'en_US', 'enabled' => true, 'policy' => ''],
        ];
    }

    private function runner(Reports $reports, Inventory $inventory, Coverage $coverage): Runner
    {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getWebsiteId')->willReturn(1);
        $store->method('getIsActive')->willReturn(true);
        $scope = $this->createStub(Scope::class);
        $scope->method('store')->willReturn($store);
        $scope->method('locale')->willReturn('en_US');
        $scope->method('enabled')->willReturn(true);
        $clock = $this->createStub(DateTime::class);
        $clock->method('gmtDate')->willReturn('2026-10-01 00:02:00');
        return new Runner($reports, new Changes(), $scope, $inventory, $coverage, $clock);
    }

    public function testEmptyWebsitePageAdvancesAndExclusionDateStaysPinnedAcrossMidnight(): void
    {
        $saved = $this->checkpoint();
        $db = $this->createMock(AdapterInterface::class);
        $db->expects(self::exactly(3))->method('beginTransaction');
        $db->expects(self::exactly(3))->method('commit');
        $reports = $this->createMock(Reports::class);
        $reports->method('db')->willReturn($db);
        $reports->method('get')->willReturnCallback(static function () use (&$saved) {
            return $saved;
        });
        $reports->expects(self::exactly(3))->method('save')->willReturnCallback(
            static function (array $run, array $items) use (&$saved): void {
                $saved = $run;
                if ($run['phase'] === 'done') {
                    self::assertSame(['left'], array_column($items, 'transition'));
                }
            }
        );
        $reports->method('departures')->willReturn([
            ['product_id' => 21, 'present' => null, 'outcome' => 'open', 'sku' => 'LAMP', 'issues' => 'unpublished'],
            ['product_id' => 22, 'present' => null, 'outcome' => 'clear'],
        ]);
        $inventory = $this->createMock(Inventory::class);
        $inventory->expects(self::exactly(2))->method('batches')->willReturnCallback(
            static function (int $store, int $cursor, string $filter, int $size, int $ceiling): \Generator {
                self::assertSame([2, 'all', 500, 901], [$store, $filter, $size, $ceiling]);
                yield ($cursor === 0 ? 500 : 901) => [];
            }
        );
        $coverage = $this->createMock(Coverage::class);
        $coverage->expects(self::exactly(2))->method('page')->with(2, [], '2026-09-30')->willReturn([]);
        $runner = $this->runner($reports, $inventory, $coverage);
        self::assertSame(500, $runner->advance(2, 9)['cursor_id']);
        $end = $runner->advance(2, 9, 4);
        self::assertSame('done', $end['phase']);
        self::assertNull($end['active_store']);
        self::assertSame(1, $end['summary']['left']);
        self::assertSame(0, $end['summary']['fixed']);
    }

    public function testFailureRollsBackTheEntirePageAndKeepsThePriorCheckpoint(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->expects(self::once())->method('beginTransaction');
        $db->expects(self::once())->method('rollBack');
        $db->expects(self::never())->method('commit');
        $reports = $this->createMock(Reports::class);
        $reports->method('db')->willReturn($db);
        $reports->method('get')->willReturn($this->checkpoint());
        $reports->expects(self::once())->method('save')->willThrowException(new \RuntimeException('Write failed'));
        $this->expectExceptionMessage('Write failed');
        $this->runner($reports, $this->createStub(Inventory::class), $this->createStub(Coverage::class))->stop(2, 9);
    }

    public function testChangedSettingsEndTheRunBeforeReadingAnotherPage(): void
    {
        $row = $this->checkpoint();
        $row['context']['policy'] = 'BE=fr+nl';
        $reports = $this->createStub(Reports::class);
        $reports->method('db')->willReturn($this->createStub(AdapterInterface::class));
        $reports->method('get')->willReturn($row);
        $inventory = $this->createMock(Inventory::class);
        $inventory->expects(self::never())->method('batches');
        $run = $this->runner($reports, $inventory, $this->createStub(Coverage::class))->advance(2, 9);
        self::assertSame('stale', $run['phase']);
        self::assertNull($run['active_store']);
    }
}

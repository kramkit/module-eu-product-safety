<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Test\Unit;

use KramKit\EuProductSafety\Cron\Audit;
use KramKit\EuProductSafety\Model\Monitor\Reports;
use KramKit\EuProductSafety\Model\Monitor\Runner;
use KramKit\EuProductSafety\Model\Scope;
use Magento\Framework\Stdlib\DateTime\DateTime;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class MonitorCronTest extends TestCase
{
    private function store(int $id, bool $active = true): object
    {
        return new class ($id, $active) {
            public function __construct(private int $id, private bool $active)
            {
            }

            public function getId(): int
            {
                return $this->id;
            }

            public function getIsActive(): bool
            {
                return $this->active;
            }
        };
    }

    public function testOptInAndDueTimeControlScheduledStarts(): void
    {
        $scope = $this->createStub(Scope::class);
        $scope->method('stores')->willReturn([$this->store(1), $this->store(2), $this->store(3), $this->store(4)]);
        $scope->method('interval')->willReturnMap([[1, 0], [2, 24], [3, 24], [4, 24]]);
        $reports = $this->createMock(Reports::class);
        $reports->expects(self::exactly(4))->method('prune');
        $reports->method('latest')->willReturnCallback(static function (int $id, bool $active = false): ?array {
            if ($active) {
                return null;
            }
            return match ($id) {
                2 => ['ended_at' => '2026-01-01 12:00:00'],
                3 => ['ended_at' => '2026-01-02 12:00:00'],
                default => null,
            };
        });
        $runner = $this->createMock(Runner::class);
        $runner->expects(self::exactly(2))->method('start')->willReturnCallback(
            static function (int $id, string $origin): array {
                self::assertContains($id, [2, 4]);
                self::assertSame('cron', $origin);
                return ['run_id' => $id + 10, 'origin' => 'cron'];
            }
        );
        $runner->expects(self::exactly(2))->method('advance')->willReturnCallback(
            static function (int $id, int $run, int $steps): array {
                self::assertContains($id, [2, 4]);
                self::assertSame($id + 10, $run);
                self::assertSame(10, $steps);
                return [];
            }
        );
        $clock = $this->createStub(DateTime::class);
        $clock->method('gmtTimestamp')->willReturn(strtotime('2026-01-02 12:00:00 UTC'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');
        (new Audit($scope, $reports, $runner, $clock, $logger))->execute();
    }

    public function testAdminResumesWithoutOptInButCliAndDisabledCronRemainUnderOperatorControl(): void
    {
        $scope = $this->createStub(Scope::class);
        $scope->method('stores')->willReturn([$this->store(1), $this->store(2), $this->store(3), $this->store(4)]);
        $scope->method('interval')->willReturnMap([[1, 0], [2, 24], [3, 0], [4, 24]]);
        $reports = $this->createStub(Reports::class);
        $reports->method('latest')->willReturnCallback(static function (int $id, bool $active = false): array {
            self::assertTrue($active);
            return ['run_id' => 100 + $id, 'origin' => [1 => 'admin', 2 => 'cli', 3 => 'cron', 4 => 'cron'][$id]];
        });
        $runner = $this->createMock(Runner::class);
        $runner->expects(self::never())->method('start');
        $runner->expects(self::exactly(2))->method('advance')->willReturnCallback(
            static function (int $id, int $run, int $steps): array {
                self::assertContains($id, [1, 4]);
                self::assertSame(100 + $id, $run);
                self::assertSame(10, $steps);
                return [];
            }
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');
        (new Audit($scope, $reports, $runner, $this->createStub(DateTime::class), $logger))->execute();
    }

    public function testFailureAndInactiveStoreDoNotPreventLaterStoreProgress(): void
    {
        $scope = $this->createMock(Scope::class);
        $scope->method('stores')->willReturn([$this->store(1), $this->store(2, false), $this->store(3)]);
        $scope->expects(self::once())->method('interval')->with(3)->willReturn(0);
        $failure = new \RuntimeException('Store unavailable');
        $reports = $this->createMock(Reports::class);
        $reports->expects(self::exactly(3))->method('prune')->willReturnCallback(
            static function (int $id) use ($failure): void {
                if ($id === 1) {
                    throw $failure;
                }
            }
        );
        $reports->expects(self::once())->method('latest')->with(3, true)->willReturn(['run_id' => 13, 'origin' => 'admin']);
        $runner = $this->createMock(Runner::class);
        $runner->expects(self::once())->method('advance')->with(3, 13, 10)->willReturn([]);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')
            ->with('Safety audit paused for store {store}.', ['store' => 1, 'exception' => $failure]);
        (new Audit($scope, $reports, $runner, $this->createStub(DateTime::class), $logger))->execute();
    }
}

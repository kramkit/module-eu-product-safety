<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Test\Unit;

use KramKit\EuProductSafety\Model\Digest\Settings;
use KramKit\EuProductSafety\Model\Monitor\Reports;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Serialize\Serializer\Json;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DigestEnrollmentTest extends TestCase
{
    #[DataProvider('runs')]
    public function testOnlyAuthorizedCompletedComparisonsAreQueued(
        string $phase,
        ?int $baseline,
        bool $enabled,
        bool $queued
    ): void {
        $run = [
            'phase' => $phase, 'baseline_id' => $baseline, 'active_store' => null, 'run_id' => 22, 'store_id' => 3,
            'cursor_id' => 30, 'ended_at' => '2026-12-30 01:00:00', 'summary' => ['checked' => 2],
        ];
        $settings = $this->createMock(Settings::class);
        if ($phase === 'done' && $baseline) {
            $settings->expects(self::once())->method('authorization')->with(3)->willReturn(
                $enabled ? ['recipient' => 'audit@example.test', 'fingerprint' => 'authorized'] : null
            );
        } else {
            $settings->expects(self::never())->method('authorization');
        }

        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::once())->method('update')->with(
            'sample_kramkit_safety_run',
            self::callback(static function (array $data) use ($queued): bool {
                if ($queued) {
                    self::assertSame('pending', $data['digest_status']);
                    self::assertSame('authorized', $data['digest_authorization']);
                    self::assertSame('2026-12-30 01:00:00', $data['digest_due_at']);
                    self::assertStringNotContainsString('@', json_encode($data, JSON_THROW_ON_ERROR));
                } else {
                    self::assertArrayNotHasKey('digest_status', $data);
                }
                return true;
            }),
            ['run_id = ?' => 22]
        );
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnCallback(static fn (string $table): string => 'sample_' . $table);

        (new Reports($resource, new Json(), $settings))->save($run, []);
    }

    public static function runs(): array
    {
        return [
            ['done', 20, true, true],
            ['done', 20, false, false],
            ['done', null, true, false],
            ['diff', 20, true, false],
            ['stopped', 20, true, false],
            ['stale', 20, true, false],
        ];
    }
}

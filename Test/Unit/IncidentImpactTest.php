<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Test\Unit;

use KramKit\EuProductSafety\Model\Incident\Impact;
use KramKit\EuProductSafety\Model\Incident\Input;
use KramKit\EuProductSafety\Model\Incident\Records;
use PHPUnit\Framework\TestCase;

class IncidentImpactTest extends TestCase
{
    public function testOrderDeduplicationKeepsIndividualAssessmentsAndUnknownLotsVisible(): void
    {
        $impact = new Impact($this->createStub(Records::class), new Input());
        $result = $impact->summarize(
            [['product_id' => 10, 'lots' => ['LOT-01']], ['product_id' => 20, 'lots' => []]],
            [
                1 => ['product_id' => 10, 'order_id' => '41'],
                2 => ['product_id' => 20, 'order_id' => '41'],
                3 => ['product_id' => 10, 'order_id' => '42'],
                4 => ['product_id' => 10, 'order_id' => '43'],
            ],
            [
                1 => ['product_id' => 10, 'order_id' => '41', 'decision' => 'affected', 'remedy' => 'completed'],
                2 => ['product_id' => 20, 'order_id' => '41', 'decision' => 'affected', 'remedy' => 'requested'],
                3 => ['product_id' => 10, 'order_id' => '42', 'decision' => 'excluded', 'remedy' => 'none'],
                5 => ['product_id' => 10, 'order_id' => '44', 'decision' => 'affected', 'remedy' => 'withdrawn'],
            ]
        );

        self::assertSame([
            'candidates' => 4, 'candidate_orders' => 3, 'unreviewed' => 1, 'affected' => 3,
            'excluded' => 1, 'affected_orders' => 2, 'detached' => 1, 'open_remedies' => 1,
        ], $result['summary']);
        self::assertSame(['LOT-01'], $result['rows'][4]['lots']);
        self::assertNull($result['rows'][4]['assessment']);
        self::assertNull($result['rows'][5]['sales']);
        self::assertFalse($result['overflow']);
    }

    public function testOversizedScopeReturnsNoPartialPreview(): void
    {
        $records = $this->createMock(Records::class);
        $records->expects(self::once())->method('assessments')->with(9)->willReturn([]);
        $head = ['case_id' => 9, 'to_date' => '2025-01-31'];
        $records->expects(self::once())->method('salesRows')->with($head, '2025-02-01', Impact::MAX_ITEMS + 1)
            ->willReturn(array_fill(0, Impact::MAX_ITEMS + 1, []));
        $impact = new Impact($records, new Input());
        self::assertSame(['overflow' => true, 'rows' => [], 'summary' => []], $impact->inspect($head));
    }
}

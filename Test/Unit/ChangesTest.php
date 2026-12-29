<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Test\Unit;

use KramKit\EuProductSafety\Model\Monitor\Changes;
use PHPUnit\Framework\TestCase;

class ChangesTest extends TestCase
{
    private function row(string $sku, array $issues = [], bool $excluded = false): array
    {
        return [
            'product' => ['sku' => $sku], 'issues' => $issues, 'excluded' => $excluded,
            'components' => [], 'profile' => null, 'revision' => null, 'exception' => null,
        ];
    }

    private function previous(string $sku, string $outcome, string $issues): array
    {
        return ['sku' => $sku, 'outcome' => $outcome, 'issues' => $issues,
            'components' => null, 'until_date' => null];
    }

    public function testInitialRunStoresOnlyFindingsAndExclusions(): void
    {
        $changes = new Changes();
        $summary = $changes->emptySummary();
        $items = $changes->compare(['run_id' => 1, 'baseline_id' => null], [
            1 => $this->row('CLEAR'),
            2 => $this->row('OPEN', ['z', 'a', 'z']),
            3 => $this->row('EXCLUDED', ['a'], true),
        ], [], $summary);

        self::assertCount(2, $items);
        self::assertSame(['initial', 'initial'], array_column($items, 'transition'));
        self::assertSame('a,z', $items[0]['issues']);
        self::assertSame(3, $summary['checked']);
        self::assertSame(1, $summary['clear']);
        self::assertSame(1, $summary['open']);
        self::assertSame(1, $summary['excluded']);
        self::assertSame(2, $summary['initial']);
        self::assertSame(['a' => 1, 'z' => 1], $summary['reasons']);
    }

    public function testTransitionsAndReasonsAccumulateAcrossPages(): void
    {
        $changes = new Changes();
        $summary = $changes->emptySummary();
        $run = ['run_id' => 9, 'baseline_id' => 8];
        $before = [
            2 => $this->previous('FIX', 'open', 'a'),
            3 => $this->previous('DEFER', 'open', 'a'),
            4 => $this->previous('RESTORE', 'excluded', 'a'),
            5 => $this->previous('CHANGE', 'open', 'a'),
            6 => $this->previous('SAME', 'open', 'a'),
            7 => $this->previous('REOPEN', 'excluded', 'a'),
        ];
        $first = $changes->compare($run, [
            1 => $this->row('NEW', ['a']),
            2 => $this->row('FIX'),
            3 => $this->row('DEFER', ['a'], true),
        ], $before, $summary);
        $second = $changes->compare($run, [
            4 => $this->row('RESTORE'),
            5 => $this->row('CHANGE', ['b', 'a']),
            6 => $this->row('SAME', ['a']),
            7 => $this->row('REOPEN', ['a']),
        ], $before, $summary);

        self::assertSame(['new', 'fixed', 'deferred'], array_column($first, 'transition'));
        self::assertSame(['restored', 'changed', 'unchanged', 'new'], array_column($second, 'transition'));
        self::assertSame(7, $summary['checked']);
        self::assertSame(2, $summary['clear']);
        self::assertSame(4, $summary['open']);
        self::assertSame(1, $summary['excluded']);
        self::assertSame(2, $summary['new']);
        foreach (['fixed', 'deferred', 'restored', 'changed', 'unchanged'] as $transition) {
            self::assertSame(1, $summary[$transition], $transition);
        }
        self::assertSame(['a' => 4, 'b' => 1], $summary['reasons']);
        self::assertSame('a', $second[1]['prior_issues']);
        self::assertSame('a,b', $second[1]['issues']);
    }

    public function testEvidenceChangesAreStableAndDepartureIsNeverAFix(): void
    {
        $changes = new Changes();
        $summary = $changes->emptySummary();
        $row = $this->row('SKU', ['b', 'a']);
        $row['components'] = ['z', 'a'];
        $row['exception'] = ['until_date' => '2026-12-31'];
        $previous = $this->previous('SKU', 'open', 'a,b');
        $previous['components'] = '["a","z"]';
        $previous['until_date'] = '2026-12-31';
        $run = ['run_id' => 2, 'baseline_id' => 1];
        $same = $changes->compare($run, [10 => $row], [10 => $previous], $summary);
        self::assertSame('unchanged', $same[0]['transition']);
        self::assertSame('["a","z"]', $same[0]['components']);
        $row['product']['sku'] = 'RENAMED';
        $renamed = $changes->compare($run, [10 => $row], [10 => $previous], $summary);
        self::assertSame('changed', $renamed[0]['transition']);
        self::assertSame('SKU', $renamed[0]['prior_sku']);

        $left = $changes->departed(2, ['product_id' => '11', 'sku' => 'LEFT', 'issues' => 'a']);
        self::assertSame('left', $left['transition']);
        self::assertSame('absent', $left['outcome']);
        self::assertSame(11, $left['product_id']);
        self::assertSame('a', $left['prior_issues']);
        self::assertSame(0, $summary['fixed']);
    }
}

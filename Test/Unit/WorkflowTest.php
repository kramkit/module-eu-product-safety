<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Test\Unit;

use KramKit\EuProductSafety\Model\Records;
use KramKit\EuProductSafety\Model\Review;
use KramKit\EuProductSafety\Model\Workflow;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class WorkflowTest extends TestCase
{
    private const HEAD = ['profile_id' => 9, 'store_id' => 3, 'revision' => 4, 'live_revision' => 2];
    private const DRAFT = ['fields' => ['source' => 'Supplier A'], 'products' => [['sku' => 'NEW']]];

    /**
     * @var AdapterInterface&MockObject
     */
    private AdapterInterface $db;

    /**
     * @var Records&MockObject
     */
    private Records $records;

    /**
     * @var Review&MockObject
     */
    private Review $review;

    /**
     * @var ManagerInterface&MockObject
     */
    private ManagerInterface $events;

    /**
     * @var Workflow
     */
    private Workflow $workflow;

    protected function setUp(): void
    {
        $this->db = $this->createMock(AdapterInterface::class);
        $this->records = $this->createMock(Records::class);
        $this->review = $this->createMock(Review::class);
        $this->events = $this->createMock(ManagerInterface::class);
        $this->records->method('db')->willReturn($this->db);
        $this->records->expects(self::once())->method('profile')->with(9, true)->willReturn(self::HEAD);
        $this->db->expects(self::once())->method('beginTransaction');
        $this->workflow = new Workflow($this->records, $this->review, $this->events);
    }

    public function testStaleFormCannotOverwriteNewerRevision(): void
    {
        $this->db->expects(self::once())->method('rollBack');
        $this->db->expects(self::never())->method('commit');
        $this->records->expects(self::never())->method('record');
        $this->review->expects(self::never())->method('capture');
        $this->events->expects(self::never())->method('dispatch');
        $this->expectException(LocalizedException::class);
        $this->workflow->apply('draft', 9, 3, 1, 3, ['label' => 'Unsaved']);
    }

    public function testDecisionUsesOnlySavedContentAndRefreshesOldAndNewProductsAfterCommit(): void
    {
        $committed = false;
        $this->db->expects(self::once())->method('commit')->willReturnCallback(
            static function () use (&$committed) {
                $committed = true;
            }
        );
        $this->records->expects(self::once())->method('revision')->with(9, 4)
            ->willReturn(['action' => 'draft', 'snapshot' => self::DRAFT]);
        $offers = [22 => ['sku' => 'NEW']];
        $this->review->expects(self::once())->method('inspect')->with(self::HEAD, self::DRAFT)
            ->willReturn(['issues' => [], 'offers' => $offers]);
        $this->records->expects(self::once())->method('replace')->with(9, 3, 5, $offers)->willReturn([17, 22]);
        $this->records->expects(self::once())->method('record')->with(9, 5, 'publish', 1, self::DRAFT);
        $this->events->expects(self::once())->method('dispatch')->willReturnCallback(
            static function ($event, $data) use (&$committed) {
                self::assertTrue($committed);
                self::assertSame('clean_cache_by_tags', $event);
                self::assertSame(['kk_safety_17', 'kk_safety_22'], $data['object']->getIdentities());
            }
        );
        self::assertSame(9, $this->workflow->apply('publish', 9, 4, 1, 7, ['source' => 'Unsaved']));
    }

    public function testFailedReviewDoesNotReplaceAnyProductInTheBatch(): void
    {
        $this->records->expects(self::once())->method('revision')
            ->willReturn(['action' => 'draft', 'snapshot' => self::DRAFT]);
        $this->review->expects(self::once())->method('inspect')
            ->willReturn(['issues' => ['Conflict'], 'offers' => [22 => ['sku' => 'NEW']]]);
        $this->records->expects(self::never())->method('replace');
        $this->records->expects(self::never())->method('record');
        $this->db->expects(self::once())->method('rollBack');
        $this->events->expects(self::never())->method('dispatch');
        $this->expectException(LocalizedException::class);
        $this->workflow->apply('publish', 9, 4, 1);
    }

    public function testRemovalReportsTheLiveRevisionAndPreservesTheNewerDraft(): void
    {
        $this->records->expects(self::exactly(2))->method('revision')->willReturnMap([
            [9, 4, ['action' => 'draft', 'snapshot' => self::DRAFT]],
            [9, 2, ['action' => 'publish', 'snapshot' => ['products' => [['sku' => 'OLD']]]]],
        ]);
        $snapshot = self::DRAFT + ['removal' => ['revision' => 2, 'skus' => ['OLD']]];
        $this->records->expects(self::once())->method('record')->with(9, 5, 'remove', 1, $snapshot);
        $this->records->expects(self::once())->method('replace')->with(9, 3, 5, [])->willReturn([17]);
        $this->db->expects(self::once())->method('commit');
        $this->events->expects(self::once())->method('dispatch');
        $this->review->expects(self::never())->method('inspect');
        self::assertSame(9, $this->workflow->apply('remove', 9, 4, 1));
    }
}

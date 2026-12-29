<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model;

use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\LocalizedException;

class Workflow
{
    /**
     * @param Records $records
     * @param Review $review
     * @param ManagerInterface $events
     */
    public function __construct(
        private readonly Records $records,
        private readonly Review $review,
        private readonly ManagerInterface $events
    ) {
    }

    /**
     * Lock the reviewed revision and publish only persisted content, ignoring submitted decision fields.
     *
     * @param string $action
     * @param int $id
     * @param int $expected
     * @param int $actorId
     * @param int $storeId
     * @param array $fields
     */
    public function apply(
        string $action,
        int $id,
        int $expected,
        int $actorId,
        int $storeId = 0,
        array $fields = []
    ): int {
        if ($actorId <= 0 || !in_array($action, ['draft', 'publish', 'remove'], true)) {
            throw new LocalizedException(__('Invalid review decision.'));
        }
        $db = $this->records->db();
        $changed = [];
        $db->beginTransaction();
        try {
            if ($id === 0 && $expected === 0 && $action === 'draft') {
                $snapshot = $this->review->capture($storeId, $fields);
                $id = $this->records->create($storeId, $snapshot['fields']['label']);
            }
            $head = $this->records->profile($id, true);
            if ((int)$head['revision'] !== $expected) {
                throw new LocalizedException(__('Profile changed. Review the latest revision.'));
            }
            $storeId = (int)$head['store_id'];
            if ($action === 'draft') {
                $snapshot ??= $this->review->capture($storeId, $fields);
            } else {
                $latest = $this->records->revision($id, $expected);
                $snapshot = $latest['snapshot'];
                $offers = [];
                if ($action === 'publish') {
                    if ($latest['action'] !== 'draft') {
                        throw new LocalizedException(__('Save a new draft before publishing.'));
                    }
                    $review = $this->review->inspect($head, $snapshot);
                    if ($review['issues'] || !$review['offers']) {
                        throw new LocalizedException(__('Publication stopped. Resolve the review issues first.'));
                    }
                    $offers = $review['offers'];
                } elseif (!$head['live_revision']) {
                    throw new LocalizedException(__('This profile has no published safety information.'));
                }
                if ($action === 'remove') {
                    $live = (int)$head['live_revision'];
                    $previous = $this->records->revision($id, $live)['snapshot'];
                    $snapshot['removal'] = [
                        'revision' => $live,
                        'skus' => array_column($previous['products'], 'sku'),
                    ];
                }
                $changed = $this->records->replace($id, $storeId, $expected + 1, $offers);
            }
            $this->records->record($id, $expected + 1, $action, $actorId, $snapshot);
            $db->commit();
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
        try {
            foreach (array_chunk($changed, 50) as $ids) {
                $this->events->dispatch('clean_cache_by_tags', ['object' => new CacheTags($ids)]);
            }
        } catch (\Throwable $error) {
            throw new LocalizedException(
                __('Decision saved. Refresh the full page cache and verify the affected product pages.')
            );
        }
        return $id;
    }
}

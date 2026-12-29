<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model\Library;

use KramKit\EuProductSafety\Model\Records;
use KramKit\EuProductSafety\Model\Review;
use KramKit\EuProductSafety\Model\Scope;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;

class ProfileImpact
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Records $records,
        private readonly Review $review,
        private readonly Library $library,
        private readonly Scope $scope
    ) {
    }

    public function preview(int $versionId, int $page = 1): array
    {
        $target = $this->library->version($versionId);
        $db = $this->records->db();
        $query = $this->references($target)->reset(Select::COLUMNS)->columns('p.profile_id')
            ->group('p.profile_id')->order('p.profile_id ASC')
            ->limit(Library::PAGE_SIZE + 1, Library::PAGE_SIZE * ($page - 1));
        $ids = $db->fetchCol($query);
        $hasNext = count($ids) > Library::PAGE_SIZE;
        $ids = array_slice($ids, 0, Library::PAGE_SIZE);
        $profiles = [];
        if ($ids) {
            $query = $this->references($target)->where('p.profile_id IN (?)', $ids)
                ->order(['p.profile_id ASC', 'v.version ASC']);
            foreach ($db->fetchAll($query) as $row) {
                $id = $row['profile_id'];
                $profiles[$id] ??= [
                    'id' => (int)$id,
                    'store_id' => (int)$row['store_id'],
                    'label' => $row['label'],
                    'revision' => (int)$row['revision'],
                    'live_revision' => (int)$row['live_revision'],
                    'current' => [],
                    'live' => [],
                    'stage' => false,
                ];
                $version = ['id' => (int)$row['version_id'], 'number' => (int)$row['version']];
                if ((int)$row['ref_revision'] === (int)$row['revision']) {
                    $profiles[$id]['current'][] = $version;
                    $profiles[$id]['stage'] = $profiles[$id]['stage']
                        || $version['id'] !== $versionId;
                }
                if ((int)$row['ref_revision'] === (int)$row['live_revision']) {
                    $profiles[$id]['live'][] = $version;
                }
            }
            foreach ($profiles as &$profile) {
                $profile['stage'] = $profile['stage'] && $this->eligible($target, $profile['store_id']);
            }
            unset($profile);
        }
        return ['target' => $target, 'profiles' => $profiles, 'has_next' => $hasNext];
    }

    /**
     * Advance only selected profile heads with their exact previewed revision.
     *
     * @param array<int|string, int|string> $selected Expected head revision keyed by profile ID.
     */
    public function stage(int $versionId, array $selected, int $actorId): int
    {
        if ($actorId <= 0 || !$selected || count($selected) > Library::PAGE_SIZE) {
            throw new LocalizedException(__('Select profiles from one impact preview page.'));
        }
        foreach ($selected as $id => $revision) {
            if (!References::isId((string)$id) || !(is_string($revision) || is_int($revision))
                || !References::isId((string)$revision)
            ) {
                throw new LocalizedException(__('Reload the impact preview and select the profiles again.'));
            }
        }
        ksort($selected, SORT_NUMERIC);
        $db = $this->records->db();
        $db->beginTransaction();
        try {
            $target = $this->library->version($versionId, true);
            $key = $target['kind'] === 'document' ? 'document_refs' : $target['kind'] . '_ref';
            $stores = [];
            foreach ($selected as $id => $expected) {
                $head = $this->records->profile((int)$id, true);
                if ((int)$head['revision'] !== (int)$expected) {
                    throw new LocalizedException(__('Profile #%1 changed. Reload the impact preview.', $id));
                }
                $storeId = (int)$head['store_id'];
                if (!$this->eligible($target, $storeId)) {
                    throw new LocalizedException(__('This version cannot be staged for profile #%1.', $id));
                }
                $stores[$id] = $storeId;
            }
            $query = $this->references($target)->where('p.profile_id IN (?)', array_keys($selected))
                ->where('r.revision = p.revision');
            $pinned = [];
            foreach ($db->fetchAll($query) as $row) {
                $pinned[$row['profile_id']][] = (string)$row['version_id'];
            }
            foreach ($selected as $id => $expected) {
                $current = $pinned[$id] ?? [];
                if (!$current || $current === [(string)$versionId]) {
                    throw new LocalizedException(__('Profile #%1 does not need this draft change.', $id));
                }
                $revision = $this->records->revision((int)$id, (int)$expected);
                $fields = $revision['snapshot']['fields'];
                $fields[$key] = $key === 'document_refs'
                    ? $this->replaceDocument((string)($fields[$key] ?? ''), $current, (string)$versionId)
                    : (string)$versionId;
                $snapshot = $this->review->capture($stores[$id], $fields);
                $snapshot['library_change'] = [
                    'kind' => $target['kind'],
                    'item_id' => (int)$target['item_id'],
                    'from_versions' => $current,
                    'to_version' => (string)$versionId,
                ];
                $this->records->record((int)$id, (int)$expected + 1, 'draft', $actorId, $snapshot);
            }
            $db->commit();
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
        return count($selected);
    }

    private function replaceDocument(string $value, array $old, string $replacement): string
    {
        $ids = References::documentIds($value);
        $proposed = [];
        foreach ($ids as $id) {
            $id = in_array($id, $old, true) ? $replacement : $id;
            $proposed[$id] = $id;
        }
        return implode(',', $proposed);
    }

    private function eligible(array $target, int $storeId): bool
    {
        if ($target['kind'] !== 'document') {
            return true;
        }
        return $target['status'] === 'approved' && (int)$target['store_id'] === $storeId
            && $target['locale'] === $this->scope->locale($storeId);
    }

    private function references(array $target): Select
    {
        return $this->records->db()->select()
            ->from(['v' => $this->table('library_version')], ['version_id', 'version'])
            ->joinInner(
                ['r' => $this->table('library_profile_ref')],
                'v.version_id = r.version_id',
                ['ref_revision' => 'revision']
            )
            ->joinInner(
                ['p' => $this->table('profile')],
                'r.profile_id = p.profile_id AND (r.revision = p.revision OR r.revision = p.live_revision)',
                ['profile_id', 'label', 'store_id', 'revision', 'live_revision']
            )
            ->where('v.item_id = ?', $target['item_id'])->where('r.kind = ?', $target['kind']);
    }

    private function table(string $name): string
    {
        return $this->resource->getTableName('kramkit_safety_' . $name);
    }
}

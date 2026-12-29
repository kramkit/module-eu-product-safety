<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model\Library;

use InvalidArgumentException;
use KramKit\EuProductSafety\Model\CacheTags;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Store\Api\StoreRepositoryInterface;

class Library
{
    public const PAGE_SIZE = 30;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Json $json,
        private readonly Input $input,
        private readonly ManagerInterface $events,
        private readonly StoreRepositoryInterface $stores
    ) {
    }

    public function saveVersion(string $kind, int $itemId, int $expected, array $input, int $actorId): int
    {
        $this->requireActor($actorId);
        $fields = $this->input->version($kind, $input);
        $fields['payload'] = $this->json->serialize($fields['payload']);
        $db = $this->db();
        $items = $this->table('library_item');
        $versions = $this->table('library_version');
        $db->beginTransaction();
        try {
            if ($itemId === 0 && $expected === 0) {
                $db->insert($items, ['kind' => $kind]);
                $itemId = (int)$db->lastInsertId($items);
            }
            $head = $db->fetchRow($db->select()->from($items)->where('item_id = ?', $itemId)->forUpdate());
            if (!$head || $head['kind'] !== $kind || (int)$head['latest_version'] !== $expected) {
                throw new LocalizedException(__('The library entry changed. Review its latest version.'));
            }

            $db->insert($versions, $fields + [
                'item_id' => $itemId,
                'version' => $expected + 1,
                'actor_id' => $actorId,
            ]);
            $id = (int)$db->lastInsertId($versions);
            $db->update($items, ['latest_version' => $expected + 1], ['item_id = ?' => $itemId]);
            $db->commit();
            return $id;
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }

    public function approveDocument(int $id, int $actorId): void
    {
        $this->requireActor($actorId);
        $document = $this->version($id);
        if ($document['kind'] !== 'document' || $document['status'] !== 'pending'
            || !Input::isDocumentUrl($document['payload']['url'] ?? '')
        ) {
            throw new LocalizedException(__('Only a pending document version with a valid URL can be approved.'));
        }
        $changed = $this->db()->update($this->table('library_version'), [
            'status' => 'approved',
            'approved_by' => $actorId,
            'approved_at' => gmdate('Y-m-d H:i:s'),
        ], ['version_id = ?' => $id, 'status = ?' => 'pending']);
        if (!$changed) {
            throw new LocalizedException(__('The document version changed. Reload it before approving.'));
        }
    }

    public function revokeDocument(int $id, int $actorId, string $reason): void
    {
        $this->requireActor($actorId);
        $document = $this->version($id);
        if ($document['kind'] !== 'document' || $document['status'] !== 'approved') {
            throw new LocalizedException(__('Only an approved document version can be revoked.'));
        }
        $changed = $this->db()->update($this->table('library_version'), [
            'status' => 'revoked',
            'revoked_by' => $actorId,
            'revoked_at' => gmdate('Y-m-d H:i:s'),
            'revocation_reason' => $this->input->reason($reason),
        ], ['version_id = ?' => $id, 'status = ?' => 'approved']);
        if (!$changed) {
            throw new LocalizedException(__('The document version changed. Reload it before revoking.'));
        }
        try {
            $this->events->dispatch('clean_cache_by_tags', ['object' => new CacheTags()]);
        } catch (\Throwable) {
            throw new LocalizedException(__('Document revoked. Refresh the full page cache to remove stale links.'));
        }
    }

    public function listing(string $kind, int $page): array
    {
        $query = $this->versions()
            ->where('i.kind = ?', $kind)->where('i.latest_version = v.version')
            ->order('v.item_id DESC')->limit(self::PAGE_SIZE + 1, self::PAGE_SIZE * ($page - 1));
        return $this->db()->fetchAll($query);
    }

    public function history(int $itemId, int $page): array
    {
        $query = $this->versions()
            ->where('v.item_id = ?', $itemId)->order('v.version DESC')
            ->limit(self::PAGE_SIZE + 1, self::PAGE_SIZE * ($page - 1));
        return $this->db()->fetchAll($query);
    }

    public function version(int $id, bool $lock = false): array
    {
        $query = $this->versions()->where('v.version_id = ?', $id);
        if ($lock) {
            $query->forUpdate();
        }
        $row = $this->db()->fetchRow($query);
        if (!$row) {
            throw new LocalizedException(__('The library version does not exist.'));
        }
        $row['payload'] = $this->json->unserialize($row['payload']);
        return $row;
    }

    public function contact(string $versionId, string $role): array
    {
        if (!References::isId($versionId) || !in_array($role, References::CONTACTS, true)) {
            return [];
        }
        $query = $this->versions(['payload'])->where('v.version_id = ?', $versionId)->where('i.kind = ?', $role);
        $payload = $this->db()->fetchOne($query);
        return $payload ? array_intersect_key($this->json->unserialize($payload), array_flip([
            'name', 'address', 'country', 'email',
        ])) : [];
    }

    public function contactChoices(string $role, string $selected = ''): array
    {
        if (!in_array($role, References::CONTACTS, true)) {
            return [];
        }
        $query = $this->versions(['version_id', 'version', 'label'])->where('i.kind = ?', $role);
        $latest = 'v.version = i.latest_version';
        if (References::isId($selected)) {
            $latest .= $this->db()->quoteInto(' OR v.version_id = ?', $selected);
        }
        $choices = [];
        foreach ($this->db()->fetchAll($query->where($latest)->order(['v.label ASC', 'v.version DESC'])) as $row) {
            $choices[$row['version_id']] = (string)__('%1 · version %2', $row['label'], $row['version']);
        }
        return $choices;
    }

    public function documentChoices(int $storeId, string $locale, string $selected = ''): array
    {
        $db = $this->db();
        $query = $this->versions(['version_id', 'version', 'label', 'store_id', 'locale', 'policy', 'status'])
            ->where('i.kind = ?', 'document');
        $eligible = "v.status = 'approved'";
        if ($storeId > 0) {
            $eligible .= $db->quoteInto(' AND v.store_id = ?', $storeId);
            $eligible .= $db->quoteInto(' AND v.locale = ?', $locale);
        }
        $newer = $db->select()->from(['n' => $this->table('library_version')], ['version_id'])
            ->where('n.item_id = v.item_id')->where('n.version > v.version')
            ->where('n.store_id = v.store_id AND n.locale = v.locale')->where('n.status = ?', 'approved');
        $visible = '(' . $eligible . ' AND NOT EXISTS (' . $newer->assemble() . '))';
        $selectedIds = References::documentIds($selected);
        if ($selectedIds) {
            $visible .= $db->quoteInto(' OR v.version_id IN (?)', $selectedIds);
        }
        $choices = [];
        foreach ($db->fetchAll($query->where($visible)->order(['v.label ASC', 'v.version DESC'])) as $row) {
            $choices[$row['version_id']] = (string)__('%1 · version %2 · store #%3 / %4 · %5 · %6',
                $row['label'], $row['version'], $row['store_id'], $row['locale'],
                $row['policy'] === 'public' ? __('Storefront') : __('Staff only'),
                $this->statusLabel($row['status'])
            );
        }
        return $choices;
    }

    public function documentIssues(string $refs, int $storeId, string $locale): array
    {
        try {
            $ids = References::documentIds($refs);
        } catch (InvalidArgumentException $error) {
            return [$error->getMessage()];
        }
        return $this->validateDocuments($ids, $this->documents($ids, $storeId, $locale));
    }

    /** Resolve shared document pins in bounded groups, independently of the number of combinations. */
    public function checkSets(array $sets, int $storeId, string $locale): array
    {
        $all = $result = $groups = $available = [];
        foreach ($sets as $refs) {
            try {
                $ids = References::documentIds($refs);
                $groups[$refs] = $ids;
                foreach ($ids as $id) {
                    $all[$id] = $id;
                }
            } catch (InvalidArgumentException $error) {
                $result[$refs] = true;
            }
        }
        foreach (array_chunk($all, 500) as $chunk) {
            $available += $this->documents($chunk, $storeId, $locale);
        }
        foreach ($groups as $refs => $ids) {
            $result[$refs] = (bool)$this->validateDocuments($ids, $available);
        }
        return $result;
    }

    /** Apply the same version, store, approval and duplicate checks to drafts and audits. */
    private function validateDocuments(array $ids, array $rows): array
    {
        $issues = [];
        $entries = [];
        foreach ($ids as $id) {
            $row = $rows[$id] ?? null;
            if (!$row) {
                $issues[] = (string)__('Document version #%1 needs approval for this store view and locale.', $id);
                continue;
            }
            if (isset($entries[$row['item_id']])) {
                $issues[] = (string)__('Choose only one version of document %1.', $row['label']);
            }
            $entries[$row['item_id']] = true;
        }
        return $issues;
    }

    /**
     * Build shopper-safe labels and a cache-independent access URL from one batched lookup.
     */
    public function publicDocuments(array $refs, int $storeId, string $locale): array
    {
        $documents = [];
        $rows = $this->documents($refs, $storeId, $locale, true);
        if (!$rows) {
            return $documents;
        }
        $store = $this->stores->getById($storeId);
        foreach ($refs as $ref) {
            if (isset($rows[$ref])) {
                $documents[$ref] = [
                    'label' => $rows[$ref]['label'],
                    'url' => $store->getUrl('kramkit_safety_document/document/view', [
                        'id' => $ref,
                        '_nosid' => true,
                        '_scope_to_url' => true,
                    ]),
                ];
            }
        }
        return $documents;
    }

    public function publicDestination(string $id, int $storeId, string $locale): ?string
    {
        if (!References::isId($id)) {
            return null;
        }
        $db = $this->db();
        $assigned = $db->select()->from(['r' => $this->table('library_profile_ref')], [])
            ->joinInner(
                ['p' => $this->table('profile')],
                'p.profile_id = r.profile_id AND p.live_revision = r.revision',
                []
            )
            ->joinInner(
                ['o' => $this->table('offer')],
                'o.profile_id = p.profile_id AND o.revision = p.live_revision AND o.store_id = p.store_id',
                []
            )->columns('r.version_id')->where('r.version_id = v.version_id')
            ->where('r.kind = ?', 'document')->where('p.store_id = ?', $storeId);
        $query = $this->approvedDocuments([$id], $storeId, $locale, true)->columns('v.payload')
            ->where('EXISTS (' . $assigned->assemble() . ')');
        $row = $db->fetchRow($query);
        if (!$row) {
            return null;
        }

        $url = $this->json->unserialize($row['payload'])['url'] ?? '';
        return is_string($url) && Input::isDocumentUrl($url) ? $url : null;
    }

    /**
     * Record pinned references alongside the immutable profile revision in its existing transaction.
     */
    public function indexProfile(int $id, int $revision, array $fields): void
    {
        $rows = [];
        foreach (References::CONTACTS as $role) {
            $version = (string)($fields[$role . '_ref'] ?? '');
            if (References::isId($version)) {
                $rows[] = [$id, $revision, $version, $role];
            }
        }
        foreach (References::documentIds((string)($fields['document_refs'] ?? '')) as $version) {
            $rows[] = [$id, $revision, $version, 'document'];
        }
        if ($rows) {
            $this->db()->insertArray($this->table('library_profile_ref'), [
                'profile_id', 'revision', 'version_id', 'kind',
            ], $rows);
        }
    }

    public function statusLabel(string $status): string
    {
        return (string)match ($status) {
            'available' => __('Available'),
            'pending' => __('Pending review'),
            'approved' => __('Approved'),
            'revoked' => __('Revoked'),
            default => __('Unknown'),
        };
    }

    private function documents(array $ids, int $storeId, string $locale, bool $public = false): array
    {
        if (!$ids || $storeId <= 0 || $locale === '') {
            return [];
        }
        $rows = [];
        foreach ($this->db()->fetchAll($this->approvedDocuments($ids, $storeId, $locale, $public)) as $row) {
            $rows[$row['version_id']] = $row;
        }
        return $rows;
    }

    private function approvedDocuments(array $ids, int $storeId, string $locale, bool $public): Select
    {
        $query = $this->versions(['version_id', 'item_id', 'label'])
            ->where('i.kind = ?', 'document')->where('v.status = ?', 'approved')
            ->where('v.store_id = ?', $storeId)->where('v.locale = ?', $locale)
            ->where('v.version_id IN (?)', $ids);
        if ($public) {
            $query->where('v.policy = ?', 'public');
        }
        return $query;
    }

    private function versions(array $columns = ['*']): Select
    {
        return $this->db()->select()->from(['v' => $this->table('library_version')], $columns)
            ->joinInner(['i' => $this->table('library_item')], 'i.item_id = v.item_id', ['kind', 'latest_version']);
    }

    private function db(): AdapterInterface
    {
        return $this->resource->getConnection();
    }

    private function table(string $name): string
    {
        return $this->resource->getTableName('kramkit_safety_' . $name);
    }

    private function requireActor(int $actorId): void
    {
        if ($actorId <= 0) {
            throw new LocalizedException(__('A signed-in administrator is required.'));
        }
    }
}

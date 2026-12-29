<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model;

use KramKit\EuProductSafety\Model\Library\Library;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\Serializer\Json;

class Records
{
    /**
     * @param ResourceConnection $resource
     * @param Library $library
     * @param Json $json
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Library $library,
        private readonly Json $json
    ) {
    }

    /**
     * Use the same connection for the profile lock, history and published offers.
     */
    public function db(): AdapterInterface
    {
        return $this->resource->getConnection();
    }

    /**
     * Resolve deployment-specific table prefixes for the module tables.
     *
     * @param string $name
     */
    private function table(string $name): string
    {
        return $this->resource->getTableName('kramkit_safety_' . $name);
    }

    /**
     * Fetch one extra profile to decide whether another page exists.
     *
     * @param int $page
     */
    public function listing(int $page): array
    {
        $query = $this->db()->select()->from(['p' => $this->table('profile')])
            ->joinInner(
                ['r' => $this->table('revision')],
                'p.profile_id = r.profile_id AND p.revision = r.revision',
                ['action', 'created_at']
            )->order('r.created_at DESC')->order('p.profile_id DESC')->limit(31, 30 * ($page - 1));
        return $this->db()->fetchAll($query);
    }

    /**
     * List recent decisions without loading the full evidence for each revision.
     *
     * @param int $id
     */
    public function history(int $id): array
    {
        $query = $this->db()->select()->from($this->table('revision'), ['revision', 'action', 'actor_id', 'created_at'])
            ->where('profile_id = ?', $id)->order('revision DESC')->limit(50);
        return $this->db()->fetchAll($query);
    }

    /**
     * Optionally lock the profile head until the current transaction completes.
     *
     * @param int $id
     * @param bool $lock
     */
    public function profile(int $id, bool $lock = false): array
    {
        $query = $this->db()->select()->from($this->table('profile'))->where('profile_id = ?', $id);
        if ($lock) {
            $query->forUpdate();
        }
        $row = $this->db()->fetchRow($query);
        if (!$row) {
            throw new LocalizedException(__('This safety profile no longer exists.'));
        }
        return $row;
    }

    /**
     * Load one exact saved snapshot for review or publication.
     *
     * @param int $id
     * @param int $revision
     */
    public function revision(int $id, int $revision): array
    {
        $query = $this->db()->select()->from($this->table('revision'))
            ->where('profile_id = ?', $id)->where('revision = ?', $revision);
        $row = $this->db()->fetchRow($query);
        if (!$row) {
            throw new LocalizedException(__('This profile revision does not exist.'));
        }
        $row['snapshot'] = $this->json->unserialize($row['snapshot']);
        return $row;
    }

    /**
     * Read current assignments for one store view, keyed by product ID.
     *
     * @param int $storeId
     * @param array $ids
     */
    public function offers(int $storeId, array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $query = $this->db()->select()->from($this->table('offer'))
            ->where('store_id = ?', $storeId)->where('product_id IN (?)', $ids);
        $offers = [];
        foreach ($this->db()->fetchAll($query) as $row) {
            $row['content'] = $this->json->unserialize($row['content']);
            $offers[(int)$row['product_id']] = $row;
        }
        return $offers;
    }

    /**
     * Create a profile header in the same transaction as its first revision.
     *
     * @param int $storeId
     * @param string $label
     */
    public function create(int $storeId, string $label): int
    {
        $this->db()->insert($this->table('profile'), ['store_id' => $storeId, 'label' => $label]);
        return (int)$this->db()->lastInsertId($this->table('profile'));
    }

    /**
     * Append a decision and advance the live pointer only for publication or removal.
     *
     * @param int $id
     * @param int $revision
     * @param string $action
     * @param int $actorId
     * @param array $snapshot
     */
    public function record(int $id, int $revision, string $action, int $actorId, array $snapshot): void
    {
        $this->db()->insert($this->table('revision'), [
            'profile_id' => $id,
            'revision' => $revision,
            'action' => $action,
            'actor_id' => $actorId,
            'snapshot' => $this->json->serialize($snapshot),
        ]);
        $this->library->indexProfile($id, $revision, $snapshot['fields']);
        $head = ['label' => $snapshot['fields']['label'], 'revision' => $revision];
        if ($action !== 'draft') {
            $head['live_revision'] = $action === 'publish' ? $revision : null;
        }
        $this->db()->update($this->table('profile'), $head, ['profile_id = ?' => $id]);
    }

    /**
     * Replace one profile atomically and let the store and product key reject concurrent claims.
     *
     * @param int $id
     * @param int $storeId
     * @param int $revision
     * @param array $offers
     */
    public function replace(int $id, int $storeId, int $revision, array $offers): array
    {
        $table = $this->table('offer');
        $old = $this->db()->fetchCol($this->db()->select()->from($table, 'product_id')->where('profile_id = ?', $id));
        $this->db()->delete($table, ['profile_id = ?' => $id]);
        $rows = [];
        foreach ($offers as $productId => $content) {
            $rows[] = [
                'store_id' => $storeId,
                'product_id' => $productId,
                'profile_id' => $id,
                'revision' => $revision,
                'content' => $this->json->serialize($content),
            ];
        }
        foreach (array_chunk($rows, 25) as $chunk) {
            $this->db()->insertMultiple($table, $chunk);
        }
        $changed = array_unique(array_merge($old, array_keys($offers)));
        if (!$changed) {
            return [];
        }
        $parents = $this->db()->fetchCol($this->db()->select()->from(
            $this->resource->getTableName('catalog_product_relation'),
            'parent_id'
        )->where('child_id IN (?)', $changed));
        return array_unique(array_merge($changed, $parents));
    }

    /** Load only the publication pins needed to recheck a page of seller mappings. */
    public function publicationPins(int $storeId, array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $db = $this->db();
        return $db->fetchPairs($db->select()->from($this->table('profile'), ['profile_id', 'live_revision'])
            ->where('store_id = ?', $storeId)->where('profile_id IN (?)', $ids));
    }
}

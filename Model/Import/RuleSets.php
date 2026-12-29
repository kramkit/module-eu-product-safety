<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model\Import;

use KramKit\EuProductSafety\Model\Scope;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\DuplicateException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\Serializer\Json;

class RuleSets
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Jobs $jobs,
        private readonly Scope $scope,
        private readonly Json $json
    ) {
    }

    private function table(string $suffix): string
    {
        return $this->resource->getTableName('kramkit_safety_import_rule_' . $suffix);
    }

    public function get(int $id, bool $lock = false): array
    {
        $db = $this->jobs->db();
        $query = $db->select()->from($this->table('set'))->where('set_id = ?', $id);
        if ($lock) {
            $query->forUpdate();
        }
        return $db->fetchRow($query) ?: throw new LocalizedException(__('This assignment rule set does not exist.'));
    }

    public function listSets(int $storeId, int $offset, int $limit): array
    {
        $db = $this->jobs->db();
        $query = $db->select()->from($this->table('set'))->order('set_id DESC')->limit($limit, $offset);
        if ($storeId) {
            $query->where('store_id = ?', $storeId);
        }
        return $db->fetchAll($query);
    }

    public function history(int $id, int $offset, int $limit): array
    {
        $db = $this->jobs->db();
        $query = $db->select()->from(
            $this->table('revision'),
            ['revision', 'author_id', 'comment', 'created_at', 'source_job_id', 'restored_from']
        )->where('set_id = ?', $id)->order('revision DESC')->limit($limit, $offset);
        return $db->fetchAll($query);
    }

    public function revision(int $id, int $revision): array
    {
        $db = $this->jobs->db();
        $query = $db->select()->from($this->table('revision'))->where('set_id = ?', $id)
            ->where('revision = ?', $revision);
        $record = $db->fetchRow($query);
        if (!$record) {
            throw new LocalizedException(__('This assignment rule set revision does not exist.'));
        }
        $record['definition'] = $this->json->unserialize($record['definition']);
        return $record;
    }

    public function reviewedJob(int $jobId, bool $lock = false): array
    {
        $job = $this->jobs->job($jobId, $lock);
        if (!RuleDefinition::canSave($job)) {
            throw new LocalizedException(__('Complete a clean import preview before saving assignment rules.'));
        }
        return $job;
    }

    /** Save the definition directly from a reviewed job. Posted rule definitions and store IDs are never accepted. */
    public function save(int $actor, int $jobId, int $id, int $expected, string $name, string $comment): array
    {
        $comment = $this->text($comment, 500);
        $name = $id ? '' : $this->text($name, 120);
        $this->requireActor($actor);
        $db = $this->jobs->db();
        $db->beginTransaction();
        try {
            $job = $this->reviewedJob($jobId, true);
            $storeId = (int)$job['store_id'];
            $definition = RuleDefinition::fromJob($job);
            $this->validateStore($storeId, $definition);
            if ($id) {
                $set = $this->get($id, true);
                if ((int)$set['store_id'] !== $storeId) {
                    throw new LocalizedException(__('The import and the rule set must belong to the same store view.'));
                }
                $revision = $this->nextRevision($set, $expected);
            } else {
                try {
                    $db->insert($this->table('set'), [
                        'store_id' => $storeId,
                        'name' => $name,
                        'owner_id' => $actor,
                        'head_revision' => 1,
                    ]);
                } catch (DuplicateException) {
                    throw new LocalizedException(__('This store view already has a rule set with that name.'));
                }
                $id = (int)$db->lastInsertId($this->table('set'));
                $revision = 1;
            }
            $this->append($id, $revision, $actor, $comment, $definition, $jobId, null);
            $db->commit();
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
        return ['rule_set' => $id, 'revision' => $revision];
    }

    public function restore(int $actor, int $id, int $source, int $expected, string $comment): int
    {
        $comment = $this->text($comment, 500);
        $this->requireActor($actor);
        $db = $this->jobs->db();
        $db->beginTransaction();
        try {
            $set = $this->get($id, true);
            $revision = $this->nextRevision($set, $expected);
            if ($source >= $expected) {
                throw new LocalizedException(__('Choose an earlier revision to restore.'));
            }
            $record = $this->revision($id, $source);
            $this->validateStore((int)$set['store_id'], $record['definition']);
            $this->append($id, $revision, $actor, $comment, $record['definition'], null, $source);
            $db->commit();
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
        return $revision;
    }

    private function append(
        int $id,
        int $revision,
        int $actor,
        string $comment,
        array $definition,
        ?int $jobId,
        ?int $restoredFrom
    ): void {
        $db = $this->jobs->db();
        $db->insert($this->table('revision'), [
            'set_id' => $id,
            'revision' => $revision,
            'author_id' => $actor,
            'comment' => $comment,
            'definition' => $this->json->serialize($definition),
            'source_job_id' => $jobId,
            'restored_from' => $restoredFrom,
        ]);
        if ($revision > 1) {
            $db->update($this->table('set'), ['head_revision' => $revision], ['set_id = ?' => $id]);
        }
    }

    private function nextRevision(array $set, int $expected): int
    {
        if ((int)$set['head_revision'] !== $expected) {
            throw new LocalizedException(__('Another revision was saved. Review the current revision and try again.'));
        }
        return $expected + 1;
    }

    private function validateStore(int $id, array $definition): void
    {
        $store = $this->scope->store($id);
        if (!$store->getIsActive() || $store->getCode() !== $definition['store_code']
            || $this->scope->locale($id) !== $definition['locale']
        ) {
            throw new LocalizedException(__('The store view changed. Create a new preview for its current scope.'));
        }
    }

    private function requireActor(int $actor): void
    {
        if (!$this->jobs->activeActor($actor)) {
            throw new LocalizedException(__('Use an active administrator with view, import and draft editing permissions.'));
        }
    }

    private function text(string $value, int $limit): string
    {
        $value = trim($value);
        if ($value === '' || mb_strlen($value, 'UTF-8') > $limit
            || preg_match('/[\p{Cc}\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $value) !== 0
        ) {
            throw new LocalizedException(__('Enter the required name or revision comment in %1 characters or fewer.', $limit));
        }
        return $value;
    }

    /** Compare available job results, including changes in the catalog since the earlier preview. */
    public function impact(int $storeId, int $before, int $after): ?array
    {
        if (!$before || !$after) {
            return null;
        }
        try {
            $first = $this->reviewedJob($before);
            $last = $this->reviewedJob($after);
        } catch (LocalizedException $error) {
            return null;
        }
        if ((int)$first['store_id'] !== $storeId || (int)$last['store_id'] !== $storeId) {
            return null;
        }
        $left = $this->jobs->assignmentKeys($first);
        $right = $this->jobs->assignmentKeys($last);
        if (!$left || !$right) {
            return null;
        }
        return ['before' => $before, 'after' => $after] + RuleDefinition::outcomes($left, $right);
    }
}

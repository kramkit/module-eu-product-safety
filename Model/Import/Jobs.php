<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model\Import;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Authorization\PolicyInterface;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Adapter\DuplicateException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\Serializer\Json;

class Jobs
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly PolicyInterface $policy,
        private readonly Json $json
    ) {
    }

    public function db(): AdapterInterface
    {
        return $this->resource->getConnection();
    }

    private function table(string $suffix): string
    {
        return $this->resource->getTableName('kramkit_safety_import_' . $suffix);
    }

    public function activeActor(int $id): bool
    {
        $query = $this->db()->select()->from(['u' => $this->resource->getTableName('admin_user')], [])
            ->joinInner(
                ['r' => $this->resource->getTableName('authorization_role')],
                'r.user_id = u.user_id',
                ['parent_id']
            )->where('u.user_id = ?', $id)->where('u.is_active = 1')
            ->where('r.role_type = ?', 'U')->where('r.user_type = ?', 2);
        $role = (int)$this->db()->fetchOne($query);
        return $id > 0 && $role > 0
            && $this->policy->isAllowed($role, 'KramKit_EuProductSafety::view')
            && $this->policy->isAllowed($role, 'KramKit_EuProductSafety::import')
            && $this->policy->isAllowed($role, 'KramKit_EuProductSafety::edit');
    }

    public function create(string $fingerprint, int $storeId, int $actorId, array $settings, array $rows): int
    {
        $db = $this->db();
        $db->beginTransaction();
        try {
            $db->insert($this->table('job'), [
                'fingerprint' => $fingerprint,
                'store_id' => $storeId,
                'actor_id' => $actorId,
                'row_count' => count($rows),
                'settings' => $this->json->serialize($settings),
            ]);
            $jobId = (int)$db->lastInsertId($this->table('job'));
            foreach (array_chunk($rows, 100) as $chunk) {
                $db->insertMultiple(
                    $this->table('row'),
                    array_map(static fn (array $row): array => ['job_id' => $jobId] + $row, $chunk)
                );
            }
            $db->commit();
            return $jobId;
        } catch (DuplicateException $error) {
            $db->rollBack();
            $query = $db->select()->from($this->table('job'), ['job_id'])->where('fingerprint = ?', $fingerprint);
            return (int)$db->fetchOne($query) ?: throw $error;
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }

    public function job(int $id, bool $lock = false): array
    {
        $query = $this->db()->select()->from($this->table('job'))->where('job_id = ?', $id);
        if ($lock) {
            $query->forUpdate();
        }
        $job = $this->db()->fetchRow($query);
        if (!$job) {
            throw new LocalizedException(__('This safety import job does not exist.'));
        }
        $job['settings'] = $this->json->unserialize($job['settings']);
        return $job;
    }

    public function recent(): array
    {
        $query = $this->db()->select()->from(
            $this->table('job'),
            ['job_id', 'status', 'store_id', 'actor_id', 'created_at', 'row_count']
        )->order('job_id DESC')->limit(30);
        return $this->db()->fetchAll($query);
    }

    public function updateJob(int $id, array $values): void
    {
        $this->db()->update($this->table('job'), $values, ['job_id = ?' => $id]);
    }

    public function resetPreview(int $id): void
    {
        $this->db()->update($this->table('row'), ['issue' => null], [
            'job_id = ?' => $id,
            'issue NOT IN (?)' => ['invalid_csv_record', 'invalid_sku_or_identifier', 'duplicate_sku'],
        ]);
        $this->db()->update($this->table('row'), [
            'rule_position' => null, 'signature' => null, 'match_trace' => null, 'preserved_profile_id' => null,
        ], ['job_id = ?' => $id]);
    }

    public function rows(int $id, int $after, int $limit, bool $issuesOnly = false): array
    {
        $query = $this->rowQuery($id, $limit)->where('`row_number` > ?', $after);
        if ($issuesOnly) {
            $query->where('issue IS NOT NULL');
        }
        return $this->db()->fetchAll($query);
    }

    public function issuePage(int $id, int $offset, int $limit): array
    {
        $query = $this->rowQuery($id, $limit)->where('issue IS NOT NULL')->limit($limit, $offset);
        return $this->db()->fetchAll($query);
    }

    public function duplicates(int $id, array $keys): array
    {
        if (!$keys) {
            return [];
        }
        $query = $this->db()->select()->from($this->table('row'), ['sku_key'])
            ->where('job_id = ?', $id)->where('sku_key IN (?)', $keys)
            ->group('sku_key')->having('COUNT(*) > 1');
        return array_fill_keys($this->db()->fetchCol($query), true);
    }

    public function setPreview(int $id, array $rows): void
    {
        if (!$rows) {
            return;
        }
        $this->db()->insertOnDuplicate(
            $this->table('row'),
            array_map(static fn (array $row): array => ['job_id' => $id] + $row, $rows),
            ['issue', 'rule_position', 'signature', 'match_trace', 'preserved_profile_id']
        );
    }

    public function pending(int $id, int $limit): array
    {
        $query = $this->rowQuery($id, 1)->where('profile_id IS NULL')->where('preserved_profile_id IS NULL');
        $first = $this->db()->fetchRow($query);
        if (!$first) {
            return [];
        }
        return $this->db()->fetchAll(
            $this->rowQuery($id, $limit)->where('profile_id IS NULL')->where('preserved_profile_id IS NULL')->where('rule_position = ?', $first['rule_position'])
        );
    }

    public function recordDraft(int $id, array $rows, int $profileId): void
    {
        $this->db()->update($this->table('row'), ['profile_id' => $profileId], [
            'job_id = ?' => $id,
            '`row_number` IN (?)' => array_column($rows, 'row_number'),
        ]);
    }

    public function totals(int $id): array
    {
        $query = $this->db()->select()->from($this->table('row'), [
            'issues' => 'COUNT(issue)',
            'preserved' => 'COUNT(preserved_profile_id)',
            'staged_rows' => 'COUNT(profile_id)',
            'drafts' => 'COUNT(DISTINCT profile_id)',
        ])->where('job_id = ?', $id);
        return array_map('intval', $this->db()->fetchRow($query));
    }

    public function writeIssues(int $id, mixed $stream): void
    {
        fputcsv($stream, ['record', 'sku', 'issue'], ',', '"', '');
        $cursor = 0;
        do {
            $rows = $this->rows($id, $cursor, 250, true);
            foreach ($rows as $row) {
                $cursor = (int)$row['row_number'];
                fputcsv($stream, [$cursor, Csv::spreadsheetCell($row['sku']), $row['issue']], ',', '"', '');
            }
        } while (count($rows) === 250);
    }

    private function rowQuery(int $id, int $limit): \Magento\Framework\DB\Select
    {
        return $this->db()->select()->from($this->table('row'))->where('job_id = ?', $id)
            ->order('row_number ASC')->limit($limit);
    }

    /** Return one bounded page of the requested decision type. */
    public function decisionPage(int $id, string $filter, int $offset, int $limit): array
    {
        $query = $this->rowQuery($id, $limit)->limit($limit, $offset);
        $predicate = match ($filter) {
            'overlaps' => 'JSON_LENGTH(match_trace) > 1',
            'preserved' => 'preserved_profile_id IS NOT NULL',
            'assigned' => 'rule_position IS NOT NULL AND issue IS NULL',
            'issues' => 'issue IS NOT NULL',
            default => null,
        };
        if ($predicate) {
            $query->where($predicate);
        }
        return $this->db()->fetchAll($query);
    }

    /** Aggregate only on a report view, away from the scan loop. */
    public function overlapCount(int $id): int
    {
        $query = $this->db()->select()->from($this->table('row'), ['COUNT(*)'])
            ->where('job_id = ?', $id)->where('JSON_LENGTH(match_trace) > 1');
        return (int)$this->db()->fetchOne($query);
    }

    /** Read only outcome fields. Compare the saved template pin, never the generated draft ID. */
    public function assignmentKeys(array $job): array
    {
        $keys = [];
        $rules = $job['settings']['rules'];
        $db = $this->db();
        $columns = ['row_number', 'sku', 'identifier', 'rule_position', 'preserved_profile_id', 'signature', 'issue'];
        $after = 0;
        do {
            $page = $db->fetchAll($db->select()->from($this->table('row'), $columns)
                ->where('job_id = ?', (int)$job['job_id'])->where('`row_number` > ?', $after)
                ->order('row_number ASC')->limit(1000));
            foreach ($page as $row) {
                $after = (int)$row['row_number'];
                $rule = $rules[$row['rule_position']] ?? null;
                if ($row['issue'] !== null || $row['signature'] === null || (!$rule && !$row['preserved_profile_id'])) {
                    return [];
                }
                $keys[$row['sku']] = $row['preserved_profile_id']
                    ? 'kept:' . $row['signature']
                    : $rule['profile_id'] . ':' . $rule['revision'] . ':' . $row['identifier'];
            }
        } while (count($page) === 1000);
        return count($keys) === (int)$job['row_count'] ? $keys : [];
    }
}

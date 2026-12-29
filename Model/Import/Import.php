<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model\Import;

use KramKit\EuProductSafety\Model\Records;
use KramKit\EuProductSafety\Model\Scope;
use KramKit\EuProductSafety\Model\Workflow;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Store\Api\Data\StoreInterface;

class Import
{
    private const PAGE_SIZE = 500;
    private const DRAFT_LIMIT = 250;

    public function __construct(
        private readonly Csv $csv,
        private readonly Jobs $jobs,
        private readonly Rules $rules,
        private readonly CatalogFacts $facts,
        private readonly Batch $batch,
        private readonly Scope $scope,
        private readonly Records $records,
        private readonly Workflow $workflow,
        private readonly Json $json,
        private readonly CatalogInput $catalogInput,
        private readonly RuleSets $ruleSets
    ) {
    }

    public function create(
        int $actor,
        int $storeId,
        string $path,
        string $skuColumn,
        string $identifierColumn,
        int $templateId,
        string $ruleText,
        bool $preserve = false,
        string $catalogAttribute = '',
        string $skuPrefix = ''
    ): int {
        $this->requireActor($actor);
        $store = $this->activeStore($storeId);
        $rules = $this->rules->parse(trim($ruleText), $templateId, (string)$store->getCode());
        return $this->createJob($actor, $store, $path, [
            'columns' => ['sku' => $skuColumn, 'identifier' => $identifierColumn],
            'rules' => $rules,
            'store_code' => $store->getCode(),
            'locale' => $this->scope->locale($storeId),
            'catalog_attribute' => $catalogAttribute,
            'sku_prefix' => $skuPrefix,
            'preserve' => $preserve,
        ]);
    }

    public function launchRuleSet(int $actor, int $setId, int $revision, string $path): int
    {
        $this->requireActor($actor);
        $set = $this->ruleSets->get($setId);
        $saved = $this->ruleSets->revision($setId, $revision);
        $settings = $saved['definition'];
        $store = $this->activeStore((int)$set['store_id']);
        if ($store->getCode() !== $settings['store_code']
            || $this->scope->locale((int)$set['store_id']) !== $settings['locale']
        ) {
            throw new LocalizedException(__('The store view changed. Create a new preview for its current scope.'));
        }
        if ($settings['catalog_attribute'] === '' && $path === '') {
            throw new LocalizedException(__('Choose a CSV file within the server upload limits.'));
        }
        return $this->createJob($actor, $store, $path, $settings, [
            'set_id' => $setId,
            'revision' => $revision,
            'name' => $set['name'],
        ]);
    }

    private function activeStore(int $id): StoreInterface
    {
        $store = $this->scope->store($id);
        if (!$store->getIsActive()) {
            throw new LocalizedException(__('Choose an active storefront store view.'));
        }
        return $store;
    }

    private function createJob(
        int $actor,
        StoreInterface $store,
        string $path,
        array $definition,
        array $ruleSet = []
    ): int {
        $storeId = (int)$store->getId();
        $rules = $definition['rules'];
        $locale = $definition['locale'];
        $this->facts->attributeModes($rules);
        $revisions = [];
        foreach (array_unique(array_column($rules, 'profile_id')) as $profileId) {
            $profile = $this->records->profile($profileId);
            if ((int)$profile['store_id'] !== $storeId) {
                throw new LocalizedException(__('Template profile #%1 belongs to a different store view.', $profileId));
            }
            $revision = (int)$profile['revision'];
            $snapshot = $this->records->revision($profileId, $revision)['snapshot'];
            if ($snapshot['locale'] !== $locale) {
                throw new LocalizedException(__('Resave template profile #%1 using the current store locale.', $profileId));
            }
            $revisions[$profileId] = $revision;
        }
        foreach ($rules as &$rule) {
            $rule['revision'] = $revisions[$rule['profile_id']];
        }
        unset($rule);
        $catalogAttribute = $definition['catalog_attribute'];
        $skuPrefix = $definition['sku_prefix'];
        $skuColumn = $definition['columns']['sku'];
        $identifierColumn = $definition['columns']['identifier'];
        if ($catalogAttribute !== '') {
            if ($path !== '') {
                throw new LocalizedException(__('Choose one product source.'));
            }
            $skuColumn = 'sku';
            $identifierColumn = $catalogAttribute;
            $csv = $this->catalogInput->capture($storeId, $catalogAttribute, $skuPrefix);
        } else {
            $csv = $this->csv->read($path, $skuColumn, $identifierColumn);
        }
        $settings = [
            'columns' => ['sku' => $skuColumn, 'identifier' => $identifierColumn],
            'rules' => $rules,
            'store_code' => $store->getCode(),
            'locale' => $locale,
        ];
        if ($catalogAttribute !== '') {
            $settings['catalog_attribute'] = $catalogAttribute;
            $settings['sku_prefix'] = $skuPrefix;
        }
        if ($definition['preserve']) {
            $settings['preserve'] = true;
        }
        // Ordinary imports retain their existing deduplication key. A named launch always starts a new preview.
        $identity = [1, $storeId, $settings, $csv['digest']];
        if ($ruleSet) {
            $identity[] = [$ruleSet['set_id'], $ruleSet['revision'], bin2hex(random_bytes(16))];
            $settings['rule_set'] = $ruleSet;
        }
        $fingerprint = hash('sha256', $this->json->serialize($identity));
        // Same input can resume an existing 1.1 job. Only new jobs pin the full condition trace.
        $settings['trace'] = true;
        // The whole input is bounded and already in memory. Detect duplicates across page boundaries once.
        $settings['duplicates_checked'] = true;
        $this->csv->markDuplicates($csv['rows']);
        return $this->jobs->create($fingerprint, $storeId, $actor, $settings, $csv['rows']);
    }

    public function process(int $id, int $actor, bool $stage): array
    {
        $this->requireActor($actor);
        $db = $this->jobs->db();
        $db->beginTransaction();
        try {
            $job = $this->jobs->job($id, true);
            $status = $job['status'];
            if (in_array($status, ['preview', 'ready', 'verifying', 'staging'], true)) {
                $this->step($job, $actor, $stage);
            }
            $db->commit();
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
        $current = $this->jobs->job($id);
        if (isset($current['settings']['preview_counts'])
            && in_array($current['status'], ['preview', 'ready', 'unchanged', 'verifying'], true)
        ) {
            return $current + $current['settings']['preview_counts'] + ['drafts' => 0, 'staged_rows' => 0];
        }
        return $current + $this->jobs->totals($id);
    }

    public function retry(int $id, int $actor): array
    {
        $this->requireActor($actor);
        $db = $this->jobs->db();
        $db->beginTransaction();
        try {
            $job = $this->jobs->job($id, true);
            if ($job['status'] !== 'blocked' || $this->jobs->totals($id)['staged_rows']) {
                throw new LocalizedException(__('You can restart only a blocked preview with no staged drafts.'));
            }
            $settings = $job['settings'];
            unset($settings['verification_cursor'], $settings['preview_counts']);
            $this->jobs->resetPreview($id);
            $this->jobs->updateJob($id, [
                'preview_cursor' => 0,
                'settings' => $this->json->serialize($settings),
                'status' => 'preview',
            ]);
            $db->commit();
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
        return $this->jobs->job($id) + $this->jobs->totals($id);
    }

    private function step(array $job, int $actor, bool $stage): void
    {
        $id = (int)$job['job_id'];
        $status = $job['status'];
        if ($stage && $status === 'preview') {
            throw new LocalizedException(__('Complete the preview before staging drafts.'));
        }
        if (!$stage && $status !== 'preview') {
            return;
        }
        $store = $this->scope->store((int)$job['store_id']);
        $settings = $job['settings'];
        if (!$store->getIsActive() || $store->getCode() !== $settings['store_code']
            || $this->scope->locale((int)$store->getId()) !== $settings['locale']
        ) {
            throw new LocalizedException(__('The store view changed. Create a new import for the current scope.'));
        }
        if (!$stage) {
            $this->preview($job, $store);
        } elseif ($status === 'staging') {
            $this->stage($job, $store, $actor);
        } else {
            $this->verify($job, $store);
        }
    }

    private function preview(array $job, StoreInterface $store): void
    {
        $id = (int)$job['job_id'];
        $cursor = (int)$job['preview_cursor'];
        $rows = $this->jobs->rows($id, $cursor, self::PAGE_SIZE);
        $settings = $job['settings'];
        $duplicates = empty($settings['duplicates_checked'])
            ? $this->jobs->duplicates($id, array_column($rows, 'sku_key')) : [];
        foreach ($rows as &$row) {
            if (isset($duplicates[$row['sku_key']])) {
                $row['issue'] = 'duplicate_sku';
            }
            $cursor = (int)$row['row_number'];
        }
        unset($row);
        $rows = $this->batch->check($store, $job['settings']['rules'], $rows, $job['settings']);
        $this->jobs->setPreview($id, $rows);
        $changes = ['preview_cursor' => $cursor];
        // Commit preview counters with their cursor instead of recounting the entire job after every page.
        if (!empty($settings['duplicates_checked'])) {
            $totals = $settings['preview_counts'] ?? ['issues' => 0, 'preserved' => 0];
            foreach ($rows as $item) {
                $totals['issues'] += (int)($item['issue'] !== null);
                $totals['preserved'] += (int)($item['preserved_profile_id'] !== null);
            }
            $settings['preview_counts'] = $totals;
            $changes['settings'] = $this->json->serialize($settings);
        }
        if ($cursor >= (int)$job['row_count'] + 1) {
            $totals ??= $this->jobs->totals($id);
            $changes['status'] = match (true) {
                $totals['issues'] > 0 => 'blocked',
                $totals['preserved'] === (int)$job['row_count'] => 'unchanged',
                default => 'ready',
            };
        }
        $this->jobs->updateJob($id, $changes);
    }

    private function stage(array $job, StoreInterface $store, int $actor): void
    {
        $id = (int)$job['job_id'];
        $rules = $job['settings']['rules'];
        $rows = $this->jobs->pending($id, self::DRAFT_LIMIT);
        if (!$rows) {
            throw new LocalizedException(__('The saved import is incomplete. Review its job and preview rows.'));
        }
        if ($this->blockChangedRows($id, $store, $job['settings'], $rows)) {
            return;
        }
        $position = (int)$rows[0]['rule_position'];
        $rule = $rules[$position];
        $snapshot = $this->records->revision($rule['profile_id'], $rule['revision'])['snapshot'];
        $fields = $snapshot['fields'];
        $fields['label'] = (string)__(
            'Import #%1, rule %2, from profile #%3 revision %4',
            $id,
            $position + 1,
            $rule['profile_id'],
            $rule['revision']
        );
        $fields['items'] = implode("\n", array_map(
            static fn (array $row): string => Csv::pair($row['sku'], $row['identifier']),
            $rows
        ));
        $profileId = $this->workflow->apply('draft', 0, 0, $actor, (int)$store->getId(), $fields);
        $this->jobs->recordDraft($id, $rows, $profileId);
        $remaining = $this->jobs->pending($id, 1);
        $this->jobs->updateJob($id, ['status' => $remaining ? 'staging' : 'complete']);
    }

    private function verify(array $job, StoreInterface $store): void
    {
        $id = (int)$job['job_id'];
        $settings = $job['settings'];
        $cursor = (int)($settings['verification_cursor'] ?? 0);
        $rows = $this->jobs->rows($id, $cursor, self::PAGE_SIZE);
        if (!$rows) {
            throw new LocalizedException(__('The saved import is incomplete. Review its job and preview rows.'));
        }
        if ($this->blockChangedRows($id, $store, $settings, $rows)) {
            return;
        }
        $cursor = (int)end($rows)['row_number'];
        $settings['verification_cursor'] = $cursor;
        $this->jobs->updateJob($id, [
            'settings' => $this->json->serialize($settings),
            'status' => $cursor >= (int)$job['row_count'] + 1 ? 'staging' : 'verifying',
        ]);
    }

    private function blockChangedRows(int $id, StoreInterface $store, array $settings, array $rows): bool
    {
        $checked = $this->batch->check($store, $settings['rules'], $rows, $settings);
        $changed = [];
        foreach ($checked as $index => $row) {
            if ($row['issue'] !== null || $row['signature'] !== $rows[$index]['signature']) {
                $row['issue'] ??= 'catalog_or_rule_changed';
                $changed[] = $row;
            }
        }
        if ($changed) {
            $this->jobs->setPreview($id, $changed);
            $this->jobs->updateJob($id, ['status' => 'blocked']);
        }
        return (bool)$changed;
    }

    private function requireActor(int $actor): void
    {
        if (!$this->jobs->activeActor($actor)) {
            throw new LocalizedException(__('Use an active administrator with view, import and draft editing permissions.'));
        }
    }
}

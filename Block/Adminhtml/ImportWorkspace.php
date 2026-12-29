<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Block\Adminhtml;

use KramKit\EuProductSafety\Model\Import\Choices;
use KramKit\EuProductSafety\Model\Import\Jobs;
use KramKit\EuProductSafety\Model\Import\RuleDefinition;
use KramKit\EuProductSafety\Model\Import\RuleSets;
use KramKit\EuProductSafety\Model\Scope;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\Exception\LocalizedException;

class ImportWorkspace extends Template
{
    private const PAGE_SIZE = 50;

    public function __construct(
        Context $context,
        private readonly Jobs $jobs,
        private readonly Scope $scope,
        private readonly Choices $choices,
        private readonly RuleSets $ruleSets,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function canEdit(): bool
    {
        return $this->_authorization->isAllowed('KramKit_EuProductSafety::edit');
    }

    public function dataForPage(): array
    {
        $stores = [];
        foreach ($this->scope->stores() as $store) {
            $stores[(int)$store->getId()] = [
                'code' => $store->getCode(),
                'label' => $store->getName() . ' (' . $store->getCode() . ')',
                'active' => $store->getIsActive(),
            ];
        }
        if ($this->getRequest()->getParam('rule_sets') !== null || $this->getRequest()->getParam('rule_set') !== null) {
            try {
                return $this->ruleSetData($stores);
            } catch (LocalizedException $error) {
                return ['error' => $error->getMessage()];
            }
        }
        $id = $this->getRequest()->getParam('id');
        if ($id === null) {
            $data = ['stores' => $stores, 'recent' => $this->jobs->recent()];
            if ($this->canEdit()) {
                $data += $this->choices->options();
                try {
                    $setId = $this->reference('copy_set');
                    $copy = $this->reference('copy');
                    if ($setId) {
                        $set = $this->ruleSets->get($setId);
                        $revision = $this->ruleSets->revision($setId, $this->reference('copy_revision'));
                        $data['copy'] = [
                            'store_id' => $set['store_id'],
                            'settings' => $revision['definition'],
                            'set_name' => $set['name'],
                            'set_revision' => $revision['revision'],
                        ];
                    } elseif ($copy) {
                        $data['copy'] = $this->jobs->job($copy);
                    }
                } catch (LocalizedException $error) {
                    return ['error' => $error->getMessage()];
                }
            }
            return $data;
        }
        if (!is_scalar($id) || !preg_match('/^[1-9][0-9]{0,9}$/D', (string)$id)) {
            return ['error' => __('Enter a valid import job ID.')];
        }
        try {
            $job = $this->jobs->job((int)$id) + $this->jobs->totals((int)$id);
            $rawPage = $this->getRequest()->getParam('p', 1);
            $page = is_scalar($rawPage) ? max(1, min((int)$rawPage, 200)) : 1;
            $filter = $this->getRequest()->getParam('show', $this->getRequest()->getParam('issues') === '1'
                ? 'issues' : 'all');
            $filter = in_array($filter, ['all', 'issues', 'preserved', 'assigned', 'overlaps'], true) ? $filter : 'all';
            $rows = $this->jobs->decisionPage((int)$id, $filter, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE + 1);
            return [
                'stores' => $stores,
                'job' => $job,
                'rows' => array_slice($rows, 0, self::PAGE_SIZE),
                'next' => count($rows) > self::PAGE_SIZE,
                'page' => $page,
                'show' => $filter,
                'can_save_rules' => $this->canEdit() && RuleDefinition::canSave($job),
                'overlaps' => $this->jobs->overlapCount((int)$id),
            ];
        } catch (LocalizedException $error) {
            return ['error' => $error->getMessage()];
        }
    }

    private function ruleSetData(array $stores): array
    {
        $setId = $this->reference('rule_set');
        $candidateId = $this->canEdit() ? $this->reference('candidate') : 0;
        $candidate = $candidateId ? $this->ruleSets->reviewedJob($candidateId) : null;
        $page = max(1, min(100000, $this->reference('p')));
        $offset = ($page - 1) * self::PAGE_SIZE;
        $data = [
            'stores' => $stores, 'page' => $page, 'library' => true, 'candidate' => $candidate,
        ];
        if (!$setId) {
            $items = $this->ruleSets->listSets((int)($candidate['store_id'] ?? 0), $offset, self::PAGE_SIZE + 1);
            return $data + [
                'items' => array_slice($items, 0, self::PAGE_SIZE),
                'next' => count($items) > self::PAGE_SIZE,
            ];
        }
        $set = $this->ruleSets->get($setId);
        if ($candidate && (int)$candidate['store_id'] !== (int)$set['store_id']) {
            throw new LocalizedException(__('The import and the rule set must belong to the same store view.'));
        }
        $head = (int)$set['head_revision'];
        $revision = $candidate ? $head : ($this->reference('revision') ?: $head);
        $selected = $this->ruleSets->revision($setId, $revision);
        $history = $this->ruleSets->history($setId, $offset, self::PAGE_SIZE + 1);
        $comparison = $candidate ? 0 : ($this->reference('against') ?: $revision - 1);
        $other = $comparison ? $this->ruleSets->revision($setId, $comparison) : null;
        $changes = match (true) {
            $candidate !== null => RuleDefinition::changes(
                $selected['definition'],
                RuleDefinition::fromJob($candidate)
            ),
            $other !== null => RuleDefinition::changes($other['definition'], $selected['definition']),
            default => [],
        };
        return $data + [
            'impact' => $this->ruleSets->impact(
                (int)$set['store_id'],
                (int)($candidate ? $selected['source_job_id'] : ($other['source_job_id'] ?? 0)),
                (int)($candidate['job_id'] ?? $selected['source_job_id'])
            ),
            'set' => $set, 'selected' => $selected, 'against' => $comparison, 'changes' => $changes,
            'history' => array_slice($history, 0, self::PAGE_SIZE), 'next' => count($history) > self::PAGE_SIZE,
        ];
    }

    private function reference(string $param): int
    {
        $value = $this->getRequest()->getParam($param);
        if ($value === null) {
            return 0;
        }
        if (!is_scalar($value) || !preg_match('/^[1-9][0-9]{0,9}$/D', (string)$value) || (int)$value > 4294967295) {
            throw new LocalizedException(__('Enter a valid reference ID.'));
        }
        return (int)$value;
    }

    public function changeLabel(string|int $field): \Magento\Framework\Phrase
    {
        return match ($field) {
            'store_code' => __('Store view code'),
            'locale' => __('Locale'),
            'catalog_attribute' => __('Catalog public ID attribute'),
            'sku_prefix' => __('Catalog SKU prefix'),
            'columns' => __('Column mapping'),
            'preserve' => __('Keep published assignments'),
            default => __('Rule %1', $field),
        };
    }

    public function changeValue(mixed $value): string|\Magento\Framework\Phrase
    {
        return match (true) {
            $value === null => __('Absent'),
            $value === '' => __('Empty'),
            $value === true => __('Yes'),
            $value === false => __('No'),
            is_array($value) && isset($value['type']) => $this->describeAssignment($value),
            is_array($value) => __('SKU: %1. Public ID: %2.', $value['sku'], $value['identifier']),
            default => (string)$value,
        };
    }

    public function describeAssignment(array $rule): \Magento\Framework\Phrase
    {
        $parts = [];
        foreach ($rule['conditions'] ?? [$rule] as $condition) {
            $field = $condition['type'];
            if (isset($condition['attribute'])) {
                $field .= ' (' . $condition['attribute'] . ')';
            }
            $parts[] = (string)__('%1 = "%2"', $field, $condition['value']);
        }
        $test = implode('; ', $parts);
        if (isset($rule['mode'])) {
            $test = (string)($rule['mode'] === 'any' ? __('Any of (%1)', $test) : __('All of (%1)', $test));
        }
        return __(
            '%1 · Template #%2 · Priority %3 · Source %4',
            $test,
            $rule['profile_id'],
            $rule['priority'],
            $rule['source']
        );
    }

    public function statusLabel(string $state): \Magento\Framework\Phrase
    {
        return match ($state) {
            'preview' => __('Preview pending'),
            'ready' => __('Ready to stage'),
            'verifying' => __('Rechecking assignments'),
            'staging' => __('Staging drafts'),
            'complete' => __('Drafts staged'),
            'unchanged' => __('All existing publications kept'),
            'blocked' => __('Blocked by issues'),
            default => __('Unknown job state'),
        };
    }

    /** Use only the pinned rule definitions when reconstructing a decision. */
    public function describe(array $rule, ?int $mask = null): string
    {
        $parts = [];
        foreach ($rule['conditions'] ?? [$rule] as $position => $condition) {
            if ($mask === null || ($mask & (1 << $position))) {
                $parts[] = ($condition['attribute'] ?? $condition['type']) . ' = ' . $condition['value'];
            }
        }
        return implode(($rule['mode'] ?? 'all') === 'any' ? (string)__(' OR ') : (string)__(' AND '), $parts);
    }

    /** Use the recorded match set and avoid a new lookup against today's catalog. */
    public function trace(array $row): array
    {
        return $row['match_trace'] ? json_decode($row['match_trace'], true, 4, JSON_THROW_ON_ERROR) : [];
    }
}

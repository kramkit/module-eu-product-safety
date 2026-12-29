<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model\Monitor;

/** Classify visible products and retain the evidence needed to explain movements between two runs. */
class Changes
{
    public const FILTERS = [
        'open', 'new', 'changed', 'fixed', 'excluded', 'deferred', 'left', 'restored', 'unchanged', 'initial', 'all'
    ];

    /** All top-level product counts are disjoint. A product can have several reasons for review. */
    public function emptySummary(): array
    {
        return [
            'checked' => 0, 'clear' => 0, 'open' => 0, 'excluded' => 0,
            'initial' => 0, 'new' => 0, 'changed' => 0, 'fixed' => 0, 'deferred' => 0,
            'restored' => 0, 'left' => 0, 'unchanged' => 0, 'reasons' => [],
        ];
    }

    /** Store only actionable findings, exclusions and transitions. A clean catalog has no detail rows. */
    public function compare(array $run, array $rows, array $before, array &$summary): array
    {
        $items = [];
        foreach ($rows as $id => $row) {
            ++$summary['checked'];
            $outcome = $row['excluded'] ? 'excluded' : ($row['issues'] ? 'open' : 'clear');
            ++$summary[$outcome];
            $previous = $before[$id] ?? null;
            if (!$previous && $outcome === 'clear') {
                continue;
            }
            $codes = array_values(array_unique($row['issues']));
            sort($codes, SORT_STRING);
            if ($outcome === 'open') {
                foreach ($codes as $code) {
                    $summary['reasons'][$code] = ($summary['reasons'][$code] ?? 0) + 1;
                }
            }
            $components = $row['components'];
            sort($components, SORT_STRING);
            $item = [
                'run_id' => (int)$run['run_id'],
                'product_id' => $id,
                'sku' => $row['product']['sku'],
                'prior_sku' => $previous['sku'] ?? null,
                'outcome' => $outcome,
                'issues' => implode(',', $codes),
                'prior_issues' => $previous['issues'] ?? null,
                'components' => $components ? json_encode($components, JSON_THROW_ON_ERROR) : null,
                'profile_id' => $row['profile'],
                'revision' => $row['revision'],
                'until_date' => $row['exception']['until_date'] ?? null,
            ];
            $change = $this->classify($item, $previous, (bool)$run['baseline_id']);
            $item['transition'] = $change;
            ++$summary[$change];
            $items[] = $item;
        }
        return $items;
    }

    /** A product leaving the visible catalog is never counted as a fix. */
    public function departed(int $runId, array $previous): array
    {
        return [
            'run_id' => $runId,
            'product_id' => (int)$previous['product_id'],
            'sku' => $previous['sku'],
            'prior_sku' => $previous['sku'],
            'outcome' => 'absent',
            'transition' => 'left',
            'issues' => '',
            'prior_issues' => $previous['issues'],
            'components' => null,
            'profile_id' => null,
            'revision' => null,
            'until_date' => null,
        ];
    }

    /** Exclusions are reported separately even when their underlying checks still fail. */
    private function classify(array $item, ?array $previous, bool $hasBaseline): string
    {
        if (!$hasBaseline) {
            return 'initial';
        }
        if ($item['outcome'] === 'clear') {
            return $previous['outcome'] === 'open' ? 'fixed' : 'restored';
        }
        if (!$previous || $item['outcome'] !== $previous['outcome']) {
            return $item['outcome'] === 'excluded' ? 'deferred' : 'new';
        }
        foreach (['issues', 'sku', 'components', 'until_date'] as $field) {
            if ($previous[$field] !== $item[$field]) {
                return 'changed';
            }
        }
        return 'unchanged';
    }
}

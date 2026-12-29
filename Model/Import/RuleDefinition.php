<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model\Import;

class RuleDefinition
{
    public static function canSave(array $job): bool
    {
        return in_array($job['status'], ['ready', 'unchanged', 'complete'], true);
    }

    /** Keep reusable settings separate from job state, template revision pins and captured product data. */
    public static function fromJob(array $job): array
    {
        $settings = $job['settings'];
        return [
            'store_code' => $settings['store_code'],
            'locale' => $settings['locale'],
            'catalog_attribute' => $settings['catalog_attribute'] ?? '',
            'sku_prefix' => $settings['sku_prefix'] ?? '',
            'columns' => $settings['columns'],
            'preserve' => (bool)($settings['preserve'] ?? false),
            'rules' => array_map(
                static fn (array $rule): array => array_diff_key($rule, ['revision' => true]),
                $settings['rules']
            ),
        ];
    }

    /** Compare settings and rule positions in order so changes in precedence and rule numbering are visible. */
    public static function changes(array $before, array $after): array
    {
        $changes = [];
        foreach ($before as $field => $value) {
            if ($field !== 'rules' && $value !== $after[$field]) {
                $changes[] = ['field' => $field, 'before' => $value, 'after' => $after[$field]];
            }
        }
        $count = max(count($before['rules']), count($after['rules']));
        for ($position = 0; $position < $count; $position++) {
            $old = $before['rules'][$position] ?? null;
            $new = $after['rules'][$position] ?? null;
            if ($old !== $new) {
                $changes[] = ['field' => $position + 1, 'before' => $old, 'after' => $new];
            }
        }
        return $changes;
    }

    /** Separate movement into or out of the selection from changed assignments for shared SKUs. */
    public static function outcomes(array $before, array $after): array
    {
        $added = $changed = $same = 0;
        $examples = [];
        foreach ($after as $sku => $value) {
            if (!isset($before[$sku])) {
                ++$added;
            } elseif ($before[$sku] === $value) {
                ++$same;
            } else {
                ++$changed;
                if (count($examples) < 5) {
                    $examples[] = (string)$sku;
                }
            }
        }
        return [
            'added' => $added,
            'removed' => count($before) - $changed - $same,
            'changed' => $changed,
            'same' => $same,
            'examples' => $examples,
        ];
    }
}

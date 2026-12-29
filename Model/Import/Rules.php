<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model\Import;

use Magento\Framework\Exception\LocalizedException;

class Rules
{
    private const ATTRIBUTES = ['manufacturer', 'brand', 'attribute'];
    private const TYPES = ['sku', 'parent', 'manufacturer', 'brand', 'category', 'store', 'attribute'];
    private const MAX_JSON_BYTES = 65536;
    private const MAX_RULES = 50;
    private const MAX_CONDITIONS = 10;

    /** Parse both legacy single-condition rules and visual groups into a stable representation. */
    public function parse(string $text, int $templateId, string $storeCode): array
    {
        if ($text === '' && $templateId > 0) {
            return [[
                'type' => 'store',
                'value' => $storeCode,
                'profile_id' => $templateId,
                'priority' => 0,
                'source' => 'Saved template profile #' . $templateId,
            ]];
        }
        if ($templateId > 0 || strlen($text) > self::MAX_JSON_BYTES) {
            throw new LocalizedException(__('Choose either one template profile or a rule list up to 64 KiB.'));
        }
        try {
            $raw = json_decode($text, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $raw = null;
        }
        if (!is_array($raw) || !array_is_list($raw) || !$raw || count($raw) > self::MAX_RULES) {
            throw new LocalizedException(__('Enter a JSON array with 1 to %1 rules.', self::MAX_RULES));
        }
        $rules = [];
        foreach ($raw as $index => $row) {
            $profile = $row['profile_id'] ?? null;
            $priority = $row['priority'] ?? null;
            if (!is_array($row) || !$this->validText($row['source'] ?? null)
                || !is_int($priority) || $priority < 0 || $priority > 10000
                || !is_int($profile) || $profile < 1 || $profile > 4294967295
            ) {
                throw new LocalizedException(__('Check the priority, template and source in rule %1.', $index + 1));
            }
            $target = ['profile_id' => $profile, 'priority' => $priority, 'source' => $row['source']];
            $test = array_diff_key($row, $target);
            if (($test['type'] ?? '') !== 'group') {
                $condition = $this->condition($test, $storeCode, $index);
                // Retain the original property order for existing import fingerprints.
                $rule = ['type' => $condition['type'], 'value' => $condition['value']] + $target + $condition;
            } else {
                $conditions = $test['conditions'] ?? null;
                $mode = $test['mode'] ?? null;
                if (array_diff(array_keys($test), ['type', 'mode', 'conditions'])
                    || !in_array($mode, ['all', 'any'], true) || !is_array($conditions)
                    || !array_is_list($conditions) || !$conditions || count($conditions) > self::MAX_CONDITIONS
                ) {
                    throw new LocalizedException(__('Choose all or any and add 1 to 10 conditions in rule %1.', $index + 1));
                }
                $rule = ['type' => 'group', 'mode' => $mode, 'conditions' => []] + $target;
                foreach ($conditions as $entry) {
                    $rule['conditions'][] = $this->condition($entry, $storeCode, $index);
                }
            }
            $rules[] = $rule;
        }
        return $rules;
    }

    /** Allow declarative exact matches only, with no SQL or user-defined expressions. */
    private function condition(mixed $entry, string $storeCode, int $index): array
    {
        $type = $entry['type'] ?? null;
        $value = $entry['value'] ?? null;
        $attribute = in_array($type, self::ATTRIBUTES, true);
        $keys = $attribute ? ['type', 'value', 'attribute'] : ['type', 'value'];
        if (!is_array($entry) || !in_array($type, self::TYPES, true)
            || array_diff(array_keys($entry), $keys) || !$this->validText($value)
            || ($type === 'category' && !preg_match('/^[1-9][0-9]{0,9}$/D', $value))
            || ($type === 'store' && $value !== $storeCode)
        ) {
            throw new LocalizedException(__('Check the scope, type and match value in rule %1.', $index + 1));
        }
        $condition = ['type' => $type, 'value' => $value];
        if ($attribute) {
            $code = $entry['attribute'] ?? ($type === 'attribute' ? '' : $type);
            if (!is_string($code) || !preg_match('/^[a-z][a-z0-9_]{0,59}$/D', $code)) {
                throw new LocalizedException(__('Enter a valid product attribute code for rule %1.', $index + 1));
            }
            $condition['attribute'] = $code;
        }
        return $condition;
    }

    /** Collect the fields needed for one batched catalog read. */
    public static function conditions(array $rules): array
    {
        $conditions = [];
        foreach ($rules as $rule) {
            array_push($conditions, ...($rule['conditions'] ?? [$rule]));
        }
        return $conditions;
    }

    public function match(array $rules, array $product, string $storeCode): array
    {
        return $this->evaluate($rules, $product, $storeCode)['winners'];
    }

    /** Keep all matching rule positions and a bit for each satisfied condition, including lower priorities. */
    public function evaluate(array $rules, array $product, string $storeCode): array
    {
        $highest = -1;
        $trace = $matches = [];
        foreach ($rules as $position => $rule) {
            $mask = 0;
            $conditions = $rule['conditions'] ?? [$rule];
            foreach ($conditions as $index => $test) {
                $value = $test['value'];
                $matched = match ($test['type']) {
                    'sku' => $product['sku'] === $value,
                    'parent' => in_array($value, $product['parents'], true),
                    'manufacturer', 'brand', 'attribute' => in_array(
                        $value,
                        $product['attributes'][$test['attribute']] ?? [],
                        true
                    ),
                    'category' => in_array($value, $product['categories'], true),
                    'store' => $storeCode === $value,
                };
                if ($matched) {
                    $mask |= 1 << $index;
                }
            }
            if (!$mask || (($rule['mode'] ?? 'all') === 'all' && $mask !== (1 << count($conditions)) - 1)) {
                continue;
            }
            $trace[] = [$position, $mask];
            if ($rule['priority'] < $highest) {
                continue;
            }
            if ($rule['priority'] > $highest) {
                $matches = [];
                $highest = $rule['priority'];
            }
            $matches[] = $position;
        }
        return ['winners' => $matches, 'trace' => $trace];
    }

    private function validText(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '' && mb_strlen($value, 'UTF-8') <= 255
            && preg_match('/[\p{Cc}\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $value) === 0;
    }
}

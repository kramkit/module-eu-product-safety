<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model\Incident;

use Magento\Framework\Exception\LocalizedException;

class Input
{
    public const REMEDIES = ['repair', 'replacement', 'refund'];
    public const REMEDY_STATES = ['requested', 'in_progress', 'completed', 'withdrawn'];
    public const EVIDENCE_KINDS = ['traceability', 'safety_assessment', 'product_image', 'remedy', 'authority'];
    public const NOTICE_FIELDS = [
        'headline' => 120,
        'product_name' => 240,
        'brand' => 120,
        'identification' => 1600,
        'sold' => 1000,
        'hazard' => 1200,
        'instructions' => 1600,
        'remedy_details' => 1600,
        'contact' => 400,
        'share' => 400,
        'exception_reason' => 1200,
    ];

    public function id(mixed $value, bool $allowZero = false): int
    {
        if ((!is_int($value) && !is_string($value))
            || !preg_match('/^(0|[1-9][0-9]{0,9})$/D', (string)$value)
            || (int)$value > 4294967295
            || (!$allowZero && (int)$value === 0)
        ) {
            throw new LocalizedException(__('Check the case and record identifiers.'));
        }
        return (int)$value;
    }

    public function text(mixed $value, int $maximum, bool $required = true): string
    {
        if (!is_string($value) || strlen($value) > $maximum * 4 || !mb_check_encoding($value, 'UTF-8')) {
            throw new LocalizedException(__('Check the text fields and their length limits.'));
        }
        $value = trim($value);
        if (($required && $value === '') || mb_strlen($value, 'UTF-8') > $maximum
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $value)
        ) {
            throw new LocalizedException(__('Check the required text fields and their length limits.'));
        }
        return $value;
    }

    public function choice(mixed $value, array $choices): string
    {
        if (!in_array($value, $choices, true)) {
            throw new LocalizedException(__('Choose a listed option.'));
        }
        return $value;
    }

    public function confirm(mixed $value): void
    {
        if ($value !== '1') {
            throw new LocalizedException(__('Read and confirm the review statement before continuing.'));
        }
    }

    public function reference(mixed $value, int $max = 120): string
    {
        $value = $this->text($value, $max);
        if (!preg_match('/^[\p{L}\p{N}][\p{L}\p{M}\p{N}_.-]*$/uD', $value)) {
            throw new LocalizedException(__('Use a document reference or lot code made of letters, numbers, dots, underscores or hyphens.'));
        }
        return $value;
    }

    public function date(mixed $value): string
    {
        $value = $this->text($value, 10);
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('UTC'));
        if (!$date || $date->format('Y-m-d') !== $value || $value < '1970-01-01' || $value > '9999-12-30') {
            throw new LocalizedException(__('Enter a valid UTC date as YYYY-MM-DD.'));
        }
        return $value;
    }

    public function nextDay(string $date): string
    {
        return (new \DateTimeImmutable($date, new \DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d');
    }

    public function locales(mixed $value): array
    {
        $locales = [];
        foreach (explode(',', $this->text($value, 120)) as $entry) {
            $entry = trim($entry);
            if (!preg_match('/^[a-z]{2,3}(-[A-Z]{2})?$/D', $entry)) {
                throw new LocalizedException(__('Use language tags such as en-IE or fr-FR, separated by commas.'));
            }
            $locales[] = $entry;
        }
        return array_values(array_unique($locales));
    }

    /**
     * Parse one exact Magento SKU per row, followed by an optional delimiter and comma-separated lot codes.
     */
    public function products(mixed $value): array
    {
        $lines = preg_split('/\R/u', $this->text($value, 6000), -1, PREG_SPLIT_NO_EMPTY);
        if (count($lines) > 50) {
            throw new LocalizedException(__('Enter up to 50 product scope rows in one case.'));
        }
        $products = [];
        foreach ($lines as $line) {
            [$rawSku, $rawLots] = array_pad(preg_split('/(?:\t| +\| +)/u', $line, 2), 2, null);
            $sku = $this->text($rawSku, 64);
            if (isset($products[$sku])) {
                throw new LocalizedException(__('Enter each SKU on a single scope row.'));
            }
            $products[$sku] = ['sku' => $sku, 'lots' => $rawLots === null ? [] : $this->lots($rawLots)];
        }
        return array_values($products);
    }

    public function lots(mixed $value, bool $required = true): array
    {
        $value = $this->text($value, 1200, $required);
        if ($value === '') {
            return [];
        }
        $lots = array_map(fn(string $lot): string => $this->reference($lot, 80), explode(',', $value));
        if (count($lots) > 32 || count(array_unique($lots)) !== count($lots)) {
            throw new LocalizedException(__('Enter up to 32 distinct lot codes.'));
        }
        return $lots;
    }

    /**
     * Compare Magento decimal quantities without binary floating-point rounding.
     */
    public function quantity(mixed $value): int
    {
        if (!is_string($value) || !preg_match('/^([0-9]{1,8})(?:\.([0-9]{1,4}))?$/D', $value, $parts)) {
            throw new LocalizedException(__('Enter a quantity with up to eight whole digits and four decimal places.'));
        }
        return (int)$parts[1] * 10000 + (int)str_pad($parts[2] ?? '0', 4, '0');
    }

    public function decimal(int $scaled): string
    {
        return intdiv($scaled, 10000) . '.' . str_pad((string)($scaled % 10000), 4, '0', STR_PAD_LEFT);
    }

    public function notice(array $fields): array
    {
        $notice = [];
        foreach (self::NOTICE_FIELDS as $field => $maximum) {
            $notice[$field] = $this->text($fields[$field] ?? '', $maximum, false);
        }
        $remedies = $fields['remedies'] ?? [];
        if (!is_array($remedies) || count($remedies) > count(self::REMEDIES)) {
            throw new LocalizedException(__('Choose the offered remedies.'));
        }
        foreach ($remedies as $remedy) {
            $this->choice($remedy, self::REMEDIES);
        }
        $notice['remedies'] = array_values(array_intersect(self::REMEDIES, $remedies));
        if (count($notice['remedies']) !== count($remedies)) {
            throw new LocalizedException(__('Choose each offered remedy once.'));
        }
        return $notice;
    }

    public function reviewNotice(string $locale, array $notice): void
    {
        foreach (['headline', 'product_name', 'brand', 'identification', 'hazard', 'instructions', 'remedy_details', 'contact'] as $field) {
            if ($notice[$field] === '') {
                throw new LocalizedException(__('Complete the required notice fields before approval.'));
            }
        }
        if (explode('-', $locale)[0] === 'en') {
            if ($notice['headline'] !== 'Product safety recall') {
                throw new LocalizedException(__('Use Product safety recall as the English headline.'));
            }
            if (preg_match('/\b(voluntary|precautionary|discretionary|in rare situations|in specific situations|no reported accidents)\b/iu', $notice['hazard'])) {
                throw new LocalizedException(__('Remove language that may downplay the hazard.'));
            }
        }
        if (count($notice['remedies']) === 0 || (count($notice['remedies']) === 1 && $notice['exception_reason'] === '')) {
            throw new LocalizedException(__('Choose at least two remedies or record the reason for the single-remedy exception.'));
        }
    }
}

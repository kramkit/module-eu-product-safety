<?php

declare(strict_types=1);

namespace KramKit\EuProductSafety\Model;

use InvalidArgumentException;

class ProfileInput
{
    public const EU_COUNTRIES = [
        'AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR', 'HU', 'IE',
        'IT', 'LV', 'LT', 'LU', 'MT', 'NL', 'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE',
    ];
    private const MAX_ITEMS = 250;
    private const MAX_ITEMS_LENGTH = 350000;
    private const MAX_SKU_LENGTH = 64;
    private const MAX_IDENTIFIER_LENGTH = 255;

    /**
     * Keep only supported fields and allow incomplete drafts to be stored.
     *
     * @param array $raw
     * @return array<string, string>
     */
    public function normalize(array $raw): array
    {
        $fields = [
            'label' => [__('Profile label'), 255, false],
            'manufacturer_ref' => [__('Manufacturer version'), 12, false],
            'responsible_ref' => [__('Responsible person version'), 12, false],
            'document_refs' => [__('Document versions'), 160, false],
            'languages' => [__('Reviewed languages'), 160, false],
            'source_store' => [__('Source store view'), 10, false],
            'pictogram' => [__('Safety symbol'), 12, false],
            'product_type' => [__('Product type'), 255, false],
            'manufacturer_name' => [__('Manufacturer name'), 255, false],
            'manufacturer_address' => [__('Manufacturer postal address'), 4000, true],
            'manufacturer_country' => [__('Manufacturer country'), 2, false],
            'manufacturer_email' => [__('Manufacturer email address'), 255, false],
            'responsible_name' => [__('EU responsible person name'), 255, false],
            'responsible_address' => [__('EU responsible person postal address'), 4000, true],
            'responsible_country' => [__('EU responsible person country'), 2, false],
            'responsible_email' => [__('EU responsible person email address'), 255, false],
            'warning_mode' => [__('Warning mode'), 16, false],
            'warnings' => [__('Warnings and safety information'), 4000, true],
            'rationale' => [__('Reason warnings are unnecessary'), 4000, true],
            'source' => [__('Evidence reference'), 255, false],
            'items' => [__('Product rows'), self::MAX_ITEMS_LENGTH, true],
        ];
        $normalized = [];
        foreach ($fields as $key => [$label, $limit, $multiline]) {
            if (array_key_exists($key, $raw) && !is_scalar($raw[$key])) {
                throw new InvalidArgumentException((string)__('Enter a text value for %1.', $label));
            }

            $value = (string)($raw[$key] ?? '');
            if ($multiline) {
                $value = str_replace(["\r\n", "\r"], "\n", $value);
            }
            $normalized[$key] = $this->checkedText($value, (string)$label, $limit, $multiline, $key !== 'items');
        }
        $normalized['manufacturer_country'] = strtoupper($normalized['manufacturer_country']);
        $normalized['responsible_country'] = strtoupper($normalized['responsible_country']);
        $normalized['warning_mode'] = strtolower($normalized['warning_mode']);
        if (!in_array($normalized['warning_mode'], ['', 'required', 'none'], true)) {
            throw new InvalidArgumentException((string)__('Choose a valid warning mode.'));
        }

        return $normalized;
    }

    /**
     * Collect blockers without interpreting the legal applicability of a warning.
     *
     * @param string[] $normalized
     * @param string[] $countryCodes
     * @return list<string>
     */
    public function issues(array $normalized, array $countryCodes): array
    {
        try {
            $profile = $this->normalize($normalized);
        } catch (InvalidArgumentException $error) {
            return [$error->getMessage()];
        }

        $required = [
            'label' => __('Enter a profile label.'),
            'product_type' => __('Enter a product type.'),
            'manufacturer_name' => __('Enter the manufacturer name.'),
            'manufacturer_address' => __('Enter the manufacturer postal address.'),
            'manufacturer_country' => __('Choose the manufacturer country.'),
            'manufacturer_email' => __('Enter the manufacturer email address.'),
            'source' => __('Enter an evidence reference.'),
        ];
        $manufacturerCountry = $profile['manufacturer_country'];
        $validManufacturerCountry = in_array($manufacturerCountry, $countryCodes, true);
        if (($validManufacturerCountry && !in_array($manufacturerCountry, self::EU_COUNTRIES, true))
            || $profile['responsible_name'] !== ''
            || $profile['responsible_address'] !== ''
            || $profile['responsible_country'] !== ''
            || $profile['responsible_email'] !== ''
        ) {
            $required += [
                'responsible_name' => __('Enter the EU responsible person name.'),
                'responsible_address' => __('Enter the EU responsible person postal address.'),
                'responsible_country' => __('Choose the EU responsible person country.'),
                'responsible_email' => __('Enter the EU responsible person email address.'),
            ];
        }

        $issues = [];
        if ($profile['pictogram'] !== '' && (!in_array($profile['pictogram'], Markets::PICTOGRAMS, true)
            || $profile['warning_mode'] !== 'required')
        ) {
            $issues[] = (string)__('Choose a supported symbol only when showing warnings.');
        }
        if ($profile['source_store'] !== '' && $profile['warning_mode'] !== 'required') {
            $issues[] = (string)__('A linked translation requires a reviewed warning.');
        }
        if ($profile['source_store'] !== '' && !preg_match('/^[1-9][0-9]{0,4}$/D', $profile['source_store'])) {
            $issues[] = (string)__('Select a valid translation source view.');
        }
        foreach ($required as $key => $message) {
            if ($profile[$key] === '') {
                $issues[] = (string)$message;
            }
        }
        if ($manufacturerCountry !== '' && !$validManufacturerCountry) {
            $issues[] = (string)__('Choose a valid manufacturer country.');
        }
        $responsibleCountry = $profile['responsible_country'];
        if ($responsibleCountry !== '' && (!in_array($responsibleCountry, $countryCodes, true)
                || !in_array($responsibleCountry, self::EU_COUNTRIES, true))
        ) {
            $issues[] = (string)__('Choose an EU member state for the responsible person.');
        }
        if ($profile['manufacturer_email'] !== '' && !$this->isValidEmail($profile['manufacturer_email'])) {
            $issues[] = (string)__('Enter a valid manufacturer email address.');
        }
        if ($profile['responsible_email'] !== '' && !$this->isValidEmail($profile['responsible_email'])) {
            $issues[] = (string)__('Enter a valid EU responsible person email address.');
        }

        if ($profile['warning_mode'] === '') {
            $issues[] = (string)__('Choose whether warnings and safety information are required.');
        } elseif ($profile['warning_mode'] === 'required') {
            if ($profile['warnings'] === '') {
                $issues[] = (string)__('Enter the required warnings and safety information.');
            }
            if ($profile['rationale'] !== '') {
                $issues[] = (string)__('Clear the reason warnings are unnecessary when warnings are required.');
            }
        } else {
            if ($profile['rationale'] === '') {
                $issues[] = (string)__('Explain why warnings and safety information are unnecessary.');
            }
            if ($profile['warnings'] !== '') {
                $issues[] = (string)__('Clear the warning text when warnings are unnecessary.');
            }
        }

        try {
            $this->items($profile['items']);
        } catch (InvalidArgumentException $error) {
            $issues[] = $error->getMessage();
        }

        return $issues;
    }

    /**
     * Read two quoted or unquoted CSV fields per physical line and reject ambiguous assignments.
     *
     * @param string $text
     * @return list<array{sku: string, identifier: string}>
     */
    public function items(string $text): array
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $this->checkedText($text, (string)__('Product rows'), self::MAX_ITEMS_LENGTH, true);
        if ($this->trimWhitespace($text) === '') {
            throw new InvalidArgumentException((string)__('Enter at least one product row with a SKU and identifier.'));
        }

        $lines = explode("\n", $text);
        if (end($lines) === '') {
            array_pop($lines);
        }
        if ($this->trimWhitespace(end($lines)) === '') {
            array_pop($lines);
        }
        if (count($lines) > self::MAX_ITEMS) {
            throw new InvalidArgumentException((string)__('Enter no more than %1 product rows.', self::MAX_ITEMS));
        }

        // A quoted field permits commas and doubled quotes. Each product occupies one physical line.
        $column = '[ \t]*("(?:[^"]++|"")*+"|[^",]*+)[ \t]*';
        $pattern = '/\A' . $column . ',' . $column . '\z/u';
        $items = [];
        $skus = [];
        foreach ($lines as $index => $line) {
            $lineNumber = $index + 1;
            if (preg_match($pattern, $line, $fields) !== 1) {
                throw new InvalidArgumentException(
                    (string)__('Enter exactly two CSV columns, SKU and identifier, on line %1.', $lineNumber)
                );
            }
            $sku = $this->decodeColumn($fields[1]);
            $identifier = $this->decodeColumn($fields[2]);
            if ($sku === '' || $identifier === '') {
                throw new InvalidArgumentException(
                    (string)__('Enter both a SKU and an identifier on line %1.', $lineNumber)
                );
            }

            $this->checkedText($sku, (string)__('SKU on line %1', $lineNumber), self::MAX_SKU_LENGTH, false);
            $this->checkedText(
                $identifier,
                (string)__('Identifier on line %1', $lineNumber),
                self::MAX_IDENTIFIER_LENGTH,
                false
            );
            $skuKey = mb_convert_case($sku, MB_CASE_FOLD, 'UTF-8');
            if ($index === 0 && $skuKey === 'sku' && strtolower($identifier) === 'identifier') {
                throw new InvalidArgumentException((string)__('Remove the header row from the product CSV.'));
            }
            if (isset($skus[$skuKey])) {
                throw new InvalidArgumentException((string)__('Remove the duplicate SKU on line %1.', $lineNumber));
            }

            $skus[$skuKey] = true;
            $items[] = ['sku' => $sku, 'identifier' => $identifier];
        }

        return $items;
    }

    /**
     * Reject malformed or oversized input before it can enter a saved revision.
     *
     * @param string $value
     * @param string $label
     * @param int $limit
     * @param bool $multiline
     * @param bool $trim
     */
    private function checkedText(
        string $value,
        string $label,
        int $limit,
        bool $multiline,
        bool $trim = false
    ): string {
        if (strlen($value) > self::MAX_ITEMS_LENGTH * 4) {
            throw new InvalidArgumentException((string)__('Use no more than %2 characters for %1.', $label, $limit));
        }
        if (!mb_check_encoding($value, 'UTF-8')) {
            throw new InvalidArgumentException((string)__('Enter valid UTF-8 text for %1.', $label));
        }

        $text = $multiline ? str_replace(["\t", "\n"], '', $value) : $value;
        if (preg_match('/[\p{Cc}\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $text) === 1) {
            throw new InvalidArgumentException((string)__('Remove control characters from %1.', $label));
        }

        $value = $trim ? $this->trimWhitespace($value) : $value;
        if (mb_strlen($value, 'UTF-8') > $limit) {
            throw new InvalidArgumentException((string)__('Use no more than %2 characters for %1.', $label, $limit));
        }

        return $value;
    }

    /**
     * Unescape doubled quotes inside a quoted CSV field.
     *
     * @param string $column
     */
    private function decodeColumn(string $column): string
    {
        if (str_starts_with($column, '"')) {
            $column = str_replace('""', '"', substr($column, 1, -1));
        }

        return $this->trimWhitespace($column);
    }

    /**
     * Trim Unicode separators as well as the allowed layout characters.
     *
     * @param string $text
     */
    private function trimWhitespace(string $text): string
    {
        return preg_replace('/\A[\p{Z}\t\n]++|(?<![\p{Z}\t\n])[\p{Z}\t\n]++\z/u', '', $text) ?? $text;
    }

    /**
     * Validate the mailbox after converting internationalized domains to ASCII.
     *
     * @param string $email
     */
    public function isValidEmail(string $email): bool
    {
        $at = strrpos($email, '@');
        if ($at === false) {
            return false;
        }

        $domain = substr($email, $at + 1);
        if (preg_match('/[^\x00-\x7F]/', $domain) === 1) {
            $domain = idn_to_ascii($domain, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if ($domain === false) {
                return false;
            }
        }

        return filter_var(substr($email, 0, $at + 1) . $domain, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE)
            !== false;
    }
}

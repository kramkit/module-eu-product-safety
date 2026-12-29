<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model;

/** Destination policies are selected by a merchant. Nothing is inferred from geolocation. */
class Markets
{
    public const PICTOGRAMS = ['warning', 'dry', 'manual', 'heat'];

    /**
     * Parse destination requirements. Fail closed on typos and duplicate destinations.
     *
     * @param string $policy
     */
    public function requirements(string $policy): array
    {
        $result = [];
        foreach (preg_split('/\R/u', trim($policy)) as $line) {
            if (trim($line) === '') {
                continue;
            }
            if (!preg_match('/^([A-Z]{2})\s*=\s*([a-z]{2,3}(?:\+[a-z]{2,3})*)$/D', trim($line), $parts)
                || isset($result[$parts[1]]) || !in_array($parts[1], ProfileInput::EU_COUNTRIES, true)
            ) {
                throw new \InvalidArgumentException((string)__('Use one EU destination per line, such as BE=fr+nl.'));
            }
            $result[$parts[1]] = array_unique(explode('+', $parts[2]));
        }
        return $result;
    }

    /**
     * Missing destinations and malformed declarations must never yield a passing audit.
     *
     * @param string $policy
     * @param string $languages
     */
    public function gaps(string $policy, string $languages): array
    {
        $languages = trim($languages);
        if ($languages !== '' && !preg_match('/^[a-z]{2,3}(?:,\s*[a-z]{2,3})*$/D', $languages)) {
            return ['invalid_languages'];
        }
        $declared = array_map('trim', explode(',', $languages));
        try {
            $required = $this->requirements($policy);
        } catch (\InvalidArgumentException) {
            return ['invalid_destination_policy'];
        }
        $gaps = [];
        foreach ($required as $country => $codes) {
            foreach (array_diff($codes, $declared) as $code) {
                $gaps[] = 'language_missing_' . $country . '_' . $code;
            }
        }
        return $gaps;
    }

    /**
     * Track the exact warning text and product identity without copying a second language into the storefront.
     *
     * @param array|null $content
     * @param string $sku
     * @param string $locale
     */
    public function fingerprint(?array $content, string $sku, string $locale): string
    {
        if (!$content || $content['sku'] !== $sku || $content['locale'] !== $locale
            || !empty($content['source_store']) || trim($content['panel']['warnings'] ?? '') === ''
        ) {
            return '';
        }
        $panel = $content['panel'];
        return hash('sha256', json_encode([
            $sku, $locale, $panel['identifier'], $panel['warnings'], $panel['pictogram'] ?? '',
        ], JSON_THROW_ON_ERROR));
    }
}

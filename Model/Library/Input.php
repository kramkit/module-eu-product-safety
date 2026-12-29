<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model\Library;

use KramKit\EuProductSafety\Model\ProfileInput;
use KramKit\EuProductSafety\Model\Scope;
use Magento\Framework\Exception\LocalizedException;

class Input
{
    public function __construct(
        private readonly Scope $scope,
        private readonly ProfileInput $profileInput
    ) {
    }

    public function version(string $kind, array $input): array
    {
        $label = $this->text($input, 'label', (string)__('Label'), 255);
        $source = $this->text($input, 'source', (string)__('Evidence reference'), 255);
        if (in_array($kind, References::CONTACTS, true)) {
            $name = $this->text($input, 'name', (string)__('Contact name'), 255);
            $address = $this->text($input, 'address', (string)__('Postal address'), 4000, true);
            $country = strtoupper($this->text($input, 'country', (string)__('Country'), 2));
            $email = $this->text($input, 'email', (string)__('Email address'), 255);
            if (!in_array($country, array_column($this->scope->countries(), 'value'), true)) {
                throw new LocalizedException(__('Choose a valid country.'));
            }
            if ($kind === 'responsible' && !in_array($country, ProfileInput::EU_COUNTRIES, true)) {
                throw new LocalizedException(__('Choose an EU member state for the responsible person.'));
            }
            if (!$this->profileInput->isValidEmail($email)) {
                throw new LocalizedException(__('Enter a valid email address.'));
            }
            return [
                'label' => $label,
                'payload' => compact('name', 'address', 'country', 'email', 'source'),
                'policy' => 'staff',
                'status' => 'available',
            ];
        }

        if ($kind !== 'document') {
            throw new LocalizedException(__('Choose a valid library entry type.'));
        }
        $storeId = $input['store_id'] ?? null;
        if (!(is_string($storeId) || is_int($storeId)) || !References::isId((string)$storeId) || $storeId > 65535) {
            throw new LocalizedException(__('Choose a storefront store view.'));
        }
        $storeId = (int)$storeId;
        $this->scope->store($storeId);
        $locale = $this->scope->locale($storeId);
        if ($locale === '' || strlen($locale) > 32) {
            throw new LocalizedException(__('Configure a valid locale for the selected store view.'));
        }
        $url = $this->text($input, 'url', (string)__('Document URL'), 2048);
        if (!self::isDocumentUrl($url)) {
            throw new LocalizedException(__('Enter a direct HTTPS document URL with a public hostname.'));
        }
        $policy = $input['policy'] ?? '';
        if (!in_array($policy, ['staff', 'public'], true)) {
            throw new LocalizedException(__('Choose a valid document access policy.'));
        }
        return [
            'label' => $label,
            'payload' => compact('url', 'source'),
            'store_id' => $storeId,
            'locale' => $locale,
            'policy' => $policy,
            'status' => 'pending',
        ];
    }

    public function reason(string $value): string
    {
        return $this->text(['reason' => $value], 'reason', (string)__('Revocation reason'), 255);
    }

    public static function isDocumentUrl(string $url): bool
    {
        if ($url === '' || strlen($url) > 2048 || str_contains($url, '\\')
            || preg_match('/[\x00-\x20\x7f]|%(?:[01][0-9a-f]|7f|5c)/i', $url) === 1
            || filter_var($url, FILTER_VALIDATE_URL) === false
        ) {
            return false;
        }

        $parts = parse_url($url);
        if ($parts === false || strtolower($parts['scheme'] ?? '') !== 'https'
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || (isset($parts['port']) && $parts['port'] !== 443)
        ) {
            return false;
        }

        $host = strtolower($parts['host'] ?? '');
        if (strlen($host) > 253 || !str_contains($host, '.') || str_ends_with($host, '.')
            || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
        ) {
            return false;
        }
        $suffix = substr($host, strrpos($host, '.') + 1);
        return preg_match('/\A(?:[a-z]{2,63}|xn--[a-z0-9-]{1,59})\z/D', $suffix) === 1
            && !in_array($suffix, ['local', 'internal', 'localhost', 'test', 'invalid', 'onion'], true)
            && !str_ends_with($host, '.home.arpa');
    }

    private function text(array $input, string $key, string $label, int $limit, bool $multiline = false): string
    {
        $value = $input[$key] ?? null;
        if (!is_string($value) || strlen($value) > $limit * 4 || !mb_check_encoding($value, 'UTF-8')) {
            throw new LocalizedException(__('Enter valid text for %1, up to %2 characters.', $label, $limit));
        }
        if ($multiline) {
            $value = str_replace(["\r\n", "\r"], "\n", $value);
        }
        $unformatted = $multiline ? str_replace(["\t", "\n"], '', $value) : $value;
        if (preg_match('/[\p{Cc}\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $unformatted) === 1) {
            throw new LocalizedException(__('Remove control characters from %1.', $label));
        }
        $value = preg_replace('/\A[\p{Z}\t\n]+|[\p{Z}\t\n]+\z/u', '', $value) ?? '';
        if ($value === '' || mb_strlen($value, 'UTF-8') > $limit) {
            throw new LocalizedException(__('Enter %1, up to %2 characters.', $label, $limit));
        }
        return $value;
    }
}

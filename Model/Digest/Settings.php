<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model\Digest;

use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Encryption\Encryptor;
use Magento\Store\Model\ScopeInterface;

class Settings
{
    public const ENABLED = 'kramkit_safety/digest/enabled';
    public const RECIPIENT = 'kramkit_safety/digest/recipient';

    private const REVISION = 'kramkit_safety/digest/revision';

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly DeploymentConfig $deployment
    ) {
    }

    /**
     * Read current, explicit store-view authorization from Magento's configuration table.
     *
     * The dispatch transaction locks these rows so a concurrent config save and the handoff claim have a
     * consistent order. Config identity and revisions invalidate any previous authorization.
     *
     * @return array{recipient: string, fingerprint: string}|null
     */
    public function authorization(int $storeId, bool $lock = false): ?array
    {
        $connection = $this->resource->getConnection();
        $query = $connection->select()->from($this->resource->getTableName('core_config_data'), [
            'path', 'value', 'config_id', 'updated_at',
        ])->where('scope = ?', ScopeInterface::SCOPE_STORES)
            ->where('scope_id = ?', $storeId)
            ->where('path IN (?)', [self::ENABLED, self::RECIPIENT, self::REVISION])
            ->order('path ASC')
            ->forUpdate($lock);
        $configuration = array_column($connection->fetchAll($query), null, 'path');
        $address = (string)($configuration[self::RECIPIENT]['value'] ?? '');
        if (($configuration[self::ENABLED]['value'] ?? '') !== '1' || !self::valid($address)) {
            return null;
        }
        $key = (string)$this->deployment->get(Encryptor::PARAM_CRYPT_KEY);
        if ($key === '') {
            return null;
        }
        $binding = json_encode(['kramkit_safety_digest', $storeId, $configuration], JSON_THROW_ON_ERROR);
        return [
            'recipient' => $address,
            'fingerprint' => hash_hmac('sha256', $binding, $key),
        ];
    }

    /** Accept only a single address without display names, whitespace or header delimiters. */
    public static function valid(string $address): bool
    {
        return !preg_match('/[\x00-\x20\x7f,;<>]/', $address) && filter_var($address, FILTER_VALIDATE_EMAIL) !== false;
    }

    /** Rotate authorization even if several Admin changes occur in one database timestamp tick. */
    public function revise(int $storeId): void
    {
        $this->resource->getConnection()->insertOnDuplicate(
            $this->resource->getTableName('core_config_data'),
            [
                'scope' => ScopeInterface::SCOPE_STORES,
                'scope_id' => $storeId,
                'path' => self::REVISION,
                'value' => bin2hex(random_bytes(16)),
            ],
            ['value']
        );
    }
}

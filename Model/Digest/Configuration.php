<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model\Digest;

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Value;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Registry;
use Magento\Store\Model\ScopeInterface;

class Configuration extends Value
{
    public function __construct(
        Context $context,
        Registry $registry,
        ScopeConfigInterface $config,
        TypeListInterface $cacheTypeList,
        private readonly Settings $settings,
        ?AbstractResource $resource = null,
        ?AbstractDb $resourceCollection = null,
        array $data = []
    ) {
        parent::__construct($context, $registry, $config, $cacheTypeList, $resource, $resourceCollection, $data);
    }

    /** Validate the mailbox on Admin saves as well as at runtime. */
    public function beforeSave()
    {
        if ($this->getPath() === Settings::RECIPIENT) {
            $address = trim((string)$this->getValue());
            if ($address !== '' && !Settings::valid($address)) {
                throw new LocalizedException(__('Enter one valid safety audit digest recipient address.'));
            }
            $this->setValue($address);
        }
        return parent::beforeSave();
    }

    /** Version changed store authorization in the same configuration transaction. */
    public function afterSave()
    {
        if ($this->isValueChanged()) {
            $this->rotate();
        }
        return parent::afterSave();
    }

    /** Account for resetting either field to its inherited value. */
    public function afterDelete()
    {
        $this->rotate();
        return parent::afterDelete();
    }

    private function rotate(): void
    {
        if ($this->getScope() === ScopeInterface::SCOPE_STORES && (int)$this->getScopeId() > 0) {
            $this->settings->revise((int)$this->getScopeId());
        }
    }
}

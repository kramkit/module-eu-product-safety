<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model\Config;

use KramKit\EuProductSafety\Model\Markets;
use Magento\Framework\App\Config\Value;
use Magento\Framework\Exception\LocalizedException;

class Policy extends Value
{
    /**
     * Validate merchant-supplied destination language requirements before saving configuration.
     */
    public function beforeSave()
    {
        try {
            (new Markets())->requirements((string)$this->getValue());
        } catch (\InvalidArgumentException $error) {
            throw new LocalizedException(__('Use one EU destination per line, such as BE=fr+nl.'));
        }
        return parent::beforeSave();
    }
}

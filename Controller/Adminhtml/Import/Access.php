<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Controller\Adminhtml\Import;

use Magento\Backend\App\Action;
use Magento\Framework\Exception\LocalizedException;

abstract class Access extends Action
{
    public const ADMIN_RESOURCE = 'KramKit_EuProductSafety::import';
    protected const MUTATES = false;

    protected function _isAllowed()
    {
        return parent::_isAllowed() && $this->_authorization->isAllowed('KramKit_EuProductSafety::view')
            && (!static::MUTATES || $this->_authorization->isAllowed('KramKit_EuProductSafety::edit'));
    }

    protected function positiveId(mixed $value, bool $optional = false): int
    {
        if ($optional && ($value === '' || $value === null)) {
            return 0;
        }
        if (!is_string($value) || !preg_match('/^[1-9][0-9]{0,9}$/D', $value) || (int)$value > 4294967295) {
            throw new LocalizedException(__('Enter a valid reference ID.'));
        }
        return (int)$value;
    }

    protected function uploadedCsv(bool $optional = false): string
    {
        $file = $this->getRequest()->getFiles('csv');
        if ($optional && (!$file || (is_array($file) && ($file['error'] ?? null) === UPLOAD_ERR_NO_FILE))) {
            return '';
        }
        if (!is_array($file) || ($file['error'] ?? null) !== UPLOAD_ERR_OK
            || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])
        ) {
            throw new LocalizedException(__('Choose a CSV file within the server upload limits.'));
        }
        return $file['tmp_name'];
    }
}

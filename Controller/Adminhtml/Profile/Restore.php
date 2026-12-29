<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Controller\Adminhtml\Profile;

class Restore extends Decision
{
    public const ADMIN_RESOURCE = 'KramKit_EuProductSafety::edit';
    protected const ACTION = 'restore';
}

<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Controller\Adminhtml\Profile;

class Remove extends Decision
{
    public const ADMIN_RESOURCE = 'KramKit_EuProductSafety::publish';
    protected const ACTION = 'remove';
}

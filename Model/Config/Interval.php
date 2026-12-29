<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Model\Config;

use Magento\Framework\Data\OptionSourceInterface;

class Interval implements OptionSourceInterface
{
    /** Supported intervals in hours since the last completed run. */
    public function toOptionArray(): array
    {
        return [
            ['value' => 0, 'label' => __('Off')],
            ['value' => 1, 'label' => __('Hourly')],
            ['value' => 6, 'label' => __('Every six hours')],
            ['value' => 24, 'label' => __('Daily')],
            ['value' => 168, 'label' => __('Weekly')],
        ];
    }
}

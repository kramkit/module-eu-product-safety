<?php
declare(strict_types=1);

namespace KramKit\EuProductSafety\Observer;

use KramKit\EuProductSafety\Model\CacheTags;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

class RefreshPanels implements ObserverInterface
{
    /**
     * @param ManagerInterface $events
     */
    public function __construct(private readonly ManagerInterface $events)
    {
    }

    /**
     * A change in a parent scope may affect every inheriting store view.
     *
     * @param Observer $observer
     */
    public function execute(Observer $observer): void
    {
        $paths = (array)$observer->getData('changed_paths');
        if (!$paths || array_intersect(['kramkit_safety/general/enabled', 'general/locale/code'], $paths)) {
            $this->events->dispatch('clean_cache_by_tags', ['object' => new CacheTags()]);
        }
    }
}

<?php

declare(strict_types=1);

namespace Angeo\RobotsTxtAeo\Observer;

use Angeo\RobotsTxtAeo\Model\Cache\RobotsPageTags;
use Angeo\RobotsTxtAeo\Model\Config;
use Magento\Eav\Model\Entity\Attribute\AbstractAttribute;
use Magento\Framework\Event\ManagerInterface as EventManager;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Purges robots.txt from the page cache when an attribute joins or leaves
 * layered navigation, or is deleted while in it.
 *
 * With "Block layered navigation filters automatically" on, robots.txt has
 * rules for every attribute used in layered navigation. Core purges its
 * cached robots.txt only when its own Design setting changes, so a new
 * filter would not show until the whole page cache was flushed.
 *
 * Runs on the attribute's commit events, so a request cannot cache the old
 * rules again before the commit. Only store views that use the rules are
 * purged. A failed purge is logged, not thrown: the attribute is already
 * saved.
 *
 * @since 4.3.0
 */
class PurgeRobotsOnFilterableAttributeChange implements ObserverInterface
{
    /**
     * @param Config $config
     * @param StoreManagerInterface $storeManager
     * @param EventManager $eventManager
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Config                $config,
        private readonly StoreManagerInterface $storeManager,
        private readonly EventManager          $eventManager,
        private readonly LoggerInterface       $logger,
    ) {
    }

    /**
     * Purge when a saved or deleted attribute is, or was, used in layered navigation.
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer): void
    {
        $attribute = $observer->getEvent()->getData('attribute');
        if (!$attribute instanceof AbstractAttribute) {
            return;
        }

        $filterableNow    = (int) $attribute->getData('is_filterable') > 0;
        $filterableBefore = (int) $attribute->getOrigData('is_filterable') > 0;
        if (!$filterableNow && !$filterableBefore) {
            return;
        }

        $storeIds = [];
        foreach ($this->storeManager->getStores() as $store) {
            $storeId = (int) $store->getId();
            if ($this->config->isEnabled($storeId) && $this->config->detectLayeredNavigationFilters($storeId)) {
                $storeIds[] = $storeId;
            }
        }
        if ($storeIds === []) {
            return;
        }

        try {
            $this->eventManager->dispatch('clean_cache_by_tags', ['object' => new RobotsPageTags($storeIds)]);
        } catch (\Throwable $e) {
            $this->logger->error(sprintf(
                'Angeo_RobotsTxtAeo: robots.txt was not purged after attribute "%s" changed: %s',
                (string) $attribute->getAttributeCode(),
                $e->getMessage()
            ));
        }
    }
}

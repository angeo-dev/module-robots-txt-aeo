<?php

declare(strict_types=1);

namespace Angeo\RobotsTxtAeo\Model\Cache;

use Magento\Framework\DataObject\IdentityInterface;

/**
 * The page cache tags of robots.txt for a set of store views, as an object
 * the "clean_cache_by_tags" event can carry. Core tags each store view's
 * robots.txt "robots_<store ID>" (Magento\Robots\Block\Data). The built-in
 * page cache and Varnish both listen to that event.
 *
 * @since 4.3.0
 */
class RobotsPageTags implements IdentityInterface
{
    /**
     * @param int[] $storeIds
     */
    public function __construct(private readonly array $storeIds)
    {
    }

    /**
     * The tags, one for each store view.
     *
     * @return string[]
     */
    public function getIdentities(): array
    {
        return array_map(static fn (int $storeId): string => 'robots_' . $storeId, $this->storeIds);
    }
}

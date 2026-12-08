<?php

declare(strict_types=1);

namespace Angeo\RobotsTxtAeo\Model\Catalog;

use Magento\Framework\App\ResourceConnection;
use Psr\Log\LoggerInterface;

/**
 * Codes of the product attributes that layered navigation filters by.
 *
 * A filter link adds its attribute code to the category URL as a query
 * parameter (`?color=49`), so these codes are the parameter names of every
 * filtered category URL. "Use in Layered Navigation" belongs to the
 * attribute, not to a store view: one list serves every store view.
 *
 * Read once per request. A failed read gives no codes, and robots.txt is
 * served without them: it must never fail because of this list.
 *
 * @since 4.3.0
 */
class FilterableAttributes
{
    /** @var string[]|null */
    private ?array $codes = null;

    /**
     * @param ResourceConnection $resource
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly LoggerInterface    $logger,
    ) {
    }

    /**
     * The attribute codes, in alphabetical order.
     *
     * @return string[]
     */
    public function getCodes(): array
    {
        if ($this->codes !== null) {
            return $this->codes;
        }

        try {
            $connection = $this->resource->getConnection();
            $select     = $connection->select()
                ->from(['attribute' => $this->resource->getTableName('eav_attribute')], ['attribute_code'])
                ->join(
                    ['catalog_attribute' => $this->resource->getTableName('catalog_eav_attribute')],
                    'catalog_attribute.attribute_id = attribute.attribute_id',
                    []
                )
                ->join(
                    ['entity_type' => $this->resource->getTableName('eav_entity_type')],
                    'entity_type.entity_type_id = attribute.entity_type_id',
                    []
                )
                ->where('entity_type.entity_type_code = ?', 'catalog_product')
                ->where('catalog_attribute.is_filterable > ?', 0)
                ->order('attribute.attribute_code');

            $this->codes = array_map('strval', $connection->fetchCol($select));
        } catch (\Throwable $e) {
            $this->logger->warning('Angeo_RobotsTxtAeo: layered navigation attributes not read: ' . $e->getMessage());
            $this->codes = [];
        }

        return $this->codes;
    }
}

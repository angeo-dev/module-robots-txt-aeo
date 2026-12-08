<?php

declare(strict_types=1);

namespace Angeo\RobotsTxtAeo\Test\Unit\Model\Catalog;

use Angeo\RobotsTxtAeo\Model\Catalog\FilterableAttributes;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class FilterableAttributesTest extends TestCase
{
    public function testReadsProductAttributesUsedInLayeredNavigationOncePerRequest(): void
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('join')->willReturnSelf();
        $select->method('order')->willReturnSelf();
        $where = [];
        $select->method('where')->willReturnCallback(
            static function (string $condition, mixed $value) use ($select, &$where): Select {
                $where[] = [$condition, $value];
                return $select;
            }
        );

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->expects($this->once())->method('fetchCol')->willReturn(['color', 'price']);

        $attributes = new FilterableAttributes($this->resource($connection), $this->createMock(LoggerInterface::class));

        $this->assertSame(['color', 'price'], $attributes->getCodes());
        $this->assertSame(['color', 'price'], $attributes->getCodes(), 'second call is served from memory');
        $this->assertSame(
            [['entity_type.entity_type_code = ?', 'catalog_product'], ['catalog_attribute.is_filterable > ?', 0]],
            $where
        );
    }

    public function testAFailedReadGivesNoCodesAndIsLogged(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willThrowException(new \RuntimeException('table missing'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with($this->stringContains('table missing'));

        $this->assertSame([], (new FilterableAttributes($this->resource($connection), $logger))->getCodes());
    }

    private function resource(AdapterInterface $connection): ResourceConnection
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        return $resource;
    }
}

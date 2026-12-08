<?php

declare(strict_types=1);

namespace Angeo\RobotsTxtAeo\Test\Unit\Observer;

use Angeo\RobotsTxtAeo\Model\Cache\RobotsPageTags;
use Angeo\RobotsTxtAeo\Model\Config;
use Angeo\RobotsTxtAeo\Observer\PurgeRobotsOnFilterableAttributeChange;
use Magento\Catalog\Model\ResourceModel\Eav\Attribute;
use Magento\Framework\Event;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Event\Observer;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class PurgeRobotsOnFilterableAttributeChangeTest extends TestCase
{
    /** @var array<int, array{0: string, 1: array<string, mixed>}> */
    private array $dispatched = [];

    public function testAttributeJoiningLayeredNavigationPurgesTheStoresThatUseTheRules(): void
    {
        // Store 2 has the automatic filters off: its robots.txt does not change.
        $this->observer([1 => true, 2 => false, 3 => true])->execute($this->event($this->attribute(1, 0)));

        $this->assertCount(1, $this->dispatched);
        [$name, $data] = $this->dispatched[0];
        $this->assertSame('clean_cache_by_tags', $name);
        $this->assertInstanceOf(RobotsPageTags::class, $data['object']);
        $this->assertSame(['robots_1', 'robots_3'], $data['object']->getIdentities());
    }

    public function testAttributeLeavingLayeredNavigationPurgesToo(): void
    {
        $this->observer([1 => true])->execute($this->event($this->attribute(0, 1)));

        $this->assertCount(1, $this->dispatched);
    }

    public function testOtherAttributesPurgeNothing(): void
    {
        $this->observer([1 => true])->execute($this->event($this->attribute(0, 0)));
        $this->observer([1 => true])->execute($this->event($this->attribute(0, null)));
        $this->observer([1 => true])->execute($this->event(null));

        $this->assertSame([], $this->dispatched);
    }

    public function testNoStoreUsesTheRulesNoPurge(): void
    {
        $this->observer([1 => false, 2 => false])->execute($this->event($this->attribute(1, 0)));

        $this->assertSame([], $this->dispatched);
    }

    public function testAFailedPurgeIsLoggedNotThrown(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')
            ->with($this->stringContains('attribute "color" changed: Varnish is down'));

        $this->observer([1 => true], $logger, new \RuntimeException('Varnish is down'))
            ->execute($this->event($this->attribute(1, 0)));
    }

    /**
     * @param array<int, bool> $storesUsingRules store ID => automatic filters on
     */
    private function observer(
        array $storesUsingRules,
        ?LoggerInterface $logger = null,
        ?\Throwable $failure = null
    ): PurgeRobotsOnFilterableAttributeChange {
        $config = $this->createMock(Config::class);
        $config->method('isEnabled')->willReturn(true);
        $config->method('detectLayeredNavigationFilters')
            ->willReturnCallback(static fn (?int $storeId): bool => $storesUsingRules[(int) $storeId] ?? false);

        $stores = [];
        foreach (array_keys($storesUsingRules) as $storeId) {
            $store = $this->createMock(StoreInterface::class);
            $store->method('getId')->willReturn($storeId);
            $stores[] = $store;
        }
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStores')->willReturn($stores);

        $events = $this->createMock(ManagerInterface::class);
        $events->method('dispatch')->willReturnCallback(
            function (string $name, array $data = []) use ($failure): void {
                if ($failure !== null) {
                    throw $failure;
                }
                $this->dispatched[] = [$name, $data];
            }
        );

        return new PurgeRobotsOnFilterableAttributeChange(
            $config,
            $storeManager,
            $events,
            $logger ?? $this->createMock(LoggerInterface::class)
        );
    }

    private function event(?Attribute $attribute): Observer
    {
        return new Observer(['event' => new Event(['attribute' => $attribute])]);
    }

    private function attribute(int $isFilterable, ?int $wasFilterable): Attribute
    {
        /** @var Attribute $attribute */
        $attribute = (new \ReflectionClass(Attribute::class))->newInstanceWithoutConstructor();
        $attribute->setData(['attribute_code' => 'color', 'is_filterable' => $isFilterable]);
        if ($wasFilterable !== null) {
            $attribute->setOrigData('is_filterable', $wasFilterable);
        }

        return $attribute;
    }
}

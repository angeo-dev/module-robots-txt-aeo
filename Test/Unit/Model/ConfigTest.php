<?php

declare(strict_types=1);

namespace Angeo\RobotsTxtAeo\Test\Unit\Model;

use Angeo\RobotsTxtAeo\Model\Bot\BotDefinition;
use Angeo\RobotsTxtAeo\Model\Bot\BotRegistry;
use Angeo\RobotsTxtAeo\Model\Catalog\FilterableAttributes;
use Angeo\RobotsTxtAeo\Model\Config;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ConfigTest extends TestCase
{
    private ScopeConfigInterface&MockObject $scopeConfig;
    private BotRegistry&MockObject          $botRegistry;
    private FilterableAttributes&MockObject $filterable;
    private Config                          $config;

    protected function setUp(): void
    {
        $this->scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $this->botRegistry = $this->createMock(BotRegistry::class);
        $this->filterable  = $this->createMock(FilterableAttributes::class);
        $this->config      = new Config($this->scopeConfig, $this->botRegistry, $this->filterable);
    }

    // ── General getters ─────────────────────────────────────────────────────

    public function testIsEnabledDefaultsTrueWhenUnset(): void
    {
        $this->scopeConfig->method('getValue')->willReturn(null);
        $this->assertTrue($this->config->isEnabled());
    }

    public function testIsEnabledReturnsConfiguredValue(): void
    {
        $this->scopeConfig->method('getValue')
            ->with('angeo_robots_txt_aeo/general/enabled', ScopeInterface::SCOPE_STORE, 5)
            ->willReturn('0');

        $this->assertFalse($this->config->isEnabled(5));
    }

    public function testGetModeFallsBackToInject(): void
    {
        $this->scopeConfig->method('getValue')->willReturn(null);
        $this->assertSame(Config::MODE_INJECT, $this->config->getMode());
    }

    // ── Crawl hygiene (4.1.0) ───────────────────────────────────────────────

    public function testCrawlHygieneDefaultsToPrivatePagesAndSortParams(): void
    {
        $this->scopeConfig->method('getValue')->willReturn(null);

        $paths = $this->config->getCrawlHygienePaths();

        $this->assertContains('/checkout/', $paths);
        $this->assertContains('/customer/', $paths);
        $this->assertContains('/*?product_list_order=', $paths);
        $this->assertContains('/*&product_list_order=', $paths);
        $this->assertTrue($this->config->addWildcardGroup());
        $this->assertTrue($this->config->inheritWildcardDisallows());
        $this->assertTrue($this->config->detectLayeredNavigationFilters());
        $this->assertFalse($this->config->applyQueryRulesToWildcard());
    }

    public function testCrawlHygieneAddsFiltersAndExtraPaths(): void
    {
        $this->scopeConfig->method('getValue')->willReturnCallback(
            static fn (string $path): ?string => match ($path) {
                'angeo_robots_txt_aeo/crawl_hygiene/magento_private' => '0',
                'angeo_robots_txt_aeo/crawl_hygiene/sort_params'     => '0',
                'angeo_robots_txt_aeo/crawl_hygiene/auto_filters'    => '0',
                'angeo_robots_txt_aeo/crawl_hygiene/filter_params'   => "color\nbad code\nPrice",
                'angeo_robots_txt_aeo/crawl_hygiene/extra_disallow'  => "tmp/\n/private/",
                default                                              => null,
            }
        );
        $this->filterable->expects($this->never())->method('getCodes');

        $this->assertSame(
            ['/*?color=', '/*&color=', '/*?price=', '/*&price=', '/tmp/', '/private/'],
            $this->config->getCrawlHygienePaths()
        );
    }

    // ── Layered navigation filters (4.3.0) ──────────────────────────────────

    public function testLayeredNavigationAttributesAndCategoryFilterAreReadByDefault(): void
    {
        $this->scopeConfig->method('getValue')->willReturn(null);
        $this->filterable->method('getCodes')->willReturn(['climate', 'color', 'price']);

        $this->assertSame(
            [...Config::SORT_PARAMS, 'cat', 'climate', 'color', 'price'],
            $this->config->getQueryParams()
        );
    }

    public function testTypedCodesAreAddedToTheDetectedOnesOnce(): void
    {
        $this->scopeConfig->method('getValue')->willReturnCallback(
            static fn (string $path): ?string => match ($path) {
                'angeo_robots_txt_aeo/crawl_hygiene/sort_params'   => '0',
                'angeo_robots_txt_aeo/crawl_hygiene/filter_params' => "Color\nsize\nmy code",
                default                                            => null,
            }
        );
        $this->filterable->method('getCodes')->willReturn(['color', "bad\ncode"]);

        $this->assertSame(['cat', 'color', 'size'], $this->config->getQueryParams());
    }

    public function testQueryParamPathsAreTwoRulesPerParameter(): void
    {
        $this->scopeConfig->method('getValue')->willReturnCallback(
            static fn (string $path): ?string => $path === 'angeo_robots_txt_aeo/crawl_hygiene/sort_params' ? '0' : null
        );
        $this->filterable->method('getCodes')->willReturn(['color']);

        $paths = $this->config->getQueryParamPaths();

        $this->assertSame(['/*?cat=', '/*&cat=', '/*?color=', '/*&color='], $paths);
        $this->assertNotContains('/*?p=', $paths, 'pagination stays crawlable');
    }

    public function testNoQueryRulesWhileCrawlHygieneIsOff(): void
    {
        $this->scopeConfig->method('getValue')->willReturnCallback(
            static fn (string $path): ?string => match ($path) {
                'angeo_robots_txt_aeo/crawl_hygiene/enabled'              => '0',
                'angeo_robots_txt_aeo/crawl_hygiene/wildcard_query_rules' => '1',
                default                                                   => null,
            }
        );
        $this->filterable->expects($this->never())->method('getCodes');

        $this->assertSame([], $this->config->getQueryParamPaths());
        $this->assertFalse($this->config->detectLayeredNavigationFilters());
        $this->assertFalse($this->config->applyQueryRulesToWildcard());
    }

    public function testCrawlHygieneOffReturnsNothing(): void
    {
        $this->scopeConfig->method('getValue')->willReturnCallback(
            static fn (string $path): ?string => $path === 'angeo_robots_txt_aeo/crawl_hygiene/enabled' ? '0' : null
        );

        $this->assertSame([], $this->config->getCrawlHygienePaths());
        $this->assertFalse($this->config->addWildcardGroup());
        $this->assertFalse($this->config->inheritWildcardDisallows());
    }

    // ── getEnabledBots ──────────────────────────────────────────────────────

    public function testGetEnabledBotsRespectsConfig(): void
    {
        $gptbot   = $this->makeBot('gptbot',   'GPTBot');
        $claude   = $this->makeBot('claudebot','ClaudeBot');

        $this->botRegistry->method('all')->willReturn([
            'gptbot'    => $gptbot,
            'claudebot' => $claude,
        ]);

        $this->scopeConfig->method('getValue')->willReturnCallback(
            function (string $path) {
                if ($path === 'angeo_robots_txt_aeo/bots/gptbot')    return '1';
                if ($path === 'angeo_robots_txt_aeo/bots/claudebot') return '0';
                return null;
            }
        );

        $enabled = $this->config->getEnabledBots();

        $this->assertArrayHasKey('gptbot', $enabled);
        $this->assertArrayNotHasKey('claudebot', $enabled);
    }

    public function testGetEnabledBotsUsesDefaultEnabledForUnconfiguredBot(): void
    {
        // Remote-overlay bot without admin config row yet
        $bytespider = $this->makeBot('bytespider', 'Bytespider', defaultEnabled: false);
        $this->botRegistry->method('all')->willReturn(['bytespider' => $bytespider]);

        $this->scopeConfig->method('getValue')->willReturn(null);

        $this->assertArrayNotHasKey('bytespider', $this->config->getEnabledBots());
    }

    public function testGetEnabledBotsAppliesPathOverrides(): void
    {
        $gptbot = $this->makeBot('gptbot', 'GPTBot');
        $this->botRegistry->method('all')->willReturn(['gptbot' => $gptbot]);

        $this->scopeConfig->method('getValue')->willReturnCallback(
            function (string $path) {
                return match ($path) {
                    'angeo_robots_txt_aeo/bots/gptbot'                       => '1',
                    'angeo_robots_txt_aeo/bot_overrides/gptbot/allow'        => "/catalog/\n/static/",
                    'angeo_robots_txt_aeo/bot_overrides/gptbot/disallow'     => '/admin/, /customer/',
                    'angeo_robots_txt_aeo/bot_overrides/gptbot/crawl_delay'  => '15',
                    default => null,
                };
            }
        );

        $enabled = $this->config->getEnabledBots();
        $resolved = $enabled['gptbot'];

        $this->assertSame(['/catalog/', '/static/'],   $resolved->allowPaths);
        $this->assertSame(['/admin/', '/customer/'],   $resolved->disallowPaths);
        $this->assertSame(15.0, $resolved->crawlDelay);
    }

    public function testGetEnabledBotsFallsBackToDefaultsWhenOverridesEmpty(): void
    {
        $gptbot = $this->makeBot('gptbot', 'GPTBot', allowPaths: ['/'], crawlDelay: null);
        $this->botRegistry->method('all')->willReturn(['gptbot' => $gptbot]);

        $this->scopeConfig->method('getValue')->willReturnCallback(
            fn(string $path) => $path === 'angeo_robots_txt_aeo/bots/gptbot' ? '1' : null
        );

        $enabled  = $this->config->getEnabledBots();
        $resolved = $enabled['gptbot'];

        $this->assertSame(['/'], $resolved->allowPaths);
        $this->assertNull($resolved->crawlDelay);
    }

    public function testNonNumericCrawlDelayOverrideIsIgnored(): void
    {
        $gptbot = $this->makeBot('gptbot', 'GPTBot');
        $this->botRegistry->method('all')->willReturn(['gptbot' => $gptbot]);

        $this->scopeConfig->method('getValue')->willReturnCallback(
            fn(string $path) => match ($path) {
                'angeo_robots_txt_aeo/bots/gptbot'                      => '1',
                'angeo_robots_txt_aeo/bot_overrides/gptbot/crawl_delay' => 'fast',
                default                                                 => null,
            }
        );

        $resolved = $this->config->getEnabledBots()['gptbot'];
        $this->assertNull($resolved->crawlDelay);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private function makeBot(
        string $key,
        string $ua,
        array  $allowPaths     = ['/'],
        array  $disallowPaths  = [],
        ?float $crawlDelay     = null,
        bool   $defaultEnabled = true,
    ): BotDefinition {
        return new BotDefinition(
            key:            $key,
            userAgent:      $ua,
            label:          $ua,
            description:    'test',
            allowPaths:     $allowPaths,
            disallowPaths:  $disallowPaths,
            crawlDelay:     $crawlDelay,
            defaultEnabled: $defaultEnabled,
        );
    }
}

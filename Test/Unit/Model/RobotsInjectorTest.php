<?php

declare(strict_types=1);

namespace Angeo\RobotsTxtAeo\Test\Unit\Model;

use Angeo\RobotsTxtAeo\Model\Bot\BotDefinition;
use Angeo\RobotsTxtAeo\Model\Config;
use Angeo\RobotsTxtAeo\Model\Parser\RobotsTxtParser;
use Angeo\RobotsTxtAeo\Model\Rep\RepMatcher;
use Angeo\RobotsTxtAeo\Model\Sanitizer\RobotsLineSanitizer;
use Psr\Log\NullLogger;
use Angeo\RobotsTxtAeo\Model\RobotsInjector;
use Angeo\RobotsTxtAeo\Model\SitemapResolver;
use Angeo\RobotsTxtAeo\Model\UrlFetcher;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class RobotsInjectorTest extends TestCase
{
    private Config&MockObject          $config;
    private SitemapResolver&MockObject $sitemapResolver;
    private UrlFetcher&MockObject      $urlFetcher;
    private RobotsTxtParser            $parser;
    private RobotsInjector             $injector;

    protected function setUp(): void
    {
        $this->config          = $this->createMock(Config::class);
        $this->sitemapResolver = $this->createMock(SitemapResolver::class);
        $this->urlFetcher      = $this->createMock(UrlFetcher::class);
        $this->parser          = new RobotsTxtParser();
        $this->injector        = new RobotsInjector(
            $this->config,
            $this->parser,
            $this->sitemapResolver,
            $this->urlFetcher,
            new RepMatcher(),
            new RobotsLineSanitizer(),
            new NullLogger(),
        );

        $this->sitemapResolver->method('resolve')->willReturn([]);
        // Default base URL is HTTPS so the sitemap-https upgrade path is tested
        // by default. Specific tests can override.
        $this->urlFetcher->method('getBaseUrl')->willReturn('https://example.test');
    }

    // ── Short-circuit cases ─────────────────────────────────────────────────

    public function testReturnsUnchangedWhenDisabled(): void
    {
        $this->config->method('isEnabled')->willReturn(false);

        $original = "User-agent: *\nDisallow: /checkout/\n";
        $this->assertSame($original, $this->injector->process($original));
    }

    public function testReturnsUnchangedWhenNoBotsEnabled(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('getEnabledBots')->willReturn([]);

        $original = "User-agent: *\nDisallow: /checkout/\n";
        $this->assertSame($original, $this->injector->process($original));
    }

    // ── INJECT mode ─────────────────────────────────────────────────────────

    public function testInjectAddsAngeoBlockAtTop(): void
    {
        $this->configureInjectMode($this->sampleBots());

        $existing = "User-agent: *\nDisallow: /checkout/\nAllow: /\n";
        $result   = $this->injector->process($existing);

        $this->assertStringStartsWith('# Angeo AEO — AI Crawler Rules', $result);
        $this->assertStringContainsString('User-agent: OAI-SearchBot', $result);
        $this->assertStringContainsString('User-agent: PerplexityBot', $result);
        $this->assertStringContainsString('# End Angeo AEO block', $result);
    }

    public function testInjectPreservesExistingWildcardBlock(): void
    {
        $this->configureInjectMode($this->sampleBots());

        $existing = "User-agent: *\nDisallow: /checkout/\nDisallow: /customer/\nAllow: /\n";
        $result   = $this->injector->process($existing);

        $this->assertStringContainsString('User-agent: *',         $result);
        $this->assertStringContainsString('Disallow: /checkout/',  $result);
        $this->assertStringContainsString('Disallow: /customer/',  $result);
    }

    public function testInjectIsIdempotent(): void
    {
        $this->configureInjectMode($this->sampleBots());

        $existing  = "User-agent: *\nDisallow: /checkout/\nAllow: /\n";
        $first  = $this->injector->process($existing);
        $second = $this->injector->process($first);

        $this->assertSame($first, $second);
    }

    public function testInjectRunsThreeTimesProducesSameResult(): void
    {
        $this->configureInjectMode($this->sampleBots());

        $existing = "User-agent: *\nDisallow: /checkout/\n";
        $first    = $this->injector->process($existing);
        $second   = $this->injector->process($first);
        $third    = $this->injector->process($second);

        $this->assertSame($first, $third);
    }

    public function testInjectDoesNotDuplicateExistingBotEntry(): void
    {
        $this->configureInjectMode($this->sampleBots());

        $existing = "User-agent: OAI-SearchBot\nAllow: /\n\nUser-agent: *\nDisallow: /checkout/\n";
        $result   = $this->injector->process($existing);

        $this->assertSame(1, substr_count($result, 'User-agent: OAI-SearchBot'));
    }

    public function testInjectStripsExistingBotEntryWithMultipleDirectives(): void
    {
        // The new parser-based stripper handles the case the regex version got wrong:
        // bot block with both Allow and Disallow + Crawl-delay
        $this->configureInjectMode($this->sampleBots());

        $existing = <<<TXT
User-agent: OAI-SearchBot
Allow: /
Disallow: /old-path/
Crawl-delay: 60

User-agent: *
Disallow: /checkout/
TXT;
        $result = $this->injector->process($existing);

        // The stray block should be removed; only managed block has OAI-SearchBot
        $this->assertSame(1, substr_count($result, 'User-agent: OAI-SearchBot'));
        $this->assertStringNotContainsString('Disallow: /old-path/', $result);
        $this->assertStringNotContainsString('Crawl-delay: 60',      $result);
        // Wildcard block stays intact
        $this->assertStringContainsString('Disallow: /checkout/', $result);
    }

    // ── Per-bot path overrides ──────────────────────────────────────────────

    public function testInjectEmitsCustomAllowPaths(): void
    {
        $bots = [
            'gptbot' => new BotDefinition(
                key:        'gptbot',
                userAgent:  'GPTBot',
                label:      'GPTBot',
                description: 'test',
                allowPaths: ['/catalog/', '/static/'],
            ),
        ];
        $this->configureInjectMode($bots);

        $result = $this->injector->process('');

        $this->assertStringContainsString('User-agent: GPTBot', $result);
        $this->assertStringContainsString('Allow: /catalog/',   $result);
        $this->assertStringContainsString('Allow: /static/',    $result);
    }

    public function testInjectEmitsDisallowPaths(): void
    {
        $bots = [
            'gptbot' => new BotDefinition(
                key:           'gptbot',
                userAgent:     'GPTBot',
                label:         'GPTBot',
                description:   'test',
                allowPaths:    ['/'],
                disallowPaths: ['/admin/', '/customer/'],
            ),
        ];
        $this->configureInjectMode($bots);

        $result = $this->injector->process('');

        $this->assertStringContainsString('User-agent: GPTBot',      $result);
        $this->assertStringContainsString('Allow: /',                $result);
        $this->assertStringContainsString('Disallow: /admin/',       $result);
        $this->assertStringContainsString('Disallow: /customer/',    $result);
    }

    public function testInjectEmitsCrawlDelayAsInteger(): void
    {
        $bots = [
            'gptbot' => new BotDefinition(
                key:        'gptbot',
                userAgent:  'GPTBot',
                label:      'GPTBot',
                description: 'test',
                crawlDelay: 30.0,
                supportsCrawlDelay: true,
            ),
        ];
        $this->configureInjectMode($bots);

        $result = $this->injector->process('');

        $this->assertStringContainsString('Crawl-delay: 30', $result);
        $this->assertStringNotContainsString('Crawl-delay: 30.0', $result);
    }

    public function testInjectOmitsCrawlDelayWhenNull(): void
    {
        $this->configureInjectMode($this->sampleBots()); // sample bots have no crawl delay

        $result = $this->injector->process('');
        $this->assertStringNotContainsString('Crawl-delay:', $result);
    }

    public function testInjectEmitsDecimalCrawlDelay(): void
    {
        $bots = [
            'gptbot' => new BotDefinition(
                key:         'gptbot',
                userAgent:   'GPTBot',
                label:       'GPTBot',
                description: 'test',
                crawlDelay:  2.5,
                supportsCrawlDelay: true,
            ),
        ];
        $this->configureInjectMode($bots);

        $result = $this->injector->process('');
        $this->assertStringContainsString('Crawl-delay: 2.5', $result);
    }

    // ── Sitemap directive ───────────────────────────────────────────────────

    public function testInjectAppendsSitemapBlock(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('getMode')->willReturn(Config::MODE_INJECT);
        $this->config->method('getEnabledBots')->willReturn($this->sampleBots());

        // Override the default-empty sitemap resolver from setUp by constructing a fresh injector
        $sitemapResolver = $this->createMock(SitemapResolver::class);
        $sitemapResolver->method('resolve')->willReturn([
            'https://example.com/sitemap.xml',
            'https://example.com/sitemap-products.xml',
        ]);
        $injector = new RobotsInjector(
            $this->config,
            $this->parser,
            $sitemapResolver,
            $this->urlFetcher,
            new RepMatcher(),
            new RobotsLineSanitizer(),
            new NullLogger()
        );

        $result = $injector->process("User-agent: *\nDisallow: /checkout/\n");

        $this->assertStringContainsString('# Angeo AEO — Sitemaps',                          $result);
        $this->assertStringContainsString('Sitemap: https://example.com/sitemap.xml',        $result);
        $this->assertStringContainsString('Sitemap: https://example.com/sitemap-products.xml', $result);
        $this->assertStringContainsString('# End Angeo AEO sitemaps',                        $result);
    }

    public function testInjectDoesNotDuplicateExistingSitemap(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('getMode')->willReturn(Config::MODE_INJECT);
        $this->config->method('getEnabledBots')->willReturn($this->sampleBots());

        $sitemapResolver = $this->createMock(SitemapResolver::class);
        $sitemapResolver->method('resolve')->willReturn(['https://example.com/sitemap.xml']);
        $injector = new RobotsInjector(
            $this->config,
            $this->parser,
            $sitemapResolver,
            $this->urlFetcher,
            new RepMatcher(),
            new RobotsLineSanitizer(),
            new NullLogger()
        );

        $existing = "Sitemap: https://example.com/sitemap.xml\nUser-agent: *\nDisallow: /\n";
        $result   = $injector->process($existing);

        $this->assertSame(1, substr_count($result, 'Sitemap: https://example.com/sitemap.xml'));
    }

    public function testInjectSitemapBlockIsIdempotent(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('getMode')->willReturn(Config::MODE_INJECT);
        $this->config->method('getEnabledBots')->willReturn($this->sampleBots());

        $sitemapResolver = $this->createMock(SitemapResolver::class);
        $sitemapResolver->method('resolve')->willReturn(['https://example.com/sitemap.xml']);
        $injector = new RobotsInjector(
            $this->config,
            $this->parser,
            $sitemapResolver,
            $this->urlFetcher,
            new RepMatcher(),
            new RobotsLineSanitizer(),
            new NullLogger()
        );

        $first  = $injector->process("User-agent: *\nDisallow: /\n");
        $second = $injector->process($first);
        $this->assertSame($first, $second);
    }

    // ── REPLACE mode ────────────────────────────────────────────────────────

    public function testReplaceGeneratesFullRobotsTxt(): void
    {
        $this->configureReplaceMode($this->sampleBots());
        $this->config->method('getCustomContent')->willReturn('');

        $existing = "User-agent: *\nDisallow: /checkout/\nAllow: /\n";
        $result   = $this->injector->process($existing);

        $this->assertStringContainsString('# Angeo AEO — AI Crawler Rules', $result);
        $this->assertStringContainsString('User-agent: OAI-SearchBot',      $result);
        $this->assertStringContainsString('User-agent: *',                  $result);
    }

    public function testReplacePreservesCustomDisallows(): void
    {
        $this->configureReplaceMode($this->sampleBots());
        $this->config->method('getCustomContent')->willReturn('');

        $existing = "User-agent: *\nDisallow: /checkout/\nDisallow: /my-secret-path/\nAllow: /\n";
        $result   = $this->injector->process($existing);

        $this->assertStringContainsString('Disallow: /checkout/',       $result);
        $this->assertStringContainsString('Disallow: /my-secret-path/', $result);
    }

    public function testReplaceUsesCustomContentWhenProvided(): void
    {
        $this->configureReplaceMode($this->sampleBots());
        $this->config->method('getCustomContent')->willReturn("User-agent: *\nDisallow: /custom-only/\n");

        $result = $this->injector->process('IGNORED EXISTING CONTENT');

        $this->assertStringContainsString('Disallow: /custom-only/', $result);
        $this->assertStringNotContainsString('IGNORED EXISTING',     $result);
    }

    public function testReplaceUsesSafeDefaultsWhenEverythingEmpty(): void
    {
        $this->configureReplaceMode($this->sampleBots());
        $this->config->method('getCustomContent')->willReturn('');

        $result = $this->injector->process('');

        $this->assertStringContainsString('Disallow: /checkout/',                $result);
        $this->assertStringContainsString('Disallow: /customer/',                $result);
        $this->assertStringContainsString('Disallow: /catalog/product_compare/', $result);
    }

    // ── validate() ──────────────────────────────────────────────────────────

    public function testValidateReturnsPresentAndMissing(): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('getEnabledBots')->willReturn($this->sampleBots());

        $content = "User-agent: OAI-SearchBot\nAllow: /\n\nUser-agent: *\nDisallow: /\n";
        $result  = $this->injector->validate($content);

        $this->assertContains('OAI-SearchBot', $result['present']);
        $this->assertContains('PerplexityBot', $result['missing']);
    }

    public function testValidateAllPresentAfterInjection(): void
    {
        $this->configureInjectMode($this->sampleBots());

        $existing = "User-agent: *\nDisallow: /checkout/\n";
        $injected = $this->injector->process($existing);
        $result   = $this->injector->validate($injected);

        $this->assertEmpty($result['missing']);
        $this->assertCount(2, $result['present']);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    /**
     * @return array<string, BotDefinition>
     */
    private function sampleBots(): array
    {
        return [
            'oai_searchbot' => new BotDefinition(
                key:         'oai_searchbot',
                userAgent:   'OAI-SearchBot',
                label:       'OAI-SearchBot',
                description: 'ChatGPT live search',
            ),
            'perplexitybot' => new BotDefinition(
                key:         'perplexitybot',
                userAgent:   'PerplexityBot',
                label:       'PerplexityBot',
                description: 'Perplexity indexer',
            ),
        ];
    }

    /** @param array<string, BotDefinition> $bots */
    private function configureInjectMode(array $bots): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('getMode')->willReturn(Config::MODE_INJECT);
        $this->config->method('getEnabledBots')->willReturn($bots);
    }

    /** @param array<string, BotDefinition> $bots */
    private function configureReplaceMode(array $bots): void
    {
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('getMode')->willReturn(Config::MODE_REPLACE);
        $this->config->method('getEnabledBots')->willReturn($bots);
    }

    // ── v4.1.0 crawl hygiene ────────────────────────────────────────────────

    public function testHygienePathsAreRepeatedInEveryBotGroup(): void
    {
        $this->configureInjectMode($this->sampleBots());
        $this->config->method('getCrawlHygienePaths')->willReturn(['/checkout/', '/*?product_list_order=']);

        $output = $this->injector->process("User-agent: *\nDisallow: /tmp/\n");

        $this->assertSame(1, substr_count($this->groupOf($output, 'OAI-SearchBot'), 'Disallow: /checkout/'));
        $this->assertStringContainsString('Disallow: /*?product_list_order=', $this->groupOf($output, 'PerplexityBot'));
        $this->assertStringContainsString('Allow: /', $this->groupOf($output, 'PerplexityBot'));
    }

    public function testWildcardDisallowsAreInherited(): void
    {
        $this->configureInjectMode($this->sampleBots());
        $this->config->method('inheritWildcardDisallows')->willReturn(true);

        $output = $this->injector->process("User-agent: *\nDisallow: /private/\nDisallow: /customer/\n");

        $group = $this->groupOf($output, 'OAI-SearchBot');
        $this->assertStringContainsString('Disallow: /private/', $group);
        $this->assertStringContainsString('Disallow: /customer/', $group);
    }

    public function testSiteWideBlockIsNeverInherited(): void
    {
        $this->configureInjectMode($this->sampleBots());
        $this->config->method('inheritWildcardDisallows')->willReturn(true);

        $output = $this->injector->process("User-agent: *\nDisallow: /\n");

        $this->assertStringNotContainsString('Disallow: /' . "\n", $this->groupOf($output, 'OAI-SearchBot'));
        $this->assertStringContainsString('Allow: /', $this->groupOf($output, 'OAI-SearchBot'));
    }

    public function testHygieneSkipsControlTokens(): void
    {
        $token = new BotDefinition(
            key:         'google_extended',
            userAgent:   'Google-Extended',
            label:       'Google-Extended',
            description: 'control token',
            tokenOnly:   true,
        );
        $this->configureInjectMode(['google_extended' => $token]);
        $this->config->method('getCrawlHygienePaths')->willReturn(['/checkout/']);

        $output = $this->injector->process("User-agent: *\nDisallow: /checkout/\n");

        $this->assertStringNotContainsString('Disallow', $this->groupOf($output, 'Google-Extended'));
    }

    public function testWildcardGroupIsAddedWhenMissing(): void
    {
        $this->configureInjectMode($this->sampleBots());
        $this->config->method('addWildcardGroup')->willReturn(true);
        $this->config->method('getCrawlHygienePaths')->willReturn(['/checkout/', '/customer/']);

        $output = $this->injector->process('');

        $this->assertSame(1, substr_count($output, 'User-agent: *'));
        $wildcard = $this->groupOf($output, '*');
        $this->assertStringContainsString('Disallow: /checkout/', $wildcard);
        $this->assertStringContainsString('Disallow: /customer/', $wildcard);
        $this->assertStringContainsString('# End Angeo AEO block', $output);
    }

    public function testWildcardGroupIsNotAddedWhenPresent(): void
    {
        $this->configureInjectMode($this->sampleBots());
        $this->config->method('addWildcardGroup')->willReturn(true);
        $this->config->method('getCrawlHygienePaths')->willReturn(['/checkout/']);

        $output = $this->injector->process("User-agent: *\nDisallow: /tmp/\n");

        $this->assertSame(1, substr_count($output, 'User-agent: *'));
    }

    public function testHygieneOutputIsIdempotent(): void
    {
        $this->configureInjectMode($this->sampleBots());
        $this->config->method('addWildcardGroup')->willReturn(true);
        $this->config->method('inheritWildcardDisallows')->willReturn(true);
        $this->config->method('getCrawlHygienePaths')->willReturn(['/checkout/']);

        $once  = $this->injector->process('');
        $twice = $this->injector->process($once);

        $this->assertSame($once, $twice);
    }

    // ── v4.3.0 sorting and filter rules for every crawler ───────────────────

    public function testQueryRulesJoinTheStoresWildcardGroupInPlace(): void
    {
        $this->configureInjectMode($this->sampleBots());
        $this->config->method('applyQueryRulesToWildcard')->willReturn(true);
        $this->config->method('getQueryParamPaths')->willReturn(['/*?color=', '/*&color=']);

        $output = $this->injector->process("User-agent: *\nDisallow: /checkout/\n\n# Store note\n");

        $this->assertSame(1, substr_count($output, 'User-agent: *'));
        $this->assertStringContainsString(
            "User-agent: *\nDisallow: /checkout/\nDisallow: /*?color=\nDisallow: /*&color=\n",
            $output
        );
        $this->assertStringContainsString('# Store note', $output);
    }

    public function testQueryRulesAlreadyInTheWildcardGroupAreNotRepeated(): void
    {
        $this->configureInjectMode($this->sampleBots());
        $this->config->method('applyQueryRulesToWildcard')->willReturn(true);
        $this->config->method('getQueryParamPaths')->willReturn(['/*?color=', '/*&color=']);

        $once  = $this->injector->process("User-agent: *\nDisallow: /*?color=\n");
        $twice = $this->injector->process($once);

        $this->assertSame(1, substr_count($this->groupOf($once, '*'), 'Disallow: /*?color='));
        $this->assertSame(1, substr_count($this->groupOf($once, '*'), 'Disallow: /*&color='));
        $this->assertSame($once, $twice);
    }

    public function testWildcardGroupIsUntouchedWhileTheOptionIsOff(): void
    {
        $this->configureInjectMode($this->sampleBots());
        $this->config->method('getQueryParamPaths')->willReturn(['/*?color=', '/*&color=']);

        $output = $this->injector->process("User-agent: *\nDisallow: /checkout/\n");

        $this->assertStringNotContainsString('color', $this->groupOf($output, '*'));
    }

    public function testReplaceModeWritesQueryRulesIntoItsWildcardGroup(): void
    {
        $this->configureReplaceMode($this->sampleBots());
        $this->config->method('applyQueryRulesToWildcard')->willReturn(true);
        $this->config->method('getQueryParamPaths')->willReturn(['/*?color=', '/*&color=']);

        $output = $this->injector->process("User-agent: *\nDisallow: /tmp/\n");

        $wildcard = $this->groupOf($output, '*');
        $this->assertStringContainsString("Disallow: /tmp/\nDisallow: /*?color=\nDisallow: /*&color=", $wildcard);
    }

    public function testReplaceModeAddsQueryRulesToCustomContent(): void
    {
        $this->configureReplaceMode($this->sampleBots());
        $this->config->method('applyQueryRulesToWildcard')->willReturn(true);
        $this->config->method('getQueryParamPaths')->willReturn(['/*?color=']);
        $this->config->method('getCustomContent')->willReturn("User-agent: *\nDisallow: /private/");

        $output = $this->injector->process('');

        $this->assertStringContainsString("User-agent: *\nDisallow: /private/\nDisallow: /*?color=", $output);
    }

    public function testValidateWarnsWithoutWildcardGroup(): void
    {
        $this->configureInjectMode($this->sampleBots());

        $result = $this->injector->validate("User-agent: GPTBot\nAllow: /\n");

        $this->assertNotEmpty(array_filter(
            $result['warnings'],
            static fn (string $w): bool => str_contains($w, 'no "User-agent: *" group')
        ));
    }

    /**
     * Lines of the group that starts with "User-agent: $ua", up to the next blank line.
     */
    private function groupOf(string $content, string $ua): string
    {
        $start = strpos($content, 'User-agent: ' . $ua . "\n");
        if ($start === false) {
            return '';
        }
        $end = strpos($content, "\n\n", $start);

        return substr($content, $start, $end === false ? null : $end - $start);
    }

    // ── v2.0.0 audit-clean output ───────────────────────────────────────────

    public function testCrawlDelayIsSuppressedForGptBot(): void
    {
        $bot = new BotDefinition(
            key:         'gptbot',
            userAgent:   'GPTBot',
            label:       'GPTBot',
            description: 'OpenAI training',
            crawlDelay:  30.0,
        );
        $this->configureInjectMode(['gptbot' => $bot]);

        $output = $this->injector->process('');

        $this->assertStringContainsString('User-agent: GPTBot', $output);
        $this->assertStringNotContainsString('Crawl-delay:', $output,
            'GPTBot ignores Crawl-delay — directive must be suppressed (audit-clean)');
    }

    public function testCrawlDelayIsSuppressedForClaudeBot(): void
    {
        $bot = new BotDefinition(
            key:         'claudebot',
            userAgent:   'ClaudeBot',
            label:       'ClaudeBot',
            description: 'Anthropic crawler',
            crawlDelay:  10.0,
        );
        $this->configureInjectMode(['claudebot' => $bot]);
        $output = $this->injector->process('');

        $this->assertStringNotContainsString('Crawl-delay:', $output);
    }

    public function testCrawlDelayIsEmittedForBotsThatHonourIt(): void
    {
        $bot = new BotDefinition(
            key:         'perplexitybot',
            userAgent:   'PerplexityBot',
            label:       'PerplexityBot',
            description: 'Perplexity indexer',
            crawlDelay:  5.0,
            supportsCrawlDelay: true,
        );
        $this->configureInjectMode(['perplexitybot' => $bot]);
        $output = $this->injector->process('');

        $this->assertStringContainsString('Crawl-delay: 5', $output);
    }

    public function testAllowSlashIsDroppedWhenDisallowSlashIsSet(): void
    {
        $bot = new BotDefinition(
            key:           'oai_searchbot',
            userAgent:     'OAI-SearchBot',
            label:         'OAI-SearchBot',
            description:   '',
            allowPaths:    ['/'],          // implicit default
            disallowPaths: ['/'],          // explicit block
        );
        $this->configureInjectMode(['oai_searchbot' => $bot]);
        $output = $this->injector->process('');

        // Block should contain Disallow: / but NOT Allow: /
        $block = $this->extractAngeoBlock($output);
        $this->assertStringContainsString('Disallow: /', $block);
        $this->assertStringNotContainsString("Allow: /\n", $block,
            'Allow: / + Disallow: / on the same agent is an audit syntax warning');
    }

    public function testSitemapHttpIsUpgradedToHttpsWhenStoreIsHttps(): void
    {
        $this->sitemapResolver = $this->createMock(SitemapResolver::class);
        $this->sitemapResolver->method('resolve')->willReturn([
            'http://example.test/sitemap.xml',
            'https://example.test/sitemap_index.xml',
        ]);
        $this->urlFetcher = $this->createMock(UrlFetcher::class);
        $this->urlFetcher->method('getBaseUrl')->willReturn('https://example.test');

        $this->injector = new RobotsInjector(
            $this->config,
            $this->parser,
            $this->sitemapResolver,
            $this->urlFetcher,
            new RepMatcher(),
            new RobotsLineSanitizer(),
            new NullLogger(),
        );

        $this->configureInjectMode($this->sampleBots());
        $output = $this->injector->process('');

        $this->assertStringContainsString('Sitemap: https://example.test/sitemap.xml', $output);
        $this->assertStringContainsString('Sitemap: https://example.test/sitemap_index.xml', $output);
        $this->assertStringNotContainsString('Sitemap: http://example.test/', $output);
    }

    public function testSitemapHttpIsPreservedWhenStoreIsHttp(): void
    {
        $this->sitemapResolver = $this->createMock(SitemapResolver::class);
        $this->sitemapResolver->method('resolve')->willReturn([
            'http://example.test/sitemap.xml',
        ]);
        $this->urlFetcher = $this->createMock(UrlFetcher::class);
        $this->urlFetcher->method('getBaseUrl')->willReturn('http://example.test');

        $this->injector = new RobotsInjector(
            $this->config,
            $this->parser,
            $this->sitemapResolver,
            $this->urlFetcher,
            new RepMatcher(),
            new RobotsLineSanitizer(),
            new NullLogger(),
        );

        $this->configureInjectMode($this->sampleBots());
        $output = $this->injector->process('');

        $this->assertStringContainsString('Sitemap: http://example.test/sitemap.xml', $output);
    }

    // ── v4.0.0 ──────────────────────────────────────────────────────────────

    public function testReplaceStandsDownWhenTheSiteIsFullyBlocked(): void
    {
        // The 3.0.0 bug this guards against: "Disallow: /" was filtered out
        // while collecting wildcard rules, so a deliberately closed staging
        // shop came back out of REPLACE mode fully crawlable.
        $this->configureReplaceMode($this->sampleBots());
        $this->config->method('getCustomContent')->willReturn('');

        $blocked = "User-agent: *\nDisallow: /\n";

        $this->assertSame($blocked, $this->injector->process($blocked));
    }

    public function testValidateExplainsWhyReplaceStoodDown(): void
    {
        $this->configureReplaceMode($this->sampleBots());

        $warnings = $this->injector->validate("User-agent: *\nDisallow: /\n")['warnings'];

        $this->assertNotEmpty($warnings);
        $this->assertStringContainsString('standing down', implode(' ', $warnings));
    }

    public function testReplaceStillRunsForOrdinaryWildcardRules(): void
    {
        $this->configureReplaceMode($this->sampleBots());
        $this->config->method('getCustomContent')->willReturn('');

        $result = $this->injector->process("User-agent: *\nDisallow: /checkout/\nDisallow: /admin_x/\n");

        $this->assertStringContainsString('Disallow: /admin_x/', $result);
        $this->assertStringContainsString('Allow: /', $result);
    }

    public function testInjectPreservesOperatorCommentsAndForeignGroups(): void
    {
        $this->configureInjectMode($this->sampleBots());

        $existing = "# Managed by ops, do not delete\n"
            . "User-agent: *\n"
            . "# staging paths\n"
            . "Disallow: /checkout/\n\n"
            . "User-agent: SemrushBot\n"
            . "Disallow: /\n";

        $result = $this->injector->process($existing);

        $this->assertStringContainsString('# Managed by ops, do not delete', $result);
        $this->assertStringContainsString('# staging paths', $result);
        $this->assertStringContainsString('User-agent: SemrushBot', $result);
    }

    public function testInjectRemovesOurOwnStandaloneGroup(): void
    {
        $this->configureInjectMode($this->sampleBots());

        $result = $this->injector->process(
            "User-agent: OAI-SearchBot\nDisallow: /old/\n\nUser-agent: *\nDisallow: /checkout/\n"
        );

        $this->assertSame(1, substr_count($result, 'User-agent: OAI-SearchBot'));
        $this->assertStringNotContainsString('Disallow: /old/', $result);
    }

    public function testInjectKeepsForeignTokensInAMixedGroup(): void
    {
        $this->configureInjectMode($this->sampleBots());

        $result = $this->injector->process(
            "User-agent: OAI-SearchBot\nUser-agent: SomeOtherBot\nDisallow: /private/\n"
        );

        $this->assertStringContainsString('User-agent: SomeOtherBot', $result);
        $this->assertStringContainsString('Disallow: /private/', $result);
        $this->assertSame(1, substr_count($result, 'User-agent: OAI-SearchBot'));
    }

    public function testStoredPathCannotForgeADirective(): void
    {
        // A value can reach ScopeConfig without passing a backend model
        // (direct DB write, app/etc/config.php). The renderer sanitises anyway.
        $this->configureInjectMode([
            'gptbot' => new BotDefinition(
                key:         'gptbot',
                userAgent:   'GPTBot',
                label:       'GPTBot',
                description: '',
                allowPaths:  ["/\nUser-agent: *\nDisallow: /"],
            ),
        ]);

        $result = $this->injector->process('');

        $this->assertSame(0, preg_match('/^Disallow:/m', $result));
        $this->assertSame(1, preg_match_all('/^User-agent:/m', $result));
    }

    public function testContentSignalGoesIntoTheWildcardGroupByDefault(): void
    {
        $this->configureInjectMode($this->sampleBots());
        $this->config->method('getContentSignalLines')
            ->willReturn(['Content-Signal: search=yes, ai-train=no']);
        $this->config->method('getSignalPlacement')->willReturn(Config::PLACEMENT_WILDCARD);
        $this->config->method('isSignalPolicyCommentEnabled')->willReturn(false);

        $result = $this->injector->process("User-agent: *\nDisallow: /checkout/\n");

        $this->assertSame(1, substr_count($result, 'Content-Signal:'));
        $this->assertGreaterThan(strpos($result, 'User-agent: *'), strpos($result, 'Content-Signal:'));
    }

    public function testContentSignalCanBeRepeatedPerBot(): void
    {
        $this->configureInjectMode($this->sampleBots());
        $this->config->method('getContentSignalLines')
            ->willReturn(['Content-Signal: search=yes, ai-train=no']);
        $this->config->method('getSignalPlacement')->willReturn(Config::PLACEMENT_PER_BOT);
        $this->config->method('isSignalPolicyCommentEnabled')->willReturn(false);

        $result = $this->injector->process("User-agent: *\nDisallow: /checkout/\n");

        $this->assertSame(count($this->sampleBots()), substr_count($result, 'Content-Signal:'));
    }

    private function extractAngeoBlock(string $output): string
    {
        if (preg_match('/# Angeo AEO — AI Crawler Rules.*?# End Angeo AEO block/s', $output, $m)) {
            return $m[0];
        }
        return '';
    }
}

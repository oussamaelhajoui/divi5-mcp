<?php
namespace Divi5Mcp\Tests\Wp;

use Divi5Mcp\Wp\CacheService;
use Divi5Mcp\Wp\PreviewLink;
use PHPUnit\Framework\TestCase;

final class CacheServiceTest extends TestCase
{
    public function testSameSite(): void
    {
        $this->assertTrue(CacheService::isSameSite('https://Example.com/a/b?x=1', 'example.com'));
        $this->assertFalse(CacheService::isSameSite('https://evil.test/a', 'example.com'));
        $this->assertFalse(CacheService::isSameSite('https://example.com@evil.test/', 'example.com'));
        $this->assertFalse(CacheService::isSameSite('ftp://example.com/', 'example.com'));
        $this->assertFalse(CacheService::isSameSite('/relative', 'example.com'));
    }

    public function testSiteGroundVerdictNeverClaimsPurged(): void
    {
        $this->assertSame('skipped', CacheService::siteGroundVerdict(false, false));
        $this->assertSame('requested', CacheService::siteGroundVerdict(true, false));
        $this->assertSame('requested', CacheService::siteGroundVerdict(false, true));
        $this->assertSame('requested', CacheService::siteGroundVerdict(true, true));
    }

    public function testReportListsOnlyVerifiedLayersAsPurged(): void
    {
        $r = CacheService::report('post', 'https://example.test/a/', [
            ['layer' => 'siteground_speed_optimizer', 'status' => 'requested'],
            ['layer' => 'divi_static_css', 'status' => 'unavailable'],
            ['layer' => 'wordpress_post_cache', 'status' => 'purged'],
            ['layer' => 'wordpress_object_cache', 'status' => 'skipped'],
            ['layer' => 'x', 'status' => 'failed'],
        ]);
        $this->assertSame(['wordpress_post_cache'], $r['purged']);
        $this->assertSame(['siteground_speed_optimizer'], $r['requested']);
        $this->assertSame(['wordpress_object_cache'], $r['skipped']);
        $this->assertSame(['divi_static_css'], $r['unavailable']);
        $this->assertSame(['x'], $r['failed']);
    }

    public function testStaleUrlWhenAPublishedPageLeavesPublishOrMoves(): void
    {
        $old = 'https://example.test/old/';
        $this->assertSame($old, CacheService::staleUrl('publish', 'draft', $old, 'https://example.test/?p=5'));
        $this->assertSame($old, CacheService::staleUrl('publish', 'trash', $old, $old));
        $this->assertSame($old, CacheService::staleUrl('publish', 'publish', $old, 'https://example.test/new/'));
        $this->assertSame('', CacheService::staleUrl('publish', 'publish', $old, $old));
        $this->assertSame('', CacheService::staleUrl('draft', 'publish', 'https://example.test/?p=5', $old));
        $this->assertSame('', CacheService::staleUrl('publish', 'draft', '', ''));
    }

    public function testBypassParamsAddsPreviewVarOnce(): void
    {
        $once = PreviewLink::bypassParams(['a']);
        $this->assertSame(['a', PreviewLink::QUERY_VAR], $once);
        $this->assertSame($once, PreviewLink::bypassParams($once));
        $this->assertSame([PreviewLink::QUERY_VAR], PreviewLink::bypassParams(null));
    }
}

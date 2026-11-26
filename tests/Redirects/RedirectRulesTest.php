<?php
namespace Divi5Mcp\Tests\Redirects;

use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Redirects\RedirectRules;
use PHPUnit\Framework\TestCase;

final class RedirectRulesTest extends TestCase
{
    const HOME = 'https://example.test';

    private static function row(int $id, string $source, string $targetUrl, string $status = '301'): array
    {
        return ['id' => $id, 'source' => $source, 'target' => $targetUrl, 'status' => $status, 'type' => 'url', 'hits' => 0, 'target_url' => $targetUrl];
    }

    public function testSourceIsNormalisedToWhatThePluginStores(): void
    {
        $this->assertSame('old-page', RedirectRules::source('/old-page/'));
        $this->assertSame('old-page', RedirectRules::source('old-page'));
        $this->assertSame('a/b/c', RedirectRules::source('/a///b/c//'));
        $this->assertSame('Old/Page', RedirectRules::source(' /Old/Page '));
        $this->assertSame('café/menu', RedirectRules::source('/caf%C3%A9/menu'));
        $this->assertSame('shop?cat=5', RedirectRules::source('/shop/?cat=5'));
    }

    public function sourceRefusals(): array
    {
        return [
            'empty' => ['', 'must be a path'],
            'not a string' => [12, 'must be a path'],
            'front page' => ['/', 'front page'],
            'front page with query' => ['/?', 'front page'],
            'full url' => ['https://example.test/old', 'without scheme and host'],
            'scheme only' => ['javascript:alert(1)', 'without scheme and host'],
            'protocol relative' => ['//evil.test/old', 'without scheme and host'],
            'backslash' => ['/old\\page', 'backslash'],
            'fragment' => ['/old#part', '"#"'],
            'space' => ['/old page', 'cannot match'],
            'encoded space' => ['/old%20page', 'cannot match'],
            'double encoded' => ['/old%2520page', 'cannot match'],
            'tag' => ['/old<script>', 'cannot match'],
            'entity' => ['/old&amp;new', 'cannot match'],
            'dot dot' => ['/a/../wp-admin', '".."'],
            'wp-admin' => ['/wp-admin', 'belong to WordPress'],
            'wp-admin deep' => ['/WP-Admin/options.php', 'belong to WordPress'],
            'wp-login' => ['wp-login.php', 'belong to WordPress'],
            'wp-login query' => ['/wp-login.php?action=logout', 'belong to WordPress'],
            'wp-json' => ['/wp-json/wp/v2/posts', 'belong to WordPress'],
            'wp-content' => ['/wp-content/uploads/a.png', 'belong to WordPress'],
            'index.php rest' => ['/index.php/wp-json/x', 'belong to WordPress'],
            'rest_route' => ['/page?rest_route=/divi5-mcp/v1/mcp', 'rest_route'],
            'too long' => ['/' . str_repeat('a', 1001), 'too long'],
        ];
    }

    /** @dataProvider sourceRefusals */
    public function testSourceRefusals($input, string $needle): void
    {
        try {
            RedirectRules::source($input);
            $this->fail('accepted');
        } catch (ToolException $e) {
            $this->assertStringContainsString($needle, $e->getMessage());
        }
    }

    public function testCustomRestPrefixAndMcpEndpointAreProtected(): void
    {
        $protected = ['api', 'api/divi5-mcp/v1/mcp', 'api/divi5-mcp/v1'];
        foreach (['/api', '/API/divi5-mcp/v1/mcp/', '/api/wp/v2'] as $source) {
            $this->assertNotNull(RedirectRules::protectedReason(ltrim($source, '/'), $protected), $source);
        }
        $this->assertNull(RedirectRules::protectedReason('apiary', $protected));
        $this->assertNull(RedirectRules::protectedReason('about/api', $protected));
        $this->expectException(ToolException::class);
        RedirectRules::source('/api/divi5-mcp/v1/mcp', $protected);
    }

    public function testTarget(): void
    {
        $this->assertSame(['type' => 'post', 'value' => '42'], RedirectRules::target(42));
        $this->assertSame(['type' => 'post', 'value' => '42'], RedirectRules::target(' 42 '));
        $this->assertSame(['type' => 'url', 'value' => 'https://example.test/new/'], RedirectRules::target('https://example.test/new/'));
        $this->assertSame(['type' => 'url', 'value' => 'http://other.test/a?b=1#c'], RedirectRules::target(' http://other.test/a?b=1#c '));
        $this->assertSame(['type' => 'url', 'value' => 'https://example.test/café'], RedirectRules::target('https://example.test/caf%C3%A9'));
    }

    public function targetRefusals(): array
    {
        return [
            'empty' => [''],
            'zero' => [0],
            'array' => [['x']],
            'relative' => ['/new-page'],
            'no scheme' => ['example.test/new'],
            'javascript' => ['javascript:alert(1)'],
            'data' => ['data:text/html,x'],
            'ftp' => ['ftp://example.test/x'],
            'protocol relative' => ['//example.test/x'],
            'credentials' => ['https://user:pass@example.test/'],
            'space' => ['https://example.test/a b'],
            'plus becomes space' => ['https://example.test/?q=a+b'],
            'header injection' => ["https://example.test/\r\nSet-Cookie: x=1"],
            'encoded newline' => ['https://example.test/%0d%0aX: y'],
            'double encoded' => ['https://example.test/a%2520b'],
            'entity' => ['https://example.test/?a=1&amp;b=2'],
            'quote' => ['https://example.test/"onmouseover="x'],
            'too long' => ['https://example.test/' . str_repeat('a', 1000)],
        ];
    }

    /** @dataProvider targetRefusals */
    public function testTargetRefusals($input): void
    {
        $this->expectException(ToolException::class);
        RedirectRules::target($input);
    }

    public function testStatus(): void
    {
        $this->assertSame('301', RedirectRules::status(null));
        $this->assertSame('302', RedirectRules::status(302));
        $this->assertSame('307', RedirectRules::status('307'));
        $this->assertSame('inactive', RedirectRules::status('Inactive'));
        $this->assertSame('inactive', RedirectRules::status('off'));
        foreach ([308, 303, 200, 404, '410', true, 'on'] as $bad) {
            try {
                RedirectRules::status($bad);
                $this->fail('accepted ' . var_export($bad, true));
            } catch (ToolException $e) {
                $this->assertStringContainsString('301', $e->getMessage());
            }
        }
    }

    public function testKeysMatchLikeThePlugin(): void
    {
        $this->assertSame('old-page', RedirectRules::key('Old-Page/'));
        $this->assertSame('old page', RedirectRules::key('old%20page'));
        $this->assertSame('old-page', RedirectRules::requestKey('https://EXAMPLE.test/Old-Page/', self::HOME));
        $this->assertSame('a?b=1', RedirectRules::requestKey('https://example.test/a?b=1#frag', self::HOME));
        $this->assertSame('', RedirectRules::requestKey('https://example.test', self::HOME));
        $this->assertNull(RedirectRules::requestKey('https://other.test/old-page', self::HOME));
        $this->assertNull(RedirectRules::requestKey('https://example.test:8080/old-page', self::HOME));
        $this->assertNull(RedirectRules::requestKey('/old-page', self::HOME));
        // A site in a subdirectory: sources are relative to the site address.
        $this->assertSame('old', RedirectRules::requestKey('https://example.test/blog/old/', 'https://example.test/blog'));
        $this->assertNull(RedirectRules::requestKey('https://example.test/shop/old/', 'https://example.test/blog'));
        $this->assertNull(RedirectRules::requestKey('https://example.test/blogger', 'https://example.test/blog'));
        $this->assertTrue(RedirectRules::isExternal('https://other.test/', self::HOME));
        $this->assertFalse(RedirectRules::isExternal('http://Example.test/x', self::HOME));
    }

    public function testProblemsSelfChainLoopDuplicate(): void
    {
        $rows = [
            self::row(1, 'a', 'https://example.test/b/'),
            self::row(2, 'b', 'https://example.test/c'),
            self::row(3, 'c', 'https://other.test/final'),
            self::row(4, 'x', 'https://example.test/y'),
            self::row(5, 'y', 'https://example.test/X/'),
            self::row(6, 'self', 'https://example.test/SELF/'),
            self::row(7, 'dup', 'https://example.test/one'),
            self::row(8, 'Dup/', 'https://example.test/two'),
            self::row(9, 'off', 'https://example.test/a', 'inactive'),
            self::row(10, 'fine', 'https://example.test/landing'),
        ];
        $p = RedirectRules::problems($rows, self::HOME);
        $codes = static function (array $list): array {
            return array_column($list, 'code');
        };
        $this->assertSame(['chain'], $codes($p[1]));
        $this->assertSame('https://other.test/final', $p[1][0]['final_target']);
        $this->assertSame(['/a', 'https://example.test/b/', 'https://example.test/c', 'https://other.test/final'], $p[1][0]['path']);
        $this->assertSame(['chain'], $codes($p[2]));
        $this->assertSame([], $p[3]);
        $this->assertSame(['loop'], $codes($p[4]));
        $this->assertSame(['loop'], $codes($p[5]));
        $this->assertSame(['same_as_target'], $codes($p[6]));
        $this->assertSame(['duplicate_source'], $codes($p[7]));
        $this->assertStringContainsString('Redirect 8 is used', $p[7][0]['detail']);
        $this->assertStringContainsString('This one is used', $p[8][0]['detail']);
        $this->assertSame([], $p[9], 'an inactive row takes no part in chains');
        $this->assertSame([], $p[10]);
    }

    public function testALongLoopStopsAndIsReported(): void
    {
        $rows = [];
        for ($i = 1; $i <= 30; $i++) {
            $rows[] = self::row($i, 'p' . $i, 'https://example.test/p' . ($i % 30 + 1));
        }
        $p = RedirectRules::problems($rows, self::HOME);
        $this->assertContains($p[1][0]['code'], ['chain', 'loop']);
        $this->assertLessThanOrEqual(RedirectRules::MAX_HOPS + 2, count($p[1][0]['path']));
    }

    public function testChangeErrors(): void
    {
        $before = [self::row(1, 'a', 'https://example.test/b'), self::row(2, 'old', 'https://other.test/x')];
        // Fine: a new, unrelated redirect.
        $this->assertSame([], RedirectRules::changeErrors($before, array_merge($before, [self::row(3, 'c', 'https://example.test/d')]), [3], self::HOME));
        // The new target is itself redirected: offer the final target.
        $errors = RedirectRules::changeErrors($before, array_merge($before, [self::row(3, 'c', 'https://example.test/old/')]), [3], self::HOME);
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('Use the final target instead: "https://other.test/x"', $errors[0]);
        // The new source is the target of an existing redirect: that one would become a chain.
        $errors = RedirectRules::changeErrors($before, array_merge($before, [self::row(3, 'b', 'https://example.test/z')]), [3], self::HOME);
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('Existing redirect 1', $errors[0]);
        $this->assertStringContainsString('https://example.test/z', $errors[0]);
        // A loop.
        $errors = RedirectRules::changeErrors($before, array_merge($before, [self::row(3, 'b', 'https://example.test/A/')]), [3], self::HOME);
        $this->assertNotSame([], $errors);
        $this->assertStringContainsString('loop', implode(' ', $errors));
        // Source equals target.
        $errors = RedirectRules::changeErrors($before, array_merge($before, [self::row(3, 'same', 'https://example.test/same/')]), [3], self::HOME);
        $this->assertStringContainsString('same address', $errors[0]);
        // A duplicate source, also in another letter case.
        $errors = RedirectRules::changeErrors($before, array_merge($before, [self::row(3, 'OLD', 'https://example.test/q')]), [3], self::HOME);
        $this->assertStringContainsString('already exists (id 2)', $errors[0]);
        // An inactive row may point anywhere.
        $this->assertSame([], RedirectRules::changeErrors($before, array_merge($before, [self::row(3, 'c', 'https://example.test/old', 'inactive')]), [3], self::HOME));
        // Problems that were there before and are not touched do not block an unrelated change.
        $messy = [self::row(1, 'a', 'https://example.test/b'), self::row(2, 'b', 'https://example.test/c'), self::row(3, 'l1', 'https://example.test/l2'), self::row(4, 'l2', 'https://example.test/l1')];
        $this->assertSame([], RedirectRules::changeErrors($messy, array_merge($messy, [self::row(5, 'new', 'https://example.test/landing')]), [5], self::HOME));
        // Fixing a chain by pointing the first row at the final target is allowed.
        $fixed = $messy;
        $fixed[0] = self::row(1, 'a', 'https://example.test/c');
        $this->assertSame([], RedirectRules::changeErrors($messy, $fixed, [1], self::HOME));
    }

    public function testHashIgnoresHitCountersAndOrder(): void
    {
        $a = [['id' => 1, 'url_from' => 'a', 'url_to' => 'https://x.test/', 'status' => '301', 'type' => 'url', 'count' => 3], ['id' => 2, 'url_from' => 'b', 'url_to' => '5', 'status' => '302', 'type' => 'post', 'count' => 0]];
        $b = array_reverse($a);
        $b[1]['count'] = 99;
        $this->assertSame(RedirectRules::hash($a), RedirectRules::hash($b));
        $b[1]['status'] = 'inactive';
        $this->assertNotSame(RedirectRules::hash($a), RedirectRules::hash($b));
        $this->assertSame(16, strlen(RedirectRules::hash([])));
    }

    public function testRestorePlan(): void
    {
        $raw = static function (int $id, string $from, string $to, string $status = '301', int $count = 0): array {
            return ['id' => $id, 'url_from' => $from, 'url_to' => $to, 'status' => $status, 'type' => is_numeric($to) ? 'post' : 'url', 'count' => $count];
        };
        $snapshot = [$raw(1, 'a', 'https://x.test/a', '301', 4), $raw(2, 'b', '12', '302', 7), $raw(3, 'c', 'https://x.test/c')];
        $current = [$raw(1, 'a', 'https://x.test/a', '301', 9), $raw(2, 'b', 'https://x.test/changed', '301', 8), $raw(5, 'new', 'https://x.test/new')];
        $plan = RedirectRules::restorePlan($current, $snapshot);
        $this->assertSame([5], $plan['delete']);
        $this->assertSame(1, $plan['unchanged'], 'row 1 only differs in its hit counter');
        $this->assertSame([['id' => 2, 'url_from' => 'b', 'url_to' => '12', 'status' => '302', 'type' => 'post']], $plan['update'], 'the current hit counter is kept');
        $this->assertSame([['id' => 3, 'url_from' => 'c', 'url_to' => 'https://x.test/c', 'status' => '301', 'type' => 'url', 'count' => 0]], $plan['insert']);
        // Applying the plan gives the snapshot; a second plan is empty.
        $applied = [$raw(1, 'a', 'https://x.test/a', '301', 9), $raw(2, 'b', '12', '302', 8), $raw(3, 'c', 'https://x.test/c')];
        $again = RedirectRules::restorePlan($applied, $snapshot);
        $this->assertSame([[], [], [], 3], [$again['delete'], $again['insert'], $again['update'], $again['unchanged']]);
        // An empty snapshot empties the table; malformed snapshot rows are ignored.
        $this->assertSame([1, 2, 5], RedirectRules::restorePlan($current, [])['delete']);
        $this->assertSame([], RedirectRules::restorePlan([], [['id' => 0, 'url_from' => 'x'], ['url_from' => 'y']])['insert']);
    }

    public function testLog404GroupsPathsAndDropsVisitorData(): void
    {
        $log = [
            ['timestamp' => 300, 'url' => '/old-page/?email=jan@example.test', 'user_agent' => 'Mozilla/5.0 secret'],
            ['timestamp' => 200, 'url' => '/old-page/', 'user_agent' => 'Bot'],
            ['timestamp' => 100, 'url' => '/other', 'user_agent' => 'Bot'],
            'garbage',
            ['timestamp' => 1],
        ];
        $out = RedirectRules::log404($log);
        $this->assertSame([
            ['path' => '/old-page/', 'count' => 2, 'last_seen' => 300, 'had_query' => true],
            ['path' => '/other', 'count' => 1, 'last_seen' => 100, 'had_query' => false],
        ], $out);
        $this->assertStringNotContainsString('jan@', json_encode($out));
        $this->assertStringNotContainsString('Mozilla', json_encode($out));
        $this->assertSame([], RedirectRules::log404('not an array'));
    }

    public function testSuggestionsOnlyFromRealMatches(): void
    {
        $pages = [
            ['id' => 10, 'slug' => 'badkamer-renovatie', 'path' => 'diensten/badkamer-renovatie'],
            ['id' => 11, 'slug' => 'contact', 'path' => 'contact'],
            ['id' => 12, 'slug' => 'team', 'path' => 'over-ons/team'],
            ['id' => 13, 'slug' => 'team', 'path' => 'vacatures/team'],
        ];
        $log = [
            ['path' => '/badkamer-renovatie/', 'count' => 5],          // moved page: exact slug
            ['path' => '/diensten/badkamer-renovaties', 'count' => 2],  // one character off
            ['path' => '/team', 'count' => 9],                          // two pages have this slug: no guess
            ['path' => '/contact', 'count' => 1],                       // a live page
            ['path' => '/wp-login.php', 'count' => 50],                 // protected
            ['path' => '/.env', 'count' => 50],                         // probing
            ['path' => '/images/logo.png', 'count' => 3],               // a file
            ['path' => '/iets-heel-anders', 'count' => 4],              // nothing like it
            ['path' => '/kontakt', 'count' => 4],                       // close, but a redirect exists
        ];
        $out = RedirectRules::suggestions($log, $pages, ['kontakt']);
        $this->assertSame(['/badkamer-renovatie', '/diensten/badkamer-renovaties'], array_column($out, 'source'));
        $this->assertSame([10, 10], array_column($out, 'target_post_id'));
        $this->assertSame(['high', 'medium'], array_column($out, 'confidence'));
        $this->assertSame('/diensten/badkamer-renovatie', $out[0]['target_path']);
    }
}

<?php
namespace Divi5Mcp\Tests\OAuth;

use Divi5Mcp\OAuth\IpRules;
use Divi5Mcp\OAuth\ResourceUri;
use PHPUnit\Framework\TestCase;

final class ResourceUriTest extends TestCase
{
    const MCP = 'https://site.example/wp-json/divi5-mcp/v1/mcp';

    /** @dataProvider sameForms */
    public function testSameResource(string $other): void
    {
        $this->assertTrue(ResourceUri::same(self::MCP, $other), $other);
    }

    public function sameForms(): array
    {
        return [
            [self::MCP],
            ['https://site.example/wp-json/divi5-mcp/v1/mcp/'],
            ['HTTPS://SITE.EXAMPLE/wp-json/divi5-mcp/v1/mcp'],
            ['https://site.example:443/wp-json/divi5-mcp/v1/mcp'],
        ];
    }

    /** @dataProvider otherResources */
    public function testOtherResource(string $other): void
    {
        $this->assertFalse(ResourceUri::same(self::MCP, $other), $other);
    }

    public function otherResources(): array
    {
        return [
            'another site' => ['https://other.example/wp-json/divi5-mcp/v1/mcp'],
            'a subdomain' => ['https://www.site.example/wp-json/divi5-mcp/v1/mcp'],
            'http' => ['http://site.example/wp-json/divi5-mcp/v1/mcp'],
            'another port' => ['https://site.example:8443/wp-json/divi5-mcp/v1/mcp'],
            'the site root' => ['https://site.example'],
            'a parent path' => ['https://site.example/wp-json'],
            'a longer path' => ['https://site.example/wp-json/divi5-mcp/v1/mcp/x'],
            'another case in the path' => ['https://site.example/wp-json/divi5-mcp/v1/MCP'],
            'a query' => ['https://site.example/wp-json/divi5-mcp/v1/mcp?x=1'],
            'a fragment' => ['https://site.example/wp-json/divi5-mcp/v1/mcp#x'],
            'userinfo' => ['https://site.example@evil.example/wp-json/divi5-mcp/v1/mcp'],
            'empty' => [''],
            'not a url' => ['mcp'],
            'another scheme' => ['ftp://site.example/wp-json/divi5-mcp/v1/mcp'],
            'whitespace' => ['https://site.example/wp-json/divi5-mcp/v1/mcp '],
        ];
    }

    public function testCanonical(): void
    {
        $this->assertSame('http://localhost:8089/wp-json/divi5-mcp/v1/mcp', ResourceUri::canonical('http://LocalHost:8089/wp-json/divi5-mcp/v1/mcp/'));
        $this->assertSame('http://site.example', ResourceUri::canonical('http://site.example:80/'));
        $this->assertNull(ResourceUri::canonical('https://site.example/x#frag'));
        $this->assertNull(ResourceUri::canonical('https://user:pw@site.example/x'));
    }

    public function testServerProblem(): void
    {
        $this->assertNull(ResourceUri::serverProblem(self::MCP));
        $this->assertNull(ResourceUri::serverProblem('https://site.example/blog/index.php/wp-json/divi5-mcp/v1/mcp'));
        $this->assertNull(ResourceUri::serverProblem('http://localhost:8089/wp-json/divi5-mcp/v1/mcp'), 'local development');
        $this->assertNull(ResourceUri::serverProblem('http://127.0.0.1/wp-json/divi5-mcp/v1/mcp'));
        $this->assertNull(ResourceUri::serverProblem('http://shop.localhost/wp-json/divi5-mcp/v1/mcp'));
        $this->assertSame('no https', ResourceUri::serverProblem('http://site.example/wp-json/divi5-mcp/v1/mcp'));
        $this->assertSame('no https', ResourceUri::serverProblem('http://localhost.example/wp-json/divi5-mcp/v1/mcp'));
        $this->assertSame('no https', ResourceUri::serverProblem('http://192.168.1.5/wp-json/divi5-mcp/v1/mcp'));
        $this->assertSame('plain permalinks', ResourceUri::serverProblem('https://site.example/index.php?rest_route=/divi5-mcp/v1/mcp'));
        $this->assertSame('unusable site address', ResourceUri::serverProblem('site.example/wp-json'));
    }

    /** @dataProvider internalAddresses */
    public function testInternalAddressesAreNotPublic(string $ip): void
    {
        $this->assertFalse(IpRules::isPublicV4($ip), $ip);
        $this->assertNull(IpRules::pick([$ip]));
        $this->assertNull(IpRules::pick(['93.184.216.34', $ip]), 'one internal address among public ones refuses the name');
    }

    public function internalAddresses(): array
    {
        return [
            ['127.0.0.1'], ['127.255.255.254'], ['10.0.0.1'], ['10.255.255.255'], ['172.16.0.1'], ['172.31.255.255'],
            ['192.168.0.1'], ['169.254.169.254'], ['100.64.0.1'], ['100.127.255.255'], ['0.0.0.0'], ['0.1.2.3'],
            ['192.0.0.8'], ['192.0.2.1'], ['198.18.0.1'], ['198.19.255.255'], ['198.51.100.7'], ['203.0.113.9'],
            ['224.0.0.1'], ['239.255.255.255'], ['240.0.0.1'], ['255.255.255.255'],
            ['::1'], ['fe80::1'], ['2001:db8::1'], ['not an ip'], [''], ['1.2.3'], ['1.2.3.4.5'], ['012.1.1.1'],
        ];
    }

    public function testPublicAddresses(): void
    {
        foreach (['93.184.216.34', '8.8.8.8', '160.79.104.10', '172.32.0.1', '100.128.0.1', '198.20.0.1', '223.255.255.254'] as $ip) {
            $this->assertTrue(IpRules::isPublicV4($ip), $ip);
        }
        $this->assertSame('93.184.216.34', IpRules::pick(['93.184.216.34', '8.8.8.8']));
        $this->assertNull(IpRules::pick([]));
        $this->assertNull(IpRules::pick(false), 'a name that does not resolve');
        $this->assertNull(IpRules::pick('93.184.216.34'));
        $this->assertNull(IpRules::pick([['93.184.216.34']]));
    }
}

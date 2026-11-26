<?php
namespace Divi5Mcp\Tests\Wp;

use Divi5Mcp\Wp\PreviewLink;
use PHPUnit\Framework\TestCase;

final class PreviewLinkTest extends TestCase
{
    private function token(): string
    {
        return bin2hex(random_bytes(32));
    }

    public function testKeyUsesPrefixAndSixteenHashCharacters(): void
    {
        $token = $this->token();
        $key = PreviewLink::keyFor($token);
        $this->assertSame('divi5_mcp_pv_' . substr(hash('sha256', $token), 0, 16), $key);
        $this->assertStringNotContainsString(substr($token, 0, 16), $key);
    }

    public function testRecordIsValidOnlyForItsTokenBeforeExpiry(): void
    {
        $token = $this->token();
        $record = ['post_id' => 42, 'expires' => 2000, 'hash' => PreviewLink::hashOf($token)];

        $this->assertSame(42, PreviewLink::postIdFrom($record, $token, 1999));
        $this->assertSame(0, PreviewLink::postIdFrom($record, $token, 2000));
        $this->assertSame(0, PreviewLink::postIdFrom($record, $this->token(), 1000));
        $this->assertSame(0, PreviewLink::postIdFrom(false, $token, 1000));
        $this->assertSame(0, PreviewLink::postIdFrom(['post_id' => 1], $token, 1000));
        $this->assertSame(0, PreviewLink::postIdFrom($record, 'not-a-token', 1000));
    }

    public function testWellFormedToken(): void
    {
        $this->assertTrue(PreviewLink::isWellFormed($this->token()));
        $this->assertFalse(PreviewLink::isWellFormed(strtoupper($this->token())));
        $this->assertFalse(PreviewLink::isWellFormed('abc'));
    }

    public function testHeadersCarryNoIndexNoStoreAndNoReferrer(): void
    {
        $headers = PreviewLink::headers(['X-Other' => '1']);
        $this->assertSame('noindex, nofollow', $headers['X-Robots-Tag']);
        $this->assertSame('no-store, private', $headers['Cache-Control']);
        $this->assertSame('no-referrer', $headers['Referrer-Policy']);
        $this->assertSame('1', $headers['X-Other']);
    }

    public function testPreviewLinkNeverWritesPostsOrTheDatabase(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../../divi5-mcp/src/Wp/PreviewLink.php');
        foreach (['wp_update_post', 'wp_insert_post', '$wpdb', 'update_post_meta(','wp_publish_post', 'wp_set_post'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $source, $forbidden);
        }
    }
}

<?php
namespace Divi5Mcp\Tests\ThemeBuilder;

use Divi5Mcp\ThemeBuilder\Conditions;
use PHPUnit\Framework\TestCase;

final class ConditionsTest extends TestCase
{
    /** @dataProvider valid */
    public function testParsesEveryForm(string $condition, string $kind, ?int $priority): void
    {
        $c = Conditions::parse($condition);
        $this->assertNotNull($c, $condition);
        $this->assertSame($kind, $c['kind']);
        $this->assertSame($priority, $c['priority']);
    }

    public function valid(): array
    {
        return [
            ['homepage', 'homepage', 110],
            ['singular:post_type:page:id:2591', 'post_id', 100],
            ['singular:post_type:page:children:id:10', 'post_children', 90],
            ['singular:taxonomy:category:term:id:5', 'post_with_term', 80],
            ['archive:taxonomy:category:term:id:5', 'term_archive', 75],
            ['singular:post_type:page:all', 'post_type_all', 70],
            ['archive:taxonomy:post_tag:all', 'taxonomy_archive_all', 70],
            ['archive:post_type:post', 'post_type_archive', 60],
            ['archive:user:id:1', 'author_id', 55],
            ['archive:user:role:editor', 'author_role', 53],
            ['archive:user:all', 'author_all', 50],
            ['archive:date:all', 'date_archive', 40],
            ['archive:all', 'archive_all', 30],
            ['search', 'search', 1],
            ['404', '404', 1],
            ['woocommerce:shop', 'woocommerce', null],
        ];
    }

    /** @dataProvider invalid */
    public function testRejectsMalformed(string $condition): void
    {
        $this->assertNull(Conditions::parse($condition));
        $this->assertStringContainsString('Unknown condition', (string) Conditions::validate($condition, null));
        $this->assertStringContainsString('describe_conditions', (string) Conditions::validate($condition, null));
    }

    public function invalid(): array
    {
        return [[''], ['all'], ['singular:post_type:page:id:'], ['singular:post_type:page:id:0'], ['singular:post_type:page:id:abc'],
            ['singular:post_type:page:id:5:x'], ['archive'], ['archive:taxonomy:category:term:id:'], ['woocommerce:basket'],
            ['singular:post_type:pa ge:all'], ['singular:taxonomy:category:all'], ['homepage:'], ['Homepage'],
            ["singular:post_type:page:id:5\n"], ["singular:post_type:page\n:all"], ["archive:user:role:editor\n"]];
    }

    public function testParsedFields(): void
    {
        $c = Conditions::parse('singular:post_type:page:children:id:10');
        $this->assertSame('page', $c['post_type']);
        $this->assertSame(10, $c['object_id']);
        $c = Conditions::parse('archive:taxonomy:category:term:id:5');
        $this->assertSame('category', $c['taxonomy']);
        $this->assertSame(5, $c['object_id']);
        $this->assertSame('editor', Conditions::parse('archive:user:role:editor')['role']);
    }

    public function testValidatesAgainstTheSite(): void
    {
        $ctx = new FakeConditionContext();
        foreach (['homepage', 'singular:post_type:page:id:2591', 'singular:post_type:page:children:id:10', 'singular:post_type:post:all',
            'archive:post_type:post', 'singular:taxonomy:category:term:id:5', 'archive:taxonomy:category:all', 'archive:user:id:1',
            'archive:user:role:editor', 'search', '404', 'archive:all'] as $ok) {
            $this->assertNull(Conditions::validate($ok, $ctx), $ok);
        }
        $cases = [
            'singular:post_type:page:id:999' => 'no page with ID 999',
            'singular:post_type:product:all' => 'not registered',
            'singular:post_type:post:children:id:20' => 'not hierarchical',
            'archive:post_type:page' => 'has no archive',
            'singular:taxonomy:category:term:id:6' => 'no term with ID 6',
            'archive:taxonomy:genre:all' => 'taxonomy "genre" is not registered',
            'archive:user:id:7' => 'no user with ID 7',
            'archive:user:role:pirate' => 'role "pirate" does not exist',
            'woocommerce:cart' => 'needs WooCommerce',
        ];
        foreach ($cases as $condition => $needle) {
            $this->assertStringContainsString($needle, (string) Conditions::validate($condition, $ctx), $condition);
        }
        $ctx->woo = true;
        $this->assertNull(Conditions::validate('woocommerce:cart', $ctx));
    }

    public function testExplains(): void
    {
        $ctx = new FakeConditionContext();
        $this->assertSame('Only the page "Binnenkort" (ID 2591).', Conditions::explain('singular:post_type:page:id:2591', $ctx));
        $this->assertSame('Only the page (ID 2591).', Conditions::explain('singular:post_type:page:id:2591'));
        $this->assertStringContainsString('not found', Conditions::explain('singular:post_type:page:id:3', $ctx));
        $this->assertStringContainsString('not the page itself', Conditions::explain('singular:post_type:page:children:id:10', $ctx));
        $this->assertSame('The blog (posts page).', Conditions::explain('archive:post_type:post'));
        $this->assertSame('Every single page (including a static front page).', Conditions::explain('singular:post_type:page:all'));
        $this->assertStringContainsString('"News"', Conditions::explain('archive:taxonomy:category:term:id:5', $ctx));
        $this->assertSame('The 404 page.', Conditions::explain('404'));
        $this->assertStringContainsString('never matches', Conditions::explain('nonsense'));
        foreach (Conditions::VOCABULARY as $entry) {
            $this->assertNotNull(Conditions::parse($entry['example']), $entry['example']);
            $this->assertNotSame('', Conditions::explain($entry['example']));
        }
    }

    public function testCovers(): void
    {
        $this->assertTrue(Conditions::covers('singular:post_type:page:all', 'singular:post_type:page:id:5'));
        $this->assertFalse(Conditions::covers('singular:post_type:post:all', 'singular:post_type:page:id:5'));
        $this->assertTrue(Conditions::covers('archive:all', 'archive:date:all'));
        $this->assertTrue(Conditions::covers('archive:taxonomy:category:all', 'archive:taxonomy:category:term:id:5'));
        $this->assertFalse(Conditions::covers('homepage', 'homepage'));
        $this->assertFalse(Conditions::covers('archive:all', 'search'));
    }
}

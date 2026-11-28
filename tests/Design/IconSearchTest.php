<?php
namespace Divi5Mcp\Tests\Design;

use Divi5Mcp\Design\IconSearch;
use PHPUnit\Framework\TestCase;

final class IconSearchTest extends TestCase
{
    /** Rows in the shape of Divi's iconList.json. */
    private const ROWS = [
        ['searchTerms' => 'arrow up direction previous collapse', 'unicode' => '&#x21;', 'name' => 'Arrow Up', 'styles' => ['divi', 'line'], 'fontWeight' => 400, 'decodedUnicode' => '!'],
        ['searchTerms' => 'arrow right direction next forward', 'unicode' => '&#x24;', 'name' => 'Arrow Right', 'styles' => ['divi', 'line'], 'fontWeight' => 400],
        ['searchTerms' => 'call telephone contact', 'unicode' => '&#xe090;', 'name' => 'Phone', 'styles' => ['divi', 'solid'], 'fontWeight' => 400],
        ['searchTerms' => 'call mobile telephone', 'unicode' => '&#xf095;', 'name' => 'Phone', 'styles' => ['fa', 'solid'], 'fontWeight' => 900],
        ['searchTerms' => 'smartphone mobile cell', 'unicode' => '&#xf3cd;', 'name' => 'Mobile Alt', 'styles' => ['fa', 'solid'], 'fontWeight' => 900],
        ['searchTerms' => 'headphones audio', 'unicode' => '&#xf025;', 'name' => 'Headphones', 'styles' => ['fa', 'solid'], 'fontWeight' => 900],
        ['broken' => true],
    ];

    private function catalog(): array
    {
        $catalog = IconSearch::builtinCatalog(self::ROWS);
        // what the Icon Manager adds: an uploaded font, its glyphs and two collections
        $catalog['assets'][] = ['id' => 'divi-custom-55', 'attachmentId' => 55, 'kind' => 'svg', 'url' => 'https://x.test/a.svg', 'family' => 'DiviCustom55'];
        $catalog['icons'][] = ['id' => 'divi-custom-55:400:&#xe900;', 'assetId' => 'divi-custom-55', 'weight' => '400', 'unicode' => '&#xe900;', 'name' => 'Brand Phone', 'searchTerms' => 'logo call'];
        $catalog['icons'][] = ['id' => 'divi-custom-55:400:&#xe901;', 'assetId' => 'divi-custom-55', 'weight' => '400', 'unicode' => '&#xe901;', 'name' => 'Hidden Phone', 'searchTerms' => 'secret'];
        $catalog['collections'][] = ['id' => 'brand', 'name' => 'Brand Icons', 'enabled' => true, 'builtin' => false, 'iconIds' => ['divi-custom-55:400:&#xe900;', 'fa:900:&#xf095;']];
        $catalog['collections'][] = ['id' => 'old', 'name' => 'Old Set', 'enabled' => false, 'builtin' => false, 'iconIds' => ['divi-custom-55:400:&#xe901;']];
        return $catalog;
    }

    public function testTheBuiltinCatalogueIsBuiltLikeDivisIconManager(): void
    {
        $catalog = IconSearch::builtinCatalog(self::ROWS);
        $this->assertSame(['divi', 'fa'], array_column($catalog['assets'], 'id'));
        $this->assertSame(['divi', 'fa'], array_column($catalog['collections'], 'id'));
        $this->assertCount(6, $catalog['icons'], 'the malformed row is dropped');
        $this->assertSame('divi:400:&#x21;', $catalog['icons'][0]['id']);
        $this->assertSame('400', $catalog['icons'][0]['weight'], 'weight is a string, as modules store it');
        $this->assertSame(['fa:900:&#xf095;', 'fa:900:&#xf3cd;', 'fa:900:&#xf025;'], $catalog['collections'][1]['iconIds']);
    }

    public function testAHitCarriesTheValueAModuleStores(): void
    {
        $result = IconSearch::search($this->catalog(), 'arrow right');
        $this->assertSame(1, $result['total']);
        $this->assertSame([
            'name' => 'Arrow Right',
            'keywords' => 'arrow right direction next forward',
            'collections' => ['Divi Icons'],
            'kind' => 'font',
            'value' => ['unicode' => '&#x24;', 'type' => 'divi', 'weight' => '400'],
        ], $result['items'][0]);
    }

    public function testEveryWordMustMatchAndNameMatchesComeFirst(): void
    {
        $result = IconSearch::search($this->catalog(), 'phone');
        $names = array_column($result['items'], 'name');
        // exact names first (alphabetical tie-break by value), then names that contain the word, then keywords
        $this->assertSame(['Phone', 'Phone', 'Brand Phone', 'Headphones', 'Mobile Alt'], $names);
        $this->assertSame('divi', $result['items'][0]['value']['type']);
        $this->assertSame('fa', $result['items'][1]['value']['type']);
        $this->assertSame(['Font Awesome', 'Brand Icons'], $result['items'][1]['collections'], 'an icon lists every collection that shows it');

        $this->assertSame(0, IconSearch::search($this->catalog(), 'phone unicorn')['total']);
        $this->assertSame(['Mobile Alt', 'Phone'], array_column(IconSearch::search($this->catalog(), 'MOBILE')['items'], 'name'), 'a name match beats a keyword match');
    }

    public function testCustomIconsUseTheirAssetIdAsTypeAndDisabledCollectionsAreHidden(): void
    {
        $result = IconSearch::search($this->catalog(), 'brand');
        $this->assertSame(['unicode' => '&#xe900;', 'type' => 'divi-custom-55', 'weight' => '400'], $result['items'][0]['value']);
        $this->assertSame('svg', $result['items'][0]['kind']);

        $this->assertSame(0, IconSearch::search($this->catalog(), 'hidden')['total']);
        $withDisabled = IconSearch::search($this->catalog(), 'hidden', ['include_disabled' => true]);
        $this->assertSame(['Hidden Phone'], array_column($withDisabled['items'], 'name'));
    }

    public function testTheCollectionFilterTakesAnIdOrAName(): void
    {
        $byId = IconSearch::search($this->catalog(), 'phone', ['collection' => 'FA']);
        $this->assertSame(['Phone', 'Headphones', 'Mobile Alt'], array_column($byId['items'], 'name'));
        $byName = IconSearch::search($this->catalog(), '', ['collection' => 'brand icons']);
        $this->assertSame(['Brand Phone', 'Phone'], array_column($byName['items'], 'name'), 'no query lists the collection by name');
        $this->assertSame(0, IconSearch::search($this->catalog(), 'phone', ['collection' => 'nope'])['total']);
    }

    public function testResultsAreCappedAndPaged(): void
    {
        $catalog = $this->catalog();
        $first = IconSearch::search($catalog, '', ['limit' => 3]);
        $this->assertSame(7, $first['total']);
        $this->assertCount(3, $first['items']);
        $this->assertSame(3, $first['next_offset']);
        $last = IconSearch::search($catalog, '', ['limit' => 3, 'offset' => 6]);
        $this->assertCount(1, $last['items']);
        $this->assertNull($last['next_offset']);

        $this->assertSame(IconSearch::MAX_LIMIT, IconSearch::search($catalog, '', ['limit' => 100000])['limit']);
        $this->assertSame(1, IconSearch::search($catalog, '', ['limit' => -5])['limit']);
        $this->assertSame(0, IconSearch::search($catalog, '', ['offset' => -5])['offset']);
        $this->assertSame(IconSearch::DEFAULT_LIMIT, IconSearch::search($catalog, '')['limit']);
    }

    public function testCollectionsAreSummarised(): void
    {
        $this->assertSame([
            ['id' => 'divi', 'name' => 'Divi Icons', 'builtin' => true, 'enabled' => true, 'icons' => 3],
            ['id' => 'fa', 'name' => 'Font Awesome', 'builtin' => true, 'enabled' => true, 'icons' => 3],
            ['id' => 'brand', 'name' => 'Brand Icons', 'builtin' => false, 'enabled' => true, 'icons' => 2],
            ['id' => 'old', 'name' => 'Old Set', 'builtin' => false, 'enabled' => false, 'icons' => 1],
        ], IconSearch::collections($this->catalog()));
    }

    public function testBrokenCataloguesGiveNoHitsInsteadOfErrors(): void
    {
        $this->assertSame(0, IconSearch::search([], 'phone')['total']);
        $this->assertSame(0, IconSearch::search(['icons' => 'x', 'collections' => [1, 'y']], 'phone')['total']);
        $this->assertSame([], IconSearch::collections(['collections' => ['x']]));
        $this->assertSame(['a', 'b2'], IconSearch::tokens('  A,  b2!! '));
    }
}

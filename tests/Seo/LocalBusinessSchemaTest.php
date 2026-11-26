<?php
namespace Divi5Mcp\Tests\Seo;

use Divi5Mcp\Seo\LocalBusinessSchema;
use Divi5Mcp\Seo\Snapshots;
use PHPUnit\Framework\TestCase;

final class LocalBusinessSchemaTest extends TestCase
{
    private function profile(): array
    {
        return LocalBusinessSchema::validate([
            'name' => 'Voorbeeld Tegelwerken', 'type' => 'HomeAndConstructionBusiness', 'street' => 'Dorpsstraat 1',
            'postal_code' => '5611 AA', 'city' => 'Eindhoven', 'region' => 'Noord-Brabant', 'country' => 'nl',
            'phone' => '+31 40 123 45 67', 'email' => 'info@example.test', 'url' => 'https://example.test/',
            'geo' => ['lat' => 51.44, 'lng' => 5.47],
            'opening_hours' => [['days' => ['Monday', 'tue', 'Wednesday'], 'opens' => '08:00', 'closes' => '17:00']],
            'area_served' => ['Eindhoven', 'Helmond'], 'price_range' => '€€', 'same_as' => ['https://facebook.com/example'],
        ]);
    }

    public function testBuildShape(): void
    {
        $p = $this->profile() + ['site_url' => 'https://example.test', 'organization_id' => 'https://example.test/#organization', 'website_id' => 'https://example.test/#website', 'image_url' => 'https://example.test/a.jpg'];
        $n = LocalBusinessSchema::build($p);
        $this->assertSame('HomeAndConstructionBusiness', $n['@type']);
        $this->assertSame('https://example.test/#localbusiness', $n['@id']);
        $this->assertSame('PostalAddress', $n['address']['@type']);
        $this->assertSame('NL', $n['address']['addressCountry']);
        $this->assertSame('5611 AA', $n['address']['postalCode']);
        $this->assertSame('GeoCoordinates', $n['geo']['@type']);
        $this->assertSame(51.44, $n['geo']['latitude']);
        $this->assertSame('OpeningHoursSpecification', $n['openingHoursSpecification'][0]['@type']);
        $this->assertSame(['Monday', 'Tuesday', 'Wednesday'], $n['openingHoursSpecification'][0]['dayOfWeek']);
        $this->assertSame(['@id' => 'https://example.test/#organization'], $n['parentOrganization']);
        $this->assertSame('+31 40 123 45 67', $n['telephone']);
        $json = json_encode($n);
        $this->assertNotFalse($json);
        $this->assertSame($n, json_decode($json, true));
    }

    public function testEmptyValuesAreDropped(): void
    {
        $n = LocalBusinessSchema::build(['name' => 'X', 'type' => 'Plumber', 'site_url' => 'https://a.test/']);
        $this->assertSame(['@type', '@id', 'name', 'url'], array_keys($n));
    }

    public function testMissing(): void
    {
        $this->assertSame(['street', 'postal_code', 'city', 'country', 'phone'], LocalBusinessSchema::missing(['name' => 'A', 'type' => 'Store']));
        $this->assertSame([], LocalBusinessSchema::missing($this->profile()));
    }

    /** @dataProvider bad */
    public function testValidationErrors(array $input, string $needle): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/' . preg_quote($needle, '/') . '/');
        LocalBusinessSchema::validate($input);
    }

    public function bad(): array
    {
        return [
            [['type' => 'Spaceship'], 'type'],
            [['name' => ''], 'name'],
            [['name' => 'A #tag'], 'smart tag'],
            [['country' => 'Netherlands'], 'alpha-2'],
            [['phone' => 'abc'], 'phone'],
            [['email' => 'nope'], 'email'],
            [['url' => 'ftp://x.test'], 'url'],
            [['geo' => ['lat' => 100, 'lng' => 0]], 'out of range'],
            [['geo' => ['lat' => 'x']], 'geo'],
            [['opening_hours' => [['days' => ['Funday'], 'opens' => '08:00', 'closes' => '17:00']]], 'day names'],
            [['opening_hours' => [['days' => ['Mon'], 'opens' => '8am', 'closes' => '17:00']]], 'opens'],
            [['same_as' => ['not a url']], 'same_as'],
            [['same_as' => ['https://example.test/a"onmouseover=1']], 'same_as'],
            [['same_as' => ['https://example.test/<script>']], 'same_as'],
            [['url' => "https://example.test/it's"], 'url'],
            [['opening_hours' => [['days' => ['Mon'], 'opens' => '17:00', 'closes' => '08:00']]], 'earlier than closes'],
            [['opening_hours' => [['days' => ['Mon'], 'opens' => '08:00', 'closes' => '08:00']]], 'earlier than closes'],
            [['pages' => 'some'], 'pages'],
            [['bogus' => 1], 'Unknown'],
        ];
    }

    public function testOpeningUntilMidnightIsAllowed(): void
    {
        $p = LocalBusinessSchema::validate(['opening_hours' => [['days' => ['Mon'], 'opens' => '00:00', 'closes' => '24:00']]]);
        $this->assertSame('24:00', $p['opening_hours'][0]['closes']);
    }

    public function testCanonicalIgnoresKeyOrderButNotContentOrListOrder(): void
    {
        $a = ['name' => 'A', 'geo' => ['lat' => 1.0, 'lng' => 2.0], 'same_as' => ['x', 'y']];
        $b = ['same_as' => ['x', 'y'], 'geo' => ['lng' => 2.0, 'lat' => 1.0], 'name' => 'A'];
        $this->assertSame(LocalBusinessSchema::canonical($a), LocalBusinessSchema::canonical($b));
        $this->assertNotSame(LocalBusinessSchema::canonical($a), LocalBusinessSchema::canonical(array_merge($b, ['name' => 'B'])));
        $this->assertNotSame(LocalBusinessSchema::canonical($a), LocalBusinessSchema::canonical(['name' => 'A', 'geo' => ['lat' => 1.0, 'lng' => 2.0], 'same_as' => ['y', 'x']]));
        // strict: 1 and "1" differ (the old loose comparison said they were equal)
        $this->assertNotSame(LocalBusinessSchema::canonical(['n' => 1]), LocalBusinessSchema::canonical(['n' => '1']));
    }

    public function testDropUnreadableSnapshotValues(): void
    {
        $data = ['home_title' => null, 'organization_name' => 'A', 'social_profiles' => ['facebook' => null, 'twitter' => ''], 'default_social_image_url' => ''];
        $this->assertSame(['organization_name' => 'A', 'social_profiles' => ['twitter' => ''], 'default_social_image_url' => ''], Snapshots::dropUnreadable($data));
        $this->assertSame([], Snapshots::dropUnreadable(['a' => null, 'b' => ['x' => null]]));
    }

    public function testSnapshotsRing(): void
    {
        $h = [];
        for ($i = 0; $i < 12; $i++) {
            $h = Snapshots::push($h, ['n' => $i], 't' . $i, 'u');
        }
        $this->assertCount(Snapshots::MAX, $h);
        $this->assertSame(['n' => 11], Snapshots::entry($h, 0)['data']);
        $this->assertSame(['n'], Snapshots::summary($h)[0]['fields']);
        $this->assertSame($h, Snapshots::normalize($h));
        $this->expectException(\InvalidArgumentException::class);
        Snapshots::entry($h, 10);
    }
}

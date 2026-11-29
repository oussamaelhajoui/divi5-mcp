<?php
namespace Divi5Mcp\Tests\Offerte;

use Divi5Mcp\Offerte\Placement;
use Divi5Mcp\Offerte\RequestRules;
use PHPUnit\Framework\TestCase;

final class PlacementAndRequestsTest extends TestCase
{
    public function testFindsShortcodesWithTheirAttributes(): void
    {
        $this->assertSame([], Placement::find('<p>No wizard here, only [gallery].</p>'));
        $this->assertSame([], Placement::find('[offerte_wizard_extra]'), 'another shortcode with the same start');
        $this->assertSame([], Placement::find('Type [[offerte_wizard]] to place it.'), 'an escaped shortcode is text');

        $plain = Placement::find('<p>[offerte_wizard]</p>');
        $this->assertCount(1, $plain);
        $this->assertSame(['kind' => 'shortcode', 'attributes' => [], 'fullpage' => false, 'mode' => 'site setting', 'floor_plan_upload' => true, 'unknown_attributes' => []], $plain[0]);

        $full = Placement::find('[offerte_wizard fullpage="1" mode="handmatig" bouwplan=\'uit\' colour=red]')[0];
        $this->assertSame(['fullpage' => '1', 'mode' => 'handmatig', 'bouwplan' => 'uit'], $full['attributes']);
        $this->assertTrue($full['fullpage']);
        $this->assertSame('handmatig', $full['mode']);
        $this->assertFalse($full['floor_plan_upload']);
        $this->assertSame(['colour'], $full['unknown_attributes']);

        // What the plugin does with other values: fullpage only "1", an unknown mode = the site setting.
        $odd = Placement::find('[offerte_wizard fullpage="yes" mode="robot" bouwplan="nee"]')[0];
        $this->assertFalse($odd['fullpage']);
        $this->assertSame('site setting', $odd['mode']);
        $this->assertTrue($odd['floor_plan_upload']);

        $this->assertCount(2, Placement::find('[offerte_wizard] and [offerte_wizard fullpage="1"/]'));
    }

    public function testFindsThePlacementsInsideDiviBlockJson(): void
    {
        $divi = '<!-- wp:divi/code {"content":{"innerContent":{"desktop":{"value":"[offerte_wizard fullpage=\"1\" mode=\"ai\"]"}}}} /-->';
        $found = Placement::find($divi);
        $this->assertCount(1, $found);
        $this->assertTrue($found[0]['fullpage']);
        $this->assertSame('ai', $found[0]['mode']);

        $unicode = '{"value":"[offerte_wizard bouwplan="uit"]"}';
        $this->assertFalse(Placement::find($unicode)[0]['floor_plan_upload']);

        $element = '{"value":"<offerte-wizard data-offerte-wizard style=\"display:block\" data-fullpage=\"1\" data-bouwplan=\"uit\"></offerte-wizard>"}';
        $found = Placement::find($element);
        $this->assertCount(1, $found);
        $this->assertSame('element', $found[0]['kind']);
        $this->assertSame(['fullpage' => '1', 'bouwplan' => 'uit'], $found[0]['attributes']);
        $this->assertTrue($found[0]['fullpage']);
        $this->assertSame([], Placement::find('<offerte-wizard class="x"></offerte-wizard>'), 'without the marker the plugin does not see it either');
        $this->assertCount(1, Placement::find('<offerte-wizard data-offerte-wizard style="display:block"></offerte-wizard>'));
    }

    public function testSnippetsAndAttributes(): void
    {
        $this->assertSame(['fullpage', 'mode', 'bouwplan'], array_keys(Placement::ATTRIBUTES));
        $this->assertSame('aan', Placement::ATTRIBUTES['bouwplan'][0]);
        $codes = array_column(Placement::snippets(), 'code');
        $this->assertContains('[offerte_wizard]', $codes);
        $this->assertContains('[offerte_wizard fullpage="1"]', $codes);
        foreach ($codes as $code) {
            $this->assertNotSame([], Placement::find($code), $code . ' is found by find()');
        }
    }

    private function request(array $over = []): array
    {
        return $over + [
            'type_woning' => 'renovatie', 'onderdelen' => 'beide', 'm2_keuze' => 'bouwplan', 'wand' => 80.5, 'plafond' => 40.0,
            'daktype' => 'plat', 'ondergrond' => [], 'schilderen' => true, 'periode_keuze' => 'weet', 'start' => '2026-12-01', 'eind' => '2026-12-05',
            'first_name' => 'Petra', 'last_name' => 'de Vries', 'email' => 'petra@voorbeeld.test', 'phone_number' => '06 1234 5678',
            'address_line' => 'Dorpsstraat 12', 'locality' => 'Zwolle', 'post_code' => '8011 AB',
            'beschrijving' => 'Bel me op 0612345678 of mail naar petra@voorbeeld.test, graag in de ochtend.',
            'plan_token' => 'a3f0c2d4e5f60718293a4b5c6d7e8f90',
            'rooms' => [['name' => 'Woonkamer', 'floor_m2' => 24.5, 'wall_m2' => 52.0], 'broken'],
            'pricing' => ['stucwerk' => ['min' => 1848, 'max' => 2571], 'schilderwerk' => ['min' => 2117, 'max' => 2470], 'dagen' => ['min' => 2, 'max' => 3]],
        ];
    }

    public function testMaskedRequest(): void
    {
        $meta = ['id' => 42, 'date' => '2026-11-20 10:11:12', 'status' => 'verstuurd', 'sent_at' => 1795000000, 'quote' => ['stucwerk' => ['min' => 1900, 'max' => 1900], 'schilderwerk' => null, 'note' => 'Bel 0612345678 gerust.']];
        $row = RequestRules::row($this->request(), $meta, false);
        $json = (string) json_encode($row);
        foreach (['Petra', 'Vries', 'petra@voorbeeld.test', '1234 5678', '0612345678', 'Dorpsstraat', 'Zwolle', '8011', 'a3f0c2d4e5f60718293a4b5c6d7e8f90'] as $secret) {
            $this->assertStringNotContainsString($secret, $json, $secret . ' must be masked');
        }
        $this->assertSame(['name' => 'P*** d*** V***', 'email' => 'p***@***', 'phone' => '***78'], $row['customer']);
        $this->assertSame(['address' => '***', 'postcode' => '***', 'city' => '***'], $row['job_address']);
        $this->assertSame('Bel me op *** of mail naar p***@***, graag in de ochtend.', $row['remarks']);
        $this->assertSame('Bel *** gerust.', $row['quote_sent']['note']);
        $this->assertSame(42, $row['id']);
        $this->assertSame('verstuurd', $row['status']);
        $this->assertSame('2026-11-18 11:06 UTC', $row['quote_sent_at']);
        $this->assertTrue($row['floor_plan_file']);
        $this->assertSame([['name' => 'Woonkamer', 'floor_m2' => 24.5, 'wall_m2' => 52.0]], $row['rooms_from_floor_plan']);
        $this->assertSame(1848, $row['price_indication']['stucwerk']['min']);
        $this->assertSame('bouwplan', $row['job']['m2_keuze']);
        $this->assertSame(80.5, $row['job']['m2_wand']);
        $this->assertTrue($row['job']['schilderen']);
        $this->assertArrayNotHasKey('plan_token', $row);
    }

    public function testUnmaskedRequestAndOddData(): void
    {
        $meta = ['id' => 7, 'date' => '2026-11-20 10:11:12', 'status' => 'weird', 'sent_at' => 0, 'quote' => null];
        $row = RequestRules::row($this->request(), $meta, true);
        $this->assertSame(['name' => 'Petra de Vries', 'email' => 'petra@voorbeeld.test', 'phone' => '06 1234 5678'], $row['customer']);
        $this->assertSame(['address' => 'Dorpsstraat 12', 'postcode' => '8011 AB', 'city' => 'Zwolle'], $row['job_address']);
        $this->assertStringContainsString('0612345678', $row['remarks']);
        $this->assertSame('nieuw', $row['status'], 'an unknown status counts as new, like the plugin');
        $this->assertNull($row['quote_sent_at']);
        $this->assertNull($row['quote_sent']);
        $this->assertStringNotContainsString('a3f0c2d4e5f60718293a4b5c6d7e8f90', (string) json_encode($row), 'the file token is never returned');
        // A request with missing or wrong-typed parts gives no notice.
        $empty = RequestRules::row(['first_name' => ['x'], 'rooms' => 'none'], $meta, false);
        $this->assertSame(['name' => '', 'email' => '', 'phone' => ''], $empty['customer']);
        $this->assertSame([], $empty['rooms_from_floor_plan']);
        $this->assertNull($empty['price_indication']);
        $this->assertFalse($empty['floor_plan_file']);
    }

    public function testSummaryCounts(): void
    {
        $now = 1800000000;
        $day = 86400;
        $rows = [
            ['status' => 'nieuw', 'time' => $now - 3600, 'data' => $this->request()],
            ['status' => 'verstuurd', 'time' => $now - 6 * $day, 'data' => $this->request(['m2_keuze' => 'ja', 'plan_token' => ''])],
            ['status' => 'afgehandeld', 'time' => $now - 20 * $day, 'data' => $this->request(['m2_keuze' => 'nee', 'plan_token' => '', 'pricing' => null, 'schilderen' => false])],
            ['status' => 'onbekend', 'time' => $now - 400 * $day, 'data' => null],
        ];
        $summary = RequestRules::summary($rows, $now);
        $this->assertSame(4, $summary['counted']);
        $this->assertSame(['nieuw' => 2, 'verstuurd' => 1, 'afgehandeld' => 1], $summary['per_status']);
        $this->assertSame(2, $summary['last_7_days']);
        $this->assertSame(3, $summary['last_30_days']);
        $this->assertSame(['ja' => 1, 'nee' => 1, 'bouwplan' => 1], $summary['per_size_choice']);
        $this->assertSame(2, $summary['with_price_indication']);
        $this->assertSame(1, $summary['with_floor_plan_file']);
        $this->assertSame(2, $summary['with_painting']);
        $this->assertSame(1, $summary['unreadable']);
        $this->assertStringNotContainsString('Petra', (string) json_encode($summary));
        $this->assertSame(0, RequestRules::summary([], $now)['counted']);
        $this->assertSame(['nieuw', 'verstuurd', 'afgehandeld'], array_keys(RequestRules::STATUSES));
    }
}

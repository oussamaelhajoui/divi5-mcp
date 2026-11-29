<?php
namespace Divi5Mcp\Tests\Design;

use Divi5Mcp\Design\DiviFeatures;
use Divi5Mcp\Design\DiviKnownBugs;
use PHPUnit\Framework\TestCase;

final class DiviFeaturesTest extends TestCase
{
    private const ALL = ['divi/menu', 'divi/contact-form', 'divi/breadcrumbs', 'divi/svg', 'divi/timeline', 'divi/table-of-contents', 'divi/instagram-feed',
        'divi/tooltip', 'divi/post-filter', 'divi/charts', 'divi/payment-button', 'divi/gravity-forms', 'divi/contact-form-7', 'divi/icon-list', 'divi/lottie',
        'divi/group-carousel', 'divi/before-after-image', 'divi/group', 'divi/link', 'divi/dropdown'];

    private function state(array $rows, string $needle): string
    {
        foreach ($rows as $row) {
            if (strpos($row['use'], $needle) !== false) {
                return $row['state'];
            }
        }
        $this->fail('no feature uses ' . $needle);
    }

    public function testEveryFeatureIsWellFormed(): void
    {
        foreach (DiviFeatures::FEATURES as $feature) {
            $this->assertCount(4, $feature);
            $this->assertNotSame('', $feature[0]);
            $this->assertNotSame('', $feature[1]);
            $this->assertMatchesRegularExpression('/^(|5\.\d+\.\d+)$/', $feature[2], $feature[0]);
            foreach ($feature[3] as $module) {
                $this->assertMatchesRegularExpression('#^divi/[a-z0-9-]+$#', $module);
                $this->assertContains($module, self::ALL, 'the test list of modules covers ' . $module);
            }
        }
    }

    public function testNewestDiviWithEveryModuleHasEverything(): void
    {
        foreach (DiviFeatures::rows('5.19.1', self::ALL) as $row) {
            $this->assertSame('available', $row['state'], $row['need']);
        }
        $text = DiviFeatures::text('5.19.1', self::ALL);
        $this->assertStringContainsString('for the Divi 5.19.1 of this site', $text);
        $this->assertStringContainsString('aspectRatio in the sizing group', $text);
        $this->assertStringContainsString('(Divi 5.5+)', $text);
        $this->assertStringContainsString('divi/charts', $text);
        $this->assertStringContainsString('(Divi 5.11.1+)', $text);
        $this->assertStringNotContainsString('NOT on this site', $text);
    }

    public function testVersionGate(): void
    {
        $rows = DiviFeatures::rows('5.10.1', self::ALL);
        $this->assertSame('available', $this->state($rows, 'aspectRatio'));
        $this->assertSame('available', $this->state($rows, 'divi/post-filter'), '5.10.0 feature on 5.10.1');
        $this->assertSame('needs_update', $this->state($rows, 'divi/charts'), '5.11.0 feature on 5.10.1');
        $this->assertSame('needs_update', $this->state($rows, 'backdropBlur'));
        $this->assertSame('needs_update', $this->state($rows, 'Icon Manager'));
        $this->assertSame('available', $this->state($rows, 'divi/icon-list'), 'a feature without a version is never gated');

        $this->assertSame('available', $this->state(DiviFeatures::rows('5.11.0', self::ALL), 'divi/charts'), 'the version that added it has it');
        $this->assertSame('needs_update', $this->state(DiviFeatures::rows('5.4.1', self::ALL), 'aspectRatio'));
        $this->assertSame('available', $this->state(DiviFeatures::rows('5.5', self::ALL), 'aspectRatio'), '5.5 equals 5.5.0');
        $this->assertFalse(DiviFeatures::older('5.13', '5.13.0'));
        $this->assertTrue(DiviFeatures::older('5.13', '5.13.1'));
        $this->assertFalse(DiviFeatures::older('5.18.2', '5.5.0'));
        $this->assertSame([], array_filter(array_column(\Divi5Mcp\Design\DiviKnownBugs::affecting('5.14'), 'fixed_in'), static function (string $v): bool {
            return $v === '5.14.0';
        }), '5.14 does not have the bugs fixed in 5.14.0');

        $text = DiviFeatures::text('5.10.1', self::ALL);
        $this->assertStringContainsString('NOT on this site until Divi is updated', $text);
        $this->assertStringContainsString('Charts from a table or CSV (Divi 5.11)', $text);
        $this->assertStringNotContainsString('- Charts from a table or CSV: divi/charts', $text, 'a newer feature is not offered as usable');
    }

    public function testModuleGate(): void
    {
        $rows = DiviFeatures::rows('5.18.2', ['divi/text', 'divi/tooltip']);
        $this->assertSame('available', $this->state($rows, 'divi/tooltip'));
        $this->assertSame('module_missing', $this->state($rows, 'divi/charts'));
        $this->assertSame('available', $this->state($rows, 'aspectRatio'), 'options need no module');

        $text = DiviFeatures::text('5.18.2', ['divi/text', 'divi/tooltip']);
        $this->assertStringContainsString('divi/tooltip', $text);
        $this->assertStringNotContainsString('divi/charts', $text, 'a module the site does not have is never named');
        $this->assertStringNotContainsString('divi/lottie', $text);
    }

    public function testUnknownVersionOrModulesRuleNothingOut(): void
    {
        foreach (DiviFeatures::rows(null, []) as $row) {
            $this->assertSame('available', $row['state']);
        }
        $this->assertStringNotContainsString('for the Divi', DiviFeatures::text('', []));
    }

    public function testBugsOnlyForAffectedVersions(): void
    {
        $this->assertSame([], DiviKnownBugs::affecting('5.19.1'));
        $this->assertSame('', DiviKnownBugs::text('5.19.1'));
        $this->assertSame([], DiviKnownBugs::affecting('5.20.0'));
        $this->assertNotSame([], DiviKnownBugs::affecting('5.18.2'), 'Divi 5.19 fixed bugs that 5.18.2 still has');
        $this->assertSame(['5.19.1'], array_values(array_unique(array_column(DiviKnownBugs::affecting('5.19.0'), 'fixed_in'))));
        $this->assertSame([], DiviKnownBugs::affecting(null), 'nothing is claimed about an unknown version');
        $this->assertSame('', DiviKnownBugs::text(''));

        $first = DiviKnownBugs::affecting('5.18.1');
        $this->assertSame('5.18.2', $first[0]['fixed_in']);
        $this->assertCount(count(DiviKnownBugs::affecting('5.18.2')) + 1, $first);

        $this->assertCount(count(DiviKnownBugs::BUGS), DiviKnownBugs::affecting('5.1.0'));
        $fixedIn = array_column(DiviKnownBugs::affecting('5.12.0'), 'fixed_in');
        $this->assertNotContains('5.12.0', $fixedIn, 'the version that fixed a bug does not have it');
        $this->assertContains('5.12.1', $fixedIn);

        $text = DiviKnownBugs::text('5.5.2');
        $this->assertStringContainsString('Bugs of the Divi 5.5.2 on this site', $text);
        $this->assertStringContainsString('- Before 5.6.0: styles at custom breakpoints below desktop', $text);
        $this->assertStringContainsString(', so give responsive values at tablet and phone only.', $text);
    }

    public function testBugsAboutAModuleTheSiteLacksAreLeftOut(): void
    {
        $with = array_column(DiviKnownBugs::affecting('5.10.1', ['divi/text', 'divi/link']), 'fixed_in');
        $without = array_column(DiviKnownBugs::affecting('5.10.1', ['divi/text']), 'fixed_in');
        $this->assertContains('5.11.0', $with);
        $this->assertNotContains('5.11.0', $without);
        $this->assertContains('5.18.2', $without, 'a bug about no particular module stays');
        $this->assertStringNotContainsString('divi/link', DiviKnownBugs::text('5.10.1', ['divi/text']));
        $this->assertStringContainsString('divi/link', DiviKnownBugs::text('5.10.1'));
    }

    public function testEveryBugIsWellFormed(): void
    {
        $previous = '0';
        foreach (DiviKnownBugs::BUGS as $bug) {
            $this->assertCount(4, $bug);
            $this->assertIsArray($bug[3]);
            $this->assertMatchesRegularExpression('/^5\.\d+\.\d+$/', $bug[0]);
            $this->assertTrue(version_compare($bug[0], $previous, '>='), 'ordered by version');
            $previous = $bug[0];
            $this->assertNotSame('', $bug[1]);
            $this->assertNotSame('', $bug[2]);
        }
    }
}

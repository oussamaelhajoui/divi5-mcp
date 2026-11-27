<?php
namespace Divi5Mcp\Tests\Seo;

use Divi5Mcp\Seo\Auditor;
use Divi5Mcp\Seo\SeoPluginChoice;
use Divi5Mcp\Seo\SocialProfiles;
use PHPUnit\Framework\TestCase;

final class SeoPluginChoiceTest extends TestCase
{
    public function testNoPlugin(): void
    {
        $c = SeoPluginChoice::choose([]);
        $this->assertNull($c['id']);
        $this->assertFalse($c['conflict']);
        $this->assertNull($c['warning']);
        $field = SeoPluginChoice::field($c);
        $this->assertNull($field['name']);
        foreach (['All in One SEO', 'Yoast SEO', 'Rank Math', 'not active'] as $needle) {
            $this->assertStringContainsString($needle, $field['note']);
        }
    }

    public function testOnePlugin(): void
    {
        $c = SeoPluginChoice::choose(['yoast' => ['version' => '28.9', 'premium' => false]]);
        $this->assertSame('yoast', $c['id']);
        $this->assertSame('Yoast SEO', $c['name']);
        $this->assertSame('28.9', $c['version']);
        $this->assertFalse($c['premium']);
        $this->assertSame(['yoast'], $c['active']);
        $this->assertSame(['id' => 'yoast', 'name' => 'Yoast SEO', 'version' => '28.9', 'premium' => false], SeoPluginChoice::field($c));
    }

    public function testPremiumIsReportedAsNotTested(): void
    {
        $field = SeoPluginChoice::field(SeoPluginChoice::choose(['yoast' => ['version' => '28.9', 'premium' => true]]));
        $this->assertTrue($field['premium']);
        $this->assertStringContainsString('Yoast SEO Premium', $field['premium_note']);
        $this->assertStringContainsString('not tested', $field['premium_note']);
    }

    public function testConflictUsesTheFixedPriorityWhateverTheInputOrder(): void
    {
        foreach ([['rankmath', 'yoast'], ['yoast', 'rankmath']] as $order) {
            $active = [];
            foreach ($order as $id) {
                $active[$id] = ['version' => '1.0'];
            }
            $c = SeoPluginChoice::choose($active);
            $this->assertSame('yoast', $c['id']);
            $this->assertTrue($c['conflict']);
            $this->assertSame(['yoast', 'rankmath'], $c['active']);
            $this->assertStringContainsString('Yoast SEO, Rank Math', $c['warning']);
            $this->assertStringContainsString('read and write Yoast SEO only', $c['warning']);
            $this->assertArrayHasKey('warning', SeoPluginChoice::field($c));
        }
        $all = SeoPluginChoice::choose(['rankmath' => [], 'aioseo' => [], 'yoast' => []]);
        $this->assertSame('aioseo', $all['id']);
        $this->assertNull($all['version']);
    }

    public function testUnknownIdsAreIgnored(): void
    {
        $this->assertNull(SeoPluginChoice::choose(['seopress' => ['version' => '1']])['id']);
    }

    public function testSocialProfilesByHost(): void
    {
        $urls = ['https://www.instagram.com/voorbeeld', 'https://nl.linkedin.com/company/voorbeeld', 'https://example.test/over', 'https://instagram.com/tweede'];
        $this->assertSame('instagram', SocialProfiles::keyOf($urls[0]));
        $this->assertSame('linkedin', SocialProfiles::keyOf($urls[1]));
        $this->assertNull(SocialProfiles::keyOf($urls[2]));
        $this->assertNull(SocialProfiles::keyOf('https://notinstagram.com/x'));
        $this->assertNull(SocialProfiles::keyOf('geen url'));
        $this->assertSame(['instagram' => $urls[0], 'linkedin' => $urls[1]], SocialProfiles::named($urls));
        $this->assertSame(['linkedin' => $urls[1]], SocialProfiles::named($urls, ['instagram']));
    }

    public function testSocialProfilesApplyKeepsOtherUrls(): void
    {
        $urls = ['https://instagram.com/oud', 'https://example.test/over', 'https://linkedin.com/company/x'];
        $new = SocialProfiles::apply($urls, ['instagram' => 'https://instagram.com/nieuw', 'linkedin' => '', 'youtube' => 'https://youtube.com/@x', 'tiktok' => '']);
        $this->assertSame(['https://instagram.com/nieuw', 'https://example.test/over', 'https://youtube.com/@x'], $new);
        $this->assertSame($urls, SocialProfiles::apply($urls, []));
    }

    public function testTwitterHandle(): void
    {
        $this->assertSame('voorbeeld', SocialProfiles::twitterHandle('https://x.com/voorbeeld'));
        $this->assertSame('voorbeeld', SocialProfiles::twitterHandle('https://twitter.com/@voorbeeld/'));
        $this->assertSame('voorbeeld', SocialProfiles::twitterHandle('@voorbeeld'));
        $this->assertSame('', SocialProfiles::twitterHandle('https://example.test/voorbeeld'));
        $this->assertSame('', SocialProfiles::twitterHandle(''));
        $this->assertSame('https://x.com/voorbeeld', SocialProfiles::twitterUrl('voorbeeld'));
        $this->assertSame('', SocialProfiles::twitterUrl(''));
    }

    public function testAuditorNamesTheActivePluginOrAllThree(): void
    {
        $facts = PageFactsTest::page([PageFactsTest::heading('Tegelwerken in Eindhoven en omgeving', 'h1'), PageFactsTest::text('<p>Tekst over tegelwerken.</p>')]);
        $by = static function (array $seo) use ($facts): array {
            return array_column(Auditor::audit($facts, $seo)->toArray()['checks'], null, 'id');
        };
        $none = $by(['available' => false]);
        foreach (['All in One SEO', 'Yoast SEO', 'Rank Math'] as $name) {
            $this->assertStringContainsString($name, $none['seo_title_present']['message']);
            $this->assertStringContainsString($name, $none['keyphrase_set']['fix']);
        }
        $this->assertSame('skipped', $none['seo_title_present']['status']);

        $yoast = $by(['available' => true, 'plugin' => 'Yoast SEO', 'title_screen' => 'Yoast SEO > Settings > Content types', 'title' => '', 'description' => '', 'keyphrase' => 'tegelwerken', 'additional_keyphrases' => [], 'additional_unsupported' => 'Yoast SEO (free) has no additional keyphrases.']);
        $this->assertStringContainsString('default format of Yoast SEO is used (the template in Yoast SEO > Settings > Content types).', $yoast['seo_title_present']['message']);
        $this->assertSame('skipped', $yoast['additional_keyphrases_set']['status']);
        $this->assertSame('Yoast SEO (free) has no additional keyphrases.', $yoast['additional_keyphrases_set']['message']);
        $this->assertSame('skipped', $yoast['additional_keyphrases_used']['status']);

        $unreadable = $by(['available' => false, 'plugin' => 'Rank Math']);
        $this->assertStringContainsString('Rank Math data of this page could not be read', $unreadable['meta_description_present']['message']);

        $default = $by(['available' => true, 'title' => '', 'description' => '', 'keyphrase' => '']);
        $this->assertStringContainsString('default format of All in One SEO is used.', $default['seo_title_present']['message']);
    }
}

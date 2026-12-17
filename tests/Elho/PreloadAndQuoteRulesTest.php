<?php
namespace Divi5Mcp\Tests\Elho;

use Divi5Mcp\Elho\PageRules;
use Divi5Mcp\Elho\PreloadRules;
use Divi5Mcp\Elho\QuoteRules;
use Divi5Mcp\Layout\Node;
use Divi5Mcp\Layout\Values;
use PHPUnit\Framework\TestCase;

final class PreloadAndQuoteRulesTest extends TestCase
{
    private function image(string $name, string $srcset = ''): array
    {
        return ['image' => true, 'url' => 'https://example.test/uploads/' . $name, 'mime' => 'image/webp', 'srcset' => $srcset, 'sizes' => $srcset === '' ? '' : '(max-width: 1600px) 100vw, 1600px'];
    }

    private function rule(int $id, bool $preload, array $more = []): array
    {
        return $more + ['attachment_id' => $id, 'fetchpriority' => 'auto', 'loading' => 'default', 'decoding' => 'default', 'preload' => $preload];
    }

    private function tag(array $link): string
    {
        return PreloadRules::tag($link, static function (string $url): string {
            return $url;
        }, static function (string $value): string {
            return htmlspecialchars($value, ENT_QUOTES);
        });
    }

    public function testOnePreloadedRuleWithSrcset(): void
    {
        $plan = PreloadRules::plan([$this->rule(3, true, ['fetchpriority' => 'high', 'loading' => 'eager'])], 0, [3 => $this->image('hero.webp', 'https://example.test/uploads/hero-800.webp 800w, https://example.test/uploads/hero.webp 1600w')]);
        $this->assertCount(1, $plan['links']);
        $this->assertSame(
            '<link rel="preload" as="image" href="https://example.test/uploads/hero.webp" type="image/webp" imagesrcset="https://example.test/uploads/hero-800.webp 800w, https://example.test/uploads/hero.webp 1600w" imagesizes="(max-width: 1600px) 100vw, 1600px" fetchpriority="high">',
            $this->tag($plan['links'][0])
        );
        $this->assertSame([], $plan['not_printed']);
        $this->assertSame(['rule' => 0, 'attachment_id' => 3, 'applies' => true, 'fetchpriority' => 'fetchpriority="high"', 'loading' => 'loading="eager"', 'decoding' => 'unchanged'], $plan['image_attributes'][0]);
    }

    public function testAnImageWithoutSizesGetsAPlainLink(): void
    {
        $plan = PreloadRules::plan([$this->rule(3, true)], 0, [3 => ['image' => true, 'url' => 'https://example.test/a.png', 'mime' => '', 'srcset' => '', 'sizes' => '']]);
        $this->assertSame('<link rel="preload" as="image" href="https://example.test/a.png" fetchpriority="high">', $this->tag($plan['links'][0]));
        $this->assertSame('removed from the image tag', $plan['image_attributes'][0]['fetchpriority']);
        // A srcset without sizes falls back to the full width, like the plugin.
        $wide = PreloadRules::plan([$this->rule(3, true)], 0, [3 => ['image' => true, 'url' => 'https://example.test/a.png', 'mime' => 'image/png', 'srcset' => 'https://example.test/a.png 900w', 'sizes' => '']]);
        $this->assertSame('100vw', $wide['links'][0]['imagesizes']);
    }

    public function testTheMobileImageSplitsDesktopAndPhone(): void
    {
        $plan = PreloadRules::plan(
            [$this->rule(3, false), $this->rule(4, true), $this->rule(5, true)],
            6,
            [3 => $this->image('a.webp'), 4 => $this->image('desktop.webp', 'x 1w'), 5 => $this->image('second.webp'), 6 => $this->image('phone.webp', 'y 1w')]
        );
        $this->assertSame([4, 5, 6], array_column($plan['links'], 'attachment_id'));
        $this->assertSame(['(min-width: 981px)', '', '(max-width: 980px)'], array_column($plan['links'], 'media'));
        $this->assertSame(['image_rules[1]', 'image_rules[2]', 'mobile_image_id'], array_column($plan['links'], 'source'));
        // The phone image is a CSS background: no srcset on its preload.
        $this->assertSame('', $plan['links'][2]['imagesrcset']);
        $this->assertSame('<link rel="preload" as="image" href="https://example.test/uploads/phone.webp" type="image/webp" media="(max-width: 980px)" fetchpriority="high">', $this->tag($plan['links'][2]));
        $this->assertStringContainsString('media="(min-width: 981px)" imagesrcset="x 1w" imagesizes="(max-width: 1600px) 100vw, 1600px"', $this->tag($plan['links'][0]));
    }

    public function testTheSameImageForDesktopAndPhoneIsPreloadedOnce(): void
    {
        $plan = PreloadRules::plan([$this->rule(4, true)], 4, [4 => $this->image('hero.webp')]);
        $this->assertCount(1, $plan['links']);
        $this->assertSame('', $plan['links'][0]['media']);
        $this->assertSame([['attachment_id' => 4, 'source' => 'mobile_image_id', 'why' => 'the same image is already preloaded by image_rules[0]']], $plan['not_printed']);
    }

    public function testMissingImagesAndTheLimit(): void
    {
        $plan = PreloadRules::plan([$this->rule(9, true), $this->rule(3, true)], 8, [3 => $this->image('a.webp'), 9 => ['image' => false], 8 => ['image' => false]]);
        $this->assertSame([3], array_column($plan['links'], 'attachment_id'));
        // The first valid preloaded rule is the desktop image; the mobile image is not valid, so no media split.
        $this->assertSame('', $plan['links'][0]['media']);
        $this->assertSame(['image_rules[0]', 'mobile_image_id'], array_column($plan['not_printed'], 'source'));
        $this->assertStringContainsString('attachment 9 is not an image', $plan['not_printed'][0]['why']);
        $this->assertFalse($plan['image_attributes'][0]['applies']);

        $rules = [];
        $facts = [];
        for ($i = 1; $i <= 14; $i++) {
            $rules[] = $this->rule($i, true);
            $facts[$i] = $this->image($i . '.webp');
        }
        $many = PreloadRules::plan($rules, 0, $facts);
        $this->assertCount(PreloadRules::MAX_PRELOADS, $many['links']);
        $this->assertSame([13, 14], array_column($many['not_printed'], 'attachment_id'));
        $this->assertStringContainsString('at most 12', $many['not_printed'][0]['why']);
    }

    public function testNoRulesPrintNothing(): void
    {
        $this->assertSame(['links' => [], 'not_printed' => [], 'image_attributes' => []], PreloadRules::plan([], 0, []));
        $stored = PageRules::storedRules([['attachment_id' => 3, 'preload' => 'no', 'loading' => 'lazy', 'decoding' => 'async']]);
        $plan = PreloadRules::plan($stored, 0, [3 => $this->image('a.webp')]);
        $this->assertSame([], $plan['links']);
        $this->assertSame(['loading="lazy"', 'decoding="async"'], [$plan['image_attributes'][0]['loading'], $plan['image_attributes'][0]['decoding']]);
    }

    // ------------------------------------------------------------------------------------------------- quote rules

    public function testSummaryCountsWithoutValues(): void
    {
        $now = 1800000000;
        $day = 86400;
        $summary = QuoteRules::summary([
            ['time' => $now - 3600, 'page_url' => 'https://example.test/offerte/?utm=x'],
            ['time' => $now - 8 * $day, 'page_url' => 'https://example.test/offerte/'],
            ['time' => $now - 40 * $day, 'page_url' => 'https://example.test/'],
            ['time' => $now - 400 * $day, 'page_url' => ''],
        ], $now);
        $this->assertSame(4, $summary['counted']);
        $this->assertSame(1, $summary['last_7_days']);
        $this->assertSame(2, $summary['last_30_days']);
        $this->assertSame(1, $summary['older_than_a_year']);
        $this->assertSame([['page' => '/offerte/', 'requests' => 2], ['page' => '/', 'requests' => 2]], $summary['per_page']);
        $this->assertSame(['counted' => 0, 'last_7_days' => 0, 'last_30_days' => 0, 'older_than_a_year' => 0, 'per_page' => []], QuoteRules::summary([], $now));
    }

    public function testSummaryGroupsManyPages(): void
    {
        $rows = [];
        for ($i = 0; $i < 25; $i++) {
            $rows[] = ['time' => 100, 'page_url' => 'https://example.test/p' . $i . '/'];
        }
        $pages = QuoteRules::summary($rows, 200)['per_page'];
        $this->assertCount(QuoteRules::MAX_PAGES_LISTED + 1, $pages);
        $this->assertSame(['page' => '(other pages)', 'requests' => 5], end($pages));
    }

    public function testARequestIsMaskedByDefault(): void
    {
        $row = [
            'id' => '14',
            'created_at' => '2026-11-02 10:15:00',
            'customer_name' => 'Jan de Vries',
            'customer_email' => 'jan@voorbeeld.test',
            'payload' => json_encode([
                'name' => 'Jan de Vries',
                'email' => 'jan@voorbeeld.test',
                'telefoon' => '06 12345678',
                'straat' => 'Dorpsstraat 1',
                'project' => 'Webshop',
                'message' => 'Bel mij op 0612345678 of mail naar jan@voorbeeld.test, dank.',
                'opties' => ['Stucwerk', 'Schilderen'],
            ]),
            'page_url' => 'https://example.test/offerte/?gclid=abc',
        ];
        $masked = QuoteRules::row($row, false);
        $this->assertSame(14, $masked['id']);
        $this->assertSame('/offerte/', $masked['page']);
        $this->assertSame(['name' => 'J*** d*** V***', 'email' => 'j***@***'], $masked['customer']);
        $this->assertSame('J*** d*** V***', $masked['answers']['name']);
        $this->assertSame('j***@***', $masked['answers']['email']);
        $this->assertSame('***78', $masked['answers']['telefoon']);
        $this->assertSame('***', $masked['answers']['straat']);
        $this->assertSame('Webshop', $masked['answers']['project']);
        $this->assertSame('Stucwerk, Schilderen', $masked['answers']['opties']);
        $this->assertStringNotContainsString('0612345678', $masked['answers']['message']);
        $this->assertStringNotContainsString('jan@voorbeeld.test', $masked['answers']['message']);
        $this->assertStringNotContainsString('Vries', (string) json_encode($masked));

        $open = QuoteRules::row($row, true);
        $this->assertSame(['name' => 'Jan de Vries', 'email' => 'jan@voorbeeld.test'], $open['customer']);
        $this->assertSame('06 12345678', $open['answers']['telefoon']);
        $this->assertSame('Dorpsstraat 1', $open['answers']['straat']);
    }

    public function testAnUnreadableRequestSaysSo(): void
    {
        $row = QuoteRules::row(['id' => 2, 'created_at' => 'x', 'customer_name' => '', 'customer_email' => '', 'payload' => '{broken', 'page_url' => ''], false);
        $this->assertSame('The stored answers could not be read.', $row['unreadable']);
        $this->assertSame(['name' => '', 'email' => ''], $row['customer']);
        $this->assertSame('/', $row['page']);
    }

    public function testAnswersThatLookPersonalAreMaskedWhateverTheirKey(): void
    {
        $this->assertSame('i***@***', QuoteRules::maskAnswer('vraag', 'iemand@voorbeeld.test'));
        $this->assertSame('P*** J***', QuoteRules::maskAnswer('wie', 'Piet Jansen', 'Piet Jansen'));
        $this->assertSame('***', QuoteRules::maskAnswer('kvk', '12345678'));
        $this->assertSame('', QuoteRules::maskAnswer('naam', ''));
        $this->assertSame('Twee kamers', QuoteRules::maskAnswer('omschrijving', 'Twee kamers'));
    }

    public function testFormsInALayout(): void
    {
        $value = static function ($v): array {
            return ['innerContent' => ['desktop' => ['value' => $v]]];
        };
        $form = Node::block('elho/quote', Values::toObject(['recipientEmail' => $value(' Info@Bedrijf.test '), 'confirmationEnabled' => $value('no')]), [
            Node::block('elho/quote-item', Values::toObject(['itemType' => $value('quote-field')])),
            Node::block('elho/quote-item', Values::toObject(['itemType' => $value('quote-step')])),
        ]);
        $bare = Node::block('elho/quote', null);
        $roots = [Node::block('divi/section', Values::toObject([]), [Node::block('divi/row', Values::toObject([]), [Node::block('divi/column', Values::toObject([]), [Node::block('divi/text', Values::toObject([])), $form])])]), Node::block('divi/section', Values::toObject([]), [$bare])];
        $this->assertSame([
            ['path' => '0.0.0.1', 'recipient' => 'Info@Bedrijf.test', 'confirmation' => false, 'fields' => 2],
            ['path' => '1.0', 'recipient' => '', 'confirmation' => true, 'fields' => 0],
        ], QuoteRules::forms($roots));
        $this->assertSame([], QuoteRules::forms([]));
    }
}

<?php
namespace Divi5Mcp\Tests\Design;

use Divi5Mcp\Design\ModuleChooser;
use PHPUnit\Framework\TestCase;

final class ModuleChooserTest extends TestCase
{
    private const ALL = ['divi/accordion', 'divi/toggle', 'divi/icon-list', 'divi/timeline', 'divi/blurb', 'divi/testimonial', 'divi/number-counter', 'divi/circle-counter', 'divi/counters', 'divi/gallery', 'divi/before-after-image', 'divi/heading', 'divi/cta', 'divi/button', 'divi/pricing-tables', 'divi/contact-form', 'divi/map', 'divi/tabs', 'divi/video', 'divi/team-member', 'divi/social-media-follow', 'divi/slider', 'divi/group-carousel', 'divi/table-of-contents', 'divi/breadcrumbs'];

    public function testEveryRowOfTheBriefIsThereWhenAllModulesExist(): void
    {
        $text = ModuleChooser::text(self::ALL);

        foreach (['Questions and answers (FAQ) | divi/accordion or divi/toggle (a single question)', 'divi/icon-list or divi/timeline or divi/blurb (numbered 1, 2, 3)', 'Services or features with an icon | divi/blurb', 'divi/testimonial', 'divi/number-counter or divi/circle-counter or divi/counters', 'divi/gallery', 'divi/before-after-image', 'divi/heading', 'divi/cta or divi/button', 'divi/pricing-tables', 'divi/contact-form + divi/map', 'Opening hours, checklists | divi/icon-list', 'divi/tabs', 'divi/video', 'divi/team-member', 'divi/social-media-follow', 'divi/slider or divi/group-carousel', 'divi/table-of-contents', 'divi/breadcrumbs'] as $needle) {
            $this->assertStringContainsString($needle, $text);
        }
        $this->assertStringContainsString('Never write this kind of content as a plain text module. Call get_module_starter for the module, fill the fields, style it from the design system, and verify it in the preview.', $text);
        $this->assertLessThan(3000, strlen($text), 'compact');
    }

    public function testOnlyModulesThatExistAreListed(): void
    {
        $text = ModuleChooser::text(['divi/accordion', 'divi/blurb', 'divi/contact-form']);

        $this->assertStringContainsString('| Questions and answers (FAQ) | divi/accordion |', $text);
        $this->assertStringNotContainsString('divi/toggle', $text);
        $this->assertStringContainsString('| Steps, process, how it works | divi/blurb (numbered 1, 2, 3) |', $text);
        $this->assertStringContainsString('| Contact | divi/contact-form |', $text, 'the map is left out when it does not exist');
        $this->assertStringNotContainsString('divi/gallery', $text);
        $this->assertStringNotContainsString('Photo sets', $text, 'a row without any existing module is dropped');
    }

    public function testNothingWhenNoModuleExists(): void
    {
        $this->assertSame('', ModuleChooser::text(['divi/text']));
        $this->assertSame([], ModuleChooser::rows([]));
    }
}

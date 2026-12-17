<?php
namespace Divi5Mcp\Tests\Design;

use Divi5Mcp\Design\ElhoModules;
use Divi5Mcp\Design\ModuleDescriptors;
use PHPUnit\Framework\TestCase;

/** The optional keys "images" and "recipient_fields" of a module description (added to contract version 1). */
final class ModuleDescriptorsExtraKeysTest extends TestCase
{
    private function parse(array $entry): array
    {
        return ModuleDescriptors::parse([['version' => 1, 'set' => 'Acme Modules', 'modules' => ['acme/form' => ['purpose' => 'A form.'] + $entry]]], [], static function (string $name): bool {
            return $name === 'acme/form';
        });
    }

    public function testAnEntryWithoutTheNewKeysIsUnchanged(): void
    {
        $out = $this->parse([]);
        $this->assertSame(['set' => 'Acme Modules', 'source' => 'plugin', 'purpose' => 'A form.', 'legacy' => false], $out['modules']['acme/form']);
        $this->assertSame([], $out['notes']);
    }

    public function testGoodDeclarationsAreKept(): void
    {
        $out = $this->parse([
            'images' => [['src' => 'cover.innerContent', 'alt' => 'coverAlt.innerContent', 'extra' => 'dropped']],
            'recipient_fields' => ['mailTo.innerContent', 'mailTo.innerContent', 'copyTo.innerContent'],
        ]);
        $this->assertSame([['src' => 'cover.innerContent', 'alt' => 'coverAlt.innerContent']], $out['modules']['acme/form']['images']);
        $this->assertSame(['mailTo.innerContent', 'copyTo.innerContent'], $out['modules']['acme/form']['recipient_fields']);
        $this->assertSame([], $out['notes']);
    }

    public function testBadDeclarationsAreLeftOutWithANote(): void
    {
        $out = $this->parse([
            'images' => [['src' => 'cover.innerContent'], ['src' => 'bad path!', 'alt' => 'x'], 'text', ['src' => 'ok.innerContent', 'alt' => 'okAlt.innerContent']],
            'recipient_fields' => ['<script>', 5, 'mailTo.innerContent'],
        ]);
        $this->assertSame([['src' => 'ok.innerContent', 'alt' => 'okAlt.innerContent']], $out['modules']['acme/form']['images']);
        $this->assertSame(['mailTo.innerContent'], $out['modules']['acme/form']['recipient_fields']);
        $this->assertStringContainsString('images (not a list of {src: attribute path, alt: attribute path})', $out['notes'][0]);
        $this->assertStringContainsString('recipient_fields (not a list of attribute paths)', $out['notes'][0]);

        $wrong = $this->parse(['images' => 'cover', 'recipient_fields' => 'mailTo.innerContent']);
        $this->assertArrayNotHasKey('images', $wrong['modules']['acme/form']);
        $this->assertArrayNotHasKey('recipient_fields', $wrong['modules']['acme/form']);
        $this->assertStringContainsString('left out: images', $wrong['notes'][0]);
    }

    public function testTheListsAreCapped(): void
    {
        $images = [];
        $fields = [];
        for ($i = 0; $i < 12; $i++) {
            $images[] = ['src' => 'img' . $i . '.innerContent', 'alt' => 'alt' . $i . '.innerContent'];
            $fields[] = 'to' . $i . '.innerContent';
        }
        $out = $this->parse(['images' => $images, 'recipient_fields' => $fields]);
        $this->assertCount(ModuleDescriptors::MAX_IMAGES, $out['modules']['acme/form']['images']);
        $this->assertCount(ModuleDescriptors::MAX_RECIPIENT_FIELDS, $out['modules']['acme/form']['recipient_fields']);
        $this->assertStringContainsString('images after the first 10', $out['notes'][0]);
        $this->assertStringContainsString('recipient_fields after the first 5', $out['notes'][0]);
    }

    public function testTheBuiltInElhoSetDeclaresTheQuoteRecipientAndTheBeforeAfterPictures(): void
    {
        $set = ElhoModules::set();
        $this->assertSame(['recipientEmail.innerContent'], $set['modules']['elho/quote']['recipient_fields']);
        $parsed = ModuleDescriptors::parse([], [$set], static function (string $name): bool {
            return in_array($name, ['elho/quote', 'elho/quote-item', 'elho-supreme/before-after'], true);
        });
        $this->assertSame(['recipientEmail.innerContent'], $parsed['modules']['elho/quote']['recipient_fields']);
        $this->assertCount(2, $parsed['modules']['elho-supreme/before-after']['images']);
        $this->assertSame([], $parsed['notes']);
        // No other module of the set mails anything.
        foreach ($set['modules'] as $name => $entry) {
            if ($name !== 'elho/quote') {
                $this->assertArrayNotHasKey('recipient_fields', $entry, $name);
            }
        }
    }
}

<?php
namespace Divi5Mcp\Tests\Layout;

use Divi5Mcp\Design\ElhoModules;
use Divi5Mcp\Layout\DeliveryCheck;
use Divi5Mcp\Layout\ModuleNames;
use Divi5Mcp\Layout\Node;
use Divi5Mcp\Layout\Values;
use PHPUnit\Framework\TestCase;

/** The image rule of the delivery check for modules that keep an alt text in a field of its own. */
final class DeliveryCheckDeclaredImagesTest extends TestCase
{
    const MODULE = 'elho-supreme/before-after';

    protected function setUp(): void
    {
        ModuleNames::register([self::MODULE]);
        // The pairs this server declares for the module, as ThirdPartyModules hands them to the check.
        $declared = ElhoModules::set()['modules'][self::MODULE]['images'];
        DeliveryCheck::useImageFields(static function (string $module) use ($declared): array {
            return $module === self::MODULE ? $declared : [];
        });
    }

    protected function tearDown(): void
    {
        DeliveryCheck::useImageFields(null);
        ModuleNames::reset();
    }

    private function value($value): array
    {
        return ['innerContent' => ['desktop' => ['value' => $value]]];
    }

    private function check(array $attrs, string $module = self::MODULE): array
    {
        $node = Node::block($module, Values::toObject($attrs));
        return DeliveryCheck::check([Node::block('divi/section', Values::toObject([]), [Node::block('divi/row', Values::toObject([]), [Node::block('divi/column', Values::toObject([]), [$node])])])]);
    }

    public function testTheModuleDeclaresBothPictures(): void
    {
        $this->assertSame([
            ['src' => 'beforeImage.innerContent', 'alt' => 'beforeAlt.innerContent'],
            ['src' => 'afterImage.innerContent', 'alt' => 'afterAlt.innerContent'],
        ], ElhoModules::set()['modules'][self::MODULE]['images']);
    }

    public function testAltTextsInTheirOwnFieldsCount(): void
    {
        $attrs = [
            'beforeImage' => $this->value(['src' => '/before.webp', 'id' => 5]),
            'afterImage' => $this->value(['src' => '/after.webp', 'id' => 6]),
            'beforeAlt' => $this->value('The wall before the work'),
            'afterAlt' => $this->value('The wall after the work'),
        ];
        $this->assertSame([], $this->check($attrs));
        // Without the declaration the same module is reported, which was the false warning.
        DeliveryCheck::useImageFields(null);
        $this->assertSame(['image_no_alt'], array_column($this->check($attrs), 'rule'));
    }

    public function testAnEmptyAltFieldIsReportedWithItsPath(): void
    {
        $findings = $this->check([
            'beforeImage' => $this->value(['src' => '/before.webp']),
            'afterImage' => $this->value(['src' => '/after.webp']),
            'beforeAlt' => $this->value('  '),
        ]);
        $this->assertSame(['image_no_alt'], array_column($findings, 'rule'));
        $this->assertSame('warning', $findings[0]['level']);
        $this->assertStringContainsString('2 images have no alt text', $findings[0]['message']);
        $this->assertStringContainsString('beforeAlt.innerContent.desktop.value and afterAlt.innerContent.desktop.value', $findings[0]['fix']);
    }

    public function testOnePictureMissingItsAltIsCountedOnce(): void
    {
        $findings = $this->check([
            'beforeImage' => $this->value(['src' => '/before.webp']),
            'afterImage' => $this->value(['src' => '/after.webp']),
            'beforeAlt' => $this->value('Before'),
        ]);
        $this->assertStringContainsString('An image has no alt text.', $findings[0]['message']);
        $this->assertStringContainsString('afterAlt.innerContent.desktop.value', $findings[0]['fix']);
        $this->assertStringNotContainsString('beforeAlt', $findings[0]['fix']);
    }

    public function testAnAltInsideTheImageValueAndAPlainAddressAreAccepted(): void
    {
        $this->assertSame([], $this->check([
            'beforeImage' => $this->value(['src' => '/before.webp', 'alt' => 'Inside the value']),
            'afterImage' => $this->value('/after.webp'),
            'afterAlt' => $this->value('After'),
        ]));
        // A value on another breakpoint only.
        $this->assertSame([], $this->check([
            'beforeImage' => ['innerContent' => ['tablet' => ['value' => ['src' => '/before.webp']]]],
            'beforeAlt' => ['innerContent' => ['tablet' => ['value' => 'Before']]],
        ]));
    }

    public function testNoPictureAndAPlaceholderPictureAreNotAnAltProblem(): void
    {
        $this->assertSame([], $this->check(['beforeLabel' => $this->value('Voor')]));
        $rules = array_column($this->check(['beforeImage' => $this->value(['src' => 'https://placehold.co/600x400']), 'afterImage' => $this->value(['src' => ''])]), 'rule');
        $this->assertSame(['placeholder_image'], $rules);
    }

    public function testOtherPicturesOfTheModuleAndOtherModulesAreCheckedAsBefore(): void
    {
        $findings = $this->check([
            'beforeImage' => $this->value(['src' => '/before.webp']),
            'beforeAlt' => $this->value('Before'),
            'logo' => $this->value(['src' => '/logo.webp']),
        ]);
        $this->assertSame(['image_no_alt'], array_column($findings, 'rule'));
        $this->assertStringContainsString('divi/image', $findings[0]['fix']);
        $image = $this->check(['image' => $this->value(['src' => '/a.webp'])], 'divi/image');
        $this->assertSame(['image_no_alt'], array_column($image, 'rule'));
        $this->assertSame([], $this->check(['image' => $this->value(['src' => '/a.webp', 'alt' => 'A'])], 'divi/image'));
    }

    public function testABrokenDeclarationIsIgnored(): void
    {
        DeliveryCheck::useImageFields(static function (): array {
            return ['nonsense', ['src' => 'beforeImage.innerContent'], ['src' => '', 'alt' => 'x']];
        });
        $this->assertSame(['image_no_alt'], array_column($this->check(['beforeImage' => $this->value(['src' => '/before.webp']), 'beforeAlt' => $this->value('Before')]), 'rule'));
        DeliveryCheck::useImageFields(static function (): array {
            throw new \RuntimeException('broken');
        });
        $this->assertSame(['image_no_alt'], array_column($this->check(['beforeImage' => $this->value(['src' => '/before.webp'])]), 'rule'));
    }
}

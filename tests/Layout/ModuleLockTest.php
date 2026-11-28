<?php
namespace Divi5Mcp\Tests\Layout;

use Divi5Mcp\Layout\Layout;
use Divi5Mcp\Layout\ModuleLock;
use PHPUnit\Framework\TestCase;

final class ModuleLockTest extends TestCase
{
    private function layout(): Layout
    {
        return Layout::fromContent(
            "<!-- wp:divi/placeholder -->\n"
            . "<!-- wp:divi/section {\"locked\":{\"desktop\":{\"value\":\"on\"}}} -->\n"
            . "<!-- wp:divi/row -->\n"
            . "<!-- wp:divi/text {\"content\":{}} /-->\n"
            . "<!-- /wp:divi/row -->\n"
            . "<!-- /wp:divi/section -->\n"
            . "<!-- wp:divi/section -->\n"
            . "<!-- wp:divi/row {\"locked\":{\"desktop\":{\"value\":\"off\"}}} -->\n"
            . "<!-- wp:divi/text {\"locked\":{\"desktop\":{\"value\":\"on\"}}} /-->\n"
            . "<!-- wp:divi/text /-->\n"
            . "<!-- /wp:divi/row -->\n"
            . "<!-- /wp:divi/section -->\n"
            . "<!-- /wp:divi/placeholder -->"
        );
    }

    public function testOnlyTheValueOnCountsAsLocked(): void
    {
        $layout = $this->layout();
        $this->assertTrue(ModuleLock::isLocked($layout->find('0')));
        $this->assertFalse(ModuleLock::isLocked($layout->find('0.0')));
        $this->assertFalse(ModuleLock::isLocked($layout->find('1.0')), 'value "off" is unlocked');
        $this->assertFalse(ModuleLock::isLocked($layout->find('1.0.1')), 'no attributes at all');
        $this->assertTrue(ModuleLock::isLocked($layout->find('1.0.0')));
    }

    public function testALockCoversEverythingBelowIt(): void
    {
        $roots = $this->layout()->roots();
        $this->assertSame('0', ModuleLock::lockedOnPath($roots, '0'));
        $this->assertSame('0', ModuleLock::lockedOnPath($roots, '0.0.0'));
        $this->assertNull(ModuleLock::lockedOnPath($roots, '1'));
        $this->assertNull(ModuleLock::lockedOnPath($roots, '1.0'));
        $this->assertSame('1.0.0', ModuleLock::lockedOnPath($roots, '1.0.0'));
        $this->assertNull(ModuleLock::lockedOnPath($roots, '1.0.1'));
        $this->assertNull(ModuleLock::lockedOnPath($roots, '7.1'), 'a path that does not exist is not locked');
    }

    public function testLockedModulesBelowAndInTheWholeLayout(): void
    {
        $roots = $this->layout()->roots();
        $this->assertSame(['1.0.0'], ModuleLock::lockedBelow($roots, '1'));
        $this->assertSame([], ModuleLock::lockedBelow($roots, '0'), 'the node itself is not below itself');
        $this->assertSame([], ModuleLock::lockedBelow($roots, '9'));
        $this->assertSame(['0', '1.0.0'], ModuleLock::lockedPaths($roots));
    }

    public function testThePatchLocksAndUnlocksThroughTheLayout(): void
    {
        $layout = $this->layout();
        $layout->updateAttrs('1.0.1', ModuleLock::patch(true));
        $this->assertTrue(ModuleLock::isLocked($layout->find('1.0.1')));
        $this->assertStringContainsString('<!-- wp:divi/text {"locked":{"desktop":{"value":"on"}}} /-->' . "\n" . '<!-- /wp:divi/row -->', $layout->toContent());

        $layout->updateAttrs('0', ModuleLock::patch(false));
        $this->assertFalse(ModuleLock::isLocked($layout->find('0')));
        $this->assertStringContainsString('<!-- wp:divi/section {"locked":{"desktop":{"value":"off"}}} -->', $layout->toContent(), 'unlocking stores "off", like the Visual Builder');
    }

    public function testTheRefusalNamesTheLockAndTheWayOut(): void
    {
        $own = ModuleLock::refusal('changed', '0', '0');
        $this->assertStringContainsString('The module at "0" is locked in Divi, so it was not changed.', $own);
        $this->assertStringContainsString('unlock_module', $own);
        $this->assertStringContainsString('force: true', $own);
        $this->assertStringContainsString('Nothing was saved.', $own);

        $parent = ModuleLock::refusal('deleted', '0.0.0', '0');
        $this->assertStringContainsString('The module at "0.0.0" is covered by the locked module at "0", so it was not deleted.', $parent);
    }
}

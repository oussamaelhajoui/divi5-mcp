<?php
namespace Divi5Mcp\Tests\Layout;

use Divi5Mcp\Layout\Node;
use Divi5Mcp\Layout\RecipientFields;
use Divi5Mcp\Layout\Values;
use Divi5Mcp\Mcp\ToolException;
use PHPUnit\Framework\TestCase;

final class RecipientFieldsTest extends TestCase
{
    protected function setUp(): void
    {
        RecipientFields::useResolver(static function (string $module): array {
            return $module === 'acme/form' ? ['mailTo.innerContent'] : [];
        });
    }

    protected function tearDown(): void
    {
        RecipientFields::useResolver(null);
        RecipientFields::takeConfirmation();
    }

    private function form(?string $recipient, array $more = []): Node
    {
        $attrs = $more;
        if ($recipient !== null) {
            $attrs['mailTo'] = ['innerContent' => ['desktop' => ['value' => $recipient]]];
        }
        return Node::block('acme/form', Values::toObject($attrs));
    }

    /** @return Node[] one section > row > column holding the modules */
    private function page(Node ...$modules): array
    {
        return [Node::block('divi/section', Values::toObject([]), [Node::block('divi/row', Values::toObject([]), [Node::block('divi/column', Values::toObject([]), $modules)])])];
    }

    public function testNothingIsCheckedWithoutADeclaration(): void
    {
        RecipientFields::useResolver(null);
        $this->assertSame([], RecipientFields::fieldsOf('acme/form'));
        $this->assertSame([], RecipientFields::changes($this->page($this->form('a@x.test')), $this->page($this->form('b@x.test'))));
        RecipientFields::assertConfirmed($this->page($this->form('a@x.test')), $this->page($this->form('b@x.test')), false);
        $this->addToAssertionCount(1);
    }

    public function testOtherModulesAndOtherFieldsAreFree(): void
    {
        $before = $this->page(Node::block('divi/text', Values::toObject(['content' => ['innerContent' => ['desktop' => ['value' => 'a@x.test']]]])), $this->form('a@x.test', ['title' => ['innerContent' => ['desktop' => ['value' => 'Old']]]]));
        $after = $this->page(Node::block('divi/text', Values::toObject(['content' => ['innerContent' => ['desktop' => ['value' => 'b@x.test']]]])), $this->form('A@X.test ', ['title' => ['innerContent' => ['desktop' => ['value' => 'New']]]]));
        $this->assertSame([], RecipientFields::changes($before, $after), 'the same address in another case is not a change');
        RecipientFields::assertConfirmed($before, $after, false);
        $this->addToAssertionCount(1);
    }

    public function testAChangedRecipientIsRefusedWithBothAddresses(): void
    {
        $before = $this->page($this->form('owner@bedrijf.test'));
        $after = $this->page($this->form('other@elsewhere.test'));
        $this->assertSame([['module' => 'acme/form', 'field' => 'mailTo.innerContent', 'path' => '0.0.0.0', 'from' => ['owner@bedrijf.test'], 'to' => 'other@elsewhere.test']], RecipientFields::changes($before, $after));
        try {
            RecipientFields::assertConfirmed($before, $after, false);
            $this->fail('expected a refusal');
        } catch (ToolException $e) {
            $this->assertStringContainsString('Refused, nothing was saved', $e->getMessage());
            $this->assertStringContainsString('owner@bedrijf.test -> other@elsewhere.test', $e->getMessage());
            $this->assertStringContainsString('acme/form at "0.0.0.0"', $e->getMessage());
            $this->assertStringContainsString('confirm_recipient_change: true', $e->getMessage());
        }
        RecipientFields::assertConfirmed($before, $after, true);
        $this->addToAssertionCount(1);
    }

    public function testANewFormWithARecipientNeedsConfirmationAndWithoutOneDoesNot(): void
    {
        $this->assertSame([], RecipientFields::changes([], $this->page($this->form(null))));
        $this->assertSame([], RecipientFields::changes($this->page(), $this->page($this->form(''))));
        $changes = RecipientFields::changes([], $this->page($this->form('new@elsewhere.test')));
        $this->assertSame(['from' => [], 'to' => 'new@elsewhere.test'], ['from' => $changes[0]['from'], 'to' => $changes[0]['to']]);
        try {
            RecipientFields::assertConfirmed([], $this->page($this->form('new@elsewhere.test')), false);
            $this->fail('expected a refusal');
        } catch (ToolException $e) {
            $this->assertStringContainsString('(no such form on the page before) -> new@elsewhere.test', $e->getMessage());
        }
    }

    public function testClearingARecipientIsAChangeToo(): void
    {
        $changes = RecipientFields::changes($this->page($this->form('owner@bedrijf.test')), $this->page($this->form(null)));
        $this->assertSame(['owner@bedrijf.test'], $changes[0]['from']);
        $this->assertSame(RecipientFields::EMPTY, $changes[0]['to']);
        // And setting one where the form had none.
        $set = RecipientFields::changes($this->page($this->form(null)), $this->page($this->form('owner@bedrijf.test')));
        $this->assertSame([RecipientFields::EMPTY], $set[0]['from']);
    }

    public function testMovingCopyingAndDeletingAFormIsFree(): void
    {
        $before = $this->page($this->form('a@x.test'), $this->form('b@x.test'));
        $this->assertSame([], RecipientFields::changes($before, $this->page($this->form('b@x.test'), $this->form('a@x.test'), $this->form('a@x.test'))));
        $this->assertSame([], RecipientFields::changes($before, $this->page($this->form('b@x.test'))));
        $this->assertSame([], RecipientFields::changes($before, []));
        // A second address on another breakpoint counts as part of the value.
        $tablet = Node::block('acme/form', Values::toObject(['mailTo' => ['innerContent' => ['desktop' => ['value' => 'a@x.test'], 'tablet' => ['value' => 'c@x.test']]]]));
        $changes = RecipientFields::changes($before, $this->page($tablet));
        $this->assertSame('a@x.test | c@x.test', $changes[0]['to']);
    }

    public function testAConfirmationCountsForOneWriteOnly(): void
    {
        $this->assertFalse(RecipientFields::takeConfirmation(), 'nothing is confirmed unless a tool says so');
        RecipientFields::confirmNextWrite(true);
        $this->assertTrue(RecipientFields::takeConfirmation());
        $this->assertFalse(RecipientFields::takeConfirmation(), 'taking it clears it');
        RecipientFields::confirmNextWrite(false);
        $this->assertFalse(RecipientFields::takeConfirmation());
    }

    public function testAFailingResolverChecksNothing(): void
    {
        RecipientFields::useResolver(static function (): array {
            throw new \RuntimeException('broken');
        });
        $this->assertSame([], RecipientFields::fieldsOf('acme/form'));
        $this->assertSame([], RecipientFields::changes([], $this->page($this->form('x@y.test'))));
    }
}

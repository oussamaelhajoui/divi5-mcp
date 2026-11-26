<?php
namespace Divi5Mcp\Tests\Forms;

use Divi5Mcp\Forms\NotificationRules;
use Divi5Mcp\Mcp\ToolException;
use PHPUnit\Framework\TestCase;

final class NotificationRulesTest extends TestCase
{
    const KNOWN = ['admin@site.test', 'office@site.test'];

    public function testClassifyRecipient(): void
    {
        $this->assertSame(['to' => '{admin_email}', 'toType' => 'email', 'kind' => 'admin', 'new_addresses' => []], NotificationRules::classify(['type' => 'admin'], [2], self::KNOWN));
        $this->assertSame(['to' => '2', 'toType' => 'field', 'kind' => 'field', 'new_addresses' => []], NotificationRules::classify(['type' => 'field', 'field_id' => 2], [2], self::KNOWN));
        $known = NotificationRules::classify(['type' => 'email', 'address' => 'Office@Site.test'], [], self::KNOWN);
        $this->assertSame('known_address', $known['kind']);
        $this->assertSame('Office@Site.test', $known['to']);
        $new = NotificationRules::classify(['type' => 'email', 'address' => 'office@site.test, someone@else.test'], [], self::KNOWN);
        $this->assertSame('new_address', $new['kind']);
        $this->assertSame(['someone@else.test'], $new['new_addresses']);
        $this->assertSame('office@site.test, someone@else.test', $new['to']);
    }

    /** @dataProvider badRecipients */
    public function testClassifyRefuses($to, string $needle): void
    {
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage($needle);
        NotificationRules::classify($to, [2], self::KNOWN);
    }

    public function badRecipients(): array
    {
        return [
            'text' => ['admin@site.test', '"to" must be'],
            'unknown type' => [['type' => 'everyone'], '"to" must be'],
            'field that is not an e-mail field' => [['type' => 'field', 'field_id' => 3], 'is not an e-mail field'],
            'not an address' => [['type' => 'email', 'address' => 'office'], 'is not an e-mail address'],
            'merge tag as address' => [['type' => 'email', 'address' => '{admin_email}'], 'Merge tags are not accepted'],
            'empty' => [['type' => 'email', 'address' => ''], 'must be an e-mail address'],
        ];
    }

    public function testRecipientsAndKnownAddresses(): void
    {
        $n = ['toType' => 'email', 'to' => 'A@x.test, {admin_email}', 'bcc' => 'b@x.test', 'routing' => [['email' => 'r@x.test']]];
        $this->assertSame(['a@x.test', 'b@x.test', 'r@x.test'], NotificationRules::recipients($n));
        $this->assertSame([], NotificationRules::recipients(['toType' => 'field', 'to' => '2']));
        $forms = [['notifications' => ['a' => $n]], ['notifications' => ['b' => ['toType' => 'email', 'to' => 'c@y.test']]], ['title' => 'none']];
        $this->assertSame(['admin@site.test', 'a@x.test', 'b@x.test', 'r@x.test', 'c@y.test'], NotificationRules::knownAddresses($forms, 'Admin@site.test'));
    }

    public function testForeignDomain(): void
    {
        $this->assertNull(NotificationRules::foreignDomain('info@site.test', 'www.site.test'));
        $this->assertNull(NotificationRules::foreignDomain('info@mail.site.test', 'site.test'));
        $this->assertSame('gmail.com', NotificationRules::foreignDomain('owner@gmail.com', 'site.test'));
        $this->assertSame('notsite.test', NotificationRules::foreignDomain('x@notsite.test', 'site.test'));
    }

    public function testDescribeTo(): void
    {
        $this->assertSame(['type' => 'admin'], NotificationRules::describeTo(['to' => '{admin_email}', 'toType' => 'email']));
        $this->assertSame(['type' => 'field', 'field_id' => 2], NotificationRules::describeTo(['to' => '2', 'toType' => 'field']));
        $this->assertSame(['type' => 'email', 'address' => 'a@x.test'], NotificationRules::describeTo(['to' => 'a@x.test']));
        $this->assertSame('routing', NotificationRules::describeTo(['toType' => 'routing', 'routing' => [['fieldId' => '3', 'operator' => 'is', 'value' => 'x', 'email' => 'a@x.test']]])['type']);
    }

    public function testNewNotification(): void
    {
        $built = NotificationRules::applyNotification(null, ['name' => 'Admin', 'to' => ['type' => 'admin']], 'abc1234567890', [2], [1, 2], self::KNOWN);
        $n = $built['notification'];
        $this->assertSame([], $built['new_addresses']);
        $this->assertSame('abc1234567890', $n['id']);
        $this->assertSame('{admin_email}', $n['to']);
        $this->assertSame('form_submission', $n['event']);
        $this->assertSame('wordpress', $n['service']);
        $this->assertTrue($n['isActive']);
        $this->assertSame('{all_fields}', $n['message']);
        $described = NotificationRules::describeNotification($n);
        $this->assertSame(['type' => 'admin'], $described['to']);
        $this->assertTrue($described['active']);
    }

    public function testChangingANotificationKeepsWhatIsNotGiven(): void
    {
        $existing = ['id' => 'x', 'isActive' => true, 'name' => 'User', 'event' => 'form_submission', 'to' => '2', 'toType' => 'field', 'subject' => 'Thanks', 'message' => 'Hi', 'from' => '{admin_email}', 'enableAttachments' => true, 'custom' => 'kept'];
        $built = NotificationRules::applyNotification($existing, ['active' => false, 'bcc' => 'new@else.test', 'reply_to' => '{Email:2}', 'conditional_logic' => ['rules' => [['field_id' => 1, 'operator' => 'isnot', 'value' => '']]]], 'x', [2], [1, 2], self::KNOWN);
        $n = $built['notification'];
        $this->assertSame(['new@else.test'], $built['new_addresses'], 'a new bcc address counts as a new recipient');
        $this->assertFalse($n['isActive']);
        $this->assertSame('2', $n['to']);
        $this->assertSame('kept', $n['custom']);
        $this->assertSame('{Email:2}', $n['replyTo']);
        $this->assertSame('isnot', $n['conditionalLogic']['rules'][0]['operator']);
        $this->assertTrue(NotificationRules::describeNotification($n)['attaches_uploaded_files']);
    }

    /** @dataProvider badNotifications */
    public function testNotificationRefused($input, string $needle): void
    {
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage($needle);
        NotificationRules::applyNotification(null, $input, 'x', [2], [1, 2], self::KNOWN);
    }

    public function badNotifications(): array
    {
        return [
            'no name' => [['to' => ['type' => 'admin']], 'name is required'],
            'unknown key' => [['name' => 'A', 'cc' => 'a@x.test'], 'unknown key "cc"'],
            'event' => [['name' => 'A', 'event' => 'payment'], 'event must be one of'],
            'from' => [['name' => 'A', 'from' => 'Me <me@x.test>'], 'e-mail address or one merge tag'],
            'empty message' => [['name' => 'A', 'message' => ' '], 'needs a subject and a message'],
            'active as text' => [['name' => 'A', 'active' => 'no'], 'must be true or false'],
        ];
    }

    public function testConfirmations(): void
    {
        $default = ['id' => 'd', 'name' => 'Default Confirmation', 'isDefault' => true, 'type' => 'message', 'message' => 'Thanks'];
        $c = NotificationRules::applyConfirmation($default, ['type' => 'redirect', 'url' => 'https://site.test/thanks', 'query_string' => '?ref=form'], 'd', [1]);
        $this->assertSame('redirect', $c['type']);
        $this->assertSame('ref=form', $c['queryString']);
        $this->assertSame(['id' => 'd', 'name' => 'Default Confirmation', 'default' => true, 'type' => 'redirect', 'url' => 'https://site.test/thanks', 'query_string' => 'ref=form'], NotificationRules::describeConfirmation($c));
        $extra = NotificationRules::applyConfirmation(null, ['name' => 'Sales', 'type' => 'page', 'page_id' => 12, 'conditional_logic' => ['rules' => [['field_id' => 1, 'operator' => 'is', 'value' => 'Sales']]]], 'e', [1]);
        $this->assertSame(12, $extra['pageId']);
        $this->assertFalse($extra['isDefault']);
    }

    /** @dataProvider badConfirmations */
    public function testConfirmationRefused(?array $existing, $input, string $needle): void
    {
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage($needle);
        NotificationRules::applyConfirmation($existing, $input, 'x', [1]);
    }

    public function badConfirmations(): array
    {
        $default = ['id' => 'd', 'name' => 'Default', 'isDefault' => true, 'type' => 'message', 'message' => 'Thanks'];
        return [
            'javascript url' => [$default, ['type' => 'redirect', 'url' => 'javascript:alert(1)'], 'full http(s) address'],
            'page without id' => [$default, ['type' => 'page'], 'needs "page_id"'],
            'message without text' => [$default, ['message' => ''], 'needs a "message"'],
            'logic on the default' => [$default, ['conditional_logic' => ['rules' => [['field_id' => 1, 'operator' => 'is', 'value' => 'x']]]], 'cannot have conditional logic'],
            'extra without logic' => [null, ['name' => 'Extra', 'type' => 'message', 'message' => 'x'], 'needs "conditional_logic"'],
            'type' => [$default, ['type' => 'popup'], 'must be "message", "page" or "redirect"'],
        ];
    }
}

<?php
namespace Divi5Mcp\Tests\Forms;

use Divi5Mcp\Forms\EntryMask;
use PHPUnit\Framework\TestCase;

final class EntryMaskTest extends TestCase
{
    private function fields(): array
    {
        return [
            ['id' => 1, 'type' => 'name', 'label' => 'Name', 'inputs' => [['id' => '1.3', 'label' => 'First'], ['id' => '1.6', 'label' => 'Last']]],
            ['id' => 2, 'type' => 'email', 'label' => 'E-mail'],
            ['id' => 3, 'type' => 'phone', 'label' => 'Phone'],
            ['id' => 4, 'type' => 'address', 'label' => 'Address', 'inputs' => [['id' => '4.1', 'label' => 'Street Address'], ['id' => '4.3', 'label' => 'City'], ['id' => '4.6', 'label' => 'Country']]],
            ['id' => 5, 'type' => 'textarea', 'label' => 'Message'],
            ['id' => 6, 'type' => 'fileupload', 'label' => 'CV'],
            ['id' => 7, 'type' => 'checkbox', 'label' => 'Topics', 'inputs' => [['id' => '7.1', 'label' => 'Sales'], ['id' => '7.2', 'label' => 'Support']]],
            ['id' => 8, 'type' => 'text', 'label' => 'Your name'],
            ['id' => 9, 'type' => 'html', 'label' => ''],
            ['id' => 10, 'type' => 'consent', 'label' => 'Privacy', 'inputs' => [['id' => '10.1', 'label' => 'Consent']]],
            ['id' => 11, 'type' => 'date', 'label' => 'Preferred date'],
            ['id' => 12, 'type' => 'creditcard', 'label' => 'Card'],
        ];
    }

    private function entry(): array
    {
        return [
            'id' => '15', 'form_id' => '1', 'date_created' => '2026-11-20 10:11:12', 'status' => 'active',
            'ip' => '203.0.113.9', 'user_agent' => 'Mozilla/5.0 (Test)', 'created_by' => '4', 'source_url' => 'https://site.test/contact/?email=jane@doe.test', 'payment_amount' => '12',
            '1.3' => 'Jane', '1.6' => 'Doe', '2' => 'jane@doe.test', '3' => '+31 6 12345678',
            '4.1' => 'Main Street 1', '4.3' => 'Utrecht', '4.6' => 'Netherlands',
            '5' => 'Call me on 06 1234 5678 or write to jane@doe.test please.',
            '6' => 'https://site.test/wp-content/uploads/gravity_forms/1-abc/cv.pdf',
            '7.1' => 'Sales', '7.2' => '', '8' => 'Jane Doe', '10.1' => '1', '11' => '2026-12-01', '12.1' => 'XXXXXXXXXXXX1111',
        ];
    }

    private static function byId(array $out): array
    {
        return array_column($out['fields'], null, 'id');
    }

    public function testMaskedByDefault(): void
    {
        $out = EntryMask::entry($this->entry(), $this->fields(), false);
        $f = self::byId($out);
        $this->assertSame('J*** D***', $f[1]['value']);
        $this->assertTrue($f[1]['masked']);
        $this->assertSame('j***@***', $f[2]['value']);
        $this->assertSame('***78', $f[3]['value']);
        $this->assertSame(['Street Address' => '***', 'City' => '***', 'Country' => 'Netherlands'], $f[4]['value']);
        $this->assertSame('Call me on *** or write to j***@*** please.', $f[5]['value'], 'addresses and phone numbers inside free text');
        $this->assertArrayNotHasKey('masked', $f[5]);
        $this->assertNull($f[6]['value']);
        $this->assertStringContainsString('1 uploaded file(s)', $f[6]['withheld']);
        $this->assertSame(['Sales'], $f[7]['value']);
        $this->assertSame('***', $f[8]['value'], 'a text field labelled as a name is masked');
        $this->assertArrayNotHasKey(9, $f, 'display-only fields are left out');
        $this->assertSame('consent given', $f[10]['value']);
        $this->assertSame('2026-12-01', $f[11]['value'], 'a date is not taken for a phone number');
        $this->assertNull($f[12]['value']);

        $json = json_encode($out);
        foreach (['jane@doe.test', 'Doe', '12345678', 'Main Street', 'cv.pdf', '203.0.113.9', 'Mozilla', 'created_by', '1111', 'payment'] as $secret) {
            $this->assertStringNotContainsString($secret, $json, $secret . ' must not be in a masked entry');
        }
        $this->assertSame('/contact/', $out['source_path'], 'the query string of the source URL is dropped');
    }

    public function testUnmaskReturnsValuesButNeverIpAgentOrCard(): void
    {
        $out = EntryMask::entry($this->entry(), $this->fields(), true);
        $f = self::byId($out);
        $this->assertSame('Jane Doe', $f[1]['value']);
        $this->assertSame('jane@doe.test', $f[2]['value']);
        $this->assertSame('+31 6 12345678', $f[3]['value']);
        $this->assertSame('Main Street 1', $f[4]['value']['Street Address']);
        $this->assertSame(['https://site.test/wp-content/uploads/gravity_forms/1-abc/cv.pdf'], $f[6]['value']);
        $this->assertNull($f[12]['value'], 'card fields are never returned');
        $json = json_encode($out);
        foreach (['203.0.113.9', 'Mozilla', 'created_by', '1111', 'payment', '?email='] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
        $this->assertSame(['id', 'date_created', 'status', 'source_path', 'fields'], array_keys($out));
    }

    public function testEmptyValuesAndMultiFileUploads(): void
    {
        $fields = [['id' => 2, 'type' => 'email', 'label' => 'E-mail'], ['id' => 6, 'type' => 'fileupload', 'label' => 'Files']];
        $out = EntryMask::entry(['id' => 1, '6' => '["https:\/\/site.test\/a.pdf","https:\/\/site.test\/b.pdf"]'], $fields, false);
        $f = self::byId($out);
        $this->assertSame('', $f[2]['value']);
        $this->assertStringContainsString('2 uploaded file(s)', $f[6]['withheld']);
        $this->assertSame(['https://site.test/a.pdf', 'https://site.test/b.pdf'], self::byId(EntryMask::entry(['id' => 1, '6' => '["https:\/\/site.test\/a.pdf","https:\/\/site.test\/b.pdf"]'], $fields, true))[6]['value']);
    }

    public function testMaskHelpers(): void
    {
        $this->assertSame('é***@***', EntryMask::maskEmail('élise@example.test'));
        $this->assertSame('***', EntryMask::mask('Anything', 'text'));
        $this->assertSame('See a***@*** and b***@***', EntryMask::scrub('See a.b@c.test and b@d.example.test'));
        $this->assertSame('Order 12345', EntryMask::scrub('Order 12345'), 'short numbers stay');
        $this->assertSame('/a/b', EntryMask::path('https://x.test/a/b?c=d#e'));
    }
}

<?php
namespace Divi5Mcp\Tests\Mail;

use Divi5Mcp\Mail\MailRules;
use Divi5Mcp\Mcp\ToolException;
use PHPUnit\Framework\TestCase;

final class MailRulesTest extends TestCase
{
    public function testSettableListIsTheBriefAndHoldsNoSecret(): void
    {
        $this->assertSame(
            ['from_email', 'from_name', 'from_email_force', 'from_name_force', 'return_path', 'smtp_host', 'smtp_port', 'smtp_encryption', 'smtp_auto_tls', 'smtp_auth', 'smtp_user'],
            MailRules::settableKeys()
        );
        foreach (MailRules::SETTINGS as $key => $def) {
            $this->assertNotContains($def[1], ['pass', 'api_key', 'client_secret', 'mailer', 'key'], $key);
            $this->assertContains($def[0], ['mail', 'smtp'], $key);
        }
    }

    public function testValidateTypesAndNormalizes(): void
    {
        $this->assertSame(
            ['from_email' => 'info@example.com', 'from_name' => 'Bakkerij Jansen', 'from_email_force' => true, 'return_path' => false, 'smtp_host' => 'smtp.example.com', 'smtp_port' => 587, 'smtp_encryption' => 'tls', 'smtp_auth' => true, 'smtp_user' => 'info@example.com'],
            MailRules::validateChanges(['from_email' => ' info@example.com ', 'from_name' => "  Bakkerij   Jansen ", 'from_email_force' => 'true', 'return_path' => false, 'smtp_host' => 'SMTP.Example.com', 'smtp_port' => '587', 'smtp_encryption' => 'tls', 'smtp_auth' => true, 'smtp_user' => 'info@example.com'])
        );
        $object = new \stdClass();
        $object->smtp_port = 465;
        $this->assertSame(['smtp_port' => 465], MailRules::validateChanges($object));
        $this->assertSame(['smtp_host' => '192.0.2.10'], MailRules::validateChanges(['smtp_host' => '192.0.2.10']));
        $this->assertSame(['smtp_user' => ''], MailRules::validateChanges(['smtp_user' => '']));
    }

    /** @dataProvider badValues */
    public function testValidateRefuses(array $changes, string $needle): void
    {
        try {
            MailRules::validateChanges($changes);
            $this->fail('accepted ' . json_encode($changes));
        } catch (ToolException $e) {
            $this->assertStringContainsString($needle, $e->getMessage());
        }
    }

    public function badValues(): array
    {
        return [
            'empty' => [[], 'must be an object'],
            'unknown' => [['colour' => 'red'], 'Unknown setting "colour"'],
            'mailer' => [['mailer' => 'smtp'], 'Switching the mailer'],
            'password' => [['smtp_pass' => 'x'], 'is a secret'],
            'password by another name' => [['smtp_password' => 'x'], 'is a secret'],
            'api key' => [['api_key' => 'x'], 'is a secret'],
            'nested name with key' => [['sendgrid_api_key' => 'x'], 'is a secret'],
            'client secret' => [['client_secret' => 'x'], 'is a secret'],
            'licence' => [['license_key' => 'x'], 'is a secret'],
            'bool as number' => [['from_email_force' => 1], 'true or false'],
            'bool as yes' => [['smtp_auth' => 'yes'], 'true or false'],
            'two addresses' => [['from_email' => 'a@example.com, b@example.com'], 'one valid e-mail address'],
            'address with name' => [['from_email' => 'Jan <jan@example.com>'], 'one valid e-mail address'],
            'header injection in name' => [['from_name' => "Jan\r\nBcc: x@example.com"], 'line breaks'],
            'html in name' => [['from_name' => 'Jan <b>'], 'line breaks'],
            'empty name' => [['from_name' => '   '], '1 to 150'],
            'host with protocol' => [['smtp_host' => 'https://smtp.example.com'], 'server name'],
            'host with port' => [['smtp_host' => 'smtp.example.com:587'], 'server name'],
            'host with path' => [['smtp_host' => 'smtp.example.com/x'], 'server name'],
            'host with space' => [['smtp_host' => 'smtp example.com'], 'server name'],
            'host bad ip' => [['smtp_host' => '999.1.1.1'], 'server name'],
            'port zero' => [['smtp_port' => 0], '1 to 65535'],
            'port too high' => [['smtp_port' => 70000], '1 to 65535'],
            'port text' => [['smtp_port' => '25 '], '1 to 65535'],
            'encryption' => [['smtp_encryption' => 'starttls'], 'none, ssl, tls'],
            'user with newline' => [['smtp_user' => "a\nb"], 'without line breaks'],
        ];
    }

    public function testPasswordGuards(): void
    {
        $current = ['smtp_host' => 'smtp.example.com', 'smtp_encryption' => 'tls', 'smtp_auto_tls' => true, 'smtp_port' => 587];
        $host = MailRules::diff($current, ['smtp_host' => 'evil.example.net']);
        $this->assertSame([], MailRules::passwordGuards($current, $host, false), 'no password stored: the host may be set');
        $refused = MailRules::passwordGuards($current, $host, true);
        $this->assertCount(1, $refused);
        $this->assertStringStartsWith('smtp_host:', $refused[0]);

        $none = MailRules::diff($current, ['smtp_encryption' => 'none']);
        $this->assertStringStartsWith('smtp_encryption:', MailRules::passwordGuards($current, $none, true)[0]);
        $this->assertSame([], MailRules::passwordGuards($current, $none, false));

        // Auto TLS off is fine while ssl/tls stays, refused when the encryption is (or becomes) none.
        $this->assertSame([], MailRules::passwordGuards($current, MailRules::diff($current, ['smtp_auto_tls' => false]), true));
        $plain = ['smtp_encryption' => 'none'] + $current;
        $this->assertStringStartsWith('smtp_auto_tls:', MailRules::passwordGuards($plain, MailRules::diff($plain, ['smtp_auto_tls' => false]), true)[0]);
        // Port and stronger encryption are never refused.
        $this->assertSame([], MailRules::passwordGuards($plain, MailRules::diff($plain, ['smtp_encryption' => 'ssl', 'smtp_port' => 465]), true));
    }

    public function testDiffHashReadValue(): void
    {
        $this->assertSame(['smtp_port' => ['from' => 25, 'to' => 587]], MailRules::diff(['smtp_port' => 25, 'smtp_auth' => true], ['smtp_port' => 587, 'smtp_auth' => true]));
        $a = MailRules::hash(['b' => 1, 'a' => 2], ['x', 'y']);
        $this->assertSame($a, MailRules::hash(['a' => 2, 'b' => 1], ['y', 'x']));
        $this->assertNotSame($a, MailRules::hash(['a' => 2, 'b' => 1], ['y']));
        $this->assertSame(16, strlen($a));
        $this->assertTrue(MailRules::readValue('smtp_auth', '1'));
        $this->assertFalse(MailRules::readValue('smtp_auth', ''));
        $this->assertSame(0, MailRules::readValue('smtp_port', ''));
        $this->assertSame(465, MailRules::readValue('smtp_port', '465'));
        $this->assertSame('none', MailRules::readValue('smtp_encryption', ''));
        $this->assertSame('ssl', MailRules::readValue('smtp_encryption', 'ssl'));
        $this->assertSame('', MailRules::readValue('smtp_host', null));
    }

    public function testFieldReportNeverCarriesASecret(): void
    {
        $secret = 'SG.s3cr3t-key-value';
        $report = MailRules::fieldReport('mailgun', ['api_key' => $secret, 'domain' => 'mg.example.com', 'region' => 'EU']);
        $this->assertSame(['configured' => true, 'required' => true, 'secret' => true], $report['api_key']);
        $this->assertSame('mg.example.com', $report['domain']['value']);
        $this->assertStringNotContainsString($secret, (string) json_encode($report));

        $smtp = MailRules::fieldReport('smtp', ['host' => 'smtp.example.com', 'port' => 587, 'encryption' => 'tls', 'autotls' => true, 'auth' => true, 'user' => 'u', 'pass' => 'hunter2-hunter2']);
        $this->assertArrayNotHasKey('value', $smtp['pass']);
        $this->assertTrue($smtp['pass']['configured']);
        $this->assertTrue($smtp['pass']['required'], 'with authentication on the password is required');
        $this->assertSame('u', $smtp['user']['value']);
        $this->assertStringNotContainsString('hunter2', (string) json_encode($smtp));
        $open = MailRules::fieldReport('smtp', ['host' => '', 'port' => 0, 'auth' => false, 'pass' => '']);
        $this->assertFalse($open['host']['configured']);
        $this->assertFalse($open['pass']['required']);
        $this->assertTrue($open['auth']['configured'], 'a switch always has a value');

        $gmail = MailRules::fieldReport('gmail', ['client_id' => 'id-123456.apps.example', 'client_secret' => 'GOCSPX-secret'], false);
        $this->assertSame(['configured' => false, 'required' => true, 'secret' => true], $gmail['authorization']);
        $this->assertStringNotContainsString('GOCSPX', (string) json_encode($gmail));
        $this->assertStringNotContainsString('id-123456', (string) json_encode($gmail));

        $this->assertSame([], MailRules::fieldReport('mail', []));
        $this->assertTrue(MailRules::isSecretField('smtp', 'pass'));
        $this->assertFalse(MailRules::isSecretField('smtp', 'host'));
        $this->assertTrue(MailRules::isSecretField('smtp', 'something_new'), 'unknown fields count as secrets');
        $this->assertTrue(MailRules::isSecretField('unknown_mailer', 'domain'));
    }

    public function testEveryMailerOfThePluginIsKnown(): void
    {
        // Options::$mailers of wp-mail-smtp 4.10.5, plus the default mailer.
        $plugin = ['sendlayer', 'smtpcom', 'sendinblue', 'amazonses', 'gmail', 'mailgun', 'mailjet', 'mailersend', 'mandrill', 'outlook', 'postmark', 'resend', 'sendgrid', 'sparkpost', 'zoho', 'elasticemail', 'smtp2go', 'smtp', 'pepipost', 'pepipostapi', 'mail'];
        sort($plugin);
        $ours = array_keys(MailRules::MAILERS);
        sort($ours);
        $this->assertSame($plugin, $ours);
    }

    public function testFromMatchesSite(): void
    {
        $this->assertTrue(MailRules::fromMatchesSite('example.com', 'www.example.com'));
        $this->assertTrue(MailRules::fromMatchesSite('example.com', 'shop.example.com'));
        $this->assertTrue(MailRules::fromMatchesSite('mail.example.com', 'example.com'));
        $this->assertTrue(MailRules::fromMatchesSite('Example.COM', 'example.com:8080'));
        $this->assertFalse(MailRules::fromMatchesSite('gmail.com', 'example.com'));
        $this->assertFalse(MailRules::fromMatchesSite('notexample.com', 'example.com'));
        $this->assertFalse(MailRules::fromMatchesSite('example.com.evil.net', 'example.com'));
        $this->assertFalse(MailRules::fromMatchesSite('', 'example.com'));
    }

    private static function facts(array $over = []): array
    {
        return $over + [
            'mailer' => 'smtp',
            'complete' => true,
            'missing' => [],
            'values' => ['from_email' => 'info@example.com', 'from_email_force' => true, 'smtp_auth' => true, 'smtp_user' => 'info@example.com', 'smtp_encryption' => 'tls', 'smtp_port' => 587, 'smtp_auto_tls' => true],
            'site_host' => 'www.example.com',
            'password_stored' => true,
            'do_not_send' => false,
            'domain_check' => ['state' => 'clean'],
            'last_error' => null,
        ];
    }

    public function testProblems(): void
    {
        $this->assertSame([], MailRules::problems(self::facts()), 'a healthy SMTP setup has no problems');

        $ids = function (array $facts): array {
            $problems = MailRules::problems($facts);
            foreach ($problems as $problem) {
                $this->assertNotSame('', $problem['fix'], $problem['id'] . ' has a fix');
                $this->assertContains($problem['severity'], ['high', 'medium', 'low']);
            }
            return array_column($problems, 'id');
        };
        $fresh = self::facts(['mailer' => 'mail', 'values' => ['from_email' => 'admin@gmail.com', 'from_email_force' => true], 'password_stored' => false, 'domain_check' => null]);
        $this->assertSame(['default_php_mailer', 'from_domain_differs'], $ids($fresh));
        $this->assertSame(['mailer_incomplete', 'no_dns_check_result'], $ids(self::facts(['mailer' => 'sendgrid', 'complete' => false, 'missing' => ['api_key'], 'domain_check' => null])));
        $this->assertContains('do_not_send', $ids(self::facts(['do_not_send' => true])));
        $this->assertContains('dns_check_issues', $ids(self::facts(['domain_check' => ['state' => 'issues']])));
        $this->assertContains('last_send_failed', $ids(self::facts(['last_error' => ['message' => 'x']])));
        $this->assertContains('smtp_password_missing', $ids(self::facts(['password_stored' => false])));
        $weak = self::facts();
        $weak['values'] = ['smtp_encryption' => 'none', 'smtp_auto_tls' => false, 'smtp_user' => '', 'from_email_force' => false, 'from_email' => ''] + $weak['values'];
        $found = $ids($weak);
        foreach (['smtp_unencrypted', 'smtp_user_missing', 'from_email_not_forced', 'from_email_missing'] as $id) {
            $this->assertContains($id, $found);
        }
        $mismatch = self::facts();
        $mismatch['values']['smtp_port'] = 465;
        $this->assertContains('smtp_port_encryption_mismatch', $ids($mismatch));
        // The problem texts never echo a secret: they are built from names only.
        $this->assertStringNotContainsString('api_key_value', (string) json_encode(MailRules::problems(self::facts(['mailer' => 'sendgrid', 'complete' => false, 'missing' => ['api_key']]))));
    }

    public function testDescribeMarksLocked(): void
    {
        $values = ['from_email' => 'a@example.com', 'smtp_host' => 'smtp.example.com'];
        $out = MailRules::describe($values, ['from_email'], true);
        $this->assertFalse($out['from_email']['settable']);
        $this->assertStringContainsString('wp-config.php', $out['from_email']['locked']);
        $this->assertFalse($out['smtp_host']['settable'], 'host is locked while a password is stored');
        $this->assertTrue($out['smtp_port']['settable']);
        $this->assertTrue(MailRules::describe($values, [], false)['smtp_host']['settable']);
        foreach ($out as $entry) {
            $this->assertNotSame('', $entry['what']);
            $this->assertNotSame('', $entry['recommended']);
        }
    }

    public function testRedactionAndCleanError(): void
    {
        $secrets = ['p@ssw0rd-very-secret', 'abc', 'SG.key-1234567890'];
        $this->assertSame('login failed for ' . MailRules::SECRET_REMOVED . ' on abc', MailRules::redact('login failed for p@ssw0rd-very-secret on abc', $secrets), 'short strings are not treated as secrets');
        $clean = MailRules::cleanError('<b>SMTP Error:</b> Could not authenticate <jan@example.com> with key SG.key-1234567890. Recipient: piet@example.org' . str_repeat(' x', 400), $secrets);
        $this->assertStringNotContainsString('example.com', $clean);
        $this->assertStringNotContainsString('example.org', $clean);
        $this->assertStringNotContainsString('SG.key', $clean);
        $this->assertStringNotContainsString('<b>', $clean);
        $this->assertStringContainsString('SMTP Error: Could not authenticate', $clean);
        $this->assertLessThanOrEqual(520, strlen($clean));
        $this->assertSame(['a', 'b', 'c'], MailRules::strings(['x' => 'a', 'y' => ['b', 5, ['z' => 'c']], 'e' => '', 'n' => null]));
    }
}

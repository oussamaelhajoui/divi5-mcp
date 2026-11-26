<?php
namespace Divi5Mcp\Tests\Admin;

use Divi5Mcp\Admin\FixedLimits;
use Divi5Mcp\Mcp\ToolException;
use PHPUnit\Framework\TestCase;

final class FixedLimitsTest extends TestCase
{
    private function refused(callable $fn, string $needle): void
    {
        try {
            $fn();
            $this->fail('expected a refusal');
        } catch (ToolException $e) {
            $this->assertStringContainsString($needle, $e->getMessage());
        }
    }

    public function testOwnAccountCannotBeDeletedOrRoleChanged(): void
    {
        $this->refused(function () {
            FixedLimits::userDeletion(1, 1, true, 5);
        }, 'cannot delete itself');
        $this->refused(function () {
            FixedLimits::roleChange(1, 1, true, 'editor', 5);
        }, 'its own role');
        $this->refused(function () {
            FixedLimits::roleChange(3, 3, false, 'administrator', 5);
        }, 'its own role');
    }

    public function testLastAdministratorIsProtected(): void
    {
        $this->refused(function () {
            FixedLimits::userDeletion(2, 1, true, 1);
        }, 'last administrator');
        $this->refused(function () {
            FixedLimits::roleChange(2, 1, true, 'editor', 1);
        }, 'last administrator');
        FixedLimits::roleChange(2, 1, true, 'administrator', 1);
        FixedLimits::userDeletion(2, 1, true, 2);
        FixedLimits::roleChange(2, 1, true, 'editor', 2);
        FixedLimits::userDeletion(2, 5, false, 1);
        $this->addToAssertionCount(4);
    }

    public function testRoleEscalationIsRefused(): void
    {
        $actor = ['read' => true, 'list_users' => true, 'create_users' => true, 'edit_posts' => true];
        $this->refused(function () use ($actor) {
            FixedLimits::assignableRole('editor', ['subscriber', 'editor'], ['read' => true, 'edit_others_posts' => true, 'edit_posts' => true], $actor);
        }, 'edit_others_posts');
        $this->refused(function () use ($actor) {
            FixedLimits::assignableRole('administrator', ['subscriber'], ['read' => true], $actor);
        }, 'not assignable');
        FixedLimits::assignableRole('subscriber', ['subscriber', 'editor'], ['read' => true, 'level_0' => true, 'denied' => false], $actor + ['level_0' => true]);
        $this->addToAssertionCount(1);
    }

    public function testAnAdministratorMayGiveSiteManagerRolesWhichArePrivileged(): void
    {
        $admin = array_fill_keys(array_merge(FixedLimits::MANAGER_CAPS, ['read', 'edit_posts']), true);
        foreach (FixedLimits::MANAGER_CAPS as $cap) {
            $roleCaps = ['read' => true, $cap => true];
            FixedLimits::assignableRole('custom', ['custom'], $roleCaps, $admin);
            $this->assertTrue(FixedLimits::privilegedRole($roleCaps), $cap);
        }
        FixedLimits::assignableRole('administrator', ['administrator', 'editor'], $admin, $admin);
        $this->assertTrue(FixedLimits::privilegedRole($admin));
        $plain = ['read' => true, 'edit_posts' => true, 'manage_options' => false];
        FixedLimits::assignableRole('editor', ['administrator', 'editor'], $plain, $admin);
        $this->assertFalse(FixedLimits::privilegedRole($plain));
    }

    public function testPrivilegedRolesStillNeedTheCallersCapabilities(): void
    {
        $manager = ['read' => true, 'list_users' => true, 'create_users' => true, 'promote_users' => true];
        $this->refused(function () use ($manager) {
            FixedLimits::assignableRole('administrator', ['administrator'], ['read' => true, 'manage_options' => true, 'list_users' => true], $manager);
        }, 'capabilities you do not have');
    }

    public function testNetworkRolesAreNeverGiven(): void
    {
        foreach (['delete_users', 'remove_users', 'list_users', 'edit_files', 'edit_themes', 'install_themes', 'switch_themes', 'delete_themes', 'update_core', 'update_plugins', 'update_themes', 'delete_plugins', 'unfiltered_upload', 'export', 'import', 'manage_network_users', 'manage_network_plugins'] as $cap) {
            $this->assertSame($cap, FixedLimits::managerCapability(['read' => true, $cap => true]), $cap);
        }
        $this->assertNull(FixedLimits::managerCapability(['read' => true, 'edit_posts' => true, 'manage_options' => false]));
        $this->assertSame('manage_network_options', FixedLimits::networkCapability(['read' => true, 'manage_network_options' => true]));
        $this->assertNull(FixedLimits::networkCapability(['manage_network_options' => false, 'manage_options' => true]));
        $this->refused(function () {
            FixedLimits::assignableRole('net', ['net'], ['read' => true, 'manage_network_options' => true], ['read' => true, 'manage_network_options' => true]);
        }, 'never given');
    }

    public function testNotableCapsPutSiteManagerCapabilitiesFirst(): void
    {
        $this->assertSame(['manage_options', 'promote_users', 'edit_posts', 'read'], FixedLimits::notableCaps(['read' => true, 'promote_users' => true, 'edit_posts' => true, 'manage_options' => true]));
    }

    public function testProtectedAccounts(): void
    {
        // the connected account, the admin_email user and listed IDs are protected
        $this->assertNotNull(FixedLimits::protectedReason(4, 4, 'a@example.test', 'owner@example.test', []));
        $this->assertStringContainsString('administration e-mail', (string) FixedLimits::protectedReason(4, 5, 'Owner@Example.test ', 'owner@example.test', []));
        $this->assertStringContainsString('Protected accounts', (string) FixedLimits::protectedReason(4, 6, 'b@example.test', 'owner@example.test', ['6']));
        $this->assertNull(FixedLimits::protectedReason(4, 7, 'c@example.test', 'owner@example.test', [6]));
        $this->assertNull(FixedLimits::protectedReason(4, 7, '', '', []), 'an empty admin_email protects nobody by e-mail');
        foreach (['delete', 'edit'] as $action) {
            $this->refused(function () use ($action) {
                FixedLimits::notProtected(4, 5, 'owner@example.test', 'owner@example.test', [], $action);
            }, 'protected account');
        }
        $this->refused(function () {
            FixedLimits::notProtected(4, 4, 'x@example.test', 'owner@example.test', [], 'edit');
        }, 'connected account');
        FixedLimits::notProtected(4, 9, 'x@example.test', 'owner@example.test', [6], 'delete');
        $this->refused(function () {
            FixedLimits::notSuperAdmin(true, 'delete');
        }, 'super admin');
        FixedLimits::notSuperAdmin(false, 'delete');
    }

    public function testReassignmentAndNotification(): void
    {
        $this->refused(function () {
            FixedLimits::reassignment(5, null, false, 3);
        }, 'reassign_to" is required');
        FixedLimits::reassignment(5, null, false, 0);
        $this->refused(function () {
            FixedLimits::reassignment(5, 5, true, 3);
        }, 'another user');
        $this->refused(function () {
            FixedLimits::reassignment(5, 99, false, 3);
        }, 'no user with ID 99');
        FixedLimits::reassignment(5, 6, true, 3);
        $this->assertTrue(FixedLimits::forcedNotification(true, false));
        $this->assertTrue(FixedLimits::forcedNotification(false, true));
        $this->assertFalse(FixedLimits::forcedNotification(false, false));
    }
    public function testNotableCapsForThePreview(): void
    {
        $this->assertSame(['edit_posts', 'read', 'upload_files'], FixedLimits::notableCaps(['upload_files' => true, 'read' => true, 'level_2' => true, 'edit_posts' => true, 'x' => false]));
        $many = array_fill_keys(array_map(function ($i) {
            return 'cap_' . str_pad((string) $i, 2, '0', STR_PAD_LEFT);
        }, range(1, 25)), true);
        $this->assertSame('... 5 more', FixedLimits::notableCaps($many)[20]);
    }

    public function testPluginProtectionLevels(): void
    {
        $self = 'divi5-mcp/divi5-mcp.php';
        $this->assertSame('locked', \Divi5Mcp\Admin\PluginProtection::level($self, $self, ['Divi']));
        $this->assertSame('locked', \Divi5Mcp\Admin\PluginProtection::level('divi-builder/divi-builder.php', $self, ['Divi']));
        $this->assertSame('locked', \Divi5Mcp\Admin\PluginProtection::level('Divi/helper.php', $self, ['Divi', 'Divi-child']));
        foreach (['wordfence/wordfence.php', 'sg-security/sg-security.php', 'two-factor/two-factor.php', 'better-wp-security/better-wp-security.php', 'limit-login-attempts-reloaded/x.php', 'really-simple-ssl/rlrsssl.php', 'wp-2fa/wp-2fa.php', 'all-in-one-wp-security-and-firewall/wp-security.php'] as $file) {
            $this->assertSame('security', \Divi5Mcp\Admin\PluginProtection::level($file, $self, ['Divi']), $file);
        }
        $this->assertSame('security', \Divi5Mcp\Admin\PluginProtection::level('my-guard/g.php', $self, [], ['my-guard']));
        $this->assertNull(\Divi5Mcp\Admin\PluginProtection::level('hello-dolly/hello.php', $self, ['Divi']));
        $this->assertSame('The Divi Builder plugin', \Divi5Mcp\Admin\PluginProtection::lockedReason('divi-builder/divi-builder.php', $self));
    }

    public function testProtectedPluginsAndSecretNames(): void
    {
        $protected = ['divi5-mcp/divi5-mcp.php' => 'This MCP plugin'];
        $this->refused(function () use ($protected) {
            FixedLimits::pluginChange('divi5-mcp/divi5-mcp.php', 'deactivated', $protected);
        }, 'This MCP plugin cannot be deactivated');
        FixedLimits::pluginChange('hello.php', 'deactivated', $protected);
        $this->assertTrue(FixedLimits::isSecretName('mailserver_pass'));
        $this->assertTrue(FixedLimits::isSecretName('AUTH_SALT'));
        $this->assertTrue(FixedLimits::isSecretName('_application_passwords'));
        $this->assertFalse(FixedLimits::isSecretName('blogname'));
    }
}

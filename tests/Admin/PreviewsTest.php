<?php
namespace Divi5Mcp\Tests\Admin;

use Divi5Mcp\Admin\FixedLimits;
use Divi5Mcp\Admin\Previews;
use Divi5Mcp\Mcp\ToolException;
use PHPUnit\Framework\TestCase;

final class PreviewsTest extends TestCase
{
    public function testUserCreatePreviewNeverMentionsAPasswordValue(): void
    {
        $p = Previews::userCreate('jan', 'jan@example.test', 'editor', '', false);
        $this->assertSame('Create the user "jan" (jan@example.test) with the role "editor".', $p['summary']);
        $this->assertSame('jan', $p['details']['display_name']);
        $this->assertStringContainsString('never shown', $p['details']['password']);
        $this->assertStringContainsString('password reset link', $p['details']['notification']);
        $this->assertStringContainsString('set a password', Previews::userCreate('a', 'a@b.c', 'author', 'A', true)['details']['notification']);
    }

    public function testRolePreviewsListTheCapabilities(): void
    {
        $c = Previews::userCreate('jan', 'jan@example.test', 'author', '', false, ['edit_posts', 'publish_posts', 'upload_files']);
        $this->assertSame('Create the user "jan" (jan@example.test) with the role "author", which can: edit_posts, publish_posts, upload_files.', $c['summary']);
        $u = Previews::userUpdate(5, 'jan', ['role' => ['old' => 'contributor', 'new' => 'author']], ['edit_posts', 'upload_files']);
        $this->assertStringContainsString('(the new role, which can: edit_posts, upload_files)', $u['summary']);
        $this->assertSame(['edit_posts', 'upload_files'], $u['role_capabilities']);
    }

    public function testPrivilegedRolePreviewsWarnInCapitals(): void
    {
        $c = Previews::userCreate('boss', 'boss@example.test', 'administrator', '', true, ['manage_options', 'install_plugins'], true);
        $this->assertStringStartsWith('THIS GRANTS FULL CONTROL OF THE SITE', $c['summary']);
        $this->assertStringContainsString('which can: manage_options, install_plugins', $c['summary']);
        $this->assertStringContainsString('always', $c['details']['notification']);
        $this->assertStringContainsString('FULL CONTROL', $c['warnings'][0]);
        $u = Previews::userUpdate(5, 'jan', ['role' => ['old' => 'subscriber', 'new' => 'administrator']], ['manage_options'], true);
        $this->assertStringStartsWith('THIS GRANTS FULL CONTROL OF THE SITE: role "administrator"', $u['summary']);
        $this->assertStringContainsString('FULL CONTROL', $u['warnings'][0]);
        $demote = Previews::userUpdate(6, 'boss', ['role' => ['old' => 'administrator', 'new' => 'editor']], ['edit_posts'], false, true);
        $this->assertStringStartsWith('THIS REMOVES ADMINISTRATOR RIGHTS FROM "boss"', $demote['summary']);
        $del = Previews::userDelete(6, 'boss', ['administrator'], 0, '', [], true);
        $this->assertStringStartsWith('THIS DELETES AN ADMINISTRATOR ACCOUNT', $del['summary']);
        $this->assertStringContainsString('own 0 item(s)', $del['summary']);
        $plain = Previews::userUpdate(5, 'jan', ['display_name' => ['old' => 'a', 'new' => 'b']], [], true);
        $this->assertStringNotContainsString('FULL CONTROL', $plain['summary']);
    }

    public function testUserUpdateAndDeletePreviews(): void
    {
        $u = Previews::userUpdate(5, 'jan', ['role' => ['old' => 'author', 'new' => 'editor']]);
        $this->assertSame('Update user 5 "jan": role: "author" -> "editor".', $u['summary']);
        $this->assertNotEmpty($u['warnings']);

        $d = Previews::userDelete(5, 'jan', ['author'], 1, 'admin', ['page' => 2, 'post' => 3]);
        $this->assertSame('Delete user 5 "jan" (author) and reassign 5 item(s) of content (2 page, 3 post) to user 1 "admin".', $d['summary']);
        $this->assertStringContainsString('permanently', $d['cannot_be_undone']);
        $this->assertEquals(new \stdClass(), Previews::userDelete(5, 'jan', [], 1, 'admin', [])['content_to_reassign']);
    }

    public function testMoreCapableTargetIsProtected(): void
    {
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('manage_options');
        FixedLimits::targetWithinActor(['read' => true, 'manage_options' => true], ['read' => true, 'delete_users' => true], 'delete');
    }

    public function testEquallyCapableTargetIsAllowed(): void
    {
        FixedLimits::targetWithinActor(['read' => true, 'x' => false], ['read' => true], 'delete');
        $this->addToAssertionCount(1);
    }
}

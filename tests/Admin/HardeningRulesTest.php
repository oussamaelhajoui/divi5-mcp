<?php
namespace Divi5Mcp\Tests\Admin;

use Divi5Mcp\Admin\HardeningRules;
use Divi5Mcp\Mcp\ToolException;
use PHPUnit\Framework\TestCase;

final class HardeningRulesTest extends TestCase
{
    private function facts(array $over = []): array
    {
        return array_replace_recursive([
            'options' => [
                'default_comment_status' => 'open', 'default_ping_status' => 'open', 'default_pingback_flag' => '1',
                'comment_registration' => '0', 'comment_moderation' => '0', 'close_comments_for_old_posts' => '0',
                'users_can_register' => '0', 'default_role' => 'subscriber', 'home' => 'https://example.test', 'siteurl' => 'https://example.test',
            ],
            'switches' => [],
            'open_posts' => 4,
            'admins' => ['jan'],
            'admin_login_role' => '',
            'app_passwords' => ['jan' => 1],
            'xmlrpc_enabled' => true,
            'constants' => ['DISALLOW_FILE_EDIT' => false, 'WP_DEBUG' => false, 'WP_DEBUG_DISPLAY' => true, 'WP_DEBUG_LOG' => false],
            'loopback' => ['rest_users' => ['status' => 200], 'author' => ['status' => 301, 'location' => 'https://example.test/author/jan/'], 'readme' => ['status' => 404]],
            'updates' => ['core' => false, 'plugins' => 2, 'themes' => 0],
            'auto_updates' => ['core' => 'minor'],
            'generator' => true,
            'security_plugins' => [],
            'table_prefix' => 'wp_',
        ], $over);
    }

    private function byId(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            $out[$item['id']] = $item;
        }
        return $out;
    }

    public function testSiteGroundSecurityEnforcedItemsAreOk(): void
    {
        $b = $this->byId(HardeningRules::evaluate($this->facts([
            'xmlrpc_enabled' => false,
            'generator' => false,
            'loopback' => ['rest_users' => ['status' => 401]],
            'siteground_security' => ['disable_xmlrpc' => true, 'hide_version' => true, 'hide_rest_users' => true],
        ])));
        foreach (['disable_xmlrpc', 'hide_version', 'hide_rest_users'] as $id) {
            $this->assertSame('ok', $b[$id]['status'], $id);
            $this->assertSame('enforced by SiteGround Security', $b[$id]['current']);
            $this->assertStringContainsString('leave this plugin\'s switch off', $b[$id]['how']);
        }
        $this->assertSame('warn', $b['disable_file_editor']['status'], 'not enforced: unchanged');
        $this->assertSame('warn', $b['block_author_enumeration']['status']);
    }

    public function testSiteGroundNeverOverridesAMeasuredWarning(): void
    {
        // XML-RPC is still reachable by the loopback check although SiteGround says it blocks it.
        $b = $this->byId(HardeningRules::evaluate($this->facts(['xmlrpc_enabled' => true, 'loopback' => ['xmlrpc' => ['status' => 405]], 'siteground_security' => ['disable_xmlrpc' => true]])));
        $this->assertSame('warn', $b['disable_xmlrpc']['status']);
        $this->assertSame('SiteGround Security reports this as enforced but the live check disagrees.', $b['disable_xmlrpc']['note']);
        $this->assertNotSame('enforced by SiteGround Security', $b['disable_xmlrpc']['current']);
    }

    public function testSiteGroundHideVersionIsJudgedByARealPageRequest(): void
    {
        $sg = ['siteground_security' => ['hide_version' => true]];
        $b = $this->byId(HardeningRules::evaluate($this->facts($sg + ['generator' => true, 'loopback' => ['generator' => ['status' => 200, 'emitted' => false]]])));
        $this->assertSame('ok', $b['hide_version']['status']);
        $this->assertSame('enforced by SiteGround Security', $b['hide_version']['current']);
        $b = $this->byId(HardeningRules::evaluate($this->facts($sg + ['generator' => false, 'loopback' => ['generator' => ['status' => 200, 'emitted' => true]]])));
        $this->assertSame('warn', $b['hide_version']['status']);
        $this->assertArrayHasKey('note', $b['hide_version']);
        $b = $this->byId(HardeningRules::evaluate($this->facts($sg + ['generator' => true])));
        $this->assertSame('ok', $b['hide_version']['status'], 'not measured: SiteGround\'s word counts');
    }

    public function testSiteGroundFileEditorIsNotMeasurableFromRest(): void
    {
        $b = $this->byId(HardeningRules::evaluate($this->facts(['siteground_security' => ['disable_file_editor' => true]])));
        $this->assertSame('ok', $b['disable_file_editor']['status']);
        $this->assertSame('enforced by SiteGround Security', $b['disable_file_editor']['current']);
    }

    public function testChecklistShapeAndStatuses(): void
    {
        $items = HardeningRules::evaluate($this->facts());
        $this->assertGreaterThanOrEqual(25, count($items));
        foreach ($items as $item) {
            $this->assertSame(['id', 'title', 'status', 'current', 'recommended', 'can_fix', 'how'], array_keys($item));
            $this->assertContains($item['status'], ['ok', 'warn', 'fail', 'unknown']);
            $this->assertNotSame('', $item['how']);
            $this->assertSame($item['can_fix'], in_array($item['id'], HardeningRules::fixableIds(), true), $item['id']);
        }
        $this->assertSame([], array_diff(HardeningRules::fixableIds(), array_column($items, 'id')), 'every fix has an audit item');
        $b = $this->byId($items);
        $this->assertSame('warn', $b['close_comments_default']['status']);
        $this->assertSame('warn', $b['hide_rest_users']['status']);
        $this->assertSame('warn', $b['block_author_enumeration']['status']);
        $this->assertSame('ok', $b['readme_html']['status']);
        $this->assertSame('unknown', $b['directory_listing']['status']);
        $this->assertSame('warn', $b['updates']['status']);
        $this->assertSame('ok', $b['https']['status']);
        $this->assertSame('warn', $b['table_prefix']['status']);
        $this->assertSame(['count' => 1, 'logins' => ['jan']], $b['administrators']['current']);
    }

    public function testSwitchesAndDangerousCombinations(): void
    {
        $b = $this->byId(HardeningRules::evaluate($this->facts([
            'switches' => ['hide_rest_users' => true, 'block_author_enumeration' => true, 'hide_version' => true, 'disable_file_editor' => true],
            'loopback' => ['rest_users' => null, 'author' => null],
            'options' => ['users_can_register' => '1', 'default_role' => 'editor', 'home' => 'http://example.test'],
            'constants' => ['WP_DEBUG' => true, 'WP_DEBUG_DISPLAY' => true, 'WP_DEBUG_LOG' => true],
            'loopback_extra' => null,
            'admin_login_role' => 'administrator',
        ])));
        $this->assertSame('ok', $b['hide_rest_users']['status']);
        $this->assertSame('ok', $b['block_author_enumeration']['status']);
        $this->assertSame('ok', $b['hide_version']['status']);
        $this->assertSame('ok', $b['disable_file_editor']['status']);
        $this->assertSame('fail', $b['users_can_register']['status']);
        $this->assertSame('fail', $b['default_role']['status']);
        $this->assertSame('fail', $b['https']['status']);
        $this->assertSame('fail', $b['debug_display']['status']);
        $this->assertSame('unknown', $b['debug_log']['status']);
        $this->assertSame('fail', $b['admin_username']['status']);
        $reachable = $this->byId(HardeningRules::evaluate($this->facts(['constants' => ['WP_DEBUG_LOG' => true], 'loopback' => ['debug_log' => ['status' => 200]]])));
        $this->assertSame('fail', $reachable['debug_log']['status']);
    }

    public function testAllowListAndPlan(): void
    {
        foreach ([null, [], 'x', ['users_can_register', 'enable_registration'], [1], ['a' => 'pingbacks']] as $bad) {
            try {
                HardeningRules::validateItems($bad);
                $this->fail('expected a refusal');
            } catch (ToolException $e) {
                $this->assertStringContainsString('Valid ids', $e->getMessage());
            }
        }
        $this->assertSame(['pingbacks', 'disable_xmlrpc'], HardeningRules::validateItems(['pingbacks', 'disable_xmlrpc', 'pingbacks']));

        $plan = HardeningRules::plan(
            ['close_comments_default', 'users_can_register', 'default_role', 'disable_xmlrpc', 'hide_version', 'close_comments_existing'],
            ['default_comment_status' => 'open', 'users_can_register' => '0', 'default_role' => 'author'],
            ['hide_version' => true],
            12
        );
        $this->assertSame(['default_comment_status' => ['old' => 'open', 'new' => 'closed'], 'default_role' => ['old' => 'author', 'new' => 'subscriber']], $plan['options']);
        $this->assertSame(['disable_xmlrpc' => true], $plan['switches']);
        $this->assertSame(['users_can_register', 'hide_version'], $plan['unchanged']);
        $this->assertSame(12, $plan['close_posts']);
        $this->assertFalse($plan['irreversible']);
        $this->assertStringContainsString('breaks the WordPress mobile app and Jetpack', implode(' ', $plan['warnings']));
        $big = HardeningRules::plan(['close_comments_existing'], [], [], 5001);
        $this->assertTrue($big['irreversible']);
        $this->assertStringContainsString('confirm_irreversible', implode(' ', $big['warnings']));
        $this->assertSame([], HardeningRules::plan(['users_can_register'], ['users_can_register' => false], [], 0)['options'], 'registration is only ever turned off');
    }

    public function testUserNameExposureAndTheSitemapSwitch(): void
    {
        $this->assertContains('hide_user_sitemap', HardeningRules::fixableIds());
        $exposed = $this->byId(HardeningRules::evaluate($this->facts(['switches' => ['block_author_enumeration' => true], 'user_sitemap' => true])));
        $this->assertSame('warn', $exposed['hide_user_sitemap']['status']);
        $this->assertSame('warn', $exposed['block_author_enumeration']['status'], 'not ok while the user sitemap still lists users');
        $hidden = $this->byId(HardeningRules::evaluate($this->facts(['switches' => ['block_author_enumeration' => true, 'hide_user_sitemap' => true], 'user_sitemap' => true])));
        $this->assertSame('ok', $hidden['hide_user_sitemap']['status']);
        $this->assertSame('ok', $hidden['block_author_enumeration']['status']);
        $this->assertStringNotContainsString('never demotes', $exposed['administrators']['how']);
        $plan = HardeningRules::plan(['hide_user_sitemap'], [], [], 0);
        $this->assertSame(['hide_user_sitemap' => true], $plan['switches']);
    }

    public function testRestoreNeverTurnsRegistrationOnSilently(): void
    {
        $this->assertNull(HardeningRules::restoreProblem(['default_comment_status' => 'open'], false));
        $this->assertNull(HardeningRules::restoreProblem(['users_can_register' => '0'], false));
        $this->assertStringContainsString('allow_registration_on', (string) HardeningRules::restoreProblem(['users_can_register' => '1'], false));
        $this->assertNull(HardeningRules::restoreProblem(['users_can_register' => '1', 'default_role' => 'subscriber'], true));
        $this->assertStringContainsString('never', (string) HardeningRules::restoreProblem(['users_can_register' => '1', 'default_role' => 'administrator'], true));
        $this->assertStringContainsString('never', (string) HardeningRules::restoreProblem(['users_can_register' => '1'], true, 'editor', true));
        $this->assertNull(HardeningRules::restoreProblem(['users_can_register' => '1'], true, 'subscriber', false));
    }

    public function testSwitchesPostStateAndLoopbackPlan(): void
    {
        $this->assertFalse(HardeningRules::anyOn(false));
        $this->assertFalse(HardeningRules::anyOn(['disable_xmlrpc' => false, 'unknown' => true]));
        $this->assertTrue(HardeningRules::anyOn(['disable_comments' => 1]));
        $rows = [];
        for ($i = 1; $i <= 5002; $i++) {
            $rows[] = ['id' => $i, 'comment_status' => $i % 2 ? 'open' : 'closed', 'ping_status' => 'open'];
        }
        $state = HardeningRules::postState($rows);
        $this->assertCount(5000, $state['ids']);
        $this->assertFalse($state['complete']);
        $this->assertCount(2500, $state['comment_open']);
        $this->assertTrue(HardeningRules::postState(array_slice($rows, 0, 3))['complete']);
        $this->assertSame(['rest_users', 'debug_log', 'author'], HardeningRules::loopbackPlan([], true));
        $this->assertSame(['xmlrpc', 'rest_users', 'debug_log'], HardeningRules::loopbackPlan(['siteground_disable_xmlrpc' => true], true));
        $this->assertSame(['debug_log', 'readme'], HardeningRules::loopbackPlan(['hide_rest_users' => true, 'block_author_enumeration' => true], true));
        $this->assertNull(HardeningRules::reachable(['status' => 500]));
        $this->assertFalse(HardeningRules::reachable(['status' => 403]));
        $this->assertTrue(HardeningRules::reachable(['status' => 200]));
    }
}

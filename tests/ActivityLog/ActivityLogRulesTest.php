<?php
namespace Divi5Mcp\Tests\ActivityLog;

use Divi5Mcp\ActivityLog\ActivityLogRules;
use Divi5Mcp\Mcp\ToolException;
use PHPUnit\Framework\TestCase;

final class ActivityLogRulesTest extends TestCase
{
    private function refused(callable $call, string $needle): void
    {
        try {
            $call();
            $this->fail('accepted; expected a refusal with: ' . $needle);
        } catch (ToolException $e) {
            $this->assertStringContainsString($needle, $e->getMessage());
        }
    }

    public function testFiltersDefaultsAndParsing(): void
    {
        $this->assertSame(
            ['since' => null, 'until' => null, 'event_ids' => [], 'severities' => [], 'object' => null, 'event_type' => null, 'post_id' => null, 'limit' => 25, 'offset' => 0],
            ActivityLogRules::filters([])
        );
        $f = ActivityLogRules::filters(['since' => '2026-03-01', 'until' => '2026-03-01', 'event_ids' => [2002, '1000', 2002], 'severity' => ['High', 'informational'], 'object' => 'post', 'event_type' => 'failed-login', 'post_id' => 12, 'limit' => 100, 'offset' => 50]);
        $this->assertSame(gmmktime(0, 0, 0, 3, 1, 2026), $f['since']);
        $this->assertSame(gmmktime(23, 59, 59, 3, 1, 2026), $f['until'], 'a date as "until" covers the whole day');
        $this->assertSame([1000, 2002], $f['event_ids']);
        $this->assertSame([400, 200], $f['severities']);
        $this->assertSame('failed-login', $f['event_type']);
        $this->assertSame(100, $f['limit']);
        $this->assertSame(50, $f['offset']);
        $this->assertSame(gmmktime(14, 30, 0, 3, 1, 2026), ActivityLogRules::time('2026-03-01 14:30', 'since'));
        $this->assertSame(gmmktime(14, 30, 5, 3, 1, 2026), ActivityLogRules::time('2026-03-01T14:30:05Z', 'since'));
        $this->assertSame(1700000000, ActivityLogRules::time(1700000000, 'since'));
        $this->assertSame([300], ActivityLogRules::filters(['severity' => 'medium'])['severities']);
    }

    public function testFiltersRefuse(): void
    {
        $this->refused(function () { ActivityLogRules::filters(['limit' => 101]); }, '1 to 100');
        $this->refused(function () { ActivityLogRules::filters(['limit' => 0]); }, '1 to 100');
        $this->refused(function () { ActivityLogRules::filters(['limit' => '10']); }, '1 to 100');
        $this->refused(function () { ActivityLogRules::filters(['offset' => -1]); }, 'offset');
        $this->refused(function () { ActivityLogRules::filters(['since' => 'yesterday']); }, 'UTC date');
        $this->refused(function () { ActivityLogRules::filters(['since' => '2026-02-30']); }, 'UTC date');
        $this->refused(function () { ActivityLogRules::filters(['since' => '2026-03-02', 'until' => '2026-03-01']); }, 'later than');
        $this->refused(function () { ActivityLogRules::filters(['severity' => ['fatal']]); }, 'severity');
        $this->refused(function () { ActivityLogRules::filters(['object' => "post' OR 1=1 --"]); }, 'lower-case word');
        $this->refused(function () { ActivityLogRules::filters(['event_type' => 'Created']); }, 'lower-case word');
        $this->refused(function () { ActivityLogRules::filters(['post_id' => '5']); }, 'post_id');
        $this->refused(function () { ActivityLogRules::filters(['event_ids' => 'all']); }, 'event IDs');
        $this->refused(function () { ActivityLogRules::filters(['event_ids' => [1000, 'x']]); }, 'event IDs');
        $this->refused(function () { ActivityLogRules::filters(['event_ids' => range(1, 101)]); }, 'at most 100');
    }

    public function testSeverityNamesAndRoles(): void
    {
        $this->assertSame('critical', ActivityLogRules::severityName(500));
        $this->assertSame('low', ActivityLogRules::severityName('250'));
        $this->assertSame('unknown', ActivityLogRules::severityName(0));
        $this->assertSame(['administrator', 'editor'], ActivityLogRules::roles('administrator,editor'));
        $this->assertSame(['administrator'], ActivityLogRules::roles(['administrator', 'administrator']));
        $this->assertSame([], ActivityLogRules::roles(''));
        $this->assertSame([], ActivityLogRules::roles(null));
        $this->assertSame(['shop_manager'], ActivityLogRules::roles('["shop_manager"]'));
    }

    public function testCleanMetaRemovesPrivateValues(): void
    {
        $data = new \stdClass();
        $data->Username = 'piet';
        $data->Email = 'piet@example.com';
        $data->Roles = 'editor';
        $meta = [
            'ClientIP' => '203.0.113.7',
            'UserAgent' => 'Mozilla/5.0 (Windows NT 10.0)',
            'SessionID' => 'abc123',
            'Username' => 'jan',
            'CurrentUserID' => 7,
            'CurrentUserRoles' => ['administrator'],
            'TargetUsername' => 'piet',
            'NewUserData' => $data,
            'OldEmail' => 'old@example.com',
            'PostTitle' => 'Contact jan@example.com from 198.51.100.4',
            'PostID' => 12,
            'Membership' => 'gold',
            'IPAddress' => ['203.0.113.7', '203.0.113.8'],
        ];
        $clean = ActivityLogRules::cleanMeta($meta, false);
        $json = (string) json_encode($clean);
        foreach (['203.0.113', '198.51.100', 'Mozilla', 'abc123', 'example.com', '"jan"', '"piet"'] as $private) {
            $this->assertStringNotContainsString($private, $json, $private);
        }
        $this->assertSame(ActivityLogRules::REMOVED, $clean['ClientIP']);
        $this->assertSame(ActivityLogRules::REMOVED, $clean['IPAddress']);
        $this->assertSame(ActivityLogRules::USER_REMOVED, $clean['Username']);
        $this->assertSame(ActivityLogRules::USER_REMOVED, $clean['NewUserData']);
        $this->assertSame(7, $clean['CurrentUserID'], 'user IDs stay');
        $this->assertSame(['administrator'], $clean['CurrentUserRoles'], 'roles stay');
        $this->assertSame(12, $clean['PostID']);
        $this->assertSame('gold', $clean['Membership'], 'a key that merely ends in "ip" is not an IP address');

        $withLogins = ActivityLogRules::cleanMeta($meta, true);
        $this->assertSame('jan', $withLogins['Username']);
        $this->assertSame('piet', $withLogins['TargetUsername']);
        $this->assertSame('piet', $withLogins['NewUserData']['Username']);
        $this->assertSame(ActivityLogRules::REMOVED, $withLogins['NewUserData']['Email'], 'e-mail addresses never, also with logins');
        $this->assertSame(ActivityLogRules::REMOVED, $withLogins['ClientIP']);
        $this->assertSame(ActivityLogRules::REMOVED, $withLogins['UserAgent']);
        $this->assertStringNotContainsString('example.com', (string) json_encode($withLogins));

        $this->assertSame('System', ActivityLogRules::cleanMeta(['Username' => 'System'], false)['Username'], 'the plugin\'s stand-in names are not people');
        $this->assertTrue(ActivityLogRules::isPseudoUser('website visitor'));
        $this->assertFalse(ActivityLogRules::isPseudoUser('jan'));
        $this->assertFalse(ActivityLogRules::isPersonKey('CurrentUserRoles'));
        $this->assertFalse(ActivityLogRules::isPersonKey('user_id'));
        $this->assertTrue(ActivityLogRules::isPersonKey('FirstName'));
        $this->assertFalse(ActivityLogRules::isPersonKey('PluginName'));
    }

    public function testCleanMessage(): void
    {
        $html = 'User <strong>jan</strong> logged in from <a href="x">203.0.113.7</a> (jan@example.com), agent Mozilla/5.0 (X11; Linux) Firefox/120';
        $text = ActivityLogRules::cleanMessage($html, false, ['jan']);
        $this->assertStringNotContainsString('<', $text);
        $this->assertStringNotContainsString('203.0.113.7', $text);
        $this->assertStringNotContainsString('example.com', $text);
        $this->assertStringNotContainsString('Firefox', $text);
        $this->assertStringNotContainsString('jan', $text);
        $this->assertStringContainsString('User ' . ActivityLogRules::USER_REMOVED . ' logged in', $text);

        $with = ActivityLogRules::cleanMessage($html, true, ['jan']);
        $this->assertStringContainsString('User jan logged in', $with);
        $this->assertStringNotContainsString('203.0.113.7', $with);
        $this->assertStringNotContainsString('example.com', $with);

        // A login name is only removed as a whole word, and short or stand-in names are left alone.
        $this->assertSame('Changed the january page', ActivityLogRules::cleanMessage('Changed the january page', false, ['jan']));
        $this->assertSame('Done by System', ActivityLogRules::cleanMessage('Done by System', false, ['System']));
        $this->assertSame('ab did it', ActivityLogRules::cleanMessage('ab did it', false, ['ab']));
        $this->assertSame('Modified the Admin page', ActivityLogRules::cleanMessage('Modified the Admin page', false, ['admin']), 'an account name that is an ordinary word is not searched for in texts');
        // Characters with a meaning in a pattern are taken literally.
        $this->assertSame('saved by ' . ActivityLogRules::USER_REMOVED . ' today, not by aXb+c', ActivityLogRules::cleanMessage('saved by a.b+c today, not by aXb+c', false, ['a.b+c']));
    }

    public function testSettableListAndRefusedNames(): void
    {
        $this->assertSame(
            ['retention', 'log_level', 'login_page_notification', 'login_page_notification_text', 'frontend_register', 'frontend_login', 'frontend_woocommerce', 'background_events', 'timezone', 'show_milliseconds', 'user_column'],
            ActivityLogRules::settableKeys()
        );
        $this->assertSame([], ActivityLogRules::validateChanges(null));
        $this->assertSame(
            ['retention' => '6 months', 'log_level' => 'geek', 'login_page_notification' => true, 'timezone' => 'utc', 'user_column' => 'username', 'show_milliseconds' => false],
            ActivityLogRules::validateChanges(['retention' => '6 Month', 'log_level' => 'geek', 'login_page_notification' => 'true', 'timezone' => 'utc', 'user_column' => 'username', 'show_milliseconds' => false])
        );
        foreach (['db_logging_disabled', 'disable_logging', 'logging', 'incognito', 'purge_log', 'delete_events', 'reset_settings', 'delete_data_on_uninstall'] as $key) {
            $this->refused(function () use ($key) { ActivityLogRules::validateChanges([$key => true]); }, 'An AI must not be able to stop the record');
        }
        foreach (['excluded_users', 'exclude_roles', 'excluded_ips', 'ip_addresses'] as $key) {
            $this->refused(function () use ($key) { ActivityLogRules::validateChanges([$key => ['x']]); }, 'Excluding users, roles or IP addresses');
        }
        $this->refused(function () { ActivityLogRules::validateChanges(['plugin_viewers' => ['x']]); }, 'Who may see the log');
        $this->refused(function () { ActivityLogRules::validateChanges(['columns' => ['x']]); }, 'Screen Options');
        $this->refused(function () { ActivityLogRules::validateChanges(['colour' => 'red']); }, 'Unknown setting "colour"');
        $this->refused(function () { ActivityLogRules::validateChanges(['log_level' => 'custom']); }, '"basic" or "geek"');
        $this->refused(function () { ActivityLogRules::validateChanges(['timezone' => 'Europe/Amsterdam']); }, '"wp" or "utc"');
        $this->refused(function () { ActivityLogRules::validateChanges(['user_column' => 'email']); }, 'user_column');
        $this->refused(function () { ActivityLogRules::validateChanges(['background_events' => 1]); }, 'true or false');
        $this->refused(function () { ActivityLogRules::validateChanges(['login_page_notification_text' => '<script>alert(1)</script>']); }, 'no scripts');
        $this->refused(function () { ActivityLogRules::validateChanges(['login_page_notification_text' => '<a href="x" onclick="y()">x</a>']); }, 'no scripts');
        $this->refused(function () { ActivityLogRules::validateChanges(['login_page_notification_text' => str_repeat('a', 501)]); }, '1 to 500');
        $this->assertSame(['login_page_notification_text' => 'Activity is <strong>logged</strong>.'], ActivityLogRules::validateChanges(['login_page_notification_text' => ' Activity is <strong>logged</strong>. ']));
    }

    public function testRetention(): void
    {
        $this->assertSame('keep_all', ActivityLogRules::retention('keep_all'));
        $this->assertSame('3 months', ActivityLogRules::retention('3 months'));
        $this->assertSame('1 years', ActivityLogRules::retention('1 year'));
        $this->assertSame('90 days', ActivityLogRules::retention('90 days'));
        $this->refused(function () { ActivityLogRules::retention('2 months'); }, 'under 3 months');
        $this->refused(function () { ActivityLogRules::retention('89 days'); }, 'under 3 months');
        $this->refused(function () { ActivityLogRules::retention('1 days'); }, 'under 3 months');
        $this->refused(function () { ActivityLogRules::retention('0 months'); }, 'keep_all');
        $this->refused(function () { ActivityLogRules::retention('six months'); }, 'keep_all');
        $this->refused(function () { ActivityLogRules::retention('6 weeks'); }, 'keep_all');
        $this->refused(function () { ActivityLogRules::retention('6 months; DROP'); }, 'keep_all');
        $this->refused(function () { ActivityLogRules::retention(false); }, 'keep_all');
        $this->refused(function () { ActivityLogRules::retention('20 years'); }, 'keep_all');

        $this->assertSame(180, ActivityLogRules::retentionDays('6 months'));
        $this->assertSame(365, ActivityLogRules::retentionDays('1 years'));
        $this->assertSame(PHP_INT_MAX, ActivityLogRules::retentionDays('keep_all'));
        $this->assertTrue(ActivityLogRules::retentionDays('6 months') < ActivityLogRules::retentionDays('keep_all'), 'any period is shorter than keeping everything');
        $this->assertSame('months', ActivityLogRules::retentionUnit('6 months'));
        $this->assertSame('years', ActivityLogRules::retentionUnit('1 years'));
        $this->assertSame('keep_all', ActivityLogRules::readRetention(false, '6 months'));
        $this->assertSame('6 months', ActivityLogRules::readRetention(true, '6 months'));
        $this->assertSame('1 months', ActivityLogRules::readRetention(true, '1 month'));
        $this->assertSame('3 months', ActivityLogRules::readRetention(true, null), 'the plugin falls back to 3 months');
    }

    public function testLogLevelAndEvents(): void
    {
        $always = [8825, 7013];
        $default = [5010, 5011];
        $geek = [1004, 2023];
        $this->assertSame('geek', ActivityLogRules::logLevel([8825, 7013, 5010], $always, $default, $geek));
        $this->assertSame('geek', ActivityLogRules::logLevel([], $always, $default, $geek));
        $this->assertSame('basic', ActivityLogRules::logLevel([8825, 5010, 1004, 2023], $always, $default, $geek));
        $this->assertSame('custom', ActivityLogRules::logLevel([8825, 2002], $always, $default, $geek));

        $this->assertSame([1000, 4002, 6327], ActivityLogRules::protectedAmong([1000, 2002, 4002, 6327, 2065]));
        $this->assertSame([], ActivityLogRules::protectedAmong([2002, 2065]));
        foreach (ActivityLogRules::KEY_EVENTS as $id => $def) {
            if ($id === 'file_events') {
                continue; // media uploads may be switched off; the file editors may not
            }
            $this->assertSame($def[1], ActivityLogRules::protectedAmong($def[1]), $id . ' events are protected');
        }
        $this->assertSame([2046, 2051], ActivityLogRules::protectedAmong(ActivityLogRules::KEY_EVENTS['file_events'][1]));
        $this->assertSame([2002, 2065, 8825], ActivityLogRules::editEvents([8825, 2010], [2065, 2002], [2010]));
    }

    public function testExcludeLists(): void
    {
        $this->assertSame([], ActivityLogRules::validateListEdits(null, 'exclude_add', true));
        $this->assertSame(['post_types' => ['product', 'event'], 'custom_fields' => ['views_count']], ActivityLogRules::validateListEdits(['post_types' => ['product', ' event ', 'product'], 'custom_fields' => ['views_count']], 'exclude_add', true));
        foreach (['post', 'page', 'attachment', 'nav_menu_item', 'wp_template', 'et_pb_layout', 'et_template', 'et_header_layout'] as $type) {
            $this->refused(function () use ($type) { ActivityLogRules::validateListEdits(['post_types' => [$type]], 'exclude_add', true); }, 'cannot be excluded');
            $this->assertSame(['post_types' => [$type]], ActivityLogRules::validateListEdits(['post_types' => [$type]], 'exclude_remove', false), 'removing an exclusion is always fine');
        }
        foreach (['_et_pb_use_builder', '_wp_page_template', '_thumbnail_id', '_aioseo_title', '_yoast_wpseo_metadesc', 'rank_math_title', 'ET_custom'] as $field) {
            $this->refused(function () use ($field) { ActivityLogRules::validateListEdits(['custom_fields' => [$field]], 'exclude_add', true); }, 'cannot be excluded');
        }
        $this->refused(function () { ActivityLogRules::validateListEdits(['users' => ['admin']], 'exclude_add', true); }, 'Excluding users, roles or IP addresses');
        $this->refused(function () { ActivityLogRules::validateListEdits(['ip_addresses' => ['10.0.0.1']], 'exclude_add', true); }, 'Excluding users, roles or IP addresses');
        $this->refused(function () { ActivityLogRules::validateListEdits(['things' => ['x']], 'exclude_add', true); }, 'Unknown list');
        $this->refused(function () { ActivityLogRules::validateListEdits(['post_types' => ['Bad Type']], 'exclude_add', true); }, 'not a post type name');
        $this->refused(function () { ActivityLogRules::validateListEdits(['custom_fields' => ['a,b']], 'exclude_add', true); }, 'not a custom field name');
        $this->refused(function () { ActivityLogRules::validateListEdits(['post_types' => 'product'], 'exclude_add', true); }, 'at most 50');
        $this->refused(function () { ActivityLogRules::validateListEdits('product', 'exclude_add', true); }, 'must be an object');

        $this->assertSame(['a', 'c', 'd'], ActivityLogRules::editList(['a', 'b'], ['d', 'c', 'a'], ['b']));
        $this->assertSame(['a', 'b'], ActivityLogRules::readList('b, a,,b'));
        $this->assertSame([], ActivityLogRules::readList(''));
        $this->assertSame(['x'], ActivityLogRules::readList(['x', '', null]));
    }

    public function testHashAndDescribe(): void
    {
        $state = ['values' => ['b' => 1, 'a' => 'x'], 'disabled_events' => [1, 2], 'lists' => ['post_types' => [], 'custom_fields' => ['f']]];
        $same = ['values' => ['a' => 'x', 'b' => 1], 'disabled_events' => [1, 2], 'lists' => ['custom_fields' => ['f'], 'post_types' => []]];
        $this->assertSame(ActivityLogRules::hash($state), ActivityLogRules::hash($same));
        $other = $state;
        $other['disabled_events'] = [1];
        $this->assertNotSame(ActivityLogRules::hash($state), ActivityLogRules::hash($other));
        $described = ActivityLogRules::describe(['retention' => 'keep_all']);
        $this->assertSame(ActivityLogRules::settableKeys(), array_keys($described));
        $this->assertSame('keep_all', $described['retention']['value']);
        foreach ($described as $key => $entry) {
            $this->assertNotSame('', $entry['what'], $key);
            $this->assertNotSame('', $entry['recommended'], $key);
        }
        foreach (['logging_on_off', 'purge_and_delete', 'excluded_users_roles_ips', 'file_change_scans', 'log_viewer_columns'] as $key) {
            $this->assertArrayHasKey($key, ActivityLogRules::NOT_SETTABLE);
        }
    }

    private static function facts(array $over = []): array
    {
        return $over + [
            'logging_enabled' => true,
            'table_exists' => true,
            'retention' => '6 months',
            'disabled_events' => [8825, 5010],
            'known_events' => array_merge([1000, 1002, 1003, 4000, 4001, 4002, 4003, 4007, 5000, 5001, 5002, 5003, 5004, 5005, 5006, 5031, 2010, 2011, 2046, 2051]),
            'excluded_post_types' => [],
            'rows' => 1200,
            'size_mb' => 3.4,
            'newest_event_age_hours' => 0.2,
            'cleanup_scheduled' => true,
            'file_monitor' => false,
        ];
    }

    private static function byId(array $checks): array
    {
        $out = [];
        foreach ($checks as $check) {
            $out[$check['id']] = $check;
        }
        return $out;
    }

    public function testAudit(): void
    {
        $good = self::byId(ActivityLogRules::audit(self::facts()));
        foreach (['logging', 'retention', 'login_events', 'user_events', 'plugin_events', 'theme_events', 'file_events', 'log_size'] as $id) {
            $this->assertSame('ok', $good[$id]['status'], $id);
        }
        $this->assertSame('info', $good['file_integrity']['status']);
        $this->assertArrayNotHasKey('cleanup_job', $good);
        $this->assertArrayNotHasKey('excluded_post_types', $good);

        $off = self::byId(ActivityLogRules::audit(self::facts(['logging_enabled' => false])));
        $this->assertSame('problem', $off['logging']['status']);
        $this->assertStringContainsString('owner', $off['logging']['fix']);
        $noTable = self::byId(ActivityLogRules::audit(self::facts(['table_exists' => false, 'rows' => null, 'size_mb' => null, 'newest_event_age_hours' => null])));
        $this->assertSame('warning', $noTable['logging']['status'], 'a fresh install has no table until the first event');
        $this->assertStringContainsString('first event', $noTable['logging']['detail']);
        $this->assertArrayNotHasKey('log_size', $noTable);
        $this->assertSame('problem', self::byId(ActivityLogRules::audit(self::facts(['table_exists' => false, 'logging_enabled' => false])))['logging']['status']);

        $forever = self::byId(ActivityLogRules::audit(self::facts(['retention' => 'keep_all', 'rows' => 900000, 'size_mb' => 2048.0])));
        $this->assertSame('warning', $forever['retention']['status']);
        $this->assertStringContainsString('grows without limit', $forever['retention']['detail']);
        $this->assertSame('warning', $forever['log_size']['status']);

        $short = self::byId(ActivityLogRules::audit(self::facts(['retention' => '1 months', 'cleanup_scheduled' => false])));
        $this->assertSame('problem', $short['retention']['status']);
        $this->assertSame('warning', $short['cleanup_job']['status']);

        $disabled = self::byId(ActivityLogRules::audit(self::facts(['disabled_events' => [1002, 5001, 2046], 'excluded_post_types' => ['page', 'product']])));
        $this->assertSame('problem', $disabled['login_events']['status']);
        $this->assertStringContainsString('"events_enable": [1002]', $disabled['login_events']['fix']);
        $this->assertSame('problem', $disabled['plugin_events']['status']);
        $this->assertSame('problem', $disabled['file_events']['status']);
        $this->assertSame('ok', $disabled['user_events']['status']);
        $this->assertSame('problem', $disabled['excluded_post_types']['status']);
        $this->assertStringContainsString('"page"', $disabled['excluded_post_types']['fix']);
        $this->assertStringNotContainsString('product', $disabled['excluded_post_types']['fix']);

        $this->assertSame('info', self::byId(ActivityLogRules::audit(self::facts(['excluded_post_types' => ['product']])))['excluded_post_types']['status']);
        foreach (ActivityLogRules::audit(self::facts(['logging_enabled' => false, 'retention' => 'keep_all', 'disabled_events' => [1000, 4000, 5000, 5005, 2010]])) as $check) {
            $this->assertContains($check['status'], ['ok', 'info', 'warning', 'problem']);
            if ($check['status'] === 'problem' || $check['status'] === 'warning') {
                $this->assertNotSame('', $check['fix'], $check['id'] . ' has a fix');
            }
        }
    }
}

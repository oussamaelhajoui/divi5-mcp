<?php
// Elho Modules for Divi 5, phase "elho": the quote requests. The plugin creates its table only while Divi 5 itself is
// loaded (its quote module implements Divi interfaces), which the stack's fake Divi is not. So the table is created
// here with the plugin's own columns (QuoteModule::install_table() of version 3.4.12) and filled the way
// handle_submission() fills it; the tools only read it. Helpers: 85-elho-settings.php, 24-admin.php.

function it87_table(): string
{
    return it_wpdb()->prefix . 'elho_quote_submissions';
}

function it87_create_table(): void
{
    $db = it_wpdb();
    $db->query('DROP TABLE IF EXISTS ' . it87_table());
    $db->query('CREATE TABLE ' . it87_table() . " (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        created_at datetime NOT NULL,
        customer_name varchar(190) NOT NULL DEFAULT '',
        customer_email varchar(190) NOT NULL DEFAULT '',
        payload longtext NOT NULL,
        page_url text NOT NULL,
        PRIMARY KEY  (id),
        KEY customer_email (customer_email),
        KEY created_at (created_at)
    ) " . $db->get_charset_collate());
}

/** One request, stored like the plugin stores it: site time, the name and e-mail columns and the answers as JSON. */
function it87_request(int $daysAgo, string $name, string $email, array $answers, string $page): int
{
    $db = it_wpdb();
    $db->insert(it87_table(), [
        'created_at' => wp_date('Y-m-d H:i:s', time() - $daysAgo * DAY_IN_SECONDS - 60),
        'customer_name' => $name,
        'customer_email' => $email,
        'payload' => wp_json_encode(['name' => $name, 'email' => $email] + $answers),
        'page_url' => $page,
    ], ['%s', '%s', '%s', '%s', '%s']);
    return (int) $db->insert_id;
}

it85('elho.quote_requests_without_the_table', function () {
    it_wpdb()->query('DROP TABLE IF EXISTS ' . it87_table());
    $summary = ok_call('admin', 'get_elho_quote_requests_summary')->data;
    eq(true, $summary['active']);
    eq(false, $summary['table_exists']);
    eq(0, $summary['total']);
    has($summary['note'], 'request table does not exist');
    not_in_list('get_elho_quote_requests', tool_names('admin'), 'the elho_entries group is off by default');
    err_call('admin', 'get_elho_quote_requests', [], 'tool group "elho_entries" is switched off');
});

it85('elho.quote_requests_counts_and_masked_list', function () {
    it87_create_table();
    $before = null;
    try {
        $first = it87_request(0, 'Jan de Vries', 'jan@voorbeeld.test', ['telefoon' => '06 12345678', 'project' => 'Webshop', 'message' => 'Bel 0612345678 of mail jan@voorbeeld.test.'], 'http://localhost:8089/offerte/?gclid=it87');
        it87_request(3, 'Piet Jansen', 'piet@voorbeeld.test', ['project' => 'Website', 'adres' => 'Dorpsstraat 1'], 'http://localhost:8089/offerte/');
        it87_request(20, 'Anna Bakker', 'anna@voorbeeld.test', ['project' => 'Web app'], 'http://localhost:8089/');
        $old = it87_request(400, 'Oud Verzoek', 'oud@voorbeeld.test', ['project' => 'Website'], 'http://localhost:8089/contact/');

        $summary = ok_call('admin', 'get_elho_quote_requests_summary')->data;
        eq(true, $summary['table_exists']);
        eq(4, $summary['total']);
        eq(4, $summary['counted']);
        eq(2, $summary['last_7_days']);
        eq(3, $summary['last_30_days']);
        eq(1, $summary['older_than_a_year']);
        eq([['page' => '/offerte/', 'requests' => 2], ['page' => '/', 'requests' => 1], ['page' => '/contact/', 'requests' => 1]], $summary['per_page']);
        $text = ok_call('admin', 'get_elho_quote_requests_summary')->text;
        foreach (['Vries', 'jan@', 'Jansen', '0612345678', 'Dorpsstraat', 'gclid'] as $personal) {
            lacks($text, $personal, 'the summary holds no value of a request');
        }
        not_in_list('get_elho_quote_requests_summary', tool_names('editor'));

        // The audit names the old request; the plugin never deletes it.
        $found = array_column(ok_call('admin', 'audit_elho')->data['findings'], null, 'id');
        has($found['old_requests']['what'], '1 of 4 stored quote requests are older than a year');
        ok(!isset($found['quote_table_missing']));

        // The requests themselves: off by default, masked, capped, always in the audit log.
        $before = it24_enable(['elho_entries']);
        in_list('get_elho_quote_requests', tool_names('admin'));
        not_in_list('get_elho_quote_requests', tool_names('editor'));
        $logBefore = (int) ok_call('admin', 'get_audit_log', ['tool' => 'get_elho_quote_requests', 'per_page' => 1])->data['total'];
        $list = ok_call('admin', 'get_elho_quote_requests');
        eq(true, $list->data['masked']);
        eq(4, $list->data['total']);
        has($list->data['personal_data'], 'personal data');
        $newest = $list->data['requests'][0];
        eq($first, $newest['id'], 'newest first');
        eq(['name' => 'J*** d*** V***', 'email' => 'j***@***'], $newest['customer']);
        eq('/offerte/', $newest['page'], 'the query string is dropped');
        eq('***78', $newest['answers']['telefoon']);
        eq('Webshop', $newest['answers']['project']);
        foreach (['Vries', 'jan@voorbeeld', 'Jansen', '0612345678', '12345678', 'Dorpsstraat', 'gclid', 'Bakker'] as $personal) {
            lacks($list->text, $personal, 'masked by default: ' . $personal);
        }
        eq($logBefore + 1, (int) ok_call('admin', 'get_audit_log', ['tool' => 'get_elho_quote_requests', 'per_page' => 1])->data['total'], 'every call is written to the audit log');

        // Filters and paging.
        $page = ok_call('admin', 'get_elho_quote_requests', ['per_page' => 1, 'page' => 2])->data;
        eq(1, count($page['requests']));
        eq(4, $page['total']);
        $recent = ok_call('admin', 'get_elho_quote_requests', ['from' => wp_date('Y-m-d', time() - 5 * DAY_IN_SECONDS)])->data;
        eq(2, $recent['total']);
        $past = ok_call('admin', 'get_elho_quote_requests', ['to' => wp_date('Y-m-d', time() - 300 * DAY_IN_SECONDS)])->data;
        eq(1, $past['total']);
        eq($old, $past['requests'][0]['id']);
        err_call('admin', 'get_elho_quote_requests', ['per_page' => 26], '1 to 25');
        err_call('admin', 'get_elho_quote_requests', ['from' => '01-02-2026'], 'YYYY-MM-DD');
        err_call('admin', 'get_elho_quote_requests', ['from' => '2026-05-01', 'to' => '2026-04-01'], '"from" is after "to"');
        err_call('admin', 'get_elho_quote_requests', ['unmask' => 'yes'], 'must be true or false');
        err_call('admin', 'get_elho_quote_requests', ['status' => 'new'], 'Unknown argument "status"');

        // Unmasked only on request.
        $open = ok_call('admin', 'get_elho_quote_requests', ['unmask' => true, 'per_page' => 1]);
        eq(false, $open->data['masked']);
        has($open->data['personal_data'], 'UNMASKED');
        eq(['name' => 'Jan de Vries', 'email' => 'jan@voorbeeld.test'], $open->data['requests'][0]['customer']);
        eq('06 12345678', $open->data['requests'][0]['answers']['telefoon']);

        // Nothing changes, deletes, exports or mails a request.
        eq(4, (int) it_wpdb()->get_var('SELECT COUNT(*) FROM ' . it87_table()));
        foreach (tool_names('admin') as $tool) {
            ok(preg_match('/^(delete|update|set|export|send|restore)_elho_quote/', $tool) !== 1, 'no tool writes requests: ' . $tool);
        }
    } finally {
        if ($before !== null) {
            it24_restore($before);
        }
        it_wpdb()->query('DROP TABLE IF EXISTS ' . it87_table());
    }
});

// The plugin may write its own notices to debug.log; nothing in it may come from divi5-mcp.
it85('elho.debuglog_nothing_from_divi5_mcp', function () {
    $log = WP_CONTENT_DIR . '/debug.log';
    $lines = is_file($log) ? array_values(array_filter(explode("\n", (string) file_get_contents($log)))) : [];
    $ours = array_values(array_filter($lines, function ($line) {
        return stripos($line, 'divi5-mcp') !== false || stripos($line, 'divi5mcp') !== false || stripos($line, 'Divi5Mcp') !== false;
    }));
    eq([], $ours, 'debug.log lines that mention divi5-mcp with the real Elho Modules for Divi 5');
    if ($lines) {
        echo '         (info) ' . count($lines) . " debug.log line(s) from other code, for example:\n";
        foreach (array_slice($lines, 0, 5) as $line) {
            echo '           ' . substr($line, 0, 220) . "\n";
        }
    }
});

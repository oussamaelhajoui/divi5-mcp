<?php
// 0.11.0 A3: per-page structured data. FAQPage from the page's accordion, Service, custom JSON-LD validation, output in
// the head, audit_seo, survival of restore_version; and in the All in One SEO phase: no duplicate type.

function it31_attrs(array $attrs): string
{
    return str_replace(['<', '>'], [IT_LT, IT_GT], json_encode($attrs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

/** A published page with a heading, an accordion of the given [question => answer] and a closing text. */
function it31_faq_page(array $qa, string $name): int
{
    $v = ['builderVersion' => '5.18.2'];
    $items = '';
    foreach ($qa as $q => $a) {
        $items .= '<!-- wp:divi/accordion-item ' . it31_attrs($v + ['title' => ['innerContent' => ['desktop' => ['value' => $q]]], 'content' => ['innerContent' => ['desktop' => ['value' => '<p>' . $a . '</p>']]]]) . ' /-->';
    }
    $text = '<!-- wp:divi/text ' . it31_attrs($v + ['content' => ['innerContent' => ['desktop' => ['value' => '<h2>Veelgestelde vragen over tegelwerk</h2>']]]]) . ' /-->';
    $content = '<!-- wp:divi/placeholder --><!-- wp:divi/section {"builderVersion":"5.18.2"} --><!-- wp:divi/row {"builderVersion":"5.18.2"} --><!-- wp:divi/column {"builderVersion":"5.18.2"} -->'
        . '<!-- wp:divi/accordion {"builderVersion":"5.18.2"} -->' . $items . '<!-- /wp:divi/accordion -->' . $text
        . '<!-- /wp:divi/column --><!-- /wp:divi/row --><!-- /wp:divi/section --><!-- /wp:divi/placeholder -->';
    return make_post(['content' => $content, 'meta' => builder_meta(), 'status' => 'publish', 'name' => $name, 'title' => 'Tegelwerk vragen']);
}

/** Every JSON-LD node on a page: [class => [nodes]] (a @graph is flattened). */
function it31_jsonld(string $html): array
{
    $out = [];
    if (preg_match_all('#<script type="application/ld\+json"(?: class="([^"]*)")?[^>]*>(.*?)</script>#s', $html, $m, PREG_SET_ORDER)) {
        foreach ($m as $s) {
            $d = json_decode($s[2], true);
            if (!is_array($d)) {
                continue;
            }
            foreach (isset($d['@graph']) ? $d['@graph'] : [$d] as $n) {
                $out[$s[1] !== '' ? $s[1] : 'other'][] = $n;
            }
        }
    }
    return $out;
}

function it31_types(array $byClass): array
{
    $types = [];
    foreach ($byClass as $nodes) {
        foreach ($nodes as $n) {
            foreach ((array) ($n['@type'] ?? []) as $t) {
                $types[] = $t;
            }
        }
    }
    return $types;
}

const IT31_QA = ['Hoe lang duurt het leggen van een vloer?' => 'Meestal twee tot drie werkdagen.', 'Werken jullie ook in het weekend?' => 'Ja, in overleg ook op zaterdag.'];

scenario('sd.faq_from_page_service_custom_and_restore', function () {
    $id = it31_faq_page(IT31_QA, 'it31-vragen');
    try {
        foreach (['get_structured_data', 'set_structured_data', 'remove_structured_data', 'validate_structured_data', 'restore_structured_data'] as $t) {
            in_list($t, tool_names('admin'));
        }
        // audit_seo first: an FAQ section without FAQPage
        $a = ok_call('admin', 'audit_seo', ['post_id' => $id])->data;
        eq('warn', array_column($a['structured_data'], 'status', 'id')['faq_schema'] ?? null, json_encode($a['structured_data']));

        // validation: custom breakouts and invisible FAQ entries are refused
        err_call('admin', 'set_structured_data', ['post_id' => $id, 'type' => 'custom', 'custom' => ['@type' => 'Event', 'name' => '</script><script>alert(1)</script>']], 'may not contain');
        err_call('admin', 'set_structured_data', ['post_id' => $id, 'type' => 'custom', 'custom' => ['name' => 'x']], '@type');
        err_call('admin', 'set_structured_data', ['post_id' => $id, 'type' => 'faq', 'questions' => [['question' => 'Wat is de prijs?', 'answer' => 'Veertig euro.']]], 'not on the page');
        $v = ok_call('admin', 'validate_structured_data', ['post_id' => $id, 'type' => 'faq', 'questions' => [['question' => 'Werken jullie ook in het weekend?', 'answer' => 'Ja, in overleg ook op zaterdag.']]])->data;
        eq(true, $v['valid'], json_encode($v));
        eq(false, ok_call('admin', 'validate_structured_data', ['post_id' => $id, 'type' => 'howto', 'steps' => [['text' => 'a']]])->data['valid']);
        err_call('author', 'set_structured_data', ['post_id' => $id, 'type' => 'faq', 'from_page' => true], 'may not edit');
        eq(null, meta_of($id, '_divi5_mcp_structured_data'), 'refused calls stored nothing');

        // FAQ from the page
        $s = ok_call('admin', 'set_structured_data', ['post_id' => $id, 'type' => 'faq', 'from_page' => true])->data;
        eq('added', $s['saved']);
        $nodes = it31_jsonld(it_http('GET', it_path(get_permalink($id)))->raw);
        ok(isset($nodes['divi5-mcp-page-schema']), 'own script without an SEO plugin: ' . json_encode(array_keys($nodes)));
        $faq = array_values(array_filter($nodes['divi5-mcp-page-schema'], function ($n) { return ($n['@type'] ?? '') === 'FAQPage'; }));
        eq(1, count($faq), 'one FAQPage');
        eq(array_keys(IT31_QA), array_column($faq[0]['mainEntity'], 'name'), 'the questions equal the accordion');
        eq(array_values(IT31_QA), array_map(function ($q) { return $q['acceptedAnswer']['text']; }, $faq[0]['mainEntity']));
        eq('pass', array_column(ok_call('admin', 'audit_seo', ['post_id' => $id])->data['structured_data'], 'status', 'id')['faq_schema']);

        // Service next to it; custom object
        ok_call('admin', 'set_structured_data', ['post_id' => $id, 'type' => 'service', 'description' => 'Vloer- en wandtegels', 'service_type' => 'Tegelwerk', 'area_served' => ['Eindhoven']]);
        ok_call('admin', 'set_structured_data', ['post_id' => $id, 'type' => 'custom', 'custom' => ['@type' => 'Event', 'name' => 'Open dag', 'startDate' => '2027-05-01']]);
        $g = ok_call('admin', 'get_structured_data', ['post_id' => $id])->data;
        eq(['faq', 'service', 'custom'], array_column($g['entries'], 'type'));
        $types = it31_types(it31_jsonld(it_http('GET', it_path(get_permalink($id)))->raw));
        eq(1, count(array_keys($types, 'FAQPage')));
        in_list('Service', $types);
        in_list('Event', $types);

        // The FAQ follows the page; the data survives restore_version.
        $page = get_page_data('admin', $id);
        $edit = ok_call('admin', 'update_module', ['post_id' => $id, 'path' => '0.0.0.0.0', 'attrs' => ['title' => ['innerContent' => ['desktop' => ['value' => 'Hoe lang duurt het leggen van een badkamer?']]]], 'expected_content_hash' => $page['content_hash']])->data;
        $faq = array_values(array_filter(it31_jsonld(it_http('GET', it_path(get_permalink($id)))->raw)['divi5-mcp-page-schema'], function ($n) { return ($n['@type'] ?? '') === 'FAQPage'; }));
        eq('Hoe lang duurt het leggen van een badkamer?', $faq[0]['mainEntity'][0]['name'], 'from_page follows the accordion');
        ok_call('admin', 'restore_version', ['post_id' => $id, 'revision_id' => $edit['restore_revision_id']]);
        $after = it31_jsonld(it_http('GET', it_path(get_permalink($id)))->raw)['divi5-mcp-page-schema'] ?? [];
        $faq = array_values(array_filter($after, function ($n) { return ($n['@type'] ?? '') === 'FAQPage'; }));
        eq(array_keys(IT31_QA), array_column($faq[0]['mainEntity'] ?? [], 'name'), 'after restore_version the structured data is still output and matches the restored page');

        // remove one, restore it
        ok_call('admin', 'remove_structured_data', ['post_id' => $id, 'type' => 'custom']);
        eq(['faq', 'service'], array_column(ok_call('admin', 'get_structured_data', ['post_id' => $id])->data['entries'], 'type'));
        ok_call('admin', 'restore_structured_data', ['post_id' => $id, 'index' => 0]);
        eq(['faq', 'service', 'custom'], array_column(ok_call('admin', 'get_structured_data', ['post_id' => $id])->data['entries'], 'type'));
        ok_call('admin', 'remove_structured_data', ['post_id' => $id]);
        eq(null, meta_of($id, '_divi5_mcp_structured_data'));
        lacks(it_http('GET', it_path(get_permalink($id)))->raw, 'divi5-mcp-page-schema', 'nothing printed once removed');
    } finally {
        wp_delete_post($id, true);
    }
});

scenario('aioseo.sd.no_duplicate_type', function () {
    $id = it31_faq_page(IT31_QA, 'it31-aioseo');
    try {
        ok_call('admin', 'set_structured_data', ['post_id' => $id, 'type' => 'faq', 'from_page' => true]);
        ok_call('admin', 'set_structured_data', ['post_id' => $id, 'type' => 'service', 'service_type' => 'Tegelwerk']);
        $byClass = it31_jsonld(it_http('GET', it_path(get_permalink($id)))->raw);
        $types = it31_types($byClass);
        echo '         (info) JSON-LD scripts: ' . json_encode(array_map('count', $byClass)) . ' types: ' . json_encode(array_count_values($types)) . "\n";
        eq(1, count(array_keys($types, 'FAQPage')), 'FAQPage exactly once');
        eq(1, count(array_keys($types, 'Service')), 'Service exactly once');
        foreach (array_count_values($types) as $t => $n) {
            eq(1, $n, 'no duplicate type ' . $t);
        }
        ok(!isset($byClass['divi5-mcp-page-schema']), 'inside All in One SEO\'s graph, no second script');
        $orgIds = [];
        $service = null;
        foreach ($byClass as $nodes) {
            foreach ($nodes as $n) {
                if (isset($n['@id']) && preg_match('/#(organization|localbusiness)$/', (string) $n['@id'])) {
                    $orgIds[] = $n['@id'];
                }
                if (($n['@type'] ?? '') === 'Service') {
                    $service = $n;
                }
            }
        }
        if (count($orgIds) > 0) {
            in_list($service['provider']['@id'] ?? null, $orgIds, 'the Service provider is All in One SEO\'s organization node');
        }
    } finally {
        wp_delete_post($id, true);
    }
});

<?php
// The guard on fields that redirect personal data (Layout\RecipientFields) and the delivery check for modules that
// keep an alt text in a field of its own. Main phase, with the module names of Elho Modules for Divi 5 registered by
// mu-plugins/fake-third-party-modules.php (it_fake_third_party_elho = "forms"); the descriptions built into divi5-mcp
// declare the quote form's recipient field and the before/after module's pictures. Helpers: 80-third-party-modules.php.

const IT86_OWNER = 'owner@bedrijf.test';
const IT86_OTHER = 'other@elsewhere.test';

function it86_with(callable $body): void
{
    it_tp_with(['it_fake_third_party_elho' => 'forms'], $body);
}

function it86_form(?string $recipient, array $more = []): array
{
    $attrs = ['formTitle' => it_tp_value('Vraag een offerte aan')] + $more;
    if ($recipient !== null) {
        $attrs['recipientEmail'] = it_tp_value($recipient);
    }
    return ['module' => 'elho/quote', 'attrs' => $attrs, 'children' => [
        ['module' => 'elho/quote-item', 'attrs' => ['itemType' => it_tp_value('quote-field'), 'fieldKey' => it_tp_value('name'), 'title' => it_tp_value('Naam')]],
    ]];
}

scenario('elho_guard.the_schema_names_the_recipient_field', function () {
    it86_with(function () {
        $schema = ok_call('admin', 'get_module_schema', ['name' => 'elho/quote'])->data;
        eq(['recipientEmail.innerContent'], $schema['plugin_notes']['recipient_fields']);
        has($schema['plugin_notes']['fields']['recipientEmail.innerContent'], 'Only the site owner decides it');
        foreach (['update_module', 'insert_module', 'replace_page', 'create_page'] as $tool) {
            $found = null;
            foreach ((array) rpc('admin', 'tools/list')->json['result']['tools'] as $listed) {
                if ($listed['name'] === $tool) {
                    $found = $listed;
                }
            }
            ok(isset($found['inputSchema']['properties']['confirm_recipient_change']), $tool . ' has the confirmation argument');
        }
    });
});

scenario('elho_guard.create_page_with_a_recipient_needs_confirmation', function () {
    it86_with(function () {
        $count = post_count();
        $refused = err_call('admin', 'create_page', ['title' => 'IT86 new form', 'layout' => it_tp_layout([it86_form(IT86_OTHER)])], 'Refused, nothing was saved');
        has($refused->text, '(no such form on the page before) -> ' . IT86_OTHER);
        has($refused->text, 'elho/quote at "0.0.0.0"');
        has($refused->text, 'confirm_recipient_change: true');
        eq($count, post_count(), 'no page was created');
        // The text "true" as a number or another word is not a confirmation.
        err_call('admin', 'create_page', ['title' => 'IT86 new form', 'layout' => it_tp_layout([it86_form(IT86_OTHER)]), 'confirm_recipient_change' => 1], 'must be true or false');
        eq($count, post_count());

        // Without a recipient the form mails the admin address: nobody chose an address, so no confirmation.
        $plain = ok_call('admin', 'create_page', ['title' => 'IT86 plain form', 'layout' => it_tp_layout([it86_form(null)])])->data;
        lacks(content_of((int) $plain['post_id']), 'recipientEmail');
        $made = ok_call('admin', 'create_page', ['title' => 'IT86 confirmed form', 'layout' => it_tp_layout([it86_form(IT86_OWNER)]), 'confirm_recipient_change' => true])->data;
        has(content_of((int) $made['post_id']), '"recipientEmail":{"innerContent":{"desktop":{"value":"' . IT86_OWNER . '"}}}');
    });
});

scenario('elho_guard.update_module_refuses_a_changed_recipient', function () {
    it86_with(function () {
        $id = (int) ok_call('admin', 'create_page', ['title' => 'IT86 update', 'layout' => it_tp_layout([it86_form(IT86_OWNER), ['module' => 'divi/text', 'attrs' => ['content' => it_tp_value('<p>Tekst</p>')]]]), 'confirm_recipient_change' => true])->data['post_id'];
        $before = md5_of($id);
        $hash = content_hash_of($id);

        $refused = err_call('admin', 'update_module', ['post_id' => $id, 'path' => '0.0.0.0', 'attrs' => ['recipientEmail' => it_tp_value(IT86_OTHER)], 'expected_content_hash' => $hash], 'Refused, nothing was saved');
        has($refused->text, IT86_OWNER . ' -> ' . IT86_OTHER, 'the old and the new address are named');
        has($refused->text, 'field recipientEmail.innerContent');
        eq($before, md5_of($id), 'nothing was stored');

        // Clearing the field redirects the mail to the admin address: also a change.
        $cleared = err_call('admin', 'update_module', ['post_id' => $id, 'path' => '0.0.0.0', 'attrs' => ['recipientEmail' => null], 'expected_content_hash' => $hash], 'Refused, nothing was saved');
        has($cleared->text, IT86_OWNER . ' -> (empty');
        // Replacing all attributes without the field is the same.
        err_call('admin', 'update_module', ['post_id' => $id, 'path' => '0.0.0.0', 'mode' => 'replace', 'attrs' => ['formTitle' => it_tp_value('Nieuw')], 'expected_content_hash' => $hash], IT86_OWNER . ' -> (empty');
        eq($before, md5_of($id));

        // Other fields of the form, the same address again, and other modules change as before.
        $title = ok_call('admin', 'update_module', ['post_id' => $id, 'path' => '0.0.0.0', 'attrs' => ['formTitle' => it_tp_value('Offerte in twee minuten'), 'recipientEmail' => it_tp_value(strtoupper(IT86_OWNER))], 'expected_content_hash' => $hash])->data;
        has(content_of($id), 'Offerte in twee minuten');
        $text = ok_call('admin', 'update_module', ['post_id' => $id, 'path' => '0.0.0.1', 'attrs' => ['content' => it_tp_value('<p>Mail naar ' . IT86_OTHER . '</p>')], 'expected_content_hash' => $title['content_hash']])->data;
        has(content_of($id), 'Mail naar ' . IT86_OTHER);

        // With the user's agreement the address changes.
        $changed = ok_call('admin', 'update_module', ['post_id' => $id, 'path' => '0.0.0.0', 'attrs' => ['recipientEmail' => it_tp_value(IT86_OTHER)], 'expected_content_hash' => $text['content_hash'], 'confirm_recipient_change' => true])->data;
        has(content_of($id), '"recipientEmail":{"innerContent":{"desktop":{"value":"' . IT86_OTHER . '"}}}');
        ok(isset($changed['content_hash']));

        // Moving, duplicating and deleting the form bring no new address.
        $moved = ok_call('admin', 'move_module', ['post_id' => $id, 'path' => '0.0.0.0', 'index' => -1, 'to_parent_path' => '0.0.0', 'expected_content_hash' => $changed['content_hash']])->data;
        ok_call('admin', 'delete_module', ['post_id' => $id, 'path' => $moved['path'], 'expected_content_hash' => $moved['content_hash']]);
        lacks(content_of($id), 'elho/quote');
    });
});

scenario('elho_guard.insert_module_and_replace_page', function () {
    it86_with(function () {
        $id = (int) ok_call('admin', 'create_page', ['title' => 'IT86 insert', 'layout' => it_tp_layout([['module' => 'divi/text', 'attrs' => ['content' => it_tp_value('<p>Tekst</p>')]]])])->data['post_id'];
        $before = md5_of($id);
        $hash = content_hash_of($id);
        $refused = err_call('admin', 'insert_module', ['post_id' => $id, 'parent_path' => '0.0.0', 'node' => it86_form(IT86_OTHER), 'expected_content_hash' => $hash], 'Refused, nothing was saved');
        has($refused->text, '(no such form on the page before) -> ' . IT86_OTHER);
        eq($before, md5_of($id));
        // A form without a recipient goes in; so does one with a recipient once confirmed.
        $plain = ok_call('admin', 'insert_module', ['post_id' => $id, 'parent_path' => '0.0.0', 'node' => it86_form(null), 'expected_content_hash' => $hash])->data;
        $second = err_call('admin', 'insert_module', ['post_id' => $id, 'parent_path' => '0.0.0', 'node' => it86_form(IT86_OWNER), 'expected_content_hash' => $plain['content_hash']], '(empty');
        has($second->text, '-> ' . IT86_OWNER);
        $inserted = ok_call('admin', 'insert_module', ['post_id' => $id, 'parent_path' => '0.0.0', 'node' => it86_form(IT86_OWNER), 'expected_content_hash' => $plain['content_hash'], 'confirm_recipient_change' => true])->data;
        eq(2, substr_count(content_of($id), '<!-- wp:elho/quote {'));

        // replace_page: the same recipients may be written back, a new one is refused.
        $same = it_tp_layout([it86_form(IT86_OWNER, ['kicker' => it_tp_value('Offerte')]), it86_form(null)]);
        $kept = ok_call('admin', 'replace_page', ['post_id' => $id, 'layout' => $same, 'expected_content_hash' => $inserted['content_hash']])->data;
        has(content_of($id), '"kicker"');
        $stored = md5_of($id);
        $swap = it_tp_layout([it86_form(IT86_OTHER)]);
        $refusedReplace = err_call('admin', 'replace_page', ['post_id' => $id, 'layout' => $swap, 'expected_content_hash' => $kept['content_hash']], 'Refused, nothing was saved');
        has($refusedReplace->text, '-> ' . IT86_OTHER);
        has($refusedReplace->text, IT86_OWNER);
        eq($stored, md5_of($id));
        ok_call('admin', 'replace_page', ['post_id' => $id, 'layout' => $swap, 'expected_content_hash' => $kept['content_hash'], 'confirm_recipient_change' => true]);
        has(content_of($id), IT86_OTHER);
        lacks(content_of($id), IT86_OWNER);
    });
});

scenario('elho_guard.other_modules_are_not_touched_by_the_guard', function () {
    // Without the module set nothing is declared: a field of that name on another module is an ordinary field.
    it_tp_with([], function () {
        $id = (int) ok_call('admin', 'create_page', ['title' => 'IT86 acme', 'layout' => it_tp_layout([['module' => 'acme/banner', 'attrs' => ['title' => it_tp_value(IT86_OWNER)]]])])->data['post_id'];
        ok_call('admin', 'update_module', ['post_id' => $id, 'path' => '0.0.0.0', 'attrs' => ['title' => it_tp_value(IT86_OTHER)], 'expected_content_hash' => content_hash_of($id)]);
        has(content_of($id), IT86_OTHER);
    });
    // Divi's own contact form keeps its behaviour: its e-mail field changes without the argument.
    $form = '<!-- wp:divi/placeholder --><!-- wp:divi/section {"builderVersion":"5.18.2"} --><!-- wp:divi/row {"builderVersion":"5.18.2"} --><!-- wp:divi/column {"builderVersion":"5.18.2"} -->'
        . '<!-- wp:divi/text {"builderVersion":"5.18.2","content":{"innerContent":{"desktop":{"value":"x"}}}} /-->'
        . '<!-- /wp:divi/column --><!-- /wp:divi/row --><!-- /wp:divi/section --><!-- /wp:divi/placeholder -->';
    $id = make_post(['title' => 'IT86 native', 'content' => $form, 'meta' => builder_meta()]);
    ok_call('admin', 'update_module', ['post_id' => $id, 'path' => '0.0.0.0', 'attrs' => ['content' => it_tp_value('<p>' . IT86_OTHER . '</p>')], 'expected_content_hash' => content_hash_of($id)]);
    has(content_of($id), IT86_OTHER);
});

scenario('elho_guard.delivery_check_reads_the_alt_fields_of_before_after', function () {
    it86_with(function () {
        $image = static function (string $file): array {
            return ['innerContent' => ['desktop' => ['value' => ['src' => 'http://localhost:8089/wp-content/uploads/2026/11/' . $file, 'id' => 0]]]];
        };
        $good = ['module' => 'elho-supreme/before-after', 'attrs' => ['beforeImage' => $image('voor.webp'), 'afterImage' => $image('na.webp'), 'beforeAlt' => it_tp_value('De muur voor het stucwerk'), 'afterAlt' => it_tp_value('De muur na het stucwerk')]];
        $half = ['module' => 'elho-supreme/before-after', 'attrs' => ['beforeImage' => $image('voor.webp'), 'afterImage' => $image('na.webp'), 'beforeAlt' => it_tp_value('De muur voor het stucwerk')]];
        $id = (int) ok_call('admin', 'create_page', ['title' => 'IT86 before after', 'layout' => it_tp_layout([$good, $half])])->data['post_id'];
        $out = ok_call('admin', 'check_page_ready', ['post_id' => $id])->data;
        $byPath = [];
        foreach ($out['findings'] as $finding) {
            if ($finding['rule'] === 'image_no_alt') {
                $byPath[$finding['path']] = $finding;
            }
        }
        ok(!isset($byPath['0.0.0.0']), 'alt texts in beforeAlt and afterAlt count: no warning');
        ok(isset($byPath['0.0.0.1']), 'an empty alt field is still reported');
        has($byPath['0.0.0.1']['message'], 'An image has no alt text.');
        has($byPath['0.0.0.1']['fix'], 'afterAlt.innerContent.desktop.value');
        eq(['src' => 'beforeImage.innerContent', 'alt' => 'beforeAlt.innerContent'], ok_call('admin', 'get_module_schema', ['name' => 'elho-supreme/before-after'])->data['plugin_notes']['images'][0]);
    });
});

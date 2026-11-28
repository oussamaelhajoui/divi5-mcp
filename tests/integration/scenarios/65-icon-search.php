<?php
// search_icons: the built-in icon list read from Divi's own files, and the Icon Manager catalogue of Divi 5.17+
// (mu-plugins/fake-canvas-icons.php returns the option it_fake_icon_manager from IconManager::catalog()).

/** Rows in the shape of Divi's iconList.json. */
function it_icon_rows(): array
{
    $rows = [
        ['searchTerms' => 'arrow up direction previous collapse', 'unicode' => '&#x21;', 'name' => 'Arrow Up', 'styles' => ['divi', 'line'], 'fontWeight' => 400, 'decodedUnicode' => '!'],
        ['searchTerms' => 'arrow right direction next forward', 'unicode' => '&#x24;', 'name' => 'Arrow Right', 'styles' => ['divi', 'line'], 'fontWeight' => 400, 'decodedUnicode' => '$'],
        ['searchTerms' => 'call telephone contact', 'unicode' => '&#xe090;', 'name' => 'Phone', 'styles' => ['divi', 'solid'], 'fontWeight' => 400, 'decodedUnicode' => 'x'],
        ['searchTerms' => 'call mobile telephone', 'unicode' => '&#xf095;', 'name' => 'Phone', 'styles' => ['fa', 'solid'], 'fontWeight' => 900, 'decodedUnicode' => 'y'],
        ['searchTerms' => 'smartphone mobile cell', 'unicode' => '&#xf3cd;', 'name' => 'Mobile Alt', 'styles' => ['fa', 'solid'], 'fontWeight' => 900, 'decodedUnicode' => 'z'],
    ];
    for ($i = 0; $i < 30; $i++) {
        $rows[] = ['searchTerms' => 'star rating favourite', 'unicode' => '&#xe' . (100 + $i) . ';', 'name' => 'Star ' . sprintf('%02d', $i), 'styles' => ['divi', 'solid'], 'fontWeight' => 400, 'decodedUnicode' => '*'];
    }
    return $rows;
}

/** A fixture Divi directory that holds only the icon list, at the path Divi keeps it. */
function it_icon_root(): string
{
    $root = WP_CONTENT_DIR . '/uploads/it-fixtures/divi-icons';
    $dir = $root . '/includes/builder-5/visual-builder/packages/icon-library/src/components/icon-font';
    wp_mkdir_p($dir);
    file_put_contents($dir . '/iconList.json', json_encode(it_icon_rows()));
    return $root;
}

function it_icon_reset(): void
{
    delete_option('it_source_roots');
    delete_option('it_fake_icon_manager');
}

scenario('icons.search_builtin_list', function () {
    it_icon_reset();
    try {
        in_list('search_icons', tool_names('contributor'), 'everyone who edits may search icons');
        not_in_list('search_icons', tool_names('subscriber'));

        // No Divi files and no Icon Manager: a clear sentence, no fatal.
        update_option('it_source_roots', []);
        err_call('admin', 'search_icons', ['query' => 'phone'], 'icon list was not found');

        update_option('it_source_roots', ['Divi theme' => it_icon_root()]);
        $found = ok_call('admin', 'search_icons', ['query' => 'arrow right'])->data;
        eq('Divi built-in icon list', $found['source']);
        eq(1, $found['total']);
        eq(['unicode' => '&#x24;', 'type' => 'divi', 'weight' => '400'], $found['icons'][0]['value'], 'the value a module stores');
        eq('Arrow Right', $found['icons'][0]['name']);
        eq(['Divi Icons'], $found['icons'][0]['collections']);
        has($found['note'], 'Divi 5.17');
        has($found['how_to_use'], 'icon.innerContent.desktop.value');
        eq(['divi', 'fa'], array_column($found['collections'], 'id'));

        $phones = ok_call('admin', 'search_icons', ['query' => 'phone'])->data;
        eq(['Phone', 'Phone', 'Mobile Alt'], array_column($phones['icons'], 'name'));
        eq(['divi', 'fa', 'fa'], array_map(static function ($i) {
            return $i['value']['type'];
        }, $phones['icons']));
        eq('900', $phones['icons'][1]['value']['weight'], 'Font Awesome solid icons carry weight 900');
        eq(['Phone', 'Mobile Alt'], array_column(ok_call('admin', 'search_icons', ['query' => 'phone', 'collection' => 'Font Awesome'])->data['icons'], 'name'));

        // Capped and paged.
        $stars = ok_call('admin', 'search_icons', ['query' => 'star'])->data;
        eq(30, $stars['total']);
        eq(20, count($stars['icons']), '20 per call by default');
        eq(20, $stars['next_offset']);
        $rest = ok_call('admin', 'search_icons', ['query' => 'star', 'offset' => 20])->data;
        eq(10, count($rest['icons']));
        eq(null, $rest['next_offset']);
        eq('Star 20', $rest['icons'][0]['name']);
        eq(100, ok_call('admin', 'search_icons', ['limit' => 5000])->data['limit'], 'limit is capped at 100');
        eq(35, ok_call('admin', 'search_icons', ['limit' => 100])->data['total'], 'no query lists everything');
        eq(3, count(ok_call('admin', 'search_icons', ['query' => 'star', 'limit' => 3])->data['icons']));

        $none = ok_call('admin', 'search_icons', ['query' => 'unicorn rainbow'])->data;
        eq(0, $none['total']);
        has($none['hint'], 'shorter');
        has(ok_call('admin', 'search_icons', ['query' => 'phone', 'collection' => 'nope'])->data['hint'], 'no collection "nope"');

        // The value goes into a module as it is.
        $page = make_post(['content' => divi_content(['<p>x</p>'])]);
        $value = $phones['icons'][0]['value'];
        $inserted = ok_call('admin', 'insert_module', [
            'post_id' => $page,
            'parent_path' => '0.0.0',
            'node' => ['module' => 'divi/icon-list', 'children' => [['module' => 'divi/icon-list-item', 'attrs' => ['icon' => ['innerContent' => ['desktop' => ['value' => $value]]], 'title' => ['innerContent' => ['desktop' => ['value' => 'Call us']]]]]]],
            'expected_content_hash' => content_hash_of($page),
        ])->data;
        eq(true, $inserted['saved']);
        $stored = outline_map(get_page_data('admin', $page)['outline'])[$inserted['path'] . '.0']['attrs'];
        eq($value, $stored['icon']['innerContent']['desktop']['value'], 'the icon value is stored unchanged');
        has(content_of($page), '"type":"divi","weight":"400"');
    } finally {
        it_icon_reset();
    }
});

scenario('icons.search_icon_manager_collections', function () {
    it_icon_reset();
    try {
        // The catalogue shape of IconManager::catalog(): built-ins plus an uploaded asset, its glyphs and collections.
        $rows = array_slice(it_icon_rows(), 0, 5);
        $icons = [];
        $ids = ['divi' => [], 'fa' => []];
        foreach ($rows as $row) {
            $type = $row['styles'][0];
            $id = $type . ':' . $row['fontWeight'] . ':' . $row['unicode'];
            $ids[$type][] = $id;
            $icons[] = ['id' => $id, 'assetId' => $type, 'weight' => (string) $row['fontWeight'], 'unicode' => $row['unicode'], 'name' => $row['name'], 'searchTerms' => $row['searchTerms']];
        }
        $icons[] = ['id' => 'divi-custom-55:400:&#xe900;', 'assetId' => 'divi-custom-55', 'weight' => '400', 'unicode' => '&#xe900;', 'name' => 'Brand Phone', 'searchTerms' => 'logo call'];
        $icons[] = ['id' => 'divi-custom-55:400:&#xe901;', 'assetId' => 'divi-custom-55', 'weight' => '400', 'unicode' => '&#xe901;', 'name' => 'Retired Phone', 'searchTerms' => 'old'];
        update_option('it_fake_icon_manager', [
            'revision' => 3,
            'assets' => [
                ['id' => 'divi', 'attachmentId' => 0, 'mappingAttachmentId' => 0, 'kind' => 'font', 'url' => '', 'family' => 'ETmodules'],
                ['id' => 'fa', 'attachmentId' => 0, 'mappingAttachmentId' => 0, 'kind' => 'font', 'url' => '', 'family' => 'FontAwesome'],
                ['id' => 'divi-custom-55', 'attachmentId' => 55, 'mappingAttachmentId' => 0, 'kind' => 'svg', 'url' => 'http://localhost/a.svg', 'family' => 'DiviCustom55'],
            ],
            'icons' => $icons,
            'collections' => [
                ['id' => 'divi', 'name' => 'Divi Icons', 'enabled' => true, 'builtin' => true, 'iconIds' => $ids['divi']],
                ['id' => 'fa', 'name' => 'Font Awesome', 'enabled' => true, 'builtin' => true, 'iconIds' => $ids['fa']],
                ['id' => 'brand', 'name' => 'Brand Icons', 'enabled' => true, 'builtin' => false, 'iconIds' => ['divi-custom-55:400:&#xe900;', 'fa:900:&#xf095;'], 'restoreIconIds' => []],
                ['id' => 'retired', 'name' => 'Retired', 'enabled' => false, 'builtin' => false, 'iconIds' => ['divi-custom-55:400:&#xe901;'], 'restoreIconIds' => []],
            ],
        ]);
        // No Divi files at all: the Icon Manager alone is enough.
        update_option('it_source_roots', []);

        $found = ok_call('admin', 'search_icons', ['query' => 'phone'])->data;
        eq('Divi Icon Manager', $found['source']);
        ok(!isset($found['note']), 'no "built-in only" note');
        eq(['Phone', 'Phone', 'Brand Phone', 'Mobile Alt'], array_column($found['icons'], 'name'));
        $brand = $found['icons'][2];
        eq(['unicode' => '&#xe900;', 'type' => 'divi-custom-55', 'weight' => '400'], $brand['value'], 'an uploaded icon uses its asset id as type');
        eq('svg', $brand['kind']);
        eq(['Brand Icons'], $brand['collections']);
        eq(['Font Awesome', 'Brand Icons'], $found['icons'][1]['collections']);
        eq(['divi', 'fa', 'brand', 'retired'], array_column($found['collections'], 'id'));
        eq(false, $found['collections'][3]['enabled']);

        eq(['Brand Phone', 'Phone'], array_column(ok_call('admin', 'search_icons', ['collection' => 'brand'])->data['icons'], 'name'), 'a collection can be listed');
        eq(0, ok_call('admin', 'search_icons', ['query' => 'retired'])->data['total'], 'a collection that is switched off is not searched');
        eq(['Retired Phone'], array_column(ok_call('admin', 'search_icons', ['query' => 'retired', 'include_disabled' => true])->data['icons'], 'name'));
        eq('Divi Icon Manager', ok_call('editor', 'search_icons', ['query' => 'brand'])->data['source']);
    } finally {
        it_icon_reset();
    }
});

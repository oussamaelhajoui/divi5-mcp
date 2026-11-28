<?php
// The guide topics divi_features and divi_bugs follow the site's Divi version and its modules. The stack's fake Divi
// reports the version of the option it_fake_divi_version (ET_BUILDER_VERSION); what the topics say comes from Divi's
// changelog, not from a rendered page.

/** Runs $body with the fake Divi reporting $version, then puts 5.18.2 back. */
function kn74_with_version(string $version, callable $body): void
{
    update_option('it_fake_divi_version', $version);
    flush_plugin_caches();
    try {
        $body();
    } finally {
        update_option('it_fake_divi_version', '5.18.2');
        flush_plugin_caches();
    }
}

/** @return string[] the divi/ module names a text mentions */
function kn74_modules_in(string $text): array
{
    preg_match_all('#divi/[a-z0-9-]+#', $text, $m);
    return array_values(array_unique($m[0]));
}

scenario('knowledge.features_on_current_divi', function () {
    update_option('it_fake_divi_version', '5.18.2');
    flush_plugin_caches();
    $text = ok_call('admin', 'get_authoring_guide', ['topic' => 'divi_features'])->text;
    has($text, '## Topic divi_features: Native Divi features');
    has($text, 'for the Divi 5.18.2 of this site');
    foreach (['aspectRatio in the sizing group', 'textEffects', 'backdropBlur', 'variable math', 'Icon Manager', 'Components with Slots', '(Divi 5.5+)', '(Divi 5.18+)'] as $needle) {
        has($text, $needle);
    }
    lacks($text, 'NOT on this site', 'nothing is newer than 5.18.2');

    // The topic never names a module this site cannot build: every module in it is served by get_module_schema.
    $named = kn74_modules_in($text);
    ok(in_array('divi/icon-list', $named, true), 'a module the site has is named (divi/icon-list)');
    foreach ($named as $module) {
        $schema = ok_call('admin', 'get_module_schema', ['name' => $module])->data;
        eq(true, $schema['known'], $module . ' is known to get_module_schema');
    }
    foreach (['divi/charts', 'divi/tooltip', 'divi/lottie', 'divi/svg'] as $absent) {
        not_in_list($absent, $named, 'the fake Divi has no ' . $absent);
    }

    // No bug of an older Divi applies to 5.18.2, so there is no such topic.
    $core = ok_call('admin', 'get_authoring_guide')->text;
    has($core, '- divi_features: Native Divi features');
    lacks($core, '- divi_bugs:');
    err_call('admin', 'get_authoring_guide', ['topic' => 'divi_bugs'], 'Unknown topic "divi_bugs"');
});

scenario('knowledge.features_and_bugs_on_older_divi', function () {
    kn74_with_version('5.10.1', function () {
        $text = ok_call('admin', 'get_authoring_guide', ['topic' => 'divi_features'])->text;
        has($text, 'for the Divi 5.10.1 of this site');
        has($text, '- Fixed aspect ratio of a box, image or video: aspectRatio', '5.5 feature is offered');
        has($text, 'NOT on this site until Divi is updated');
        has($text, 'Frosted glass, blur behind a panel (Divi 5.11.1)');
        has($text, 'Sizes computed from other sizes (Divi 5.18)');
        lacks($text, '- Frosted glass', 'a newer option is not offered as usable');
        lacks($text, 'backdropBlur');

        $core = ok_call('admin', 'get_authoring_guide')->text;
        has($core, '- divi_bugs: Known Divi bugs');
        $bugs = ok_call('admin', 'get_authoring_guide', ['topic' => 'divi_bugs'])->text;
        has($bugs, 'Bugs of the Divi 5.10.1 on this site');
        has($bugs, '- Before 5.12.0: a background gradient on a module');
        lacks($bugs, 'divi/link', 'a bug about a module this site does not have is left out');
        has($bugs, '- Before 5.18.2:');
        lacks($bugs, 'Before 5.10.0', 'a bug fixed in 5.10.0 is not listed for 5.10.1');
        lacks($bugs, 'Before 5.6.0');
    });

    // A two-part version (Divi released "5.13") is read as 5.13.0.
    kn74_with_version('5.13', function () {
        $bugs = ok_call('admin', 'get_authoring_guide', ['topic' => 'divi_bugs'])->text;
        has($bugs, 'Bugs of the Divi 5.13 on this site');
        has($bugs, '- Before 5.15.0:');
        lacks($bugs, 'Before 5.14.0', 'the tabs bug is left out: this site has no divi/tabs');
        lacks($bugs, 'Before 5.12.1');
        lacks($bugs, 'Before 5.13');
        $text = ok_call('admin', 'get_authoring_guide', ['topic' => 'divi_features'])->text;
        has($text, 'backdropBlur', '5.11.1 feature on 5.13');
    });

    $bugsGone = err_call('admin', 'get_authoring_guide', ['topic' => 'divi_bugs'], 'Unknown topic');
    ok($bugsGone->isError, 'back on 5.18.2 the bugs topic is gone');
});

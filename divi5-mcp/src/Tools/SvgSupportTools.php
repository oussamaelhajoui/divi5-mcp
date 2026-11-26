<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Media\SvgSupportRules;
use Divi5Mcp\Wp\SvgSupport;

/**
 * The SVG Support plugin (svg-support): read, change and restore its settings, and audit the SVG files in the media
 * library. Changes that make SVG uploads less safe have their own tool with the two-step confirmation. Every tool
 * works without the plugin: the settings tools say it is not active, audit_svg still scans the media library.
 */
final class SvgSupportTools extends AbstractToolProvider
{
    const GROUP = 'media';

    public static function groups(): array
    {
        return [self::GROUP => true];
    }

    /** @return array<int, array{name: string, slug: string, tested: string, summary: string}> */
    public static function supportedPlugins(): array
    {
        return [[
            'name' => 'SVG Support',
            'slug' => 'svg-support',
            'tested' => '2.6.4',
            'summary' => 'Makes import_media accept safe SVG files; read, change and restore the plugin\'s settings (upload roles, sanitising, inline rendering) with a confirmation step for anything that weakens upload safety, and audit the SVG files in the media library for scripts and external references.',
        ]];
    }

    public static function register(ToolRegistry $registry): void
    {
        $hash = ['type' => 'string', 'description' => 'state_hash from your latest get_svg_support_settings call (required unless dry_run).'];
        $dry = ['type' => 'boolean', 'description' => 'true: report what would change, change nothing.'];

        $registry->register(new Tool(
            'get_svg_support_settings',
            'Reads the SVG Support plugin\'s settings: who may upload SVG files, which roles skip sanitising, front-end sanitising, minify, advanced mode (inline rendering) with its target class and script options, delete data on uninstall; each with what it does and the recommended value, plus what is weak now, state_hash and the snapshots. Changes nothing.',
            [],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'manage_options',
            [SvgSupport::class, 'read']
        ));

        $registry->register(new Tool(
            'set_svg_support_settings',
            'Changes SVG Support settings from a closed list (' . implode(', ', SvgSupportRules::keys()) . ') the way the plugin\'s settings screen saves them, snapshots the previous state and reads every value back ("verified"). Refused here: adding a role to unsanitized_upload_roles, adding a role other than administrator to upload_roles, and switching sanitize_front_end off (stored XSS risk; those need weaken_svg_support_settings). Call with dry_run: true first.',
            [
                'changes' => ['type' => 'object', 'description' => '{setting: value}: true/false for switches; upload_roles and unsanitized_upload_roles: a list of role slugs ([] for none); css_target_class: one class name or "" for the default "style-svg".'],
                'dry_run' => $dry,
                'expected_state_hash' => $hash,
            ],
            ['changes'],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [SvgSupport::class, 'set']
        ));

        $registry->register(new Tool(
            'weaken_svg_support_settings',
            'Makes SVG uploads less safe in the SVG Support plugin, only on the site owner\'s explicit request: lets a role upload SVG files without sanitising (unsanitized_upload_roles), lets a role other than administrator upload them (upload_roles), or switches front-end sanitising off (sanitize_front_end: false). An unsanitised SVG can run script in the browser of everyone who opens it (stored XSS). Snapshots the previous state.',
            [
                'changes' => ['type' => 'object', 'description' => '{upload_roles?: [roles], unsanitized_upload_roles?: [roles], sanitize_front_end?: false}; only values that weaken the current state.'],
                'expected_state_hash' => $hash,
            ],
            ['changes', 'expected_state_hash'],
            self::GROUP,
            Tool::RISK_DANGEROUS,
            'manage_options',
            [SvgSupport::class, 'weaken'],
            [SvgSupport::class, 'weakenPreview']
        ));

        $registry->register(new Tool(
            'restore_svg_support_settings',
            'Puts the SVG Support settings back to a snapshot taken before an earlier change (index 0 = newest; get_svg_support_settings lists them). The current state becomes a new snapshot first. A restore never weakens upload safety: such settings in the snapshot are skipped and listed under not_restored.',
            [
                'index' => ['type' => 'integer', 'description' => 'Snapshot index (0 = newest).'],
                'dry_run' => $dry,
                'expected_state_hash' => $hash,
            ],
            ['index'],
            self::GROUP,
            Tool::RISK_WRITE,
            'manage_options',
            [SvgSupport::class, 'restore']
        ));

        $registry->register(new Tool(
            'audit_svg',
            'Audits SVG safety on this site: which SVG plugin is active, whether uploads are sanitised and who may upload (read for SVG Support), and a scan of the SVG files in the media library (newest ' . SvgSupport::SCAN_FILES . ', up to 1 MB each) for scripts, event handler attributes, foreignObject, javascript: URLs, external references, embedded data URIs and DOCTYPE/ENTITY. Returns file names with the kind and number of findings, never file content; gzip .svgz files are reported as not scanned. Changes nothing.',
            [],
            [],
            self::GROUP,
            Tool::RISK_READ,
            'manage_options',
            [SvgSupport::class, 'audit']
        ));
    }

    public static function guideSections(): array
    {
        if (SvgSupport::version() === null) {
            return [];
        }
        return [[
            'id' => 'svg_support',
            'title' => 'SVG Support',
            'order' => 1006,
            'text' => "Safe settings and an audit for SVG uploads.\n"
                . "- With SVG Support active and the connected user in its upload roles, import_media accepts an SVG that passes this plugin's own allow-list (see the topic media_video_svg); SVG Support sanitises the file as well. A refusal names the part to remove: export a plain SVG and retry.\n"
                . "- get_svg_support_settings first. Safe state: upload_roles [\"administrator\"], unsanitized_upload_roles [], sanitize_front_end true. \"weak_now\" lists what differs; fix it with set_svg_support_settings {changes, dry_run: true}, then again with expected_state_hash.\n"
                . "- Never weaken those three on your own. weaken_svg_support_settings exists for the owner's explicit wish only: it previews the risk (stored XSS: a script in an SVG runs for everyone who opens it) and needs their go-ahead in the chat.\n"
                . "- advanced_mode (inline rendering of <img class=\"style-svg\">) adds a script to every page; Divi shows SVG images without it. Switch it on only when the SVG's inner parts must be styled or animated, and keep force_inline_svg off.\n"
                . "- audit_svg scans the SVG files already in the media library and reports file names with the kind of finding (script, event_handler, foreign_object, external_reference, ...). \"dangerous\" files: tell the owner, replace them with a plain export, trash_media the old one. .svgz files are never unpacked: replace them with .svg.\n"
                . "- Undo a settings change: restore_svg_support_settings {index: 0}.\n",
        ]];
    }
}

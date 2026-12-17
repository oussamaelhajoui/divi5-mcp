<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Design\CssRules;
use Divi5Mcp\Design\Examples;
use Divi5Mcp\Design\GuideTopics;
use Divi5Mcp\Design\ModuleChooser;
use Divi5Mcp\Wp\ModuleMeta;
use Divi5Mcp\Layout\FieldWalker;
use Divi5Mcp\Layout\ModuleNames;
use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Wp\Conventions;
use Divi5Mcp\Wp\DesignSystem;
use Divi5Mcp\Wp\SiteCatalog;
use Divi5Mcp\Wp\SiteProfile;
use Divi5Mcp\Wp\ThirdPartyModules;

/**
 * The authoring guide and the per-module schema: what an AI client needs to
 * read before it builds or edits a Divi 5 page on this site.
 */
final class GuideTools extends AbstractToolProvider
{
    const MODULE_CLASS = 'ET\\Builder\\Packages\\ModuleLibrary\\ModuleRegistration';
    const SCHEMA_MAX_JSON = 8000;
    const GUIDE_MAX = 30000;
    const MODULE_LIST_MIN = 1500;
    const MODULE_LIST_MUST = 40;
    /** Bytes of the guide that stay free for the module list, however many topics there are. */
    const MODULE_LIST_RESERVE = 4000;
    const MODULE_LIST_SHORT = 10;
    const LIST_MAX = 15;
    const MODINFO_PREFIX = 'divi5_mcp_modinfo_';
    const MODINFO_TTL = 3600;

    public static function groups(): array
    {
        return ['pages' => true];
    }

    public static function available(): bool
    {
        return self::diviAvailable();
    }

    public static function register(ToolRegistry $registry): void
    {
        $registry->register(new Tool(
            'get_authoring_guide',
            'Returns the guide for building and editing Divi 5 pages through this server: the workflow, the layout format with a complete example, the structure rules, how attributes are shaped, how paths and hashes work, design rules and this site\'s design system, a design attribute cookbook, this site\'s global colors and fonts, image and SEO rules, the active plugins, this site\'s conventions for new pages and the Divi modules available on this site. This is the core guide: it ends with a list of topics (theme builder, site identity and menus, design variables and presets, cache, local SEO, performance, translations, library, media SVG and video). Call this first, before any other page tool. Before using the tools of a topic, call it again with that topic (or topic "all" for every topic).',
            ['topic' => ['type' => 'string', 'description' => 'Optional. A topic id from the "Topics" list of the core guide (for example theme_builder, site_identity, variables, cache, local_seo), or "all" for every topic. Returns only the full text of that topic.']],
            [],
            'pages',
            Tool::RISK_READ,
            'edit_posts',
            [self::class, 'authoringGuide']
        ));

        $registry->register(new Tool(
            'get_module_schema',
            'Shows what one Divi module accepts on this site: title and description, its attribute keys, its registered attributes, fields (the attribute path and label of every content field, plus the names of its design groups), its default attributes and up to three rich examples of its attributes taken from existing pages. Call this before you use a module in create_page, replace_page or insert_module, and model your attributes on the examples. For a ready-to-insert node of a module (with its item children, placeholders at the text fields and the design system fonts) call get_module_starter instead. Use get_authoring_guide for the list of module names.',
            ['name' => ['type' => 'string', 'description' => 'Module block name, for example "divi/text".']],
            ['name'],
            'pages',
            Tool::RISK_READ,
            'edit_posts',
            [self::class, 'moduleSchema']
        ));

        $registry->register(new Tool(
            'get_design_example',
            'Returns a complete, valid layout snippet (the format of create_page and insert_module) for a common design pattern, built from this site\'s design system (colours, heading and body fonts, type scale for desktop, tablet and phone, padding, content width, radius, button style): kind "hero" (full-width hero with a strong overlay for readable text on a photo; options text_side left|center, overlay strong|medium), "two_column_cards", "cta_band", "split_image_text" (image one side, text and button the other; option reverse), "feature_grid" (heading plus 2-4 columns of image, heading and text; option count), "testimonial_band" (large quote and attribution; placeholders marked REPLACE:, never invent a quote), "contact_band" (phone, email, area served from the site profile, button) or, built on purpose-built modules through get_module_starter and only when this site has them, "faq_accordion" (heading plus accordion; option items 1-12), "process_steps" (heading plus icon list or timeline; option items 1-12), "gallery_band" (heading plus gallery) and "before_after" (before/after comparison plus caption). Theme Builder header/footer layouts: "header_solid", "header_transparent", "header_split", "footer_columns" (options menu_id, cta_label, cta_url, sticky; read the notes). For any other module call get_module_starter. Buttons are styled, colour schemes checked and section padding explicit. Replace every REPLACE: text and every REPLACE_WITH_IMPORTED_MEDIA_URL with a url from the media library (list_media first, import_media only when nothing fits): the server refuses a layout that still contains the placeholder. used_defaults lists design system values that were not set and were replaced by neutral stand-ins.',
            [
                'kind' => ['type' => 'string', 'enum' => Examples::KINDS, 'description' => 'One of: ' . implode(', ', Examples::KINDS) . '.'],
                'text_side' => ['type' => 'string', 'enum' => ['left', 'center'], 'description' => 'hero only: where the text sits. Default left.'],
                'overlay' => ['type' => 'string', 'enum' => ['strong', 'medium'], 'description' => 'hero only: darkness of the overlay on the photo. Default strong.'],
                'reverse' => ['type' => 'boolean', 'description' => 'split_image_text only: true puts the image on the right.'],
                'count' => ['type' => 'integer', 'description' => 'feature_grid only: number of columns, 2 to 4. Default 3.'],
                'items' => ['type' => 'integer', 'description' => 'faq_accordion and process_steps only: number of questions or steps, 1 to 12. Default 5 (faq_accordion) or 4 (process_steps).'],
                'menu_id' => ['type' => 'string', 'description' => 'header kinds only: the WordPress menu id (written only where this site\'s divi/menu metadata stores it).'],
                'cta_label' => ['type' => 'string', 'description' => 'header kinds only: button label. Default: the phone number of the business profile.'],
                'cta_url' => ['type' => 'string', 'description' => 'header kinds only: button link (/path, https URL, tel: or mailto:). Default: tel: link or /contact/.'],
                'sticky' => ['type' => 'boolean', 'description' => 'header kinds only: the header sticks to the top while scrolling.'],
            ],
            ['kind'],
            'pages',
            Tool::RISK_READ,
            'edit_posts',
            [self::class, 'designExample']
        ));
    }

    public static function designExample(array $args): array
    {
        $kind = isset($args['kind']) && is_string($args['kind']) ? trim($args['kind']) : '';
        try {
            $options = [];
            foreach (['text_side', 'overlay', 'reverse', 'count', 'items', 'menu_id', 'cta_label', 'cta_url', 'sticky'] as $name) {
                if (array_key_exists($name, $args) && $args[$name] !== null && $args[$name] !== '') {
                    $options[$name] = $args[$name];
                }
            }
            $profile = SiteProfile::resolved();
            $options['profile'] = ['brand' => (string) $profile['brand'], 'location' => (string) $profile['location']];
            if (in_array($kind, \Divi5Mcp\Design\HeaderFooterExamples::KINDS, true)) {
                $options['profile'] += self::chromeProfile();
            }
            $example = Examples::build($kind, DesignSystem::stored(), $options, static function (string $module): ?array {
                return ModuleMeta::bundle($module);
            });
        } catch (\InvalidArgumentException $e) {
            throw new ToolException($e->getMessage());
        }
        $example['next_step'] = (in_array($kind, \Divi5Mcp\Design\HeaderFooterExamples::KINDS, true) ? 'Save it as the header or footer layout of a Theme Builder template with save_template (dry_run first). ' : '') . 'Replace every REPLACE: text and every REPLACE_WITH_IMPORTED_MEDIA_URL (list_media first; import_media only when nothing fits), then create_page or insert_module and look at get_preview_link.';
        $example['note'] = count($example['used_defaults']) > 0
            ? 'Values listed in used_defaults are neutral stand-ins because the design system does not set them; use get_design_system / set_design_system to settle them with the site owner.'
            : 'Built entirely from the stored design system.';
        return $example;
    }

    public static function authoringGuide(array $args): string
    {
        // Feature sections come from the tool providers (a failing provider is skipped). Core ones belong to the core guide, the rest are topics.
        [$providerCore, $topics] = GuideTopics::split(Providers::collectGuideSections(Providers::all()));

        $requested = isset($args['topic']) && is_string($args['topic']) ? trim($args['topic']) : '';
        if ($requested !== '') {
            $answer = GuideTopics::answer($topics, $requested);
            if ($answer === null) {
                throw new ToolException('Unknown topic "' . $requested . '". Valid topics: ' . implode(', ', GuideTopics::validIds($topics)) . '. Call get_authoring_guide without a topic for the core guide and the topic list.');
            }
            return $answer;
        }

        $catalog = SiteCatalog::instance();

        $sections = [];

        $sections[] = ['id' => 'core_1', 'title' => '1. Workflow', 'order' => 100, 'text' => ""
            . "- To change an existing page: list_content (find the post_id) -> get_page (read the outline, paths and hashes) -> change it with update_module, insert_module, move_module or delete_module, passing the expected_hash (module) or expected_content_hash (page) you read; every write response returns the new content_hash (and hash), so you can chain edits without reading again -> get_preview_link and look at the result (preview_url in write responses needs a WordPress login).\n"
            . "- To make a new page: get_design_system, then section 2a (which content belongs in which module) and get_module_starter for every module with a purpose (accordion, icon list, testimonial, gallery...), get_module_schema for the rest -> create_page (it is saved as a draft unless you say otherwise) -> get_preview_link and look at it.\n"
            . "- Build big pages incrementally: create_page with only the first section, then insert_module one section at a time (parent_path omitted, expected_content_hash = the content_hash from the previous response).\n"
            . "- To replace a whole page: replace_page (expected_content_hash is required; an empty layout needs allow_empty). Its response lists dropped_texts: texts that were on the old page and are missing from the new layout. Check it.\n"
            . "- When in doubt, call validate_layout first: it checks a layout without saving anything.\n"
            . "- Content writes are refused when the site keeps fewer than 2 revisions (see revisions_to_keep in site_info), because they could not be undone. Every write is saved as a restorable revision first. list_versions and restore_version bring an earlier state back. trash_content moves a page to the trash (it never deletes permanently).\n"
            . "- Last step of every build or change: design rule 9.\n\n"];

        $sections[] = ['id' => 'core_2', 'title' => '2. Design rules (follow unless the user asks otherwise)', 'order' => 200, 'text' => "" . DesignRules::text(self::globalsCustom()) . "\n\n"
            . "### This site's design system\n" . self::designSystemText() . "\n"];

        $chooser = $catalog->isEmpty() ? '' : ModuleChooser::text($catalog->names());
        if ($chooser !== '') {
            $sections[] = ['id' => 'core_2a', 'title' => '2a. Choose the right module', 'order' => 210, 'text' => "" . $chooser . "\n"];
        }

        $sections[] = ['id' => 'core_2b', 'title' => '2b. Advanced design toolbox', 'order' => 220, 'text' => "" . self::toolboxText() . "\n"];

        $sections[] = ['id' => 'core_3', 'title' => '3. Layout format', 'order' => 300, 'text' => ""
            . "A layout is a list of module objects: {\"module\": \"divi/...\", \"attrs\": {...}, \"children\": [...]}. \"attrs\" and \"children\" are optional. The top level is a list of sections. The site's Divi version is added to each module as builderVersion for you; leave it out.\n"
            . "Complete small example (section > row > column > text):\n"
            . "[\n"
            . "  {\"module\": \"divi/section\", \"children\": [\n"
            . "    {\"module\": \"divi/row\", \"children\": [\n"
            . "      {\"module\": \"divi/column\", \"attrs\": {\"module\": {\"advanced\": {\"type\": {\"desktop\": {\"value\": \"4_4\"}}}}}, \"children\": [\n"
            . "        {\"module\": \"divi/text\", \"attrs\": {\"content\": {\"innerContent\": {\"desktop\": {\"value\": \"<h2>Welcome</h2><p>Intro text.</p>\"}}}}}\n"
            . "      ]}\n"
            . "    ]}\n"
            . "  ]}\n"
            . "]\n"
            . "Here the text sits at content.innerContent.desktop.value (HTML) and the column width at module.advanced.type.desktop.value (4_4 = full width, 1_2 = half, and so on).\n\n"];

        $sections[] = ['id' => 'core_4', 'title' => '4. Structure rules', 'order' => 400, 'text' => ""
            . "S1. The top level contains only divi/section.\n"
            . "S2. A divi/section contains only divi/row. A section is fullwidth only when module.advanced.type.desktop.value is exactly \"fullwidth\"; only such a section may hold divi/fullwidth-* modules, and it holds nothing else. A regular section already spans the viewport: for a full-width band put the background on the section and use section > row > column.
"
            . "S3. A divi/row contains only divi/column; a divi/row-inner contains only divi/column-inner.\n"
            . "S4. A column (divi/column or divi/column-inner) holds modules and may hold nested rows: column > row > column, or column > row-inner > column-inner. It never holds a section, column or column-inner.\n"
            . "S5. divi/fullwidth-* modules are valid only directly inside a fullwidth section (S2), never inside a regular section, a row or a column.\n"
            . "A row nested inside a column (column > row > column) is valid and not an error.\n"
            . "The server checks these rules (and the module names) before saving and refuses a layout that breaks them, with a message that says what to fix.\n\n"];

        $sections[] = ['id' => 'core_5', 'title' => '5. Attributes', 'order' => 500, 'text' => ""
            . "- Attributes are grouped per element (for example module, content, button, field). Within an element the groups are advanced, decoration (background, spacing, layout, sizing, border, boxShadow, font groups, animation...), meta (adminLabel) and innerContent.\n"
            . "- Rows carry module.advanced.columnStructure / flexColumnStructure and columns carry module.advanced.type (the width, for example 1_2); call get_module_schema for divi/row and divi/column and look at their examples to see how these are written.\n"
            . "- Every value is keyed by device, desktop | tablet | phone, and inside that by state, value | hover | sticky. Example: {\"desktop\": {\"value\": ...}, \"phone\": {\"value\": ...}}.\n"
            . "- References such as \$variable(...)\$ (global colors, fonts and other variables) are written exactly as they appear on existing pages. Never change or unwrap them.\n"
            . "- Model a module's attributes on the \"examples\" of get_module_schema, not on guesses. Unknown attribute keys give a warning, not an error, but they usually have no effect.\n"
            . "- update_module merges by default: only the keys you send change, and a null value removes a key. Use mode \"replace\" to swap all attributes.\n\n"];

        $sections[] = ['id' => 'core_6', 'title' => '6. Paths and hashes', 'order' => 600, 'text' => ""
            . "- A path addresses a module by zero-based indexes joined by dots: \"0\" is the first section, \"0.1\" its second child, \"0.1.0.2\" deeper. get_page returns the path and a hash for every module.\n"
            . "- A hash identifies the exact state of one module; the content_hash identifies the whole page. Edits REQUIRE the hash you read: expected_hash (the module) or expected_content_hash (the page) for update_module, delete_module and move_module; expected_content_hash for insert_module and replace_page. Without it the call is refused, so an outdated view of the page cannot overwrite newer content.\n"
            . "- If you get the error \"The page changed since you read it\", somebody (or an earlier call of yours) changed the page: call get_page again, read the new paths and hashes, and retry.\n"
            . "- Inserting, moving or deleting a module shifts the paths of the modules after it. After such a call use the path from the response, or call get_page again.\n\n"];

        $sections[] = ['id' => 'core_7', 'title' => '7. Conventions for new pages on this site', 'order' => 700, 'text' => "" . self::conventionsText() . "\n"];

        $sections[] = ['id' => 'core_8', 'title' => '8. Design attribute cookbook', 'order' => 800, 'text' => "" . Cookbook::text() . "\n"];

        $sections[] = ['id' => 'core_9', 'title' => '9. Global colors and fonts', 'order' => 900, 'text' => "" . self::globalsText() . "\n"];

        $sections[] = ['id' => 'core_11', 'title' => '11. SEO basics', 'order' => 1100, 'text' => ""
            . "- Exactly one H1 per page, then H2 and H3 in a logical order without skipping levels.\n"
            . "- Alt text on every image. Descriptive link and button text (not \"click here\").\n"];
        // Closes section 11 after any provider text (the SEO workflow) that continues it.
        $sections[] = ['id' => 'core_11_end', 'title' => '', 'order' => 1190, 'text' => "\n"];

        $sections[] = ['id' => 'core_12', 'title' => '12. Site profile', 'order' => 1200, 'text' => "" . self::profileText() . "\n"];

        $sections[] = ['id' => 'core_13', 'title' => '13. Installed plugins', 'order' => 1300, 'text' => "" . self::pluginsText() . "\n"];

        $sections = array_merge($sections, $providerCore);
        if ($topics !== []) {
            // The topic list shortens its summaries so that the module list keeps its share of the size budget.
            $room = self::GUIDE_MAX - self::MODULE_LIST_RESERVE - strlen(self::assemble($sections)) - 80;
            $sections[] = ['id' => 'core_topics', 'title' => 'Topics', 'order' => 1400, 'text' => GuideTopics::listText($topics, max(600, $room))];
        }
        $text = "# Authoring guide: Divi 5 pages through this server\n\n" . self::assemble($sections);

        $heading = "## 14. Divi modules on this site\n";
        if ($catalog->isEmpty()) {
            return $text . $heading . "WARNING: no Divi 5 modules were found on this site (none registered and none seen in existing pages). Module names and attributes cannot be checked; do not assume divi/* modules exist. Ask the site owner to check that Divi 5 is active.\n";
        }

        // The size budget covers the whole guide; only the module list gives way, never a section.
        $format = "Format: name - title (times used in the most recently edited Divi pages). Most used first, then alphabetical. Call get_module_schema for a module's description, attributes and examples.\n";
        $full = $text . $heading . $format . self::moduleList($catalog, max(self::MODULE_LIST_MIN, self::GUIDE_MAX - strlen($text . $heading)));
        if (strlen($full) <= self::GUIDE_MAX) {
            return $full;
        }
        return $text . $heading . $format . self::moduleList($catalog, 0, self::MODULE_LIST_SHORT)
            . "(All guide sections were kept; the module list was shortened to stay within the size limit.)\n";
    }

    /**
     * Guide sections in order (ties keep their given order), each as its heading line plus its text.
     * A section with an empty title continues the previous one.
     *
     * @param array<int, array{id: string, title: string, order: int, text: string}> $sections
     */
    public static function assemble(array $sections): string
    {
        $indexed = [];
        foreach (array_values($sections) as $i => $section) {
            $indexed[] = [$i, $section];
        }
        usort($indexed, static function (array $a, array $b): int {
            return ((int) $a[1]['order'] <=> (int) $b[1]['order']) ?: ($a[0] <=> $b[0]);
        });
        $text = '';
        foreach ($indexed as $pair) {
            $section = $pair[1];
            $text .= ($section['title'] !== '' ? '## ' . $section['title'] . "\n" : '') . $section['text'];
        }
        return $text;
    }

    public static function moduleSchema(array $args): array
    {
        $name = isset($args['name']) && is_string($args['name']) ? trim($args['name']) : '';
        if ($name === '') {
            throw new ToolException('"name" is required, for example "divi/text". Call get_authoring_guide for the list of modules on this site.');
        }

        $catalog = SiteCatalog::instance();
        if (!$catalog->knows($name)) {
            $closest = self::closest($name, $catalog->names());
            throw new ToolException(sprintf(
                'Unknown module "%s".%s Call get_authoring_guide for the list of modules on this site.',
                $name,
                count($closest) > 0 ? ' Closest names: ' . implode(', ', $closest) . '.' : ''
            ));
        }

        $settings = self::settingsFor($name);
        $out = ['name' => $name];
        if ($settings !== null && isset($settings['title']) && is_string($settings['title']) && $settings['title'] !== '') {
            $out['title'] = $settings['title'];
        }
        if ($settings !== null && isset($settings['description']) && is_string($settings['description']) && $settings['description'] !== '') {
            $out['description'] = $settings['description'];
        }

        if (ModuleNames::isThirdParty($name)) {
            // A module of another plugin: what its own definition says, and what its plugin explains about it.
            $out['third_party'] = ThirdPartyModules::schemaBlock($name);
            $notes = ThirdPartyModules::notesFor($name);
            if ($notes !== null) {
                $out['plugin_notes'] = $notes;
            }
        } elseif (strpos($name, ModuleNames::CORE) === 0) {
            $native = ThirdPartyModules::nativeAttributes();
            if (count($native) > 0) {
                $out['plugin_attributes'] = $native;
            }
        }

        $usage = $catalog->usage();
        $out['known'] = true;
        $out['usage_count'] = isset($usage[$name]) ? (int) $usage[$name] : 0;
        $out['attribute_keys'] = $catalog->attrKeys($name);
        $out['registered_attributes'] = self::registeredAttributes($name);
        $out['divi_settings'] = self::tryDivi(static function () use ($name) {
            $class = GuideTools::MODULE_CLASS;
            return $class::get_module_settings($name);
        });
        $out['divi_default_attrs'] = self::tryDivi(static function () use ($name) {
            $class = GuideTools::MODULE_CLASS;
            return $class::get_default_attrs($name);
        });
        $out['examples'] = array_slice($catalog->examples($name), 0, 3);
        $fields = self::fieldsFor($name);
        $out['fields'] = $fields['fields'];
        $out['element_types'] = $fields['element_types'];

        return $out;
    }

    /**
     * Content fields and design groups derived from the registered attributes. Never throws.
     *
     * @return array{fields: array, element_types: array}
     */
    public static function fieldsFor(string $name): array
    {
        try {
            $type = \WP_Block_Type_Registry::get_instance()->get_registered($name);
            if ($type === null) {
                return ['fields' => [], 'element_types' => new \stdClass()];
            }
            $types = FieldWalker::elementTypes($type->attributes);
            return ['fields' => FieldWalker::fields($type->attributes), 'element_types' => $types === [] ? new \stdClass() : $types];
        } catch (\Throwable $e) {
            return ['fields' => [], 'element_types' => new \stdClass()];
        }
    }

    /** True when the site's Divi global colours differ from Divi's factory defaults. Never throws. */
    private static function globalsCustom(): bool
    {
        try {
            $class = 'ET\\Builder\\Packages\\GlobalData\\GlobalData';
            if (!class_exists($class)) {
                return false;
            }
            $values = [];
            foreach ((array) $class::get_global_colors() as $color) {
                if (is_array($color) && isset($color['color']) && is_string($color['color'])) {
                    $values[] = $color['color'];
                }
            }
            return DesignRules::globalsAreCustom($values);
        } catch (\Throwable $e) {
            return false;
        }
    }

    private static function toolboxText(): string
    {
        return "Beyond the basics Divi 5 can do much more, and this server unlocks it safely:\n"
            . "- Native animations (module.decoration.animation), scroll effects (scroll), sticky (sticky), transforms (transform), transitions and hover states (transition, and the hover state of any value), filters (filters), box shadows (boxShadow), section dividers (module.advanced.dividers), position and z-index, overflow, interactions, gradients and images in backgrounds, flex and grid layout (module.decoration.layout), gutter, spacing and sizing.\n"
            . "- Page CSS with set_page_css (page-scoped, validated, with history and restore_page_css; rules: " . CssRules::summary() . ").\n"
            . "- Google Fonts by family name: any real Google Font can be set as a family in the design system (fonts.heading, fonts.body, fonts.accent) and in font attributes; Divi loads it by name. Use the weights and type_scale of the design system.\n"
            . "RULE: before you use any of these groups, look up its exact shape with get_attribute_reference (module and group; start without group for the list), and copy a real example from this site when one is returned. Never guess attribute paths. When get_attribute_reference has no example for a group, look the shape up with search_divi_source (for example query = the group name, file_glob '*module.json') and read_divi_source (json_pointer on a module.json) before trying values; these tools need an administrator and only read Divi's own code. An attribute that is silently ignored looks like nothing at all, so verify every effect (design rule 9).\n"
            . "RULE: prefer native attributes over page CSS. Page CSS is for what attributes cannot express: fluid type with clamp(), subtle textures, custom underline or link styles, aspect ratios, clip-paths, marquee-style accents. Never use page CSS for layout that attributes can do, and never write JavaScript (it is refused). Read the existing CSS with get_page_css before you write, and send the complete CSS: set_page_css replaces it. Target modules with a CSS class set on the module (look up module.decoration.attributes with get_attribute_reference). In page CSS, url() may only hold a site-relative path such as url(/wp-content/uploads/2026/11/a.webp), a URL on this site's own host (with or without www.), a small base64 PNG/JPEG/GIF/WebP/AVIF data URI or an #id reference such as url(#blur); never escapes, spaces or other hosts (import outside images with import_media first). \"<\" is not allowed anywhere, so write range media queries as (min-width: 600px) / (max-width: 599px). Fonts come from the design system, not from @import.\n";
    }

    /**
     * @param string[] $names
     * @return string[] at most three
     */
    public static function closestNames(string $name, array $names): array
    {
        return self::closest($name, $names);
    }

    private static function globalsText(): string
    {
        $text = "Prefer global colors and fonts over hard-coded values. Reference a color in any color attribute as \$variable({\"type\":\"color\",\"value\":{\"name\":\"gcid-...\",\"settings\":{}}})\$ (use an id below).\n";
        $class = 'ET\\Builder\\Packages\\GlobalData\\GlobalData';
        try {
            if (!class_exists($class)) {
                return $text . "(Divi's global data is not available on this site.)\n";
            }
            $lines = [];
            foreach ((array) $class::get_global_colors() as $id => $color) {
                if (is_array($color) && isset($color['color'])) {
                    $lines[] = '- color ' . $id . ' | ' . self::short(isset($color['label']) ? $color['label'] : '') . ' | ' . self::short($color['color']);
                }
            }
            foreach ((array) $class::get_global_variables() as $group => $items) {
                if (!is_array($items) || in_array($group, ['images', 'links', 'strings'], true)) {
                    continue;
                }
                foreach ($items as $id => $item) {
                    if (is_array($item) && isset($item['value'])) {
                        $lines[] = '- ' . $group . ' ' . (isset($item['id']) ? $item['id'] : $id) . ' | ' . self::short(isset($item['label']) ? $item['label'] : '') . ' | ' . self::short($item['value']);
                    }
                }
            }
            if (count($lines) === 0) {
                return $text . "(No global colors or fonts are defined.)\n";
            }
            $shown = array_slice($lines, 0, self::LIST_MAX);
            $text .= "Format: kind id | label | value\n" . implode("\n", $shown) . "\n";
            if (count($lines) > count($shown)) {
                $text .= '(' . (count($lines) - count($shown)) . " more not listed.)\n";
            }
            return $text;
        } catch (\Throwable $e) {
            return $text . "(The global colors and fonts could not be read.)\n";
        }
    }

    private static function designSystemText(): string
    {
        try {
            $stored = DesignSystem::values();
            if (count($stored) > 0) {
                return "Configured by the site owner (change it only with set_design_system, after asking):\n"
                    . json_encode($stored, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n"
                    . "Use these values for every colour, font, weight, type scale size, padding, radius and button. Fonts are Google Fonts: Divi loads them by family name, so the chosen families must be real Google Fonts. The tone describes how the copy should sound.\n";
            }
            $suggestion = DesignSystem::suggestion();
            return "NOT CONFIGURED. Below is only a SUGGESTION derived from the colours and fonts that " . $suggestion['based_on']['posts_scanned'] . " existing published pages use most, plus neutral spacing defaults. Confirm it (or an adjusted version) with the site owner and call set_design_system before you build; until then use it as working defaults:\n"
                . json_encode($suggestion['design_system'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        } catch (\Throwable $e) {
            return "(The design system could not be read. Call get_design_system.)\n";
        }
    }

    private static function profileText(): string
    {
        try {
            $p = SiteProfile::resolved();
        } catch (\Throwable $e) {
            return "(The site profile could not be read.)\n";
        }
        $text = 'Brand: ' . $p['brand'] . (count($p['defaults_used']) > 0 ? ' (site name; set with set_site_profile)' : '') . "\n"
            . 'Primary keyword: ' . ($p['primary_keyword'] !== '' ? $p['primary_keyword'] : '(not set)') . "\n"
            . 'Location: ' . ($p['location'] !== '' ? $p['location'] : '(not set)') . "\n";
        return $text . "Use the primary keyword in the page's H1 or first paragraph and in at least one image alt where it fits naturally; never force it in.\n";
    }

    private static function pluginsText(): string
    {
        $plugins = SiteTools::activePlugins();
        if (count($plugins) === 0) {
            return "(The list of active plugins is not available.)\n";
        }
        $names = [];
        foreach (array_slice($plugins, 0, self::LIST_MAX + 5) as $plugin) {
            $names[] = $plugin['name'] . ' ' . $plugin['version'];
        }
        $text = 'You work alongside: ' . implode(', ', $names) . ".\n";
        if (count($plugins) > count($names)) {
            $text .= '(' . (count($plugins) - count($names)) . " more not listed.)\n";
        }
        return $text;
    }

    /** @param mixed $value */
    private static function short($value): string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';
        return strlen($value) > 60 ? substr($value, 0, 60) . '...' : $value;
    }

    /** @return array{title?: string, description?: string}|null title and description of a module as Divi reports them */
    public static function settingsFor(string $name): ?array
    {
        try {
            $class = self::MODULE_CLASS;
            if (!class_exists($class)) {
                return null;
            }
            $settings = $class::get_module_settings($name);
            if (is_object($settings)) {
                $settings = get_object_vars($settings);
            }
            if (!is_array($settings)) {
                return null;
            }
            $out = [];
            foreach (['title', 'description'] as $key) {
                if (isset($settings[$key]) && is_string($settings[$key])) {
                    $out[$key] = trim(wp_strip_all_tags($settings[$key]));
                }
            }
            return $out;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function conventionsText(): string
    {
        try {
            $conv = Conventions::forNewPost('page');
        } catch (\Throwable $e) {
            return "Could not determine the conventions (" . $e->getMessage() . "). create_page falls back to wrapping the layout in divi/placeholder and setting _et_pb_use_builder=on and _et_pb_use_divi_5=on.\n";
        }
        $keys = array_map('strval', array_keys($conv['meta']));
        return '- create_page stores new pages ' . ($conv['wrap'] ? 'wrapped in a divi/placeholder block (the server does this for you; do not add it to your layout)' : 'without a divi/placeholder wrapper') . ".\n"
            . '- Post meta set on new pages: ' . implode(', ', $keys) . ".\n"
            . '- Learned from: ' . $conv['source'] . ". Pass reference_post_id to create_page to copy the conventions of a specific page instead.\n"
            . "- New pages are drafts by default; publishing needs the publish capability of the user.\n";
    }

    private static function moduleList(SiteCatalog $catalog, int $budget, int $must = self::MODULE_LIST_MUST): string
    {
        $usage = $catalog->usage();
        $names = array_values(array_filter($catalog->names(), static function (string $n): bool {
            return $n !== SiteCatalog::WRAPPER;
        }));
        usort($names, static function (string $a, string $b) use ($usage): int {
            $ua = isset($usage[$a]) ? $usage[$a] : 0;
            $ub = isset($usage[$b]) ? $usage[$b] : 0;
            return $ub <=> $ua ?: strcmp($a, $b);
        });

        // Asking Divi for every module's title and description is slow: keep the answers for an hour, per Divi version.
        $cacheKey = self::MODINFO_PREFIX . md5((string) ContentTools::diviVersion());
        $cached = get_transient($cacheKey);
        $info = is_array($cached) ? $cached : [];
        $added = false;

        $text = '';
        $shown = 0;
        foreach ($names as $name) {
            $line = '- ' . $name;
            if (!array_key_exists($name, $info)) {
                $info[$name] = self::settingsFor($name);
                $added = true;
            }
            $settings = $info[$name];
            if ($settings !== null && !empty($settings['title'])) {
                $line .= ' - ' . $settings['title'];
            }
            $line .= ' (' . (isset($usage[$name]) ? (int) $usage[$name] : 0) . 'x)' . "\n";
            // The most used modules (40, or fewer when the guide is over its size limit) are always listed (name and title); the rest only while the budget lasts.
            if ($shown >= $must && strlen($text) + strlen($line) > $budget) {
                break;
            }
            $text .= $line;
            $shown++;
        }
        if ($added) {
            set_transient($cacheKey, $info, self::MODINFO_TTL);
        }
        if ($shown < count($names)) {
            $text .= '(' . (count($names) - $shown) . " more modules not listed; use get_module_schema with a module name to inspect it."
                . (ThirdPartyModules::fingerprint() !== '' ? ' The modules of other plugins are all in the topic third_party_modules.' : '') . ")\n";
        }
        return $text;
    }

    /** @return mixed */
    private static function registeredAttributes(string $name)
    {
        try {
            $type = \WP_Block_Type_Registry::get_instance()->get_registered($name);
            if ($type === null) {
                return ['unavailable' => 'This module is not a registered block on this site; it was only seen in existing pages.'];
            }
            return self::clip($type->attributes);
        } catch (\Throwable $e) {
            return ['unavailable' => get_class($e) . ': ' . $e->getMessage()];
        }
    }

    /** @return mixed */
    private static function tryDivi(callable $call)
    {
        try {
            if (!class_exists(self::MODULE_CLASS)) {
                return ['unavailable' => 'Divi\'s ModuleRegistration class is not available on this site.'];
            }
            return self::clip($call());
        } catch (\Throwable $e) {
            return ['unavailable' => get_class($e) . ': ' . $e->getMessage()];
        }
    }

    /**
     * @param mixed $value
     * @return mixed the value, or its JSON cut to SCHEMA_MAX_JSON characters when larger
     */
    private static function clip($value)
    {
        $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($json)) {
            return ['unavailable' => 'The value cannot be encoded as JSON.'];
        }
        if (strlen($json) <= self::SCHEMA_MAX_JSON) {
            return $value === [] ? new \stdClass() : $value;
        }
        return ['truncated_json' => substr($json, 0, self::SCHEMA_MAX_JSON), 'full_length' => strlen($json)];
    }

    /**
     * @param string[] $names
     * @return string[] at most three
     */
    private static function closest(string $name, array $names): array
    {
        $distance = [];
        foreach ($names as $candidate) {
            $distance[$candidate] = levenshtein(substr($name, 0, 255), substr($candidate, 0, 255));
        }
        uksort($distance, static function (string $a, string $b) use ($distance): int {
            return $distance[$a] <=> $distance[$b] ?: strcmp($a, $b);
        });
        return array_slice(array_map('strval', array_keys($distance)), 0, 3);
    }

    /** Logo url, phone, e-mail, address and opening hours for the header and footer examples (only stored values). */
    private static function chromeProfile(): array
    {
        $out = ['logo_url' => '', 'phone' => '', 'email' => '', 'address' => '', 'hours' => ''];
        try {
            $logoId = (int) get_theme_mod('custom_logo', 0);
            $url = $logoId > 0 ? wp_get_attachment_image_url($logoId, 'full') : '';
            if (!is_string($url) || $url === '') {
                $divi = get_option('et_divi', []);
                $url = is_array($divi) && isset($divi['divi_logo']) && is_string($divi['divi_logo']) ? $divi['divi_logo'] : '';
            }
            $out['logo_url'] = (string) $url;
            $b = \Divi5Mcp\Wp\LocalBusinessStore::get();
            $out['phone'] = isset($b['phone']) && is_string($b['phone']) ? $b['phone'] : '';
            $out['email'] = isset($b['email']) && is_string($b['email']) ? $b['email'] : '';
            $street = trim((string) ($b['street'] ?? ''));
            $city = trim(trim((string) ($b['postal_code'] ?? '')) . ' ' . trim((string) ($b['city'] ?? '')));
            $out['address'] = trim($street . ($street !== '' && $city !== '' ? "\n" : '') . $city);
            $hours = [];
            foreach ((array) ($b['opening_hours'] ?? []) as $row) {
                if (is_array($row) && isset($row['opens'], $row['closes'])) {
                    $hours[] = implode(', ', array_map('strval', (array) ($row['days'] ?? []))) . ' ' . $row['opens'] . '-' . $row['closes'];
                }
            }
            $out['hours'] = implode("\n", $hours);
        } catch (\Throwable $e) {
            // examples are built without the missing values
        }
        return $out;
    }
}
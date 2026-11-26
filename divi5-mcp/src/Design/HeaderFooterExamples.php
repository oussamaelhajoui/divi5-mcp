<?php
namespace Divi5Mcp\Design;

/**
 * Header and footer layouts for the Theme Builder (save_template header/footer "layout"), in the house style: a
 * generous bar, a container of 1280px with an 80px side inset, the logo (or the site title) left, the primary menu
 * as a divi/menu module, one call to action right. Only attribute shapes from the ground truth are written (section,
 * row, column, text, image, button, divider as in Examples; module.decoration.sticky from Divi's StickyUtils; the
 * divi/menu node from this site's own module metadata through ModuleStarter). Everything else is described in the notes
 * instead of guessed. Pure.
 */
final class HeaderFooterExamples
{
    const KINDS = ['header_solid', 'header_transparent', 'header_split', 'footer_columns'];

    const CONTAINER = '1280px';
    const INSET = ['desktop' => '80px', 'tablet' => '40px', 'phone' => '20px'];
    /** Vertical padding of the bar; with a 48px logo/button line this gives about 96px on desktop and 68px on phone. */
    const BAR_PADDING = ['desktop' => '24px', 'tablet' => '20px', 'phone' => '10px'];

    /** Divi's sticky default (Packages/Module/Options/Sticky/StickyUtils.php) with position "top". */
    const STICKY = ['position' => 'top', 'offset' => ['top' => '0px', 'bottom' => '0px', 'surrounding' => 'on'], 'limit' => ['top' => 'none', 'bottom' => 'none'], 'transition' => 'on'];

    const MENU_NOTE = 'The divi/menu node carries only this site\'s own default attributes. The attribute shapes for the menu choice, dropdown and mobile hamburger, menu colours, font, letter-spacing and the active-link colour are not in the verified ground truth, so they are left out: set them in the Visual Builder (Menu: choose the primary menu; Design > Menu Text: 12-13px, uppercase, letter-spacing 0.08-0.12em; active link in the accent colour) or look the paths up with get_attribute_reference divi/menu and add them.';

    /**
     * @param array<string, string> $options menu_id, cta_label, cta_url, sticky ("1"/"0")
     * @param callable|null $moduleMeta
     * @return array{layout: array, explanation: string, notes: string[]}
     */
    public static function build(string $kind, ExampleValues $v, array $options, ?callable $moduleMeta): array
    {
        switch ($kind) {
            case 'header_transparent':
                return self::header($v, $options, $moduleMeta, 'transparent');
            case 'header_split':
                return self::split($v, $options, $moduleMeta);
            case 'footer_columns':
                return self::footer($v, $moduleMeta);
            default:
                return self::header($v, $options, $moduleMeta, 'solid');
        }
    }

    /**
     * The divi/menu node from this site's metadata; with menu_id when the metadata shows where the menu id lives.
     *
     * @return array{node: array, notes: string[]}
     */
    private static function menu(ExampleValues $v, ?callable $moduleMeta, string $kind, string $menuId, bool $required): ?array
    {
        $bundle = $moduleMeta === null ? null : $moduleMeta('divi/menu');
        if (!is_array($bundle)) {
            if ($required) {
                throw new \InvalidArgumentException(sprintf('Kind "%s" needs the module divi/menu, which is not registered on this site. Build the header in the Divi Theme Builder, or check that Divi 5 is active.', $kind));
            }
            return null;
        }
        $starter = ModuleStarter::build('divi/menu', $bundle, []);
        $node = json_decode((string) json_encode($starter['node']), true);
        $notes = [self::MENU_NOTE];
        if ($menuId !== '') {
            $path = self::findKey(isset($bundle['default_attrs']) && is_array($bundle['default_attrs']) ? $bundle['default_attrs'] : [], '/^menu_?id$/i');
            if ($path !== null) {
                self::setPath($node['attrs'], $path, $menuId);
                $notes[] = sprintf('menu_id %s was written to %s, the place this site\'s divi/menu metadata uses for it.', $menuId, implode('.', $path));
            } else {
                $notes[] = sprintf('menu_id %s could not be written: this site\'s divi/menu metadata does not show where the menu id is stored. Choose the menu in the Visual Builder.', $menuId);
            }
        }
        foreach ($starter['warnings'] as $warning) {
            $v->warnings[] = $warning;
        }
        if (!is_array($node['attrs']) || $node['attrs'] === []) {
            $node['attrs'] = new \stdClass();
        }
        return ['node' => $node, 'notes' => $notes];
    }

    /** @return string[]|null the path of the first key matching $pattern (depth first) */
    private static function findKey(array $tree, string $pattern, array $prefix = []): ?array
    {
        foreach ($tree as $key => $value) {
            $path = array_merge($prefix, [(string) $key]);
            if (is_string($key) && preg_match($pattern, $key) === 1) {
                return $path;
            }
            if (is_array($value)) {
                $found = self::findKey($value, $pattern, $path);
                if ($found !== null) {
                    return $found;
                }
            }
        }
        return null;
    }

    /** @param mixed $tree */
    private static function setPath(&$tree, array $path, string $value): void
    {
        if (!is_array($tree)) {
            $tree = [];
        }
        $key = array_shift($path);
        if ($path === []) {
            $tree[$key] = $value;
            return;
        }
        if (!isset($tree[$key]) || !is_array($tree[$key])) {
            $tree[$key] = [];
        }
        self::setPath($tree[$key], $path, $value);
    }

    /** The logo image when its url is known, else the site title as text in the heading font. */
    private static function logo(ExampleValues $v, string $textColor): array
    {
        $url = trim((string) ($v->profile['logo_url'] ?? ''));
        $brand = trim((string) ($v->profile['brand'] ?? ''));
        if ($url !== '') {
            return ['module' => 'divi/image', 'attrs' => ['image' => [
                'innerContent' => ['desktop' => ['value' => ['src' => $url, 'alt' => $brand !== '' ? $brand : 'REPLACE: name of the business', 'linkUrl' => '/']]],
                'decoration' => ['sizing' => ['desktop' => ['value' => ['maxWidth' => '180px']], 'phone' => ['value' => ['maxWidth' => '140px']]]],
            ]]];
        }
        $name = $brand !== '' ? htmlspecialchars($brand, ENT_QUOTES, 'UTF-8') : 'REPLACE: name of the business';
        return ExampleParts::text($v, '<p><a href="/">' . $name . '</a></p>', [
            'scheme' => null, 'heading' => $textColor, 'body' => $textColor, 'level' => null,
            'body_family' => $v->get('fonts.heading'), 'body_weight' => $v->get('fonts.heading_weight'), 'body_scale' => 'h3', 'line_height' => '1.2em',
        ]);
    }

    /** @return array{label: string, url: string, from: string} */
    private static function cta(ExampleValues $v, array $options): array
    {
        $phone = trim((string) ($v->profile['phone'] ?? ''));
        $label = trim((string) ($options['cta_label'] ?? ''));
        $url = trim((string) ($options['cta_url'] ?? ''));
        $from = 'options';
        if ($label === '') {
            $label = $phone !== '' ? $phone : 'REPLACE: call to action';
            $from = $phone !== '' ? 'the phone number of the business profile' : 'nothing (placeholder)';
        }
        if ($url === '') {
            $url = $phone !== '' ? 'tel:' . preg_replace('/[^0-9+]/', '', $phone) : '/contact/';
        }
        return ['label' => $label, 'url' => $url, 'from' => $from];
    }

    /** The 1280px container with the 80px side inset, centred children. */
    private static function barRow(string $structure, ?string $flex, array $columns, string $maxWidth = self::CONTAINER, bool $inset = true): array
    {
        $advanced = ['columnStructure' => ['desktop' => ['value' => $structure]]];
        if ($flex !== null) {
            $advanced['flexColumnStructure'] = ['desktop' => ['value' => $flex]];
        }
        $spacing = [];
        foreach (ExampleParts::DEVICES as $device) {
            $side = $inset ? self::INSET[$device] : '0px';
            $spacing[$device] = ['value' => ['padding' => ['top' => '0px', 'bottom' => '0px', 'left' => $side, 'right' => $side]]];
        }
        return ['module' => 'divi/row', 'attrs' => ['module' => [
            'advanced' => $advanced,
            'decoration' => [
                'sizing' => ['desktop' => ['value' => ['maxWidth' => $maxWidth]]],
                'spacing' => $spacing,
                'layout' => [
                    'desktop' => ['value' => ['display' => 'flex', 'flexWrap' => 'nowrap', 'alignItems' => 'center', 'columnGap' => '32px']],
                    'phone' => ['value' => ['display' => 'flex', 'flexWrap' => 'wrap', 'rowGap' => '12px']],
                ],
            ],
        ]], 'children' => $columns];
    }

    /** The bar section: background, bar padding, optional sticky. */
    private static function bar(ExampleValues $v, ?array $background, array $rows, bool $sticky): array
    {
        $spacing = [];
        foreach (ExampleParts::DEVICES as $device) {
            $spacing[$device] = ['value' => ['padding' => ['top' => self::BAR_PADDING[$device], 'bottom' => self::BAR_PADDING[$device]]]];
        }
        $extra = ['spacing' => $spacing];
        if ($sticky) {
            $extra['sticky'] = ['desktop' => ['value' => self::STICKY]];
        }
        return ExampleParts::section($v, $background, $rows, $extra);
    }

    private static function sticky(array $options): bool
    {
        return isset($options['sticky']) && ($options['sticky'] === true || $options['sticky'] === '1');
    }

    /** @return array{layout: array, explanation: string, notes: string[]} */
    private static function header(ExampleValues $v, array $options, ?callable $moduleMeta, string $style): array
    {
        $transparent = $style === 'transparent';
        $kind = $transparent ? 'header_transparent' : 'header_solid';
        $barBg = $transparent ? $v->get('colors.dark') : '#ffffff'; // what the text must read on
        $c = ExampleParts::colorsOn($v, $barBg);
        $menu = self::menu($v, $moduleMeta, $kind, trim((string) ($options['menu_id'] ?? '')), true);
        $cta = self::cta($v, $options);
        $sticky = self::sticky($options);

        $columns = [
            ExampleParts::column('1_4', ['desktop' => '6_24', 'tablet' => '8_24', 'phone' => '16_24'], [self::logo($v, $c['heading'])]),
            ExampleParts::column('1_2', ['desktop' => '12_24', 'tablet' => '8_24', 'phone' => '8_24'], [$menu['node']]),
            ExampleParts::column('1_4', ['desktop' => '6_24', 'tablet' => '8_24', 'phone' => '24_24'], [ExampleParts::button($v, $cta['label'], $cta['url'], $v->get('colors.accent'), false, $transparent ? null : '#ffffff')]),
        ];
        $section = self::bar($v, $transparent ? null : ['color' => '#ffffff'], [self::barRow('1_4,1_2,1_4', null, $columns)], $sticky);
        $notes = array_merge($menu['notes'], [
            'Column widths come from each column\'s flexType (6/12/6 of 24 on desktop; logo and hamburger side by side and the button on its own line on phone); a flexColumnStructure name for 1_4,1_2,1_4 was not seen on a live site, so it is left out. Check the preview on all three devices.',
            'Call to action from ' . $cta['from'] . ($cta['from'] === 'options' ? '' : ': pass cta_label and cta_url to set it') . '. An optional round utility button (search or account) can be added as a second divi/button in the last column.',
        ]);
        if ($transparent) {
            $notes[] = 'Transparent header: the section has no background and the texts are light, for use over a photo hero. To lay it over the page content the header section needs Position "absolute" (top 0, full width) and a Z-index above the hero in the Visual Builder (Advanced > Position); those attribute shapes are not in the verified ground truth, so they are not written. The hero of every page that uses this header must start at the top of the page and carry its own top padding of at least the bar height (about 96px desktop, 68px phone) so its text is not covered, and it must be dark enough (overlay) for the light menu text.';
            $notes[] = 'The menu text must be set to a light colour in the Visual Builder (see the menu note).';
        }
        if ($sticky) {
            $notes[] = 'sticky: module.decoration.sticky with position "top" (Divi\'s default offsets). A sticky transparent header needs a background once it sticks; set that in the Visual Builder (Sticky state).';
        }
        return [
            'layout' => [$section],
            'explanation' => ($transparent ? 'A transparent header for use over a photo hero' : 'A light header bar') . ': logo or site title left, the primary menu as a divi/menu module in the middle, one call to action right, inside a 1280px container with an 80px side inset (40px tablet, 20px phone) and about 96px bar height (24px padding; 10px on phone). Save it as the header layout of a Theme Builder template with save_template.',
            'notes' => $notes,
        ];
    }

    /** @return array{layout: array, explanation: string, notes: string[]} */
    private static function split(ExampleValues $v, array $options, ?callable $moduleMeta): array
    {
        $brandBg = $v->get('colors.primary');
        $onBrand = ExampleParts::colorsOn($v, $brandBg);
        $menu = self::menu($v, $moduleMeta, 'header_split', trim((string) ($options['menu_id'] ?? '')), true);
        $cta = self::cta($v, $options);
        $panel = ['background' => ['desktop' => ['value' => ['color' => $brandBg]]], 'spacing' => [
            'desktop' => ['value' => ['padding' => ['top' => '24px', 'bottom' => '24px', 'left' => '80px', 'right' => '40px']]],
            'phone' => ['value' => ['padding' => ['top' => '12px', 'bottom' => '12px', 'left' => '20px', 'right' => '20px']]],
        ]];
        $right = ['layout' => ['desktop' => ['value' => ['display' => 'flex', 'flexDirection' => 'row', 'alignItems' => 'center', 'justifyContent' => 'space-between', 'columnGap' => '32px']]], 'spacing' => [
            'desktop' => ['value' => ['padding' => ['top' => '24px', 'bottom' => '24px', 'left' => '40px', 'right' => '80px']]],
            'phone' => ['value' => ['padding' => ['top' => '10px', 'bottom' => '10px', 'left' => '20px', 'right' => '20px']]],
        ]];
        $columns = [
            ExampleParts::column('1_3', ['desktop' => '8_24', 'phone' => '24_24'], [self::logo($v, $onBrand['heading'])], $panel),
            ExampleParts::column('2_3', ['desktop' => '16_24', 'phone' => '24_24'], [$menu['node'], ExampleParts::button($v, $cta['label'], $cta['url'], $v->get('colors.accent'), false, '#ffffff')], $right),
        ];
        $row = self::barRow('1_3,2_3', null, $columns, '100%', false);
        $row['attrs']['module']['decoration']['layout']['desktop']['value']['columnGap'] = '0px';
        $section = self::bar($v, ['color' => '#ffffff'], [$row], self::sticky($options));
        // The bar padding sits on the two columns here, so the section itself has none.
        foreach (ExampleParts::DEVICES as $device) {
            $section['attrs']['module']['decoration']['spacing'][$device] = ['value' => ['padding' => ['top' => '0px', 'bottom' => '0px']]];
        }
        return [
            'layout' => [$section],
            'explanation' => 'A split header: the left third is a solid brand-colour panel with the logo (or site title), the right two thirds carry the menu and the call to action on white. The row spans the full width (no container), so the panel reaches the left edge; the inner padding keeps the 80px inset on the outer sides.',
            'notes' => array_merge($menu['notes'], [
                'Matching page hero: build it with the same split, a row of columns 1_3 (8_24) and 2_3 (16_24) without a container, the left column in the same brand colour (for the H1) and the photo in the right column, so the panel runs on from the header into the hero.',
                'On phone both columns take the full width: the brand panel becomes a strip with the logo above the menu bar with the hamburger and the button; check it in the preview and shorten the button label if needed.',
                'A flexColumnStructure name for 1_3,2_3 was not seen on a live site and is left out; the widths come from the columns\' flexType.',
            ]),
        ];
    }

    /** Contact lines from the business profile, only for values that are present. */
    private static function contactHtml(ExampleValues $v): string
    {
        $p = $v->profile;
        $lines = [];
        foreach (['address' => 'Address', 'phone' => 'Phone', 'email' => 'Email', 'hours' => 'Opening hours'] as $key => $label) {
            $value = trim((string) ($p[$key] ?? ''));
            if ($value === '') {
                continue;
            }
            $html = nl2br(htmlspecialchars($value, ENT_QUOTES, 'UTF-8'), false);
            if ($key === 'phone') {
                $html = '<a href="tel:' . preg_replace('/[^0-9+]/', '', $value) . '">' . $html . '</a>';
            } elseif ($key === 'email') {
                $html = '<a href="mailto:' . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . '">' . $html . '</a>';
            }
            $lines[] = '<p><strong>' . $label . '</strong><br>' . $html . '</p>';
        }
        return $lines === [] ? '<p>REPLACE: contact details (none are stored: set them with set_local_business, never invent them)</p>' : implode('', $lines);
    }

    /** @return array{layout: array, explanation: string, notes: string[]} */
    private static function footer(ExampleValues $v, ?callable $moduleMeta): array
    {
        $bg = $v->get('colors.dark');
        $c = ExampleParts::colorsOn($v, $bg);
        $muted = ExampleParts::readableWith($v, $bg, $v->opt('colors.muted'));
        $brand = trim((string) ($v->profile['brand'] ?? ''));
        $name = $brand !== '' ? htmlspecialchars($brand, ENT_QUOTES, 'UTF-8') : 'REPLACE: name of the business';
        $text = function (string $html, ?string $level = null, string $body = '') use ($v, $c) {
            return ExampleParts::text($v, $html, ['scheme' => $c['scheme'], 'heading' => $c['heading'], 'body' => $body !== '' ? $body : $c['body'], 'level' => $level]);
        };
        $menu = self::menu($v, $moduleMeta, 'footer_columns', '', false);
        $notes = [];
        $menuColumn = [$text('<h3>REPLACE: heading such as Menu</h3>', 'h3')];
        if ($menu !== null) {
            $menuColumn[] = $menu['node'];
            $notes = array_merge($notes, $menu['notes'], ['For the footer choose a footer menu (Appearance > Menus) in the menu module, and set its layout to vertical in the Visual Builder.']);
        } else {
            $menuColumn[] = $text('<p>REPLACE: links to the main pages, one per line</p>');
            $notes[] = 'divi/menu is not registered on this site, so the footer links are a text placeholder.';
        }
        $flex = ['desktop' => '8_24', 'tablet' => '24_24'];
        $columns = [
            ExampleParts::column('1_3', $flex, [
                self::logo($v, $c['heading']),
                $text('<p>REPLACE: one or two sentences about the business</p>'),
            ]),
            ExampleParts::column('1_3', $flex, $menuColumn),
            ExampleParts::column('1_3', $flex, [$text('<h3>REPLACE: heading such as Contact</h3>', 'h3'), $text(self::contactHtml($v))]),
        ];
        $main = ExampleParts::row($v, '1_3,1_3,1_3', 'equal-columns_3', $columns, ExampleParts::wrapLayout('48px'));
        $main['attrs']['module']['decoration']['sizing']['desktop']['value']['maxWidth'] = self::CONTAINER;
        $hairline = ['module' => 'divi/divider', 'attrs' => [
            'module' => ['decoration' => ['sizing' => ['desktop' => ['value' => ['height' => '1px', 'maxWidth' => '100%']]]]],
            'divider' => ['advanced' => ['line' => ['desktop' => ['value' => ['color' => $muted, 'weight' => '1px']]]]],
        ]];
        $legal = ExampleParts::row($v, '4_4', 'equal-columns_1', [ExampleParts::column('4_4', ['desktop' => '24_24'], [
            $hairline,
            $text('<p>&copy; ' . $name . ' &middot; REPLACE: links to the privacy statement and terms</p>', null, $muted),
        ])]);
        $legal['attrs']['module']['decoration']['sizing']['desktop']['value']['maxWidth'] = self::CONTAINER;
        $section = ExampleParts::section($v, ['color' => $bg], [$main, $legal]);
        $notes[] = 'Contact details come from the business profile (set_local_business): only the ones that are stored are shown; nothing is invented. Translate the labels to the language of the site.';
        return [
            'layout' => [$section],
            'explanation' => 'A footer on the dark colour: brand and a short text, a footer menu and the contact details in three columns (stacked on tablet), then a hairline and a legal row with the copyright and links. Save it as the footer layout of a Theme Builder template with save_template.',
            'notes' => $notes,
        ];
    }
}

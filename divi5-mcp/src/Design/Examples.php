<?php
namespace Divi5Mcp\Design;

use Divi5Mcp\Layout\Validator;
use Divi5Mcp\Layout\Values;

/**
 * Complete layout-spec snippets built from the design system. Only structures seen on a live Divi 5 site are
 * used: section (background on the section) > row (content width) > column > text / image / button / divider,
 * with row and column attributes as Divi writes them. Every text module gets the heading and body fonts and the
 * type scale (desktop, tablet, phone) of the design system.
 * Pure: it only builds arrays.
 */
final class Examples
{
    /** Kinds built from text, image and button modules only. */
    const BASIC_KINDS = ['hero', 'two_column_cards', 'cta_band', 'split_image_text', 'feature_grid', 'testimonial_band', 'contact_band'];

    /** Kinds built on a purpose-built Divi module (through ModuleStarter); they need the module metadata of the site. */
    const MODULE_KINDS = ['faq_accordion', 'process_steps', 'gallery_band', 'before_after', 'contact_form'];

    const KINDS = ['hero', 'two_column_cards', 'cta_band', 'split_image_text', 'feature_grid', 'testimonial_band', 'contact_band', 'faq_accordion', 'process_steps', 'gallery_band', 'before_after', 'contact_form', 'header_solid', 'header_transparent', 'header_split', 'footer_columns'];

    /** Number of item modules per kind when "items" is not given. */
    const ITEMS_DEFAULT = ['faq_accordion' => 5, 'process_steps' => 4];

    /** Options per kind: option => allowed values (null = any). "profile" is filled in by the caller, not the client. */
    const OPTIONS = [
        'hero' => ['text_side' => ['left', 'center'], 'overlay' => ['strong', 'medium']],
        'split_image_text' => ['reverse' => [true, false]],
        'feature_grid' => ['count' => [2, 3, 4]],
        'contact_band' => ['profile' => null],
        'faq_accordion' => ['items' => null],
        'process_steps' => ['items' => null],
        'header_solid' => ['menu_id' => null, 'cta_label' => null, 'cta_url' => null, 'sticky' => [true, false], 'profile' => null],
        'header_transparent' => ['menu_id' => null, 'cta_label' => null, 'cta_url' => null, 'sticky' => [true, false], 'profile' => null],
        'header_split' => ['menu_id' => null, 'cta_label' => null, 'cta_url' => null, 'sticky' => [true, false], 'profile' => null],
        'footer_columns' => ['profile' => null],
    ];

    /** Overlay opacity on the text side and on the far side of the photo; both stay at or above 0.72 and 0.55. */
    const OVERLAY = ['strong' => [0.85, 0.65], 'medium' => [0.72, 0.55]];

    /** Kept for callers that read the stand-ins. */
    const FALLBACK = ExampleValues::FALLBACK;

    /**
     * @param array<string, mixed> $ds a stored design system (may be empty)
     * @param array<string, mixed> $options text_side (hero), overlay (hero), reverse (split_image_text), count (feature_grid),
     *        items (faq_accordion, process_steps: 1-12), profile (contact_band: ['brand' => ..., 'location' => ...])
     * @param callable|null $moduleMeta function (string $module): ?array returning {settings, attributes, default_attrs} of a
     *        registered module, or null; needed by the kinds in MODULE_KINDS
     * @return array{kind: string, layout: array, explanation: string, used_defaults: string[], warnings: string[], options: array|\stdClass}
     * @throws \InvalidArgumentException for an unknown kind, an unknown option or an option value that is not valid
     */
    public static function build(string $kind, array $ds, array $options = [], ?callable $moduleMeta = null): array
    {
        if (!in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException(sprintf('Unknown kind "%s". Valid kinds: %s.', $kind, implode(', ', self::KINDS)));
        }
        $effective = self::options($kind, $options, $ignored);
        $profile = isset($effective['profile']) && is_array($effective['profile']) ? $effective['profile'] : [];
        $v = new ExampleValues($ds, array_map('strval', $profile));
        foreach ($ignored as $name) {
            $v->warnings[] = sprintf('The option "%s" does not apply to kind "%s" and was ignored.', $name, $kind);
        }

        switch ($kind) {
            case 'hero':
                $built = self::hero($v, $effective['text_side'], $effective['overlay']);
                break;
            case 'two_column_cards':
                $built = self::twoColumnCards($v);
                break;
            case 'cta_band':
                $built = self::ctaBand($v);
                break;
            case 'split_image_text':
                $built = self::splitImageText($v, $effective['reverse']);
                break;
            case 'feature_grid':
                $built = self::featureGrid($v, $effective['count']);
                break;
            case 'testimonial_band':
                $built = self::testimonialBand($v);
                break;
            case 'faq_accordion':
                $built = self::faqAccordion($v, $effective['items'], $moduleMeta);
                break;
            case 'process_steps':
                $built = self::processSteps($v, $effective['items'], $moduleMeta);
                break;
            case 'gallery_band':
                $built = self::galleryBand($v, $moduleMeta);
                break;
            case 'before_after':
                $built = self::beforeAfter($v, $moduleMeta);
                break;
            case 'contact_form':
                $built = self::contactForm($v, $moduleMeta);
                break;
            case 'header_solid':
            case 'header_transparent':
            case 'header_split':
            case 'footer_columns':
                $built = HeaderFooterExamples::build($kind, $v, $effective, $moduleMeta);
                break;
            default:
                $built = self::contactBand($v);
        }
        $shown = $effective;
        unset($shown['profile']);
        $out = [
            'kind' => $kind,
            'layout' => $built['layout'],
            'explanation' => $built['explanation'],
            'used_defaults' => array_keys($v->defaults),
            'warnings' => $v->warnings,
            'options' => count($shown) > 0 ? $shown : new \stdClass(),
        ];
        if (isset($built['notes'])) {
            $out['notes'] = $built['notes'];
        }
        // Colours and font families point at the Divi variables the design system was synced to (when switched on).
        if (VariableRefs::enabled($ds) || !empty($ds[VariableRefs::DROPPED_KEY])) {
            $refs = VariableRefs::apply($out['layout'], $ds);
            $out['layout'] = $refs['tree'];
            $out['divi_variables'] = ['used' => $refs['replaced'] > 0, 'references' => $refs['replaced'], 'note' => VariableRefs::note($ds)];
        }
        return $out;
    }

    /**
     * Validates the options and fills in the defaults.
     *
     * @param array<string, mixed> $options
     * @param string[] $ignored option names that are valid somewhere but do not apply to $kind
     * @return array<string, mixed>
     */
    private static function options(string $kind, array $options, ?array &$ignored = null): array
    {
        $ignored = [];
        $known = [];
        foreach (self::OPTIONS as $perKind) {
            $known = array_merge($known, array_keys($perKind));
        }
        $mine = isset(self::OPTIONS[$kind]) ? self::OPTIONS[$kind] : [];
        $effective = [];
        foreach ($options as $name => $value) {
            $name = (string) $name;
            if ($value === null) {
                continue;
            }
            if (!in_array($name, $known, true)) {
                throw new \InvalidArgumentException(sprintf('Unknown option "%s". Valid options: %s.', $name, implode(', ', array_diff($known, ['profile']))));
            }
            if (!array_key_exists($name, $mine)) {
                if ($name !== 'profile') {
                    $ignored[] = $name;
                }
                continue;
            }
            if ($name === 'profile') {
                $effective[$name] = is_array($value) ? $value : [];
                continue;
            }
            $allowed = $mine[$name];
            if (in_array($name, ['menu_id', 'cta_label', 'cta_url'], true)) {
                if (!is_string($value) && !is_int($value)) {
                    throw new \InvalidArgumentException(sprintf('"%s" must be text.', $name));
                }
                $text = trim((string) $value);
                if (strlen($text) > 200 || ($name === 'cta_url' && $text !== '' && preg_match('#^(https?://|/|tel:|mailto:|\#)#i', $text) !== 1)) {
                    throw new \InvalidArgumentException($name === 'cta_url' ? '"cta_url" must be a site path (/contact/), an http(s) URL, tel: or mailto:.' : sprintf('"%s" is too long (max 200 characters).', $name));
                }
                $effective[$name] = $text;
            } elseif ($name === 'sticky') {
                $flag = is_bool($value) ? $value : filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($flag === null) {
                    throw new \InvalidArgumentException('"sticky" must be true or false.');
                }
                $effective[$name] = $flag;
            } elseif ($name === 'reverse') {
                $flag = is_bool($value) ? $value : filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($flag === null) {
                    throw new \InvalidArgumentException('"reverse" must be true or false.');
                }
                $effective[$name] = $flag;
            } elseif ($name === 'items') {
                $items = is_int($value) ? $value : (is_string($value) && preg_match('/^\d+$/', trim($value)) === 1 ? (int) trim($value) : null);
                if ($items === null || $items < ModuleStarter::MIN_ITEMS || $items > ModuleStarter::MAX_ITEMS) {
                    throw new \InvalidArgumentException(sprintf('"items" must be a whole number from %d to %d (the number of questions or steps).', ModuleStarter::MIN_ITEMS, ModuleStarter::MAX_ITEMS));
                }
                $effective[$name] = $items;
            } elseif ($name === 'count') {
                $count = is_int($value) ? $value : (is_string($value) && preg_match('/^\d+$/', trim($value)) === 1 ? (int) trim($value) : null);
                if ($count === null || !in_array($count, $allowed, true)) {
                    throw new \InvalidArgumentException('"count" must be a whole number from 2 to 4 (the number of columns).');
                }
                $effective[$name] = $count;
            } else {
                if (!is_string($value) || !in_array($value, $allowed, true)) {
                    throw new \InvalidArgumentException(sprintf('"%s" must be one of: %s.', $name, implode(', ', $allowed)));
                }
                $effective[$name] = $value;
            }
        }
        $defaults = ['text_side' => 'left', 'overlay' => 'strong', 'reverse' => false, 'count' => 3, 'items' => isset(self::ITEMS_DEFAULT[$kind]) ? self::ITEMS_DEFAULT[$kind] : 4];
        foreach ($mine as $name => $allowed) {
            if (!array_key_exists($name, $effective) && array_key_exists($name, $defaults)) {
                $effective[$name] = $defaults[$name];
            }
        }
        return $effective;
    }

    /** @return array{layout: array, explanation: string} */
    private static function hero(ExampleValues $v, string $side, string $overlay): array
    {
        $dark = $v->get('colors.dark');
        $light = $v->get('colors.light');
        [$near, $far] = self::OVERLAY[$overlay];
        $stop1 = Contrast::withAlpha($dark, $near) ?? 'rgba(0, 0, 0, ' . $near . ')';
        $stop2 = Contrast::withAlpha($dark, $far) ?? 'rgba(0, 0, 0, ' . $far . ')';
        $center = $side === 'center';
        $gradient = ['enabled' => 'on', 'type' => 'linear', 'direction' => $center ? '180deg' : '90deg', 'stops' => [['position' => '0', 'color' => $stop1], ['position' => '100', 'color' => $stop2]], 'length' => '100%'];

        $heading = ExampleParts::readableOn($v, $dark);
        $body = ExampleParts::readableWith($v, $dark, $light);
        $section = ExampleParts::section($v, [
            'color' => $dark,
            'gradient' => $gradient,
            'image' => ['url' => Validator::PLACEHOLDER_URL, 'blend' => 'darken'],
        ], [
            ExampleParts::row($v, '4_4', 'equal-columns_1', [
                ExampleParts::column('4_4', ['desktop' => '24_24'], [
                    ExampleParts::text($v, '<h1>REPLACE: the page title</h1><p>REPLACE: one or two sentences that say what you offer and for whom.</p>', [
                        'scheme' => 'dark', 'heading' => $heading, 'body' => $body, 'align' => $center ? 'center' : 'left', 'level' => 'h1',
                        'heading_family' => $v->opt('fonts.accent'), 'max_width' => $center ? null : '640px',
                    ]),
                    ExampleParts::button($v, 'REPLACE: the call to action', '/contact/', $v->get('colors.accent'), $center),
                ]),
            ]),
        ], [
            'sizing' => ['desktop' => ['value' => ['height' => '70vh']]],
            'layout' => ['desktop' => ['value' => ['display' => 'flex', 'justifyContent' => 'center']]],
        ]);
        return ['layout' => [$section], 'explanation' => 'A full-width hero: the background colour, an overlay gradient and the photo with blend "darken" all sit on the SECTION (never on the row); the row limits the content to the design system content width; the section height is set with sizing.height and its flex layout centres the content. '
            . 'The overlay is derived from the design system colour "dark" with two stops of ' . $near . ' (position 0, the ' . ($center ? 'top' : 'left, the text side') . ') and ' . $far . ' (position 100) opacity, strong enough for text on a bright photo (option overlay: strong or medium; option text_side: left or center; the gradient direction is ' . ($center ? '180deg' : '90deg') . ': if the overlay does not run as intended in the preview, both stops are still strong enough on their own). '
            . 'The text module uses the colour scheme "dark" because it sits on a dark photo (in Divi "dark" names the background and renders LIGHT text) and has explicit light font colours, the H1 uses the heading font (the accent font when the design system has one) and the type scale for desktop, tablet and phone; the section has explicit padding for every device; the button is styled. '
            . 'Replace REPLACE_WITH_IMPORTED_MEDIA_URL with the url returned by import_media (the validator refuses the placeholder) and the REPLACE: texts with real copy.'];
    }

    /** @return array{layout: array, explanation: string} */
    private static function twoColumnCards(ExampleValues $v): array
    {
        $bandBg = $v->get('colors.light');
        $band = ExampleParts::colorsOn($v, $bandBg);
        $card = ExampleParts::colorsOn($v, '#ffffff');
        $radius = $v->get('radius');
        $makeCard = static function (ExampleValues $v, string $html) use ($card, $radius): array {
            $decoration = [
                'background' => ['desktop' => ['value' => ['color' => '#ffffff']]],
                'spacing' => ['desktop' => ['value' => ['padding' => ['top' => '40px', 'right' => '40px', 'bottom' => '40px', 'left' => '40px']]]],
                'border' => ['desktop' => ['value' => ['radius' => ExampleParts::radius($radius)]]],
            ];
            return ExampleParts::column('1_2', ['desktop' => '12_24', 'phone' => '24_24'], [
                ExampleParts::text($v, $html, ['scheme' => $card['scheme'], 'heading' => $card['heading'], 'body' => $card['body'], 'level' => 'h3']),
            ], $decoration);
        };
        $section = ExampleParts::section($v, ['color' => $bandBg], [
            ExampleParts::row($v, '4_4', 'equal-columns_1', [
                ExampleParts::column('4_4', ['desktop' => '24_24'], [
                    ExampleParts::text($v, '<h2>Replace with the section heading</h2><p>Replace with a short introduction.</p>', ['scheme' => $band['scheme'], 'heading' => $band['heading'], 'body' => $band['body'], 'align' => 'center', 'level' => 'h2']),
                ]),
            ]),
            ExampleParts::row($v, '1_2,1_2', 'equal-columns_2', [
                $makeCard($v, '<h3>First card title</h3><p>Two or three sentences. Keep both cards about equally long.</p>'),
                $makeCard($v, '<h3>Second card title</h3><p>Two or three sentences. Keep both cards about equally long.</p>'),
            ], ['desktop' => ['value' => ['flexWrap' => 'nowrap', 'display' => 'flex']], 'tablet' => ['value' => ['flexWrap' => 'wrap', 'display' => 'flex']]]),
        ]);
        return ['layout' => [$section], 'explanation' => 'A light band with an intro and two equal cards side by side. The band background is on the SECTION; the rows limit the content to the design system content width and have no vertical padding of their own; the cards are columns (type 1_2, sizing.flexType 12_24, row columnStructure "1_2,1_2" and flexColumnStructure "equal-columns_2") with a white background, padding and the design system radius; the row wraps on tablet and the cards take the full width on phone. The text modules use the heading and body fonts, the type scale for every device and explicit dark font colours. Section padding is explicit for desktop, tablet and phone. Copy a card to make a row of cards of the same structure.'];
    }

    /** @return array{layout: array, explanation: string} */
    private static function ctaBand(ExampleValues $v): array
    {
        $bandBg = $v->get('colors.primary');
        $c = ExampleParts::colorsOn($v, $bandBg);
        $lightBand = Contrast::prefersDarkText($bandBg);
        $section = ExampleParts::section($v, ['color' => $bandBg], [
            ExampleParts::row($v, '4_4', 'equal-columns_1', [
                ExampleParts::column('4_4', ['desktop' => '24_24'], [
                    ExampleParts::text($v, '<h2>Replace with a clear call to action</h2><p>One sentence that says what happens next.</p>', ['scheme' => $c['scheme'], 'heading' => $c['heading'], 'body' => $c['body'], 'align' => 'center', 'level' => 'h2']),
                    ExampleParts::button($v, 'Replace with the button label', '/contact/', $v->get('colors.accent'), true, $bandBg),
                ]),
            ]),
        ]);
        return ['layout' => [$section], 'explanation' => 'A solid call-to-action band: the primary colour is the background of the SECTION. The text colour scheme (chosen with the same lightness test as the contrast checks) and the heading and body font colours, each checked for contrast, follow the lightness of that colour (this one is ' . ($lightBand ? 'light, so the text is dark' : 'dark, so the text is light') . '; in Divi the scheme names the BACKGROUND). The single button is centred (module.advanced.alignment) and styled with the stored button style, or the accent colour. Section padding is explicit for desktop, tablet and phone; fonts and sizes come from the design system.'];
    }

    /** @return array{layout: array, explanation: string} */
    private static function splitImageText(ExampleValues $v, bool $reverse): array
    {
        $bandBg = $v->get('colors.light');
        $c = ExampleParts::colorsOn($v, $bandBg);
        $image = ExampleParts::column('1_2', ['desktop' => '12_24', 'tablet' => '24_24'], [
            ExampleParts::image($v, 'REPLACE: describe what the picture shows'),
        ]);
        $text = ExampleParts::column('1_2', ['desktop' => '12_24', 'tablet' => '24_24'], [
            ExampleParts::text($v, '<h2>REPLACE: heading</h2><p>REPLACE: two or three sentences about this topic.</p>', ['scheme' => $c['scheme'], 'heading' => $c['heading'], 'body' => $c['body'], 'level' => 'h2']),
            ExampleParts::button($v, 'REPLACE: button label', '/contact/', $v->get('colors.accent'), false, $bandBg),
        ]);
        $section = ExampleParts::section($v, ['color' => $bandBg], [
            ExampleParts::row($v, '1_2,1_2', 'equal-columns_2', $reverse ? [$text, $image] : [$image, $text], ExampleParts::wrapLayout('56px')),
        ]);
        return ['layout' => [$section], 'explanation' => 'An image on one side and a heading, text and button on the other, on a light band (background on the SECTION, content width on the row). reverse ' . ($reverse ? 'is on: the text column comes first and the image sits on the right' : 'is off: the image sits on the left; pass reverse true to put it on the right') . '. Both columns are 1_2 (flexType 12_24 on desktop); the row wraps on tablet and the columns take the full width there. The image uses the design system radius. Replace REPLACE_WITH_IMPORTED_MEDIA_URL with the url from import_media (the validator refuses the placeholder) and write real alt text. For vertical centring of the two columns look up module.decoration.layout with get_attribute_reference.'];
    }

    /** @return array{layout: array, explanation: string} */
    private static function featureGrid(ExampleValues $v, int $count): array
    {
        $c = ExampleParts::colorsOn($v, '#ffffff');
        $structure = [2 => ['1_2,1_2', 'equal-columns_2', '1_2', '12_24', '12_24'], 3 => ['1_3,1_3,1_3', 'equal-columns_3', '1_3', '8_24', '24_24'], 4 => ['1_4,1_4,1_4,1_4', 'equal-columns_4', '1_4', '6_24', '12_24']][$count];
        $columns = [];
        for ($i = 1; $i <= $count; $i++) {
            $columns[] = ExampleParts::column($structure[2], ['desktop' => $structure[3], 'tablet' => $structure[4], 'phone' => '24_24'], [
                ExampleParts::image($v, 'REPLACE: describe what picture ' . $i . ' shows'),
                ExampleParts::text($v, '<h3>REPLACE: feature ' . $i . ' title</h3><p>REPLACE: two sentences about this feature. Keep every column about equally long.</p>', ['scheme' => null, 'heading' => $c['heading'], 'body' => $c['body'], 'level' => 'h3']),
            ]);
        }
        $section = ExampleParts::section($v, null, [
            ExampleParts::row($v, '4_4', 'equal-columns_1', [
                ExampleParts::column('4_4', ['desktop' => '24_24'], [
                    ExampleParts::text($v, '<h2>REPLACE: section heading</h2><p>REPLACE: a short introduction.</p>', ['scheme' => null, 'heading' => $c['heading'], 'body' => $c['body'], 'align' => 'center', 'level' => 'h2']),
                ]),
            ]),
            ExampleParts::row($v, $structure[0], $structure[1], $columns, ExampleParts::wrapLayout('32px')),
        ]);
        return ['layout' => [$section], 'explanation' => 'A heading and intro followed by ' . $count . ' equal columns, each with an image, a heading (H3) and a text, on the white page background (no band colour: put a colour on the SECTION if you want one). The columns use the 24-grid flexTypes ' . $structure[3] . ' on desktop' . ($structure[4] !== '24_24' ? ', ' . $structure[4] . ' on tablet' : '') . ' and 24_24 (full width) on phone, and the row wraps on tablet; columns 1_3 and 1_4 follow the 1_2 pattern seen on the live site but were not seen there themselves, so check the preview. Text colours are explicit and the colour scheme is omitted (white background, the default renders dark text). Replace REPLACE_WITH_IMPORTED_MEDIA_URL in every image with a url from import_media (the validator refuses the placeholder) and write real alt texts.'];
    }

    /** @return array{layout: array, explanation: string} */
    private static function testimonialBand(ExampleValues $v): array
    {
        $bandBg = $v->get('colors.dark');
        $c = ExampleParts::colorsOn($v, $bandBg);
        $quoteFamily = $v->opt('fonts.accent') ?? $v->get('fonts.heading');
        $attribution = ExampleParts::readableWith($v, $bandBg, $v->opt('colors.muted'));
        $section = ExampleParts::section($v, ['color' => $bandBg], [
            ExampleParts::row($v, '4_4', 'equal-columns_1', [
                ExampleParts::column('4_4', ['desktop' => '24_24'], [
                    ExampleParts::divider($v->get('colors.accent')),
                    ExampleParts::text($v, '<p>REPLACE: a real quote from a customer, taken from a review or message the owner gave you. Do not invent one.</p>', [
                        'scheme' => $c['scheme'], 'heading' => $c['heading'], 'body' => $c['heading'], 'level' => null, 'body_scale' => 'h3',
                        'body_family' => $quoteFamily, 'body_weight' => $v->get('fonts.heading_weight'), 'line_height' => '1.4em', 'max_width' => '900px',
                    ]),
                    ExampleParts::text($v, '<p>REPLACE: name and role or place of the customer (only with their permission)</p>', [
                        'scheme' => $c['scheme'], 'heading' => $c['heading'], 'body' => $attribution, 'level' => null,
                    ]),
                ]),
            ]),
        ]);
        return ['layout' => [$section], 'explanation' => 'A dark band (colors.dark on the SECTION) with a short accent line (the divider as on the live site), a large quote and the attribution. The quote is set at the H3 size of the type scale in the accent font when the design system has one, otherwise the heading font. Nothing is invented: every REPLACE: text must be replaced with a real quote and attribution, or the section removed. The text colour scheme and the explicit font colours follow the band colour, each checked for contrast. Section padding is explicit for desktop, tablet and phone.'];
    }

    /** @return array{layout: array, explanation: string} */
    private static function contactBand(ExampleValues $v): array
    {
        $bandBg = $v->get('colors.primary');
        $c = ExampleParts::colorsOn($v, $bandBg);
        $location = trim($v->profile['location']);
        $area = $location !== '' ? htmlspecialchars($location, ENT_QUOTES, 'UTF-8') : 'REPLACE: area served';
        $details = '<p><strong>Phone</strong><br>REPLACE: phone number</p><p><strong>Email</strong><br>REPLACE: email address</p><p><strong>Area served</strong><br>' . $area . '</p>';
        $flex = ['desktop' => '12_24', 'tablet' => '24_24'];
        $section = ExampleParts::section($v, ['color' => $bandBg], [
            ExampleParts::row($v, '1_2,1_2', 'equal-columns_2', [
                ExampleParts::column('1_2', $flex, [
                    ExampleParts::text($v, '<h2>REPLACE: heading that invites contact</h2><p>REPLACE: one sentence about how and how fast you reply.</p>', ['scheme' => $c['scheme'], 'heading' => $c['heading'], 'body' => $c['body'], 'level' => 'h2']),
                ]),
                ExampleParts::column('1_2', $flex, [
                    ExampleParts::text($v, $details, ['scheme' => $c['scheme'], 'heading' => $c['heading'], 'body' => $c['body'], 'level' => null]),
                    ExampleParts::button($v, 'REPLACE: button label', '/contact/', $v->get('colors.accent'), false, $bandBg),
                ]),
            ], ExampleParts::wrapLayout('48px')),
        ]);
        return ['layout' => [$section], 'explanation' => 'A contact band on the primary colour (on the SECTION): a heading and intro on the left, the contact details and a button on the right (the columns stack on tablet). Phone and email are not known to the server, so they are REPLACE: placeholders: fill in the real ones (the site owner knows them) and make them links with tel: and mailto: if you like. The area served comes from the site profile location' . ($location !== '' ? ' ("' . $location . '")' : ' (not set, so it is a placeholder; set it with set_site_profile)') . '. The labels are in English: translate them to the language of the site. Text colours and the colour scheme follow the band colour, each checked for contrast.'];
    }
    // ------------------------------------------------------------------ kinds on a purpose-built module

    /**
     * The starter of a module for an example: its node, built from the site's own metadata and the stored design system.
     *
     * @param callable|null $moduleMeta
     * @param array<string, mixed> $options
     * @return array{node: array, warnings: string[]}
     * @throws \InvalidArgumentException when the module (or its item module) is not available on this site
     */
    private static function starter(ExampleValues $v, string $kind, ?callable $moduleMeta, string $module, array $options): array
    {
        $bundle = $moduleMeta === null ? null : $moduleMeta($module);
        if (!is_array($bundle)) {
            throw new \InvalidArgumentException(sprintf('Kind "%s" needs the module %s, which is not available on this site (it is not a registered Divi module here). Use one of the kinds that need only text, image and button modules (hero, two_column_cards, cta_band, split_image_text, feature_grid, testimonial_band, contact_band), or ask the site owner to check that Divi 5 is active.', $kind, $module));
        }
        $settings = isset($bundle['settings']) && is_array($bundle['settings']) ? $bundle['settings'] : [];
        $child = ModuleStarter::childModule($module, $settings);
        $childMeta = null;
        if ($child['name'] !== null) {
            $childMeta = $moduleMeta($child['name']);
            if (!is_array($childMeta)) {
                throw new \InvalidArgumentException(sprintf('Kind "%s" needs the item module %s of %s, which is not available on this site.', $kind, $child['name'], $module));
            }
        }
        $design = [];
        foreach (['fonts.heading', 'fonts.heading_weight', 'fonts.body', 'fonts.body_weight'] as $path) {
            $value = $v->opt($path);
            if ($value !== null) {
                $parts = explode('.', $path);
                $design[$parts[0]][$parts[1]] = $value;
            }
        }
        foreach (['h1', 'h2', 'h3', 'body'] as $level) {
            foreach (ExampleParts::DEVICES as $device) {
                $value = $v->opt('type_scale.' . $level . '.' . $device);
                if ($value !== null) {
                    $design['type_scale'][$level][$device] = $value;
                }
            }
        }
        $result = ModuleStarter::build($module, $bundle, $options + ['design' => $design, 'child_meta' => $childMeta]);
        return ['node' => $result['node'], 'warnings' => $result['warnings']];
    }

    /** The section heading and intro of a module band, centred, on the white page background. */
    private static function bandIntro(ExampleValues $v, string $html): array
    {
        $c = ExampleParts::colorsOn($v, '#ffffff');
        return ExampleParts::text($v, $html, ['scheme' => null, 'heading' => $c['heading'], 'body' => $c['body'], 'align' => 'center', 'level' => 'h2']);
    }

    /** @param array<int, array> $content modules of the single column */
    private static function band(ExampleValues $v, array $content): array
    {
        return ExampleParts::section($v, null, [
            ExampleParts::row($v, '4_4', 'equal-columns_1', [
                ExampleParts::column('4_4', ['desktop' => '24_24'], $content),
            ]),
        ]);
    }

    /** @return array{layout: array, explanation: string} */
    private static function faqAccordion(ExampleValues $v, int $items, ?callable $moduleMeta): array
    {
        $starter = self::starter($v, 'faq_accordion', $moduleMeta, 'divi/accordion', ['items' => $items, 'labels' => ['title' => 'question', 'content' => 'answer']]);
        $v->warnings = array_merge($v->warnings, $starter['warnings']);
        $section = self::band($v, [
            self::bandIntro($v, '<h2>REPLACE: heading about the questions customers ask</h2><p>REPLACE: one sentence that introduces the questions.</p>'),
            $starter['node'],
        ]);
        return ['layout' => [$section], 'explanation' => 'Frequently asked questions as an accordion, the module made for it: a heading and intro, then a divi/accordion with ' . $items . ' divi/accordion-item children. The accordion and its items are built from this site\'s own module metadata (Divi\'s default attributes plus a "REPLACE: question n" / "REPLACE: answer n" placeholder in every item), with the heading and body fonts of the design system where the module has those font groups. Write the real questions and answers (real ones from the site owner or the existing page text; never invented), keep one question per item, and add or remove items by copying or deleting one child. Never write questions as headings in a text module. Style the accordion further with get_attribute_reference, and look at the result with get_preview_link.'];
    }

    /** @return array{layout: array, explanation: string} */
    private static function processSteps(ExampleValues $v, int $items, ?callable $moduleMeta): array
    {
        $module = 'divi/icon-list';
        if ($moduleMeta === null || !is_array($moduleMeta($module))) {
            $module = 'divi/timeline';
        }
        $starter = self::starter($v, 'process_steps', $moduleMeta, $module, ['items' => $items, 'labels' => ['title' => 'step']]);
        $v->warnings = array_merge($v->warnings, $starter['warnings']);
        $section = self::band($v, [
            self::bandIntro($v, '<h2>REPLACE: heading about how the work goes</h2><p>REPLACE: one sentence that introduces the steps.</p>'),
            $starter['node'],
        ]);
        return ['layout' => [$section], 'explanation' => 'A process as ' . ($module === 'divi/icon-list' ? 'an icon list' : 'a timeline (this site has no icon list module)') . ', the module made for steps: a heading and intro, then a ' . $module . ' with ' . $items . ' item children built from this site\'s own module metadata (Divi\'s default attributes plus a "REPLACE: step n" placeholder in every text field). Write one real step per item in the order the work happens; keep them short. Numbered steps can also be divi/blurb modules in a row of columns when each step needs a picture. Look up the icon, layout and colour groups with get_attribute_reference and check the result with get_preview_link.'];
    }

    /** @return array{layout: array, explanation: string} */
    private static function galleryBand(ExampleValues $v, ?callable $moduleMeta): array
    {
        $starter = self::starter($v, 'gallery_band', $moduleMeta, 'divi/gallery', []);
        $v->warnings = array_merge($v->warnings, $starter['warnings']);
        $v->warnings[] = 'The gallery carries only Divi\'s default attributes: the list of pictures is not described by the module metadata. Model it on site_examples of get_module_starter divi/gallery, or build one in a draft page, read it back with get_page and copy that shape for the pictures.';
        $section = self::band($v, [
            self::bandIntro($v, '<h2>REPLACE: heading about the photos</h2><p>REPLACE: one sentence about the work shown.</p>'),
            $starter['node'],
        ]);
        return ['layout' => [$section], 'explanation' => 'A photo set as one gallery module: a heading and intro, then a divi/gallery built from this site\'s own module metadata. Use list_media for the pictures (real photos of the work), give each its own alt text, and put them in the gallery in the shape the site\'s existing galleries use (see the warning). Do not place four or more separate divi/image modules next to each other: that is what the gallery is for.'];
    }

    /** @return array{layout: array, explanation: string} */
    private static function beforeAfter(ExampleValues $v, ?callable $moduleMeta): array
    {
        $starter = self::starter($v, 'before_after', $moduleMeta, 'divi/before-after-image', []);
        $v->warnings = array_merge($v->warnings, $starter['warnings']);
        $c = ExampleParts::colorsOn($v, '#ffffff');
        $caption = ExampleParts::text($v, '<p>REPLACE: one sentence about what was done, where and what changed.</p>', ['scheme' => null, 'heading' => $c['heading'], 'body' => $c['body'], 'align' => 'center', 'level' => null]);
        $section = self::band($v, [$starter['node'], $caption]);
        return ['layout' => [$section], 'explanation' => 'A before and after comparison as the module made for it (divi/before-after-image, two pictures of the same spot) with a caption below. Replace REPLACE_WITH_IMPORTED_MEDIA_URL in both pictures with real library urls (list_media first; the before and after pictures of the same job, taken from the same angle) and write real alt texts that say what each picture shows. The caption says what was done; add a heading above it with insert_module if the page needs one. Only use real work of the business.'];
    }

    /** @return array{layout: array, explanation: string, notes: string[]} */
    private static function contactForm(ExampleValues $v, ?callable $moduleMeta): array
    {
        $form = $moduleMeta === null ? null : $moduleMeta(ContactFormExample::FORM);
        $field = $moduleMeta === null ? null : $moduleMeta(ContactFormExample::FIELD);
        $built = ContactFormExample::node($v, is_array($form) ? $form : null, is_array($field) ? $field : null, '#ffffff');
        $node = $built['node'];
        $node['attrs'] = Values::toObject($node['attrs']);
        foreach ($node['children'] as $i => $child) {
            $node['children'][$i]['attrs'] = Values::toObject($child['attrs']);
        }
        $section = self::band($v, [
            self::bandIntro($v, '<h2>REPLACE: heading that invites a message</h2><p>REPLACE: one sentence about how fast you reply.</p>'),
            $node,
        ]);
        $notes = [];
        foreach ($built['found'] as $role => $path) {
            $notes[] = 'form ' . $role . ': ' . $path;
        }
        foreach ($built['field_found'] as $role => $path) {
            $notes[] = 'field ' . $role . ': ' . $path;
        }
        if (count($built['missing']) > 0) {
            $v->warnings[] = 'Not found in this site\'s module metadata (left out; check get_attribute_reference divi/contact-form or set it in the Visual Builder): ' . implode(', ', $built['missing']) . '.';
        }
        return ['layout' => [$section], 'notes' => $notes, 'explanation' => 'A contact form (divi/contact-form) with name, e-mail and message fields (divi/contact-field children), its paths taken from this site\'s own module metadata (listed in notes). Fill in the RECIPIENT address (the site owner\'s, never invented), the title, the thank-you message, the field labels and the button label; the button is styled from the design system. Divi sends the messages to the recipient with the site\'s mail settings: send one test message after publishing. Change the recipient later with update_module at the path in notes (get_attribute_reference divi/contact-form lists every setting).'];
    }
}
<?php
namespace Divi5Mcp\Design;

/**
 * Built-in knowledge about the modules of the plugin "Elho Modules for Divi 5": one descriptor set in the shape of
 * the divi5_mcp_module_descriptors contract (see ModuleDescriptors), so a site with that plugin needs no release of
 * it to have its modules explained. Used for the module names that are registered on the site and that the plugin
 * does not describe itself through the filter. Every fact comes from the plugin's module.json files and its module
 * reference; tests/Design/ElhoModulesTest.php fails when a module definition has no entry here.
 */
final class ElhoModules
{
    const NAME = 'Elho Modules for Divi 5';
    const SLUG = 'elho-divi5-modules';
    const TESTED = '3.4.12';

    /** @return array<string, mixed> one set of the descriptor contract */
    public static function set(): array
    {
        // A stored field value: <key>.innerContent.desktop.value.
        $v = static function ($value) {
            return ['innerContent' => ['desktop' => ['value' => $value]]];
        };
        // One example node.
        $node = static function ($module, $fields, $children = []) use ($v) {
            $attrs = [];
            foreach ($fields as $key => $value) {
                $attrs[$key] = $v($value);
            }
            $out = ['module' => $module, 'attrs' => $attrs];
            if ($children) {
                $out['children'] = $children;
            }
            return $out;
        };

        $style   = 'Background preset ("Achtergrondpreset"); values as the native elhoSectionStyle.';
        $image   = 'Image ("upload"); the value at .innerContent.desktop.value is an object {src, id, alt}.';
        $old     = 'Old pipe-text rows, fallback only. Add child modules instead.';
        $kicker  = 'Small line above the heading ("Bovenregel").';
        $heading = 'Heading of the block ("Titel").';
        $intro   = 'Intro text under the heading ("Introductie").';

        $modules = [

            // ---------------------------------------------------------------
            // Parents and standalone modules.
            // ---------------------------------------------------------------

            'oedh/hero' => [
                'purpose' => 'Large home-page hero: status line, two-part heading, intro, two buttons, a row of statistics and a code card or photo beside the text.',
                'use_when' => 'Top of a home page or main landing page. Add oedh/hero-item children for the statistics (type metric) and for the items in the code card (type card).',
                'avoid_when' => 'Inner pages that only need a heading and intro: use oedh/page-hero.',
                'child' => 'oedh/hero-item',
                'fields' => [
                    'eyebrow.innerContent' => 'Status line above the heading ("Statusregel").',
                    'title.innerContent' => 'First part of the heading ("Titel").',
                    'highlight.innerContent' => 'Second, accent-coloured part of the heading ("Blauwe titeltekst").',
                    'body.innerContent' => $intro,
                    'primaryLabel.innerContent' => 'Primary button text; link in primaryUrl.innerContent.',
                    'primaryUrl.innerContent' => 'Primary button URL.',
                    'secondaryLabel.innerContent' => 'Secondary button text; link in secondaryUrl.innerContent.',
                    'secondaryUrl.innerContent' => 'Secondary button URL.',
                    'primaryButtonEnabled.innerContent' => 'Show the primary button: on | off.',
                    'secondaryButtonEnabled.innerContent' => 'Show the secondary button: on | off.',
                    'cardMode.innerContent' => 'What the card beside the text shows ("Codekaartweergave"): code (card with child items) | photo (one photo from cardImage).',
                    'cardImage.innerContent' => 'Photo for cardMode photo. ' . $image,
                    'cardShape.innerContent' => 'Card shape: app | book.',
                    'cardLabel.innerContent' => 'Top line of the code card ("Codekaart-bovenregel").',
                    'stackLabel.innerContent' => 'Label above the card items ("Stack-label").',
                    'cardFooter.innerContent' => 'Bottom line of the code card.',
                    'cardStatus.innerContent' => 'Short status word in the code card.',
                    'cardLayoutMode.innerContent' => 'Layout of the card items: grid | flex. With grid: cardGridColumns.innerContent 1 | 2 | 3 | 4.',
                    'backgroundStyle.innerContent' => 'Hero background: grid-glow | dots-glow | aurora | blueprint | clean | dark-grid.',
                    'minHeight.innerContent' => 'Minimum height as a CSS length, default 760px.',
                    'primaryButtonStyle.innerContent' => 'primary | ghost | light | outline. The same options exist as secondaryButtonStyle.innerContent.',
                    'primaryButtonColor.innerContent' => 'navy | slate | blue | indigo | violet | cyan | teal | emerald | rose | orange | amber | gold | sand | white | black. Also secondaryButtonColor.',
                    'metrics.innerContent' => $old,
                    'stack.innerContent' => $old,
                    'sectionStyle.innerContent' => $style,
                ],
                'example' => $node(
                    'oedh/hero',
                    [
                        'eyebrow' => 'Open for new projects',
                        'title' => 'Websites and web apps',
                        'highlight' => 'that perform.',
                        'body' => 'We design and build fast websites, from first idea to a solid product.',
                        'primaryLabel' => 'Discuss your project',
                        'primaryUrl' => '/contact/',
                        'secondaryLabel' => 'View our services',
                        'secondaryUrl' => '/services/',
                    ],
                    [
                        $node('oedh/hero-item', ['itemType' => 'metric', 'value' => '100%', 'label' => 'Personal contact']),
                        $node('oedh/hero-item', ['itemType' => 'card', 'badge' => 'UX', 'title' => 'Interface design', 'body' => 'Clear screens that guide the visitor.']),
                    ]
                ),
            ],

            'oedh/page-hero' => [
                'purpose' => 'Compact hero for inner pages: kicker, two-part heading, intro and an optional button.',
                'use_when' => 'Top of a service, about or contact page.',
                'avoid_when' => 'Home pages that need statistics or a code card: use oedh/hero.',
                'fields' => [
                    'kicker.innerContent' => $kicker,
                    'title.innerContent' => 'First part of the heading ("Titel").',
                    'highlight.innerContent' => 'Accent-coloured second part of the heading ("Accenttekst").',
                    'body.innerContent' => $intro,
                    'buttonLabel.innerContent' => 'Optional button text; empty hides the button.',
                    'buttonUrl.innerContent' => 'Button URL.',
                    'backgroundStyle.innerContent' => 'mist-grid | ice-grid | clean | dark-grid | gradient.',
                    'sectionStyle.innerContent' => $style,
                ],
                'example' => $node(
                    'oedh/page-hero',
                    [
                        'kicker' => 'Our services',
                        'title' => 'From a strong idea to',
                        'highlight' => 'a digital product.',
                        'body' => 'Websites, shops and software for organisations that want to move forward.',
                    ]
                ),
            ],

            'oedh/header' => [
                'purpose' => 'Responsive site menu: logo, navigation from a WordPress menu or manual links, mobile panel, call-to-action button and an automatic mega menu.',
                'use_when' => 'In a Theme Builder header. With menuMode wordpress the links come from the chosen WordPress menu; children then only add mega-menu services, popular links and dropdown profiles.',
                'avoid_when' => 'Inside page content.',
                'child' => 'oedh/header-item',
                'fields' => [
                    'logo.innerContent' => 'Logo. ' . $image,
                    'logoAlt.innerContent' => 'Alt text of the logo.',
                    'homeUrl.innerContent' => 'Link on the logo, default /.',
                    'menuMode.innerContent' => 'Navigation source ("Navigatiebron"): wordpress (existing WordPress menu) | manual (oedh/header-item children of type nav).',
                    'menuLocation.innerContent' => 'Which WordPress menu to show ("WordPress-menu"), default primary.',
                    'menuLayout.innerContent' => 'full (full-width header) | standalone (compact module) | inline (transparent).',
                    'menuAlignment.innerContent' => 'left | center | right.',
                    'headerBackground.innerContent' => 'ice | white | mist | transparent.',
                    'showBranding.innerContent' => 'Show logo and CTA: on | off. showLogo.innerContent and hideLogoOnMobile.innerContent are on | off too.',
                    'ctaLabel.innerContent' => 'Text of the CTA button at the right.',
                    'ctaUrl.innerContent' => 'URL of the CTA button.',
                    'mobileMenuLabel.innerContent' => 'Text of the mobile menu button.',
                    'navigationLabel.innerContent' => 'ARIA label of the main navigation. The mobile one is mobileNavigationLabel.innerContent.',
                    'megaKicker.innerContent' => 'Kicker in the left panel of the mega menu.',
                    'megaTitle.innerContent' => 'Title in the left panel of the mega menu.',
                    'megaBody.innerContent' => 'Text in the left panel of the mega menu.',
                    'megaButtonLabel.innerContent' => 'Button text in the left panel; link in megaButtonUrl.innerContent.',
                    'megaButtonUrl.innerContent' => 'Button URL in the left panel of the mega menu.',
                    'servicesLabel.innerContent' => 'Label of the services list in the mega menu.',
                    'servicesOverviewLabel.innerContent' => 'Text of the "all services" link; URL in servicesOverviewUrl.innerContent.',
                    'servicesOverviewUrl.innerContent' => 'URL of the "all services" link.',
                    'popularLabel.innerContent' => 'Label above the popular links.',
                    'popularCtaLabel.innerContent' => 'Bottom CTA in the mega menu; URL in popularCtaUrl.innerContent.',
                    'popularCtaUrl.innerContent' => 'URL of the bottom CTA in the mega menu.',
                    'dropdownProfiles.innerContent' => 'Dropdown profiles as JSON. Prefer oedh/header-dropdown-item children.',
                    'navItems.innerContent' => $old,
                    'services.innerContent' => $old,
                    'popularLinks.innerContent' => $old,
                    'sectionStyle.innerContent' => $style,
                ],
                'example' => $node(
                    'oedh/header',
                    [
                        'menuMode' => 'manual',
                        'ctaLabel' => 'Request a quote',
                        'ctaUrl' => '/contact/',
                    ],
                    [
                        $node('oedh/header-item', ['itemType' => 'nav', 'label' => 'Services', 'url' => '/services/']),
                        $node('oedh/header-item', ['itemType' => 'nav', 'label' => 'Contact', 'url' => '/contact/']),
                    ]
                ),
            ],

            'oedh/footer' => [
                'purpose' => 'Site footer: logo, tagline, contact lines, footer links from a WordPress menu or children, copyright line and credit line.',
                'use_when' => 'In a Theme Builder footer. Add oedh/footer-item children for contact lines (type contact) and footer links (type footer-nav).',
                'avoid_when' => 'Inside page content.',
                'child' => 'oedh/footer-item',
                'fields' => [
                    'logo.innerContent' => 'Logo. ' . $image,
                    'logoAlt.innerContent' => 'Alt text of the logo.',
                    'homeUrl.innerContent' => 'Link on the logo, default /.',
                    'tagline.innerContent' => 'Short text under the logo.',
                    'contactEmail.innerContent' => 'E-mail address shown as a contact line.',
                    'contactLocation.innerContent' => 'Location or extra contact line.',
                    'footerMenu.innerContent' => 'WordPress menu to use for the footer links ("Footer-menu").',
                    'navigationLabel.innerContent' => 'ARIA label of the footer navigation.',
                    'copyright.innerContent' => 'Copyright line; {year} is replaced by the current year.',
                    'credit.innerContent' => 'Free text at the bottom right.',
                    'footerStyle.innerContent' => 'none (use sectionStyle) | navy | blue | light.',
                    'footerItemsLayout.innerContent' => 'Layout of contact lines and links: flex | grid. With grid: footerItemsColumns.innerContent 1 | 2 | 3 | 4.',
                    'footerItemsGap.innerContent' => 'Gap between items as a CSS length, default 1rem.',
                    'footerAutoContrast.innerContent' => 'Pick a contrasting text colour automatically: on | off.',
                    'contactItems.innerContent' => $old,
                    'navItems.innerContent' => $old,
                    'sectionStyle.innerContent' => $style,
                ],
                'example' => $node(
                    'oedh/footer',
                    [
                        'tagline' => 'Websites and web apps that feel clear and work fast.',
                        'copyright' => '© {year} Example Studio',
                    ],
                    [
                        $node('oedh/footer-item', ['itemType' => 'contact', 'label' => 'Open on weekdays, 9 to 5']),
                        $node('oedh/footer-item', ['itemType' => 'footer-nav', 'label' => 'Privacy', 'url' => '/privacy/']),
                    ]
                ),
            ],

            'oedh/services' => [
                'purpose' => 'Services overview: intro plus repeatable service cards with number, title, text and tags, and one overview link.',
                'use_when' => 'Presenting three to six services with a short explanation each.',
                'child' => 'oedh/service-item',
                'fields' => [
                    'kicker.innerContent' => $kicker,
                    'title.innerContent' => $heading,
                    'body.innerContent' => $intro,
                    'buttonLabel.innerContent' => 'Text of the overview link under the cards.',
                    'buttonUrl.innerContent' => 'URL of the overview link.',
                    'items.innerContent' => $old,
                    'sectionStyle.innerContent' => $style,
                ],
                'example' => $node(
                    'oedh/services',
                    ['kicker' => 'Services', 'title' => 'One technical partner, from idea to impact.'],
                    [
                        $node('oedh/service-item', ['number' => '01', 'title' => 'Websites that convert', 'body' => 'A sharp structure and a distinctive design.', 'tags' => 'Design, SEO']),
                        $node('oedh/service-item', ['number' => '02', 'title' => 'Shops that sell', 'body' => 'A clear customer journey and fast technology.', 'tags' => 'E-commerce']),
                    ]
                ),
            ],

            'oedh/cards' => [
                'purpose' => 'Generic card grid in 2, 3 or 4 columns for audiences, benefits, values or features, each card with a link.',
                'use_when' => 'Any short list of equal items that needs a title, a text and a link each.',
                'child' => 'oedh/cards-item',
                'fields' => [
                    'kicker.innerContent' => $kicker,
                    'title.innerContent' => $heading,
                    'body.innerContent' => $intro,
                    'linkLabel.innerContent' => 'Link text shown on every card ("Linktekst"), default "Lees meer".',
                    'columns.innerContent' => 'Number of columns: 2 | 3 | 4.',
                    'items.innerContent' => $old,
                    'sectionStyle.innerContent' => $style,
                ],
                'example' => $node(
                    'oedh/cards',
                    ['kicker' => 'Is this for you?', 'title' => 'Strong in compact, ambitious projects.', 'columns' => '3'],
                    [
                        $node('oedh/cards-item', ['label' => '01', 'title' => 'A website or shop', 'body' => 'A fast site that sells better.', 'url' => '/services/']),
                        $node('oedh/cards-item', ['label' => '02', 'title' => 'A digital product', 'body' => 'A portal or dashboard, from idea to first version.', 'url' => '/services/']),
                    ]
                ),
            ],

            'oedh/principles' => [
                'purpose' => 'List of core values or working principles: intro plus repeatable items with number, title and text.',
                'use_when' => 'Explaining how the company works or what it stands for, in three or four points.',
                'child' => 'oedh/principle-item',
                'fields' => [
                    'kicker.innerContent' => $kicker,
                    'title.innerContent' => $heading,
                    'body.innerContent' => $intro,
                    'items.innerContent' => $old,
                    'sectionStyle.innerContent' => $style,
                ],
                'example' => $node(
                    'oedh/principles',
                    ['kicker' => 'Our standard', 'title' => 'Good looking is fine. Effective is better.'],
                    [
                        $node('oedh/principle-item', ['label' => '01', 'title' => 'Fast on every screen', 'body' => 'Performance is a design choice from day one.']),
                        $node('oedh/principle-item', ['label' => '02', 'title' => 'Built for tomorrow', 'body' => 'Clear code and documentation you can build on.']),
                    ]
                ),
            ],

            'oedh/process' => [
                'purpose' => 'Step-by-step overview of a way of working, as numbered rows or cards, each step with a result line.',
                'use_when' => 'Explaining a process, a plan or a customer journey in ordered steps.',
                'avoid_when' => 'Dated events or a history: use elho-supreme/timeline.',
                'child' => 'oedh/process-item',
                'fields' => [
                    'title.innerContent' => $heading,
                    'body.innerContent' => $intro,
                    'layout.innerContent' => 'Display ("Weergave"): rows (numbered rows) | cards.',
                    'items.innerContent' => $old,
                    'sectionStyle.innerContent' => $style,
                ],
                'example' => $node(
                    'oedh/process',
                    ['title' => 'Three steps from question to launch.', 'layout' => 'rows'],
                    [
                        $node('oedh/process-item', ['label' => '01', 'title' => 'Focus', 'body' => 'We discuss the goal, the audience and the conditions.', 'meta' => 'Result: a shared direction']),
                        $node('oedh/process-item', ['label' => '02', 'title' => 'Build', 'body' => 'The chosen direction is developed with short updates.', 'meta' => 'Result: a working product']),
                    ]
                ),
            ],

            'oedh/projects' => [
                'purpose' => 'Portfolio overview: intro plus repeatable project cards with category, year, image, tags, badge and link, and one overview link.',
                'use_when' => 'Showing cases or selected work.',
                'child' => 'oedh/project-item',
                'fields' => [
                    'kicker.innerContent' => $kicker,
                    'title.innerContent' => $heading,
                    'body.innerContent' => $intro,
                    'projectLinkLabel.innerContent' => 'Link text on every project card ("Projectlinktekst").',
                    'buttonLabel.innerContent' => 'Text of the overview link.',
                    'buttonUrl.innerContent' => 'URL of the overview link.',
                    'items.innerContent' => $old,
                    'sectionStyle.innerContent' => $style,
                ],
                'example' => $node(
                    'oedh/projects',
                    ['kicker' => 'Projects', 'title' => 'Selected work, aimed at results.'],
                    [
                        $node('oedh/project-item', ['label' => 'Business services', 'meta' => '2026', 'title' => 'A lead-focused website', 'body' => 'A clear site that turns a complex service into simple choices.', 'tags' => 'Design, SEO', 'theme' => 'blue']),
                        $node('oedh/project-item', ['label' => 'Logistics', 'meta' => '2026', 'title' => 'An operations dashboard', 'body' => 'Planners follow capacity and progress from one place.', 'tags' => 'Web app', 'theme' => 'violet']),
                    ]
                ),
            ],

            'oedh/tech-stack' => [
                'purpose' => 'Dark band with a heading, a text and a row of technology or tool names.',
                'use_when' => 'Naming the techniques, platforms or tools a company works with.',
                'child' => 'oedh/tech-item',
                'fields' => [
                    'kicker.innerContent' => $kicker,
                    'title.innerContent' => $heading,
                    'body.innerContent' => 'Text beside the list ("Beschrijving").',
                    'items.innerContent' => $old,
                    'sectionStyle.innerContent' => 'Background preset, default navy. Besides the shared values this module also takes navy | blue | gradient.',
                ],
                'example' => $node(
                    'oedh/tech-stack',
                    ['kicker' => 'Technology with a reason', 'title' => 'The right stack for the job.'],
                    [
                        $node('oedh/tech-item', ['label' => 'Frontend framework']),
                        $node('oedh/tech-item', ['label' => 'Backend API']),
                    ]
                ),
            ],

            'oedh/locations' => [
                'purpose' => 'Set of location links shown as pills or cards, optionally with its own section wrapper, heading and intro.',
                'use_when' => 'Linking to one landing page per town or region. By default only the pills are shown; turn locationsOnly off to show the heading and intro.',
                'child' => 'oedh/location-item',
                'fields' => [
                    'kicker.innerContent' => $kicker . ' Only shown when locationsOnly is off.',
                    'title.innerContent' => $heading . ' Only shown when locationsOnly is off.',
                    'body.innerContent' => $intro . ' Only shown when locationsOnly is off.',
                    'linkPrefix.innerContent' => 'Text put in front of every place name in the link ("Voorvoegsel links"). Set it to match the page topic or empty it.',
                    'navigationLabel.innerContent' => 'ARIA label of the list of links.',
                    'layout.innerContent' => 'Link display: pills | cards.',
                    'locationsOnly.innerContent' => 'Show only the links, without heading and intro: on (default) | off.',
                    'showSectionWrapper.innerContent' => 'Render a full section wrapper with background: on | off (default).',
                    'items.innerContent' => $old,
                    'sectionStyle.innerContent' => $style,
                ],
                'example' => $node(
                    'oedh/locations',
                    ['linkPrefix' => 'Web design in', 'layout' => 'pills'],
                    [
                        $node('oedh/location-item', ['label' => 'the city centre', 'url' => '/web-design/city-centre/']),
                        $node('oedh/location-item', ['label' => 'the harbour district', 'url' => '/web-design/harbour-district/']),
                    ]
                ),
            ],

            'oedh/cta-band' => [
                'purpose' => 'Wide call-to-action band with kicker, heading, text and one button.',
                'use_when' => 'Closing a page or a long section with one clear next step.',
                'avoid_when' => 'A single button without text: use elho/button.',
                'fields' => [
                    'kicker.innerContent' => $kicker,
                    'title.innerContent' => $heading,
                    'body.innerContent' => 'Text under the heading ("Beschrijving").',
                    'buttonLabel.innerContent' => 'Button text.',
                    'buttonUrl.innerContent' => 'Button URL.',
                    'sectionStyle.innerContent' => 'Background preset, default blue. Besides the shared values this module also takes blue | navy | gradient.',
                ],
                'example' => $node(
                    'oedh/cta-band',
                    [
                        'kicker' => 'Got an idea?',
                        'title' => 'Let us turn it into something strong.',
                        'body' => 'Tell us briefly what you want to build. You get a personal answer.',
                        'buttonLabel' => 'Start your request',
                        'buttonUrl' => '/contact/',
                    ]
                ),
            ],

            'elho/button' => [
                'purpose' => 'Standalone call-to-action button with style, colour, size and alignment options and an optional shimmer border.',
                'use_when' => 'One button on its own, in any column.',
                'fields' => [
                    'buttonLabel.innerContent' => 'Button text ("Knoptekst").',
                    'buttonUrl.innerContent' => 'Button URL ("Link").',
                    'buttonTarget.innerContent' => '_self | _blank.',
                    'buttonStyle.innerContent' => 'primary | ghost | light | outline.',
                    'buttonSize.innerContent' => 'small | medium | large.',
                    'buttonAlign.innerContent' => 'left | center | right.',
                    'buttonColor.innerContent' => 'navy | slate | blue | indigo | violet | cyan | teal | emerald | rose | orange | amber | gold | sand | white | black.',
                    'buttonWidth.innerContent' => 'auto | full.',
                    'showIcon.innerContent' => 'Show the arrow: on | off.',
                    'shimmer.innerContent' => 'Animated shimmer border: on | off. Speed in shimmerDuration.innerContent: slow | normal | fast.',
                    'buttonBorderRadius.innerContent' => 'Corner radius as a CSS length, default 999px.',
                    'sectionStyle.innerContent' => $style,
                ],
                'example' => $node('elho/button', ['buttonLabel' => 'View more', 'buttonUrl' => '/contact/', 'buttonStyle' => 'primary']),
            ],

            'elho/clip-text' => [
                'purpose' => 'Very large text whose letters are filled with an image, a gradient or a solid colour, with optional animated gradient and scroll reveal.',
                'use_when' => 'One or two words as a visual statement.',
                'avoid_when' => 'Normal headings or longer sentences.',
                'fields' => [
                    'clipText.innerContent' => 'The large text ("Tekst"). Keep it to a few words.',
                    'body.innerContent' => 'Optional explanation under the text ("Toelichting").',
                    'clipMode.innerContent' => 'Fill of the letters: image | gradient | solid.',
                    'image.innerContent' => 'Image for clipMode image. ' . $image,
                    'gradientPalette.innerContent' => 'Gradient for clipMode gradient: ocean | gold | sunset | violet | emerald.',
                    'fallbackColor.innerContent' => 'Solid or fallback colour: navy | white | gold | blue | sand.',
                    'textSize.innerContent' => 'small | medium | large | huge | display.',
                    'textAlign.innerContent' => 'left | center | right.',
                    'textAnimation.innerContent' => 'none | gradient | reveal | gradient-reveal.',
                    'maxWidth.innerContent' => 'auto | narrow | wide | full.',
                    'sectionStyle.innerContent' => $style,
                ],
                'example' => $node('elho/clip-text', ['clipText' => 'BUILD', 'body' => 'Text filled with colour.', 'clipMode' => 'gradient', 'gradientPalette' => 'ocean']),
            ],

            'elho/latex-section' => [
                'purpose' => 'Content section styled for spray-painting (latex) work: kicker, heading, text, one button and a paint-like background.',
                'use_when' => 'A text block with a button on a site for painters or wall finishing.',
                'fields' => [
                    'kicker.innerContent' => $kicker,
                    'title.innerContent' => $heading,
                    'body.innerContent' => 'Text under the heading ("Beschrijving").',
                    'buttonLabel.innerContent' => 'Button text.',
                    'buttonUrl.innerContent' => 'Button URL.',
                    'backgroundStyle.innerContent' => 'latex-spray | latex-sheen | latex-clean | latex-gradient.',
                    'sectionStyle.innerContent' => $style,
                ],
                'example' => $node(
                    'elho/latex-section',
                    ['kicker' => 'Spray painting', 'title' => 'An even colour. A clean result.', 'body' => 'Walls and ceilings with a smooth finish.', 'buttonLabel' => 'Plan a visit', 'buttonUrl' => '/contact/']
                ),
            ],

            'elho/plaster-section' => [
                'purpose' => 'Content section styled for plastering work: kicker, heading, text, one button and a plaster-like background.',
                'use_when' => 'A text block with a button on a site for plasterers or wall finishing.',
                'fields' => [
                    'kicker.innerContent' => $kicker,
                    'title.innerContent' => $heading,
                    'body.innerContent' => 'Text under the heading ("Beschrijving").',
                    'buttonLabel.innerContent' => 'Button text.',
                    'buttonUrl.innerContent' => 'Button URL.',
                    'backgroundStyle.innerContent' => 'plaster-grid | plaster-sand | plaster-arch | plaster-dust.',
                    'sectionStyle.innerContent' => $style,
                ],
                'example' => $node(
                    'elho/plaster-section',
                    ['kicker' => 'Plastering', 'title' => 'Smooth walls that stay beautiful.', 'body' => 'From flat plaster to a special wall finish.', 'buttonLabel' => 'Ask for a plasterer', 'buttonUrl' => '/contact/']
                ),
            ],

            'elho/offer' => [
                'purpose' => 'Compact quote teaser: text on one side and a panel with a button, direct e-mail and phone links or an embedded form shortcode on the other.',
                'use_when' => 'Inviting a quote request on a page that does not carry the full multi-step form.',
                'avoid_when' => 'The page needs the multi-step quote form itself: use elho/quote.',
                'fields' => [
                    'kicker.innerContent' => $kicker,
                    'title.innerContent' => $heading,
                    'body.innerContent' => 'Text under the heading ("Beschrijving").',
                    'panelTitle.innerContent' => 'Title of the panel ("Paneeltitel").',
                    'panelBody.innerContent' => 'Text in the panel ("Paneeltekst").',
                    'buttonLabel.innerContent' => 'Button text in the panel.',
                    'buttonUrl.innerContent' => 'Button URL.',
                    'emailLabel.innerContent' => 'Label of the direct e-mail link; the link goes in emailUrl.innerContent.',
                    'emailUrl.innerContent' => 'E-mail link, a mailto: URL. Empty hides the link.',
                    'phoneLabel.innerContent' => 'Label of the direct phone link; the link goes in phoneUrl.innerContent.',
                    'phoneUrl.innerContent' => 'Phone link, a tel: URL. Empty hides the link.',
                    'formShortcode.innerContent' => 'Optional shortcode of a form to show in the panel ("Formulier-shortcode").',
                    'sectionStyle.innerContent' => $style,
                ],
                'example' => $node(
                    'elho/offer',
                    [
                        'kicker' => 'Request a quote',
                        'title' => 'A clear proposal for your next step.',
                        'body' => 'Tell us what you want to build, improve or automate.',
                        'panelTitle' => 'Plan a first conversation.',
                        'panelBody' => 'A short call quickly shows the best approach.',
                        'buttonLabel' => 'Request a quote',
                        'buttonUrl' => '/contact/',
                    ]
                ),
            ],

            'elho/quote' => [
                'purpose' => 'Multi-step quote request form with progress steps. Steps and form fields are elho/quote-item children.',
                'use_when' => 'The page where visitors request a quote. Add one child of type quote-step per step name and one child of type quote-field per field; a field belongs to the step with the same step number.',
                'avoid_when' => 'A short teaser that links to the form: use elho/offer. The form stores and mails personal data: leave recipientEmail, the mail subjects and templates and confirmationEnabled to the site owner.',
                'child' => 'elho/quote-item',
                'fields' => [
                    'kicker.innerContent' => $kicker,
                    'formTitle.innerContent' => 'Heading of the form ("Formuliertitel").',
                    'headingLevel.innerContent' => 'Heading level of the title: h1 | h2 | h3.',
                    'formIntro.innerContent' => 'Intro text above the form ("Introductie").',
                    'submitLabel.innerContent' => 'Text of the submit button ("Verstuurknop").',
                    'successMessage.innerContent' => 'Message shown after a successful submit ("Succesmelding").',
                    'formStyle.innerContent' => 'light | mist | ice-grid | dark.',
                    'showSectionWrapper.innerContent' => 'Render the full section wrapper around the form: on | off.',
                    'recipientEmail.innerContent' => 'Mail: the address that receives every request with the visitor\'s personal data ("Ontvanger beheerder"). Only the site owner decides it: ask, never fill in or change it yourself.',
                    'adminSubject.innerContent' => 'Mail: subject of the message to the site owner. Owner\'s setting; change only on request.',
                    'adminTemplate.innerContent' => 'Mail: body template of the message to the site owner; it carries the visitor\'s answers. Owner\'s setting; change only on request.',
                    'confirmationEnabled.innerContent' => 'Mail: send a confirmation to the visitor\'s e-mail address: yes | no. The site owner decides.',
                    'customerSubject.innerContent' => 'Mail: subject of the confirmation to the visitor. Owner\'s setting; change only on request.',
                    'customerTemplate.innerContent' => 'Mail: body template of the confirmation to the visitor. Owner\'s setting; change only on request.',
                    'stepLabels.innerContent' => $old,
                    'fields.innerContent' => $old,
                    'sectionStyle.innerContent' => $style,
                ],
                'recipient_fields' => ['recipientEmail.innerContent'],
                'example' => $node(
                    'elho/quote',
                    ['kicker' => 'Request a quote', 'formTitle' => 'Tell us what you want to build.', 'submitLabel' => 'Send request'],
                    [
                        $node('elho/quote-item', ['itemType' => 'quote-step', 'step' => '1', 'title' => 'Start']),
                        $node('elho/quote-item', ['itemType' => 'quote-field', 'step' => '1', 'fieldKey' => 'name', 'title' => 'Name', 'fieldType' => 'text', 'required' => 'yes']),
                        $node('elho/quote-item', ['itemType' => 'quote-field', 'step' => '1', 'fieldKey' => 'email', 'title' => 'E-mail', 'fieldType' => 'email', 'required' => 'yes']),
                    ]
                ),
            ],

            'elho-plus/faq' => [
                'purpose' => 'Accordion with frequently asked questions; each question and answer is a child.',
                'use_when' => 'Answering common questions on a service or contact page.',
                'child' => 'elho-plus/faq-item',
                'fields' => [
                    'kicker.innerContent' => $kicker,
                    'title.innerContent' => $heading,
                    'intro.innerContent' => $intro,
                    'openFirst.innerContent' => 'Open the first answer on load: yes | no.',
                    'style.innerContent' => 'mist | light | dark.',
                    'faqItemPadding.innerContent' => 'Padding inside each item, default 18px 20px.',
                    'faqItemGap.innerContent' => 'Gap between items, default 14px.',
                    'items.innerContent' => $old,
                    'sectionStyle.innerContent' => $style,
                ],
                'example' => $node(
                    'elho-plus/faq',
                    ['kicker' => 'Frequently asked questions', 'title' => 'Clear answers without noise.'],
                    [
                        $node('elho-plus/faq-item', ['title' => 'What do you build?', 'body' => 'Websites, shops and web apps that fit your organisation.']),
                        $node('elho-plus/faq-item', ['title' => 'Can I extend it later?', 'body' => 'Yes, the content stays easy to extend.']),
                    ]
                ),
            ],

            'elho-plus/tabs' => [
                'purpose' => 'Tab interface; each tab with its label, panel title and panel text is a child.',
                'use_when' => 'Several topics of equal weight that should not all be visible at once.',
                'child' => 'elho-plus/tab-item',
                'fields' => [
                    'kicker.innerContent' => $kicker,
                    'title.innerContent' => $heading,
                    'intro.innerContent' => $intro,
                    'style.innerContent' => 'Tab style: line | pill | cards.',
                    'items.innerContent' => $old,
                    'sectionStyle.innerContent' => $style,
                ],
                'example' => $node(
                    'elho-plus/tabs',
                    ['kicker' => 'Our approach', 'title' => 'Everything clear, per subject.'],
                    [
                        $node('elho-plus/tab-item', ['label' => 'Strategy', 'title' => 'A clear route', 'body' => 'We translate your goals into a digital route.']),
                        $node('elho-plus/tab-item', ['label' => 'Design', 'title' => 'Calm interfaces', 'body' => 'We make screens that are recognisable and convert.']),
                    ]
                ),
            ],

            'elho-essential/team' => [
                'purpose' => 'Team grid in 2, 3 or 4 columns; each member with name, role, bio and photo is a child.',
                'use_when' => 'Introducing the people behind a company.',
                'child' => 'elho-essential/team-item',
                'fields' => [
                    'kicker.innerContent' => $kicker,
                    'title.innerContent' => $heading,
                    'intro.innerContent' => $intro,
                    'columns.innerContent' => 'Number of columns: 2 | 3 | 4.',
                    'style.innerContent' => 'mist | light | dark.',
                    'members.innerContent' => $old,
                    'sectionStyle.innerContent' => $style,
                ],
                'example' => $node(
                    'elho-essential/team',
                    ['kicker' => 'The team', 'title' => 'The people behind the product.', 'columns' => '3'],
                    [
                        $node('elho-essential/team-item', ['label' => 'Sam Example', 'title' => 'Software engineer', 'body' => 'From first idea to a solid product.']),
                        $node('elho-essential/team-item', ['label' => 'Robin Example', 'title' => 'Designer', 'body' => 'Makes complex things look simple.']),
                    ]
                ),
            ],

            'elho-essential/testimonials' => [
                'purpose' => 'Social-proof block with client quotes; each quote with name, role, company, photo and star rating is a child.',
                'use_when' => 'Showing reviews or client quotes. Use only quotes the site owner supplied.',
                'child' => 'elho-essential/testimonial-item',
                'fields' => [
                    'kicker.innerContent' => $kicker,
                    'title.innerContent' => $heading,
                    'intro.innerContent' => $intro,
                    'style.innerContent' => 'Card style: mist | light | dark.',
                    'items.innerContent' => $old,
                    'sectionStyle.innerContent' => $style,
                ],
                'example' => $node(
                    'elho-essential/testimonials',
                    ['kicker' => 'Collaborations', 'title' => 'Experiences that build trust.'],
                    [
                        $node('elho-essential/testimonial-item', ['label' => 'They turned our ideas into a website that finally fits.', 'title' => 'Sam Example', 'body' => 'Owner', 'meta' => 'Example Studio', 'stars' => '5']),
                        $node('elho-essential/testimonial-item', ['label' => 'Clear, fast and personal from start to launch.', 'title' => 'Robin Example', 'body' => 'Marketing manager', 'meta' => 'Example Collective', 'stars' => '5']),
                    ]
                ),
            ],

            'elho-supreme/counter' => [
                'purpose' => 'Section with several key figures side by side; each figure with value, suffix and label is a child.',
                'use_when' => 'Three or four statistics in one row with a shared heading.',
                'avoid_when' => 'One single animated number: use elho-supreme/number-counter.',
                'child' => 'elho-supreme/counter-item',
                'fields' => [
                    'kicker.innerContent' => $kicker,
                    'title.innerContent' => $heading,
                    'intro.innerContent' => $intro,
                    'style.innerContent' => 'Counter style: ice | mist | dark.',
                    'items.innerContent' => $old,
                    'sectionStyle.innerContent' => $style,
                ],
                'example' => $node(
                    'elho-supreme/counter',
                    ['kicker' => 'In numbers', 'title' => 'Results you can explain.'],
                    [
                        $node('elho-supreme/counter-item', ['value' => '120', 'suffix' => '+', 'title' => 'Projects']),
                        $node('elho-supreme/counter-item', ['value' => '98', 'suffix' => '%', 'title' => 'Satisfied clients']),
                    ]
                ),
            ],

            'elho-supreme/number-counter' => [
                'purpose' => 'One standalone animated number that counts from a start value to an end value, with label, description, prefix and suffix.',
                'use_when' => 'A single statistic in a column, or several of these modules next to each other in separate columns.',
                'avoid_when' => 'A ready-made row of statistics with one heading: use elho-supreme/counter.',
                'fields' => [
                    'endNumber.innerContent' => 'Number to count to ("Eindgetal"), default 100.',
                    'startNumber.innerContent' => 'Number to count from ("Startgetal"), default 0.',
                    'numberTitle.innerContent' => 'Label under the number ("Label onder getal").',
                    'counterDescription.innerContent' => 'Optional description ("Beschrijving").',
                    'numberPrefix.innerContent' => 'Text in front of the number.',
                    'numberSuffix.innerContent' => 'Text behind the number, for example +.',
                    'showPercent.innerContent' => 'Show a percent sign: on | off.',
                    'kicker.innerContent' => 'Optional kicker above the block.',
                    'title.innerContent' => 'Optional heading above the block; level in titleHeadingLevel.innerContent (h1 to h6).',
                    'intro.innerContent' => 'Optional intro above the number.',
                    'moduleLinkUrl.innerContent' => 'Optional link on the whole module; target in moduleLinkTarget.innerContent (_self | _blank).',
                    'counterLayout.innerContent' => 'stat (number above text) | card | inline (number beside text).',
                    'style.innerContent' => 'none | ice | mist | dark.',
                    'counterAnimation.innerContent' => 'none | count-up | rise | pulse.',
                    'countDuration.innerContent' => 'fast | normal | slow.',
                    'counterDirection.innerContent' => 'up | down.',
                    'counterDecimalPlaces.innerContent' => '0 | 1 | 2 | auto.',
                    'counterDelay.innerContent' => 'none | short | medium | long.',
                    'counterAlign.innerContent' => 'left | center | right.',
                    'counterWidth.innerContent' => 'auto | narrow | wide | full.',
                    'number.innerContent' => 'Old end number, compatibility only. Use endNumber.',
                    'sectionStyle.innerContent' => $style,
                ],
                'example' => $node(
                    'elho-supreme/number-counter',
                    ['startNumber' => '0', 'endNumber' => '250', 'numberSuffix' => '+', 'numberTitle' => 'Completed projects', 'counterLayout' => 'stat']
                ),
            ],

            'elho-supreme/timeline' => [
                'purpose' => 'Vertical timeline; each point with a date or marker, title, text and result line is a child.',
                'use_when' => 'A history, a roadmap or dated milestones.',
                'avoid_when' => 'Plain numbered process steps: oedh/process is lighter.',
                'child' => 'elho-supreme/timeline-item',
                'fields' => [
                    'kicker.innerContent' => $kicker,
                    'title.innerContent' => $heading,
                    'intro.innerContent' => $intro,
                    'style.innerContent' => 'Timeline style: mist | light | dark.',
                    'items.innerContent' => $old,
                    'sectionStyle.innerContent' => $style,
                ],
                'example' => $node(
                    'elho-supreme/timeline',
                    ['kicker' => 'How we work', 'title' => 'From first idea to a live product.'],
                    [
                        $node('elho-supreme/timeline-item', ['label' => '01', 'title' => 'Getting to know each other', 'body' => 'We discuss goals, audience and conditions.', 'meta' => 'A clear scope']),
                        $node('elho-supreme/timeline-item', ['label' => '02', 'title' => 'Designing', 'body' => 'We translate insights into structure and interface.', 'meta' => 'A clickable concept']),
                    ]
                ),
            ],

            'elho-supreme/logo-grid' => [
                'purpose' => 'Responsive grid of client, partner or technology logos in 3 to 6 columns; each logo is a child.',
                'use_when' => 'Showing who the company works with.',
                'child' => 'elho-supreme/logo-grid-item',
                'fields' => [
                    'kicker.innerContent' => $kicker,
                    'title.innerContent' => $heading,
                    'intro.innerContent' => $intro,
                    'columns.innerContent' => 'Number of columns: 3 | 4 | 5 | 6.',
                    'style.innerContent' => 'Logo style: light | mist | dark.',
                    'logos.innerContent' => $old,
                    'sectionStyle.innerContent' => $style,
                ],
                'example' => $node(
                    'elho-supreme/logo-grid',
                    ['kicker' => 'Chosen by', 'title' => 'Brands that want to move forward.', 'columns' => '4'],
                    [
                        $node('elho-supreme/logo-grid-item', ['label' => 'Example Studio', 'url' => '#']),
                        $node('elho-supreme/logo-grid-item', ['label' => 'Example Collective', 'url' => '#']),
                    ]
                ),
            ],

            'elho-supreme/infinite-slider' => [
                'purpose' => 'Continuously scrolling marquee slider with drag and swipe; each slide with label, title, text, image and link is a child.',
                'use_when' => 'Letting services, cases or examples pass by automatically. Use at least four or five items so the loop looks full.',
                'child' => 'elho-supreme/infinite-slider-item',
                'fields' => [
                    'kicker.innerContent' => $kicker,
                    'title.innerContent' => $heading,
                    'intro.innerContent' => $intro,
                    'ariaLabel.innerContent' => 'Accessible label of the slider ("Toegankelijk label").',
                    'mode.innerContent' => 'text (text only) | media (text plus the image of each item).',
                    'visibleItems.innerContent' => 'Items per screen: 1 | 2 | 3 | 4.',
                    'duration.innerContent' => 'Speed of one loop: very-slow | slow | normal | fast.',
                    'direction.innerContent' => 'left | right.',
                    'autoplay.innerContent' => 'on | off. Also on | off: pauseOnHover.innerContent and dragToScroll.innerContent.',
                    'gap.innerContent' => 'Gap between items as a CSS length, default 16px.',
                    'itemWidth.innerContent' => 'auto | narrow | wide | extra-wide | xx-wide.',
                    'wrapperWidth.innerContent' => 'narrow | standard | wide | full.',
                    'items.innerContent' => $old,
                    'sectionStyle.innerContent' => $style,
                ],
                'example' => $node(
                    'elho-supreme/infinite-slider',
                    ['kicker' => 'Examples', 'title' => 'A continuous stream of ideas.', 'mode' => 'text'],
                    [
                        $node('elho-supreme/infinite-slider-item', ['label' => 'Walls', 'title' => 'Smooth wall finish', 'body' => 'Neatly finished custom work.', 'url' => '/walls/']),
                        $node('elho-supreme/infinite-slider-item', ['label' => 'Ceilings', 'title' => 'An even ceiling', 'body' => 'Calm and without seams.', 'url' => '/ceilings/']),
                    ]
                ),
            ],

            'elho-supreme/flip-card' => [
                'purpose' => 'Interactive card with a front and a back that flips on hover or focus; the back carries a button. Optional spotlight that follows the cursor.',
                'use_when' => 'One teaser per column: a short claim on the front, the explanation and link on the back.',
                'fields' => [
                    'frontKicker.innerContent' => 'Kicker on the front ("Voorzijde bovenregel").',
                    'frontTitle.innerContent' => 'Title on the front.',
                    'frontBody.innerContent' => 'Text on the front.',
                    'backKicker.innerContent' => 'Kicker on the back ("Achterzijde bovenregel").',
                    'backTitle.innerContent' => 'Title on the back.',
                    'backBody.innerContent' => 'Text on the back.',
                    'backLabel.innerContent' => 'Button text on the back.',
                    'backUrl.innerContent' => 'Button URL on the back.',
                    'style.innerContent' => 'Flip style: navy | blue | mist.',
                    'spotlight.innerContent' => 'Spotlight on hover: on | off. Size in spotlightSize.innerContent: small | medium | large.',
                    'sectionStyle.innerContent' => $style,
                ],
                'example' => $node(
                    'elho-supreme/flip-card',
                    [
                        'frontKicker' => 'Service',
                        'frontTitle' => 'Websites that convert.',
                        'frontBody' => 'Hover to see how we work.',
                        'backTitle' => 'View the approach.',
                        'backBody' => 'A short explanation and a clear next step.',
                        'backLabel' => 'Read more',
                        'backUrl' => '/services/',
                    ]
                ),
            ],

            'elho-supreme/before-after' => [
                'purpose' => 'Before-and-after comparison of two images with a draggable divider.',
                'use_when' => 'Showing the result of a renovation, a finish or a redesign. It needs both images, with the same proportions; without them it only shows a notice to select them.',
                'fields' => [
                    'beforeImage.innerContent' => 'The "before" image ("Voor-afbeelding"). ' . $image,
                    'afterImage.innerContent' => 'The "after" image ("Na-afbeelding"). ' . $image,
                    'beforeAlt.innerContent' => 'Alt text of the before image.',
                    'afterAlt.innerContent' => 'Alt text of the after image.',
                    'beforeLabel.innerContent' => 'Label on the before side, default "Voor".',
                    'afterLabel.innerContent' => 'Label on the after side, default "Na".',
                    'orientation.innerContent' => 'Direction of the divider: horizontal | vertical.',
                    'position.innerContent' => 'Start position of the divider as a percentage, default 50%.',
                    'stageRadius.innerContent' => 'Corner radius: none | small | medium | large.',
                    'sectionStyle.innerContent' => $style,
                ],
                'images' => [
                    ['src' => 'beforeImage.innerContent', 'alt' => 'beforeAlt.innerContent'],
                    ['src' => 'afterImage.innerContent', 'alt' => 'afterAlt.innerContent'],
                ],
                'example' => $node(
                    'elho-supreme/before-after',
                    [
                        'beforeImage' => ['src' => 'REPLACE_WITH_IMPORTED_MEDIA_URL'],
                        'afterImage' => ['src' => 'REPLACE_WITH_IMPORTED_MEDIA_URL'],
                        'beforeLabel' => 'Before',
                        'afterLabel' => 'After',
                        'beforeAlt' => 'Wall before the work',
                        'afterAlt' => 'Wall after the work',
                        'orientation' => 'horizontal',
                        'position' => '50%',
                    ]
                ),
            ],

            // ---------------------------------------------------------------
            // Active child modules.
            // ---------------------------------------------------------------

            'oedh/hero-item' => [
                'purpose' => 'Typed child of oedh/hero. itemType decides where it renders: metric = a statistic in the row under the hero text, card = an item in the code card beside the text.',
                'use_when' => 'metric uses value and label only. card uses index, badge, title, body, image and url only. Fields of the other type are ignored. Card items show when the hero has cardMode code.',
                'fields' => [
                    'itemType.innerContent' => 'metric (default; statistic under the hero text) | card (item inside the code card). Always set it explicitly.',
                    'value.innerContent' => 'metric: the figure, for example 100% ("Waarde").',
                    'label.innerContent' => 'metric: the text beside the figure ("Statistiektekst").',
                    'title.innerContent' => 'card: title of the card item ("Kaarttitel").',
                    'body.innerContent' => 'card: description of the card item.',
                    'badge.innerContent' => 'card: short badge or abbreviation.',
                    'index.innerContent' => 'card: number shown on the item; empty numbers the items automatically.',
                    'image.innerContent' => 'card: optional image. ' . $image,
                    'url.innerContent' => 'card: optional link on the item.',
                ],
            ],

            'oedh/header-item' => [
                'purpose' => 'Typed child of oedh/header: a manual navigation link, a service in the mega menu or a popular link.',
                'use_when' => 'Type nav only shows when the header has menuMode manual. Types service and popular fill the mega menu.',
                'fields' => [
                    'itemType.innerContent' => 'nav (navigation link: label, url) | service (mega-menu service: label as number, title, body, url) | popular (popular link: label, url).',
                    'label.innerContent' => 'Link text for nav and popular; the number (01, 02) for service.',
                    'title.innerContent' => 'service: name of the service.',
                    'body.innerContent' => 'service: one-line description.',
                    'url.innerContent' => 'Link URL.',
                ],
            ],

            'oedh/header-dropdown-item' => [
                'purpose' => 'Child of oedh/header: a dropdown profile that gives one top-level menu item its own left panel text, button and card styling.',
                'use_when' => 'One top-level item of the WordPress menu needs its own mega-menu panel. Without menuKey the profile is ignored.',
                'fields' => [
                    'menuKey.innerContent' => 'Required. The top-level menu item this profile belongs to ("Dropdown koppelen aan"), for example its label.',
                    'kicker.innerContent' => 'Kicker in the left panel.',
                    'title.innerContent' => 'Title in the left panel.',
                    'body.innerContent' => 'Text in the left panel.',
                    'buttonLabel.innerContent' => 'Button text in the left panel.',
                    'buttonUrl.innerContent' => 'Button URL in the left panel.',
                    'panelWidth.innerContent' => 'Width of the left panel as a CSS length.',
                    'panelPattern.innerContent' => 'Pattern of the left panel: none | dots | grid | diagonal. The same options exist as cardPattern.innerContent.',
                    'panelShadow.innerContent' => 'none | soft | strong. The same options exist as cardShadow.innerContent.',
                    'cardColumns.innerContent' => 'Submenu cards per row: 1 | 2 | 3 | 4.',
                    'menuFontSize.innerContent' => 'Font size of the submenu items, default 14px.',
                ],
            ],

            'oedh/footer-item' => [
                'purpose' => 'Typed child of oedh/footer: a contact line or a footer link, with optional flex or grid placement.',
                'fields' => [
                    'itemType.innerContent' => 'contact (contact line, link optional) | footer-nav (footer menu link). Always set it explicitly.',
                    'label.innerContent' => 'The text ("Tekst").',
                    'url.innerContent' => 'Link URL; optional for contact.',
                    'itemOrder.innerContent' => 'Optional flex or grid order (a number).',
                    'itemGrow.innerContent' => 'Optional flex-grow.',
                    'itemBasis.innerContent' => 'Optional flex-basis as a CSS length.',
                    'itemAlign.innerContent' => 'align-self: auto | start | center | end | stretch.',
                    'itemJustify.innerContent' => 'justify-self in a grid: auto | start | center | end | stretch.',
                ],
            ],

            'oedh/service-item' => [
                'purpose' => 'Child of oedh/services: one service card with number, title, text and tags.',
                'fields' => [
                    'number.innerContent' => 'Number shown on the card, for example 01.',
                    'title.innerContent' => 'Name of the service.',
                    'body.innerContent' => 'Short description.',
                    'tags.innerContent' => 'Comma-separated tags.',
                ],
            ],

            'oedh/cards-item' => [
                'purpose' => 'Child of oedh/cards: one card with number or kicker, title, text and link.',
                'fields' => [
                    'label.innerContent' => 'Number or kicker on the card ("Nummer / bovenregel"), for example 01.',
                    'title.innerContent' => 'Card title.',
                    'body.innerContent' => 'Card text.',
                    'url.innerContent' => 'Link URL; the link text comes from the parent (linkLabel).',
                ],
            ],

            'oedh/principle-item' => [
                'purpose' => 'Child of oedh/principles: one principle with number, title and text.',
                'fields' => [
                    'label.innerContent' => 'Number, for example 01.',
                    'title.innerContent' => 'Title of the principle.',
                    'body.innerContent' => 'Explanation.',
                ],
            ],

            'oedh/process-item' => [
                'purpose' => 'Child of oedh/process: one step with number, title, text and a result line.',
                'fields' => [
                    'label.innerContent' => 'Step number, for example 01.',
                    'title.innerContent' => 'Step title.',
                    'body.innerContent' => 'What happens in this step.',
                    'meta.innerContent' => 'Optional result line ("Resultaat").',
                ],
            ],

            'oedh/project-item' => [
                'purpose' => 'Child of oedh/projects: one project card with category, year, title, text, image, tags, badge and optional link.',
                'fields' => [
                    'label.innerContent' => 'Category ("Categorie").',
                    'meta.innerContent' => 'Year ("Jaar").',
                    'title.innerContent' => 'Project title.',
                    'body.innerContent' => 'Short description.',
                    'image.innerContent' => 'Project image. ' . $image,
                    'url.innerContent' => 'Optional project link; the link text comes from the parent (projectLinkLabel).',
                    'tags.innerContent' => 'Comma-separated tags.',
                    'badge.innerContent' => 'Optional badge, for example "Concept case".',
                    'theme.innerContent' => 'Colour theme of the card: blue | cyan | violet | green | amber | rose.',
                ],
            ],

            'oedh/tech-item' => [
                'purpose' => 'Child of oedh/tech-stack: one technology or tool name.',
                'fields' => [
                    'label.innerContent' => 'Name of the technology ("Technologienaam").',
                ],
            ],

            'oedh/location-item' => [
                'purpose' => 'Child of oedh/locations: one location link. The parent linkPrefix is put in front of the name.',
                'fields' => [
                    'label.innerContent' => 'Place name only ("Plaatsnaam"); do not repeat the parent prefix.',
                    'url.innerContent' => 'URL of the landing page for this location.',
                ],
            ],

            'elho/quote-item' => [
                'purpose' => 'Typed child of elho/quote: the name of a step (quote-step) or one form field (quote-field).',
                'use_when' => 'Give every field a unique fieldKey. Use the keys name and email for the name and e-mail fields: the form uses them to address the visitor.',
                'fields' => [
                    'itemType.innerContent' => 'quote-step (names step number "step" with "title") | quote-field (default; a form field).',
                    'step.innerContent' => 'Step number, starting at 1. For a field: the step it is shown in.',
                    'title.innerContent' => 'Step name or field label ("Stapnaam / veldlabel").',
                    'fieldKey.innerContent' => 'quote-field: unique key of the field, lowercase letters, digits, - and _.',
                    'fieldType.innerContent' => 'quote-field: text | email | tel | textarea | select | radio | checkbox.',
                    'required.innerContent' => 'quote-field: yes | no.',
                    'options.innerContent' => 'quote-field: comma-separated choices for select, radio and checkbox.',
                ],
            ],

            'elho-plus/faq-item' => [
                'purpose' => 'Child of elho-plus/faq: one question with its answer.',
                'fields' => [
                    'title.innerContent' => 'The question ("Vraag").',
                    'body.innerContent' => 'The answer ("Antwoord").',
                ],
            ],

            'elho-plus/tab-item' => [
                'purpose' => 'Child of elho-plus/tabs: one tab with its label and panel.',
                'fields' => [
                    'label.innerContent' => 'Short tab label ("Tablabel").',
                    'title.innerContent' => 'Title inside the panel.',
                    'body.innerContent' => 'Text inside the panel.',
                ],
            ],

            'elho-essential/team-item' => [
                'purpose' => 'Child of elho-essential/team: one team member.',
                'fields' => [
                    'label.innerContent' => 'Name of the person ("Naam").',
                    'title.innerContent' => 'Role ("Functie").',
                    'body.innerContent' => 'Short biography.',
                    'image.innerContent' => 'Profile photo. ' . $image,
                ],
            ],

            'elho-essential/testimonial-item' => [
                'purpose' => 'Child of elho-essential/testimonials: one client quote. Note the field names: the quote is in label, the name in title, the role in body.',
                'fields' => [
                    'label.innerContent' => 'The quote itself ("Quote").',
                    'title.innerContent' => 'Name of the person ("Naam").',
                    'body.innerContent' => 'Role of the person ("Functie").',
                    'meta.innerContent' => 'Company ("Bedrijf").',
                    'image.innerContent' => 'Profile photo. ' . $image,
                    'stars.innerContent' => 'Star rating: 1 | 2 | 3 | 4 | 5.',
                ],
            ],

            'elho-supreme/counter-item' => [
                'purpose' => 'Child of elho-supreme/counter: one key figure.',
                'fields' => [
                    'value.innerContent' => 'The number ("Waarde").',
                    'suffix.innerContent' => 'Text behind the number, for example + or %.',
                    'title.innerContent' => 'Label under the number.',
                ],
            ],

            'elho-supreme/timeline-item' => [
                'purpose' => 'Child of elho-supreme/timeline: one point on the timeline.',
                'fields' => [
                    'label.innerContent' => 'Date, year or marker ("Datum / marker").',
                    'title.innerContent' => 'Title of the point.',
                    'body.innerContent' => 'Description.',
                    'meta.innerContent' => 'Optional result line ("Resultaat").',
                ],
            ],

            'elho-supreme/logo-grid-item' => [
                'purpose' => 'Child of elho-supreme/logo-grid: one logo with name and optional link.',
                'fields' => [
                    'label.innerContent' => 'Name of the brand; also the alt text of the logo.',
                    'image.innerContent' => 'Logo image. ' . $image,
                    'url.innerContent' => 'Optional link URL.',
                ],
            ],

            'elho-supreme/infinite-slider-item' => [
                'purpose' => 'Child of elho-supreme/infinite-slider: one slide with label, title, text, image and link.',
                'fields' => [
                    'label.innerContent' => 'Short label above the title.',
                    'title.innerContent' => 'Title of the slide.',
                    'body.innerContent' => 'Short description.',
                    'image.innerContent' => 'Image, shown when the parent has mode media. ' . $image,
                    'url.innerContent' => 'Link URL of the slide.',
                ],
            ],

            // ---------------------------------------------------------------
            // Legacy children: registered only so stored layouts stay readable.
            // ---------------------------------------------------------------

            'oedh/content-item' => [
                'purpose' => 'Legacy generic repeater child, kept only so older stored layouts stay readable. No single replacement: use the child module named by the parent it sits in.',
                'avoid_when' => 'Always for new content. Leave existing ones in place unless asked to migrate them.',
                'legacy' => true,
            ],

            'oedh/hero-card-item' => [
                'purpose' => 'Legacy card child of oedh/hero, kept only so older stored layouts stay readable. Use oedh/hero-item with itemType card instead.',
                'avoid_when' => 'Always for new content.',
                'legacy' => true,
                'replaced_by' => 'oedh/hero-item',
            ],
        ];

        // How many children the definition's own default content has (module-default-render-attributes.json).
        $defaults = [
            'oedh/hero' => '3 statistics and 4 card items',
            'oedh/header' => '4 menu links, 8 services and 2 popular links',
            'oedh/footer' => '6 footer links',
            'oedh/services' => '3 services',
            'oedh/cards' => '3 cards in 3 columns',
            'oedh/principles' => '3 principles',
            'oedh/process' => '5 steps',
            'oedh/projects' => '3 projects',
            'oedh/tech-stack' => '6 labels',
            'oedh/locations' => '8 pills',
            'elho/quote' => '2 steps and 4 fields',
            'elho-plus/faq' => '3 questions',
            'elho-plus/tabs' => '3 tabs',
            'elho-essential/team' => '2 members in 3 columns',
            'elho-essential/testimonials' => '2 quotes',
            'elho-supreme/counter' => '3 counters',
            'elho-supreme/timeline' => '3 points',
            'elho-supreme/logo-grid' => '6 logos in 4 columns',
            'elho-supreme/infinite-slider' => '5 items, 3 visible at a time',
        ];
        foreach ($defaults as $name => $count) {
            $modules[$name]['use_when'] = trim(($modules[$name]['use_when'] ?? '') . ' The definition\'s own default has ' . $count . '.');
        }

        return [
            'version' => 1,
            'set' => self::NAME,
            'summary' => '51 module definitions: 29 standalone or parent modules (hero, cards, FAQ, quote form, menu, footer and more), 20 active child modules and 2 legacy children. Repeatable content goes in the child module of its parent; the old pipe-text fields on parents are a fallback and are not used once children exist. A value is stored under its key at innerContent.desktop.value; toggles are on or off. Every module also has sectionStyle, sectionPalette and designStyle, with the values of the native elhoSectionStyle, elhoSectionPalette and designStyle. For a preset, none or no key means no preset.',
            'modules' => $modules,
            'native_attributes' => [
                'elhoSectionStyle' => 'light|mist|ice-grid|dark|mist-grid|slate-grid|dots|blueprint|aurora|soft-blue|mint|lavender|sand|dark-grid|mesh|aurora-drift|grid-drift|pulse|shimmer|waves|spotlight|diagonal|noise|bubbles|plaster-relief|plaster-rough|latex-spray|latex-mist',
                'elhoSectionPalette' => 'Colour scheme of the preset: ocean (default) | slate | indigo | violet | emerald | amber | rose | pink | fuchsia | purple | blush | peach | sand. Stored like every key here: {innerContent:{desktop:{value:"ocean"}}}.',
                'designStyle' => 'Optional visual style on any divi/* block: none | editorial | swiss | soft-organic | craft | bold, or a brand profile slug from the builder list (lowercase). Adds the class elho-design-style--slug.',
                'designStyleOverride' => 'on | off (default). Builder toggle "Onderliggende stijlen overschrijven": also apply the chosen designStyle to the rows, columns and modules inside this element.',
                'elhoBackgroundUrl' => 'Optional URL of the background image or video of this element, used for preloading. Empty (default) means: take the native Divi background of the element.',
                'elhoBackgroundType' => 'Type of that background media: image (default) | video.',
                'elhoBackgroundPreload' => 'on | off (default). Preload the background media of this element. Use only for media visible above the fold.',
                'elhoBackgroundPreconnect' => 'on | off (default). Add a preconnect hint for the host of the background media. Only useful for media on another domain; needs elhoBackgroundPreload on.',
                'elhoImageFetchpriority' => 'Only on divi/image: auto (default) | high | low. Sets the fetchpriority of the image.',
                'elhoImagePreload' => 'Only on divi/image: on | off (default). Preload this image; use for the largest image above the fold only.',
                'elhoImageLoading' => 'Only on divi/image: default | eager | lazy.',
            ],
        ];
    }
}

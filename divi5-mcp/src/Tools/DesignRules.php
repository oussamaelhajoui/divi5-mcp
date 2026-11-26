<?php
namespace Divi5Mcp\Tools;

/** The design rules of the authoring guide. Static text; the attribute paths were verified on a live Divi 5 site. */
final class DesignRules
{
    /** Divi's factory-default global colours; a site that only has these has not customised its globals. */
    const FACTORY_GLOBAL_COLORS = ['#2ea3f2', '#666666'];

    /**
     * @param string[] $globalColorValues the colour values of the site's Divi global colours
     * @return bool true when at least one differs from Divi's factory defaults
     */
    public static function globalsAreCustom(array $globalColorValues): bool
    {
        foreach ($globalColorValues as $value) {
            $value = strtolower(trim((string) $value));
            if ($value !== '' && !in_array($value, self::FACTORY_GLOBAL_COLORS, true)) {
                return true;
            }
        }
        return false;
    }

    public static function text(bool $globalsCustom = false): string
    {
        $colours = $globalsCustom
            ? 'Use the design system colours, and the Divi global colours of section 9 where they match (this site has customised them); do not introduce new hex values'
            : 'Use the design system colours (Divi global colours are still the factory defaults here, so do not point at them) and do not introduce new hex values';
        return strtr(<<<'TEXT'
A page that is valid but ugly is a failed page. Apply these rules to every section you build or change, unless the user explicitly asks otherwise. Values come from "This site's design system" below (get_design_system returns the same).
1. Full-bleed bands. Put backgrounds (colour, gradient, image) on the SECTION (module.decoration.background.desktop.value), never on a row or column, when the band should span the full width. Rows constrain the content width (design system content_width, for example module.decoration.sizing.desktop.value.maxWidth on the row); sections never do. A regular section is already full width; do not use divi/fullwidth-* modules (see S2). A hero is full width unless the user asks for a boxed layout: section (background colour + overlay gradient + image with blend "darken", all on the SECTION; height with module.decoration.sizing.desktop.value.height such as "70vh"; flex layout with justifyContent "center") > row > column > text module (H1 + intro) + button module. Call get_design_example (kind hero, two_column_cards or cta_band) for a complete, valid snippet built from this site's design system, and adapt it.
2. Readable text on photos and dark bands. Never place text on a bare photo: the section background needs the overlay: {"color": "<dark colour>", "gradient": {"enabled": "on", "stops": [{"position": "0", "color": "<dark colour as rgba, alpha 0.85>"}, {"position": "100", "color": "<same, alpha 0.65>"}], "length": "100%"}, "image": {"url": "<url from import_media>", "blend": "darken"}}. The text colour scheme module.advanced.text.text.desktop.value.color describes the BACKGROUND the text sits on, not the text:
   | value   | use it on                          | text is rendered |
   | "dark"  | dark colours and photos (overlay)  | LIGHT            |
   | "light" | white and light backgrounds        | DARK             |
   Getting it backwards makes text invisible: "dark" on a white section renders white text on white, which looks like a huge empty gap between sections ("light" on a dark photo gives dark, unreadable text). The server warns about both. When in doubt on a light section, omit the setting (the default renders dark text) and set explicit font colours: content.decoration.headingFont.h1.font.desktop.value.color and content.decoration.bodyFont.body.font.desktop.value.color from the design system. Set the scheme and explicit colours on every text module on a dark band.
3. Colour scheme. {COLOURS}, other than pure white (#ffffff) and black (#000000). Alternate light and tinted or dark sections for rhythm. Use one accent colour for calls to action.
4. Spacing. Set explicit section padding from the design system on EVERY section; do not leave Divi's defaults: module.decoration.spacing = {"desktop":{"value":{"padding":{"top":"80px","bottom":"80px"}}},"tablet":{"value":{"padding":{"top":"60px","bottom":"60px"}}},"phone":{"value":{"padding":{"top":"40px","bottom":"40px"}}}}. Give rows no extra top or bottom margin, and set their top and bottom padding to "0px" when the section carries the padding. Never add empty rows or spacer modules for whitespace. Keep the vertical rhythm the same between sections.
5. Typography. Heading and body family of the design system (plus its accent family only for display text), with its weights and type_scale for desktop, tablet and phone: always give headings tablet and phone sizes (see get_design_example). Body line-height 1.6-1.8. One H1 per page. Families must be real Google Fonts: Divi loads them by name.
6. Buttons. Divi's default button is an unstyled blue outline: style EVERY button from the design system. Styling only applies when button.decoration.button.desktop.value.enable is "on". Minimal attrs: {"button":{"decoration":{"button":{"desktop":{"value":{"enable":"on"}}},"background":{"desktop":{"value":{"color":"<accent>"}}},"font":{"font":{"desktop":{"value":{"color":"#ffffff","size":"16px","weight":"600"}}}},"border":{"desktop":{"value":{"styles":{"all":{"width":"0px","color":"rgba(0,0,0,0)"}},"radius":{"sync":"on","topLeft":"8px","topRight":"8px","bottomRight":"8px","bottomLeft":"8px"}}}}}}}. One primary button per section.
7. Layout. Constrain text width to roughly 60-75 characters per line. Use multi-column rows for features and services; cards in one row get the same structure and similar text length.
8. Mobile. Check that columns stack sensibly on a phone, and always provide phone values for paddings and font sizes.
9. Verify visually. After you build or change a page, call get_preview_link, open the link at desktop and at phone width, look at the page, and fix what is wrong (unreadable text, boxed bands, too much whitespace, broken stacking) before you report success.
TEXT
        , ['{COLOURS}' => $colours]);
    }
}

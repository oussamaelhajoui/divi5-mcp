<?php
namespace Divi5Mcp\Tools;

/** Static parts of the authoring guide: design attribute shapes verified on a live Divi 5 site. */
final class Cookbook
{
    /** @var array<string, array{0: string, 1: string}> key => [description, JSON snippet] */
    const SNIPPETS = [
        'background' => ['Section background (module.decoration.background.desktop.value): colour, gradient and image together or separately', '{"color":"#091744","gradient":{"enabled":"on","stops":[{"position":"0","color":"rgba(59,69,101,0.48)"},{"position":"100","color":"rgba(14,29,74,0.1)"}],"length":"100%"},"image":{"url":"https://example.com/wp-content/uploads/photo.webp","parallax":{"enabled":"on"},"blend":"darken"}}'],
        'spacing' => ['Spacing (module.decoration.spacing.desktop.value)', '{"padding":{"top":"80px","right":"0px","bottom":"80px","left":"0px"},"margin":{"top":"","bottom":"1vw"}}'],
        'sizing' => ['Sizing (module.decoration.sizing.desktop.value)', '{"height":"100vh","maxWidth":"80px","width":""}'],
        'layout' => ['Flex layout on section, row and column (module.decoration.layout.desktop.value)', '{"display":"flex","flexDirection":"column","justifyContent":"center","columnGap":"60px","rowGap":"0px","flexWrap":"nowrap"}'],
        'headingFont' => ['Text module heading font (content.decoration.headingFont.h2.font.desktop.value); body text is content.decoration.bodyFont.body.font.desktop.value', '{"family":"Rubik","weight":"700","size":"44px","lineHeight":"1.3em","letterSpacing":"1px","capitalization":"uppercase"}'],
        'fontTablet' => ['Responsive override of the same font (content.decoration.headingFont.h2.font.tablet)', '{"value":{"size":"34px"}}'],
        'textScheme' => ['Text orientation and colour scheme (module.advanced.text.text.desktop.value); color names the BACKGROUND: "dark" = dark background, light text; "light" = light background, dark text', '{"orientation":"center","color":"dark"}'],
        'radius' => ['Button border radius (button.decoration.border.desktop.value.radius)', '{"sync":"on","topLeft":"40px","topRight":"40px","bottomRight":"40px","bottomLeft":"40px"}'],
        'globalColor' => ['Reference to a global colour', '$variable({"type":"color","value":{"name":"gcid-primary-color","settings":{}}})$'],
    ];

    public static function text(): string
    {
        $text = "The shapes below are the desktop value (keys per device and state: section 5). These are examples, change the values.\n";
        foreach (self::SNIPPETS as $entry) {
            $text .= '- ' . $entry[0] . ': ' . $entry[1] . "\n";
        }
        $text .= "- Row and column structure: a row has module.advanced.flexColumnStructure.desktop.value (for example \"equal-columns_1\") and module.advanced.columnStructure.desktop.value (for example \"4_4\"). A column has module.advanced.type.desktop.value (\"4_4\", \"3_5\", \"2_5\") and module.decoration.sizing.desktop.value.flexType on a 24-unit grid (\"24_24\" is full width). For multi-column rows copy the row and column attributes from the examples of get_module_schema for divi/row and divi/column.\n"
            . "- Content field paths of any module: get_module_schema -> fields.\n";
        return $text;
    }
}

<?php
/**
 * Plugin Name: Fake Divi module API (integration tests)
 * Description: Stands in for Divi's ModuleRegistration class (get_module_settings, get_default_attrs) for the container
 *              modules of the fake Divi (accordion, icon list) and a few others, with the keys of the real module
 *              metadata: title, description, category, keywords, childrenName. Modules it does not know give null,
 *              like the missing class did before. The modules of another plugin (fake-third-party-modules.php)
 *              are answered from that file, and get_custom_metadata_folder knows them, like Divi's registry does.
 */
namespace ET\Builder\Packages\ModuleLibrary {
    if (!class_exists(__NAMESPACE__ . '\\ModuleRegistration')) {
        class ModuleRegistration
        {
            /** @return array<string, array<string, mixed>> */
            private static function settings(): array
            {
                return [
                    'divi/accordion' => ['title' => 'Accordion', 'category' => 'module', 'description' => 'Stack of collapsible question and answer panels.', 'keywords' => ['faq', 'questions'], 'childrenName' => ['divi/accordion-item']],
                    'divi/accordion-item' => ['title' => 'Accordion Item', 'category' => 'child-module', 'description' => 'One collapsible panel of an accordion.', 'keywords' => ['panel'], 'childrenName' => []],
                    'divi/icon-list' => ['title' => 'Icon List', 'category' => 'module', 'description' => 'List where every entry has its own icon: steps, checklists.', 'keywords' => ['steps', 'checklist'], 'childrenName' => ['divi/icon-list-item']],
                    'divi/icon-list-item' => ['title' => 'Icon List Item', 'category' => 'child-module', 'description' => 'One entry of an icon list.', 'keywords' => ['step'], 'childrenName' => []],
                    'divi/section' => ['title' => 'Section', 'category' => 'structure', 'description' => 'Top-level band.', 'keywords' => [], 'childrenName' => ['divi/row']],
                    'divi/row' => ['title' => 'Row', 'category' => 'structure', 'description' => 'Row.', 'keywords' => [], 'childrenName' => ['divi/column']],
                    'divi/column' => ['title' => 'Column', 'category' => 'structure', 'description' => 'Column.', 'keywords' => [], 'childrenName' => []],
                    'divi/text' => ['title' => 'Text', 'category' => 'module', 'description' => 'Body copy.', 'keywords' => [], 'childrenName' => []],
                    'divi/blurb' => ['title' => 'Blurb', 'category' => 'module', 'description' => 'Icon or image with a heading and text.', 'keywords' => ['feature'], 'childrenName' => []],
                ];
            }

            /** @return array<string, array<string, mixed>> */
            private static function defaults(): array
            {
                $label = static function (string $text): array {
                    return ['meta' => ['adminLabel' => ['desktop' => ['value' => $text]]]];
                };
                return [
                    'divi/accordion' => ['module' => $label('Accordion')],
                    'divi/accordion-item' => [
                        'module' => $label('Accordion Item') + ['advanced' => ['open' => ['desktop' => ['value' => 'off']]]],
                        'title' => ['decoration' => ['font' => ['font' => ['desktop' => ['value' => ['headingLevel' => 'h5']]]]]],
                    ],
                    'divi/icon-list' => ['module' => $label('Icon List')],
                    'divi/icon-list-item' => [
                        'module' => $label('Icon List Item'),
                        'icon' => ['innerContent' => ['desktop' => ['value' => ['unicode' => '&#x4e;', 'type' => 'divi', 'weight' => '400']]]],
                    ],
                ];
            }

            /** @return array<string, array> the invented module set of fake-third-party-modules.php, while it is switched on */
            private static function thirdParty(): array
            {
                return function_exists('it_fake_third_party_meta') ? \it_fake_third_party_meta() : [];
            }

            /** Like Divi: the metadata folder of a module that was registered by another plugin, else null. */
            public static function get_custom_metadata_folder($name)
            {
                $other = self::thirdParty();
                return isset($other[$name]['folder']) ? $other[$name]['folder'] : null;
            }

            public static function get_module_settings($name)
            {
                $all = self::settings();
                $extra = function_exists('it_fake_contact_form_meta') && \get_option('it_fake_contact_form') === 'on' ? \it_fake_contact_form_meta() : [];
                if (isset($extra[$name]['settings'])) {
                    return $extra[$name]['settings'];
                }
                $other = self::thirdParty();
                if (isset($other[$name]['settings'])) {
                    return $other[$name]['settings'];
                }
                return isset($all[$name]) ? $all[$name] : null;
            }

            public static function get_default_attrs($name)
            {
                $all = self::defaults();
                $extra = function_exists('it_fake_contact_form_meta') && \get_option('it_fake_contact_form') === 'on' ? \it_fake_contact_form_meta() : [];
                if (isset($extra[$name]['default_attrs'])) {
                    return $extra[$name]['default_attrs'];
                }
                $other = self::thirdParty();
                if (isset($other[$name]['default_attrs'])) {
                    return $other[$name]['default_attrs'];
                }
                return isset($all[$name]) ? $all[$name] : [];
            }
        }
    }
}

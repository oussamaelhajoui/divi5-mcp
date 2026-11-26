<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Design\DesignValues;
use Divi5Mcp\Design\DiviTokens;
use Divi5Mcp\Design\VariableRefs;
use Divi5Mcp\Variables\Reference;
use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Wp\DesignSystem;

/** Reading and setting this site's design system. */
final class DesignTools extends AbstractToolProvider
{
    public static function groups(): array
    {
        return ['site' => true];
    }

    public static function register(ToolRegistry $registry): void
    {
        $registry->register(new Tool(
            'get_design_system',
            'Returns this site\'s design system: colours (primary, secondary, accent, dark, light, text, muted), fonts (heading, body, optional accent, heading_weight, body_weight; Google Fonts by family name), type_scale (h1, h2, h3, body sizes per desktop, tablet, phone), section padding per device, content width, radius, button style and tone. Read it before you build or restyle a page and use these values everywhere instead of inventing your own. When nothing is configured yet, "configured" is false and "suggestion" holds a proposal derived from the colours and fonts that existing pages use most: it is only a suggestion, so confirm it with the site owner and then call set_design_system.',
            [],
            [],
            'site',
            Tool::RISK_READ,
            'edit_posts',
            [self::class, 'getDesignSystem']
        ));

        $registry->register(new Tool(
            'set_design_system',
            'Stores this site\'s design system. Only the keys you pass change (colours, fonts and button merge key by key; null removes a key); reset: true clears everything. Colours are hex (#rgb or #rrggbb) or rgb()/rgba(); lengths are CSS lengths such as "80px", "6vw" or "1.5rem". Ask the site owner before you change an existing design system.',
            [
                'colors' => ['type' => 'object', 'description' => 'Any of primary, secondary, accent, dark, light, text, muted: hex or rgb()/rgba() values. Accent is the call-to-action colour.'],
                'fonts' => ['type' => 'object', 'description' => 'heading, body and optional accent (a third family for display use): font family names that are real Google Fonts, for example {"heading": "Rubik", "body": "Lato"} (Divi loads Google Fonts by family name). heading_weight and body_weight: 100-900 in steps of 100, for example "700".'],
                'type_scale' => ['type' => 'object', 'description' => 'Font sizes per level h1, h2, h3, body, each {desktop, tablet, phone} as CSS lengths, for example {"h1": {"desktop": "56px", "tablet": "44px", "phone": "34px"}}. Levels merge device by device.'],
                'section_padding' => ['type' => 'object', 'description' => 'Vertical section padding per device: desktop, tablet, phone, for example {"desktop": "80px", "tablet": "60px", "phone": "40px"}.'],
                'content_width' => ['type' => 'string', 'description' => 'Maximum width of row content, for example "1200px".'],
                'radius' => ['type' => 'string', 'description' => 'Default corner radius, for example "8px".'],
                'button' => ['type' => 'object', 'description' => 'Button style: background and text_color (colours), radius and padding (CSS lengths, padding may be "14px 32px"), uppercase (true or false).'],
                'tone' => ['type' => 'string', 'description' => 'Tone of voice in free text, at most 300 characters.'],
                'use_divi_variables' => ['type' => 'boolean', 'description' => 'true (default once apply_design_system_to_divi has run): get_design_example and get_module_starter point colours and font families at the Divi variables; false: literal values.'],
                'reset' => ['type' => 'boolean', 'description' => 'true clears the whole design system.'],
            ],
            [],
            'site',
            Tool::RISK_WRITE,
            'manage_options',
            [self::class, 'setDesignSystem']
        ));
    }

    public static function getDesignSystem(array $args): array
    {
        $stored = DesignSystem::values();
        $ignored = DesignSystem::ignoredKeys();
        $divi = self::diviVariables();
        if (count($stored) > 0) {
            $out = ['configured' => true, 'design_system' => $stored, 'divi_variables' => $divi];
            if (count($ignored) > 0) {
                $out['ignored_invalid_keys'] = $ignored;
            }
            return $out;
        }
        $suggestion = DesignSystem::suggestion();
        return (count($ignored) > 0 ? ['ignored_invalid_keys' => $ignored] : []) + [
            'configured' => false,
            'design_system' => new \stdClass(),
            'suggestion' => $suggestion['design_system'],
            'suggestion_based_on' => $suggestion['based_on'],
            'note' => 'No design system is configured. "suggestion" is only a proposal derived from the colours and fonts that existing published pages use most (plus neutral spacing defaults); it is NOT stored. Confirm it with the site owner, adjust it, then call set_design_system.',
        ];
    }

    /**
     * The Divi variable id per role (apply_design_system_to_divi) and whether examples and starters use them.
     *
     * @return array{applied: bool, use_divi_variables: bool, roles: array|\stdClass, note: string}
     */
    private static function diviVariables(): array
    {
        $all = DesignSystem::stored();
        $map = VariableRefs::map($all);
        $roles = [];
        foreach ($map as $role => $id) {
            $roles[$role] = ['id' => $id, 'label' => isset(DiviTokens::ROLES[$role]) ? DiviTokens::ROLES[$role][1] : '', 'reference' => strpos($id, 'gcid-') === 0 ? Reference::color($id) : Reference::forGroup((string) DiviTokens::ROLES[$role][0], $id)];
        }
        return [
            'applied' => count($map) > 0,
            'missing_in_divi' => isset($all[VariableRefs::DROPPED_KEY]) ? array_values((array) $all[VariableRefs::DROPPED_KEY]) : [],
            'use_divi_variables' => VariableRefs::enabled($all),
            'roles' => count($roles) > 0 ? $roles : new \stdClass(),
            'note' => count($map) > 0
                ? 'The design system lives in Divi as variables and global colours (role => id). get_design_example and get_module_starter use these references for colours and font families. Call apply_design_system_to_divi again after set_design_system to update them.'
                : 'Not applied to Divi yet: call apply_design_system_to_divi (tool group design) so pages can point at Divi variables.',
        ];
    }

    public static function setDesignSystem(array $args): array
    {
        $valid = array_merge(DesignValues::keys(), ['reset']);
        $unknown = array_values(array_diff(array_map('strval', array_keys($args)), $valid));
        if (count($unknown) > 0) {
            throw new ToolException(sprintf('Unknown argument%s: %s. Valid: %s.', count($unknown) === 1 ? '' : 's', implode(', ', $unknown), implode(', ', $valid)));
        }

        $reset = false;
        if (array_key_exists('reset', $args) && $args['reset'] !== null) {
            $flag = filter_var($args['reset'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($flag === null) {
                throw new ToolException('"reset" must be true or false.');
            }
            $reset = $flag;
        }
        unset($args['reset']);

        if ($reset) {
            if (count($args) > 0) {
                throw new ToolException('"reset" clears the whole design system and cannot be combined with other keys. Call it on its own, then set the new values.');
            }
            DesignSystem::reset();
            return ['configured' => false, 'design_system' => new \stdClass(), 'message' => 'The design system was cleared.'];
        }
        if (count($args) === 0) {
            throw new ToolException('Nothing to change: pass at least one of ' . implode(', ', DesignValues::keys()) . ', or reset: true.');
        }

        try {
            $stored = DesignSystem::save($args);
        } catch (\InvalidArgumentException $e) {
            throw new ToolException($e->getMessage());
        }
        unset($stored[VariableRefs::MAP_KEY], $stored[VariableRefs::DROPPED_KEY]);
        $out = [
            'configured' => count($stored) > 0,
            'design_system' => count($stored) > 0 ? $stored : new \stdClass(),
        ];
        if (count(DesignSystem::diviMap()) > 0) {
            $out['next_step'] = 'The design system is synced to Divi variables: call apply_design_system_to_divi to update them too.';
        }
        return $out;
    }
}

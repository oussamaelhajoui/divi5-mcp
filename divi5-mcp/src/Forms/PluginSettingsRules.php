<?php
namespace Divi5Mcp\Forms;

use Divi5Mcp\Mcp\ToolException;

/**
 * The closed list of Gravity Forms plugin settings (Forms > Settings) the MCP reads and changes, with the WordPress
 * option each one is stored in. The licence key, the reCAPTCHA / Turnstile keys and every add-on key are not in the
 * list: they are only reported as configured true/false. Pure.
 */
final class PluginSettingsRules
{
    /** key => [option, kind, what it does, enum values]. Kinds: bool, inverted (option true = setting off), enum, currency. */
    const SETTINGS = [
        'currency' => ['rg_gforms_currency', 'currency', 'Currency of product and payment fields (ISO code, e.g. EUR).'],
        'output_css' => ['rg_gforms_disable_css', 'inverted', 'Load Gravity Forms\' own form CSS. Off only when the theme styles the forms itself.'],
        'default_theme' => ['rg_gforms_default_theme', 'enum', 'Default form theme for new embeds: gravity-theme (2.5) or orbital.', ['gravity-theme', 'orbital']],
        'html5' => ['rg_gforms_enable_html5', 'bool', 'HTML5 input types (email, tel, number, date) on the forms.'],
        'no_conflict_mode' => ['gform_enable_noconflict', 'bool', 'No-conflict mode: keeps other plugins\' scripts off the Gravity Forms admin pages.'],
        'toolbar_menu' => ['gform_enable_toolbar_menu', 'bool', 'The Forms menu in the WordPress admin bar.'],
        'logging' => ['gform_enable_logging', 'bool', 'Gravity Forms logging (for support; log files can hold submitted data, so switch it off again).'],
        'background_updates' => ['gform_enable_background_updates', 'bool', 'Automatic background updates of Gravity Forms.'],
        'data_collection' => ['rg_gforms_dataCollection', 'bool', 'Share usage data with Gravity Forms (telemetry).'],
        'akismet' => ['rg_gforms_enable_akismet', 'bool', 'Check submissions with Akismet (needs the Akismet plugin).'],
    ];

    /** @return string[] */
    public static function keys(): array
    {
        return array_keys(self::SETTINGS);
    }

    /**
     * The setting's value from the stored option.
     *
     * @param mixed $raw the option value, null when the option does not exist
     * @return bool|string|null null: never saved (Gravity Forms uses its own default)
     */
    public static function read(string $key, $raw)
    {
        if ($raw === null) {
            return null;
        }
        switch (self::SETTINGS[$key][1]) {
            case 'bool':
                return self::truthy($raw);
            case 'inverted':
                return !self::truthy($raw);
            default:
                return is_scalar($raw) ? (string) $raw : null;
        }
    }

    /** @param mixed $raw */
    private static function truthy($raw): bool
    {
        return !($raw === false || $raw === null || $raw === '' || $raw === '0' || $raw === 0 || $raw === 'false' || $raw === []);
    }

    /**
     * The option value to store for a validated setting value: "1" / "0" for switches ("0" and not false, so the option
     * exists afterwards and reads back the same), the text otherwise.
     *
     * @param bool|string $value
     */
    public static function store(string $key, $value): string
    {
        $kind = self::SETTINGS[$key][1];
        if ($kind === 'bool' || $kind === 'inverted') {
            return ($kind === 'inverted' ? !$value : (bool) $value) ? '1' : '0';
        }
        return (string) $value;
    }

    /**
     * @param mixed $changes {setting: value}
     * @param string[] $currencies valid currency codes, [] when unknown
     * @return array<string, bool|string>
     */
    public static function validate($changes, array $currencies = []): array
    {
        if (!is_array($changes) || $changes === []) {
            throw new ToolException('"changes" must be an object {setting: value}. Settings: ' . implode(', ', self::keys()) . '.');
        }
        $out = [];
        foreach ($changes as $key => $value) {
            $key = (string) $key;
            if (!isset(self::SETTINGS[$key])) {
                if (Secrets::isSecretKey($key) || stripos($key, 'captcha') !== false || stripos($key, 'turnstile') !== false) {
                    throw new ToolException(sprintf('"%s" cannot be set through the MCP: licence keys and reCAPTCHA / Turnstile keys are entered by the site owner in wp-admin > Forms > Settings.', $key));
                }
                throw new ToolException(sprintf('Unknown setting "%s". Settings: %s.', $key, implode(', ', self::keys())));
            }
            $spec = self::SETTINGS[$key];
            if ($spec[1] === 'bool' || $spec[1] === 'inverted') {
                if (!is_bool($value)) {
                    throw new ToolException(sprintf('%s must be true or false.', $key));
                }
                $out[$key] = $value;
            } elseif ($spec[1] === 'enum') {
                if (!in_array($value, $spec[3], true)) {
                    throw new ToolException(sprintf('%s must be one of: %s.', $key, implode(', ', $spec[3])));
                }
                $out[$key] = $value;
            } else {
                $code = is_string($value) ? strtoupper(trim($value)) : '';
                if (!preg_match('/^[A-Z]{3}$/', $code) || ($currencies !== [] && !in_array($code, $currencies, true))) {
                    throw new ToolException('currency must be a three-letter currency code Gravity Forms knows, e.g. EUR or USD.');
                }
                $out[$key] = $code;
            }
        }
        return $out;
    }

    /** @param array<string, mixed> $values */
    public static function hash(array $values): string
    {
        ksort($values);
        return substr(sha1((string) json_encode($values)), 0, 16);
    }
}

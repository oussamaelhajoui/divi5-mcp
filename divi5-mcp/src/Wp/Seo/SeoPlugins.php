<?php
namespace Divi5Mcp\Wp\Seo;

use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Seo\SeoPluginChoice;

/**
 * The one place that says which SEO plugin is active (All in One SEO, Yoast SEO or Rank Math), its version, whether
 * a paid edition is active and whether more than one is active. Detection looks at what each plugin defines when it
 * is loaded, so it also sees a plugin that was just activated. Never throws.
 */
final class SeoPlugins
{
    const RANKMATH_SETUP = 'Rank Math is active but its setup is not finished: until the owner opens wp-admin > Rank Math and either connects a Rank Math account or chooses "Skip", Rank Math prints nothing on the site and its SEO fields and settings cannot be read or written here. This is the owner\'s choice; it cannot be made through this connection.';

    /** @return array<string, array{version: ?string, premium: bool}> every active supported plugin */
    public static function active(): array
    {
        $out = [];
        try {
            if (AioseoBackend::available()) {
                $out[SeoPluginChoice::AIOSEO] = ['version' => AioseoBackend::version(), 'premium' => AioseoBackend::isPro()];
            }
            if (defined('WPSEO_VERSION') && class_exists('WPSEO_Options') && class_exists('WPSEO_Meta')) {
                $out[SeoPluginChoice::YOAST] = [
                    'version' => self::constant('WPSEO_VERSION'),
                    'premium' => defined('WPSEO_PREMIUM_FILE') || defined('WPSEO_PREMIUM_VERSION'),
                ];
            }
            if (defined('RANK_MATH_VERSION') && function_exists('rank_math') && class_exists('RankMath\Helper')) {
                $out[SeoPluginChoice::RANKMATH] = [
                    'version' => self::constant('RANK_MATH_VERSION'),
                    'premium' => defined('RANK_MATH_PRO_FILE') || defined('RANK_MATH_PRO_VERSION'),
                ];
            }
        } catch (\Throwable $e) {
            return $out;
        }
        return $out;
    }

    /** @return array{id: ?string, name: ?string, version: ?string, premium: bool, active: string[], conflict: bool, warning: ?string} */
    public static function detect(): array
    {
        return SeoPluginChoice::choose(self::active());
    }

    /** The seo_plugin field of the tool answers. @return array<string, mixed> */
    public static function field(): array
    {
        $field = SeoPluginChoice::field(self::detect());
        if ($field['id'] === SeoPluginChoice::RANKMATH && !self::rankMathReady()) {
            $field['setup_needed'] = self::RANKMATH_SETUP;
        }
        return $field;
    }

    /**
     * A freshly installed Rank Math loads nothing (no front-end output, no modules, no variables) until its welcome
     * screen is answered: an account is connected or "Skip" is chosen. That choice is the owner's.
     */
    public static function rankMathReady(): bool
    {
        try {
            return !method_exists('RankMath\\Helper', 'is_invalid_registration') || !\RankMath\Helper::is_invalid_registration();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Why the SEO tools cannot work now: no supported plugin, or the active one is not set up. */
    public static function missing(): string
    {
        return self::detect()['id'] === SeoPluginChoice::RANKMATH && !self::rankMathReady() ? self::RANKMATH_SETUP : SeoPluginChoice::MISSING;
    }

    public static function backend(): ?SeoBackend
    {
        switch (self::detect()['id']) {
            case SeoPluginChoice::AIOSEO:
                return new AioseoBackend();
            case SeoPluginChoice::YOAST:
                return new YoastBackend();
            case SeoPluginChoice::RANKMATH:
                return self::rankMathReady() ? new RankMathBackend() : null;
        }
        return null;
    }

    /** @throws ToolException when no supported SEO plugin is active, or the active one is not set up */
    public static function requireBackend(): SeoBackend
    {
        $backend = self::backend();
        if ($backend === null) {
            throw new ToolException(self::missing());
        }
        return $backend;
    }

    /** Name of the active plugin, or '' when there is none. */
    public static function name(): string
    {
        return (string) self::detect()['name'];
    }

    private static function constant(string $name): ?string
    {
        return defined($name) && is_scalar(constant($name)) && (string) constant($name) !== '' ? (string) constant($name) : null;
    }
}

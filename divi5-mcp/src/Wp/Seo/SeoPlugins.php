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
        return SeoPluginChoice::field(self::detect());
    }

    public static function backend(): ?SeoBackend
    {
        switch (self::detect()['id']) {
            case SeoPluginChoice::AIOSEO:
                return new AioseoBackend();
            case SeoPluginChoice::YOAST:
                return new YoastBackend();
        }
        return null;
    }

    /** @throws ToolException when no supported SEO plugin is active */
    public static function requireBackend(): SeoBackend
    {
        $backend = self::backend();
        if ($backend === null) {
            throw new ToolException(SeoPluginChoice::MISSING);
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

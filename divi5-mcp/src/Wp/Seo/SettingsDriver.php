<?php
namespace Divi5Mcp\Wp\Seo;

/**
 * The settings of one SEO plugin for get_seo_settings / set_seo_settings / restore_seo_settings (SeoSettings).
 * The catalogue (what may be changed) is pure (Seo\*SettingsCatalog); the driver reads and writes with the plugin's
 * own code.
 */
interface SettingsDriver
{
    /** @return array<string, array<string, mixed>> the catalogue, limited to settings the installed version has */
    public function catalog(): array;

    /** @return array<string, string> group id => where it is in the plugin's own screens */
    public function groups(): array;

    /** @return array<int, array{settings: string, reason: string}> */
    public function notSettable(): array;

    /**
     * @param array<string, array<string, mixed>> $catalog
     * @return array<string, mixed> setting => current value in the type of its definition
     */
    public function read(array $catalog): array;

    /**
     * A check that needs the site (does the image, page or user exist?). Returns the reason to refuse, or null.
     *
     * @param array<string, mixed> $def
     * @param mixed $value validated
     */
    public function refuse(string $key, array $def, $value): ?string;

    /**
     * Writes one setting with the plugin's own code. May throw.
     *
     * @param array<string, mixed> $def
     * @param mixed $value validated
     */
    public function write(string $key, array $def, $value): void;

    /**
     * Called once after the last write.
     *
     * @param string[] $keys the settings that were written
     */
    public function finish(array $keys): void;

    /** @return string[] notes for the read answer (what is not covered, what was not tested) */
    public function notes(): array;
}

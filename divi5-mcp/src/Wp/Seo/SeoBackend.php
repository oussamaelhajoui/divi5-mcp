<?php
namespace Divi5Mcp\Wp\Seo;

/**
 * What SeoStore (per-post fields) and SiteSeoService (site-wide fields) need from an SEO plugin. One implementation
 * per supported plugin; each uses that plugin's own API and storage. Methods may throw: the callers catch, log the
 * class name only, and answer with a plain sentence.
 */
interface SeoBackend
{
    /** SeoPluginChoice id. */
    public function id(): string;

    /**
     * set_seo fields this plugin has no equivalent of.
     *
     * @return array<string, string> field => reason
     */
    public function unsupported(): array;

    /** How many additional keyphrases the plugin accepts. */
    public function additionalMax(): int;

    /** Regular expression that finds a template variable of this plugin in a title or description. */
    public function variablePattern(): string;

    /**
     * Reads the SEO record of a post.
     *
     * @return array{fields: array<string, mixed>, existed: bool, raw: array<string, string>, writable: bool, context: array<string, mixed>}
     *         fields: the keys of SeoRecord::KEYS plus post_id, effective_title, effective_description and plugin
     *         extras; raw: fingerprint of stored data outside those keys; writable: false when the stored data could
     *         not be read safely; context: whatever save() and restore() need from the state before.
     */
    public function load(\WP_Post $post): array;

    /**
     * Writes the given fields (SeoRecord key => validated value) and nothing else.
     *
     * @param array<string, mixed> $changes
     * @param array<string, mixed> $before load() from before the write
     * @return bool true when the plugin signalled a failure; the read-back decides what was stored
     */
    public function save(\WP_Post $post, array $changes, array $before): bool;

    /**
     * Puts fields that changed although nobody asked for it back to their value in $expectedRecord.
     *
     * @param array<string, mixed> $expectedRecord the record before the write with the caller's fields applied
     * @param string[] $keys
     * @param array<string, mixed> $before
     */
    public function restore(\WP_Post $post, array $expectedRecord, array $keys, array $before): void;

    /**
     * Notes for the set_seo answer about plugin-specific side effects.
     *
     * @param string[] $given
     * @param array<string, mixed> $args
     * @param array<string, mixed> $before
     * @param array<string, mixed> $final
     * @return string[]
     */
    public function notes(array $given, array $args, array $before, array $final): array;

    /** @return string[] friendly social profile keys set_site_seo accepts for this plugin */
    public function socialKeys(): array;

    /**
     * Site-wide values. home_title and home_description are only read here when the front page shows the latest
     * posts; for a static front page they are that page's own SEO fields.
     *
     * @param array{mode: string, post_id: int} $front
     * @return array<string, mixed> home_title, home_description, organization_name, organization_logo_url,
     *         social_profiles (friendly => URL), default_social_image_url, sitemap_enabled (?bool), chains
     *         (field => where it is stored / whether it could be read), note, and optionally warnings (list of
     *         sentences about a setup that keeps the plugin from outputting these values)
     */
    public function siteRead(array $front): array;

    /**
     * Writes site-wide values and reads them back.
     *
     * @param array<string, mixed> $values home_title, home_description (posts mode only), organization_name,
     *        organization_logo_url, default_social_image_url, social_profiles
     * @param array{mode: string, post_id: int} $front
     * @return array{saved: string[], verified: string[], not_verified: array<int, array{field: string, hint: string}>}
     */
    public function siteWrite(array $values, array $front): array;

    /**
     * Texts for the audits, naming this plugin's own screens.
     *
     * @return array<string, string> title_screen (where title and description templates live), sitemap_fix (how to
     *         switch the XML sitemap on), settings_screen
     */
    public function screens(): array;
}

<?php
namespace Divi5Mcp\Tools;

use Divi5Mcp\Mcp\Tool;
use Divi5Mcp\Mcp\ToolException;
use Divi5Mcp\Mcp\ToolRegistry;
use Divi5Mcp\Seo\LocalBusinessSchema;
use Divi5Mcp\Wp\AioseoOptions;
use Divi5Mcp\Wp\LocalBusinessStore;
use Divi5Mcp\Wp\SeoStore;
use Divi5Mcp\Wp\Settings;
use Divi5Mcp\Wp\SiteSeoService;

/** Local business profile (LocalBusiness schema) and site-wide All in One SEO settings (group "seo"). */
final class LocalSeoTools extends AbstractToolProvider
{
    public static function groups(): array
    {
        return ['seo' => true];
    }

    public static function guideSections(): array
    {
        if (!Settings::groupEnabled('seo')) {
            return [];
        }
        return [[
            'id' => 'local_seo',
            'title' => '',
            'order' => 1120,
            'text' => "- Local SEO: set_business_profile {name, type, street, postal_code, city, country, phone, opening_hours, geo, area_served, same_as, ...} stores the NAP data once; the LocalBusiness JSON-LD node is added to the front page (pages: \"all\" for every page) next to the All in One SEO graph, and skipped when the paid Local Business add-on is active. get_business_profile shows the node. Use the same phone and address as visible text on the front and contact page.\n"
                . "- Site-wide: get_site_seo / set_site_seo (home title and description, organization name and logo, social profiles, default social image) with read-back; some option chains are unverified and reported as not_verified. audit_site_seo checks profile, NAP consistency, front page title and description, social image, sitemap, indexing and site icon, each with a fix. Every write has a snapshot: restore_business_profile / restore_site_seo {index}.\n",
        ]];
    }

    public static function register(ToolRegistry $registry): void
    {
        $registry->register(new Tool(
            'get_business_profile',
            'Reads the local business profile stored by this plugin (name, type, address, phone, opening hours, ...), what is still missing for a complete profile, the LocalBusiness schema node that is output, and the snapshot history. Use before set_business_profile.',
            [],
            [],
            'seo',
            Tool::RISK_READ,
            'edit_posts',
            [self::class, 'getProfile']
        ));
        $registry->register(new Tool(
            'set_business_profile',
            'Stores the local business profile used for ONE schema.org LocalBusiness JSON-LD node (added to the All in One SEO graph, or printed on its own when that plugin is absent). Fields you leave out stay; an empty string, empty list or 0 clears a field. name and type are required for the first save. type is one of: ' . implode(', ', LocalBusinessSchema::TYPES) . '. country is ISO 3166-1 alpha-2 (NL). opening_hours: [{days: ["Monday","Tuesday"], opens: "08:00", closes: "17:00"}]. pages: "front" (default) or "all". The answer says what changed; the previous state is kept (restore_business_profile). Needs manage_options. Does not touch the paid All in One SEO Local Business add-on: when that is active no second node is added.',
            [
                'name' => ['type' => 'string', 'description' => 'Business name.'],
                'type' => ['type' => 'string', 'enum' => LocalBusinessSchema::TYPES, 'description' => 'schema.org LocalBusiness subtype.'],
                'street' => ['type' => 'string'],
                'postal_code' => ['type' => 'string'],
                'city' => ['type' => 'string'],
                'region' => ['type' => 'string'],
                'country' => ['type' => 'string', 'description' => 'ISO 3166-1 alpha-2, for example NL.'],
                'phone' => ['type' => 'string'],
                'email' => ['type' => 'string'],
                'url' => ['type' => 'string', 'description' => 'Business URL; defaults to the site URL.'],
                'geo' => ['type' => 'object', 'description' => '{lat, lng}; {} clears it.', 'properties' => ['lat' => ['type' => 'number'], 'lng' => ['type' => 'number']]],
                'opening_hours' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'List of {days, opens, closes} (English day names, HH:MM).'],
                'area_served' => ['type' => 'array', 'items' => ['type' => 'string']],
                'price_range' => ['type' => 'string', 'description' => 'For example "€€".'],
                'same_as' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Profile URLs.'],
                'image_id' => ['type' => 'integer', 'description' => 'Media library image ID.'],
                'pages' => ['type' => 'string', 'enum' => LocalBusinessSchema::PAGES, 'description' => 'Where the node is output.'],
            ],
            [],
            'seo',
            Tool::RISK_WRITE,
            'manage_options',
            [self::class, 'setProfile']
        ));
        $registry->register(new Tool(
            'restore_business_profile',
            'Restores an earlier state of the business profile from the history of 10 (index 0 = the most recent earlier state; see get_business_profile). The state before the restore is kept too. Needs manage_options.',
            ['index' => ['type' => 'integer', 'description' => 'History index, default 0.']],
            [],
            'seo',
            Tool::RISK_WRITE,
            'manage_options',
            [self::class, 'restoreProfile']
        ));
        $registry->register(new Tool(
            'get_site_seo',
            'Reads site-wide All in One SEO settings: home page title and description (of the front page when it is a static page, else the site-wide format), organization name and logo, social profile URLs, default social image, sitemap on/off. The chains field says which values could be read (some option names are unverified for this plugin version). Needs All in One SEO.',
            [],
            [],
            'seo',
            Tool::RISK_READ,
            'edit_posts',
            [self::class, 'getSite']
        ));
        $registry->register(new Tool(
            'set_site_seo',
            'Writes site-wide All in One SEO settings and reads every value back from the stored option. Fields: home_title, home_description, organization_name, organization_logo_id (media image ID, 0 clears), social_profiles ({facebook, twitter, instagram, tiktok, pinterest, youtube, linkedin, tumblr, yelp, soundcloud, wikipedia, myspace, google_places, wordpress, bluesky, threads}: URL or "" to clear), default_social_image_id. The answer has saved, verified and not_verified (fields written through an option chain that could not be confirmed, with a hint). The previous values are kept: restore_site_seo. Needs manage_options and All in One SEO.',
            [
                'home_title' => ['type' => 'string'],
                'home_description' => ['type' => 'string'],
                'organization_name' => ['type' => 'string'],
                'organization_logo_id' => ['type' => 'integer'],
                'social_profiles' => ['type' => 'object'],
                'default_social_image_id' => ['type' => 'integer'],
            ],
            [],
            'seo',
            Tool::RISK_WRITE,
            'manage_options',
            [self::class, 'setSite']
        ));
        $registry->register(new Tool(
            'restore_site_seo',
            'Restores the values changed by an earlier set_site_seo (history of 10; index 0 = the most recent earlier state). Needs manage_options and All in One SEO.',
            ['index' => ['type' => 'integer', 'description' => 'History index, default 0.']],
            [],
            'seo',
            Tool::RISK_WRITE,
            'manage_options',
            [self::class, 'restoreSite']
        ));
        $registry->register(new Tool(
            'audit_site_seo',
            'Audits the site-wide SEO basics: business profile present and complete, LocalBusiness schema output, phone and postal code of the profile found in the front and contact page text, front page title and description, default social image, XML sitemap, search engine visibility (blog_public) and site icon. Each check has id, status (pass, warn, fail, skipped), message and fix (naming the tool). Read-only.',
            [],
            [],
            'seo',
            Tool::RISK_READ,
            'edit_posts',
            [self::class, 'auditSite']
        ));
    }

    public static function getProfile(array $args): array
    {
        return LocalBusinessStore::view();
    }

    public static function setProfile(array $args): array
    {
        return LocalBusinessStore::set($args);
    }

    public static function restoreProfile(array $args): array
    {
        return LocalBusinessStore::restore(ContentTools::intArg($args, 'index', 0));
    }

    public static function getSite(array $args): array
    {
        if (!AioseoOptions::available()) {
            throw new ToolException(SeoStore::MISSING);
        }
        return SiteSeoService::get();
    }

    public static function setSite(array $args): array
    {
        return SiteSeoService::set($args);
    }

    public static function restoreSite(array $args): array
    {
        return SiteSeoService::restore(ContentTools::intArg($args, 'index', 0));
    }

    public static function auditSite(array $args): array
    {
        return SiteSeoService::audit();
    }
}

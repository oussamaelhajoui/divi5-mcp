<?php
namespace Divi5Mcp\Seo;

use Divi5Mcp\Seo\SettingsCatalog as C;

/**
 * The closed list of Rank Math (free) settings that set_seo_settings may change, grouped like Rank Math's own
 * screens, checked against Rank Math 1.0.283 (options rank-math-options-general, -titles, -sitemap and the module
 * list). Every key is Rank Math's own field id; a module switch is "module_<module id>". Besides the keys of
 * SettingsCatalog a definition has: opt (general, titles, sitemap or module), field (Rank Math's field type, which
 * decides how it sanitizes), def (the value Rank Math uses while nothing is stored) and optionally module (the
 * module the setting belongs to; it is only listed while that module is on). Pure.
 */
final class RankMathSettingsCatalog
{
    const GROUPS = [
        'modules' => 'Rank Math > Dashboard > Modules',
        'links' => 'Rank Math > General Settings > Links',
        'breadcrumbs' => 'Rank Math > General Settings > Breadcrumbs',
        'images' => 'Rank Math > General Settings > Images (module Image SEO)',
        'webmaster_tools' => 'Rank Math > General Settings > Webmaster Tools (verification codes)',
        'others' => 'Rank Math > General Settings > Others',
        'redirections' => 'Rank Math > General Settings > Redirections (module Redirections; the redirects themselves: list_seo_redirects)',
        '404_monitor' => 'Rank Math > General Settings > 404 Monitor (module 404 Monitor)',
        'llms_txt' => 'Rank Math > General Settings > Edit llms.txt (module LLMS Txt)',
        'global_meta' => 'Rank Math > Titles & Meta > Global Meta',
        'local_seo' => 'Rank Math > Titles & Meta > Local SEO',
        'social_meta' => 'Rank Math > Titles & Meta > Social Meta',
        'homepage' => 'Rank Math > Titles & Meta > Homepage (used when the front page shows the latest posts; a static front page uses that page\'s own fields: set_seo / set_site_seo)',
        'post_types' => 'Rank Math > Titles & Meta > Post Types',
        'taxonomies' => 'Rank Math > Titles & Meta > Taxonomies',
        'misc_pages' => 'Rank Math > Titles & Meta > Authors and Misc Pages',
        'sitemap' => 'Rank Math > Sitemap Settings (module Sitemap)',
    ];

    /** module id => [what it does, recommended (null = depends), reason] */
    const MODULES = [
        'sitemap' => ['XML sitemaps (sitemap_index.xml).', true, 'Search engines find every page through the sitemap; submit sitemap_index.xml in Google Search Console.'],
        'rich-snippet' => ['Schema (structured data) per page.', true, 'The schema graph of the site; the LocalBusiness and per-page structured data of this plugin sit next to it.'],
        'local-seo' => ['Local SEO: the business data (address, phone, opening hours) in the schema.', null, 'Use either this module or this plugin\'s business profile (set_business_profile) for the LocalBusiness data, not both: two LocalBusiness nodes confuse search engines.'],
        'redirections' => ['Redirections: redirect old URLs (list_seo_redirects, save_seo_redirect).', true, 'Needed whenever a page is renamed or removed, so visitors and search engines do not land on a 404.'],
        '404-monitor' => ['404 Monitor: logs the URLs visitors could not find.', null, 'Useful for some weeks after a redesign to find broken links; it writes to the database on every 404.'],
        'link-counter' => ['Link Counter: counts internal and external links per page.', true, 'Shows which pages lack internal links.'],
        'image-seo' => ['Image SEO: adds missing alt and title attributes to images automatically.', false, 'Write real alt texts per image (audit_seo checks them); generated ones repeat the file name.'],
        'seo-analysis' => ['SEO Analyzer: Rank Math\'s own site check in wp-admin.', null, 'Only a screen in wp-admin; either value is fine.'],
        'instant-indexing' => ['Instant Indexing (IndexNow): tells Bing and Yandex about changed pages.', null, 'Harmless and useful for Bing; its API key is managed in wp-admin.'],
        'llms-txt' => ['LLMS Txt: lets Rank Math generate /llms.txt.', null, 'Use either Rank Math\'s llms.txt or this plugin\'s (set_site_file / generate_llms_txt), not both; list_site_files shows who serves the file.'],
        'role-manager' => ['Role Manager: which WordPress roles may use which Rank Math screens.', null, 'Only needed with several editors; the rights themselves are set in wp-admin.'],
        'woocommerce' => ['WooCommerce SEO (needs WooCommerce).', null, 'Only for a shop.'],
        'acf' => ['ACF: lets the editor analysis read Advanced Custom Fields (needs ACF).', null, 'Only when the site uses ACF.'],
        'bbpress' => ['bbPress SEO (needs bbPress).', null, 'Only for a forum.'],
        'buddypress' => ['BuddyPress SEO (needs BuddyPress).', null, 'Only for a community site.'],
        'web-stories' => ['Google Web Stories SEO (needs the Web Stories plugin).', null, 'Only when the site publishes Web Stories.'],
        'amp' => ['AMP support (needs an AMP plugin).', null, 'Only when the site serves AMP pages.'],
    ];

    const ROBOTS = ['index', 'noindex', 'nofollow', 'noarchive', 'noimageindex', 'nosnippet'];
    const RICH_SNIPPETS = ['off', 'article', 'book', 'course', 'event', 'jobposting', 'music', 'product', 'recipe', 'restaurant', 'video', 'person', 'service', 'software'];
    const VARIABLES = 'Rank Math variables such as %title%, %sitename%, %sep%, %page%, %excerpt%, %term% are allowed.';

    /**
     * @param array<string, array{label?: string, archive?: bool, taxonomies?: string[]}> $postTypes accessible post types
     * @param array<string, array{label?: string}> $taxonomies accessible taxonomies
     * @return array<string, array<string, mixed>> key => definition
     */
    public static function build(array $postTypes, array $taxonomies): array
    {
        $c = [];
        $add = static function (string $group, string $opt, string $key, string $type, $default, string $what, array $more = []) use (&$c): void {
            $fields = [C::BOOL => 'toggle', C::TEXT => 'text', C::TEXTAREA => 'textarea', C::URL => 'text', C::INT => 'number', C::ENUM => 'select', C::ID => 'number', C::LIST => 'checkboxlist', C::URL_LIST => 'textarea', C::HANDLE => 'text', C::CODE => 'text'];
            $c[$key] = ['group' => $group, 'type' => $type, 'what' => $what, 'opt' => $opt, 'field' => $fields[$type], 'def' => $default] + $more;
        };
        $rec = static function ($value, string $why): array {
            return ['rec' => $value, 'why' => $why];
        };
        $why = static function (string $why): array {
            return ['why' => $why];
        };
        $robots = ['allowed' => self::ROBOTS, 'exclusive' => [['index', 'noindex']], 'risk' => C::RISK_HIDES];

        // ------------------------------------------------------------------ modules
        foreach (self::MODULES as $id => $row) {
            $c['module_' . $id] = ['group' => 'modules', 'type' => C::BOOL, 'what' => 'Module ' . $row[0], 'opt' => 'module', 'field' => 'module', 'def' => false, 'module_id' => $id]
                + ($row[1] === null ? $why($row[2]) : $rec($row[1], $row[2]));
        }

        // ------------------------------------------------------------------ general: links
        $g = 'links';
        $add($g, 'general', 'strip_category_base', C::BOOL, false, 'Removes /category/ from category URLs.', ['risk' => C::RISK_URLS] + $rec(false, 'It changes the URL of every category archive; only on a new site, and never without redirects.'));
        $add($g, 'general', 'attachment_redirect_urls', C::BOOL, true, 'Redirects attachment pages to the post they belong to.', $rec(true, 'Attachment pages are empty pages with one image; they waste crawl budget.'));
        $add($g, 'general', 'attachment_redirect_default', C::URL, '', 'Where attachment pages without a parent post redirect to (empty = no redirect).', $why('The home page URL.'));
        $add($g, 'general', 'nofollow_external_links', C::BOOL, false, 'Adds rel="nofollow" to every external link in the content.', $rec(false, 'Links to suppliers, partners and sources should count; nofollow on everything looks unnatural.'));
        $add($g, 'general', 'nofollow_image_links', C::BOOL, false, 'Adds rel="nofollow" to links that point to image files.', $rec(false, 'Not needed.'));
        $add($g, 'general', 'new_window_external_links', C::BOOL, true, 'Opens external links in a new tab.', $why('A matter of taste; either value is fine.'));

        // ------------------------------------------------------------------ general: breadcrumbs
        $g = 'breadcrumbs';
        $add($g, 'general', 'breadcrumbs', C::BOOL, false, 'Enables the Rank Math breadcrumbs function and shortcode [rank_math_breadcrumb].', $why('Divi does not print them by itself: they need the shortcode or the Rank Math Breadcrumbs block in the layout.'));
        $add($g, 'general', 'breadcrumbs_separator', C::TEXT, '-', 'Separator between breadcrumbs.', $why('A matter of taste.') + ['max' => 20]);
        $add($g, 'general', 'breadcrumbs_home', C::BOOL, true, 'Shows the home page as the first crumb.', $rec(true, 'Visitors expect the path to start at the home page.'));
        $add($g, 'general', 'breadcrumbs_home_label', C::TEXT, 'Home', 'Label of the home page crumb.', $why('"Home" in the language of the site.') + ['max' => 100]);
        $add($g, 'general', 'breadcrumbs_home_link', C::URL, '', 'Link of the home page crumb (empty = the home page).', $why('Usually empty.'));
        $add($g, 'general', 'breadcrumbs_prefix', C::TEXT, '', 'Text before the breadcrumb path.', $why('Usually empty.') + ['max' => 100]);
        $add($g, 'general', 'breadcrumbs_archive_format', C::TEXT, 'Archives for %s', 'Format of archive crumbs (%s = the archive name).', $why('In the language of the site.') + ['max' => 100]);
        $add($g, 'general', 'breadcrumbs_search_format', C::TEXT, 'Results for %s', 'Format of the search results crumb (%s = the search term).', $why('In the language of the site.') + ['max' => 100]);
        $add($g, 'general', 'breadcrumbs_404_label', C::TEXT, '404 Error: page not found', 'Label of the crumb on the "page not found" page.', $why('In the language of the site.') + ['max' => 100]);
        $add($g, 'general', 'breadcrumbs_remove_post_title', C::BOOL, false, 'Hides the title of the current page in the breadcrumbs.', $why('Cosmetic.'));
        $add($g, 'general', 'breadcrumbs_ancestor_categories', C::BOOL, false, 'Shows the parent categories of a category in the breadcrumbs.', $why('Only with nested categories.'));
        $add($g, 'general', 'breadcrumbs_hide_taxonomy_name', C::BOOL, false, 'Hides the taxonomy name in the breadcrumbs of taxonomy archives.', $why('Cosmetic.'));
        $add($g, 'general', 'breadcrumbs_blog_page', C::BOOL, false, 'Shows the blog page in the breadcrumbs of posts (when a static page is the posts page).', $why('true when the site has a blog page.'));

        // ------------------------------------------------------------------ general: images (module image-seo)
        $g = 'images';
        $m = ['module' => 'image-seo'];
        $add($g, 'general', 'add_img_alt', C::BOOL, false, 'Adds an alt attribute to images that have none, from the format below.', $m + $rec(false, 'Write real alt texts per image; generated ones repeat the file name.'));
        $add($g, 'general', 'img_alt_format', C::TEXT, '%filename%', 'Format of the generated alt attribute.', $m + $why('Only matters when add_img_alt is on.') + ['max' => 200]);
        $add($g, 'general', 'add_img_title', C::BOOL, false, 'Adds a title attribute to images that have none, from the format below.', $m + $rec(false, 'Title attributes on images add nothing for search engines.'));
        $add($g, 'general', 'img_title_format', C::TEXT, '%title% %count(title)%', 'Format of the generated title attribute.', $m + $why('Only matters when add_img_title is on.') + ['max' => 200]);

        // ------------------------------------------------------------------ general: webmaster tools
        $g = 'webmaster_tools';
        foreach (['google_verify' => 'Google Search Console', 'bing_verify' => 'Bing Webmaster Tools', 'baidu_verify' => 'Baidu', 'yandex_verify' => 'Yandex', 'pinterest_verify' => 'Pinterest', 'norton_verify' => 'Norton Safe Web'] as $key => $service) {
            $add($g, 'general', $key, C::CODE, '', $service . ' verification code; Rank Math prints it as a meta tag on the home page. Not a secret.', $why($key === 'google_verify' ? 'Set it when the site is verified in Search Console with the HTML tag method (a DNS verification needs no code).' : 'Only when the site uses ' . $service . '.'));
        }

        // ------------------------------------------------------------------ general: others
        $g = 'others';
        $add($g, 'general', 'headless_support', C::BOOL, false, 'REST endpoint that returns the SEO head of a URL (for headless sites).', $rec(false, 'Only needed for a headless front end.'));
        $add($g, 'general', 'frontend_seo_score', C::BOOL, false, 'Shows the Rank Math SEO score to visitors on the front end.', $rec(false, 'A score badge means nothing to customers.'));
        $add($g, 'general', 'rss_before_content', C::TEXTAREA, '', 'Content put before each post in the RSS feed. Variables: %AUTHORLINK%, %POSTLINK%, %BLOGLINK%, %BLOGDESCLINK%.', $why('Optional.') + ['max' => 1000]);
        $add($g, 'general', 'rss_after_content', C::TEXTAREA, '', 'Content put after each post in the RSS feed (same variables).', $why('For example "The post %POSTLINK% appeared first on %BLOGLINK%.": it tells scrapers and readers where the text comes from.') + ['max' => 1000]);

        // ------------------------------------------------------------------ general: redirections (module)
        $g = 'redirections';
        $m = ['module' => 'redirections'];
        $add($g, 'general', 'redirections_header_code', C::ENUM, '301', 'Default type of a new redirect.', $m + ['allowed' => ['301', '302', '307', '410', '451']] + $rec('301', 'A moved page is moved for good: 301 passes its ranking on.'));
        $add($g, 'general', 'redirections_fallback', C::ENUM, 'default', 'What happens with a URL that does not exist: default (the 404 page), homepage (redirect to the home page) or custom (redirect to redirections_custom_url).', $m + ['allowed' => ['default', 'homepage', 'custom']] + $rec('default', 'Redirecting every 404 to the home page hides broken links and is treated as a soft 404 by Google.'));
        $add($g, 'general', 'redirections_custom_url', C::URL, '', 'Target of the custom fallback.', $m + $why('Only matters when redirections_fallback is custom.'));
        $add($g, 'general', 'redirections_post_redirect', C::BOOL, false, 'Creates a redirect automatically when the slug of a published post or page changes.', $m + $rec(true, 'Old links and search results keep working after a URL change.'));
        $add($g, 'general', 'redirections_debug', C::BOOL, false, 'Shows administrators a debug screen instead of redirecting.', $m + $rec(false, 'Only while looking for a wrong redirect.'));

        // ------------------------------------------------------------------ general: 404 monitor (module)
        $g = '404_monitor';
        $m = ['module' => '404-monitor'];
        $add($g, 'general', '404_monitor_mode', C::ENUM, 'simple', 'simple logs the URL and the time; advanced also logs the referrer and user agent.', $m + ['allowed' => ['simple', 'advanced']] + $rec('simple', 'Enough to find broken links; less data about visitors is stored.'));
        $add($g, 'general', '404_monitor_limit', C::INT, 100, 'Maximum number of log rows.', $m + ['min' => 1, 'max' => 10000] + $why('100 is enough.'));
        $add($g, 'general', '404_monitor_ignore_query_parameters', C::BOOL, false, 'Logs URLs without their query string.', $m + $rec(true, 'Keeps the log free of tracking parameters.'));

        // ------------------------------------------------------------------ general: llms.txt (module)
        $g = 'llms_txt';
        $m = ['module' => 'llms-txt'];
        $types = array_values(array_diff(array_keys($postTypes), ['attachment']));
        if ($types !== []) {
            $add($g, 'general', 'llms_post_types', C::LIST, $types, 'Post types listed in llms.txt.', $m + ['allowed' => $types] + $why('The types with the pages customers should find: page, and post when there is a blog.'));
        }
        if ($taxonomies !== []) {
            $add($g, 'general', 'llms_taxonomies', C::LIST, [], 'Taxonomies listed in llms.txt.', $m + ['allowed' => array_keys($taxonomies)] + $why('Usually none.'));
        }
        $add($g, 'general', 'llms_limit', C::INT, 50, 'Maximum number of links per post type in llms.txt.', $m + ['min' => 1, 'max' => 1000] + $why('50 is fine for a business site.'));
        $add($g, 'general', 'llms_extra_content', C::TEXTAREA, '', 'Extra text added to llms.txt.', $m + $why('Optional: one paragraph on what the business does and where.') + ['max' => 5000]);

        // ------------------------------------------------------------------ titles: global meta
        $g = 'global_meta';
        $add($g, 'titles', 'robots_global', C::LIST, ['index'], 'Robots meta for the whole site, used where nothing more specific is set.', $robots + $rec(['index'], 'The site must be indexable.'));
        $add($g, 'titles', 'noindex_empty_taxonomies', C::BOOL, true, 'Keeps category and tag archives without posts out of the search results.', $rec(true, 'Empty pages should not be indexed.'));
        $add($g, 'titles', 'title_separator', C::TEXT, '-', 'Title separator (%sep%).', $why('A matter of taste; "-" and "|" are the usual ones.') + ['max' => 10]);
        $add($g, 'titles', 'capitalize_titles', C::BOOL, false, 'Capitalizes the first letter of every word in titles.', $rec(false, 'Wrong for Dutch and most other languages.'));
        $add($g, 'titles', 'open_graph_image_id', C::ID, 0, 'Default social image: used for sharing when a page has none of its own (media library image ID).', ['kind' => 'image', 'pair' => 'open_graph_image'] + $why('Set an image of 1200 x 630 px with the logo or a photo of the business (import_media).'));
        $add($g, 'titles', 'twitter_card_type', C::ENUM, 'summary_large_image', 'X (Twitter) card type.', ['allowed' => ['summary_large_image', 'summary_card']] + $rec('summary_large_image', 'The large image gets more attention.'));

        // ------------------------------------------------------------------ titles: local seo
        $g = 'local_seo';
        $m = ['module' => 'local-seo'];
        $add($g, 'titles', 'knowledgegraph_type', C::ENUM, 'person', 'Whether the site represents a person or an organization (schema).', ['allowed' => ['person', 'company']] + $rec('company', 'A local business is an organization.'));
        $add($g, 'titles', 'website_name', C::TEXT, '', 'Website name in the schema (WebSite), which search engines use as the site name in the results.', $why('The business name as customers know it.') + ['max' => 200]);
        $add($g, 'titles', 'website_alternate_name', C::TEXT, '', 'Alternate website name (an abbreviation or other name).', $why('Only when the business has a second well-known name.') + ['max' => 200]);
        $add($g, 'titles', 'knowledgegraph_name', C::TEXT, '', 'Name of the person or organization in the schema (also set_site_seo organization_name).', $why('The official business name, the same as on the Google Business Profile.') + ['max' => 200]);
        $add($g, 'titles', 'knowledgegraph_logo_id', C::ID, 0, 'Logo of the organization (media library image ID; also set_site_seo organization_logo_id).', ['kind' => 'image', 'pair' => 'knowledgegraph_logo'] + $why('A square or wide logo of at least 112 x 112 px.'));
        $add($g, 'titles', 'url', C::URL, '', 'URL of the organization in the schema.', $why('The home page URL.'));
        $add($g, 'titles', 'email', C::TEXT, '', 'Public e-mail address of the business (schema and the contact shortcode).', $m + $why('The public contact address shown on the site.') + ['max' => 200]);
        $add($g, 'titles', 'phone', C::TEXT, '', 'Public phone number of the business (schema and the contact shortcode).', $m + $why('The same number as on the site and the Google Business Profile.') + ['max' => 60]);
        $add($g, 'titles', 'organization_description', C::TEXTAREA, '', 'Description of the organization in the schema.', $m + $why('One or two sentences on what the business does and where.') + ['max' => 1000]);
        $add($g, 'titles', 'local_business_type', C::TEXT, 'Organization', 'schema.org type of the business, for example LocalBusiness, Plumber, Electrician, Restaurant, Dentist.', $m + $why('The most specific schema.org LocalBusiness subtype that fits.') + ['max' => 60]);
        $add($g, 'titles', 'local_address_format', C::TEXTAREA, '{address} {locality}, {region} {postalcode}', 'Format of the address in the contact shortcode. Variables: {address}, {locality}, {region}, {postalcode}, {country}.', $m + $why('The usual order of an address in the country of the business.') + ['max' => 300]);
        $add($g, 'titles', 'price_range', C::TEXT, '', 'Price range in the schema, for example €€.', $m + $why('Optional.') + ['max' => 30]);
        $add($g, 'titles', 'geo', C::TEXT, '', 'Latitude and longitude of the business, comma separated (for example 51.4416, 5.4697).', $m + $why('The coordinates of the business address.') + ['max' => 60]);
        $add($g, 'titles', 'local_seo_about_page', C::ID, 0, 'The About page (page ID), for the schema.', $m + ['kind' => 'page'] + $why('The page that tells who the business is.'));
        $add($g, 'titles', 'local_seo_contact_page', C::ID, 0, 'The Contact page (page ID), for the schema.', $m + ['kind' => 'page'] + $why('The page with the contact details.'));

        // ------------------------------------------------------------------ titles: social meta
        $g = 'social_meta';
        $add($g, 'titles', 'social_url_facebook', C::URL, '', 'Facebook page of the business (also set_site_seo social_profiles.facebook).', $why('The business page URL.'));
        $add($g, 'titles', 'facebook_author_urls', C::URL, '', 'Facebook profile of the default author (article:author).', $why('Usually empty for a business.'));
        $add($g, 'titles', 'facebook_admin_id', C::TEXT, '', 'Facebook admin ID (numeric; for Facebook Insights). Public once set.', $why('Usually empty.') + ['max' => 100]);
        $add($g, 'titles', 'facebook_app_id', C::TEXT, '', 'Facebook app ID (numeric; for Facebook Insights). Public once set; the app secret is not settable here.', $why('Usually empty.') + ['max' => 100]);
        $add($g, 'titles', 'twitter_author_names', C::HANDLE, '', 'X (Twitter) account of the business, stored as the account name (also set_site_seo social_profiles.twitter).', $why('The account name without @.'));
        $add($g, 'titles', 'social_additional_profiles', C::URL_LIST, [], 'Other profiles of the business (Instagram, LinkedIn, YouTube, ...), the whole list (also set_site_seo social_profiles, per network).', ['lines' => true] + $why('Every profile the business keeps up to date; they become sameAs in the schema.'));

        // ------------------------------------------------------------------ titles: homepage
        $g = 'homepage';
        $add($g, 'titles', 'homepage_title', C::TEXT, '%sitename% %page% %sep% %sitedesc%', 'SEO title of the home page when it shows the latest posts. ' . self::VARIABLES, $why('30-60 characters with the main service and the place name.'));
        $add($g, 'titles', 'homepage_description', C::TEXTAREA, '', 'Meta description of the home page when it shows the latest posts.', $why('120-160 characters.') + ['max' => 500]);
        $add($g, 'titles', 'homepage_custom_robots', C::BOOL, false, 'Gives the home page (latest posts) its own robots meta (homepage_robots).', $rec(false, 'The global robots are right for the home page.'));
        $add($g, 'titles', 'homepage_robots', C::LIST, ['index'], 'Robots meta of the home page, used when homepage_custom_robots is on.', $robots + $rec(['index'], 'The home page must be indexable.'));
        $add($g, 'titles', 'homepage_facebook_title', C::TEXT, '', 'Social title of the home page when it shows the latest posts.', $why('Optional.'));
        $add($g, 'titles', 'homepage_facebook_description', C::TEXTAREA, '', 'Social description of the home page when it shows the latest posts.', $why('Optional.') + ['max' => 500]);
        $add($g, 'titles', 'homepage_facebook_image_id', C::ID, 0, 'Social image of the home page when it shows the latest posts (media library image ID).', ['kind' => 'image', 'pair' => 'homepage_facebook_image'] + $why('Optional; the default social image is used otherwise.'));

        // ------------------------------------------------------------------ titles: post types
        $g = 'post_types';
        foreach ($postTypes as $pt => $info) {
            $label = (isset($info['label']) && $info['label'] !== '' ? $info['label'] : $pt) . ' (' . $pt . ')';
            $p = 'pt_' . $pt . '_';
            $media = $pt === 'attachment';
            $add($g, 'titles', $p . 'title', C::TEXT, '%title% %sep% %sitename%', 'SEO title template for ' . $label . ', used when a page has no title of its own. ' . self::VARIABLES, $rec('%title% %sep% %sitename%', 'Rank Math\'s default: page title, separator, site name. Give important pages their own title with set_seo.'));
            $add($g, 'titles', $p . 'description', C::TEXTAREA, '%excerpt%', 'Meta description template for ' . $label . ', used when a page has none of its own.', $why('%excerpt% takes the start of the text, which on a Divi page is rarely a good description: write one per page with set_seo.') + ['max' => 500]);
            if (!empty($info['archive'])) {
                $add($g, 'titles', $p . 'archive_title', C::TEXT, '%title% %page% %sep% %sitename%', 'SEO title of the archive of ' . $label . '. ' . self::VARIABLES, $why('Name what the archive lists and the place name.'));
                $add($g, 'titles', $p . 'archive_description', C::TEXTAREA, '', 'Meta description of the archive of ' . $label . '.', $why('120-160 characters.') + ['max' => 500]);
            }
            $add($g, 'titles', $p . 'default_rich_snippet', C::ENUM, 'off', 'Default schema type for ' . $label . '.', ['allowed' => self::RICH_SNIPPETS] + ($pt === 'post' ? $rec('article', 'Blog posts are articles.') : $why($pt === 'page' ? 'article is Rank Math\'s default for pages; "off" is as good for service and contact pages, whose schema comes from set_structured_data.' : 'The type that fits this content, or off.')));
            $add($g, 'titles', $p . 'default_article_type', C::ENUM, 'Article', 'Article type used when the schema type is article, for ' . $label . '.', ['allowed' => ['Article', 'BlogPosting', 'NewsArticle']] + $why($pt === 'post' ? 'BlogPosting for a blog.' : 'Article.'));
            $add($g, 'titles', $p . 'custom_robots', C::BOOL, $media, 'Gives ' . $label . ' their own robots meta (' . $p . 'robots) instead of the global one.', $why('Only when this content must differ from the rest of the site.'));
            $add($g, 'titles', $p . 'robots', C::LIST, $media ? ['noindex'] : ['index'], 'Robots meta of ' . $label . ', used when ' . $p . 'custom_robots is on (a page can override it).', $robots + ($media ? $why('Attachment pages should stay out of the search results.') : $rec(['index'], 'These are the pages customers must find.')));
            if (!$media) {
                $add($g, 'titles', $p . 'add_meta_box', C::BOOL, true, 'Shows the Rank Math SEO box in the editor of ' . $label . '.', $rec(true, 'Without it the SEO fields cannot be edited in wp-admin.'));
                $add($g, 'titles', $p . 'link_suggestions', C::BOOL, true, 'Shows link suggestions in the editor of ' . $label . '.', $why('Helps people who edit in wp-admin; either value is fine.'));
                $add($g, 'titles', $p . 'ls_use_fk', C::ENUM, 'titles', 'Link suggestions use the titles or the focus keywords of other pages.', ['allowed' => ['titles', 'focus_keywords']] + $why('Either value is fine.'));
                $add($g, 'titles', $p . 'bulk_editing', C::ENUM, 'editing', 'Bulk editing of SEO titles and descriptions in the list of ' . $label . ': 0 (off), editing or readonly.', ['allowed' => ['0', 'editing', 'readonly']] + $why('Only a wp-admin convenience.'));
                $own = isset($info['taxonomies']) ? array_values(array_intersect($info['taxonomies'], array_keys($taxonomies))) : [];
                if ($own !== []) {
                    $add($g, 'titles', $p . 'primary_taxonomy', C::ENUM, 'off', 'Taxonomy used in the breadcrumbs of ' . $label . ' ("off" = none).', ['allowed' => array_merge(['off'], $own)] + $why('For posts: category, when the blog uses categories.'));
                }
            }
            $add($g, 'titles', $p . 'slack_enhanced_sharing', C::BOOL, in_array($pt, ['post', 'page', 'product', 'download'], true), 'Adds extra data (author, reading time) to Slack previews of ' . $label . '.', $why('Cosmetic.'));
            $add($g, 'titles', $p . 'facebook_image_id', C::ID, 0, 'Default social image for ' . $label . ' (media library image ID).', ['kind' => 'image', 'pair' => $p . 'facebook_image'] + $why('Optional; the global default social image is used otherwise.'));
        }

        // ------------------------------------------------------------------ titles: taxonomies
        $g = 'taxonomies';
        foreach ($taxonomies as $tax => $info) {
            $label = (isset($info['label']) && $info['label'] !== '' ? $info['label'] : $tax) . ' (' . $tax . ')';
            $p = 'tax_' . $tax . '_';
            $thin = in_array($tax, ['post_tag', 'post_format', 'product_tag'], true);
            $add($g, 'titles', $p . 'title', C::TEXT, '%term% %sep% %sitename%', 'SEO title template for ' . $label . ' archives. ' . self::VARIABLES, $why('Rank Math\'s default is fine.'));
            $add($g, 'titles', $p . 'description', C::TEXTAREA, '%term_description%', 'Meta description template for ' . $label . ' archives.', $why('Rank Math\'s default uses the description of the term.') + ['max' => 500]);
            $add($g, 'titles', $p . 'custom_robots', C::BOOL, $thin, 'Gives ' . $label . ' archives their own robots meta (' . $p . 'robots).', $thin ? $rec(true, 'Needed to keep these thin archives out of the search results.') : $why('Only when these archives must differ from the rest of the site.'));
            $add($g, 'titles', $p . 'robots', C::LIST, $thin ? ['noindex'] : ['index'], 'Robots meta of ' . $label . ' archives, used when ' . $p . 'custom_robots is on.', $robots + ($thin ? $rec(['noindex'], 'On a small business site these archives are thin lists that repeat the blog.') : $why('Index only archives that are useful landing pages.')));
            $add($g, 'titles', $p . 'add_meta_box', C::BOOL, $tax === 'category', 'Shows the Rank Math SEO box when editing ' . $label . '.', $why('Needed to give a term its own title and description.'));
            $add($g, 'titles', $p . 'slack_enhanced_sharing', C::BOOL, true, 'Adds extra data to Slack previews of ' . $label . ' archives.', $why('Cosmetic.'));
        }

        // ------------------------------------------------------------------ titles: authors and misc pages
        $g = 'misc_pages';
        $add($g, 'titles', 'disable_author_archives', C::BOOL, false, 'true = author archives are switched off (they redirect to the home page).', $rec(true, 'A business site with one author: the author archive repeats the blog.'));
        $add($g, 'titles', 'url_author_base', C::TEXT, 'author', 'URL base of author archives (/author/name/).', ['risk' => C::RISK_URLS, 'max' => 60] + $why('Leave it unless author archives are used.'));
        $add($g, 'titles', 'author_custom_robots', C::BOOL, true, 'Gives author archives their own robots meta (author_robots).', $rec(true, 'Needed to keep author archives out of the search results.'));
        $add($g, 'titles', 'author_robots', C::LIST, ['noindex'], 'Robots meta of author archives, used when author_custom_robots is on.', $robots + $rec(['noindex'], 'Author archives add nothing for a local business.'));
        $add($g, 'titles', 'author_archive_title', C::TEXT, '%name% %sep% %sitename% %page%', 'SEO title of author archives. ' . self::VARIABLES, $why('Only matters when author archives are enabled.'));
        $add($g, 'titles', 'author_archive_description', C::TEXTAREA, '', 'Meta description of author archives.', $why('Only matters when author archives are enabled.') + ['max' => 500]);
        $add($g, 'titles', 'author_add_meta_box', C::BOOL, true, 'Shows the Rank Math SEO box on user profiles.', $why('Only matters when author archives are enabled.'));
        $add($g, 'titles', 'disable_date_archives', C::BOOL, true, 'true = date archives are switched off (they redirect to the home page).', $rec(true, 'Date archives repeat the blog and are thin content.'));
        $add($g, 'titles', 'date_archive_title', C::TEXT, '%date% %page% %sep% %sitename%', 'SEO title of date archives. ' . self::VARIABLES, $why('Only matters when date archives are enabled.'));
        $add($g, 'titles', 'date_archive_description', C::TEXTAREA, '', 'Meta description of date archives.', $why('Only matters when date archives are enabled.') + ['max' => 500]);
        $add($g, 'titles', 'date_archive_robots', C::LIST, ['noindex'], 'Robots meta of date archives (when they are enabled).', $robots + $rec(['noindex'], 'Date archives are thin content.'));
        $add($g, 'titles', '404_title', C::TEXT, 'Page Not Found %sep% %sitename%', 'Title of the "page not found" page. ' . self::VARIABLES, $why('In the language of the site.'));
        $add($g, 'titles', 'search_title', C::TEXT, '%search_query% %page% %sep% %sitename%', 'Title of the internal search results page. ' . self::VARIABLES, $why('Rank Math\'s default is fine.'));
        $add($g, 'titles', 'noindex_search', C::BOOL, true, 'Keeps the internal search results out of the search results.', $rec(true, 'Search result pages are not content.'));
        $add($g, 'titles', 'noindex_archive_subpages', C::BOOL, false, 'Keeps page 2 and further of archives out of the search results.', $why('Either value is fine on a small site.'));
        $add($g, 'titles', 'noindex_paginated_pages', C::BOOL, false, 'Keeps page 2 and further of a paginated post or page out of the search results.', $why('Either value is fine; Divi pages are rarely paginated.'));
        $add($g, 'titles', 'noindex_password_protected', C::BOOL, false, 'Keeps password protected pages out of the search results.', $rec(true, 'A page behind a password has nothing to show in the search results.'));

        // ------------------------------------------------------------------ sitemap (module)
        $g = 'sitemap';
        $m = ['module' => 'sitemap'];
        $add($g, 'sitemap', 'items_per_page', C::INT, 200, 'Links per sitemap page.', $m + ['min' => 1, 'max' => 50000] + $rec(200, 'Rank Math\'s default; small sitemaps load fast.'));
        $add($g, 'sitemap', 'include_images', C::BOOL, true, 'Lists the images of each page in the sitemap.', $m + $rec(true, 'Helps the photos of the work get into Google Images.'));
        $add($g, 'sitemap', 'include_featured_image', C::BOOL, false, 'Lists the featured image too, also when it is not in the content.', $m + $why('Either value is fine.'));
        $add($g, 'sitemap', 'exclude_posts', C::TEXT, '', 'IDs of posts and pages left out of the sitemap, comma separated.', $m + $why('Pages that are noindex are left out automatically; usually empty.') + ['max' => 1000]);
        $add($g, 'sitemap', 'exclude_terms', C::TEXT, '', 'IDs of terms left out of the sitemap, comma separated.', $m + $why('Usually empty.') + ['max' => 1000]);
        $add($g, 'sitemap', 'html_sitemap', C::BOOL, false, 'Enables the HTML sitemap (a list of pages for visitors).', $m + $why('Optional; a clear menu does the same job on a small site.'));
        $add($g, 'sitemap', 'html_sitemap_display', C::ENUM, 'shortcode', 'How the HTML sitemap is shown: with the shortcode [rank_math_html_sitemap] or on a chosen page.', $m + ['allowed' => ['shortcode', 'page']] + $why('shortcode, placed in a Divi text or code module.'));
        $add($g, 'sitemap', 'html_sitemap_page', C::ID, 0, 'The page that shows the HTML sitemap (page ID), when html_sitemap_display is page.', $m + ['kind' => 'page'] + $why('Only with html_sitemap_display page.'));
        $add($g, 'sitemap', 'html_sitemap_sort', C::ENUM, 'published', 'Order of the HTML sitemap.', $m + ['allowed' => ['published', 'modified', 'alphabetical', 'post_id']] + $why('alphabetical reads best for visitors.'));
        $add($g, 'sitemap', 'html_sitemap_show_dates', C::BOOL, true, 'Shows dates in the HTML sitemap.', $m + $why('Cosmetic.'));
        $add($g, 'sitemap', 'html_sitemap_seo_titles', C::ENUM, 'titles', 'The HTML sitemap shows the page titles or the SEO titles.', $m + ['allowed' => ['titles', 'seo_titles']] + $why('titles.'));
        $add($g, 'sitemap', 'authors_sitemap', C::BOOL, true, 'Adds author archives to the sitemap.', $m + $rec(false, 'Author archives should not be indexed on a business site.'));
        foreach ($postTypes as $pt => $info) {
            $label = (isset($info['label']) && $info['label'] !== '' ? $info['label'] : $pt) . ' (' . $pt . ')';
            $media = $pt === 'attachment';
            $add($g, 'sitemap', 'pt_' . $pt . '_sitemap', C::BOOL, !$media, 'Lists ' . $label . ' in the XML sitemap.', $m + ($media ? $rec(false, 'Attachment pages are not content.') : ($pt === 'page' || $pt === 'post' ? $rec(true, 'These are the pages customers must find.') : $why('true for content that must be found.'))));
            $add($g, 'sitemap', 'pt_' . $pt . '_html_sitemap', C::BOOL, !$media, 'Lists ' . $label . ' in the HTML sitemap.', $m + $why('Only matters when html_sitemap is on.'));
        }
        foreach ($taxonomies as $tax => $info) {
            $label = (isset($info['label']) && $info['label'] !== '' ? $info['label'] : $tax) . ' (' . $tax . ')';
            $add($g, 'sitemap', 'tax_' . $tax . '_sitemap', C::BOOL, $tax === 'category', 'Lists ' . $label . ' archives in the XML sitemap.', $m + $why($tax === 'category' ? 'true when the blog uses categories.' : 'false for archives that are noindex.'));
            $add($g, 'sitemap', 'tax_' . $tax . '_html_sitemap', C::BOOL, $tax === 'category', 'Lists ' . $label . ' archives in the HTML sitemap.', $m + $why('Only matters when html_sitemap is on.'));
            $add($g, 'sitemap', 'tax_' . $tax . '_include_empty', C::BOOL, false, 'Also lists ' . $label . ' without posts in the sitemap.', $m + $rec(false, 'Empty archives are not content.'));
        }

        return $c;
    }

    /**
     * Rank Math settings this tool deliberately does not change, with the reason.
     *
     * @return array<int, array{settings: string, reason: string}>
     */
    public static function notSettable(): array
    {
        return [
            ['settings' => 'the Rank Math account connection, licence and registration (also "Skip" on the welcome screen)', 'reason' => 'Tied to the owner\'s Rank Math account; the owner does this in wp-admin.'],
            ['settings' => 'modules analytics, content-ai and ai-visibility and their settings (Google Search Console / Analytics connection, Content AI credits, e-mail reports)', 'reason' => 'They need a connected Rank Math or Google account, which only the owner can give in wp-admin.'],
            ['settings' => 'facebook_secret, maps_api_key, indexnow_api_key', 'reason' => 'Secrets and API keys are never read or written here; the owner enters them in wp-admin.'],
            ['settings' => 'modules and features marked PRO (news-sitemap, video-sitemap, podcast, link-genius, advanced schema, redirect categories and scheduling, ...)', 'reason' => 'Rank Math PRO could not be tested with this plugin, so its features are not changed and not verified.'],
            ['settings' => 'htaccess_content (Edit .htaccess)', 'reason' => 'A wrong .htaccess takes the whole site down, this connection included.'],
            ['settings' => 'robots_txt_content (Edit robots.txt)', 'reason' => 'Use set_site_file for robots.txt: it checks the rules and keeps a history.'],
            ['settings' => 'role manager capabilities', 'reason' => 'Access rights of WordPress roles belong to the owner.'],
            ['settings' => 'usage_tracking, support_rank_math', 'reason' => 'A privacy and credit choice of the site owner.'],
            ['settings' => 'setup_mode, the setup wizard, notices', 'reason' => 'State of Rank Math\'s setup wizard, not settings.'],
            ['settings' => 'local_address, opening_hours, phone_numbers, additional_info (Local SEO)', 'reason' => 'Structured business data. This plugin keeps the business data in its own profile (set_business_profile), which prints one LocalBusiness node for every SEO plugin; enter them in Rank Math only when its Local SEO module is the one in use.'],
            ['settings' => 'frontend_seo_score_post_types, frontend_seo_score_template, frontend_seo_score_position, nofollow_domains, nofollow_exclude_domains, 404_monitor_exclude, exclude_roles, exclude_users, toc_block_*, pt_*_analyze_fields, pt_*_default_snippet_name, pt_*_default_snippet_desc, advanced robots (max-snippet, max-image-preview)', 'reason' => 'Fine-tuning that is rarely needed on a business site; change it in wp-admin.'],
            ['settings' => 'WooCommerce, BuddyPress and bbPress settings', 'reason' => 'Not tested with those plugins.'],
        ];
    }
}

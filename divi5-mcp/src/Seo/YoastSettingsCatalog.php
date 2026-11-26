<?php
namespace Divi5Mcp\Seo;

use Divi5Mcp\Seo\SettingsCatalog as C;

/**
 * The closed list of Yoast SEO (free) settings that set_seo_settings may change, grouped like Yoast's own Settings
 * screen, checked against Yoast SEO 28.9 (options wpseo, wpseo_titles, wpseo_social, wpseo_llmstxt). Every key is
 * the key Yoast itself uses in those options. Recommendations are for a local-business site built with Divi. Pure.
 */
final class YoastSettingsCatalog
{
    const GROUPS = [
        'site_features' => 'Settings > General > Site features (the switches)',
        'site_basics' => 'Settings > General > Site basics',
        'site_representation' => 'Settings > General > Site representation (organization or person, used in the schema) and the organization\'s social profiles',
        'site_connections' => 'Settings > General > Site connections (verification codes of search engines)',
        'homepage' => 'Settings > Content types > Homepage (used when the front page shows the latest posts; a static front page uses that page\'s own fields: set_seo / set_site_seo)',
        'content_types' => 'Settings > Content types (per post type: title and description template, indexing, schema)',
        'taxonomies' => 'Settings > Categories & tags (per taxonomy: title and description template, indexing)',
        'archives' => 'Settings > Advanced > Author archives, Date archives, Format archives, Special pages, Media pages',
        'rss' => 'Settings > Advanced > RSS',
        'breadcrumbs' => 'Settings > Advanced > Breadcrumbs',
        'crawl_optimization' => 'Settings > Advanced > Crawl optimization',
        'llms_txt' => 'Settings > General > Site features > llms.txt',
    ];

    const SEPARATORS = ['sc-dash' => '-', 'sc-ndash' => '–', 'sc-mdash' => '—', 'sc-colon' => ':', 'sc-middot' => '·', 'sc-bull' => '•', 'sc-star' => '*', 'sc-smstar' => '⋆', 'sc-pipe' => '|', 'sc-tilde' => '~', 'sc-laquo' => '«', 'sc-raquo' => '»', 'sc-lt' => '>', 'sc-gt' => '<'];
    const PAGE_TYPES = ['WebPage', 'ItemPage', 'AboutPage', 'FAQPage', 'QAPage', 'ProfilePage', 'ContactPage', 'MedicalWebPage', 'CollectionPage', 'CheckoutPage', 'RealEstateListing', 'SearchResultsPage'];
    const ARTICLE_TYPES = ['Article', 'BlogPosting', 'SocialMediaPosting', 'NewsArticle', 'AdvertiserContentArticle', 'SatiricalArticle', 'ScholarlyArticle', 'TechArticle', 'Report', 'None'];

    const VARIABLES = 'Yoast variables such as %%title%%, %%sitename%%, %%sep%%, %%page%%, %%excerpt%%, %%term_title%% are allowed.';

    /**
     * @param array<string, array{label?: string, archive?: bool, taxonomies?: string[]}> $postTypes public post types
     * @param array<string, array{label?: string}> $taxonomies public taxonomies
     * @return array<string, array<string, mixed>> key => definition (see SettingsCatalog)
     */
    public static function build(array $postTypes, array $taxonomies): array
    {
        $c = [];
        $add = static function (string $group, string $key, string $type, string $what, array $more = []) use (&$c): void {
            $c[$key] = ['group' => $group, 'type' => $type, 'what' => $what] + $more;
        };
        $on = static function ($value, string $why): array {
            return ['rec' => $value, 'why' => $why];
        };

        // ------------------------------------------------------------------ site features
        $g = 'site_features';
        $add($g, 'keyword_analysis_active', C::BOOL, 'SEO analysis in the Yoast editor sidebar.', $on(true, 'Keeps the SEO checks for people who edit pages in wp-admin.'));
        $add($g, 'content_analysis_active', C::BOOL, 'Readability analysis in the Yoast editor sidebar.', $on(true, 'Helps people who edit pages in wp-admin; costs nothing on the front end.'));
        $add($g, 'inclusive_language_analysis_active', C::BOOL, 'Inclusive language analysis (English only).', ['why' => 'Optional; only useful for English content.']);
        $add($g, 'enable_metabox_insights', C::BOOL, 'Insights (prominent words, reading time) in the editor.', $on(true, 'Harmless and useful while writing.'));
        $add($g, 'enable_cornerstone_content', C::BOOL, 'Lets pages be marked as cornerstone content.', $on(true, 'Service pages of a local business are its cornerstone content.'));
        $add($g, 'enable_text_link_counter', C::BOOL, 'Counts internal links per page (shown in the page list).', $on(true, 'Shows which pages lack internal links.'));
        $add($g, 'opengraph', C::BOOL, 'Open Graph data (Facebook, LinkedIn, WhatsApp previews). Off = no og: tags and no og_* fields in set_seo.', $on(true, 'Needed for a proper preview when a page is shared.'));
        $add($g, 'twitter', C::BOOL, 'X (Twitter) card data. Off = no twitter: tags and no twitter_* fields in set_seo.', $on(true, 'Needed for a proper preview on X.'));
        $add($g, 'enable_enhanced_slack_sharing', C::BOOL, 'Adds author and reading time to Slack previews.', ['why' => 'Cosmetic; either value is fine.']);
        $add($g, 'enable_admin_bar_menu', C::BOOL, 'Yoast menu in the WordPress admin bar.', ['why' => 'Only for people logged in; either value is fine.']);
        $add($g, 'enable_xml_sitemap', C::BOOL, 'XML sitemaps (sitemap_index.xml).', $on(true, 'Search engines find every page through the sitemap; submit sitemap_index.xml in Google Search Console.'));
        $add($g, 'enable_schema', C::BOOL, 'Yoast\'s schema.org graph (Organization, WebSite, WebPage).', $on(true, 'The LocalBusiness and per-page structured data of this plugin build on it.'));
        $add($g, 'enable_headless_rest_endpoints', C::BOOL, 'REST endpoint that returns the SEO head of a URL (for headless sites).', ['why' => 'Only needed for a headless front end.']);
        $add($g, 'enable_schema_aggregation_endpoint', C::BOOL, 'Endpoint that returns the schema of the whole site.', $on(false, 'Not needed for a normal site.'));
        $add($g, 'enable_task_list', C::BOOL, 'Yoast\'s task list in wp-admin.', ['why' => 'Only for people logged in; either value is fine.']);
        $add($g, 'disableadvanced_meta', C::BOOL, 'Restricts the advanced tab (noindex, canonical) and the schema tab of the Yoast editor box to editors and administrators.', $on(true, 'Authors cannot take a page out of the search results by accident.'));
        $add($g, 'semrush_integration_active', C::BOOL, 'Shows the Semrush related-keyphrase button in the editor (it only works after the owner connects a Semrush account in wp-admin).', ['why' => 'Either value is fine; no data is sent before the owner connects.']);
        $add($g, 'wincher_integration_active', C::BOOL, 'Shows Wincher keyphrase tracking in the editor (it only works after the owner connects a Wincher account in wp-admin).', ['why' => 'Either value is fine; no data is sent before the owner connects.']);

        // ------------------------------------------------------------------ site basics
        $g = 'site_basics';
        $add($g, 'website_name', C::TEXT, 'Website name in the schema (WebSite), which search engines use as the site name in the results. Empty = the WordPress site title. The variable %%sitename%% is always the WordPress site title (set_site_identity).', ['why' => 'The business name as customers know it.', 'max' => 200]);
        $add($g, 'alternate_website_name', C::TEXT, 'Alternate website name (an abbreviation or other name) for the schema.', ['why' => 'Only when the business has a second well-known name.', 'max' => 200]);
        $add($g, 'separator', C::ENUM, 'Title separator (%%sep%%). Values: ' . self::pairs(self::SEPARATORS) . '.', ['allowed' => array_keys(self::SEPARATORS), 'why' => 'A matter of taste; "-" (sc-dash) and "|" (sc-pipe) are the usual ones.']);
        $add($g, 'og_default_image_id', C::ID, 'Site image: the image used for sharing when a page has none of its own (media library image ID).', ['kind' => 'image', 'pair' => 'og_default_image', 'why' => 'Set an image of 1200 x 630 px with the logo or a photo of the business (import_media).']);
        $add($g, 'forcerewritetitle', C::BOOL, 'Forces Yoast to rewrite the title with output buffering, for themes that print their own title.', $on(false, 'Divi prints the title the WordPress way; forcing costs speed.'));
        foreach (['publishing_principles_id' => 'publishing principles', 'ownership_funding_info_id' => 'ownership and funding information', 'actionable_feedback_policy_id' => 'actionable feedback policy', 'corrections_policy_id' => 'corrections policy', 'ethics_policy_id' => 'ethics policy', 'diversity_policy_id' => 'diversity policy', 'diversity_staffing_report_id' => 'diversity staffing report'] as $key => $label) {
            $add($g, $key, C::ID, 'Site policies: the page with the ' . $label . ' (page ID), for the schema of publishers.', ['kind' => 'page', 'why' => 'For news publishers; a local business leaves it empty.']);
        }

        // ------------------------------------------------------------------ site representation
        $g = 'site_representation';
        $add($g, 'company_or_person', C::ENUM, 'Whether the site represents an organization or a person (schema).', ['allowed' => ['company', 'person']] + $on('company', 'A local business is an organization.'));
        $add($g, 'company_name', C::TEXT, 'Organization name in the schema (also set_site_seo organization_name).', ['why' => 'The official business name, the same as on the Google Business Profile. Yoast only outputs the Organization schema when this and company_logo_id are both set.', 'max' => 200]);
        $add($g, 'company_alternate_name', C::TEXT, 'Alternate organization name.', ['why' => 'Only when the business has a second well-known name.', 'max' => 200]);
        $add($g, 'company_logo_id', C::ID, 'Organization logo (media library image ID; also set_site_seo organization_logo_id).', ['kind' => 'image', 'pair' => 'company_logo', 'logo' => 'company_logo_meta', 'why' => 'A square or wide logo of at least 112 x 112 px (Google\'s minimum for a logo in the search results). Without a logo Yoast leaves the whole Organization node (name, social profiles) out of the schema.']);
        $add($g, 'company_or_person_user_id', C::ID, 'The WordPress user the site represents when it represents a person (user ID).', ['kind' => 'user', 'why' => 'Only when company_or_person is person.']);
        $add($g, 'person_logo_id', C::ID, 'Personal logo or avatar when the site represents a person (media library image ID).', ['kind' => 'image', 'pair' => 'person_logo', 'logo' => 'person_logo_meta', 'why' => 'Only when company_or_person is person.']);
        foreach ([
            'org-description' => ['Organization description.', 'One or two sentences on what the business does and where.', 1000],
            'org-email' => ['Organization e-mail address (public, in the schema).', 'The public contact address shown on the site.', 200],
            'org-phone' => ['Organization phone number (public, in the schema).', 'The same number as on the site and the Google Business Profile.', 60],
            'org-legal-name' => ['Legal name of the organization.', 'The registered name when it differs from the trade name.', 200],
            'org-founding-date' => ['Founding date (YYYY-MM-DD).', 'Optional.', 10],
            'org-number-employees' => ['Number of employees (a number or a range such as 1-10).', 'Optional.', 30],
            'org-vat-id' => ['VAT ID.', 'Optional; it is public once set.', 60],
            'org-tax-id' => ['Tax ID.', 'Optional; it is public once set.', 60],
            'org-iso' => ['ISO 6523 identifier.', 'Rarely used.', 60],
            'org-duns' => ['DUNS number.', 'Rarely used.', 60],
            'org-leicode' => ['LEI code.', 'Rarely used.', 60],
            'org-naics' => ['NAICS code.', 'Rarely used outside North America.', 60],
        ] as $key => $row) {
            $add($g, $key, C::TEXT, $row[0] . ' Shown in the Organization schema.', ['why' => $row[1], 'max' => $row[2]]);
        }
        $add($g, 'facebook_site', C::URL, 'Facebook page of the organization (also set_site_seo social_profiles.facebook).', ['why' => 'The business page URL.']);
        $add($g, 'twitter_site', C::HANDLE, 'X (Twitter) account of the organization, stored as the account name (also set_site_seo social_profiles.twitter).', ['why' => 'The account name without @.']);
        $add($g, 'other_social_urls', C::URL_LIST, 'Other profiles of the organization (Instagram, LinkedIn, YouTube, ...), the whole list (also set_site_seo social_profiles, per network).', ['why' => 'Every profile the business keeps up to date; they become sameAs in the schema.']);

        // ------------------------------------------------------------------ site connections
        $g = 'site_connections';
        foreach (['googleverify' => 'Google Search Console', 'msverify' => 'Bing Webmaster Tools', 'baiduverify' => 'Baidu', 'yandexverify' => 'Yandex', 'pinterestverify' => 'Pinterest', 'ahrefsverify' => 'Ahrefs'] as $key => $service) {
            $add($g, $key, C::CODE, $service . ' verification code; Yoast prints it as a meta tag on the home page. Not a secret.', ['why' => $key === 'googleverify' ? 'Set it when the site is verified in Search Console with the HTML tag method (a DNS verification needs no code).' : 'Only when the site uses ' . $service . '.']);
        }

        // ------------------------------------------------------------------ homepage
        $g = 'homepage';
        $add($g, 'title-home-wpseo', C::TEXT, 'SEO title of the home page when it shows the latest posts. ' . self::VARIABLES, ['why' => '30-60 characters with the main service and the place name.']);
        $add($g, 'metadesc-home-wpseo', C::TEXTAREA, 'Meta description of the home page when it shows the latest posts.', ['why' => '120-160 characters.', 'max' => 500]);
        $add($g, 'open_graph_frontpage_title', C::TEXT, 'Social title of the home page when it shows the latest posts.', ['why' => 'Optional; defaults to the site name.']);
        $add($g, 'open_graph_frontpage_desc', C::TEXTAREA, 'Social description of the home page when it shows the latest posts.', ['why' => 'Optional.', 'max' => 500]);
        $add($g, 'open_graph_frontpage_image_id', C::ID, 'Social image of the home page when it shows the latest posts (media library image ID).', ['kind' => 'image', 'pair' => 'open_graph_frontpage_image', 'why' => 'Optional; the site image is used otherwise.']);

        // ------------------------------------------------------------------ content types
        $g = 'content_types';
        foreach ($postTypes as $pt => $info) {
            $label = isset($info['label']) && $info['label'] !== '' ? $info['label'] : $pt;
            $isMedia = $pt === 'attachment';
            $add($g, 'title-' . $pt, C::TEXT, 'SEO title template for ' . $label . ' (' . $pt . '), used when a page has no title of its own. ' . self::VARIABLES, $on('%%title%% %%page%% %%sep%% %%sitename%%', 'Yoast\'s default: page title, separator, site name. Give important pages their own title with set_seo.'));
            $add($g, 'metadesc-' . $pt, C::TEXTAREA, 'Meta description template for ' . $label . ' (' . $pt . '), used when a page has none of its own.', ['why' => 'Leave empty and write a description per page with set_seo: a template gives every page the same text.', 'max' => 500]);
            $add($g, 'noindex-' . $pt, C::BOOL, 'true = ' . $label . ' (' . $pt . ') are kept out of the search results by default (a page can override it).', ['risk' => C::RISK_HIDES] + ($isMedia ? ['why' => 'Only matters when media pages are enabled (disable-attachment false).'] : $on(false, 'These are the pages customers must find.')));
            $add($g, 'display-metabox-pt-' . $pt, C::BOOL, 'Shows the Yoast SEO box in the editor of ' . $label . ' (' . $pt . ').', $isMedia ? ['why' => 'Only matters when media pages are enabled.'] : $on(true, 'Without it the SEO fields cannot be edited in wp-admin.'));
            $add($g, 'schema-page-type-' . $pt, C::ENUM, 'Default schema page type for ' . $label . ' (' . $pt . ').', ['allowed' => self::PAGE_TYPES] + $on('WebPage', 'The right default; set ContactPage, AboutPage or FAQPage per page in the Yoast editor.'));
            $add($g, 'schema-article-type-' . $pt, C::ENUM, 'Default schema article type for ' . $label . ' (' . $pt . ').', ['allowed' => self::ARTICLE_TYPES] + ($pt === 'post' ? $on('Article', 'Blog posts are articles.') : ($pt === 'page' ? $on('None', 'A service or contact page is not an article.') : ['why' => 'None unless this content is editorial.'])));
            if (!empty($info['archive'])) {
                $add($g, 'title-ptarchive-' . $pt, C::TEXT, 'SEO title of the archive of ' . $label . ' (' . $pt . '). ' . self::VARIABLES, ['why' => 'Name what the archive lists and the place name.']);
                $add($g, 'metadesc-ptarchive-' . $pt, C::TEXTAREA, 'Meta description of the archive of ' . $label . ' (' . $pt . ').', ['why' => '120-160 characters.', 'max' => 500]);
                $add($g, 'bctitle-ptarchive-' . $pt, C::TEXT, 'Breadcrumb title of the archive of ' . $label . ' (' . $pt . ').', ['why' => 'Optional; defaults to the post type name.', 'max' => 200]);
                $add($g, 'noindex-ptarchive-' . $pt, C::BOOL, 'true = the archive of ' . $label . ' (' . $pt . ') is kept out of the search results.', ['risk' => C::RISK_HIDES, 'why' => 'Index it when the archive is a real overview page; noindex it when a Divi page does that job.']);
            }
        }

        // ------------------------------------------------------------------ taxonomies
        $g = 'taxonomies';
        foreach ($taxonomies as $tax => $info) {
            $label = isset($info['label']) && $info['label'] !== '' ? $info['label'] : $tax;
            $thin = in_array($tax, ['post_tag', 'post_format'], true);
            $add($g, 'title-tax-' . $tax, C::TEXT, 'SEO title template for ' . $label . ' archives (' . $tax . '). ' . self::VARIABLES, ['why' => 'Yoast\'s default is "%%term_title%% Archives %%page%% %%sep%% %%sitename%%".']);
            $add($g, 'metadesc-tax-' . $tax, C::TEXTAREA, 'Meta description template for ' . $label . ' archives (' . $tax . ').', ['why' => 'Optional.', 'max' => 500]);
            $add($g, 'noindex-tax-' . $tax, C::BOOL, 'true = ' . $label . ' archives (' . $tax . ') are kept out of the search results.', ['risk' => C::RISK_HIDES] + ($thin ? $on(true, 'On a small business site these archives are thin lists that repeat the blog.') : ($tax === 'category' ? $on(false, 'Category archives are useful landing pages when the blog is used.') : ['why' => 'Index only archives that are useful landing pages.'])));
            $add($g, 'display-metabox-tax-' . $tax, C::BOOL, 'Shows the Yoast SEO box when editing ' . $label . ' (' . $tax . ').', ['why' => 'Needed to give a term its own title and description.']);
        }
        $add($g, 'stripcategorybase', C::BOOL, 'Removes /category/ from category URLs.', ['risk' => C::RISK_URLS] + $on(false, 'It changes the URL of every category archive; only on a new site, and never without redirects.'));

        // ------------------------------------------------------------------ archives, special pages, media pages
        $g = 'archives';
        $add($g, 'disable-author', C::BOOL, 'true = author archives are switched off (they redirect to the home page).', $on(true, 'A business site with one author: the author archive repeats the blog.'));
        $add($g, 'noindex-author-wpseo', C::BOOL, 'true = author archives are kept out of the search results (when they are enabled).', ['risk' => C::RISK_HIDES] + $on(true, 'Author archives add nothing for a local business.'));
        $add($g, 'noindex-author-noposts-wpseo', C::BOOL, 'true = archives of authors without posts are kept out of the search results.', ['risk' => C::RISK_HIDES] + $on(true, 'Empty pages should not be indexed.'));
        $add($g, 'title-author-wpseo', C::TEXT, 'SEO title of author archives. ' . self::VARIABLES, ['why' => 'Only matters when author archives are enabled.']);
        $add($g, 'metadesc-author-wpseo', C::TEXTAREA, 'Meta description of author archives.', ['why' => 'Only matters when author archives are enabled.', 'max' => 500]);
        $add($g, 'disable-date', C::BOOL, 'true = date archives are switched off (they redirect to the home page).', $on(true, 'Date archives repeat the blog and are thin content.'));
        $add($g, 'noindex-archive-wpseo', C::BOOL, 'true = date archives are kept out of the search results (when they are enabled).', ['risk' => C::RISK_HIDES] + $on(true, 'Date archives are thin content.'));
        $add($g, 'title-archive-wpseo', C::TEXT, 'SEO title of date archives. ' . self::VARIABLES, ['why' => 'Only matters when date archives are enabled.']);
        $add($g, 'metadesc-archive-wpseo', C::TEXTAREA, 'Meta description of date archives.', ['why' => 'Only matters when date archives are enabled.', 'max' => 500]);
        $add($g, 'disable-post_format', C::BOOL, 'true = post format archives are switched off.', $on(true, 'Format archives have no use on a business site.'));
        $add($g, 'title-search-wpseo', C::TEXT, 'Title of the internal search results page. ' . self::VARIABLES, ['why' => 'Yoast\'s default is fine.']);
        $add($g, 'title-404-wpseo', C::TEXT, 'Title of the "page not found" page. ' . self::VARIABLES, ['why' => 'Yoast\'s default is fine.']);
        $add($g, 'disable-attachment', C::BOOL, 'true = media (attachment) pages are switched off: their URL redirects to the file itself.', $on(true, 'Attachment pages are empty pages with one image; they waste crawl budget.'));

        // ------------------------------------------------------------------ RSS
        $g = 'rss';
        $add($g, 'rssbefore', C::TEXTAREA, 'Content put before each post in the RSS feed. Variables: %%AUTHORLINK%%, %%POSTLINK%%, %%BLOGLINK%%, %%BLOGDESCLINK%%.', ['why' => 'Optional.', 'max' => 1000]);
        $add($g, 'rssafter', C::TEXTAREA, 'Content put after each post in the RSS feed (same variables).', ['why' => 'Yoast\'s default ("The post ... appeared first on ...") tells scrapers and readers where the text comes from.', 'max' => 1000]);

        // ------------------------------------------------------------------ breadcrumbs
        $g = 'breadcrumbs';
        $add($g, 'breadcrumbs-enable', C::BOOL, 'Enables Yoast breadcrumbs for themes that support them. The breadcrumb schema is output either way.', ['why' => 'Divi does not print Yoast breadcrumbs by itself; they need the Yoast breadcrumbs block or shortcode [wpseo_breadcrumb] in the layout.']);
        $add($g, 'breadcrumbs-sep', C::TEXT, 'Separator between breadcrumbs.', ['why' => 'A matter of taste; "»" is the default.', 'max' => 20]);
        $add($g, 'breadcrumbs-home', C::TEXT, 'Anchor text of the home page crumb.', ['why' => '"Home" in the language of the site.', 'max' => 100]);
        $add($g, 'breadcrumbs-prefix', C::TEXT, 'Text before the breadcrumb path.', ['why' => 'Usually empty.', 'max' => 100]);
        $add($g, 'breadcrumbs-archiveprefix', C::TEXT, 'Prefix for archive breadcrumbs.', ['why' => 'In the language of the site.', 'max' => 100]);
        $add($g, 'breadcrumbs-searchprefix', C::TEXT, 'Prefix for the search results breadcrumb.', ['why' => 'In the language of the site.', 'max' => 100]);
        $add($g, 'breadcrumbs-404crumb', C::TEXT, 'Breadcrumb for the "page not found" page.', ['why' => 'In the language of the site.', 'max' => 100]);
        $add($g, 'breadcrumbs-display-blog-page', C::BOOL, 'Shows the blog page in the breadcrumbs of posts (when a static page is the posts page).', ['why' => 'true when the site has a blog page.']);
        $add($g, 'breadcrumbs-boldlast', C::BOOL, 'Prints the last crumb in bold.', ['why' => 'Cosmetic.']);
        foreach ($postTypes as $pt => $info) {
            $own = isset($info['taxonomies']) ? array_values(array_intersect($info['taxonomies'], array_keys($taxonomies))) : [];
            if ($pt !== 'attachment' && $own !== []) {
                $add($g, 'post_types-' . $pt . '-maintax', C::ENUM, 'Taxonomy shown in the breadcrumbs of ' . $pt . ' ("0" = none).', ['allowed' => array_merge(['0'], $own), 'why' => 'For posts: category, when the blog uses categories.']);
            }
        }
        $withParent = array_values(array_diff(array_keys($postTypes), ['attachment']));
        foreach (array_keys($taxonomies) as $tax) {
            if ($withParent !== []) {
                $add($g, 'taxonomy-' . $tax . '-ptparent', C::ENUM, 'Content type archive shown in the breadcrumbs of ' . $tax . ' archives ("0" = none).', ['allowed' => array_merge(['0'], $withParent), 'why' => 'Usually none.']);
            }
        }

        // ------------------------------------------------------------------ crawl optimization
        $g = 'crawl_optimization';
        foreach ([
            'remove_feed_global' => ['Removes the main RSS feed.', false, 'The feed is harmless and some services use it.'],
            'remove_feed_global_comments' => ['Removes the global comments feed.', true, 'A business site has no use for a comments feed.'],
            'remove_feed_post_comments' => ['Removes the comments feed of each post.', true, 'A business site has no use for comment feeds.'],
            'remove_feed_authors' => ['Removes author feeds.', true, 'Duplicates of the main feed.'],
            'remove_feed_post_types' => ['Removes post type feeds.', null, 'Only when nothing reads them.'],
            'remove_feed_categories' => ['Removes category feeds.', null, 'Only when nothing reads them.'],
            'remove_feed_tags' => ['Removes tag feeds.', true, 'Nothing reads tag feeds on a business site.'],
            'remove_feed_custom_taxonomies' => ['Removes feeds of custom taxonomies.', null, 'Only when nothing reads them.'],
            'remove_feed_search' => ['Removes search result feeds.', true, 'Search feeds only attract bots.'],
            'remove_atom_rdf_feeds' => ['Removes the Atom and RDF feeds (RSS stays).', true, 'Old formats nobody needs next to RSS.'],
            'remove_shortlinks' => ['Removes the shortlink (?p=123) from the head and headers.', true, 'An extra URL per page for crawlers; nothing uses it.'],
            'remove_rest_api_links' => ['Removes the REST API link from the head and headers (the REST API itself keeps working).', false, 'Some tools discover the API through this link; leaving it costs nothing.'],
            'remove_rsd_wlw_links' => ['Removes the RSD and Windows Live Writer links.', true, 'Only for old blogging clients.'],
            'remove_oembed_links' => ['Removes the oEmbed discovery links (embedding pages of this site elsewhere then shows a plain link).', false, 'Keeps nice previews when a page of the site is pasted into another WordPress site.'],
            'remove_generator' => ['Removes the WordPress version generator tag.', true, 'The version number is of no use to visitors.'],
            'remove_emoji_scripts' => ['Removes the WordPress emoji script and styles.', true, 'One script less on every page; browsers show emoji themselves.'],
            'remove_pingback_header' => ['Removes the X-Pingback header.', true, 'Pingbacks are spam and attack surface.'],
            'remove_powered_by_header' => ['Removes the X-Powered-By header.', true, 'It only tells attackers the PHP version.'],
            'clean_campaign_tracking_urls' => ['Redirects ?utm_ parameters to # fragments.', false, 'It breaks server-side campaign tracking; analytics tools handle utm parameters fine.'],
            'clean_permalinks' => ['Redirects URLs with unknown query parameters to the clean URL.', false, 'Plugins and ad platforms add parameters (gclid, fbclid, form and filter parameters); removing them can break those.'],
            'search_cleanup' => ['Filters internal search terms (length limit and the two options below).', true, 'Stops search spam: bots abuse the site search to create indexable spam URLs.'],
            'search_cleanup_emoji' => ['Blocks internal searches with emoji and other special characters (needs search_cleanup).', true, 'Typical for search spam.'],
            'search_cleanup_patterns' => ['Blocks internal searches that match known spam patterns (needs search_cleanup).', true, 'Typical for search spam.'],
            'redirect_search_pretty_urls' => ['Redirects /search/term/ URLs to ?s=term.', null, 'Only useful together with deny_search_crawling.'],
            'deny_search_crawling' => ['Adds robots.txt rules that keep crawlers away from the internal search results.', true, 'Search result pages are not content.'],
            'deny_wp_json_crawling' => ['Adds a robots.txt rule that keeps crawlers away from /wp-json/.', false, 'Not needed; it only concerns crawlers, the REST API keeps working either way.'],
            'deny_adsbot_crawling' => ['Blocks Google AdsBot in robots.txt.', false, 'AdsBot checks landing pages for Google Ads; blocking it lowers ad quality.'],
        ] as $key => $row) {
            $add($g, $key, C::BOOL, $row[0], $row[1] === null ? ['why' => $row[2]] : $on($row[1], $row[2]));
        }
        $add($g, 'clean_permalinks_extra_variables', C::TEXT, 'Query parameters that clean_permalinks must keep, comma separated.', ['why' => 'Only matters when clean_permalinks is on.', 'max' => 500]);
        $add($g, 'search_character_limit', C::INT, 'Maximum length of an internal search term (needs search_cleanup).', ['min' => 1, 'max' => 500] + $on(50, 'Yoast\'s default; real searches are short.'));

        // ------------------------------------------------------------------ llms.txt
        $g = 'llms_txt';
        $add($g, 'enable_llms_txt', C::BOOL, 'Lets Yoast generate /llms.txt (a summary of the site for AI assistants).', ['why' => 'Use either Yoast\'s llms.txt or this plugin\'s (set_site_file / generate_llms_txt), not both; list_site_files shows who serves the file.']);
        $add($g, 'llms_txt_selection_mode', C::ENUM, 'How the pages in llms.txt are chosen: auto (Yoast picks) or manual (the pages below).', ['allowed' => ['auto', 'manual'], 'why' => 'manual when the business wants to name its key pages itself.']);
        foreach (['about_us_page' => 'about us', 'contact_page' => 'contact', 'terms_page' => 'terms', 'privacy_policy_page' => 'privacy policy', 'shop_page' => 'shop'] as $key => $label) {
            $add($g, $key, C::ID, 'llms.txt (manual mode): the ' . $label . ' page (page ID).', ['kind' => 'page', 'why' => 'Only in manual mode.']);
        }
        $add($g, 'other_included_pages', C::ID_LIST, 'llms.txt (manual mode): other pages to list (page IDs).', ['kind' => 'page', 'why' => 'Only in manual mode: the service pages.']);

        return $c;
    }

    /**
     * Yoast settings this tool deliberately does not change, with the reason.
     *
     * @return array<int, array{settings: string, reason: string}>
     */
    public static function notSettable(): array
    {
        return [
            ['settings' => 'tracking (usage tracking)', 'reason' => 'A privacy choice of the site owner: set it in wp-admin.'],
            ['settings' => 'enable_ai_generator (Yoast AI)', 'reason' => 'Needs the owner\'s consent and a Yoast account connection in wp-admin.'],
            ['settings' => 'myyoast-oauth, semrush_tokens, semrush_country_code, wincher_tokens, wincher_website_id, wincher_automatically_add_keyphrases, site_kit_*', 'reason' => 'Account connections and their tokens: the owner connects them in wp-admin; tokens are secrets and are never read or written here.'],
            ['settings' => 'licence keys and subscriptions of Yoast SEO Premium and its add-ons', 'reason' => 'Secrets tied to the owner\'s Yoast account.'],
            ['settings' => 'deny_ccbot_crawling, deny_google_extended_crawling, deny_gptbot_crawling (blocking AI crawlers in robots.txt)', 'reason' => 'The free plugin stores these switches but does nothing with them (checked in the source of 28.9): they belong to Yoast SEO Premium, which could not be tested. To block AI crawlers now, write the rules in robots.txt yourself (set_site_file).'],
            ['settings' => 'enable_index_now, index_now_key (IndexNow), enable_link_suggestions, algolia_integration_active, mastodon_url, social-title-*, social-description-*, social-image-* (social templates), AI features, redirects', 'reason' => 'Yoast SEO Premium features. Premium could not be tested with this plugin, so these are not changed and not verified.'],
            ['settings' => 'site_type, has_multiple_authors, environment_type, configuration_finished_steps, workouts_data, dismissed notices, show_onboarding_notice', 'reason' => 'State of Yoast\'s first-time configuration and its notices, not settings.'],
            ['settings' => 'version, indexing_*, indexables_*, permalink_structure, home_url, category_base_url, tag_base_url, import_cursors, last_known_*', 'reason' => 'Internal state Yoast maintains itself.'],
            ['settings' => 'blogdescription (the tagline on Yoast\'s Site basics screen)', 'reason' => 'A WordPress setting: use set_site_identity.'],
            ['settings' => 'wpseo_ms (network settings on multisite)', 'reason' => 'Network-wide access rules belong to the network administrator.'],
            ['settings' => 'person_name', 'reason' => 'Yoast takes the name from the selected user (company_or_person_user_id).'],
        ];
    }

    /** @param array<string, string> $map */
    private static function pairs(array $map): string
    {
        $out = [];
        foreach ($map as $k => $v) {
            $out[] = $k . ' = ' . $v;
        }
        return implode(', ', $out);
    }
}

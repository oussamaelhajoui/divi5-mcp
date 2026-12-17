# Changelog

What changed in each version of Divi 5 MCP, newest first. The same notes ship inside the plugin as `divi5-mcp/readme.md`.

## 0.18.0 - 2026-12-17

New: the AI can update this plugin by itself. update_self without a zip looks up the newest release, lets the site download it and check it against the checksum of the release, shows the current and the new version with the changelog, and installs it after your go-ahead, with the same health check and automatic rollback as before. It is the same update wp-admin offers; when the site is current it says so. Installing a zip of your own still works.

## 0.17.0 - 2026-12-17

New: tools for the settings of Elho Modules for Divi 5. Per page the AI can read and change the plugin's SEO fields, design style, image and preload rules, with a snapshot to go back to, and it says for every SEO tag which system prints it on the front end (the plugin, the SEO plugin or WordPress) and warns when a value would be printed twice or not at all. Site-wide it can change the SEO defaults; switching on "delete all data on uninstall" is a dangerous tool with a preview of what would be lost. The plugin's code fields (head, after body, before the end of the body) are in the group site_code under the same rules as set_site_code. There is an audit with a fix for each finding and counts of the quote requests; a masked list of requests is in a group that is off by default. Safer: a write that would change the address a quote form mails its requests to is refused until the user agreed (confirm_recipient_change), whichever tool writes the layout; a plugin can declare such fields for its own modules. Fixed: the delivery check no longer reports missing alt texts for the before/after module when they are filled in.

## 0.16.0 - 2026-12-17

New: Divi 5 modules that come from other plugins are first-class. The AI can list them (list_third_party_modules), read their fields and defaults, start from a starter, and read, build and edit pages that use them, with the same rules for parent and child modules as Divi's own; extra settings that a plugin stores on Divi sections, rows and columns survive every edit. A plugin can describe its modules to the AI through the filter divi5_mcp_module_descriptors (see the README). Built in: descriptions of all 51 module definitions of Elho Modules for Divi 5, which is now a supported plugin. The integrations were run against the newest versions of the supported plugins: Yoast SEO 29.1, WP Mail SMTP 4.11.0, Wordfence 9.2.1, Rank Math 1.0.285, All in One SEO 5.0.6.2, TranslatePress 3.4.3, Advanced Custom Fields 6.8.13.1, Secure Custom Fields 6.9.12, SiteGround Speed Optimizer 7.8.7 and SVG Support 2.6.5.

## 0.15.0 - 2026-11-29

New: support for the Offerte Wizard plugin. The AI can read and change all its settings through the plugin's own validation, with snapshots to go back to: prices, texts, mails, colours, the floor plan mode and every tracking option (mode, event name, what is sent, the parameter mapping, the extra GA4 event, the data layer name, the personal-data switch, the currency and the Tag Manager container). A preview shows exactly which event and parameters the wizard would send. There is an audit with fixes, a tool that finds the pages the wizard is on, and counts of the quote requests; a masked list of requests is in a group that is off by default. The AI key and the update address cannot be changed, and a new recipient or sending personal data to analytics needs an explicit confirmation.

## 0.14.5 - 2026-11-29

The guide for the AI knows Divi 5.19.1: three new options (static positioning, backgrounds for menu links, excluding sticky and current posts from a list) and twelve bugs that Divi 5.19 fixed, with what to do on a site that still runs an older Divi. A site on Divi 5.18.2 or older now gets that list.

## 0.14.4 - 2026-11-29

The upload instructions the AI gets name the helper scripts at their new place, scripts/sh/upload-media.sh and scripts/powershell/upload-media.ps1. For developers: every script now has a shell version for macOS and Linux next to the PowerShell one, and GitHub runs them on Linux for every push.

## 0.14.3 - 2026-11-29

The licence is now MIT with the Commons Clause: free to use and to change, with the copyright notice kept; selling the plugin, or a product or service built mainly on it, needs a commercial licence from the author. Versions up to 0.14.2 stay available under GPL-2.0-or-later. The repository has a TOOLS.md with every tool per group.

## 0.14.2 - 2026-11-29

Settings > Divi 5 MCP also lists the clients that connect with a WordPress application password (name, user, last used) and counts them in the header; before, only apps connected through the consent screen were shown. A tab opened through its address starts at the top of the page. "View details" under Plugins now shows the author, a clear description, how to get started, screenshots, a readable list of the supported plugins and the changelog of every version, also when no update is waiting; the plugin has a banner and an icon.

## 0.14.1 - 2026-11-29

Settings > Divi 5 MCP has a new look: a status header, tabs (Connect, Tool groups, Plugins, Activity, Updates and system), an app chooser with copy buttons, switches for the tool groups with a name and a description for each group, and the dangerous groups listed last. Nothing was removed.

## 0.14.0 - 2026-11-29

Connect without an application password: Claude, ChatGPT, Claude Code, Codex and Cursor can connect with only the MCP address; an administrator approves on a consent screen, and Settings > Divi 5 MCP lists the connected apps with a Revoke button and has a master switch for all MCP access. Application passwords keep working. New tools: canvases (side panels, popups, mobile menus), clean-up of unused presets and variables, icon search, lock and duplicate a module, Divi components and slots, Advanced Custom Fields and Secure Custom Fields, moving a design from one site to another, and check_page_ready, the check before a page goes live. The guide knows Divi 5.3 to 5.18 and all seven breakpoints.

## 0.13.0 - 2026-11-27

The SEO tools now follow the SEO plugin of the site: Yoast SEO and Rank Math next to All in One SEO, including their settings. New integrations: WP Mail SMTP, WP Activity Log, Wordfence Security, Site Kit by Google, GTM4WP, Gravity Forms with its Google Analytics add-on, 301 Redirects and SVG Support. The supported plugins are listed here, in the details window and on Settings > Divi 5 MCP.

## 0.12.2 - 2026-11-26

A new version shows up within an hour instead of after up to twelve, and right away after "Check for updates". A short outage of the release location no longer hides an update that was already known.

## 0.12.1 - 2026-11-26

Settings > Divi 5 MCP now opens with "Version and updates": the installed version, the latest version with its notes, a button to update right there and a button to check for updates. The Plugins list has a "Check for updates" link next to Deactivate.

## 0.12.0 - 2026-11-26

Updates now arrive through WordPress itself: a new version shows up under Plugins and installs with one click, or automatically when you enable auto-updates for this plugin. Every download is checked against the checksum of the release. Settings > Divi 5 MCP has a "Check for updates now" button.

## 0.11.1 - 2026-11-23

Tokens survive an object-cache flush (translation hashes, upload and preview links). The language may be left out when the site has one translation language. set_translations matches an original that was sent with other markup.

## 0.11.0 - 2026-11-23

New: duplicate_page, structured data per page (FAQ, service, how-to, article or custom JSON-LD), list_themes and update_theme, code in the head and footer, child theme files with a health check and automatic rollback, text files such as llms.txt, the PHP error log, full Lighthouse reports in parts and the Divi performance settings.

## 0.10.1 - 2026-11-22

Fixes from the review of 0.10.0 in the TranslatePress settings, the SiteGround settings and the hardening tools (restore with a dry run, stricter flags, confirmation before a URL change).

## 0.10.0 - 2026-11-22

New: TranslatePress settings, the language switcher and the translation status of the site; SiteGround Speed Optimizer settings with profiles and SiteGround Security settings; plugin search on wordpress.org; header and footer examples for the Theme Builder.

## 0.9.0 - 2026-11-22

New: update_self installs a new version of this plugin from an uploaded zip, with a health check and automatic rollback; the hardening audit and its apply and restore tools; set_user_password. Protected accounts replace the earlier administrator limits. Dangerous tools use one two-step confirmation; the owner-only codes and the application-password lock-down were removed.

## 0.8.0 - 2026-11-22

New: Divi design variables and presets, the Theme Builder tools with a dry run, the site administration tools (plugins, users, settings) behind confirmation codes, an hourly limit and the audit log, menus and site identity, the local business profile and trashing media. The authoring guide is split into a core guide and topics.

## 0.7.0 - 2026-11-21

New: module starters, a module chooser and structure hints, so content lands in the right Divi module. Page CSS stays safe when storage drops characters or a minifier strips comments.

## 0.6.3 - 2026-11-21

The CSS filter validates URLs with a single tokenizer that follows the CSS specification.

## 0.6.2 - 2026-11-21

The CSS filter normalises newlines and refuses ambiguous input.

## 0.6.1 - 2026-11-21

New: upload local media through a one-time upload link, a read-only lookup in the Divi source, and a fuller SEO audit on every created or reviewed page. Fixes from the security review of 0.6.0 (CSS url bypass, SEO scope, WebP metadata).

## 0.6.0 - 2026-11-21

New: the attribute reference, page CSS, the media list and richer design examples. Preview links can no longer poison caches, and set_seo always reports what was stored.

## 0.5.0 - 2026-11-21

New: the design system, design rules, preview links, the SEO audit and the All in One SEO fields per page. Media imports are stricter.

## 0.4.0 - 2026-11-21

New: the design cookbook, module fields, media import and awareness of the active plugins. Edits need the hash of what they change and always leave a restore point.

## 0.3.1 - 2026-11-21

Exact restore points, template handling, a safe replace_page and stricter structure validation.

## 0.3.0 - 2026-11-21

New: the page, module, guide and version tools on a lossless Divi layout core (parse, edit and write back without losing markup), with a layout validator that follows the conventions of the site.

## 0.2.1 - 2026-11-21

The inspection tools report every meta field, and clone_as_draft checks the rights for each post.

## 0.2.0 - 2026-11-21

New: read-only inspection tools and clone_as_draft.

## 0.1.0 - 2026-11-21

First version: the MCP endpoint (initialize, ping, tools/list, tools/call) with tool groups and capability checks.

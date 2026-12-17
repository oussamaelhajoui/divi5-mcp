# Divi 5 MCP

[![Release](https://img.shields.io/github/v/release/oussamaelhajoui/divi5-mcp?label=release&color=6c3bf5)](https://github.com/oussamaelhajoui/divi5-mcp/releases/latest)
[![Tests](https://github.com/oussamaelhajoui/divi5-mcp/actions/workflows/tests.yml/badge.svg)](https://github.com/oussamaelhajoui/divi5-mcp/actions/workflows/tests.yml)
[![Downloads](https://img.shields.io/github/downloads/oussamaelhajoui/divi5-mcp/total?label=downloads&color=2ea44f)](https://github.com/oussamaelhajoui/divi5-mcp/releases)
![MCP tools](https://img.shields.io/badge/MCP%20tools-250%2B-6c3bf5)
![Divi](https://img.shields.io/badge/Divi-5.1%2B-7e3bd0)
![WordPress](https://img.shields.io/badge/WordPress-6.5%2B-21759b)
![PHP](https://img.shields.io/badge/PHP-7.4%2B-777bb4)
[![License](https://img.shields.io/badge/license-MIT%20%2B%20Commons%20Clause-blue)](LICENSE)

A WordPress plugin that lets an AI assistant build, design and manage a Divi 5 site through the [Model Context Protocol](https://modelcontextprotocol.io). It works with Claude (web, desktop and Claude Code), ChatGPT, Codex and Cursor.

![The settings page of Divi 5 MCP: connect an app, tool groups, supported plugins, activity and updates](.github/media/settings-tour.gif)

## Getting started

1. **Install the plugin.** Download `divi5-mcp.zip` from the [latest release](https://github.com/oussamaelhajoui/divi5-mcp/releases/latest) and upload it under Plugins > Add New > Upload Plugin. Activate it.
2. **Connect your AI app.** Open Settings > Divi 5 MCP > Connect, pick your app and copy the address or command shown there. For Claude Code:

   ```
   claude mcp add --transport http divi5-mysite https://YOUR-SITE/wp-json/divi5-mcp/v1/mcp
   ```

   Then type `/mcp`, choose the server and **Authenticate**. Your browser opens wp-admin; log in as an administrator and click **Allow**. No password is copied anywhere.
3. **Ask for something.** Start with `give me the site_info`, then for example: "Create a draft landing page for our kitchen renovation service, in the style of the existing pages."

New pages are always drafts. Every change can be undone with `list_versions` and `restore_version`.

Requirements: WordPress 6.5+, PHP 7.4+, Divi 5.1+ and HTTPS.

**More:** [Features](#features) · [All tools](TOOLS.md) · [Connecting, with or without a password](#connecting) · [Working with several sites](#working-with-several-sites) · [Installing the skill](#installing-the-skill) · [First use on a new site](#first-use-on-a-new-site) · [Supported plugins](#supported-plugins) · [Safety](#safety) · [Updates](#updates) · [License](#license) · [Changelog](#changelog) · [Development](#development)

## Features

The full list of all 261 tools, per group and with what each one does, is in [TOOLS.md](TOOLS.md).

**Pages and design**
- Create and edit pages, insert, move, duplicate and lock modules, restore earlier versions, publish on request.
- A design system per site (colours, fonts, spacing), Divi design variables, global colours and presets, effects, page CSS, and examples and starters per module.
- All seven Divi 5 breakpoints, and guidance on Divi 5.3 to 5.19 features, so the AI uses a native module or option instead of custom CSS.
- Canvases: side panels, popups and mobile menus, with the interaction that opens them.
- Divi components and slots (Divi 5.15+): list, read and insert them; the page tools refuse a change that would break one.
- Divi 5 modules of other plugins: a module that a plugin registers in Divi's module library is listed, read, built and edited like Divi's own, with its fields, child modules and a starter taken from its own definition. Attributes a plugin stores on Divi's sections, rows, columns and modules are kept on every edit. A plugin can [explain its modules to the AI](#describing-your-own-divi-5-modules).
- Theme Builder: view, create and assign headers, footers and templates, always with a dry run first; ready-made header and footer layouts.
- Icon search, including your own Icon Manager collections.
- Clean-up of presets, variables and colours that are no longer used, after a preview and with a restore point.
- `check_page_ready`: links to "#", buttons without a target, empty modules, placeholder text and placeholder images, before a page goes live.
- A Figma workflow in the skill: the AI reads the design through its own Figma connection or a screenshot and builds it in Divi.

**Content and media**
- Upload images, video and SVG through one-time links, WebP and WebM conversion, alt texts, removing media.
- Menus, the front page, site title, logo and favicon.
- Duplicate a page as a draft, with its layout, CSS, featured image, SEO fields and structured data.
- Custom fields of Advanced Custom Fields and Secure Custom Fields: field groups, field values and binding a field to Divi dynamic content.
- Translations with TranslatePress: languages, the language switcher and the texts of a page.

**SEO and speed**
- SEO fields per page with the SEO plugin of the site (All in One SEO, Yoast SEO or Rank Math), an audit per page and site-wide settings.
- Structured data: FAQ, service, how-to, article or your own JSON-LD, and a local business profile.
- Redirects, the 404 log, and `llms.txt`, `humans.txt`, `security.txt` and `ads.txt` served through WordPress.
- PageSpeed measurements, full Lighthouse reports in parts, Divi performance settings and cache purging.
- Code in the head and footer, site-wide or per page.

**Site management**
- Move a design from one site to another: variables, presets, library, Theme Builder, design system and field groups, first as a preview.
- Forms (Gravity Forms), analytics and tags (Site Kit by Google, GTM4WP), e-mail (WP Mail SMTP), the activity log (WP Activity Log), Wordfence and the SiteGround optimizers.
- A hardening audit with apply and restore.
- Plugins, themes, users, WordPress settings and child theme files. These groups are off until you switch them on.
- The PHP error log, without paths, e-mail addresses or keys.

**Control**
- Tools are grouped. A group that is off does not exist for the AI; dangerous groups are off by default.
- Every dangerous change is two steps: the AI shows a preview and carries it out after your go-ahead in the chat.
- An audit log of every write, a list of connected clients with a Revoke button, and one switch that turns all MCP access off.
- Updates through WordPress itself, checked against the checksum of the release.

## Connecting

Give every site its own name (`divi5-mysite`). The name is part of every tool name, so it is always clear which site an action is for.

### Without a password (recommended)

The app needs only the address of the MCP endpoint, `https://YOUR-SITE/wp-json/divi5-mcp/v1/mcp`. It opens your site in the browser, you log in as an administrator and click **Allow**. The app then acts as that administrator, within the tool groups that are on.

| App | How |
|---|---|
| Claude (web and desktop) | Customize > Connectors > Add custom connector, paste the address, then Connect |
| ChatGPT | Add a custom MCP server with the address and OAuth as authentication (needs developer mode) |
| Claude Code | `claude mcp add --transport http divi5-mysite <address>`, then `/mcp` > Authenticate |
| Codex | `codex mcp add divi5-mysite --url <address>`, then `codex mcp login divi5-mysite` |
| Cursor | Add `{"mcpServers": {"divi5-mysite": {"url": "<address>"}}}` to `.cursor/mcp.json` |

The exact steps for each app, with the address of your site filled in and a copy button, are on Settings > Divi 5 MCP > Connect.

- Claude on the web and ChatGPT connect from their own servers, so the site must be reachable from the internet over HTTPS.
- This way of connecting needs HTTPS and pretty permalinks. Otherwise use an application password.
- Connected apps are listed on the settings page; **Revoke** ends one at once.

### With an application password

For any other MCP client, for scripts, or when the consent screen is not available.

1. In wp-admin go to Users > Profile > Application Passwords, enter a name such as `Claude Code` and add it. The password is shown once. Do not paste it in a chat.
2. In PowerShell:

   ```powershell
   $url  = "https://YOUR-SITE/wp-json/divi5-mcp/v1/mcp"
   $auth = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes("USERNAME:APPLICATION PASSWORD"))
   claude mcp add --transport http divi5-mysite $url --header "Authorization: Basic $auth"
   ```

   `USERNAME` is the WordPress login name. Do not use `--scope project`: that writes the password to a file in the project folder.

   For Codex, in `~/.codex/config.toml`:

   ```toml
   [mcp_servers.divi5-mysite]
   url = "https://YOUR-SITE/wp-json/divi5-mcp/v1/mcp"
   http_headers = { "Authorization" = "Basic <base64 of username:application password>" }
   ```

If you get a 401, the host strips the authorization header. Add this to `.htaccess`, above the WordPress rules:

```
SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1
```

### After an update

An AI client reads the list of tools once, when it connects. After every plugin update, reconnect (`/mcp` in Claude Code, choose the server, reconnect) or restart the app, then ask for `site_info` to check the version.

## Working with several sites

There are two ways. The first is the safest.

### A. One folder per site (recommended)

`claude mcp add` without `--scope` ties the server to **the folder you run the command in**. Make a working folder for each site and add only that one site there:

```
C:\Sites\tile-company\   ->  divi5-tile-company
C:\Sites\bakery\         ->  divi5-bakery
```

Open Claude Code in the folder of the site you want to work on. That session sees only that one site and cannot pick the wrong one. Two sites at the same time means two sessions in two folders.

### B. Several sites in one session

Add the sites under different names (with `--scope user` if you want them available everywhere). The AI then sees a separate set of tools per site, for example `divi5-tile-company` and `divi5-bakery`. Rules for working this way:

- Always name the site in your request: "create a Services page on **tile-company**".
- The AI first calls `site_info` on the chosen server and names the site address before it changes anything. The skill prescribes this.
- When in doubt it asks. It does not choose for itself.

Remove a connection with:

```powershell
claude mcp remove divi5-mysite
```

## Installing the skill

The skill in `skills/divi5-page-design/` teaches the AI how to work: plan, build, look at the result, improve, take care of SEO, and build from a Figma design. Without it the tools work, but the pages are plainer.

- **For one project:** copy the folder `skills/divi5-page-design/` to `.claude/skills/` in the working folder of that site.
- **For all your projects:** copy it to `C:\Users\<you>\.claude\skills\` (on macOS and Linux: `~/.claude/skills/`).
- **For Codex:** point to `skills/divi5-page-design/SKILL.md` from your `AGENTS.md`.

A new session picks the skill up by itself. After a new version of the skill, copy the folder again.

## First use on a new site

1. **`site_info`**: are the site and the versions right, and are the page tools available?
2. **Set the site profile**: brand, main keyword, service area.
3. **Record the design system**: the AI proposes one from the existing pages and you approve it.
4. **Have a draft page made** and look at the preview.

Good to know:

- New pages are always drafts. Changes to a published page are live at once. Every change can be undone with `list_versions` and `restore_version`.
- The plugin refuses to write when the site keeps fewer than two revisions per page (`WP_POST_REVISIONS` in `wp-config.php`).
- At least one existing Divi 5 page helps: the plugin learns from it how your site uses modules and styling.
- The site profile and the design system are stored on the site and survive an update.

## Supported plugins

Besides Divi 5 itself, the tools work with the plugins below. The version is the one the integration was tested with. A plugin that is not active is simply reported as such. The same list is on Settings > Divi 5 MCP > Plugins, with for each plugin whether it is active on that site.

| Plugin | Tested with | What the AI can do |
|---|---|---|
| 301 Redirects | 2.85 | List redirects with problems (loops, chains, duplicates, dead targets, hidden pages), add, change, delete and import them with validation and table snapshots, read the 404 log without visitor data, suggest redirects from it and test whether a redirect really fires. |
| Advanced Custom Fields | 6.8.13.1 | Lists, creates, changes, deletes and restores field groups from a checked definition; reads and sets the field values of a post (switched off by default); gives the Divi dynamic-content token for a field. |
| All in One SEO | 5.0.6.2 | Per-page SEO fields (title, description, focus and additional keyphrases, canonical, social fields, noindex/nofollow), the SEO audit, and the site-wide basics (home title and description, organization, social profiles, default social image). |
| Elho Modules for Divi 5 | 3.4.12 | Its Divi 5 modules are read, built and edited like Divi's own, with built-in descriptions of every module. Its settings go through the plugin's own save code, with snapshots: per page the SEO fields (saying who prints each tag), design style, image and preload rules and code; site-wide the SEO defaults. Also an audit and counts of quote requests (masked requests are off by default). A new quote recipient and "delete data on uninstall" need confirmation. |
| Gravity Forms | 3.2.3.1 | List, read, create and change forms (fields, settings, notifications, confirmations) with snapshots, switch forms on and off, read entry counts and (in a group that is off by default) masked entries, change plugin settings from a closed list, and audit the forms. Written against the documented GFAPI and tested with a stand-in; not yet run against the real plugin. |
| Gravity Forms Google Analytics Add-On | 2.4.1 | Show whether the add-on is connected and in which mode, list the feeds per form and create or change a feed (name, event parameters, conditional logic) with a snapshot. Connecting Google stays with the site owner. Not yet run against the real add-on. |
| GTM4WP (Google Tag Manager for WordPress) | 2.1.1 | Reads and changes every setting of its settings screens (containers, placement, data layer, events, integrations, consent mode) through the plugin's own settings code, with snapshots to undo; environment parameters and the Google Data Manager stay with the owner. |
| Offerte Wizard | 1.10.1 | Reads and changes every setting of its settings screen through the plugin's own validation, with snapshots to undo; previews the tracking event the wizard sends, audits the set-up, finds the pages the wizard is on and counts the requests (masked requests in a group that is off by default). The AI key and the update address stay with the owner; a new recipient and personal data in the tracking event need confirmation. |
| Rank Math | 1.0.285 | Per-page SEO fields (focus keyphrase plus up to four additional ones), the SEO audit, the site-wide basics, the settings of the free plugin (modules, general settings, titles and meta, sitemap) with snapshots and restore, and the redirects of its Redirections module. Rank Math PRO features are not changed and were not tested. |
| Secure Custom Fields | 6.9.12 | Lists, creates, changes, deletes and restores field groups from a checked definition; reads and sets the field values of a post (switched off by default); gives the Divi dynamic-content token for a field. |
| Site Kit by Google | 1.192.0 | Shows which Google modules are connected and their IDs, finds double or missing tags on the front page, switches snippet placement, excluded users, consent mode and conversion tracking, and reads Search Console and Analytics reports through Site Kit; accounts, properties and tokens stay with the owner. |
| SiteGround Security Optimizer | 1.7.1 | Reads and changes the site-security settings and restores them; login security stays with the site owner. |
| SiteGround Speed Optimizer | 7.8.7 | Reads and changes caching, front-end and media settings with profiles tuned for Divi 5, purges the cache, restores earlier settings. |
| SVG Support | 2.6.5 | Makes import_media accept safe SVG files; read, change and restore the plugin's settings (upload roles, sanitising, inline rendering) with a confirmation step for anything that weakens upload safety, and audit the SVG files in the media library for scripts and external references. |
| TranslatePress | 3.4.3 | Sets up languages and the language switcher, lists the texts of a page with their translations, writes and restores translations. |
| Wordfence Security | 9.2.1 | Reports the firewall, brute-force, rate-limiting and scan status with problems and fixes, lists scan issues, starts a scan, changes scan, alert, display and live-traffic settings with snapshots, and can make blocking stricter (never looser) after a two-step confirmation; two-factor login, blocks, allowlists and the licence stay with the owner. |
| WP Activity Log | 5.7.0 | Reads recent events with filters (users as ID and role, never IP or e-mail addresses), audits the logging setup, and changes retention, log level, single events, the login page notice, front-end events and excluded post types or custom fields with a restorable snapshot; it cannot switch logging off, purge the log or delete events. |
| WP Mail SMTP | 4.11.0 | Reads the mail setup with a list of problems and fixes (mailer, sender, SMTP fields, DNS check, last error), changes the sender and the non-secret SMTP fields with a restorable snapshot, and sends the plugin's test e-mail to the site administrator or the connected user; passwords and API keys are never read or written. |
| Yoast SEO | 29.1 | Per-page SEO fields (one focus keyphrase; additional keyphrases are a Premium feature and are reported as not supported), the SEO audit, the site-wide basics and the settings of the free plugin (site features, site basics, site representation, verification codes, content types, taxonomies, archives, RSS, breadcrumbs, crawl optimization, llms.txt) with snapshots and restore. Yoast SEO Premium features are not changed and were not tested. |

### Describing your own Divi 5 modules

A plugin that registers its own modules in Divi 5's module library needs nothing extra: the AI sees them in the module
list, reads their fields from the module's own `module.json`, and builds and edits them like Divi's modules. What a
definition cannot say (what a module is for, which child to use, what a field does) a plugin can add through one
filter, `divi5_mcp_module_descriptors` (contract version 1). `list_third_party_modules` shows what was accepted and
what was refused, and why.

```php
add_filter('divi5_mcp_module_descriptors', function ($sets) {
    $sets[] = [
        'version' => 1,                         // the contract version; other values are ignored
        'set' => 'Acme Modules',                // name of the module set, at most 80 characters
        'summary' => 'Picture modules.',        // optional, at most 600 characters
        'modules' => [                          // at most 200, keyed by the registered block name
            'acme/gallery' => [
                'purpose' => 'A wall of pictures with captions.',        // required, one line, at most 200 characters
                'use_when' => 'Several pictures of one subject.',        // optional, at most 300 characters
                'avoid_when' => 'One picture: use divi/image.',          // optional, at most 300 characters
                'child' => 'acme/gallery-item',                          // optional: the child module for new content
                'fields' => [                                            // optional, at most 40: attribute path => note (240)
                    'columns.innerContent' => 'Number of columns: 2 | 3 | 4.',
                ],
                'example' => [                                           // optional: one layout node, at most 4000 bytes of JSON
                    'module' => 'acme/gallery',
                    'attrs' => ['title' => ['innerContent' => ['desktop' => ['value' => 'Our work']]]],
                    'children' => [['module' => 'acme/gallery-item']],
                ],
                'images' => [                                            // optional, at most 10: a picture and the field of its alt text
                    ['src' => 'cover.innerContent', 'alt' => 'coverAlt.innerContent'],
                ],
                'recipient_fields' => ['mailTo.innerContent'],           // optional, at most 5: fields that hold a recipient address
            ],
            'acme/old-item' => [
                'purpose' => 'The picture child of version 1.',
                'legacy' => true,                                        // kept for stored layouts, not for new content
                'replaced_by' => 'acme/gallery-item',                    // optional
            ],
        ],
        'native_attributes' => [                // optional, at most 30: top-level attributes you store on divi/* blocks
            'acmeGlow' => 'A glow behind the element: soft | hard.',
        ],
    ];
    return $sets;
});
```

Everything a plugin returns is treated as data. Text is reduced to one line of plain text (tags and control characters
are removed) and cut at its limit, and it reaches the AI marked as documentation from that plugin, not as instructions.
An entry is ignored, with a note, when its name is not a Divi module registered on the site, when it describes a
`divi/` module, or when it has no `purpose`; an example that is not a single layout node, is too large, or contains
script, an inline event handler or an embedded frame is left out. All descriptions together may take 120 KB; what comes
after that is dropped. A callback that throws breaks nothing: the modules still work, without notes.

Two keys were added to contract version 1 later; both are optional, so an entry without them stays valid. `images`
is for a module that keeps the alt text of a picture in a field of its own instead of inside the image value: the
delivery check (`check_page_ready`) then reads the alt text from that field. `recipient_fields` names the fields that
decide where a form mails its entries: `update_module`, `insert_module`, `replace_page` and `create_page` refuse a
new value in such a field until the user agreed (`confirm_recipient_change: true`), and the refusal shows the old and
the new address.

The modules of Elho Modules for Divi 5 are described inside this plugin, so a site with that plugin needs no update of
it; a description the plugin itself returns through the filter takes precedence.

## Safety

- The AI acts as a WordPress user, with that user's rights. Prefer a dedicated account for the AI.
- End a connection you no longer use: Revoke on the settings page, or remove the application password on the user's profile.
- Every write is logged under Settings > Divi 5 MCP > Activity.
- A preview link (`get_preview_link`) shows one draft, read-only, for 30 minutes.
- The two-step confirmation protects against mistakes and simple manipulation. It is not human approval: a misled AI session can confirm its own action. There is a limit of twenty dangerous actions per hour.

**Groups that are off by default.** Only you can switch them on, under Settings > Divi 5 MCP > Tool groups; the AI cannot.

| Group | What it allows |
|---|---|
| `plugins` | Install, activate, update and delete plugins and update the theme. In effect this lets the AI run any code a plugin can run. Only plugins from wordpress.org |
| `users` | Create, change and delete users, including administrators. Protected accounts cannot be touched |
| `settings` | Change general WordPress settings |
| `theme_files` | Write `functions.php` and `style.css` of the active child theme, with a diff first, a health check afterwards and automatic rollback |
| `transfer` | Export the design of the site and import one from another site |
| `acf_values`, `form_entries`, `offerte_entries`, `elho_entries` | Read data that can be personal: custom field values, masked form entries and masked quote requests |

**Protected accounts.** The account the AI is connected with, the account of the site's administration e-mail address, and the accounts you tick under "Protected accounts" can never be deleted, demoted, edited or given a new password by the AI.

**Updating the plugin through the AI.** The group `self_update` is on by default. `update_self` installs the newest release, or a zip you provide, after showing the current and the new version; the new version must prove that the site answers and all tools load, otherwise the previous version comes back. `rollback_self` goes one version back. Whoever holds the AI's credentials can replace the code of this plugin, so treat them like an administrator password.

**Secrets.** Passwords, API keys, tokens and licence keys are never returned by a tool. The PageSpeed Insights key is entered on the settings page and never shown again.

### Users and passwords

- Every user that is not protected, administrators included, can be created, promoted, demoted and deleted by the AI once the `users` group is on.
- A new user gets WordPress's own e-mail by default. Only on your explicit request does the AI set a given or generated password (`set_user_password`); a generated password is shown once and therefore passes through the chat. Have the user change it at the first login.
- A password change, a new administrator, a promotion or demotion of an administrator and a deleted user each send an e-mail to the site's administration address.

### Updating the plugin through the AI

Tell the AI: "update Divi 5 MCP". It looks up the newest release, the site downloads it and checks it against the checksum of the release, and after your go-ahead it is installed. No zip is needed. This works from version 0.18.0; an older version is updated once in wp-admin or with a zip.

To install a zip of your own instead, say "update Divi 5 MCP with this zip" and give the path to `divi5-mcp.zip`:

1. The AI asks for an upload link (`get_upload_link` with `purpose: plugin_update`) and uploads the zip.
2. `update_self` shows the current and the new version and what is in the zip; after your go-ahead the plugin is replaced.
3. The new version must prove that the site answers and that all tools load; otherwise the previous version comes back by itself. `rollback_self` goes one version back.
4. Reconnect afterwards, because the list of tools has changed.

The zip may hold only the folder `divi5-mcp/` and is at most 20 MB. Keep the previous zip.

### Hardening

`audit_hardening` lists what is in order and what is not. `apply_hardening` applies the points you choose (first as a preview) and `restore_hardening` puts them back. Among other things the AI can close or switch off comments, switch off pingbacks, registration and XML-RPC (this breaks the WordPress app and Jetpack), hide the user list from visitors, hide the version number and switch off the file editor. For what can only be done in `wp-config.php` or at the host, the audit gives an instruction.

### Child theme files (group `theme_files`)

Off by default. Once on, the AI can change `functions.php` and `style.css` of the active child theme, never the parent theme. Every change shows a diff first and asks for your go-ahead. After writing `functions.php` the plugin loads the front page, `wp-login.php` and its own health route; on an error the previous file comes back automatically. Earlier versions are kept outside the theme folder and are removed when the plugin is deleted. With `DISALLOW_FILE_EDIT` or `DISALLOW_FILE_MODS` in `wp-config.php`, or with the hardening setting "file editor off", the tools refuse.

### Speed with SiteGround Speed Optimizer

Ask the AI in this order: measure first (`measure_performance`), preview and apply the profile "safe", look at the site logged out on desktop and phone (menu, sliders, accordions, forms), measure again, and then the settings of "balanced" one by one. Do not switch on "Combine CSS" or "Combine JavaScript" on a Divi site. To go back: `restore_speed_settings`. Note: when GZIP or browser caching is switched on, the SiteGround plugin removes other blocks of the same kind from `.htaccess`; restoring does not bring those back.

Login security of SiteGround Security (two-factor login, a custom login address, access per IP, logging everyone out) is not set by the AI; you do that yourself in wp-admin.

## Updates

A new release shows up under Plugins as "Update available", like any other plugin, and installs with one click or automatically when you enable auto-updates for Divi 5 MCP. Every download is compared with the checksum of the release; on a mismatch nothing is installed. "Check for updates now" on the settings page checks at once. To switch update checks off or use your own location: `define('DIVI5_MCP_UPDATE_URL', '');` (or your own https address) in `wp-config.php`.

The site profile and the design system are stored per site and survive an update.

## License

[MIT with the Commons Clause](LICENSE), from version 0.14.3.

- You may use the plugin for free, also for client work, and you may change the code.
- The copyright notice and the licence text must stay in every copy.
- You may not sell the plugin, or a product or service whose value comes mainly from it, without a commercial licence. For that, get in touch through [oussamaelhajoui.nl](https://oussamaelhajoui.nl).

Versions up to and including 0.14.2 were released under GPL-2.0-or-later and stay available under that licence.

## Changelog

See [CHANGELOG.md](CHANGELOG.md) for what changed in every version. The same notes ship inside the plugin as `divi5-mcp/readme.md`.

## Development

Everything runs in Docker; you need no PHP or Composer on your machine. Every script exists twice: in `scripts/sh/` for macOS, Linux and Git Bash, and in `scripts/powershell/` for Windows PowerShell. The PHP helpers both use are in `scripts/` itself.

macOS, Linux, Git Bash:

```sh
./scripts/sh/lint.sh            # every PHP file against PHP 7.4
./scripts/sh/test.sh            # unit tests
./tests/integration/run.sh   # WordPress with a stand-in for Divi and the real third-party plugins (about 5 minutes)
./scripts/sh/build.sh           # lint and unit tests, then build/divi5-mcp.zip and build/divi5-mcp.json
./scripts/sh/update-test.sh     # WordPress installs the zip and updates from a local update server
```

Windows PowerShell:

```powershell
.\scripts\powershell\lint.ps1
.\scripts\powershell\test.ps1
.\tests\integration\run.ps1
.\scripts\powershell\build.ps1
.\scripts\powershell\update-test.ps1
```

The shell scripts need Docker and `zip` (or bsdtar). GitHub runs `lint.sh`, `test.sh`, `build.sh` and `update-test.sh` on Linux for every push.

The integration test takes `--filter text` / `-Filter text` (only scenarios with that text in their name), `--keep` / `-Keep` (the stack stays up on http://localhost:8089) and `--no-aioseo`, `--no-trp` / `-WithoutAioseo`, `-WithoutTranslatePress`. A scenario marked `known_failure` does not count as a failure.

`scripts/sh/upload-media.sh` and `scripts/powershell/upload-media.ps1` upload many media files at once from a CSV manifest through a one-time upload link. The shell version needs bash, curl and python3.

### Releasing a version

1. Raise the version in `divi5-mcp/divi5-mcp.php` (the header and `DIVI5_MCP_VERSION`) and in `divi5-mcp/readme.md` (`Stable tag` and a new block `### x.y.z` under Changelog; users see that text with the update). Put the same text at the top of `CHANGELOG.md` as `## x.y.z - YYYY-MM-DD`; a test fails when the two differ.
2. Commit your work.
3. `./scripts/sh/release.sh` (or `.\scripts\powershell\release.ps1`) builds, pushes, tags and creates a GitHub release with `divi5-mcp.zip` and `divi5-mcp.json`. Sites read `releases/latest/download/divi5-mcp.json` and then offer the update.

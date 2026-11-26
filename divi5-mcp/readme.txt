=== Divi 5 MCP ===
Requires at least: 6.5
Requires PHP: 7.4
Stable tag: 0.12.2
License: GPL-2.0-or-later

Lets AI assistants such as Claude Code and Codex build and manage a Divi 5 site through the Model Context Protocol.

== Description ==

The plugin adds one REST endpoint that speaks the Model Context Protocol. An AI client connects with a WordPress
application password and acts as that user. Tools are grouped; dangerous groups are off by default and every
dangerous change needs a preview and a confirmation. Settings, the connect command and the audit log are under
Settings > Divi 5 MCP.

== Changelog ==

= 0.12.2 =
A new version shows up within an hour instead of after up to twelve, and right away after "Check for updates". A short outage of the release location no longer hides an update that was already known.

= 0.12.1 =
Settings > Divi 5 MCP now opens with "Version and updates": the installed version, the latest version with its notes, a button to update right there and a button to check for updates. The Plugins list has a "Check for updates" link next to Deactivate.

= 0.12.0 =
Updates now arrive through WordPress itself: a new version shows up under Plugins and installs with one click, or automatically when you enable auto-updates for this plugin. Every download is checked against the checksum of the release. Settings > Divi 5 MCP has a "Check for updates now" button.

= 0.11.1 =
Tokens survive an object-cache flush (translation hashes, upload and preview links). The language may be left out when the site has one translation language. set_translations matches an original that was sent with other markup.

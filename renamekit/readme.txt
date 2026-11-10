=== RenameKit ===
Contributors: reelastechnologies
Tags: media library, file names, rename, images, seo
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Clean up media file names automatically when you upload images.

== Description ==

Cameras and phones produce file names like `IMG_9402.jpg`. RenameKit tidies every new upload so your media library stays clean and your image URLs are readable.

**What it does on upload**

* Lowercases the file name.
* Converts accented letters to plain ASCII (for example, é becomes e).
* Replaces spaces and symbols with hyphens and collapses repeats.
* Limits the name to 80 characters and keeps the file extension.
* Optionally removes camera prefixes such as `IMG_`, `DSC_` and `PXL_`.
* Optionally builds names from a pattern using the tokens `{site}`, `{post_title}`, `{date}` and `{original}`.

If a file with the same name already exists, WordPress adds a numeric suffix as usual.

The plugin works with zero configuration. Settings are under Media > RenameKit.

RenameKit does not send any data to external services.

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/`, or install it from the Plugins screen.
2. Activate the plugin.
3. Optional: open Media > RenameKit to adjust the rules.

== Frequently Asked Questions ==

= Does this rename files that are already in my media library? =

Not yet. This version cleans names of new uploads only.

= Will it change the names of files I upload with other plugins? =

It applies to files that go through the standard WordPress upload and sideload handlers.

== Changelog ==

= 0.1.0 =
* Initial release: clean file names on upload, camera prefix removal, name patterns and a settings page.

== Upgrade Notice ==

= 0.1.0 =
Initial release.

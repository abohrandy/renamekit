=== Reelas Image Renamer ===
Contributors: reelastechnologies
Tags: media library, file names, rename, images, alt text
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.3.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Clean media file names on upload, rename existing images safely with undo, and find images that are missing alt text.

== Description ==

Cameras and phones produce file names like `IMG_9402.jpg`, and most uploads have no alt text. Reelas Image Renamer tidies new uploads automatically, lets you rename existing images without breaking your pages, and shows you which images still need alt text.

**Clean names on upload (automatic)**

* Lowercases the file name and converts accented letters to plain ASCII (for example, é becomes e).
* Replaces spaces and symbols with hyphens, limits the length and keeps the file extension.
* Optionally removes camera prefixes such as `IMG_`, `DSC_` and `PXL_`.
* Optionally builds names from a pattern using the tokens `{site}`, `{post_title}`, `{date}` and `{original}`.

**Rename an existing image safely**

* Open an image in the Media Library, type a new name and click Update.
* The original file and every generated size are renamed together, including scaled and retina copies and WebP or AVIF files next to them.
* Links are updated in posts and pages (content and excerpts), post meta and options, including data stored by page builders. Comments, category and user fields, and the tables of other plugins are not searched. The plugin never runs a blind find and replace.
* If anything goes wrong, everything is put back automatically.
* Every rename is recorded under Media > Reelas Image Renamer > Log, and one click on Undo restores the files and the links. Edits you made to your content after the rename are kept. Log entries are kept for 30 days by default.
* Renaming is switched off, with a clear message, when media is offloaded to a cloud service or the file is outside the uploads folder.

**Find images that need alt text**

* Media > Reelas Image Renamer > Alt text lists every image without alt text, with search and date filters.
* Type the alt text and save it right in the list.
* Mark purely decorative images so they are not listed.

**WP-CLI**

* `wp reelas-image-renamer rename <id> <new-name> [--dry-run]`
* `wp reelas-image-renamer undo <log-id>`
* `wp reelas-image-renamer log`

Reelas Image Renamer does not send any data to external services. Back up your site before renaming many files; undo covers a rename, but a backup is your safety net.

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/`, or install it from the Plugins screen.
2. Activate the plugin.
3. Optional: open Media > Reelas Image Renamer to adjust the upload rules.

== Frequently Asked Questions ==

= Will renaming break my images? =

Reelas Image Renamer updates the file, all its sizes, the media record and the links in your posts, pages, post meta and options, and it can undo the change. Comments, category and user fields, and the tables of other plugins are not searched, so an image linked only there will need its link fixed by hand. It refuses to run when it cannot do so safely, for example when media is stored on a cloud service.

= Which page builders are supported? =

Links are updated in posts, pages, post meta and options, including the data formats used by Elementor, Divi, Bricks, Beaver Builder and the block editor. Page builder data kept in other tables, comments, and category and user fields are not searched. Page builders that keep generated CSS files may need their cache cleared; Reelas Image Renamer does this for the ones it recognises.

= Does it rename files that are already in my media library in bulk? =

Not yet. You can rename one file at a time, or use WP-CLI.

= Can I undo a rename? =

Yes, from Media > Reelas Image Renamer > Log, for as long as the entry is kept (30 days by default).

= Does it work with media stored in the cloud? =

No. Reelas Image Renamer detects common offload plugins and refuses to rename, so nothing is left half done.

== Changelog ==

= 0.3.0 =
* Developer hooks for extensions: extra name tokens, a per-upload name pattern and extra settings tabs.
* Safer loading when two copies of the plugin are present.

= 0.2.0 =
* Rename existing images with every size, record and link updated, with automatic rollback on failure.
* Undo log with a one-click undo that keeps later edits.
* Refuses to rename offloaded media or files outside the uploads folder.
* Missing alt-text report with inline editing and a decorative flag.
* WP-CLI commands: rename, undo and log.

= 0.1.0 =
* Initial release: clean file names on upload, camera prefix removal, name patterns and a settings page.

== Upgrade Notice ==

= 0.3.0 =
Adds developer hooks. No change to how renaming works.

= 0.2.0 =
Adds renaming of existing images with undo, and an alt-text report.

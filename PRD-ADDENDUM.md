# RenameKit PRD Addendum (v1.0 draft, 2026-11-10)

Decisions and additions that supplement RenameKit-PRD.pdf. Where they conflict, this file wins.

## Decisions
- AI scope: FR-8, FR-9 and the companion API are **Must for Pro v1.0**. Free v1.0 ships first (FR-1..5, FR-11, FR-12) without them.
- Naming: slug/text domain `renamekit`, namespace `RenameKit`, prefix `renamekit_`. Keep centralised so it can be swapped.
- Test env: wp-env (Docker), PHP 7.4-8.3, WP 6.4-latest, PHPCS/WPCS, PHPStan, Plugin Check, Playwright.
- Stack: PHP + vanilla JS admin UI; Pro code in `premium/` (Freemius free-plus-Pro); Action Scheduler via Composer; companion API in Node/TypeScript with the vision provider behind an interface.
- Image downscale for AI happens server-side (GD/Imagick) in the background queue.

## Additions to requirements
- Reference replacement matches full URL/path with boundaries (never bare base name). Handle protocol-relative, relative, http/https, JSON-escaped (`\/`), URL-encoded forms.
- Rename covers: `-scaled`, `original_image`, `_wp_attachment_backup_sizes`, `@2x`, WebP/AVIF sidecars, sizes absent from metadata, non-image attachments, multisite paths, case-only renames.
- Atomicity: pre-flight writability check, per-file lock, rollback if DB update fails after file move.
- Undo conflict policy: if a referencing post changed since rename, undo only reverts our replacements and reports conflicts; never overwrite newer edits.
- Flush object cache, known page caches and Elementor CSS cache after rename/undo.
- Redirects: document server-level fallback for hosts where static 404s bypass WordPress. Redirects keep working after licence expiry.
- Auth: signed per-site token validated against Freemius, not the raw licence key on each request.
- Credits: define rollover policy (default: monthly allowance does not roll over; top-ups never expire) and a per-run spend cap for bulk AI.
- Alt-text report: "decorative / intentionally empty" flag excludes images from the missing list.
- Standards: i18n + POT, RTL, admin accessibility, privacy-policy text, multisite network behaviour.

## Open (unchanged from PRD section 14)
Incumbent pricing, vision model and cost, wordpress.org credit-model check, page builders (propose Elementor, Divi, Beaver/Bricks: confirm at design freeze), Freemius VAT handling.

## Implementation notes: rename engine (v0.2.0)

Built and verified: FR-3, FR-4, FR-5, FR-10 (rename, undo, log), FR-12.

How references are replaced
- Whole uploads paths only, with boundary checks, in plain, JSON-escaped (`\/`) and URL-encoded (`%2F`) forms. Serialized data is parsed and rewritten directly (no `unserialize`), so objects of unloaded classes survive and string lengths are recomputed. JSON and serialized data nested inside each other are handled.
- A path with a folder (`2026/11/a.jpg`) also matches CDN and other-host URLs. A bare file name only matches under the uploads path.
- Undo reverses only RenameKit's own replacements, so edits made after the rename are kept. A rename is refused if content already refers to the new name, because undo could not tell the two apart.

Known limits (v0.2.0)
- A builder that stores a bare file name next to the URL (for example Bricks `filename`) keeps the old name there. It is display-only; the URL and attachment ID are updated.
- Data stored outside posts, post meta and options (term meta, user meta, custom tables) is not scanned.
- Page-builder generated CSS files are cleared only for builders RenameKit recognises (Elementor, Beaver Builder, Divi). Page caches are cleared for common cache plugins and through the `renamekit_flush_caches` action.
- Only direct filesystem access is supported (no FTP/SSH credential flow).
- The fixture reproduces Elementor, Divi, Bricks, Beaver Builder and block-editor data formats in the database. It does not install those plugins, so paid builders (Divi, Bricks) still need a manual check with licensed copies before launch.

Proof artifacts produced by CI
- Integration tests in real WordPress on 6.4 to latest and PHP 7.4 to 8.3 (fixture site, before and after file hashes, byte-for-byte undo).
- End-to-end run over HTTP on wp-env (build/e2e-report.json): rename and undo with every image URL returning 200.
- Plugin Check on the built release zip.

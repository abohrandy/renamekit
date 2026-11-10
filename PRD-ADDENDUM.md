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

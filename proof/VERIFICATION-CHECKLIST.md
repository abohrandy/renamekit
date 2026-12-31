# Reelas Image Renamer: independent verification checklist

Version under test: ______ (the plugin version shown on the Plugins screen)
Verifier (not the person who built it): ______________________
Date: ______________
Site tested: a **staging copy** of a real site. Never run this on a live site.

Why this exists: the build is only "done" when someone other than the builder follows these steps and
signs below (PRD section 13). Do not skip steps. If a step fails, write what you saw in Notes and stop.

## Builder's automated results (not a substitute for the 20 steps below)

Run by the builder on 2026-12-31, branch `rename-reelas-image-renamer`, commit `519fffa`. WordPress 7.2, PHP 8.3 (wp-env),
Node 22.23.5, Windows 11. Run the commands from the `reelas-image-renamer` folder (PowerShell). The independent verifier should
re-run them, or at least the ones marked *re-run*, instead of trusting this table.

| Check | Result | Command |
|---|---|---|
| Coding standards (PHPCS, WordPress + PHP 7.4 to 8.3) | Clean, 86 files | `composer lint` |
| Static analysis (PHPStan level 6) | No errors | `composer stan` |
| Unit tests | 92 tests, 127 assertions, all pass | `vendor/bin/phpunit` |
| Integration tests, single site | 152 tests, 995 assertions, 3 skipped, 0 failures | `npm run test:integration` |
| Integration tests, multisite | 152 tests, 1,030 assertions, 1 skipped, 0 failures | `npm run test:integration:multisite` |
| WordPress.org Plugin Check on the free build | 0 errors, 0 warnings | `npm run build` then `npm run plugin-check` (*re-run*) |
| End to end over HTTP (rename, undo, redirects) | 17 of 17 | `npm run e2e` |
| End to end, AI suggestions against the companion API | 10 of 10 | `npm run e2e:ai` |
| Zip smoke test (free and Pro zips) | 18 of 18 | `npm run smoke:zip` (*re-run*) |
| Companion API | Typecheck clean. 35 pass, 0 fail, **2 cancelled** (see below) | `npm run typecheck` and `npm test` in `companion-api` |

Notes on the results:
- **Sibling-format bug.** `SiblingFormatTest` was written first and failed on the old code (renaming `logo.jpg` removed
  `logo-150x150.png` and `logo-300x225.png`, which belong to `logo.png`). It passes after the fix.
- **Six review fixes.** `ReviewFixesTest` failed before each fix (the month label read "November 2026" for a 1 December image in a Los Angeles
  time zone) and passes after. The readme wording fix has no test.
- **Smoke test, first run.** It failed 17 of 18 because the scripted rename broke one line in `scripts/smoke-zip.mjs`. Fixed in `519fffa`; the 18 of 18 above is the rerun.
- **Plugin Check, earlier runs.** Two runs did not execute because `plugin-check.mjs` picked another wp-env project's container. Fixed with
  `scripts/lib/wp-env.mjs`. The script now prints "did not complete, not a pass" instead of "0 errors" when the check does not run.
- **Multisite log line.** The multisite run logs one "table wp_2_..._redirects doesn't exist" message. The test creates a sub-site inside one PHP
  process, so Pro's per-site table installer (which runs on each site's first request) never fires. It is a test artefact, unchanged by the rename.
- **Companion API.** Two tests (17 and 18) are cancelled with "promise still pending" on Node 22. The commit before the rename gives the same result.
  The README and CI call for Node 24, which was not available, so those two are unverified.

### Clean-site test (fresh WordPress 7.2, only the built free zip installed)

Free zip: `build/reelas-image-renamer-0.3.0.zip`, 66,542 bytes, SHA-256 `3c58d8ec8debd489c7667eb1b3168bbb39b05bd63a5b47c3796fb98812b351a0`
(a rebuild gives a different hash because of file timestamps). Installed files: licence, readme, main file, `uninstall.php`, `assets/`, `languages/`, `src/`.
No premium, vendor, tests, dev files or old-name text.

- Upload over the REST media endpoint: `IMG_9402.JPG` became `9402.jpg`, `DSC_0001.JPG` became `0001.jpg`, `Another Photo.JPG` became `another-photo.jpg`,
  and a second `IMG_9402.JPG` became `9402-1.jpg` (nothing overwritten).
- Rename `8001.jpg` to "golden hour" with `wp reelas-image-renamer rename`: 5 files renamed, 2 places updated, every image URL in the test post returned 200, the old name was gone
  from the page. Undo restored all 5 files and the links, and an edit made between the rename and the undo was kept.
- Admin screens (Media > Reelas Image Renamer): saved alt text on one image and marked another decorative (both confirmed in the database);
  the attachment edit screen has exactly one rename box; a rename from that box and its undo from the Log tab both worked.
- Uninstall with the default setting kept the log table, options and flags. With "delete data on uninstall" on, it removed the table, every option
  (including the cached month list) and the decorative flags, with no PHP errors in `debug.log`.
- One thing to know: three test uploads (the first two, and one later) were not cleaned. All 26 other uploads were, including the first uploads after a fresh
  install and after a reactivation, and a temporary trace of the upload filter showed it running and returning cleaned names. The most likely cause is the two failed
  Plugin Check runs, which ran against this test site and deactivated the plugin there. That container mix-up is confirmed; the timing match with the three uploads is
  circumstantial, and I could not reproduce the problem afterwards.

### Not tested by the builder

- The 20 manual steps below, on a staging copy of a real site (this is your verifier's job).
- `npm run scale` (2,000 images, killed and resumed). CI runs it; it was not run for this rename.
- The other PHP and WordPress versions in the CI matrix (WordPress 6.4 to 6.8, PHP 7.4 to 8.2). Only WordPress 7.2 on PHP 8.3 was run here.
- An accented file name uploaded through a real browser (covered by the integration tests, but not by the clean-site run).
- Real page builders, offloaded media, and the Pro and AI features against a real vision provider.
- Node 24 for the companion API.
- Nothing was pushed, merged, submitted to WordPress.org, or set up in Freemius.

### Old name still in the repository

A case-insensitive search finds only: `PRD-ADDENDUM.md` (lines 3 and 98 to 100, the reference to the original PRD and the naming history), this section (it names the PDF) and
`RenameKit-PRD.pdf` (its file name and its text, which cannot be edited here).

## Before you start

- [ ] **A. Backup.** Take a full backup (files and database) of the staging site and confirm you can restore it.
- [ ] **B. Pick test images.** Choose 3 images from the Media Library that are used in a post, a page and (if you
      have one) a widget, a WooCommerce product or a page-builder page. Write down their current file names:
      1. ______________  2. ______________  3. ______________
- [ ] **C. Install.** Upload the plugin zip under Plugins > Add New > Upload and activate it. No errors or warnings appear.

## Upload cleaning (steps 1 to 5)

| # | Do this | You should see | Pass | Notes |
|---|---|---|---|---|
| 1 | Open Media > Reelas Image Renamer. | Three tabs: Upload rules, Alt text, Log. The settings load with no errors. | [ ] | |
| 2 | Upload a photo named `My Photo (1) é.JPG` (rename a file on your computer first). | After upload its file name is `my-photo-1-e.jpg`. | [ ] | |
| 3 | Upload the same file again. | The second file ends in `-1` (for example `my-photo-1-e-1.jpg`). Nothing is overwritten. | [ ] | |
| 4 | Upload a file named `IMG_1234.jpg`. | It is saved as `1234.jpg` (camera prefix removed). | [ ] | |
| 5 | On Upload rules, set the pattern to `{site}-{post_title}-{original}`, save, upload a file from inside a post's editor. | The name contains the site name and the post title. Remove the pattern afterwards. | [ ] | |

## Renaming an existing image (steps 6 to 12)

| # | Do this | You should see | Pass | Notes |
|---|---|---|---|---|
| 6 | Open test image 1 (Media > click the image). | A "Rename file" box shows the current name without its extension. | [ ] | |
| 7 | Visit the post or page that uses image 1 and note how it looks. Keep that tab open. | The image shows. | [ ] | |
| 8 | Change the name to `checklist test one` and click Update. | A green notice says the file was renamed and how many places were updated. | [ ] | |
| 9 | Reload the post or page from step 7 (hold Shift while reloading). | The image still shows. In your browser's developer tools (Network tab) no image request is red (404). | [ ] | |
| 10 | View the page source and search for the old file name. | It does not appear in the page. The new name `checklist-test-one` does. | [ ] | |
| 11 | Repeat steps 6 to 10 for test image 2 and 3 (use the page types you noted: widget, product, page builder). | Same result each time. Write any page type that shows a broken image in Notes. | [ ] | |
| 12 | Try renaming test image 1 to a name that already exists (for example the name of image 2's new file). | A clear message says the file already exists. Nothing changes. | [ ] | |

## Undo (steps 13 to 16)

| # | Do this | You should see | Pass | Notes |
|---|---|---|---|---|
| 13 | Open Media > Reelas Image Renamer > Log. | Your renames are listed with old name, new name, places updated and an Undo button. | [ ] | |
| 14 | Edit the post that uses image 1: add a sentence at the end and update it. | The post saves normally. | [ ] | |
| 15 | In the Log, click Undo on image 1's rename. | A green notice says the rename was undone. | [ ] | |
| 16 | Open the post from step 14. | The image shows with its **original** file name again, and the sentence you added is still there. Repeat the undo for images 2 and 3 and check their pages. | [ ] | |

## Safety (steps 17 and 18)

| # | Do this | You should see | Pass | Notes |
|---|---|---|---|---|
| 17 | If the staging site uses a media offload plugin (S3, Cloudinary and similar), try to rename an image. Otherwise write "not applicable". | A message says renaming is turned off because media is offloaded. Nothing changes. | [ ] | |
| 18 | Open Media > Library in list view. | A "Filename quality" column shows "Good" for clean names and a reason (for example "Camera name") with a Rename link for the others. | [ ] | |

## Alt text and tidy-up (steps 19 and 20)

| # | Do this | You should see | Pass | Notes |
|---|---|---|---|---|
| 19 | Open Media > Reelas Image Renamer > Alt text. Type alt text for one image and click Save. Click Decorative on another. | The saved image leaves the list. In Media > the saved image's "Alternative Text" matches what you typed. The decorative image is under "Marked decorative". | [ ] | |
| 20 | Deactivate and delete the plugin from the Plugins screen. | No errors. The site works and all images still show. (Renamed images keep their new names; that is expected.) | [ ] | |

## Result

- [ ] All 20 steps passed.
- [ ] Some steps failed (list the step numbers and what you saw): ________________________________

Anything unexpected, even if it did not break a step:

____________________________________________________________________________________________

Verifier sign-off: ______________________   Date: ______________

Owner acceptance (Randy): ______________________   Date: ______________

Keep this signed file in the repository under `proof/` for the release it covers.

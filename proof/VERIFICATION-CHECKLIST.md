# Reelas Image Renamer: independent verification checklist

Version under test: ______ (the plugin version shown on the Plugins screen)
Verifier (not the person who built it): ______________________
Date: ______________
Site tested: a **staging copy** of a real site. Never run this on a live site.

Why this exists: the build is only "done" when someone other than the builder follows these steps and
signs below (PRD section 13). Do not skip steps. If a step fails, write what you saw in Notes and stop.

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

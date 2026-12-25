=== Next-Gen Image Converter ===
Contributors: babri222
Tags: webp, images, image optimization, picture, performance
Requires at least: 5.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.2.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Converts JPEG and PNG images to WebP, serves them to visitors, and compresses large uploads. A backup of each original is kept.

== Description ==

Next-Gen Image Converter makes a WebP copy of every JPEG and PNG in your Media Library, including every thumbnail size, and shows visitors the smaller WebP file when their browser supports it.

* **Automatic**: new uploads are converted as soon as WordPress has made the thumbnails.
* **Bulk convert**: converts your existing library a few images at a time, so it works on shared hosting. Pause, close the tab, and resume later.
* **Safe**: WebP files are saved next to your images (`photo.jpg` → `photo.jpg.webp`). Converting never changes the image itself. If a WebP file would not be smaller, it is not kept.
* **Compress uploads** (on by default, can be turned off): a new JPEG or PNG that is wider or heavier than your limits (2048px and 500 KB) is made smaller. File name and address stay the same, and a copy of the original is kept in `uploads/ngic-backups/`.
* **Optimize existing images**: a dry run shows what would change before anything is touched. "Restore" puts the originals back, one image or all.
* **Transparency kept** for PNG images, including 8-bit PNGs.
* **Two ways to serve WebP**:
  * `<picture>` tags (default): works on every server, with CDNs and with caching plugins.
  * Server rewrite (`.htaccess`): for Apache and LiteSpeed. The image URL stays the same. A ready-made snippet is included for Nginx.
* **Faster page loading**: images further down the page are lazy-loaded, the featured image loads first at high priority, and missing width/height are added so the layout does not jump. You choose how many images at the top of each page load right away.
* **Media Library**: a "WebP" column showing the saving, plus Convert now / Re-convert / Revert links.
* **Status page**: checks your server (WebP support, image library, web server, folder permissions) and shows the total space saved.
* Uses WordPress's own image editor (Imagick or GD), so no extra server software is needed.
* Works on multisite (settings per site).

Everything runs on your own server. No account, no API key, no image is sent anywhere, and there are no limits.

Developed by [EaseCodifier](https://easecodifier.com).

== Installation ==

1. In your WordPress admin, go to **Plugins → Add New → Upload Plugin**.
2. Choose the plugin zip file, click **Install Now**, then **Activate**.
3. Go to **Settings → Next-Gen Images**. The **Status** tab tells you if your server can create WebP images.
4. Open the **Bulk convert** tab and click **Start** to convert the images you already have.
5. If you use a caching plugin or a CDN, clear its cache.

== Frequently Asked Questions ==

= How do I check that it works? =

Open a page of your site in Chrome, press F12, open the **Network** tab, click **Img** and reload. Click an image: the response header `Content-Type` should be `image/webp`.

= Which delivery mode should I use? =

Use `<picture>` tags (the default) unless you have a reason not to. "Server rewrite" only works on Apache/LiteSpeed, and some CDNs (for example Cloudflare's free plan) ignore the `Vary: Accept` header it relies on.

= Are my original images changed or deleted? =

Converting to WebP never changes them: WebP files are extra files, and "Revert" only removes those.

"Compress uploads" (Settings tab, on by default) does make new JPEG/PNG uploads smaller when they are over your limits. A copy of the original is kept in `uploads/ngic-backups/` unless you turn that off, and "Restore original" puts it back. Turn off "Compress uploads" if you want uploads left exactly as they are. Existing images change only when you click "Optimize all images".

= Some images are not converted =

* "Skipped – no saving": the WebP version would have been bigger than the original, so the original is used.
* Images added directly by a theme or page builder: turn on **Full page mode** in Settings.
* CSS background images are not changed by this version.

= What happens when I uninstall? =

Settings and conversion records are deleted, and the `.htaccess` rules are removed. WebP files are deleted only if you ticked "Delete WebP files" in Settings. The backups in `uploads/ngic-backups/` are kept, because they may be your only full-size copies. Images that were compressed stay compressed, so use "Restore all originals" before uninstalling if you want the originals back.

= Does it send my images to another service? =

No. All work is done by your own server with WordPress's image editor.

== Changelog ==

= 1.2.2 =
* Prepared for the WordPress.org plugin directory: plugin folder and text domain are now `next-gen-image-converter`, author details added, readme corrected.
* Clearer cache messages.

= 1.2.1 =
* Fix: on the front page and archives, `fetchpriority="high"` now goes to the first image of the main content (e.g. the first post card) instead of the header logo. Images in the site header or footer and logos never get it.
* Fix: wording of the "Restore original" notice.

= 1.2.0 =
* New: "Maximum image size" setting (default 2048px).
* New: "Compress uploads": each new JPEG/PNG is resized to the maximum size and compressed towards a target file size (default 500 KB; JPEG quality 82, lowered step by step down to 70; PNG lossless only). Same file name and URL. A backup of the original is kept in uploads/ngic-backups/ (setting). Title/caption data from the original is kept.
* New: "Optimize images" tab with a dry run that lists every existing image that is too big, with its current and expected size, without changing anything. Log of every change.
* New: "Optimize all images" applies the same compression to existing images, a few at a time (resumable). Each file is backed up first; only the main file changes, the smaller sizes keep their names; WebP copies are made again. Images already optimized are never compressed twice.
* New: "Restore all originals" and a per-image "Restore original" link in the Media Library put the backups back.
* New: the featured image is marked `fetchpriority="high"` (and never lazy) as soon as WordPress builds it, not only by the page filter.
* New: missing width/height come from the attachment metadata first.
* New: in `<picture>` mode, the fallback `<img>` src points at the "large" size when the image has a srcset, and images printed without a srcset get a full WebP srcset built from their sizes.

= 1.1.0 =
* New: image loading optimizations (`loading="lazy"`, `decoding="async"`, `fetchpriority="high"` on the featured image, missing `width`/`height`). Setting for how many images at the top of each page are never lazy-loaded (default 2). Attributes added by WordPress, themes or page builders are kept.

= 1.0.0 =
* First release: WebP conversion (automatic and bulk), `<picture>` and `.htaccess` delivery, Media Library integration, status page.

== Upgrade Notice ==

= 1.2.2 =
First version for the WordPress.org plugin directory.

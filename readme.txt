=== Imageshop DAM Connector ===
Tags: media library, media cdn, DAM
Requires at least: 7.1
Requires PHP: 7.4
Tested up to: 7.2
Stable tag: 1.8.0
License: GPLv2
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Cloud based DAM Solution

== Description ==

Imageshop is a cloud-based [http://www.imageshop.org Digital Asset Management system] (image bank /DAM system) that makes it easier than ever to organize, search, share and use your digital files, internally and with the outside world and partners.

Drag & drop uploading and ultra-efficient image tagging enable your files are always available in the DAM system when and where they are needed, in the right format and the best quality. Read more about Imageshop here: http://www.imageshop.org


== Frequently Asked Questions ==

= Can I use this plugin with multisite? =

The plugin will let you add it to any multisite, but each individual site will need to do their own configuration.

= What if I no longer wish to use Imageshop for my files? =

If you at any point wish to stop using Imageshop for your files, you can export any files that have been used in content on your site to your local media library again, before deactivating the plugin.

= What if I am already using plugins to improve my media library? =

The Imageshop DAM plugin replaces any need for media management plugins, as it provides a centralised storage location with categories and media compression built in. As such, any third party plugins that perform similar, or other manipulations of your media files may be incompatible and should be deactivated prior to activating the Imageshop plugin.

= I have an idea for an improvement or enhancement =

We welcome both suggestions, discussions, and code! Check out the project source at https://github.com/DekodeInteraktiv/imageshop

= Do you have WP-CLI support? =

Yes, all long-running tasks are available via the `wp imageshhop` command. You can see all available commands by running `wp imageshop help`.

== Screenshots ==

1. The default WordPress media library, extended with Imageshop and showing results form your image bank.
2. Detailed information about one of your images, including rightss expiry, consent status, and more.
3. A view of the Imageshop advanced settings page.

== Changelog ==

= 1.8.1 (TBD) =
* Bugfix: Add support for more plugins that check for physical files. (Resolves issues with for example `og:image` tags in popular SEO plugins).
* Bugfix: Guard against missing API lists that caused could cause fatal errors in newer versions of PHP 8.
* Enhancement: Make undeclared image sizes use the resized full image by default to reduce the default size of fallback images.
* Enhancement: Disabled the new infinite scroll in WordPress core, as it does not behave as well for API-backed solutions.
* Enhancement: Keep the media modal open while Imageshop generates the size of a newly inserted image, so it no longer shows up blank in the editor for a variable amount of time.
* Enhancement: The attachment details modal from the Media screen now uses a resized preview image, instead of the original file image, to reduce the amount of data loaded and improve performance.
* Enhancement: Grouped media filters, and disable Imageshop filters when browsing local libraries.

= 1.8.0 (2026-11-06) =
* Enhancement: Improved media library loading by not preparing certain image files until the user actively chooses to use them.
* Enhancement: Added debug tools for regenerating media permalinks.
* Enhancement: Added longer waits for the Imageshop API to respond when regenerating media permalinks, to avoid timeouts and potential media files becoming invalid after 1 week (the AWS link lifetime).
* Enhancement: Added a new CLI command to revalidate permalinks.

= 1.7.1 (2026-10-09) =
* Bugfix: Fixed a bug where some cropped images might show up in `srcset` with the wrong dimensions, leading to incorrect cropped variants sometimes being visible.
* Enhancement: Added compatibility support for ACF version 6.8.7 or newer.
* Translations: Fixed an incorrect translatable string.

= 1.7.0 (2026-09-30) =
* Enhancement: Added support for native image cropping, creating a local copy of your cropped variation.
* Enhancement: Added support for custom CDN domains for users who have this set up.
* Enhancement: Added more user-friendly feedback when validating settings.

= 1.6.2 & 1.6.3 (2026-09-02) =
* Security: Ensure correct permissions are set when storing the Imageshop API key in the WordPress options table, to prevent unauthorized access.
* Enhancement: Improved filename generation to give more user-friendly names to files presented in your content.
* Enhancement: Added legacy styling for users not on WordPress 7.0 or later to properly display the media modal.

= 1.6.1 (2026-07-10) =
* Bugfix: Fixed a bug that could lead to pixelated smaller images being upscaled when `theme.json` had a non-pixel value as `contentWidth`.
* Bugfix: Fixed a race condition leading to duplicate API calls for images without an Imageship ID associated with them.

= 1.6.0 (2026-05-27) =
* Feature: Introduced on-demand image permalinks, replacing the previous statically generated permalink variations for more flexible and up-to-date image URL handling.
* Feature: Added support for an 'original' size option when inserting images, with refined logic for deriving the full image size.
* Enhancement: Category filters in the media library now adapt based on which interface is actively selected.
* Enhancement: Reduced the number of API calls made when loading the media library by passing more default values upfront.
* Enhancement: Improved initial media library load performance by eliminating duplicate requests.
* Enhancement: Permalink slugs now strip underscores in favor of dashes for more consistent and readable URLs.
* Enhancement: Introduced a maximum filename length cap for image permalinks.
* Enhancement: Improved srcset handling to more reliably serve the correct image dimensions across classic and modern editor scenarios.
* Enhancement: Media modal styling updated to match WordPress 7.0 visual changes.
* Enhancement: Versioned static assets to improve browser cache management across environments.
* Bugfix: Media modal CSS effects now apply correctly on post-new.php in addition to post.php.
* Compatibility: SVG srcset images now correctly handle varying attribute data types passed by third-party plugins.

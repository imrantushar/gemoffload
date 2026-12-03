=== GemOffload ===
Contributors: kodezen, tusharimran
Tags: offload media, amazon s3, cloudflare r2, cdn, media library
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPL-3.0+
License URI: http://www.gnu.org/licenses/gpl-3.0.txt

Offload media to Amazon S3, Cloudflare R2 or any S3-compatible storage — CDN for public files, signed links for private ones.

== Description ==

GemOffload moves your WordPress media library and protected files to cloud object storage. Public files load from your CDN domain; private files (course videos, downloadable products, backups) open only through short-lived signed links created at the moment of the click. The admin is a fast, single-page app with a dashboard, a Files screen and a setup guide for each provider.

= Storage providers =
* One S3-compatible driver with presets for Cloudflare R2, Amazon S3 and any S3-compatible service (Wasabi, Backblaze B2, DigitalOcean Spaces, MinIO)
* No AWS SDK — requests are signed with AWS Signature Version 4
* Two buckets: public media behind your CDN domain, protected files in a private bucket reachable only through signed URLs
* Step-by-step connection test and one-click CORS setup

= Offloading =
* Copy first: new uploads keep their local copy until the upload is verified
* Optionally remove generated sizes, or every local file; removed originals are downloaded back when the image editor or another plugin needs them
* Every image size, video, audio and document; files over 64 MB use resumable multipart uploads
* Offload existing media in the background, or download everything back to the server
* All cloud work runs in Action Scheduler jobs with retries; the queue pauses itself after repeated connection errors

= Media library controls =
"Offload now" and "Retry upload" on each file, an "Offload to cloud" bulk action, a cloud status filter, and a CSV export of failed uploads.

= Image editing and optimizers =
Earlier versions of an edited image stay stored, so "Restore original" keeps working. WebP and AVIF copies made by EWWW Image Optimizer, Imagify or Modern Image Formats are stored beside their images, and server copies of public images wait up to an hour for the optimizer to finish.

= Security =
* Secrets encrypted with libsodium, or kept out of the database entirely with wp-config.php constants
* Private files are never public: signed links expire within minutes (at least 4 hours for video and audio, so a long lesson keeps playing)

= Academy LMS =
Detected automatically; can be switched off under Settings → Plugins. Self-hosted lesson videos and their subtitles, lesson attachments, assignment files and student submissions go to the private bucket. They open for anyone Academy lets into the lesson or assignment (enrolled, instructor, public course, preview lesson); submissions for the student and the course instructors. Course thumbnails and other images stay public.

= StoreEngine =
Detected automatically. Downloadable product files go to the private bucket. StoreEngine's download link still checks the order, permission, expiry and login, then sends the buyer to a signed link instead of reading the file from disk. A daily check (also `wp gemoffload reconcile`) keeps every product file in the right bucket.

= TruePlayer =
Detected automatically. Self-hosted videos, audio, posters and captions play from the cloud. A video set to "Private" in TruePlayer has its file and captions moved to the private bucket, and opens only for viewers TruePlayer lets play it, so a copied link doesn't work for anyone else.

= ZenCommunity =
Off until switched on. Files in private and secret groups, messages and support tickets go to the private bucket and open only for people ZenCommunity lets see them. Avatars, covers, public posts and live chat files stay on your server.

= StoreEngine release, reward, return and backup files =
Four further switches under StoreEngine, off until switched on.

= QuizPress, GemBoards, aBlocks and Zaplane =
Detected automatically and off until switched on under Settings → Plugins. QuizPress answer files open for the student, the quiz author and editors. GemBoards task attachments open for administrators and project members. aBlocks Pro form uploads open for administrators. Zaplane inbox attachments keep working for whoever has their link.

For files these plugins keep outside the media library, the server copy is removed only if your web server passes a missing file's old address to WordPress, which GemOffload tests first. Use "Bring files back" before deactivating GemOffload.

= Backups =
* What: database, plugins, themes, uploads (including media removed from the server), other wp-content files, and optionally WordPress core and wp-config.php
* Where, one or several at once: this server, the GemOffload private bucket, any S3-compatible service (Amazon S3, Cloudflare R2, Backblaze B2, Wasabi, DigitalOcean Spaces, Google Cloud Storage, MinIO), Google Drive, Dropbox, OneDrive, SFTP, FTPS, FTP and WebDAV
* When: by hand, hourly to monthly for the database and files separately, and before updates. Full or incremental file backups
* Encryption: AES-256-GCM with a key made from your passphrase (PBKDF2-SHA256), applied before files leave the server. `tools/decrypt.php` opens a file without WordPress
* Restore: from the admin or WP-CLI, all or chosen parts. Checksums are verified first, the database is loaded beside the live one and swapped in one step, replaced files are kept until the next restore, and a safety backup of the database is made first
* Moving a site: restore on a new server, address or table prefix; addresses are rewritten, serialized data included
* Large sites: every step works in short slices and resumes after a timeout or crash
* Keeping and knowing: retention by number and age, email and Slack-compatible webhook alerts, logs, downloads and import
* On a network, only a super admin can reach backups

= For developers =
* WP-CLI: `wp gemoffload status|test|migrate|run|retry|verify|download-back|reconcile`
* WP-CLI backups: `wp gemoffload backup create|resume|cancel|list|rescan|verify|restore|delete|test`
* Backup hooks: `gemoffload/backups/destinations`, `gemoffload/backups/handled_by`, `gemoffload/backups/time_budget`, `gemoffload/backups/finished`, `gemoffload/backups/restored`
* Backup constants: `GEMOFFLOAD_BACKUP_PASSPHRASE`, `GEMOFFLOAD_BACKUP_DIR`
* A PHP API other plugins use for their own files: `GemOffload\Manager::register_context()`, `upload()`, `url()`, `temporary_url()`, `stream()`, `delete()`, `status()`
* Credentials can be set in wp-config.php:

    define( 'GEMOFFLOAD_PROVIDER', 'r2' );            // r2 | aws | custom
    define( 'GEMOFFLOAD_ACCOUNT_ID', '…' );           // R2 only
    define( 'GEMOFFLOAD_ACCESS_KEY_ID', '…' );
    define( 'GEMOFFLOAD_SECRET_ACCESS_KEY', '…' );
    define( 'GEMOFFLOAD_KEY', '…' );                  // encryption key for stored secrets

== External services ==

GemOffload does not contact any service on a default install. It connects only to the storage service you set up under Settings → Connection, and to the backup destinations and webhook you add under Settings → Backups, after you save their details.

= Your storage provider =
When connected, GemOffload sends your files (media uploads, protected files and, if you choose it, backups) to your bucket, and reads, lists and deletes objects there. Requests go to the endpoint of the provider you chose and are signed with your access keys. Visitors' browsers load public files from your bucket or CDN domain, and private files through signed links to the private bucket. GemOffload and Kodezen never receive your files or keys.

* Amazon S3 (s3.amazonaws.com) — [Terms](https://aws.amazon.com/service-terms/), [Privacy](https://aws.amazon.com/privacy/)
* Cloudflare R2 (r2.cloudflarestorage.com) — [Terms](https://www.cloudflare.com/website-terms/), [Privacy](https://www.cloudflare.com/privacypolicy/)
* Any other S3-compatible service — only the endpoint URL you enter is contacted; its terms and privacy policy are those of the service you chose.

= Backup destinations you add =
Backup files (your database and site files, encrypted if you switch encryption on) are sent to, listed at, read from and deleted at each destination you add. Google Drive, Dropbox and OneDrive are connected through an app you register yourself; GemOffload and Kodezen receive nothing.

* Google Drive (accounts.google.com, oauth2.googleapis.com, www.googleapis.com) — [Terms](https://policies.google.com/terms), [Privacy](https://policies.google.com/privacy)
* Dropbox (dropbox.com, api.dropboxapi.com, content.dropboxapi.com) — [Terms](https://www.dropbox.com/terms), [Privacy](https://www.dropbox.com/privacy)
* Microsoft OneDrive (login.microsoftonline.com, graph.microsoft.com and the upload and download addresses it returns) — [Terms](https://www.microsoft.com/servicesagreement), [Privacy](https://privacy.microsoft.com/privacystatement)
* Backblaze B2, Wasabi, DigitalOcean Spaces, Google Cloud Storage, other S3-compatible, SFTP, FTP and WebDAV servers — only the address you configure; terms and privacy policy are those of the service you chose
* Webhook — if you enter one, the site address, backup ID, result and error message are posted to it

== Source code and libraries ==

The admin JavaScript in `assets/build/` is compiled. Its human-readable source is included in the `dev_gemoffload/` folder (styles in `assets/scss/`) and is also public on GitHub: [github.com/imrantushar/gemoffload](https://github.com/imrantushar/gemoffload).

To rebuild it, run `npm install --legacy-peer-deps` and then `npm run build`. To build the full release zip, run `npm run dist`. It installs missing packages and then builds the JS, the production Composer packages, the translation template and the zip.

GemOffload bundles these open-source libraries:

* [Action Scheduler](https://github.com/woocommerce/action-scheduler) — GPL-3.0-or-later
* [Redux Toolkit](https://github.com/reduxjs/redux-toolkit), [Redux](https://github.com/reduxjs/redux) and [React Redux](https://github.com/reduxjs/react-redux) — MIT
* [Immer](https://github.com/immerjs/immer) and [Reselect](https://github.com/reduxjs/reselect), included by Redux Toolkit — MIT
* [React Router](https://github.com/remix-run/react-router) — MIT
* [React Select](https://github.com/JedWatson/react-select) and [Emotion](https://github.com/emotion-js/emotion) — MIT
* [Axios](https://github.com/axios/axios) — MIT
* [Lucide](https://github.com/lucide-icons/lucide) icons — ISC
* [Tailwind CSS](https://github.com/tailwindlabs/tailwindcss) — MIT (build tool; only the generated styles ship)

React and WordPress packages are loaded from WordPress core, not bundled.

== Installation ==

1. Upload the `gemoffload` folder to `/wp-content/plugins/`, or install through Plugins → Add New.
2. Activate the plugin through the Plugins menu in WordPress.
3. Open GemOffload → Settings → Connection, pick your provider and follow the setup guide.
4. Run the connection test, then offload existing media from the Tools page.

== Frequently Asked Questions ==

= Which storage services are supported? =
Cloudflare R2, Amazon S3 and any S3-compatible service, such as Wasabi, Backblaze B2, DigitalOcean Spaces or MinIO.

= Will my local files be deleted? =
Not unless you choose to. By default every file keeps its local copy. If you turn on removing local files, a file is removed only after its upload is verified, and it is downloaded back whenever WordPress or another plugin needs it.

= Do I need a private bucket? =
Only for protected files (Academy lessons, StoreEngine downloads, private TruePlayer videos) and backups. Without one, those files stay on your server.

= How do I restore after losing my server? =
Install WordPress and GemOffload, add the same destination under Settings → Backups, press Rescan (enter the passphrase for encrypted backups), then Restore. You can also upload the backup files with "Import files".

= What if I lose the encryption passphrase? =
Encrypted backups cannot be opened without it, by anyone. Keep a copy outside the website.

= What do I need for scheduled backups? =
WP-Cron. On a low-traffic site, call wp-cron.php from a server cron job.

= Does a new backup replace the previous one? =
Not by default: each run is stored separately and old ones go by the number or age limits. Each schedule can instead replace the previous backup: earlier scheduled backups are deleted only after the new one reached every destination. Manual and pre-update backups are never replaced, and with incremental backups the old set goes after the next full backup.

= What are the limits? =
The database export is not a single point-in-time snapshot: rows written while it runs may or may not be included. Restoring needs the site's plugin, theme and upload folders to be on the same disk as wp-content. Google Drive, Dropbox and OneDrive need an app you register with the service, with the redirect address shown in the destination.

= What happens if I deactivate GemOffload? =
Use Tools → Download back first to bring every file back to the server. Files whose local copy was removed would otherwise point to the bucket URL only while GemOffload is active.

= Can I keep my keys out of the database? =
Yes. Define the `GEMOFFLOAD_*` constants in wp-config.php (see Description). Keys saved in the admin are encrypted with libsodium.

== Changelog ==

= 1.0.0 =

* New: Offload media to Cloudflare R2, Amazon S3 or any S3-compatible service (Wasabi, Backblaze B2, DigitalOcean Spaces, MinIO), with no AWS SDK.
* New: Separate public and private buckets. Public files load from your CDN domain; private files open only through short-lived signed links.
* New: Copy first. Uploads are verified before any local file is removed. Optionally remove generated sizes or every local file, with automatic download-back when a file is needed on the server.
* New: Offload existing media in the background, plus download everything back to the server.
* New: Multipart uploads for files over 64 MB.
* New: Background jobs through Action Scheduler, with retries and an automatic pause after repeated connection errors.
* New: Secrets encrypted with libsodium, or kept in wp-config.php constants.
* New: Academy LMS integration. Lesson videos, subtitles, attachments, assignments and student submissions are protected, following Academy's access rules.
* New: StoreEngine integration. Downloadable product files are protected, and StoreEngine's download link redirects to a signed link.
* New: TruePlayer integration. Self-hosted videos, audio, posters and captions play from the cloud; private videos follow TruePlayer's login, drip and access rules, and TruePlayer Pro's signed stream link keeps working.
* New: Daily check that moves product files to the right bucket, also available as `wp gemoffload reconcile`.
* New: Full backups of the database and files to this server, S3-compatible storage, Google Drive, Dropbox, OneDrive, SFTP, FTP and WebDAV, with AES-256 encryption, schedules, incrementals, retention, alerts, verification, one-click restore and site moves.
* New: Admin dashboard with storage status, queue health and warnings.
* New: Files screen with search, source and visibility filters, an Access column, and a details modal to edit a file's title, alt text, caption, description and Private setting.
* New: Setup guide for each provider, with separate saved settings per provider and a step-by-step connection test.
* New: Tools to set up CORS, retry failed files, and pause or resume the queue.
* New: WP-CLI commands: status, test, migrate, run, retry, verify, download-back, reconcile and the backup commands.
* New: PHP API for other plugins to store their own files: `GemOffload\Manager::register_context()`, `upload()`, `url()`, `temporary_url()`, `stream()`, `delete()`, `status()`.

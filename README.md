# Grit Daily Publishing Dashboard

Install the dashboard ZIP on the central WordPress site and the connector ZIP on each independent destination. Both require WordPress 6.6 or later and PHP 8.1 or later. The central site also needs PHP Sodium and working WP-Cron. For reliable processing on low-traffic sites, configure the host to run `wp cron event run --due-now` regularly.

1. Activate both plugins on their respective installations.
2. On an authorized staging destination, create an Application Password for a WordPress account with only the post and media permissions required for that destination.
3. On the central site, open **Grit Daily Publishing Dashboard → Settings** inside the dashboard page. Enter the canonical HTTPS WordPress URL, username, and Application Password. Reconnect the same URL to rotate a password. Rotating central WordPress authentication salts also requires reconnecting.
4. In **Submit Article**, enter the article, optionally attach a UTF-8 text document and one featured image, configure each selected destination, review, and queue. An entered body takes precedence over document text. Both originals are retained.
5. Check **Recent submissions** for each destination result. Review any ambiguous result on the destination before sending another submission. The same queued operation ID cannot create a second post.

The image becomes an attachment in each selected destination's Media Library and is assigned as the featured image. WordPress handles the destination's permission and file checks. This release supports JPEG, PNG, GIF and WebP up to 5 MB. Images pasted in the editor remain links to their existing URLs.

## Releases

Run `bash scripts/package.sh` to build both installable ZIPs. Push a matching version tag such as `v0.1.0` to trigger the GitHub release workflow. Main branch pushes validate and package the plugins. The dashboard's opt-in GitHub updater uses public release assets and requires the central WordPress host to reach GitHub and its release asset servers. Private GitHub releases need a separate deployment method.

## MVP scope

This release uses the classic WordPress editor, pasted text or HTML, UTF-8 text uploads, per-site post settings, background delivery, connector-based replay protection, and a featured image. Confirm the destinations and settings before queueing. Post and term IDs are destination-specific.

DOCX conversion, automatic transfer of inline image URLs, per-site image overrides, SEO field editing, remote edit reconciliation, updates to an existing post, and automatic retries are follow-up work. The connector reports Yoast and Rank Math presence. If a connector write fails after claiming an operation, it stops replayed writes until an operator checks the destination. Drafts and media created before an error can require cleanup on the destination.

Validate deployments on authorized staging sites before connecting production.

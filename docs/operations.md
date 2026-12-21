# Operating the publishing dashboard

## After updating

Update the central dashboard. Connector 0.8.70 and the Google Apps Script shipped with dashboard 0.8.71 are unchanged. Open wp-admin and keep WP-Cron running. Overview totals and duplicate detection are partial until the first background scan finishes. On quiet sites run due cron events every minute.

If opted-in regular submissions from 0.8.70 or 0.8.71 are missing, review waiting email notifications first. In Settings, use **Recover missing spreadsheet rows** after indexing. Repeat in groups of 25 until none remain. This corrects local delivery records and can trigger byline checks and pending emails after sync. It does not resend articles. Campaigns and opted-out jobs are excluded.

## Daily workflow

- **Overview** shows tracked placements, today's publications in Eastern time, scheduled items, queue, issues and recent activity. For posts created directly on outlets use the outlet views. Activity starts with the upgrade and records tracked changes, including background work. It is not a permanent security audit trail.
- **Check all accounts** tests connected accounts sequentially. Results expire in a day. Check the cron heartbeat and spreadsheet acknowledgement separately.
- **Submit Article(s)** offers per-admin presets for outlet settings, tags and closings. Restore autosaves in the same browser tab. Local files must be reselected. Clear sensitive drafts before leaving a shared computer.
- Duplicate warnings compare selected outlets with indexed published and scheduled placements by document, slug and exact or similar headline. Exact repeats within the same batch also trigger a warning. Check the outlet if history is incomplete. These warnings are advisory. Delivery retries retain their original identifiers.
- In **Recent Publications**, copy submission settings to reuse routing with fresh content. Verify live page checks a public response, headline and featured image or social image markup. Redirects, custom templates or scripts can require manual review. This check cannot confirm that the image itself loads.
- **Settings backup and restore** merges missing configuration from a trusted JSON export. Keep it private because it contains usernames and editorial settings. Review restored outlets and enter fresh Application Passwords. Back up the database separately for articles, history, credentials and integration settings.

## Maintenance and verification

The migration uses WordPress metadata and options. No SQL installation step is required. A background job scans up to 100 jobs or revisions per run, builds compact delivery summaries, and removes redundant payloads from delivered revisions. Hourly cleanup targets only this installation's recognized temporary import and resize files older than 24 hours. Originals and failed or pending revisions remain available.

Recent Publications reads summary fields without priming the full WordPress attachment and document metadata cache. Overview and duplicate checks still scan summaries in chunks, so cost grows with tracked history. Monitor cron lag and page latency as the archive grows.

For disposable local WordPress only, load the packaged plugins and admin includes in CLI as a test administrator. Run tests/stability.php with outbound traffic disabled. For tests/round-trip.php define GRIT_TEST_DOCX as the path to a DOCX containing a title, embedded image and body. The test routes HTTP through local REST, creates and removes temporary records and checks recovery twice. Run node tests/publication-sync.cjs for the simulated Sheets integration. Live SMTP delivery, third-party themes and Google permissions require separate staging checks.

## Public request budget

Dashboard 1.0.1 and Connector 0.8.71 keep editor, campaign, delivery and updater modules out of ordinary public page loads. The dashboard registers its private post type. The connector handles avatar and SEO filters. REST discovery registers routes separately. Permission checks still run before protected work. WordPress admin screens, plugin AJAX actions, cron and WP-CLI can load the full runtime. No new cache, database migration or configuration is needed.

To reproduce the local check, extract both ZIPs together and copy tests/public-load.php alongside the two plugin directories. On disposable WordPress only, run the following with the path to the directory containing wp-load.php.

```sh
export GRIT_TEST_WP=/path/to/wordpress
for mode in public widget ajax alternate cron; do
    php public-load.php "$mode" || exit 1
done
```

The script measures the incremental PHP files, memory and SQL queries during plugin inclusion after WordPress bootstrap. It also exercises REST access, AJAX, cron hooks and repeated guest avatar requests. The spreadsheet fixture writes a local read timestamp. Use baseline mode with the old ZIPs for comparison. These measurements exclude theme rendering, page caches and network latency. Memory varies with PHP configuration and OPcache.

## Scheduled delivery

Update the dashboard to 1.0.4 and each outlet connector to 0.8.72. From dashboard 1.0.5, manual schedules and backdates use Eastern time. Refresh any forms left open during the upgrade. WordPress API timestamps remain UTC. Allow several minutes for the queue and media transfers. WordPress can convert schedules less than one minute away to immediate publication. The connector checks again after processing media and guards the database write for the requested operation. A missed window can require a later date or leave a draft. Review the existing destination post before retrying. An early live response pauses paced release for review. The dashboard does not automatically take live posts offline. Independent changes after the connector finishes are outside this guard.

## Maintenance during updates

Dashboard 1.0.13 and Connector 0.8.77 change future installs run through the Grit plugin cards, dashboard settings and remote connector controls. Each Update All run waits for each install response before requesting the next. Keep the tab open and avoid starting other update runs at the same time. Connector version checks can run concurrently.

WordPress can still briefly serve a maintenance page during file replacement or rollback. Downloads and package checks run before this window. Installing this release uses the previously installed updater. The native WordPress Plugins screen, host tools and automatic updates follow their own update procedures.

If maintenance persists, check for an active update and confirm its result with the host. WordPress normally ignores a maintenance timestamp after ten minutes. Persistent notices can also be cached. Avoid deleting a maintenance file while an update or rollback is active.

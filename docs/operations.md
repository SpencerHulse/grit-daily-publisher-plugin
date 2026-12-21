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

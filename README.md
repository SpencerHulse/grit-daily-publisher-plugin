# Grit Daily Publishing Dashboard

See the [operations guide](docs/operations.md) for the 1.0 upgrade, spreadsheet recovery, presets, health checks and backups.

Install the dashboard ZIP on the central WordPress site and the connector ZIP on each independent destination. Both require WordPress 6.6 or later and PHP 8.1 or later. The central site also needs PHP Sodium and working WP-Cron. For reliable processing on low-traffic sites, configure the host to run `wp cron event run --due-now` regularly.

1. Activate both plugins on their respective installations.
2. On an authorized staging destination, create an Application Password for a WordPress administrator account on that site.
3. On the central site, open **Grit Daily Publishing Dashboard → Settings** inside the dashboard page. Enter the canonical HTTPS WordPress URL, username, and Application Password. Reconnect the same URL and username to rotate that account’s password. Use a different username to add another account to the same site. Rotating central WordPress authentication salts also requires reconnecting.
4. In **Settings**, expand a destination and use **Fetch categories and authors** to load its current choices. If lookup is unavailable, save existing category names separated by commas and author shortcuts one per line as `ID: Name`. Shortcuts are shared by all connected accounts on that site.
5. In **Submit Article**, enter the article, optionally attach a Word or UTF-8 text document and one featured image, and select a publishing account for each destination. Pick categories and a byline, and enter tags by name separated by commas. The destination account must be permitted to assign terms or a different author, and needs permission to create any missing tags. Review the settings, check the confirmation box, and click **Submit article**. A Word upload supplies the article body. With a text upload, an entered body takes precedence. Both originals are retained.
6. Check **Submission progress** for each destination result. **Waiting** means the outlet is in the current sequence. The Dashboard waits for confirmation before moving on. Choose **Retry** or **Move on** if delivery pauses. Uncertain writes require investigation on the destination. Reopen an interrupted run from **Submit Article(s)** or **Recent Publications**.

The image becomes an attachment in each selected destination's Media Library and is assigned as the featured image. WordPress handles the destination's permission and file checks. This release supports JPEG, PNG, GIF and WebP up to 5 MB. Images pasted in the editor remain links to their existing URLs.
New article images uploaded through Connector 0.8.48 are proportionally reduced to fit within 1,500 × 1,500 pixels before WordPress generates thumbnails. Dashboard 0.8.49 accepts source images up to 20 MB and 50 megapixels, and reduces the longest side to 1,500 pixels before checking the 5 MB individual and 15 MB combined image limits. Hosting limits still apply.

**Recent Publications** shows queued deliveries, drafts, scheduled posts, and live destination links for recent submissions. Use **Refresh** to check destination statuses, **Send now** for one queued delivery, or **Send all** for every queued delivery. Keep the tab open while sending. The chosen statuses still apply. Search published articles by title, outlet, or URL, and use **Hide from recent** to remove an item from the list. **Show hidden items** lets you restore it. Live links open in a new tab. With Connector 0.8.7, outlets using Publish to Apple News also show the Apple News share URL when that plugin makes it available.

## Dashboard navigation

- **Submit Articles** opens first. Upload files, import Google Docs or choose Paste or write. Add articles expands the importer during review. Switch articles from the list or use the compact selector on smaller screens. The toolbar counts selected articles and outlet deliveries, jumps to missing fields and previews the active article. For multiple destinations, use Preview for to see each headline and scoped links. Outlet overrides & SEO includes reset, canonical and indexing controls.
- **Articles** opens Recent Publications, alongside Drafts, Pending, Calendar, Article Library and Edit by URL.
- **Campaigns** keeps the current spreadsheet in view. Expand Start a new campaign to replace the list.
- **Maintenance** shows publishing health by outlet, delivery activity and system status. Account checks run sequentially only when requested. Cached Connector versions, recent account checks and library sync times are shown separately. Scheduled totals come from the local index, cached for five minutes. A past-due item was still scheduled in that index 15 minutes after its intended time. Confirm live status before taking action. Dashboard deliveries waiting 30 minutes or longer are flagged for review, including intentionally paused batches. Queue timing begins when a delivery enters a tracked state in this version.
- **Maintenance → Content freshness** uses the local article index. Select a cumulative 6, 12, 24 or 36 month threshold to see published posts sorted by the oldest WordPress modification date. Automated edits can change that timestamp. Unknown dates are separate. Totals use a five-minute cache. Existing entries receive dates during regular sync and the 30-day archive pass.
- **Maintenance → Link health** opens link health and shortcuts to verification, repairs and linking opportunities. **Redirects** shows the next address reported by the existing HEAD check. Review the editable suggestion before replacing a URL in one article or across all matches. No redirects are followed. If an address is missing, recheck under Possible broken links. URLs equivalent after normalization require manual review. Bulk changes share the paced queue and undo history.
- **Settings** groups sites, updates, authors, saved add-ins, spreadsheet and backups. Existing tab URLs remain valid.

On upgrade the dashboard needs ALTER permission to add the local article modification timestamp and saved redirect destination (library and verification schema 2). Updates run on first use during sync and verification. Existing progress is retained. No additional destination queries or new automatic checks are required.

## Article Library and editorial links

Update the dashboard to 1.0.36 and each connector to 0.8.89, including the dashboard host for local tracking. In **Article Library**, click **Start sync** once. This is opt-in. The dashboard creates its local `{prefix}grit_library` table on first use (schema 2, InnoDB with FULLTEXT support and CREATE privilege). The new change log and notices tables require CREATE privileges on their respective installations. Pause stops the worker and retains the index. Disconnecting a site hides its entries. Treat dashboard backups as sensitive because the index includes unpublished article excerpts.

- Existing progress carries over. The first tracked sync creates a destination table named `{prefix}grit_changes`. The connector records post IDs, sequence numbers and scheduled publication flags on WordPress status transitions (including same-status saves) and permanent deletes. It retains 8,192 to 8,447 recent events and continues tracking during a dashboard pause.
- Each dashboard stores its own checkpoint after a successful local write. A tracked incremental request reads at most 25 changes plus one lookahead, loads only the matching post IDs, and skips post lookups entirely when idle. Repeated changes on a page share a lookup. **Sync now** also uses the log. Check **Outlet progress** for the tracking mode.
- Existing indexes use one date-based catch-up to establish the checkpoint. Older connectors, unavailable logs and expired checkpoints fall back to ID/date checks. Writes bypassing WordPress post hooks, term-only changes and deletions outside the retained history may need the 30-day reconciliation.
- The dashboard seeds `{prefix}grit_library_notices` once from locally indexed scheduled and pending posts during sync. Submit Articles, Recent Publications, Calendar and Pending show up to 20 unchecked items at a time. Use **Mark checked** beside one item or **Mark shown as checked** for the displayed group. Both affect only your view and leave your editor in place. A pending title opens the dashboard editor in a new tab after confirming the post is still pending. Opening a title leaves its notification unchecked. An article stays in Pending until its status changes. A new transition back to pending after an observed status change produces a new notice. Scheduled publication alerts begin with tracked transitions or previously indexed scheduled posts. Notices follow sync timing.
- The Library tab checks progress every ten seconds during active indexing and can wait up to five minutes between idle checks. Background sync continues independently.
- Search by keyword, outlet, author, category, tag, status and Eastern publication date. Published is the default. Text preview uses up to 6,000 characters from the beginning of the article. Open, edit, change status or trash through the existing destination controls. Password-protected, private and trashed posts are skipped. Results reflect the last scan, so verify the live post before making a change.
- In **Review article body**, the paste editor or **Edit and resend**, open **Link suggestions**. Choose an outlet, enable cross-site suggestions if desired, then **Find links**. Local full-text search weights titles, tags and categories above body text. Longer matching anchor phrases get priority within a page. Enter keywords to search manually. Check the proposed phrase in context, change it to exact unlinked text if needed, and choose **Insert** or **Dismiss**. The limit defaults to three inserted suggestions per outlet. Existing anchors are skipped. For new submissions the shared editor displays all suggested links you insert. The delivery step keeps each link only for its selected outlet. Preserve the data-grit-outlet attribute when editing HTML.
- For reverse linking choose **Find incoming links** on a published item in the library or Recent Publications. The index searches earlier publications for words from the target title, tags and categories, excluding known links to the target. Choose **Review link** to open the older post, check the current text, then insert, preview and save through the normal version-checked editor. Nothing is auto-linked. Results are candidates, not an audit of all existing backlinks.
- **Exclude from links** hides a post from suggestions while retaining its library entry. Exact category/tag labels Sponsored, Sponsored Content, Advertorial and Paid Content are filtered from candidates. Review commercial suitability before approving a link.

### Bulk internal links and undo

Choose **Find incoming links** on a target article. Same-outlet suggestions are the default. Enable **Include other outlets** for cross-site placements. Edit exact anchor words, review the highlighted indexed context, select up to 100 source articles across pages and choose **Queue selected links**. Changing cross-site scope clears the selection. The Connector checks the live HTML and links the first eligible exact match. Existing links, headings, captions, sponsored sources and duplicate destinations are skipped. Context comes from the indexed excerpt and can differ from live text. The cap defaults to three active bulk insertions per source article (1–10), counted from dashboard history. Undo frees a slot. Unrelated manual edits do not change this count.

**Article Library → Link history and undo** lists successful inline repairs, bulk repairs and bulk insertions from this version onward. Choose **Undo** or **Undo batch**. Edits in the full article editor and earlier releases are outside this history. Repairs, insertions and undo batches share one WP-Cron queue and wait at least a minute between articles. Closing the dashboard is safe. Check progress and issues in the Library.

The dashboard creates `{prefix}grit_library_history` (schema 1) on first use. It stores change metadata and signed inverse edits for the affected markup. Undo requires the exact post-edit body, permalink and original outlet signing salt. Undo later changes first. Conflicts are skipped for review. Successful undo clears the inverse edit and retains the history entry. No destination database migration or additional background crawl is needed.

### Link health and submission checks

**Article Library → Link health by outlet** lists affected published articles per outlet and across the network. Click any number to clear other search criteria and open the matching articles. Each article counts once per column. Orphans have zero incoming internal links. Linking opportunities have exactly one and exclude blocked or sponsored articles. Choose **Find incoming links** to look for relevant placements. Broken links and redirects count source articles with saved 404/410 and 3xx results respectively. A zero can mean links have not yet been checked.

Counts use local data, cached for five minutes. **Refresh counts** recalculates them without contacting any outlets. Run **Verify all** under **Possible broken links** to update verification data. Lists use the latest index, so changes since the displayed timestamp can affect totals.

Choose **Orphans** or **Possible broken links** under Article Library. Orphans have no observed links from other published posts on the same outlet. The second filter lists articles with links to connected outlets that have no matching published permalink. Use **Verify** for one HTTPS HEAD request to the indexed address, without credentials or redirect following. Only 404 and 410 are labeled broken. Results are cached for one hour. No recurring crawl runs.

**Verify all** queues unique addresses across every page of the current search. One dashboard-wide WP-Cron job checks one link at a time and waits at least 60 seconds after each check. Low traffic can delay cron. Closing the tab is safe. Reopen **Possible broken links** for progress, **Refresh results** for individual outcomes or **Stop verification** to cancel remaining checks. The local `{prefix}grit_library_verify` table retains completed individual and bulk results outside subsequent filtered runs while the addresses remain indexed. This table is created on first use. A new run reuses fresh one-hour cache entries.

Choose **Confirmed broken links** for saved HTTP 404 and 410 results. These reflect the last check. Recheck older findings under Possible broken links before editing. Choose **Replace link** or **Remove link** to inspect the current article. Confirm to update all matching occurrences in that article only, including variants with fragments or tracking parameters. Replacement uses the exact new HTTP(S) URL. Removal keeps the anchor contents. The dashboard refuses stale previews and refreshes the article’s indexed links on success. Inline repair requires Connector 0.8.87 on the source outlet.

**Fix across articles** previews all indexed published articles with this confirmed URL across connected outlets, regardless of search filters or pagination. Review the list, choose **Replace all** or **Remove all**, and confirm. If the list changes, review it again. One bulk repair can run at a time. WP-Cron reads each live article and makes a version-checked edit, then waits at least 60 seconds before the next article. It continues after you close the tab. Check progress and issues under **Confirmed broken links**. **Stop repairs** cancels remaining work and leaves completed edits in place. Unconfirmed saves require manual review. The latest summary remains until the next run.

The first compatible sync page creates the local `{prefix}grit_library_links` table (schema 1). No progress reset is needed. Let the normal 30-day pass finish after upgrading each Connector. Reports are estimates. The scanner reads up to 256 KiB of stored HTML per published post and collects up to 80 unique destinations with a roughly 12 KB URL budget. Dynamic embeds, template links, pages, aliases and redirects may be missed. Only links to connected outlets are indexed. No public-page processing is added.

Use **Check article** on a pasted or batch review article, or submit to review warnings before sending. Checks include SEO description, heading order, missing credits, malformed links, duplicate slugs and unmatched connected links (first 40 eligible URLs). Indexed checks depend on selected outlets and library coverage. Warnings are advisory and never trigger live verification.

### Outlet progress

Expand **Article Library → Outlet progress** for indexed and total articles per outlet, the last completed pass and connection errors. Last successful sync shows the latest successful page or change check in Eastern time. Initial indexing estimates use the last two to six intervals between successful pages for that outlet. The estimate can change with traffic, retries, and whether the library stays open. Counts update during visible sync. Totals arrive with each outlet’s next successful check and are cached on the outlet for an hour. They count published, scheduled, pending and draft posts without passwords. Custom role restrictions and changes since the last count can cause differences. A completed pass means the cursor reached the end of the archive.

You can close the dashboard after starting sync. WP-Cron on the central installation must be running. For predictable timing on a low-traffic site, schedule `wp cron event run --due-now` every minute on the dashboard host.

### Indexing load and freshness

The administrator-only connector route reads a descending window of up to 300 IDs and returns at most 25 editable posts, with batched author and term lookups. No visitor tracking, public-page indexing, remote cron or external AI service is used. One dashboard worker rotates through outlets using the first connected account per site. WP-Cron targets one page per minute across the network. A visible library tab requests one page every 10 seconds, with a shared database lock and throttle. Each outlet retains its archive cursor through upgrades. New dashboard publications enter the index from confirmed delivery data when sync is enabled. Searches never contact the outlets.

After its own first full pass, each outlet runs a catch-up check, then checks for changes every two hours. The connected dashboard installation (matched by WordPress home or site URL) reads locally using the connected administrator’s permissions every 15 minutes. Fallback checks use ID and modification/publication time, with an overlap and separate pagination. Full archive reconciliation starts 30 days after each outlet finishes. Untracked changes can remain visible until that pass reaches them. Existing initial, incremental and archive cursors continue without a reset. A large archive may take days to finish. Repeated sync errors back off from ten minutes to two hours.

Indexing, background link verification and bulk repairs share a nonblocking database lock. Workers defer to active dashboard delivery locks and publishing cron events due within 30 seconds. Deferred workers retry on WP-Cron. A step taking eight seconds or longer pauses all three maintenance workers for ten minutes. Publishing never waits for this lock. An already running request can finish alongside a new publication. No manual migration or restart is needed.

Rank Math controls the final SEO markup. In local tests with Rank Math 1.0.285, an indexed article used the supplied canonical URL. Choosing noindex suppressed the canonical tag even when a URL was saved.

With sync enabled, **Sync now** in Outlet progress prioritizes one outlet, and **Sync all** queues all outlets sequentially. These controls advance unfinished initial scans and request changes for completed outlets, without restarting an archive. Timing depends on WP-Cron, queue load and connectivity.

## Publication spreadsheet

New regular submissions are logged by default. Clear **Add to publication spreadsheet when live** for any pasted article or individual document, or turn off **Settings → Publication spreadsheet** to pause logging and Google sync. Pausing keeps existing rows. This applies to normal submissions only, excluding campaign releases and campaign documents sent through review. There is no historical backfill.

**Download publication CSV** works without a Google account. Each confirmed live placement has a title, outlet, destination author, Eastern publication date, live URL and source. New Google Docs imports use a standard document link without sharing parameters. Other sources say **manual**. Older Google imports stored only a hash and show **Google Docs (link unavailable)**. Keep the spreadsheet private. Readers will see the source links, and Google Drive permissions still apply.

An opted-in job updates the same log row on subsequent confirmed publications. Repeated live URLs are deduplicated. Drafts, pending submissions and failures do not log until the dashboard confirms publication. Scheduled articles get a WP-Cron check after their planned time. Refresh the delivery in Recent Publications to pick up changes made directly at an outlet. The log is a publication history, so trashing a post does not erase the previous publication. Connector 0.8.70 returns the actual title and byline immediately. Older connectors need a background lookup.

### Optional Google Sheets sync

1. Create or choose a private Google spreadsheet. In the dashboard, open **Settings → Publication spreadsheet → Connect Google Sheets**, paste its URL and download the private setup script. The dashboard needs a publicly reachable HTTPS REST endpoint.
2. Create a **private standalone project** at [Google Apps Script](https://script.google.com/home/projects/create). Replace the sample code with the contents of the text file and save. Never share the script, paste it into a shared project or deploy it as a web app. Delete the downloaded copy once installed.
3. Run **install** once and authorize the script. It reads the full publication log, creates a dedicated tab and installs a five-minute refresh trigger. Keep your own edits on separate tabs. Running install again in the same project reuses the tab and replaces its trigger. The dashboard shows the last data request. Check the Apps Script Executions page for Google write errors.
4. To disconnect, revoke access in Settings and remove the trigger from Apps Script. Regenerating the setup file also invalidates the previous key. Neither action removes existing Google data.

The script holds a read-only bearer key scoped to the six-column log. The dashboard stores its hash and the spreadsheet ID in the non-autoloaded option `grit_log_sheet`. No Google password or destination credentials are sent to the sheet. Logging uses `_grit_log_row_*` submission metadata, `grit_log_submissions` and `grit_log_last_read`. No schema migration is required.

### One update email per submission

To enable email after upgrading from 0.8.70, download a new private script in **Settings → Publication spreadsheet**, replace the code in the same private Apps Script project and run **install** again. This rotates the old key. The updated script confirms the exact spreadsheet contents after Google finishes writing. Reload the submission page after the first confirmation.

On a pasted article or above the batch review list, check **Email once when the spreadsheet is updated**. Choose one of your ten most recent recipients or enter an address, then customize the subject and plain-text message. WordPress appends the spreadsheet link. Google sharing permissions are unchanged. Only choose recipients authorized to see the entire publication log.

The option starts off. Each click of Submit can queue one email, covering only the regular placements successfully queued with spreadsheet logging selected. Campaigns and unlogged items are excluded. Every included placement must go live and appear in a confirmed spreadsheet sync. Resolve failures and drafts before expecting the email. A scheduled placement holds the notification until publication. Google runs approximately every five minutes and WP-Cron handles email after confirmation.

**Submit Article(s)** shows your pending emails with cancellation and a separate retry for a rejected mail handoff. A successful WordPress mail handoff does not guarantee inbox delivery. Check the site's mail provider if the status is uncertain. The key can acknowledge sync but cannot choose recipients or compose messages. Non-autoloaded `grit_sheet_notice_*` options hold pending notifications. Successful handoffs remove them. `grit_log_confirmed` stores the latest confirmed snapshot signature and `_grit_recent_recipients` stores suggestions per administrator. No database migration is required.

## Author defaults

In **Settings → Authors**, typing a display name suggests a lowercase hyphenated username and a matching `@placeholder.com` email. Edit either field to override it. Clear a field to resume suggestions on the next edit. A verified email is best for access. Placeholder.com is a real external domain. The dashboard requires Connector 0.8.89 for generated placeholder addresses. While active the connector blocks core password resets and old-address change notifications for these accounts while their address is a placeholder. Replace placeholders before disabling the connector or enabling third-party mail.

## Settings navigation

**Sites & updates** groups dashboard and connector updates. Search destinations by label, URL or username. Search filters the displayed rows only. Bulk updates still cover all outdated connectors. Open **Connect a site** to add an account. **Saved add-ins**, **Spreadsheet** and **Backup & restore** load independently without checking outlet versions.

## Saved add-ins

Under **Settings → Saved add-ins**, create, edit or delete shared closing text. Paste formatted text directly to keep embedded links. Select words and click **Link** to add a web or mailto link, or choose **Unlink** to remove it. Use **HTML** for source edits and **Visual** to return. Plain-text clipboard content has no hidden link destinations. The library uses the non-autoloaded WordPress option `grit_article_add_ins`.

In **Submit Article(s)**, choose a saved closing and click **Add to end** for a pasted article or an individual document in batch review. The closing appears in the article body. Edit or remove it there. For a source file, an empty body or a preset with an existing closing, the separate closing field stays at the end. Repeat to combine closings. Preview shows the final order and hovering over a link shows its destination. Every selected outlet receives that copy. Changes to the library leave queued and published articles alone. Direct spreadsheet releases skip add-ins.

## Video and audio embeds

Paste one public media URL per paragraph in the editor, Google Doc or Word file. Preview the article to check the player. For example, a YouTube share link such as `https://youtu.be/dQw4w9WgXcQ` can be plain text or a hyperlink displaying the same URL. Links in sentences and links labelled “Watch now” remain links.

Supported formats include YouTube videos, Shorts and live URLs, public Vimeo video IDs, Spotify tracks, albums, artists, playlists, episodes and shows, and SoundCloud tracks and sets. Use full provider URLs for audio. The dashboard removes query options such as start times and tracking parameters. Opening a preview loads the corresponding external players. Availability depends on provider privacy, embedding permissions and browser restrictions.

Delivery uses WordPress’s built-in `[embed]` shortcode and oEmbed on each destination. No additional connector update or API key is needed. Pasted iframe and script code is unsupported.

## Inline images from your computer

In **Submit Article(s) → Review article body**, place the cursor in Visual or HTML view and click **Insert image from computer**. Preview before submitting. Each included article sends its local images directly to its own selected outlets. Keep the tab open until submission. After reloading, remove and reinsert any unsent local images. The featured image is separate.

Each review upload has an **Image credit** field next to its thumbnail. Edit it there or beneath the image in **Preview article**. Leave it blank to use the default caption. Update destination connectors to 0.8.80 before sending individual credits.

In **Submit Article** or **Edit and resend**, use **Insert image from computer** to place JPEG, PNG, GIF, or WebP files in the article body. Select the destinations and queue the article. The browser sends the image files directly to the selected sites over HTTPS. The dashboard keeps references for the queue and does not create a central Media Library copy. The destination connector inserts its own attachment URLs into the article.

Inline images require Connector 0.6.0 on each selected site, and the destination must allow the dashboard browser to reach its WordPress REST API. Each article can have up to 25 inline images totaling 15 MB. Keep the editor open until the uploads finish. External image URLs already in the body retain their existing URLs.

## Batch uploads

Choose an article from the review list to load its outlet settings. The review form keeps your edits as you move between articles. Open **Submit Article(s)** to import up to 10 Word (`.docx`) or UTF-8 text (`.txt`) files for review. Each file can be up to 40 MB, subject to the site's PHP upload limits. Word import requires PHP ZIP and DOM. It handles paragraphs, standard headings, emphasis, hyperlinks, embedded images, tables with headers and merged cells, and nested bullet or numbered lists. Tables and lists use the destination theme’s styling. Review documents with custom numbering or complex page layouts before publishing.

In **Submit Article(s)**, paste Google Docs share links one per line and choose **Import Google Docs for review**. Set each document to **Anyone with the link** with Viewer access and allow downloads. The dashboard imports each document as a Word export, using the same 40 MB size limit and the same total of 10 documents awaiting review per administrator. If a link fails, the other imports can still be reviewed.

When you upload a Word file in **Submit Article** or **Batch Upload**, its first embedded image becomes the featured image and is removed from the body. The remaining images stay in document order. You can explicitly choose a different featured image during review. Word images require Connector 0.7.0. The original document is retained as before, and extracted images become Media Library attachments on the destinations only. Use JPEG, PNG, GIF, or WebP for up to 25 distinct embedded images with a combined limit of 15 MB and a 5 MB limit per image. Larger imports require Connector 0.8.47. Allow room for base64 encoding in the destination request limit (32 MB recommended).

Batch imports discard empty headings and Word bookmarks while preserving external hyperlinks. The first text line in each document becomes its editable article title and is removed from the body. For each article, select one or more outlets. Review each selected outlet’s publishing account, title or slug override, categories, author, SEO description, and status. The article body and optional featured image are shared across those deliveries. Categories and author shortcuts come from Settings for that destination. In Batch Upload, type an author’s name to filter saved choices and search the outlet’s current author directory. Live search requires Connector 0.8.4. An optional SEO meta description requires Connector 0.3.0 or later and Yoast SEO or Rank Math on the destination. Each selected article is queued independently after you confirm the review.

## Edit by URL

Open **Grit Daily Plugins → Publishing Dashboard → Edit by URL** and paste the current permalink for a standard WordPress post on a connected site. If more than one account is connected to the site, select the account to use. Review the current post, then queue your changes. The existing post keeps its ID. Changing a slug or publication date may change the permalink. **Edit by URL** and **Edit and resend** use the same form for existing posts. The form shares the bulk editor’s metadata, image credits, author search, suggested closings, preview and Eastern timing controls. The native WordPress editor retains inline uploads. Use **Keep current status** for corrections that should preserve publication timing. Connector 0.8.75 adds explicit backdating for live and scheduled posts and displays Apple News links when available. Featured credit edits affect the shared Media Library item. Body credits apply only to this article. A change on the destination after you open the editor pauses the update for review.

The dashboard, plugin listings, and connector operations are restricted to accounts with the WordPress `manage_options` capability. Reconnect any existing accounts that lack administrator permissions before using Connector 0.5.0.

## Delivery recovery and corrections

Open **Grit Daily Plugins → Publishing Dashboard**. In **Submission progress** or **Recent Publications**, retry a failed destination with the same operation ID. If a previous write cannot be confirmed, the dashboard asks you to inspect the destination before sending a new operation. Reconnecting the same publishing account preserves its saved deliveries.

Use **Edit and resend** on a delivered post to review the current destination version and queue a correction to that same post. The slug, status, author, and categories stay in place unless you edit them. The connector rejects the correction if the destination changes after review. Upgrade the Connector to 0.4.0 for destination edit and reconciliation support.

See the [Grit Daily admin theme and sidebar guide](docs/grit-daily-admin.md) for reusable design tokens and the shared menu contract.

## Image captions and filenames

When the featured image comes first, enable **Use the first text paragraph below each image as its caption** and put the credit directly below the image, followed by the headline on its own line. Leave the option off if there is no credit between the image and a plain-text headline.

Set a **Default image caption** once per article, such as “Courtesy of Amber Goetz.” It fills in missing captions on uploaded featured and inline images. A Word paragraph styled **Caption** immediately after an image keeps its own caption. Featured captions are stored in the destination Media Library, and whether they appear above the article depends on the destination theme. Inline credits appear with the image.

Word-imported filenames use the article title and the image’s document order, such as `article-title-featured.jpg` and `article-title-image-2.png`. Caption delivery requires Connector 0.8.5.

## Releases

Run `bash scripts/package.sh` to build both installable ZIPs. Push a matching version tag such as `v0.1.0` to trigger the GitHub release workflow. Main branch pushes validate and package the plugins. Both active plugins offer **Check for updates** under **Plugins → Installed Plugins**. When a compatible update is available, use **Update now** on the plugin row. Update checks and downloads use public release assets and require the WordPress host to reach GitHub and its release asset servers. The dashboard also offers an opt-in setting for automatic updates. Private GitHub releases need a separate deployment method.

## MVP scope

This release uses the classic WordPress editor, pasted text or HTML, UTF-8 text uploads, per-site post settings, background delivery, connector-based replay protection, and a featured image. Confirm the destinations and settings before queueing. Author and category IDs are destination-specific. Upgrade both plugins to use category and author lookup and to send tag names or manual category names.

Importing externally hosted images, per-site image overrides, additional SEO fields, and automatic retries are follow-up work. The connector reports Yoast and Rank Math presence. If a connector write fails after claiming an operation, it stops replayed writes until an operator checks the destination. Drafts and media created before an error can require cleanup on the destination.

Validate deployments on authorized staging sites before connecting production.

Recent Publications shows up to 50 deliveries across Published, Drafts, Failed, and Other deliveries, with 10 per page. Use **Publish now** in Drafts to publish an existing destination draft immediately. To publish multiple drafts, select them on the current Drafts page and click **Publish selected**. Use **Change status** to queue a status-only update, or set **Post status** while editing an article opened by URL. These controls require Connector 0.8.9. **Send now** starts queued changes immediately. Enter all manual schedules and backdates in **Eastern time (America/New_York)**. The calendar groups posts by Eastern day and month and labels each time EST or EDT. Times that do not exist in spring or occur twice in fall require a different time. Existing queued timestamps and previously scheduled posts retain their original instant.

**Drafts** and **Pending** list the most recently edited articles first within each outlet. The small line under each title shows the author, last edit in Eastern time, categories and tags. Search filters by title, author, category, tag or outlet without another request. Filtering clears selections that become hidden. **Select all shown** affects visible matches only. The first page shows up to 20 articles per outlet. Choose **More from this outlet** for additional pages. Update each connector to 0.8.79 for full details on both tabs.

In **Pending** or **Drafts**, select individual posts across outlets or use **Select all shown** for the currently loaded rows. **Publish selected** asks for confirmation. **Edit selected** opens each article with a featured image preview, searchable outlet author picker and Visual or HTML editing. With Dashboard 1.0.10 and Connector 0.8.74, review the canonical URL and indexing, append a saved closing, preview the article, switch between Draft and Pending or backdate publication in Eastern time. Clearing the canonical and selecting Index restores site defaults. **Featured image credit** updates the shared Media Library caption on that outlet. **Body image credits** changes the article only, with a default for missing captions and separate fields for standard WordPress caption shortcodes, single-image figures and simple image paragraphs. Use HTML view for custom layouts. Live results show Apple News when the outlet supplies a share URL. Pending links are rechecked about once per minute for five minutes while the results stay open, with a manual check afterward.

Connector 0.8.73 adds slug editing, a searchable checklist of the outlet’s current categories and comma-separated tag names. Outlets with Yoast SEO or Rank Math also show the current meta description. Only changed fields are submitted. Clearing tags or the description removes the previous value. Leave the author unchanged to keep the existing byline. Use the article list or Previous and Next to switch between posts. Each article can keep its status, publish immediately or use its own Eastern date and time. **Copy timing to all** optionally shares the current selection. **Apply changes** validates all schedules before processing. Failed articles retain their edits and timing while the panel stays open. Only edited bodies are sent. Choose a replacement featured image per article, preview it and optionally add a caption. Undo replacement restores the original preview. Only Apply changes sends the new file to the outlet. Keep the tab open while the dashboard processes one post at a time. Successful items leave the selection. If a post changed, refresh and review it before retrying.

In **Recent Publications → Failed**, choose **Edit and resend** to update and resend a failed delivery, including one created in Batch Upload. The destination must run Connector 0.8.12 to verify whether the first attempt already created a post. If it did, the dashboard restores the link to the existing post. **Remove from recent** is reversible using **Show hidden items** and keeps the original submission.

**Submit Article(s)** opens the document workflow. Use **Paste an article instead** for the editor. New outlet selections default to Published. Each regular submission sends one article to one outlet at a time, with at least 1.5 seconds between confirmed deliveries. Eligible failures get one retry after three seconds using the same delivery key. Unexpected drafts are corrected on the existing post with the requested publication date. Intentional drafts and pending posts stay in their requested status. Scheduled posts advance on schedule confirmation. WP-Cron continues the sequence if you leave the page, so background timing depends on your WordPress cron frequency. A paused run waits for a decision even if you close the progress window. Use Connector 0.8.60 or later for full draft recovery. Each article needs at least one embedded document image or an uploaded featured image. Article-wide SEO and tags apply when the outlet override is blank. The author picker lists your five most-used authors for each outlet first, and category search filters the available checkboxes without clearing your selections.

After submission, the **Submission progress** dialog shows current destination URLs, retry actions, and **Publish now** for drafts. Newly sent inline images use standard WordPress captions.

In dashboard **Settings**, expand a destination and select **Update connector**. Install Connector 0.8.16 or later once on each destination to enable the action. The destination account must be allowed to update plugins, and WordPress must have direct filesystem access. The connector checks the project’s GitHub release and updates its own plugin.

Settings shows each destination’s installed Connector version and puts outdated connectors first. **Open WordPress Plugins** links to the destination when a manual update is needed. **Refresh versions** checks again. **Update outdated connectors** processes each eligible site once, even with multiple connected accounts, and reports any site needing attention.

Under an outlet’s **Publishing options**, **Search indexing** defaults to **Index (site default)**. Choose **Noindex** to request that search engines omit the article. Set a full **Canonical URL** to point to the preferred copy. Edit and resend can change either setting, and clearing the canonical URL restores the destination default. Custom settings require Connector 0.8.21 and work with WordPress core, Yoast SEO, and Rank Math output.

Open **Authors** to create a WordPress Author account on one or more connected destinations. Choose one account per site and review each result on the Authors page. Enter a display name, username, email, and optional bio and headshot. The headshot appears through WordPress avatar support. The destination must run Connector 0.8.24 or later, and the connected account needs permission to create users.

**Settings → Dashboard updates** checks GitHub automatically. **Update dashboard** stays disabled until a newer compatible release is available. The update runs in place and verifies the installed version without leaving Settings. Use **Check for updates** to retry a failed check. Hosts that require filesystem credentials can use the WordPress Plugins page.

Submission progress and Recent Publications display the failed delivery step when available. Connector 0.8.28 or later reports whether a destination-side failure occurred during images, categories and tags, or the post write. Retry uses the original delivery ID when available.

Open **Pending** and choose a destination account to browse posts awaiting review, including posts created on that site. **Edit and resend** keeps the current author by default and lets you choose a different destination author with Connector 0.8.32 or later.

## Campaign spreadsheets

Use Dashboard 0.8.58 or later with Connector 0.8.57 or later. Refresh category lists in Settings. In **Campaigns**, download the [CSV template](plugins/grit-daily-publishing-dashboard/campaign-template.csv) or use one standard Excel worksheet. Use row 1 for exact labels in any order. Only Draft is mandatory. Extra columns are ignored and listed. Use plain values in recognized columns, no formulas, up to 500 rows and 2 MB. XLSX needs PHP Zip and DOM. CSV must be UTF-8 with comma delimiters and quoted fields containing commas.

| Label | Behavior |
|---|---|
| Draft | A downloadable Google Docs URL as the cell value. One row per unique Google Doc. The normal importer reads its headline, body, first image and recognized captions. |
| Outlet | Exact connected account labels separated by commas. Missing, unknown, ambiguous or conflicting accounts require review. |
| Author | Nickname, full first and last name, or display name. One name is matched independently on each outlet. Leave blank to use the connected account. |
| Title | Overrides the imported headline. |
| Publication Date | YYYY-MM-DD or a standard Excel date. Blank or today publishes now. Past and future dates use 8 a.m. America/New_York, converted to UTC with daylight saving. Correct blocked dates and reload the sheet. |
| Slug | Optional WordPress slug, otherwise derived from the title. |
| Meta Description | Uses existing SEO integration. |
| Tags | Comma-separated names. |
| Category | One exact name matched independently against each outlet’s saved categories. An unmatched name stays unselected and requires review. |
| Photo Credit | Plain-text default caption for images without an existing credit. Hyperlink targets, licensing and editorial notes are not imported from separate columns. |

The column guide lists configured outlet labels, URLs and usernames. After upload the dashboard refreshes authors and categories for outlets with a named byline or category. It compares whole names without regard to case or repeated spaces and includes saved author shortcuts. IDs are local to each site. Missing, ambiguous, incomplete or unavailable matches need review. Update both plugins to 0.8.59 or later to load directories beyond 1,000 authors. Click an issue or Resolve to search outlets, authors and categories or edit missing row details. Select an explicit default to clear an unmatched value. Save and recheck returns to the campaign without publishing. After changing a profile, reload the spreadsheet to refresh matches.

The report counts ready rows, rows needing review, blocked rows and previous imports. Filter to issues to locate exceptions. Use Edit row to fix duplicate document links, malformed Google Docs links and invalid dates. This check does not download the documents or verify their images.

Loading a file replaces the current administrator’s list in user metadata. It does not send articles. Check labels, dates, credits and approvals before choosing rows. Use **Import for review** to fill available slots in Submit Article(s) (ten total), adjust bylines, images and overrides there, then submit. Rows with warnings start excluded. Refresh Campaigns to see updated availability.

**Submit selected** starts a paced campaign with Dashboard and Connector 0.8.60. Keep the Campaigns tab open. The Dashboard imports one Google Doc and releases one outlet at a time, waiting for WordPress to confirm a published or scheduled post before proceeding. A confirmed schedule lets the run continue immediately after the normal 1.5-second pause. It does not wait for the future publication day. The Connector tries to correct unexpected drafts on the same post with the requested date. Direct submission requires an embedded image. Combine all outlets for one Google Doc on one row.

The Dashboard retries eligible delivery failures and temporary Google connection failures once after three seconds. If a problem persists, choose **Retry**, **Move on**, or **Stop**. **Retry status** only updates an existing draft. Uncertain writes require investigation. Skipped delivery failures stay in Campaigns and Recent Publications → Failed beyond the usual 50 entries. Import errors stay on the spreadsheet row because no destination job exists yet.

After stopping or closing the page, reload Campaigns, use **Resume waiting** for already prepared outlets, then select remaining ready rows. The current request may finish after you leave. Campaign deliveries prepared by Submit selected are excluded from cron and Send all while waiting. Existing queued jobs retain their original background behavior. Articles sent from the review editor use the regular paced sequence.

### Working through a campaign

Choose **Resolve issues** to open the first editable problem. **Save and next** validates your changes and opens the next unresolved row. **Skip for now** leaves the current row unchanged. At the end of the pass, choose **Review skipped rows** to revisit them. Close at any time and reopen Resolve issues to continue with outstanding rows. Saving does not publish or download documents. Google Docs permissions and images are checked on import. Submitted deliveries keep their separate recovery controls.

For a repeated category or author mismatch, select a replacement in **Resolve issues** or **Edit row**. Check the box beneath the field to apply it to every listed match on that publishing account, including the current row. For example, choose Tech to replace Technology. The count covers exact matches in the current spreadsheet that have not been imported or manually resolved. Other outlets and unrelated fields retain their own settings. Leave the box unchecked to edit just this row.

Use **Edit row** before sending to choose a date and set authors and categories separately for each outlet. Saving rechecks the row without publishing. For a document already in review, the changes apply to the saved draft. Reload any open review page before submitting. Once submitted, use the controls for the affected delivery.

**Reload campaign** reads the saved queue. **Refresh outlet statuses** checks current WordPress post statuses, including scheduled posts. **Only rows with issues** includes failed deliveries. **Retry failed deliveries** processes eligible failures one at a time and skips confirmed successes and uncertain writes. Use Edit delivery to investigate or correct a failed submission. A post returned as a draft can be published directly. For an import error, correct the row or document permissions and select it again.

**Download results CSV** exports the active campaign with the source row, article title, outlet, status, live URL and Google Doc. Each tracked destination has its own line. URLs use the last confirmed publication status, so refresh statuses first. Export before loading a different spreadsheet. Edits do not change the uploaded file.

**Download PDF report** includes confirmed publications and scheduled placements. Refresh outlet statuses first. Scheduled posts show their planned Eastern date and time without private preview links. The summary distinguishes unique articles from outlet placements. Unresolved campaigns produce interim reports.

**Completed campaigns** saves a report automatically once every row has deliveries and every delivery is confirmed published or scheduled. Each administrator sees their own history with an editable title, first recorded completion date (Eastern), unique article count and PDF download. Saving a title also updates the PDF heading. While a campaign is active, refreshing statuses can update the saved report. Loading another sheet replaces the working list and freezes the previous report. Scheduled entries in older reports stay as recorded. Existing delivery records remain available for retries and duplicate protection.

History uses the user metadata key `_grit_campaign_history` and a non-autoloaded `grit_report_` option per report. Only PDF display data is retained in these snapshots. PDFs are rendered locally on download. No schema migration is needed.

### Release performance checks

GitHub Actions tests the built ZIPs on disposable WordPress before uploading artifacts on main, pull requests, version tags and manual releases. A failed package job blocks publishing. See the workflow summary for file, PHP memory and SQL counts.

Public, unrelated AJAX and Library sync initialization must issue zero queries or WordPress HTTP requests. The Connector may load two files and 96 KiB. Dashboard limits are one file and 48 KiB, or three files and 320 KiB for sync. Tests also check repeated guest avatars, REST access, cron wiring, idle archive reads and batched writes. Review budget changes against measured costs. These deterministic checks do not measure live page latency.

For local runs build with `bash scripts/package.sh` then run `GRIT_TEST_WP=/path/to/disposable/wordpress bash scripts/performance.sh` with PHP CLI and Zip. Use a fresh test database with an administrator. The suite writes fixture posts, options and index data.

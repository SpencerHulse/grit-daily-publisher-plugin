# Changelog

## 1.0.36

- Check individual scheduled and pending notices without refreshing the dashboard. Keep earlier unread notices and the existing group action.
- Open pending titles directly in the dashboard editor in a new tab with a fresh status and permission check.

## 1.0.35

- Connector 0.8.89 logs article changes and deletions in a bounded per-site table. Incremental sync reads changed IDs and advances a separate checkpoint per dashboard. Retain in-progress indexing and older connector fallback.
- Show scheduled-to-live and pending notifications from the local library with per-user acknowledgment.
- Suggest editable usernames and emails from display names. Require updated placeholder safeguards for generated addresses.

## 1.0.34

- Lead with Submit Articles and group the remaining tools under Articles, Campaigns, Maintenance and Settings. Keep bookmarked routes.
- Switch between file and Google Docs imports. Review articles with a responsive list, a compact switcher, delivery totals and shortcuts for missing settings.
- Search outlets and preview destination-specific titles and links. Reset optional overrides without clearing the byline, categories or timing.
- Align edit and bulk review controls, condense recent filters and prioritize the active campaign. Keep the existing publishing queues, permissions and index checkpoints. No migration required.

## 1.0.33

- Load only the Google Docs importer script on an empty Submit Articles screen. Preserve editing and progress scripts for active submissions.
- Read compact metadata for up to ten review cards in one query, retaining support for older imports.
- Add packaged WordPress tests for import, progress assets and review performance. Document the [proposed dashboard layout](docs/dashboard-plan.md).

## 1.0.32

- Serialize indexing, verification and bulk link repairs. Yield to active deliveries and publishing events due within 30 seconds. Pause maintenance for ten minutes after a slow step.
- Keep existing indexing positions and incremental checks. Start the next full reconciliation 30 days after completion.
- Batch outlet progress counts into one query. Test 190,000 keys, delivery priority, lock contention, preserved progress and Rank Math filters in CI.

## 1.0.31

- Group dashboard navigation into Overview, Publishing, Content Library, SEO and Administration.
- Show cached outlet health, past-due schedules, long waits, delivery issues and Connector versions.
- Report freshness over 6, 12, 24 and 36 months using the modification timestamp supplied by Connector 0.8.88 during normal sync.
- Capture redirect destinations during existing verification. Support individual and paced bulk replacement with undo. Migrate local library and verification tables to schema 2.

## 1.0.30

- Add clickable link health counts by outlet and across the network in Article Library. Include redirect and linking opportunity filters and refreshable local totals.

## 1.0.29

- Add link history and queued individual or batch undo. Connector 0.8.87 signs inverse edits and rejects stale restores.
- Review and queue internal links from Find incoming links. Add optional cross-site scope, editable anchors, live duplicate and sponsored checks, and a per-article cap.
- Share the one-at-a-time repair queue and cooldown across insertion and undo runs.

## 1.0.28

- Review and replace or remove a confirmed broken URL across indexed articles in one background run. Process one article per minute with live version checks, progress, cancellation and per-article issues.

## 1.0.27

- Filter confirmed broken links using saved 404 and 410 results from individual and bulk verification.
- Preview, replace or remove matching links in one published article directly from the Library. Connector 0.8.86 checks the current article version before saving.

## 1.0.26

- Add Verify all to Possible broken links with filtered background verification, one-minute spacing, progress, cancellation and saved results.

## 1.0.25

- Rank link suggestions by context and anchor matches. Skip known links in reverse search.
- Add a dashboard link index, orphan and missing-target filters, and manual cached verification. Connector 0.8.85 includes bounded link data in existing sync responses.
- Add voluntary article checks and automatic warnings before regular submissions.

- Require packaged WordPress performance checks before GitHub release publication.

## 1.0.24

- Reduce Library polling while idle and load only the code needed for progress checks and Connector library reads.
- Batch up to 25 article writes per statement and omit article excerpts from link suggestion queries.
- Connector 0.8.84 skips repeated incremental archive queries when posts have not changed. Manual checks, periodic safety scans and weekly reconciliation remain available.

## 1.0.23

- Show the last successful sync in Eastern time and an estimated time remaining during initial indexing, based on each outlet’s recent pace.

## 1.0.22

- Preserve existing progress and switch completed outlets to incremental checks, local reads on the dashboard site, weekly archive reconciliation and automatic backoff. Add Sync now and Sync all. Connector 0.8.83 supplies changed posts.

## 1.0.21

- Add live indexed counts, totals and progress bars per outlet. Connector 0.8.82 includes the hourly cached total in the existing sync response. Existing sync cursors are preserved.

## 1.0.20

- Add an opt-in local Article Library with paged cross-outlet search, text previews and article management. Schema 1 is created on Start sync.
- Add outlet-specific internal and cross-site suggestions and reverse link review for older articles. Editorial approval is required.
- Connector 0.8.81 adds an administrator-only, cursor-paged library endpoint. Indexing is scheduled centrally.

## 1.0.19

- Add individual credits to local images in Review article body and edit them in Preview. Connector 0.8.80 saves the credit in the Media Library and article caption.

## 1.0.18

- Insert local images into imported articles in Visual or HTML review. Preview them before uploading directly to the selected outlets for each article.

## 1.0.17

- Add to end inserts linked closings into the current submission editor and synchronizes the body for preview and delivery. Source files and existing preset closings keep a separate editable ending. Preview exposes link destinations on hover.

## 1.0.16

- Preview and publish standalone YouTube, Vimeo, Spotify and SoundCloud URLs from the editors, Google Docs and batch uploads. Keep media URLs out of automatically detected image captions. Connector remains at 0.8.79.

## 1.0.15

- Pending now shares the compact Drafts layout and search. Connector 0.8.79 supplies author, last edit date, categories and tags for pending posts. Bulk selection applies only to visible matches.

## 1.0.14

- Draft rows and local search include category names. Connector 0.8.78 retrieves categories and tags together and returns both after edits.

## 1.0.13

- Both Grit Update All buttons show the current target and waiting items. Each run installs one update at a time.
- Dashboard and Connector 0.8.77 defer WordPress maintenance during Grit-managed installs until the validated package is ready to replace the active plugin. Keep maintenance through a required core rollback.

## 1.0.12

- Compact Drafts rows show the author, last edit in Eastern time and tags. Search loaded drafts locally and select visible matches.
- Connector 0.8.76 batches author and tag lookups for each draft page and skips totals and rendered content. Older connectors retain the basic list.

## 1.0.11

- Edit by URL and Edit and resend share metadata, credit, image, preview, saved add-in and timing controls with bulk review. Existing posts retain their inline image uploader and version checks.
- Connector 0.8.75 supports explicitly backdating published and scheduled articles and returns Apple News details when opening an article. Refresh open editors after updating.

## 1.0.10

- Pending and Drafts now include canonical URL, indexing, existing featured and body image credits, saved closings, preview, draft and pending transitions, and Eastern backdating.
- Show Apple News links alongside live bulk results and recheck delayed links without republishing.
- Connector 0.8.74 supports backdating drafts and pending posts and checks attachment permissions and the previous credit before updating a shared caption.

## 1.0.9

- Edit slugs, categories, tags and supported SEO descriptions per article in Pending and Drafts.
- Connector 0.8.73 supplies live category choices and tag names on request and accepts slug and taxonomy changes on existing posts. Older connectors retain the previous editing tools.

## 1.0.8

- Replace featured images in Pending and Drafts bulk review, with a local preview, optional caption and undo before saving.

## 1.0.7

- Review Pending and Drafts with the submission visual editor, HTML switch, featured image preview and searchable author selection per outlet. Load previews and editors as articles open.

## 1.0.6

- Set a separate status and Eastern schedule per article in Pending and Drafts. Navigate selected articles like the submission review and optionally copy timing to all.
- Validate the full set of schedules before sending. Keep failed articles and their chosen times available for retry.

## 1.0.5

- Use Eastern time for manual scheduling, backdating, edits, retries and calendar boundaries. Preserve existing UTC delivery timestamps and campaign timing. Reject ambiguous and nonexistent local times.
- Add multi-select editing, scheduling and publishing across connected outlets in Pending and Drafts. Process each existing post independently with version checks and per-item feedback.
- Connector remains at 0.8.72. Refresh open forms after updating.

## 1.0.4

- Connector 0.8.72 rechecks the scheduled UTC time after media processing and guards the final WordPress write, including draft retries. If WordPress converts a scheduled write to immediate publication or changes the scheduled instant, the connector holds it as a draft.
- Dashboard flags premature publication and changed schedule times. Regular and campaign delivery no longer accept an early publication as a confirmed schedule.

## 1.0.3

- Keep the featured image credit and its links out of the title when the caption option is enabled, including soft line breaks and invisible spacing in Word and Google Docs imports.

## 1.0.2

- Preserve pasted hyperlinks in reusable add-ins and article closings. Add visual formatting, link editing and an HTML view.
- Separate Sites & updates, Saved add-ins, Spreadsheet and Backup & restore. Only the sites section runs version checks.
- Add outlet search, compact site rows, collapsible connection fields and a smaller dashboard header. Connector stays at 0.8.71.

## 1.0.1

- Defer dashboard and connector publishing modules on public pages and unrelated AJAX calls. Keep REST discovery lightweight, with support for standard and alternate WP-Cron.
- Connector 0.8.71 reads only the requested SEO directive, uses known avatar IDs and avoids repeated missing guest lookups within a request.
- Add a disposable WordPress performance and integration check in tests/public-load.php.

## 1.0.0

- Add Overview, publishing activity, outlet checks and live page verification.
- Add same-tab draft recovery, presets, reusable routing, duplicate warnings and responsive layouts.
- Reduce document and image reads, index delivery summaries in batches and clean up temporary files.
- Add settings export and merge restore without credentials.
- Fix regular paced deliveries being classified as campaigns. Recover missed spreadsheet entries without republishing. Review waiting notifications before recovery.
- Connector remains at 0.8.70. See [operations](docs/operations.md) for migration and testing.

## 0.8.71

- Optionally email one recipient per regular submission set after Google Sheets confirms all logged placements. Include an editable subject, message and spreadsheet link. Cancel pending notifications or retry rejected mail from Submit Article(s).
- Existing Google Sheets users must replace their private setup script and run install again to enable email.

## 0.8.70

- Log regular submissions by default with per-article opt-out, CSV export and optional five-minute Google Sheets sync. Include Google Doc source links or manual, one row per confirmed live placement. Exclude campaigns.
- Connector now returns the destination title and author with delivery and status responses.

## 0.8.69

- Include confirmed scheduled placements and Eastern scheduling times in PDF reports. Save completed campaigns with editable titles, completion dates, article counts and private PDF downloads.

## 0.8.68

- Save shared disclaimers and calls to action in Settings. Add, combine, edit and preview optional closings per pasted article or batch document.

## 0.8.67

- Download a Campaigns PDF with published article, placement and outlet totals, linked titles and publication dates. Mark incomplete results as interim.

## 0.8.66

- Send regular pasted and reviewed articles one outlet at a time with confirmation, paced retry and automatic status correction for unexpected drafts.
- Share progress between the browser and WP-Cron. Pause on unresolved failures and reopen the run from Submit Article(s) or Recent Publications.

## 0.8.65

- Keep campaign author and category replacement checkboxes compact and align wrapped instructions beside each checkbox.

## 0.8.64

- Check registered plugins when the Grit Daily Plugins page opens. Update individual tools or all eligible tools in place with per-card progress and verified versions.
- Run updates sequentially, continue after individual failures and update the Publishing Dashboard last.

## 0.8.63

- Check Dashboard releases on opening Settings and disable Update dashboard until a newer compatible release is available.
- Install and verify the Dashboard in place, preserving unsaved Settings fields.

## 0.8.62

- Apply one category or author correction to repeated mismatches on the same campaign account. Preview the affected count and recheck the matching rows on save.
- Preserve other outlets, manual choices and imported articles. Guided review skips rows resolved by the correction.

## 0.8.61

- Work through editable campaign issues in one dialog with Save and next, Skip for now, and a final pass through skipped rows.
- Update affected rows and counts without reloading the spreadsheet or submitting articles.

## 0.8.60

- Release campaign deliveries one outlet at a time with confirmation, one safe automatic retry and a pause for unresolved problems.
- Preserve original delivery keys, exclude submitted posts from bulk retry, and retry draft status on the existing post with the intended date.
- Resume waiting outlets after interruption and retain unresolved deliveries in Failed beyond the latest 50 entries.

## 0.8.59

- Resolve editable campaign issues in a modal with searchable outlets, bylines and categories.
- Refresh categories alongside authors and load directories beyond 1,000 authors with the updated Connector.

## 0.8.58

- Correct campaign rows, including per-outlet authors, categories and Eastern dates, before submission.
- Show status and recovery actions per delivery. Retry eligible failures together and export a CSV with article titles and live links.
- Keep import failures visible and revalidate duplicate document links after edits. No database migration required.

## 0.8.57

- Resolve campaign bylines per outlet using nicknames, full names and display names. Update the Dashboard and Connector for automatic author lookup.
- Ignore unknown columns, show per-row validation results and counts, filter issues, and list labels and connected outlets in the campaign guide.

## 0.8.56

- Add Campaigns for XLSX and CSV imports of up to 500 Google Docs with outlet, category, metadata and publication date mapping. Review small groups or explicitly queue selected matches.
- Support backdated publication through Connector 0.8.56, including the automatic retry when WordPress saves an initial draft. No schema migration is required.

## 0.8.55

- Preview the featured image and its dimensions in imported articles, pasted submissions, remote edits and failed deliveries. Selecting a replacement updates the preview immediately.

## 0.8.54

- Restore full-width search results below Post author in submissions and edits.

## 0.8.53

- Open submission bodies in Visual mode by default. Switch between Visual and HTML in each batch review, loading the editor only when needed. Preview pasted HTML without overwriting source edits.

## 0.8.52

- Find accounts by exact email across connected outlets and update selected bios and headshots. Each outlet rechecks both email and account ID. Requires both plugins at 0.8.52.

## 0.8.51

- Search accounts across all roles in Authors → Edit profile. Limit updates to bio and headshot, keeping account credentials and publishing choices unchanged. Update both plugins.

## 0.8.50

- Keep destination checkboxes aligned when outlet names wrap.
- Search and edit individual Author profiles on connected sites with Connector 0.8.50.

## 0.8.49

- Resize article images before applying delivery limits. Accept source documents up to 40 MB and source images up to 20 MB, subject to hosting limits.

## 0.8.48

- Resize new article images proportionally to a maximum of 1,500 pixels on the longest side at the destination.

## 0.8.47

- Support 25 images and 15 MB per document across import, preview and delivery, with up to 5 MB per image.

## 0.8.46

- Edit featured and embedded image captions below each image in preview and retain imported credit links.

## 0.8.45

- Import image credit lines as captions and preserve links in uploaded image captions.
- Add an optional first-paragraph caption setting to Word and Google Docs imports.

## 0.8.44

- Default Drafts and Pending to all outlets, hide successful empty results, and report outlet coverage.
- Simplify Drafts to Edit and Trash actions.

## 0.8.43

- Add a Drafts tab that reads drafts directly from connected outlets.
- Add shared status and recoverable Trash controls for existing posts across editorial views.

## 0.8.42

- Load live WordPress schedules from connected outlets, including posts scheduled outside the dashboard, with month and outlet filters.
- Select author destinations with checkboxes and use each outlet’s first saved account.

## 0.8.41

- Add a monthly UTC calendar for scheduled dashboard deliveries.
- Animate in-progress work and add labeled status lights for plugin and connector updates.

## 0.8.40

- Retry the requested publish or schedule status on the same post when an outlet initially saves a new article as a draft.
- Use editorial status labels when an outlet still returns a different status.

## 0.8.39

- Apply edits made in the article body and send article revisions immediately after saving. Preserve intentional opening headings during edits.

## 0.8.38

- Manage updates for active, registered tools on the Grit Daily Plugins overview. Outlet connector updates are available in Publishing Dashboard Settings.

## 0.8.37

- Show outlet connector versions and update controls on the Grit Daily Plugins overview.

## 0.8.36

- Default Pending to Grit Daily and add an All outlets view with independent outlet results.

## 0.8.35

- Redesign the Grit Daily Plugins overview as a directory of active tools.
- Add a shared registration filter for sidebar entries and directory metadata.

## 0.8.34

- Reuse recent connector capability checks and repeated author searches.
- Align Pending, Recent Publications, and submission progress rows and controls.

## 0.8.33

- Show article readiness, selected outlet counts, and a sticky submit bar during batch review.
- Record preparation, destination request, and response confirmation times for delivery attempts.

## 0.8.32

- Change the author on an existing destination post from Edit and resend.
- Browse pending posts by connected site and open them in Edit and resend.

## 0.8.31

- Format imported Word and Google Docs headings in title case and remove empty spacer paragraphs.

## 0.8.30

- Keep remote connector updates sequential.

## 0.8.29

- Update outdated connectors on up to three sites at once.

## 0.8.28

- Load outlet settings as imported articles are opened and keep edits when switching.
- Send to up to three sites in parallel from the submission dialog, with one delivery at a time per site.
- Show the failed delivery step alongside the existing retry and review actions.

## 0.8.27

- Use a connector-specific lock for remote upgrades so WordPress’s automatic updater lock does not block an otherwise available manual-style update.
- Show the destination Plugins link when a remote upgrade reports a lock.

## 0.8.26

- Create an author with the same bio and headshot across selected destinations and show a result for each site.

## 0.8.25

- Update only outdated destination connectors and add a dashboard update control in Settings.
- Report separate update, delivery, post, author, and image lock errors.

## 0.8.24

- Add compact article navigation and a submission progress dialog with destination links and delivery actions.
- Create WordPress authors on connected sites with bios and optional headshots.
- Refine the dashboard layout and controls across the publishing workflow.

## 0.8.23

- Detect embedded images in imported documents and allow individual caption overrides.

## 0.8.22

- Raise document batch uploads and Google Docs imports to 5 MB per document.

## 0.8.21

- Add per-destination search indexing and canonical URL controls for submissions and edits.

## 0.8.20

- Add a modal preview for imported and pasted articles before submission.

## 0.8.19

- Show Apple News links in Recent submissions and check for delayed Apple News links while the submission page is open.

## 0.8.18

- Show outdated connectors first and link to WordPress Plugins when a manual update is needed.

## 0.8.17

- Show installed connector versions and update availability for each destination.
- Update all connected sites from Settings with a separate result for each site.

## 0.8.16

- Use native WordPress captions for inline image credits and imported Word captions.
- Show published URLs and Publish now for destination drafts on Submit Article(s).
- Add a Settings action to update destination connectors from the project's GitHub release.

## 0.8.15

- Preserve tables and nested lists from Word and Google Docs imports, including standard cell merges, header rows, and numbering.

## 0.8.14

- Made document uploads the default Submit Article(s) workflow and kept pasted articles available from that screen.
- Start deliveries on submission, default to Published, and require an embedded or uploaded image.
- Added article-wide SEO and tags, searchable outlet pickers, and frequently used authors.

## 0.8.13

- Distinguish unverified post writes from image uploads and allow retry after confirmed pre-upload rejections.

## 0.8.12

- Added a Failed view with edit, resend, and remove actions for failed single and batch deliveries.
- Recover previously created posts from connector delivery records before allowing edited resends.

## 0.8.11

- Added draft selection and bulk publishing with individual results for each destination post.

## 0.8.10

- Added Publish now for destination drafts and separate Published, Drafts, and Other deliveries views.

## 0.8.9

- Added status changes for existing destination posts from Edit by Link and Recent Publications.
- Show when a destination reports a different status and validate scheduled dates when sending.
- Limit Recent Publications to 50 deliveries, with 10 per page.
- Remove empty headings and Word bookmarks from batch imports while preserving external links.

## 0.8.8

- Import multiple Google Docs share links into Batch Upload for editorial review.

## 0.8.7

- Added search, reversible hiding, and new-tab links to Recent Publications.
- Read Apple News share links from destinations running Publish to Apple News.

## 0.8.6

- Added Send all to start every queued delivery from Recent Publications while honoring its selected status.
- Used the first text line as the default title for Word and text imports and removed that line from the body.

## 0.8.5

- Added one optional default image caption per article while honoring standard captions in Word documents.
- Named Word-imported attachments after the article title and their position in the document.

## 0.8.4

- Added searchable author names in Batch Upload, including live results from the selected outlet.
- Fixed author discovery across editorial roles and made author pagination deterministic.

## 0.8.3

- Show queued and unpublished deliveries alongside live links in Recent Publications.
- Added Refresh to check destination statuses and Send now to start individual queued deliveries from the tab.

## 0.8.2

- Preserved external links, Word hyperlink fields, and document bookmark links when importing Word articles.

## 0.8.1

- Added Send now for individual queued deliveries and revisions.
- Removed a duplicate leading title from outgoing article bodies without changing the post title.

## 0.8.0

- Added the outlet checklist to Batch Upload so one document can queue independently configured deliveries to multiple outlets.

## 0.7.2

- Start with a compact outlet checklist and reveal publishing settings for the selected sites.

## 0.7.1

- Use the uploaded Word document as the source even when the article editor contains text.
- Preserve pictures in Word content controls and compatibility markup. Flag unrecognized pictures before submission.
- Keep previously staged document image references compatible with the prior import order.

## 0.7.0

- Added Word document import to single-article submissions and embedded image handling to both document upload workflows.
- Promoted the first embedded image to featured, kept later images inline, and uploaded the images to each destination Media Library.

## 0.6.0

- Added inline image insertion from local files in the article and revision editors.
- Uploaded inline files directly to the selected destination Media Libraries and stored only attachment references on the dashboard.

## 0.5.0

- Added Edit by URL for existing posts on connected sites, including posts created outside the dashboard.
- Restricted dashboard and connector access to WordPress administrator-level accounts.

## 0.4.0

- Added manual per-destination retry with operation reconciliation and readable failure messages.
- Added corrections to existing posts with destination change detection.
- Adopted the Grit Daily blue-and-white palette and shared WordPress admin menu.

## 0.3.1

- Fixed overflowing inputs and dropdowns in expanded dashboard forms.

## 0.3.0

- Added batch review and delivery for up to ten Word or text files, with independent destination, slug, author, categories, status, and featured image.
- Added optional Yoast SEO and Rank Math meta descriptions for batch articles.

## 0.2.3

- Added a Recent Publications tab with a separate permalink for each destination and background checks for delivered drafts and scheduled posts.

## 0.2.2

- Added author and description metadata to both plugins in WordPress.
- Added release checks and native WordPress update links for both plugins in Installed Plugins.

## 0.2.1

- Restyled the dashboard with a newspaper-inspired masthead, responsive article and destination layout, attachment cards, and clearer delivery status.
- Reorganized Settings around connected sites, account setup, and release updates.

## 0.2.0

- Grouped destinations by site and sorted them by label. Sites can store multiple distinct WordPress accounts.
- Added destination category and author lookup, per-site manual shortcuts, and category and author pickers.
- Added comma-separated tag names and clarified how to submit an article and track queued deliveries.

## 0.1.0

- Added a single dashboard sidebar entry with Settings and Submit Article tabs.
- Added authenticated connector setup, classic article submission, independent background delivery, destination status reporting, and featured image upload.
- Added versioned GitHub release packages and an opt-in dashboard updater.

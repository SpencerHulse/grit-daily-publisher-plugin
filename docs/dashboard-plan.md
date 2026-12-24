# Publishing Dashboard design plan

Design reference for version 1.0.34. The sketches are conceptual. Navigation for the existing WordPress admin plugin. The first screen answers “What am I submitting?” A returning editor with imported drafts sees the active review immediately. The WordPress sidebar stays under Grit Daily Plugins → Publishing Dashboard.

## Five destinations

| Main navigation | First screen | Related tasks and existing routes |
| --- | --- | --- |
| **Submit Articles** | Import when empty, review when drafts exist | Upload files or use Google Docs (`submit`, legacy `batch`), paste or write (`paste`), resume current submissions. Offer a spreadsheet shortcut to Campaigns. |
| Articles | Recent Publications (`publications`) | Drafts, Pending, Calendar, Search library (`library`). Keep Edit by URL (`open`) as a visible action beside search. Keep `edit` and `manage-post` contextual. |
| Campaigns | Spreadsheet import or current campaign (`campaigns`) | Check rows, resolve issues, release, retry, reports and completed campaigns. Keep campaign failures scoped to their campaign. |
| Maintenance | Publishing health (`overview`) | Link health (`seo`), Content freshness (`freshness`), indexing progress and sync controls. Link from library search to its existing progress panel. |
| Settings | Sites & updates (`settings`) | Authors (`authors`), saved add-ins, spreadsheet and email, backup and restore. Show Manage authors beside the byline picker and Manage add-ins beside the closing selector when safe to leave. |

Keep the first item visible at every width. On phones put the remaining destinations behind a labeled Menu button showing the current section. Show one row of local navigation only when the section has multiple pages. Preserve existing URLs, query parameters, permissions, browser Back and bookmarked filtered reports. Use one shared mapping for section highlighting and return links.

## Submission layouts

**Empty state** — default to the existing document importer. Give each method one surface and one primary action. Selecting a method must preserve entered links or text. Warn before discarding unsaved work.

```
[Submit Articles]   Articles   Campaigns   Maintenance   Settings
Submit articles                                Resume submission (if active)

[Upload files]   Google Docs   Paste or write
┌─────────────────────────────────────────────────────────────────────┐
│ Choose documents       DOCX or TXT · up to 10       Limits & help   │
│ □ Use the first paragraph below each image as its caption           │
│                                                 [Import for review] │
└─────────────────────────────────────────────────────────────────────┘
Working from a spreadsheet? Open Campaigns
```

**Review** — retain a single workspace for one or ten articles. Collapse the importer to Add articles. Keep article selection, destination selection and final submission distinct.

```
Review articles     2 of 3 selected                     + Add articles
┌──────────────────┬─────────────────────────────┬────────────────────┐
│ ✓ Coastal towns  │ Title                       │ Outlets (2)        │
│   Ready          │ Featured image + credit     │ Search outlets     │
│ ✓ Solar policy   │ Editor | HTML     Add media │ ✓ Grit Daily       │
│   Needs image    │                             │ ✓ Tech outlet      │
│ □ City guide     │ Article body                │ Author · Category  │
│   Excluded       │                             │ Publish · Now (ET) │
│                  │ Tags · Meta description     │ Outlet overrides   │
│                  │ Add-in · Link suggestions   │ Advanced SEO       │
└──────────────────┴─────────────────────────────┴────────────────────┘
2 articles · 3 deliveries · 1 needs an image    Preview   [Fix image]
```

- Single article hides the left list. On narrow screens replace it with a titled article switcher and Next. Stack outlet settings below the body. Never cover editor controls with the action bar.
- Keep the image, credit, title, body, tags and meta description easy to reach. Open optional link suggestions on demand. Show advanced SEO and overrides as summaries when set, including noindex and canonical. Reuse these controls in Edit by URL, Edit and resend, and bulk review.
- Show selected outlets only in configuration. Distinguish inherited article defaults from per-outlet values and provide Reset to article default. Show the connected account, category and byline clearly.
- Show Eastern date and time for each scheduled or backdated delivery. The action bar counts articles and outlet deliveries separately. A blocking issue links directly to its field. Once ready use Publish now, Schedule or Submit selected for mixed actions, with a visible status breakdown. Never silently convert a scheduled delivery to immediate publication.
- Keep Preview beside the primary action. Show the selected outlet's final title, images, credits, add-in and links. Return focus to Preview on close.
- During delivery keep the current submission dialog with copyable live and Apple News links, scheduled times, retry and draft recovery. Closing it leaves a Resume submission action. Keep older history under Articles. Preserve the existing paced delivery and duplicate protections.

## Integration and performance rules

Use existing Grit Daily colors, typography and spacing. Reserve solid blue for the main action and pair each status light with text. Use native keyboard controls, visible focus, inline errors, labeled dialogs and a polite progress announcement. Preserve typed edits and focus when switching articles or returning from an outlet picker.

Keep operational warnings contextual. A failed send appears beside that delivery. A stale index appears inside search or suggestions. Routine version checks, site health, link counts and sync progress stay off the submission page. Do not prefetch 19 outlet directories or count every tab on navigation. Reuse the local index for suggestions. Load settings for the active article and fetch remote lists only in the requested view.

## Rollout and acceptance

1. Change navigation and route labels first. Verify every legacy deep link, active state, back action and admin permission. Test that direct entry and the WordPress sidebar still open Submit Articles.
2. Introduce source selection and the review layout. Exercise one pasted article, one Google Doc with linked credits, and ten mixed documents across 19 available outlets. Verify switching preserves HTML, images, overrides, captions and selected outlets. Include keyboard-only use and 360, 768 and 1440 pixel layouts.
3. Unify editing and recovery controls. Test mixed draft, immediate and scheduled destinations, failed retry, reopening progress, a campaign already in progress and returning from filtered link repairs. Confirm no successful post is resent.
4. Compare before and after on the same staging fixtures. Record page weight, server queries, outlet calls and time to first usable input. Require zero automatic outlet requests on empty entry, one compact metadata read for ten modern drafts and no regression in public initialization or publishing priority. Ship layout changes only after these checks.

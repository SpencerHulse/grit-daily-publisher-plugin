# Grit Daily admin design

The Publishing Dashboard uses this light theme, adapted from the Grit Daily Media Database reference. The colors are implementation values and can be copied directly into web or app themes.

| Token | Value | Use |
| --- | --- | --- |
| Primary | `#1B35F5` | Primary buttons, links, active tabs, and focus outlines |
| Primary hover | `#1329CA` | Hover and pressed states |
| Ink | `#18263A` | Headlines, body text, and form labels |
| Muted ink | `#465976` | Help text, dates, URLs, and secondary information |
| Canvas | `#F6F8FB` | Page workspace |
| Surface | `#FFFFFF` | Cards and inputs |
| Tint | `#EEF2F8` | Expandable headers, table headers, and filters |
| Border | `#C6D1E3` | Card dividers and input borders |
| Dot texture | `#C8D4F6` | Optional decorative texture on mastheads |

Use system UI typography with a stack of `system-ui, -apple-system, "Segoe UI", sans-serif`. Headlines use a bold weight and tight tracking. Limited uppercase blue labels can identify the product. Use 10 px card corners, 6 px control corners, and 12, 16, and 24 px spacing for groups. Pair a white card with a cool gray border, use a cobalt underline for the active tab, and reserve filled blue buttons for the primary action. The masthead uses a blue left rule and a light dot grid that fades into white.

Show delivery state as text with a color accent. The dashboard uses `#234A35` on `#E2EDDF` for delivered, `#594321` on `#F6E4B9` for queued, and `#762439` on `#F4DBE1` for issues. Preserve a visible keyboard focus outline and stack panels on narrow screens.

## Shared WordPress sidebar

The Publisher registers **Grit Daily Plugins** at admin menu priority **5**, with the parent slug `grit-daily-plugins`. The Publisher itself keeps its existing page slug, `grit-daily-publishing-dashboard`. This is a WordPress admin menu group. Each plugin still has its own installable package.

A related plugin can add its page under the same parent at the normal admin menu priority. Use the related plugin's own capability, page slug, title, and callback. For example:

```php
add_action('admin_menu', static function () {
    add_submenu_page(
        'grit-daily-plugins',
        'Grit Daily Media Database',
        'Media Database',
        'manage_options',
        'grit-daily-media-database',
        'grit_daily_media_database_screen'
    );
}, 10);
```

Repeat for a podcast plugin with its own unique page slug. If those plugins must also work with the Publisher inactive, have a common bootstrap register the parent at priority 5 or keep their own top-level menu as a fallback when the parent is unavailable. WordPress can group these entries on installations where the related plugins are active together. Dashboard styles are scoped to the Publisher page, so the related plugins can adopt these tokens independently.

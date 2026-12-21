# Grit Daily admin design

The admin uses a navy masthead, a cool gray canvas, and white cards. Cobalt marks the primary action and selected navigation. The plugin overview gives each tool one clickable card with a title, a short description, and its installed version where available.

| Token | Value | Use |
| --- | --- | --- |
| Navy | `#14243C` | Masthead |
| Cobalt | `#233CCE` | Primary buttons, links, and focus outlines |
| Ink | `#18263A` | Headlines and body text |
| Muted ink | `#465976` | Labels, descriptions, and versions |
| Canvas | `#F4F6FA` | Page workspace |
| Surface | `#FFFFFF` | Cards and inputs |
| Border | `#D9E0EB` | Dividers and card outlines |
| Icon background | `#EDF1FF` | Directory card icons |

Use system UI typography, tight headline spacing, and a visible keyboard focus outline. Directory cards use 12 px corners, a 16 px gap, and a responsive grid that stacks on narrow screens.

## Register a Grit Daily plugin

Add the `grit_daily_plugin_cards` filter from the related plugin’s main PHP file. The dashboard uses the page slug as the key, checks that the declared plugin is active, and uses the plugin header for the installed version and default description. The capability applies to both the sidebar item and the directory card.

```php
add_filter('grit_daily_plugin_cards', static function (array $cards): array {
    $cards['grit-daily-media-database'] = [
        'file' => plugin_basename(__FILE__),
        'title' => 'Media Database',
        'description' => 'Browse outlets, contacts, and media opportunities.',
        'icon' => 'dashicons-database',
        'capability' => 'manage_options',
        'callback' => 'grit_daily_media_database_screen',
    ];
    return $cards;
});
```

Use a unique slug and the capability required by the destination screen. The dashboard registers the shared parent `grit-daily-plugins` at `admin_menu` priority 5 and registers contributed submenus at priority 30. Plugins that already call `add_submenu_page('grit-daily-plugins', ...)` appear as cards automatically. They can also supply the filter metadata to add descriptions, icons, and version numbers. Keep the same slug and the dashboard will reuse the existing menu item.

For standalone installations, add your own top-level menu at priority 10 only when `$admin_page_hooks['grit-daily-plugins']` is absent. Each integration remains in its own plugin package.

## Screenshots

The local WordPress examples show the dashboard alongside sample Media Database and Podcasts registrations. [Desktop](screenshots/desktop.png) · [Mobile](screenshots/mobile.png)

## Plugin updates

Register the main plugin file using the card's `file` field. The overview reads the installed version from that file and checks WordPress's standard update metadata for the same plugin basename. For private or GitHub-hosted tools, use the plugin's own authorized WordPress updater, such as an `Update URI` provider or an updater that supplies offers through the `update_plugins` site transient. Each updater supplies its own release information and downloadable package. The overview delegates installation to WordPress and uses the same privileges and compatibility checks. Legacy submenu entries need the `file` registration to show version and update status.

The overview checks on opening and supports **Check for updates**, **Update now** and **Update all** without leaving the page. Register cards during plugin loading so they are available to WordPress AJAX requests. Only active, registered plugins with compatible downloadable updates are eligible. The updater processes one package at a time, with the Publishing Dashboard last. A failed update stays flagged while the remaining updates continue. Check again before retrying. Inline installation requires direct filesystem access and a package containing the installed plugin directory and main file with the offered version.

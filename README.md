# Connect 0.7.2

Connect manages partner agencies and mobile food distributions in WordPress. Each partner has its own address. Open Distributions → Distribution locations to manage reusable stops. Existing distribution links remain valid.

## Schedule next month

In Distributions → Monthly date editor, enter dates only for events you want to repeat. Publish new dates once per page. Originals remain scheduled. To correct an existing date, use Edit details. Cancel moves a distribution to Trash. An hourly WordPress task trashes published distributions two days after their end, using the site timezone. Keep WordPress Trash enabled for recoverable cleanup. The public finder hides events when they end.

## Publishing and imports

From Import, download a header-only CSV for partner agencies, distribution locations, or dated distributions. Preview a maximum of 100 records per file, then import as drafts. Traditional name/address/agency CSV files still work. A distribution row uses a saved site with the same name and address when one exists. WordPress site time applies. Use America/New_York on the Treasure Coast.

Go to Review drafts, select the rows to publish, and choose Publish selected. Each batch covers one page. The linked-site checkbox also publishes the linked draft locations. Connect validates records before publishing sites and then distributions. Review draft sites before making their addresses public.

In Settings add a distribution type and a short description, then save settings. Saved types appear on the distribution editor and the public finder. The location picker searches distribution sites by name and street address. Editing a selection clears its saved ID until a matching site is chosen.

## Finder layouts

Go to Connect → Settings → Finder layouts and shortcodes. Copy any of the following into a WordPress Shortcode block or the Elementor Shortcode widget.

| View | Map with filters | Searchable list | Cards and map |
|---|---|---|---|
| Partner agencies | `[connect_agencies_map]` | `[connect_agencies_list]` | `[connect_agencies_split]` |
| Distributions | `[connect_distributions_map]` | `[connect_distributions_list]` | `[connect_distributions_split]` |
| Unified | `[connect_unified_map]` | `[connect_unified_list]` | `[connect_unified_split]` |

The nine layout-specific codes keep their layouts. Set independent defaults for `[connect_agencies]`, `[connect_distributions]` and `[connect]`. Unified embeds include both tabs. Maps require a public Mapbox token and WebGL. Otherwise visitors get the list with directions. Small screens offer map and list views in place of side-by-side panes.

Filter by ZIP, organization, city, day, service or distribution type. Multiple selections within a filter match any of those choices. Published times remain visible on the details cards.

## Maps

Set a website-restricted public Mapbox token in Settings to enable the interactive finder. Without one, list search and directions still work. Mapbox supplies the map and address lookup. Its Streets map includes OpenStreetMap data. Published addresses are sent to Mapbox to locate markers. Near me requests browser permission and uses location on the page. An address link or Get directions opens Google Maps through a directions URL. No Google API credential is required.

Staff can enter addresses manually or select a saved address. The address editor matches saved records locally. No address is sent to a geocoder while typing. The public Mapbox finder looks up published addresses when loading pins. No manual coordinates are needed. Map loads and temporary geocoding have separate usage allowances.

## GitHub testing updates

The 0.3.0 and later testing installers use the public `trystratigem/Connect` repository's dedicated `testing` branch. Install the packaged ZIP once under `wp-content/plugins/connect/`. After activation, visit Connect → Updates to check the available build and click **Check for updates now** to refresh the WordPress plugin update screen. Apply updates through Plugins or Dashboard → Updates. WordPress's native automatic-update setting is optional; leave it disabled for manual review if preferred. No token or webhook is needed.

The updater compares numeric version headers, checks PHP and WordPress compatibility, resolves the branch to an immutable Git commit before downloading, and keeps the plugin in its existing directory. A testing update is published by committing a new higher version (both the header and VERSION constant) to the testing branch. Edits with the same version are not offered as updates. The site must be able to reach GitHub, raw.githubusercontent.com and codeload.github.com over HTTPS. Normal update polling is not instant; use Check for updates now for immediate refresh.

Protect the testing branch and restrict write access, since its versioned code is trusted by WordPress. Test update installation, folder preservation, database settings, and rollback on staging before considering production distribution.

# Connect 0.8.4

Connect publishes a **Find Food** page with `[connect_unified_top]` on activation or the first administrator visit after updating. It reuses existing pages containing that shortcode and respects later edits or deletion.

Connect manages partner agencies and mobile food distributions in WordPress. Each partner has its own address. Open Distributions → Distribution locations to manage reusable stops. Existing distribution links remain valid.

## Schedule next month

In Distributions → Monthly date editor, enter dates only for events you want to repeat. Publish new dates once per page. Originals remain scheduled. To correct an existing date, use Edit details. Cancel moves a distribution to Trash. An hourly WordPress task trashes published distributions two days after their end, using the site timezone. Keep WordPress Trash enabled for recoverable cleanup. The public finder hides events when they end.

## Publishing and imports

From Import, download a header-only CSV for partner agencies, distribution locations, or dated distributions. Preview a maximum of 100 records per file, then import as drafts. Traditional name/address/agency CSV files still work. A distribution row uses a saved site with the same name and address when one exists. WordPress site time applies. Use America/New_York on the Treasure Coast.

Go to Review drafts, select the rows to publish, and choose Publish selected. Each batch covers one page. The linked-site checkbox also publishes the linked draft locations. Connect validates records before publishing sites and then distributions. Review draft sites before making their addresses public.

In Settings add a distribution type and a short description, then save settings. Saved types appear on the distribution editor and the public finder. The location picker searches distribution sites by name and street address. Editing a selection clears its saved ID until a matching site is chosen.

## Distribution cards

A matching event title and site name appear only once. Distinct site names remain visible. Type descriptions appear on hover, keyboard focus or tap of the information button. The general Mobile distribution type has its label and description tucked into that button. This display rule never changes the scheduled record or the type used for search filters.

## Settings

Choose Finder layouts, Distribution types, Agency options or Mapbox. Tabs share one form. Save all settings applies edits in every tab. The unified finder is expanded first. To copy other layouts, expand the partner agency or mobile distribution section.

## Finder layouts

Choose an independent default layout for each finder in Connect → Settings. Copy a fixed shortcode to use a specific arrangement on a page. All layouts fill the width of their parent container without an outer border. Each map has a list. The unified view includes a partner agency tab and a mobile distribution tab with the same layout.

| View | List only | Filters above map, results below | Filters and list left, map right | Filters on top, list left, map right |
|---|---|---|---|---|
| Partner agencies | `[connect_agencies_list]` | `[connect_agencies_stacked]` | `[connect_agencies_sidebar]` | `[connect_agencies_top]` |
| Mobile distributions | `[connect_distributions_list]` | `[connect_distributions_stacked]` | `[connect_distributions_sidebar]` | `[connect_distributions_top]` |
| Unified | `[connect_unified_list]` | `[connect_unified_stacked]` | `[connect_unified_sidebar]` | `[connect_unified_top]` |

The default codes are `[connect_agencies]`, `[connect_distributions]` and `[connect]`. Older codes and saved defaults using `map` resolve to the stacked layout. Older `split` selections resolve to the sidebar layout. Fixed shortcodes keep their layouts if a default changes. At phone widths the three map layouts stack filters, map and list. A missing Mapbox token falls back to the searchable list.

## Maps

Set a website-restricted public Mapbox token in Settings to enable the interactive finder. Without one, list search and directions still work. Mapbox supplies the map and address lookup. Its Streets map includes OpenStreetMap data. Published addresses are sent to Mapbox to locate markers. Near me requests browser permission and uses location on the page. An address link or Get directions opens Google Maps through a directions URL. No Google API credential is required.

Staff can enter addresses manually or select a saved address. The address editor matches saved records locally. No address is sent to a geocoder while typing. The public Mapbox finder looks up published addresses when loading pins. No manual coordinates are needed. Map loads and temporary geocoding have separate usage allowances.

## GitHub testing updates

The 0.3.0 and later testing installers use the public `trystratigem/Connect` repository's dedicated `testing` branch. Install the packaged ZIP once under `wp-content/plugins/connect/`. After activation, visit Connect → Updates to check the available build and click **Check for updates now** to refresh the WordPress plugin update screen. Apply updates through Plugins or Dashboard → Updates. WordPress's native automatic-update setting is optional; leave it disabled for manual review if preferred. No token or webhook is needed.

The updater compares numeric version headers, checks PHP and WordPress compatibility, resolves the branch to an immutable Git commit before downloading, and keeps the plugin in its existing directory. A testing update is published by committing a new higher version (both the header and VERSION constant) to the testing branch. Edits with the same version are not offered as updates. The site must be able to reach GitHub, raw.githubusercontent.com and codeload.github.com over HTTPS. Normal update polling is not instant; use Check for updates now for immediate refresh.

Protect the testing branch and restrict write access, since its versioned code is trusted by WordPress. Test update installation, folder preservation, database settings, and rollback on staging before considering production distribution.

### Weekly market

Use Connect → Market Fresh on the Move to add weekly stops or import a stops CSV. Review the preview, then publish to make new stops public. Set the WordPress time zone to the local city before entering times. In the weekly editor, cancel or move one visit, restore its regular time, or cancel an entire regular day. The finder shows upcoming dates through the next three calendar weeks. Use [connect_market] for a dedicated finder. Combined finders include the program as their third tab.

### Custom filters

In Settings → Taxonomies, enter a label and comma-separated terms, then save. Assign terms to agencies, distributions, or market stops in their editors. Distributions inherit the location's terms unless overridden. Visitors can combine filters across taxonomies.

The Market Fresh tab and [connect_market] show the current week by default. Month view opens the selected day’s agenda. Both use the WordPress time zone and display only custom taxonomy filters with configured terms.


### Finder page and color

Connect → Settings → Finder layouts shows the saved finder page, publication status and links. Use its recovery button to restore a trashed page or publish an existing draft. The universal accent setting controls Connect controls and highlights. Marker colors remain independently configurable.

### Market Fresh exceptions and agency schedules

Universal cancellation dates in Market Fresh apply to all stops on the destination date, including future additions. Removing a cancellation date preserves individual stop exceptions. Weeks run Monday through Sunday, from this week through four weeks ahead. Month view stays on the current month. Set the site time zone under WordPress Settings → General for live stop status.

In the partner agency editor, select the days that share a time range. Add more ranges for different hours and split shifts. Keep irregular hours and exceptions in the notes field.


### Display addresses and icons

Enter a complete street address for maps, ZIP searches and directions. Select “Use a different address description on the finder” to replace the visible address with a landmark or intersection. An individual distribution can override its saved location’s wording. Clearing the override restores the location default. The street address is sent to mapping services and remains in page data.

The optional CSV column display_address works with agency, location, distribution and weekly stop imports. Append it after the existing columns in weekly CSVs. Leave it blank for the usual address format.

In Settings, select an icon beside each agency service or distribution type. Choose a built-in shape, keep the dot, or upload a simple SVG up to 32 KB. Filters, result cards and map markers use the same symbols. The one-color setting changes their color independently of the shapes.

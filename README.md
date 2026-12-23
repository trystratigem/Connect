# Connect

A WordPress plugin for food banks to maintain partner agencies and mobile food distribution schedules in one shared location directory.

## Development version (0.3.1)

- WordPress administration menu with Locations, Distributions, CSV import, Google Maps settings and GitHub update status.
- Admin list columns show partner agency visibility, map link status, distribution dates, and public status.
- Import up to 100 locations per batch from CSV, preview and skip exact normalized duplicates, and create drafts for staff review without overwriting existing locations.
- Address-first automatic geocoding and Google Places search with map preview and explicit pin confirmation. Only the Place ID is retained; staff maintain public titles and address details separately.
- Reusable locations, independent agency visibility and temporary location closures.
- Distribution dates, types, registration URLs, notes, and automatic date-based hiding.
- Separate responsive public list/map interfaces, with a combined two-tab option. The distribution view includes date and type filters, and both views show result counts and a reset action.
- Public lists remain usable without Google Maps. Map display resolves up to 25 unique matching locations initially, with additional locations available by selection.

## Setup on a staging site

1. Download the repository as a ZIP and upload via Plugins → Add New → Upload Plugin. Activate Connect.
2. Open Connect → Settings. Configure billing-enabled Google Maps JavaScript API, Places API (New), and Geocoding API with a website/referrer-restricted browser API key. Add a JavaScript map ID for production.
3. Open Connect → Locations, add a location, enter the public title and complete street address, and leave the address field to look it up. Confirm the pin after reviewing the map. Alternatively search for the organization. Enable partner agency visibility if desired and publish.
4. Schedule a distribution using that saved location, with dates in the WordPress site timezone.
5. Add a shortcode to a page or Elementor Shortcode widget:

| Shortcode | View |
| --- | --- |
| `[connect_agencies]` | Partner agency locator |
| `[connect_distributions]` | Upcoming mobile distributions |
| `[connect]` | Both views, independently displayed in tabs |
| `[connect view="agencies"]` | Partner agency locator |

Google Maps calls are billed by Google; configure quotas, billing alerts, restrictions and an appropriate privacy notice. The plugin does not retain Google-provided coordinates or place details in WordPress. Only Place IDs are persisted for map lookup. Review the Google Maps Platform terms for your use.

## GitHub testing updates

The 0.3.0 and later testing installers use the public `trystratigem/Connect` repository's dedicated `testing` branch. Install the packaged ZIP once under `wp-content/plugins/connect/`. After activation, visit Connect → Updates to check the available build and click **Check for updates now** to refresh the WordPress plugin update screen. Apply updates through Plugins or Dashboard → Updates. WordPress's native automatic-update setting is optional; leave it disabled for manual review if preferred. No token or webhook is needed.

The updater compares numeric version headers, checks PHP and WordPress compatibility, resolves the branch to an immutable Git commit before downloading, and keeps the plugin in its existing directory. A testing update is published by committing a new higher version (both the header and VERSION constant) to the testing branch. Edits with the same version are not offered as updates. The site must be able to reach GitHub, raw.githubusercontent.com and codeload.github.com over HTTPS. Normal update polling is not instant; use Check for updates now for immediate refresh.

Protect the testing branch and restrict write access, since its versioned code is trusted by WordPress. Test update installation, folder preservation, database settings, and rollback on staging before considering production distribution.

## Import locations

From Connect → Import locations, paste CSV data with required `name,address` headers. Optional columns: `agency,phone,hours,services`. Set agency to yes/no. Quote values containing commas or line breaks.

```csv
name,address,agency,phone,hours,services
Example pantry,"123 Example St, Example City, FL 00000",yes,,,
```

Preview the import, review skipped rows, then create drafts. The importer rechecks the CSV and existing records before writing. It skips identical normalized name/address pairs; minor spelling differences may need manual review. It does not update existing records. Open each draft to verify the automatically suggested map pin and publish when ready. No Google API calls occur during import; opening an unmapped draft with an address requests a geocode.

## Staging checks

- Import a test CSV with valid, malformed, and duplicate rows; confirm only valid new drafts are created.
- Enter a complete address, verify the pin, save, reopen, and change the address to ensure the old map link is not silently retained.
- Publish a test agency and schedule a distribution at its shared location. Confirm hidden, draft, and past records do not appear publicly.
- Test both shortcodes and the combined view at desktop and narrow mobile widths; test filtering, clear filters, map failure, and directions links.
- Check API restrictions, billing controls and staging site timezone before launch.

## Development roadmap

- CSV field mapping, update-by-ID and a batch map verification workflow.
- Search by distance/current location and geographic filtering.
- Agency service categories and structured weekly operating hours.
- Calendar grid, recurring schedules, cancellations and validation feedback.
- Location pin correction workflow using staff-supplied coordinates and duplicate-address detection.
- Settings for independently customizing each view; pagination and map marker clustering for larger directories.
- Role-specific access, audit log, migration from existing locator data, translations, and automated WordPress integration tests.

This is a development scaffold, not a production release. Test on a staging site with real WordPress and an authorized Google Maps key before deployment. No client data or API credentials are bundled.

# Connect

A WordPress plugin for food banks to maintain partner agencies and mobile food distribution schedules in one shared location directory.

## Initial development version (0.1.0)

- WordPress administration menu with Locations, Distributions and Google Maps settings.
- Google Places search and map preview for selecting an existing place. Only the Place ID is retained; staff maintain public titles and address details separately.
- Reusable locations, independent agency visibility and temporary location closures.
- Distribution dates, types, registration URLs, notes, and automatic date-based hiding.
- Separate responsive public list/map interfaces, with a combined two-tab option.
- Public lists remain usable without Google Maps. Map display resolves up to 25 unique matching locations initially, with additional locations available by selection.

## Setup on a staging site

1. Download the repository as a ZIP and upload via Plugins → Add New → Upload Plugin. Activate Connect.
2. Open Connect → Settings. Configure billing-enabled Google Maps JavaScript API and Places API (New) with a website/referrer-restricted browser API key. Add a JavaScript map ID for production.
3. Open Connect → Locations, add a location, select the Google Maps result and verify the preview. Enter your own public location name and address as appropriate. Enable partner agency visibility if desired and publish.
4. Schedule a distribution using that saved location, with dates in the WordPress site timezone.
5. Add a shortcode to a page or Elementor Shortcode widget:

| Shortcode | View |
| --- | --- |
| `[connect_agencies]` | Partner agency locator |
| `[connect_distributions]` | Upcoming mobile distributions |
| `[connect]` | Both views, independently displayed in tabs |
| `[connect view="agencies"]` | Partner agency locator |

Google Maps calls are billed by Google; configure quotas, billing alerts, restrictions and an appropriate privacy notice. The plugin does not retain Google-provided coordinates or place details in WordPress. Only Place IDs are persisted for map lookup. Review the Google Maps Platform terms for your use.

## Development roadmap

- Staff-friendly bulk import with mapping, preview, duplicate detection and update-by-ID.
- Search by distance/current location and geographic filtering.
- Agency service categories and structured weekly operating hours.
- Calendar grid, recurring schedules, cancellations and validation feedback.
- Location pin correction workflow using staff-supplied coordinates and duplicate-address detection.
- Settings for independently customizing each view; pagination and map marker clustering for larger directories.
- Role-specific access, audit log, migration from existing locator data, translations, and automated WordPress integration tests.

This is a development scaffold, not a production release. Test on a staging site with real WordPress and an authorized Google Maps key before deployment. No client data or API credentials are bundled.

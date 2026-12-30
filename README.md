# Connect 0.6.0

Connect manages partner agencies and mobile food distributions in WordPress. Each partner has its own address. Open Distributions → Distribution locations to manage reusable stops. Existing distribution links remain valid.

## Schedule next month

In Distributions → Monthly date editor, enter dates only for events you want to repeat. Publish new dates once per page. Originals remain scheduled. To correct an existing date, use Edit details. Cancel moves a distribution to Trash. An hourly WordPress task trashes published distributions two days after their end, using the site timezone. Keep WordPress Trash enabled for recoverable cleanup. The public finder hides events when they end.

## Import

Use Connect → Import and preview before confirming. Each CSV uses the WordPress site timezone. Set it to America/New_York for Florida. Publish draft sites first, then publish the distributions in the Unpublished list. Existing stops are matched by directory, name and address. The same site and start time are skipped on repeat import.

Partner example:

    name,address,agency,phone,hours,services,eligibility
    Community Pantry,"12 Oak St, Queens NY 11368",yes,212-555-0100,Mon 9 AM–noon,Pantry,Open to everyone

Distribution example:

    name,address,agency,date,start,end,type
    Community Center,"12 Oak St, Queens NY 11368",no,2027-01-10,09:00,11:00,Mobile distribution

## Maps

In Settings, enter a URL-restricted public Mapbox token to use Mapbox GL JS and address search on the front end. Published street addresses are sent to Mapbox. Limit the token to your domains. The Google integration is used when the token field is empty.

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


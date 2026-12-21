## Changelog

### 6.2.0 - 2026-12-21
- Add `--target-idsite` to import into an existing destination website, preserving its configuration and remapping conflicting goal and custom-dimension IDs in copied data. When these IDs change, source archives are skipped and reports must be rebuilt from retained raw data. Copying archives into a compatible empty destination requires pausing tracking and archiving and passing `--target-site-is-offline`.
- Add inclusive `--start-date` and `--end-date` limits, with guidance for rebuilding reports from retained raw data.
- Fix matching the actions of the copied raw data to existing actions of the target, which could map an action to another one with the same hash but a different name
- Copy raw data and archives with fewer statements: actions are looked up in batches, rows whose IDs aren't needed are inserted with multi-row inserts, and the last action of the copied visits is set in batches
- Read the archives of the source page by page along the primary key instead of with an offset, so copying a large archive table no longer slows down with every page
- Add `--transaction-mode=single|batch|none`; `batch` commits the copied raw data, archives and plugin log data in batches instead of in one transaction for the whole migration
- Deprecate `--disable-db-transactions`, which now selects `--transaction-mode=none`

### 6.1.1 - 2026-12-01
- Fixed migrating the data of Custom Reports 6.2.0 or later, whose custom metrics can belong to one website
- Added `--skip-plugin-data=all` to skip the data of every plugin and custom alerts

### 6.1.0 - 2026-11-16
- Added migration of premium-plugin data for a website, including plugin configuration, raw data and references in historical reports, with validation of encrypted search-engine settings, roll-up mappings scoped to source database endpoints, and custom-metric name and cross-site reference handling
- Translate premium-report references and custom-metric IDs in custom alerts and triggered history after migrating plugin data
- Prepare destination archive tables before copying data so later failures can roll back the migration
- Handle archive-like table prefixes and preserve destination archive ID sequences

### 6.0.2 - 2026-11-02
- Added migration of custom alerts and triggered-alert history for the selected website, including alerts shared with other websites

### 6.0.1 - 2026-10-26
- Added migration of the per-pageview time on page that Matomo 6 records
- When migrating logs from a source Matomo on 6.0.0-b6 or later, the target must be on 6.0.0-b6 or later too

### 6.0.0 - 2026-08-10
- Compatibility with Matomo 6

### 5.0.8 - 2026-06-29
- Improved visit log migration batching to use idvisit keyset pagination

### 5.0.7 - 2026-06-08
- Added code to ignore migration if no option is provided explicitly

### 5.0.6 - 2025-09-29
- Allow annotations migration to work with both option and annotations tables

### 5.0.5 - 2025-01-20
- Added missing license file

### 5.0.4 - 2024-09-16
- Added code to continue import if duplicate records are found in archive table

### 5.0.3
- Added plugin category for Marketplace

### 5.0.2
- Add optional parameters to support ssl

### 5.0.1
- Second beta release

### 5.0.0
- Compatibility with Matomo 5

### 4.0.3
- Security improvements in query builder

### 4.0.2
- Support export from Matomo for WordPress

### 4.0.1
- Update sequence table if needed

### 4.0.0
- Compatibility with Matomo 4

### 3.0.5
- Fix an issue in copying visits

### 3.0.4
- Fix possible duplicate entry error while migrating archives

### 3.0.3
- Migrate segments & annotations

### 3.0.2

- More logging

### 3.0.1

- Fix possible notice when Custom Dimensions is not installed

### 3.0.0

- Initial version

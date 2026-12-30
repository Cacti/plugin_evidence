# ChangeLog

--- 1.0 ---

* security: Escape the device description in Evidence search results. It was printed as raw HTML, so a user who could edit a device could store markup that ran in the browser of anyone who opened a search link matching that device
* security: Escape the device description, hostname and every evidence value in the HTML change-notification email, and strip control characters from its subject
* security: Escape SNMP and stored evidence values (system information, Entity MIB fields, MAC and IP addresses, vendor-specific descriptions, values and OIDs) on the Evidence tab and the device evidence panel instead of relying on Cacti's SNMP string filtering
* security: Encode vendor names in the Evidence tab treemap with `json_encode()`; names containing an apostrophe, 833 of them in the shipped IANA list, broke the chart's script
* security: Bind the search text as a parameter in every `RLIKE` query instead of building it into the SQL
* security: Limit the record counts, vendor treemap and scan-date list on the Evidence tab to the devices the user may view
* security: Save the show/hide section preferences with a POST that carries Cacti's CSRF token; a GET no longer changes them
* security: Show the live evidence preview on the device edit page only for devices the user may view
* security: Stop each directory `index.php` after its redirect
* security: Add a version-safe CSP nonce (`plugin_evidence_csp_nonce()`) to every inline `<script>` tag so pages stay compatible with Cacti's Content-Security-Policy nonce enforcement, while falling back cleanly on older Cacti releases that lack the `CactiSecureHeaders` class
* issue#65: Restrict evidence detail, template, scan-date and search results to the user's permitted devices, and show "Not found" when a search pattern is not a valid regular expression
* issue#71: Skip live SNMP collection on the device edit page for disabled or down devices, which previously stalled the page for the full SNMP timeout of every query
* issue#98: Stop reporting unchanged devices as changed. Vendor queries that a device does not answer are no longer compared, a row is changed only when two reads agree on it, a device that does not answer SNMP is skipped, and all categories are compared with the same stored scan
* issue#98: Show every row of the latest scan under "Only last changed states" and "full listing", not one row of each type
* issue#98: Run a scheduled scan once when it is due (several times missed while the poller was down give one scan), including four times a day for "Every 6 hours", after the poller was down and across daylight saving changes. Enabling a schedule, or moving its base time to an earlier hour of the same day, starts a scan on the next poll
* issue: Remove the evidence of deleted devices again: Cacti calls the `device_remove` hook with an array of device ids, which the hook bound as a single value, so nothing was deleted and every device deletion logged "A DB Exec Failed!, Error: Array to string conversion"; ids that are not positive integers, including booleans, are ignored rather than turned into another device id
* issue: Show "No older data yet" on the device evidence panel when history storage is on but the device has no stored records yet; the record counts were compared as arrays, so the "Show older records" link always appeared
* issue: Show the live scan under "Also show actual data" for a device with no stored history; it showed "No older data yet" and logged an "Undefined array key" warning
* issue: Fix a fatal `PRIMARY KEY (Array)` error when creating the tables on a fresh install
* issue: Repoint the plugin hooks from `include/` to `includes/` on every upgrade check, so an install whose stored version already matched no longer keeps broken hooks
* issue: Bind the evidence text domain, correct plural headers and rebuild the empty `.mo` files so translations load
* issue: PHPStan level 8 typing pass - fixed a wrong get_allowed_ajax_hosts() argument (broke the AJAX host filter dropdown), a cross-iteration variable-reuse bug in the vendor-specific data-query 'table' method, an undefined $data_descr fallback in the Entity MIB scan, and several unguarded db_fetch_row_prepared()/parse_ini_file() result reads
* issue: Better formatting of the evidence tables on the device edit page
* feature: Add an Export button that opens the search results in a print view, to print or save as PDF
* feature: Localize the plugin, with catalogs for every language Cacti supports, Bosnian, Croatian and Serbian, and 15 African locales (af-ZA, am-ET, ar-EG, ar-MA, fr-MA, fr-SN, ha-NG, ig-NG, mg-MG, rw-RW, so-SO, sw-KE, xh-ZA, yo-NG, zu-ZA) matching Cacti core
* feature: Remove files listed as tombstones in `manifest.json`, and the `tests/` tree, from the plugin directory on upgrade
* dev: Require Cacti 1.2.32 or later (`compat` in `INFO`) and PHP 8.2 or later; CI tests PHP 8.2 through 8.6, and the code uses PHP 8 idioms such as arrow functions, first-class callables and `str_starts_with()`
* dev: Move the plugin's library directory from `include/` to `includes/` and re-register the affected hooks on upgrade (via a `plugin_hooks` file repoint in `plugin_evidence_upgrade_database()`) so existing installations load them from the new path
* dev: Remove the unused `evidence_show_actual_data()` function
* dev: Add Pest unit, security and integration tests, measure coverage with xdebug, and enforce patch coverage of changed lines in CI
* dev: Validate translation catalogs and the POT template in CI
* dev: Pin the CI database image, shared test dependencies and third-party actions by commit, disable persisted checkout credentials, and limit workflow permissions and runtime
* dev: Run the CI poller with the shared runner group, batch permission changes, and fail the log check when the Cacti log is missing or unreadable
* dev: Refresh the README release/source compatibility, installation guidance and source-checked behavior, note that plugin_servcheck replaces the deprecated WebSeer plugin, and move the coding agent instructions to AGENTS.md

--- 0.4 ---

* Customizing data search and display

--- 0.3 ---

* Add generic snmp info

--- 0.2 ---

* Better data display

--- 0.1 ---

* Beginning

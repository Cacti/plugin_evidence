# Changelog

Documentation update (unreleased): Refresh README release/source compatibility,
installation guidance and source-checked behavior.

--- develop ---
* issue: Remove the evidence of deleted devices again: Cacti calls the `device_remove` hook with an array of device ids, which the hook bound as a single value, so nothing was deleted and every device deletion logged "A DB Exec Failed!, Error: Array to string conversion"; ids that are not positive integers, including booleans, are ignored rather than turned into another device id
* issue#71: Skip live SNMP collection on the device edit page for disabled or down devices, which previously stalled the page for the full SNMP timeout of every query
* dev: Batch permission changes in plugin CI and fail the log check when the Cacti log is missing or unreadable. Remove unsupported Composer quality steps from the Cacti 1.2.x fixture.
* dev: Run the CI poller with the shared runner group so RRD files and structured directories pass permission verification
* dev: Move the plugin's library directory from `include/` to `includes/` and re-register the affected hooks on upgrade (via a `plugin_hooks` file repoint in `plugin_evidence_upgrade_database()`) so existing installations load them from the new path
* dev: Measure CI coverage with xdebug instead of pcov so the plugin's own sources are instrumented (pcov auto-scopes to the Composer root and skipped cacti/plugins/, leaving the patch-coverage gate with nothing to measure)
* dev: Enforce patch coverage of changed lines in CI and remove the inert COMPOSER_ROOT_VERSION env from the Pest step
* dev: Pin the CI database image and shared test dependencies, disable persisted checkout credentials, and limit workflow permissions and runtime
* security: Add a version-safe CSP nonce (`plugin_evidence_csp_nonce()`) to every inline `<script>` tag so pages stay compatible with Cacti's Content-Security-Policy nonce enforcement, while falling back cleanly on older Cacti releases that lack the `CactiSecureHeaders` class
* issue: PHPStan level 8 typing pass - fixed a wrong get_allowed_ajax_hosts() argument (broke the AJAX host filter dropdown), a cross-iteration variable-reuse bug in the vendor-specific data-query 'table' method, an undefined $data_descr fallback in the Entity MIB scan, and several unguarded db_fetch_row_prepared()/parse_ini_file() result reads
* issue: better formatting on device page
* issue#65: Restrict evidence detail, template, scan-date and search results to the user's permitted devices, and show "Not found" when a search pattern is not a valid regular expression
* feature: Add an export feature

--- 0.4 ---
* Customizing data search and display

--- 0.3 ---
* Add generic snmp info

--- 0.2 ---
* Better data display

--- 0.1 ---
* Beginning

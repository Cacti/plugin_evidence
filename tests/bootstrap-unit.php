<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Test bootstrap.
 *
 * Evidence's sources expect to be included by Cacti, which has already
 * defined the db_*, request-variable, and logging helpers as plain global
 * functions. Nothing here talks to a database or a network: each Cacti
 * function is declared as a stub that records the call in
 * $GLOBALS['__test_db_calls'] and hands back a safe default.
 *
 * The CI workflow checks out a pinned Cacti release next to this plugin so
 * Pest runs against Cacti's own Composer-managed vendor tree (Pest/PHPUnit)
 * instead of a vendor tree local to this plugin. The version check below
 * makes sure that checkout actually matches what tests/.cacti-version
 * expects before any plugin source is loaded.
 *
 * Guarding every declaration with function_exists() keeps this file usable
 * if a future integration suite loads real Cacti first.
 */

$cacti_root = dirname(__DIR__, 3);
$autoload   = $cacti_root . '/include/vendor/autoload.php';
$version    = $cacti_root . '/include/cacti_version';
$expected   = __DIR__ . '/.cacti-version';

if (!is_readable($autoload)) {
	throw new RuntimeException("Cacti Composer autoloader is not readable: $autoload");
}

if (!is_readable($version)) {
	throw new RuntimeException("Cacti version file is not readable: $version");
}

if (!is_readable($expected)) {
	throw new RuntimeException("Expected Cacti version file is not readable: $expected");
}

$cacti_version     = trim((string) file_get_contents($version));
$expected_version  = trim((string) file_get_contents($expected));

if ($cacti_version === '') {
	throw new RuntimeException("Cacti version file is empty: $version");
}

if ($expected_version === '') {
	throw new RuntimeException("Expected Cacti version file is empty: $expected");
}

// The CI workflow tracks a moving branch (1.2.x or develop) rather than a pinned release, so any actual version is accepted.
if (!in_array($expected_version, array('1.2.x', 'develop'), true) && $cacti_version !== $expected_version) {
	throw new RuntimeException("Expected Cacti $expected_version, found $cacti_version in $version");
}

require_once $autoload;

/*
 * base_path has to point at the Cacti root two levels above this plugin:
 * evidence's source files build include paths from it at runtime.
 */
$GLOBALS['config'] = array(
	'base_path'       => $cacti_root,
	'url_path'        => '/cacti/',
	'cacti_version'   => $cacti_version,
	'cacti_server_os' => 'unix',
);

$GLOBALS['__test_db_calls'] = array();
$GLOBALS['__test_db_fixtures'] = array();

/*
 * Test-controllable inputs for the Cacti stubs below. Each defaults to an
 * empty array, so an unseeded lookup returns the same safe default the stubs
 * always returned. Tests seed these to drive branch coverage of sources that
 * read configuration, request variables, and per-user settings.
 */
$GLOBALS['__test_config_options'] = array();
$GLOBALS['__test_request_vars']   = array();
$GLOBALS['__test_user_settings']  = array();

if (!function_exists('evidence_test_reset_inputs')) {
	function evidence_test_reset_inputs() {
		$GLOBALS['__test_config_options'] = array();
		$GLOBALS['__test_request_vars']   = array();
		$GLOBALS['__test_user_settings']  = array();
	}
}

if (!function_exists('evidence_test_set_config_option')) {
	function evidence_test_set_config_option($name, $value) {
		$GLOBALS['__test_config_options'][$name] = $value;
	}
}

if (!function_exists('evidence_test_set_request_var')) {
	function evidence_test_set_request_var($name, $value) {
		$GLOBALS['__test_request_vars'][$name] = $value;
	}
}

if (!function_exists('evidence_test_set_user_setting')) {
	function evidence_test_set_user_setting($name, $value) {
		$GLOBALS['__test_user_settings'][$name] = $value;
	}
}

if (!function_exists('evidence_test_mock_db')) {
	function evidence_test_mock_db($fn, $match, $result) {
		$GLOBALS['__test_db_fixtures'][] = array('fn' => $fn, 'match' => $match, 'result' => $result);
	}
}

if (!function_exists('evidence_test_reset_db_mocks')) {
	function evidence_test_reset_db_mocks() {
		$GLOBALS['__test_db_fixtures'] = array();
	}
}

if (!function_exists('evidence_test_db_result')) {
	function evidence_test_db_result($fn, $sql, $params, $default) {
		foreach (array_reverse($GLOBALS['__test_db_fixtures']) as $fixture) {
			if ($fixture['fn'] !== $fn) {
				continue;
			}

			$match = $fixture['match'];

			if (is_callable($match)) {
				if (!$match($sql, $params)) {
					continue;
				}
			} elseif (strpos($sql, $match) === false) {
				continue;
			}

			$result = $fixture['result'];

			return is_callable($result) ? $result($sql, $params) : $result;
		}

		return $default;
	}
}

if (!function_exists('db_execute')) {
	function db_execute($sql) {
		$GLOBALS['__test_db_calls'][] = array('fn' => 'db_execute', 'sql' => $sql, 'params' => array());
		return true;
	}
}

if (!function_exists('db_execute_prepared')) {
	function db_execute_prepared($sql, $params = array()) {
		$GLOBALS['__test_db_calls'][] = array('fn' => 'db_execute_prepared', 'sql' => $sql, 'params' => $params);
		return true;
	}
}

if (!function_exists('db_fetch_assoc')) {
	function db_fetch_assoc($sql) {
		return evidence_test_db_result('db_fetch_assoc', $sql, array(), array());
	}
}

if (!function_exists('db_fetch_assoc_prepared')) {
	function db_fetch_assoc_prepared($sql, $params = array()) {
		return evidence_test_db_result('db_fetch_assoc_prepared', $sql, $params, array());
	}
}

if (!function_exists('db_fetch_row')) {
	function db_fetch_row($sql) {
		return evidence_test_db_result('db_fetch_row', $sql, array(), array());
	}
}

if (!function_exists('db_fetch_row_prepared')) {
	function db_fetch_row_prepared($sql, $params = array()) {
		return evidence_test_db_result('db_fetch_row_prepared', $sql, $params, array());
	}
}

if (!function_exists('db_fetch_cell')) {
	function db_fetch_cell($sql) {
		return evidence_test_db_result('db_fetch_cell', $sql, array(), '');
	}
}

if (!function_exists('db_fetch_cell_prepared')) {
	function db_fetch_cell_prepared($sql, $params = array()) {
		return evidence_test_db_result('db_fetch_cell_prepared', $sql, $params, '');
	}
}

if (!function_exists('db_index_exists')) {
	function db_index_exists($table, $index) {
		return false;
	}
}

if (!function_exists('db_column_exists')) {
	function db_column_exists($table, $column) {
		return false;
	}
}

if (!function_exists('api_plugin_db_add_column')) {
	function api_plugin_db_add_column($plugin, $table, $data) {
		return true;
	}
}

if (!function_exists('api_plugin_db_table_create')) {
	function api_plugin_db_table_create($plugin, $table, $data) {
		$GLOBALS['__test_db_calls'][] = array('fn' => 'api_plugin_db_table_create', 'sql' => $table, 'params' => $data);
		return true;
	}
}

$GLOBALS['__test_registered_hooks'] = array();

if (!function_exists('api_plugin_register_hook')) {
	function api_plugin_register_hook($plugin, $hook, $function, $file, $subtype = '') {
		$GLOBALS['__test_registered_hooks'][] = array(
			'name'     => $plugin,
			'hook'     => $hook,
			'function' => $function,
			'file'     => $file,
		);

		return true;
	}
}

$GLOBALS['__test_registered_realms'] = array();

if (!function_exists('api_plugin_register_realm')) {
	function api_plugin_register_realm($plugin, $file, $description, $enabled) {
		$GLOBALS['__test_registered_realms'][] = array(
			'name'        => $plugin,
			'file'        => $file,
			'description' => $description,
			'enabled'     => $enabled,
		);

		return true;
	}
}

if (!function_exists('cacti_version_compare')) {
	function cacti_version_compare($a, $b, $op) {
		return version_compare((string) $a, (string) $b, $op);
	}
}

if (!function_exists('read_config_option')) {
	function read_config_option($name, $force = false) {
		return array_key_exists($name, $GLOBALS['__test_config_options'])
			? $GLOBALS['__test_config_options'][$name] : '';
	}
}

if (!function_exists('set_config_option')) {
	function set_config_option($name, $value) {
		$GLOBALS['__test_config_options'][$name] = $value;
	}
}

if (!function_exists('html_escape')) {
	function html_escape($string) {
		return htmlspecialchars($string, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}
}

if (!function_exists('__')) {
	/*
	 * Cacti's real __() is variadic (printf-style substitution args plus an
	 * optional trailing text domain). Declare the stub the same way so static
	 * analysis resolves production calls like __('ID: %d', $n, 'evidence')
	 * against a matching arity instead of flagging them as too many arguments.
	 */
	function __(...$args) {
		return isset($args[0]) ? (string) $args[0] : '';
	}
}

if (!function_exists('__esc')) {
	function __esc(...$args) {
		return isset($args[0]) ? htmlspecialchars((string) $args[0], ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
	}
}

if (!function_exists('cacti_log')) {
	function cacti_log($message, $also_print = false, $log_type = '', $level = 0) {
		$args = func_get_args();
		$GLOBALS["__test_cacti_log"][] = isset($args[0]) ? (string) $args[0] : "";
	}
}

if (!function_exists('cacti_sizeof')) {
	function cacti_sizeof($array) {
		return is_array($array) ? count($array) : 0;
	}
}

if (!function_exists('is_realm_allowed')) {
	function is_realm_allowed($realm) {
		return true;
	}
}

if (!function_exists('raise_message')) {
	function raise_message($id, $text = '', $level = 0) {
	}
}

if (!function_exists('get_request_var')) {
	function get_request_var($name) {
		return array_key_exists($name, $GLOBALS['__test_request_vars'])
			? $GLOBALS['__test_request_vars'][$name] : '';
	}
}

if (!function_exists('get_nfilter_request_var')) {
	function get_nfilter_request_var($name) {
		return array_key_exists($name, $GLOBALS['__test_request_vars'])
			? $GLOBALS['__test_request_vars'][$name] : '';
	}
}

if (!function_exists('get_filter_request_var')) {
	/**
	 * Mirrors Cacti's get_filter_request_var() closely enough to exercise
	 * the plugin's request validation: an unset variable returns the
	 * top-level default (or null), an empty or '0' value passes through,
	 * and anything else goes through filter_var() with the given filter and
	 * options. The validated value is written back like set_request_var().
	 *
	 * @param string $name    Request variable name.
	 * @param int    $filter  PHP validation filter, FILTER_VALIDATE_INT by default.
	 * @param array  $options filter_var() options and flags.
	 *
	 * @throws RuntimeException When validation fails, where Cacti would call
	 *                          die_html_input_error() and exit.
	 *
	 * @return mixed The validated value.
	 */
	function get_filter_request_var($name, $filter = FILTER_VALIDATE_INT, $options = []) {
		if (!array_key_exists($name, $GLOBALS['__test_request_vars'])) {
			return $options['default'] ?? null;
		}

		$raw = $GLOBALS['__test_request_vars'][$name];

		if ($raw === '' || $raw === null || (string) $raw === '0') {
			return $raw;
		}

		$value = cacti_sizeof($options) ? filter_var($raw, $filter, $options) : filter_var($raw, $filter);

		if ($value === false) {
			throw new RuntimeException("Validation error for request variable '$name'");
		}

		$GLOBALS['__test_request_vars'][$name] = $value;

		return $value;
	}
}

if (!function_exists('get_allowed_devices')) {
	/**
	 * Returns the devices the test marks as allowed in
	 * $GLOBALS['__test_allowed_devices'], ignoring the query arguments, and
	 * counts calls in $GLOBALS['__test_allowed_devices_calls'].
	 *
	 * @param string $sql_where  Ignored.
	 * @param string $sql_order  Ignored.
	 * @param string $sql_limit  Ignored.
	 * @param int    $total_rows Ignored.
	 * @param int    $user_id    Ignored.
	 * @param int    $device_id  Ignored.
	 *
	 * @return array<int, array<string, mixed>> Allowed device rows.
	 */
	function get_allowed_devices($sql_where = '', $sql_order = 'description', $sql_limit = '', &$total_rows = 0, $user_id = 0, $device_id = 0) {
		$GLOBALS['__test_allowed_devices_calls'] = ($GLOBALS['__test_allowed_devices_calls'] ?? 0) + 1;

		return array_values(array_filter($GLOBALS['__test_allowed_devices'] ?? [], 'is_array'));
	}
}

if (!function_exists('html_escape_request_var')) {
	function html_escape_request_var($name) {
		return array_key_exists($name, $GLOBALS['__test_request_vars'])
			? html_escape((string) $GLOBALS['__test_request_vars'][$name]) : '';
	}
}

if (!function_exists('read_user_setting')) {
	function read_user_setting($name, $default = false, $force = false, $user = 0) {
		return array_key_exists($name, $GLOBALS['__test_user_settings'])
			? $GLOBALS['__test_user_settings'][$name] : $default;
	}
}

if (!function_exists('set_user_setting')) {
	function set_user_setting($name, $value, $user = 0) {
		$GLOBALS['__test_user_settings'][$name] = $value;
	}
}

if (!function_exists('form_input_validate')) {
	function form_input_validate($value, $name, $regex, $optional, $error) {
		return $value;
	}
}

if (!function_exists('is_error_message')) {
	function is_error_message() {
		return false;
	}
}

if (!function_exists('sql_save')) {
	function sql_save($array, $table, $key = 'id') {
		return isset($array['id']) ? $array['id'] : 1;
	}
}

if (!defined('CACTI_PATH_BASE')) {
	define('CACTI_PATH_BASE', $GLOBALS['config']['base_path']);
}

if (!defined('POLLER_VERBOSITY_LOW')) {
	define('POLLER_VERBOSITY_LOW', 2);
}

if (!defined('POLLER_VERBOSITY_MEDIUM')) {
	define('POLLER_VERBOSITY_MEDIUM', 3);
}

if (!defined('POLLER_VERBOSITY_DEBUG')) {
	define('POLLER_VERBOSITY_DEBUG', 5);
}

if (!defined('POLLER_VERBOSITY_NONE')) {
	define('POLLER_VERBOSITY_NONE', 6);
}

if (!defined('MESSAGE_LEVEL_ERROR')) {
	define('MESSAGE_LEVEL_ERROR', 1);
}

if (!function_exists('plugin_test_read_source')) {
	function plugin_test_read_source($relative_file) {
		$path = realpath(__DIR__ . '/../' . $relative_file);
		if ($path === false) {
			throw new RuntimeException("Unable to resolve required file: {$relative_file}");
		}

		$contents = file_get_contents($path);
		if ($contents === false) {
			throw new RuntimeException("Unable to read required file: {$relative_file}");
		}

		return $contents;
	}
}

/**
 * Load a plugin source file at global scope.
 *
 * Some plugin files define data as file-scope variables that the rest of
 * the plugin reads as globals, and they read $config while doing so.
 * Requiring them from inside a method would make both halves of that
 * method-local, so the require happens here and any variable the file
 * introduced is published to $GLOBALS.
 *
 * @param string $path Absolute path to the file.
 *
 * @return void
 */
function evidence_test_load($path) {
	global $config;

	$__before = get_defined_vars();

	require_once $path;

	foreach (get_defined_vars() as $__name => $__value) {
		if (!array_key_exists($__name, $__before) && strncmp($__name, '__', 2) !== 0) {
			$GLOBALS[$__name] = $__value;
		}
	}
}

if (!function_exists('cacti_oid_numeric_format')) {
	function cacti_oid_numeric_format() {
	}
}

/*
 * SNMP stubs. A test may fix the reply with $GLOBALS['__test_snmp_get'] or
 * ['__test_snmp_walk'], or list OIDs in $GLOBALS['__test_snmp']. As in Cacti,
 * a get without an answer returns 'U' and a walk without an answer returns [].
 */
if (!function_exists('cacti_snmp_get')) {
	function cacti_snmp_get($hostname, $community, $oid, ...$args) {
		if (($GLOBALS['__test_snmp_get'] ?? null) instanceof Closure) {
			return $GLOBALS['__test_snmp_get']($oid);
		}

		return $GLOBALS['__test_snmp_get'] ?? $GLOBALS['__test_snmp'][$oid] ?? 'U';
	}
}

if (!function_exists('cacti_snmp_walk')) {
	function cacti_snmp_walk($hostname, $community, $oid, ...$args) {
		if (isset($GLOBALS['__test_snmp_walk'])) {
			return $GLOBALS['__test_snmp_walk'];
		}

		$rows = array();

		foreach ($GLOBALS['__test_snmp'] ?? array() as $key => $value) {
			if (str_starts_with($key, $oid . '.')) {
				$rows[] = array('oid' => $key, 'value' => $value);
			}
		}

		return $rows;
	}
}

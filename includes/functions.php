<?php
/* vim: ts=4
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group, Inc.                           |
 | Copyright (C) 2004-2024 Petr Macek                                      |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | https://github.com/xmacan/                                              |
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/**
 * Launches a background poller_evidence.php process to scan all devices
 * when it is time to run according to the configured scan frequency and
 * base time. Invoked by the Cacti plugin framework via the
 * 'poller_bottom' hook at the end of each poller cycle.
 *
 * @return void
 *
 * @global array $config Cacti global configuration array; used to
 *                       resolve the PHP binary and this plugin's poller
 *                       script path.
 */
function plugin_evidence_poller_bottom() {
	global $config;

	if (plugin_evidence_time_to_run()) {
		include_once($config['library_path'] . '/poller.php');
		$command_string = trim(read_config_option('path_php_binary'));

		if (trim($command_string) == '') {
			$command_string = 'php';
		}

		$extra_args = ' -q ' . $config['base_path'] . '/plugins/evidence/poller_evidence.php --id=all';

		exec_background($command_string, $extra_args);
	}
}

/**
 * Deletes all of this plugin's collected evidence data (SNMP info,
 * Entity MIB data, MAC addresses, IP addresses, vendor-specific data)
 * for the devices being removed. Invoked by the Cacti plugin framework via
 * the 'device_remove' hook, which Cacti calls with an array of host ids
 * (api_device_remove() and api_device_remove_multi() both pass one). A
 * single id is accepted as well.
 *
 * @param array<int|string>|int|string $device_ids The host.id values of the devices being removed.
 *
 * @return array<int|string>|int|string The same value that was passed in, for the next hook.
 */
function plugin_evidence_device_remove($device_ids) {
	$ids = array();

	foreach ((array) $device_ids as $device_id) {
		// Only integers and numeric text: FILTER_VALIDATE_INT would turn true into 1, another device.
		if (!is_int($device_id) && !is_string($device_id)) {
			continue;
		}

		// Reject fractional and exponent forms rather than truncate them onto another device.
		$id = filter_var($device_id, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));

		if ($id !== false) {
			$ids[$id] = $id;
		}
	}

	if (!cacti_sizeof($ids)) {
		return $device_ids;
	}

	$ids          = array_values($ids);
	$placeholders = implode(', ', array_fill(0, count($ids), '?'));

	foreach (array('plugin_evidence_snmp_info', 'plugin_evidence_entity', 'plugin_evidence_mac', 'plugin_evidence_ip', 'plugin_evidence_vendor_specific') as $table) {
		db_execute_prepared("DELETE FROM $table WHERE host_id IN ($placeholders)", $ids);
	}

	return $device_ids;
}

/**
 * Renders the Evidence tab icon/link shown on device and graph header
 * pages, when the current user is authorized for evidence.php. Invoked
 * by the Cacti plugin framework via the 'top_header_tabs' and
 * 'top_graph_header_tabs' hooks.
 *
 * @return void Outputs the tab link HTML directly (nothing if the user
 *              lacks the evidence.php realm).
 *
 * @global array $config Cacti global configuration array; used to build
 *                       the tab link/image URLs.
 */
function evidence_show_tab() {
	global $config;

	if (api_user_realm_auth('evidence.php')) {
		$cp = false;

		if (basename($_SERVER['PHP_SELF']) == 'evidence.php') {
			$cp = true;
		}

		print '<a href="' . $config['url_path'] . 'plugins/evidence/evidence_tab.php"><img src="' . $config['url_path'] . 'plugins/evidence/images/tab_evidence' . ($cp ? '_down' : '') . '.gif" alt="' . __('Evidence', 'evidence') . '" align="absmiddle" border="0"></a>';
	}
}

/**
 * Renders an 'Evidence' link on the device edit page's top links row,
 * used by this plugin's JavaScript to open an evidence info panel for
 * the device being edited. Invoked by the Cacti plugin framework via the
 * 'device_edit_top_links' hook.
 *
 * @return void Outputs the link HTML directly.
 */
function plugin_evidence_device_edit_top_links() {
	print "<br/><span class='linkMarker'>* </span><a id='evidence_info' data-evidence_id='" . get_filter_request_var('id') . "' href=''>" . __('Evidence', 'evidence') . '</a>';
}

/**
 * Renders the collected evidence data (if any) at the bottom of the
 * device edit page, when the 'evidence_show_host_data' setting is
 * enabled. Invoked by the Cacti plugin framework via the
 * 'host_edit_bottom' hook.
 *
 * @return void Outputs the evidence data HTML directly.
 *
 * @global array $config Cacti global configuration array; used to
 *                       locate this plugin's JavaScript asset.
 */
function plugin_evidence_host_edit_bottom() {
	global $config;
	print get_md5_include_js($config['base_path'] . '/plugins/evidence/js/evidence.js');

	if (read_config_option('evidence_show_host_data')) {
		include_once('./plugins/evidence/includes/functions.php');
		print '<br/><br/>';

		$host = db_fetch_row_prepared('SELECT host.*, host_template.name as `template_name`
			FROM host
			LEFT JOIN host_template
			ON host.host_template_id = host_template.id
			WHERE host.id = ?',
			[get_filter_request_var('id')]);

		$host = is_array($host) ? $host : [];

		$allowed_lookup = plugin_evidence_allowed_lookup();

		if (cacti_sizeof($host) && isset($allowed_lookup[(int) $host['id']])) {
			// Live SNMP against a disabled or down device blocks the page for timeout * retries per query.
			if (($host['disabled'] ?? '') == 'on' || !in_array((int) ($host['status'] ?? 0), [2, 3], true)) {
				print html_escape(__('Disabled/down device. No actual data', 'evidence'));
			} else {
				$data = plugin_evidence_actual_data($host);
				evidence_show_host_edit_tables($data, get_filter_request_var('id'));
			}
		}
		print '<br/><br/>';
	}
}

/**
 * Renders separate Cacti evidence tables exclusively for the device edit page.
 *
 * @param array $data    Live evidence from plugin_evidence_actual_data().
 * @param int   $host_id Device id for the full Entity MIB listing link.
 *
 * @return void Outputs the evidence tables directly.
 */
function evidence_show_host_edit_tables($data, $host_id) {
	global $config, $datatypes, $entities;

	include_once($config['base_path'] . '/plugins/evidence/includes/arrays.php');

	// Escape device-provided text, preserving line breaks and UTF-8 characters.
	$cell = fn ($value) => nl2br(html_escape((string) $value));

	$table = function ($title, $headers, $rows, $footer = '') use ($cell) {
		html_start_box(html_escape($title), '100%', false, 3, 'left', '');
		html_header($headers);

		if (count($rows)) {
			foreach ($rows as $row) {
				form_alternate_row();
				foreach ($row as $value) {
					print '<td class="left" style="vertical-align:top;overflow-wrap:anywhere;">' . $cell($value) . '</td>';
				}
				form_end_row();
			}
		} else {
			print '<tr><td class="center" colspan="' . count($headers) . '">' .
				html_escape(__('No data', 'evidence')) . '</td></tr>';
		}

		if ($footer !== '') {
			print '<tr><td colspan="' . count($headers) . '">' . $footer . '</td></tr>';
		}
		html_end_box();
	};

	if (!empty($data['org_name']) || !empty($data['org_id'])) {
		$table(__('Organization', 'evidence'),
			[__('Name', 'evidence'), __('Organization ID', 'evidence')],
			[[$data['org_name'] ?? '', $data['org_id'] ?? '']]);
	}

	if (isset($data['snmp_info'])) {
		$labels = [
			'sysname'     => __('System name', 'evidence'),
			'sysdescr'    => __('Description', 'evidence'),
			'syscontact'  => __('Contact', 'evidence'),
			'syslocation' => __('Location', 'evidence')
		];
		$rows = [];
		foreach ($data['snmp_info'] as $info) {
			foreach ($info as $key => $value) {
				$rows[] = [$labels[$key] ?? $key, $value];
			}
		}
		$table($datatypes['info'], [__('Field', 'evidence'), __('Value', 'evidence')], $rows);
	}

	if (isset($data['entity'])) {
		// Keep the preview narrow: one component per column, at most three.
		$items = array_slice($data['entity'], 0, 3);
		$headers = [__('Field', 'evidence')];
		$fields = [];
		foreach ($items as $index => $item) {
			$headers[] = __('Entity', 'evidence') . ' ' . ($item['index'] ?? ($index + 1));
			foreach ($item as $key => $value) {
				if ($key !== 'index' && (string) $value !== '') {
					$fields[$key] = $entities[$key] ?? $key;
				}
			}
		}
		$rows = [];
		foreach ($fields as $key => $label) {
			$row = [$label];
			foreach ($items as $item) {
				$row[] = $item[$key] ?? '';
			}
			$rows[] = $row;
		}
		$footer = '';
		if (count($data['entity']) > 3) {
			$url = $config['url_path'] . 'plugins/evidence/evidence_tab.php?host_id=' . (int) $host_id .
				'&action=find&template_id=-1&scan_date=-2';
			$footer = '<a href="' . html_escape($url) . '">' .
				html_escape(__('Show only first 3 items, for the full listing click here', 'evidence')) . '</a>';
		}
		$table($datatypes['entity'], $headers, $rows, $footer);
	}

	foreach (['mac' => __('MAC address', 'evidence'), 'ip' => __('IP address', 'evidence')] as $key => $label) {
		if (isset($data[$key])) {
			// Fill up to five address columns, then continue on the next row.
			$columns = max(1, min(5, count($data[$key])));
			$rows = [];
			foreach (array_chunk(array_values($data[$key]), $columns) as $row) {
				$rows[] = array_pad($row, $columns, '');
			}
			$table($datatypes[$key], array_fill(0, $columns, $label), $rows);
		}
	}

	foreach (['spec', 'opt'] as $key) {
		if (!isset($data[$key])) {
			continue;
		}
		$rows = [];
		foreach ($data[$key] as $item) {
			$value = $item['value'] ?? '';
			if (is_array($value)) {
				$values = [];
				array_walk_recursive($value, function ($entry) use (&$values) {
					$values[] = (string) $entry;
				});
				$value = implode("\n", $values);
			}
			$rows[] = [$item['description'] ?? '', $item['oid'] ?? '', $value];
		}
		$table($datatypes[$key], [__('Description', 'evidence'), __('OID', 'evidence'), __('Value', 'evidence')], $rows);
	}
}

/**
 * plugin needs enterprise numbers, import can take longer
 * so import is started first poller run
 *
 * Imports the IANA Private Enterprise Numbers reference data (vendor
 * organization id -> name mappings) from this plugin's bundled SQL data
 * file into the plugin_evidence_organization table. Called from
 * poller_evidence.php's main flow when the organization table is found
 * to be empty/sparse.
 *
 * @return int|false The number of SQL statements executed, or false if
 *                   the bundled data file could not be opened.
 *
 * @global array $config Cacti global configuration array; used to
 *                       locate the bundled enterprise-numbers.sql file.
 */
function evidence_import_enterprise_numbers() {
	global $config;

	$i = 0;

	$file = fopen($config['base_path'] . '/plugins/evidence/data/enterprise-numbers.sql','r');

	if ($file) {
		while (!feof($file)) {
			$line = fgets($file);

			if ($line !== false) {
				db_execute_prepared($line);
				$i++;
			}
		}
	} else {
		return false;
	}

	fclose($file);

	return $i;
}

/**
 * Determines the set of device ids a user is permitted to view,
 * temporarily disabling the user's 'hide_disabled' preference so
 * disabled devices are included in the result. Called throughout this
 * file wherever a user-scoped device permission check is needed (e.g.
 * the Evidence tab's host filter, search).
 *
 * @param int  $user_id The user id to compute allowed devices for.
 * @param bool $array   When true, return the ids as an array; otherwise
 *                      return them as a comma-separated string.
 *                      Defaults to false.
 *
 * @return array|string|false The allowed device ids (array or CSV string
 *                            depending on $array), or false if the user
 *                            has no allowed devices.
 */
function plugin_evidence_get_allowed_devices($user_id, $array = false) {
	$x  = 0;
	$us = read_user_setting('hide_disabled', false, false, $user_id);

	if ($us == 'on') {
		set_user_setting('hide_disabled', '', $user_id);
	}

	$allowed = get_allowed_devices('', 'null', '-1', $x, $user_id);

	if ($us == 'on') {
		set_user_setting('hide_disabled', 'on', $user_id);
	}

	if (cacti_count($allowed)) {
		if ($array) {
			return (array_column($allowed, 'id'));
		}

		return implode(',', array_column($allowed, 'id'));
	} else {
		return false;
	}
}

/**
 * Returns the current user's allowed device ids as a lookup table.
 *
 * plugin_evidence_get_allowed_devices() runs a full device permission query
 * and toggles the user's hide_disabled setting around it, so a page that
 * renders many hosts or result paragraphs computes the list once per request
 * and shares it.
 *
 * @param bool $reset Discard the cached lookup; used by the unit suite,
 *                    which changes the allowed devices between tests.
 *
 * @return array<int, true> Allowed host ids as keys.
 */
function plugin_evidence_allowed_lookup($reset = false) {
	static $lookup = null;

	if ($reset) {
		$lookup = null;

		return [];
	}

	if ($lookup === null) {
		$allowed = plugin_evidence_get_allowed_devices($_SESSION['sess_user_id'], true);
		$lookup  = is_array($allowed) ? array_fill_keys(array_map(intval(...), $allowed), true) : [];
	}

	return $lookup;
}

/**
 * Returns the current user's allowed device ids as an SQL IN list.
 *
 * The ids come from plugin_evidence_allowed_lookup()'s intval-mapped keys,
 * so the list is safe to interpolate; '0' matches nothing when the user has
 * no allowed devices.
 *
 * @return string Comma-separated device ids.
 */
function plugin_evidence_allowed_in() {
	return implode(',', array_keys(plugin_evidence_allowed_lookup()) ?: [0]);
}

/**
 * Returns the validated scan_date request value.
 *
 * Only the exact strings '-1' (all history) and '-2' (only last changed
 * states) select a mode. A loose comparison would also accept variants
 * such as ' -1' or '-1e0' and then pass the raw text on to links and
 * queries, so the mode is returned as an integer literal and anything else
 * must be a YYYY-MM-DD date, falling back to -1.
 *
 * @return int|string -1, -2, or a YYYY-MM-DD date string.
 */
function plugin_evidence_get_scan_date() {
	$raw = get_nfilter_request_var('scan_date');

	if (in_array($raw, ['-1', '-2', -1, -2], true)) {
		return (int) $raw;
	}

	return get_filter_request_var('scan_date', FILTER_VALIDATE_REGEXP, ['options' => ['regexp' => '/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', 'default' => -1]]);
}

/**
 * Displays evidence results restricted to the current user's allowed devices.
 *
 * @return bool|void False when the search term is invalid; otherwise outputs results.
 */
function evidence_find() {
	global $entities;

	$templates = db_fetch_assoc('SELECT id, name FROM host_template');

	$allowed_lookup = plugin_evidence_allowed_lookup();

	if (isset($allowed_lookup[(int) get_filter_request_var('host_id')])) {
		$host_id = get_filter_request_var('host_id');
	}

	$scan_date = plugin_evidence_get_scan_date();

	if (in_array(get_filter_request_var('template_id'), array_column($templates, 'id'))) {
		$template_id = get_filter_request_var('template_id');
	}

	$find_text = get_filter_request_var('find_text', FILTER_VALIDATE_REGEXP, ['options' => ['regexp' => '/^([a-zA-Z0-9_\-\.:\+ ]+)$/']]);

	if (empty($find_text)) {
		unset($find_text);
	}

	if (isset($find_text) && (strlen($find_text) < 3 || strlen($find_text) > 20)) {
		print __('Search string must be 3-20 characters', 'evidence');

		return false;
	}

	if (isset($host_id)) {
		evidence_show_host_data($host_id, $scan_date);
	} elseif (isset($template_id)) {
		$hosts = db_fetch_assoc_prepared('SELECT id FROM host
			WHERE host_template_id = ?
			AND id IN (' . plugin_evidence_allowed_in() . ')',
			[$template_id]);

		if (cacti_sizeof($hosts) > 0) {
			foreach ($hosts as $host) {
				evidence_show_host_data($host['id'], $scan_date);
			}
		}
	}

	if (isset($find_text)) {
		plugin_evidence_find();
	}

	if (!isset($host_id) && !isset($template_id) && $scan_date > 0) {
		print '<h3>' . html_escape((string) $scan_date) . '</h3>';

		$ids_info   = array_column(db_fetch_assoc_prepared('SELECT distinct(host_id) FROM plugin_evidence_snmp_info WHERE date(scan_date) = ?', [$scan_date]), 'host_id');
		$ids_entity = array_column(db_fetch_assoc_prepared('SELECT distinct(host_id) FROM plugin_evidence_entity WHERE date(scan_date) = ?', [$scan_date]), 'host_id');
		$ids_ip     = array_column(db_fetch_assoc_prepared('SELECT distinct(host_id) FROM plugin_evidence_ip WHERE date(scan_date) = ?', [$scan_date]), 'host_id');
		$ids_mac    = array_column(db_fetch_assoc_prepared('SELECT distinct(host_id) FROM plugin_evidence_mac WHERE date(scan_date) = ?', [$scan_date]), 'host_id');
		$ids_vendor = array_column(db_fetch_assoc_prepared('SELECT distinct(host_id) FROM plugin_evidence_vendor_specific WHERE date(scan_date) = ?', [$scan_date]), 'host_id');

		$merged = array_unique(array_merge($ids_info, $ids_entity, $ids_ip, $ids_mac, $ids_vendor));

		foreach ($merged as $item) {
			evidence_show_host_data($item, $scan_date);
		}
	}

	if (!isset($host_id) && !isset($template_id) && !isset($find_text) && $scan_date < 0) {
		print __('Select any device, template, select any scan date or try search', 'evidence');
	}
}

/**
 * Queries a device via SNMP for its sysObjectID and extracts the IANA
 * Private Enterprise Number from it, identifying the device's vendor.
 * Called from plugin_evidence_actual_data() to look up the vendor for
 * further evidence collection.
 *
 * @param array $h The Cacti host row, providing SNMP connection
 *                 settings.
 *
 * @return string|false The extracted enterprise number, or false if
 *                      the sysObjectID could not be retrieved or
 *                      parsed.
 */
function plugin_evidence_find_organization($h) {
	cacti_oid_numeric_format();

	$sys_object_id = @cacti_snmp_get($h['hostname'], $h['snmp_community'],
		'.1.3.6.1.2.1.1.2.0', $h['snmp_version'],
		$h['snmp_username'], $h['snmp_password'], $h['snmp_auth_protocol'],
		$h['snmp_priv_passphrase'], $h['snmp_priv_protocol'],
		$h['snmp_context'], $h['snmp_port'], $h['snmp_timeout'],0);

	if ($sys_object_id == 'U') {
		return false;
	}

	preg_match('/^([a-zA-Z0-9\.: ]+)\.1\.3\.6\.1\.4\.1\.([0-9]+)[a-zA-Z0-9\. ]*$/', $sys_object_id, $match);

	if (isset($match[2])) {
		return $match[2];
	} else {
		return false;
	}
}

/**
 * get snmp info data (sysname, sysdescr, ...)
 *
 * Queries a device via SNMP for its basic system MIB-II fields
 * (sysDescr, sysContact, sysName, sysLocation). Called from
 * plugin_evidence_actual_data() as part of each scan.
 *
 * @param array $h The Cacti host row, providing SNMP connection
 *                 settings.
 *
 * @return array A single-element array wrapping the 'sysdescr',
 *               'syscontact', 'sysname', 'syslocation' values.
 *
 * @global array $config Cacti global configuration array (declared but
 *                       not directly used here).
 */
function plugin_evidence_get_snmp_info($h) {

	$oids = [
		'sysdescr'    => '.1.3.6.1.2.1.1.1.0',
		'syscontact'  => '.1.3.6.1.2.1.1.4.0',
		'sysname'     => '.1.3.6.1.2.1.1.5.0',
		'syslocation' => '.1.3.6.1.2.1.1.6.0',
	];

	$snmp_info = [];

	foreach ($oids as $key => $oid) {
		$snmp_info[$key] = cacti_snmp_get(
			$h['hostname'],
			$h['snmp_community'],
			$oid,
			$h['snmp_version'],
			$h['snmp_username'],
			$h['snmp_password'],
			$h['snmp_auth_protocol'],
			$h['snmp_priv_passphrase'],
			$h['snmp_priv_protocol'],
			$h['snmp_context'],
			$h['snmp_port'],
			$h['snmp_timeout'],
			3
		);
	}

	return [$snmp_info];
}

/**
 * get data from entity mib
 *
 * Queries a device via SNMP for its full Entity MIB physical-component
 * table (description, name, hardware/firmware/software revisions,
 * serial number, manufacturer/model, alias, asset id, manufacture date,
 * UUID), decoding the manufacture-date field from its hex-encoded SNMP
 * DateAndTime format. Falls back to walking just the description column
 * when the standard index column returns nothing (for devices that omit
 * it). Called from plugin_evidence_actual_data() as part of each scan.
 *
 * @param array $h The Cacti host row, providing SNMP connection
 *                 settings.
 *
 * @return array One entry per Entity MIB physical component found, each
 *               with the fields described above; empty if the walk
 *               returned no data.
 *
 * @global array $config Cacti global configuration array (declared but
 *                       not directly used here).
 */
function plugin_evidence_get_entity_data($h) {
	global $config;

	$entity = [];

	// gathering data from entity mib
	$indexes = @cacti_snmp_walk($h['hostname'], $h['snmp_community'], '.1.3.6.1.2.1.47.1.1.1.1.1',
		$h['snmp_version'], $h['snmp_username'], $h['snmp_password'],
		$h['snmp_auth_protocol'], $h['snmp_priv_passphrase'], $h['snmp_priv_protocol'],
		$h['snmp_context'], $h['snmp_port'], $h['snmp_timeout'], 3);

	// Some devices doesn't use index, trying normal data
	$data_descr = [];

	if (!cacti_sizeof($indexes)) {
		$data_descr = @cacti_snmp_walk($h['hostname'], $h['snmp_community'], '.1.3.6.1.2.1.47.1.1.1.1.2',
			$h['snmp_version'], $h['snmp_username'], $h['snmp_password'],$h['snmp_auth_protocol'],
			$h['snmp_priv_passphrase'], $h['snmp_priv_protocol'], $h['snmp_context'],
			$h['snmp_port'], $h['snmp_timeout'], 3);

		if (cacti_sizeof($data_descr) > 0) {
			$i = 0;

			foreach ($data_descr as $key => $val) {
				$tmp                  = substr((string) strrchr($val['oid'], '.'), 1);
				$indexes[$i]['oid']   = '.1.3.6.1.2.1.47.1.1.1.1.2.' . $tmp;
				$indexes[$i]['value'] = $tmp;
				$i++;
			}
		}
	}

	if (cacti_sizeof($indexes) > 0 || cacti_sizeof($data_descr)) {
		$data_descr = @cacti_snmp_walk($h['hostname'], $h['snmp_community'], '.1.3.6.1.2.1.47.1.1.1.1.2',
			$h['snmp_version'], $h['snmp_username'], $h['snmp_password'],$h['snmp_auth_protocol'],
			$h['snmp_priv_passphrase'], $h['snmp_priv_protocol'], $h['snmp_context'],
			$h['snmp_port'], $h['snmp_timeout'], 3);

		$data_name = @cacti_snmp_walk($h['hostname'], $h['snmp_community'], '.1.3.6.1.2.1.47.1.1.1.1.7',
			$h['snmp_version'], $h['snmp_username'], $h['snmp_password'], $h['snmp_auth_protocol'],
			$h['snmp_priv_passphrase'], $h['snmp_priv_protocol'], $h['snmp_context'],
			$h['snmp_port'], $h['snmp_timeout'], 3);

		$data_hardware_rev = @cacti_snmp_walk($h['hostname'], $h['snmp_community'], '.1.3.6.1.2.1.47.1.1.1.1.8',
			$h['snmp_version'], $h['snmp_username'], $h['snmp_password'], $h['snmp_auth_protocol'],
			$h['snmp_priv_passphrase'], $h['snmp_priv_protocol'], $h['snmp_context'],
			$h['snmp_port'], $h['snmp_timeout'], 3);

		$data_firmware_rev = @cacti_snmp_walk($h['hostname'], $h['snmp_community'], '.1.3.6.1.2.1.47.1.1.1.1.9',
			$h['snmp_version'], $h['snmp_username'], $h['snmp_password'], $h['snmp_auth_protocol'],
			$h['snmp_priv_passphrase'], $h['snmp_priv_protocol'], $h['snmp_context'],
			$h['snmp_port'], $h['snmp_timeout'], 3);

		$data_software_rev = @cacti_snmp_walk($h['hostname'], $h['snmp_community'], '.1.3.6.1.2.1.47.1.1.1.1.10',
			$h['snmp_version'], $h['snmp_username'], $h['snmp_password'], $h['snmp_auth_protocol'],
			$h['snmp_priv_passphrase'], $h['snmp_priv_protocol'], $h['snmp_context'],
			$h['snmp_port'], $h['snmp_timeout'], 3);

		$data_serial_num = @cacti_snmp_walk($h['hostname'], $h['snmp_community'], '.1.3.6.1.2.1.47.1.1.1.1.11',
			$h['snmp_version'], $h['snmp_username'], $h['snmp_password'], $h['snmp_auth_protocol'],
			$h['snmp_priv_passphrase'], $h['snmp_priv_protocol'], $h['snmp_context'],
			$h['snmp_port'], $h['snmp_timeout'], 3);

		$data_mfg_name = @cacti_snmp_walk($h['hostname'], $h['snmp_community'], '.1.3.6.1.2.1.47.1.1.1.1.12',
			$h['snmp_version'], $h['snmp_username'], $h['snmp_password'], $h['snmp_auth_protocol'],
			$h['snmp_priv_passphrase'], $h['snmp_priv_protocol'], $h['snmp_context'],
			$h['snmp_port'], $h['snmp_timeout'], 3);

		$data_model_name = @cacti_snmp_walk($h['hostname'], $h['snmp_community'], '.1.3.6.1.2.1.47.1.1.1.1.13',
			$h['snmp_version'], $h['snmp_username'], $h['snmp_password'], $h['snmp_auth_protocol'],
			$h['snmp_priv_passphrase'], $h['snmp_priv_protocol'], $h['snmp_context'],
			$h['snmp_port'], $h['snmp_timeout'], 3);

		$data_alias = @cacti_snmp_walk($h['hostname'], $h['snmp_community'], '.1.3.6.1.2.1.47.1.1.1.1.14',
			$h['snmp_version'], $h['snmp_username'], $h['snmp_password'], $h['snmp_auth_protocol'],
			$h['snmp_priv_passphrase'], $h['snmp_priv_protocol'], $h['snmp_context'],
			$h['snmp_port'], $h['snmp_timeout'], 3);

		$data_asset_id = @cacti_snmp_walk($h['hostname'], $h['snmp_community'], '.1.3.6.1.2.1.47.1.1.1.1.15',
			$h['snmp_version'], $h['snmp_username'], $h['snmp_password'], $h['snmp_auth_protocol'],
			$h['snmp_priv_passphrase'], $h['snmp_priv_protocol'], $h['snmp_context'],
			$h['snmp_port'], $h['snmp_timeout'], 3);

		$data_mfg_date = @cacti_snmp_walk($h['hostname'], $h['snmp_community'], '.1.3.6.1.2.1.47.1.1.1.1.17',
			$h['snmp_version'], $h['snmp_username'], $h['snmp_password'], $h['snmp_auth_protocol'],
			$h['snmp_priv_passphrase'], $h['snmp_priv_protocol'], $h['snmp_context'],
			$h['snmp_port'], $h['snmp_timeout'], 3);

		$data_uuid = @cacti_snmp_walk($h['hostname'], $h['snmp_community'], '.1.3.6.1.2.1.47.1.1.1.1.19',
			$h['snmp_version'], $h['snmp_username'], $h['snmp_password'], $h['snmp_auth_protocol'],
			$h['snmp_priv_passphrase'], $h['snmp_priv_protocol'], $h['snmp_context'],
			$h['snmp_port'], $h['snmp_timeout'], 3);

		foreach ($indexes as $key => $val) {
			$date = '';

			if (isset($data_mfg_date[$key])) {
				$data_mfg_date[$key]['value'] = str_replace(' ' ,'', $data_mfg_date[$key]['value']);
				$man_year                     = hexdec(substr($data_mfg_date[$key]['value'], 0, 4));
				$man_month                    = str_pad((string) hexdec(substr($data_mfg_date[$key]['value'], 4, 2)), 2, '0', STR_PAD_LEFT);
				$man_day                      = str_pad((string) hexdec(substr($data_mfg_date[$key]['value'], 6, 2)), 2, '0', STR_PAD_LEFT);

				if ($man_year != 0) {
					$date = $man_year . '-' . $man_month . '-' . $man_day;
				}
			}

			$entity[] =  [
				'index'        => isset($indexes[$key]['value']) ? (int) $indexes[$key]['value'] : '',
				'descr'        => isset($data_descr[$key]['value']) ? $data_descr[$key]['value'] : '',
				'name'         => isset($data_name[$key]['value']) ? $data_name[$key]['value'] : '',
				'hardware_rev' => isset($data_hardware_rev[$key]['value']) ? $data_hardware_rev[$key]['value'] : '',
				'firmware_rev' => isset($data_firmware_rev[$key]['value']) ? $data_firmware_rev[$key]['value'] : '',
				'software_rev' => isset($data_software_rev[$key]['value']) ? $data_software_rev[$key]['value'] : '',
				'serial_num'   => isset($data_serial_num[$key]['value']) ? $data_serial_num[$key]['value'] : '',
				'mfg_name'     => isset($data_mfg_name[$key]['value']) ? $data_mfg_name[$key]['value'] : '',
				'model_name'   => isset($data_model_name[$key]['value']) ? $data_model_name[$key]['value'] : '',
				'alias'        => isset($data_alias[$key]['value']) ? $data_alias[$key]['value'] : '',
				'asset_id'     => isset($data_asset_id[$key]['value']) ? $data_asset_id[$key]['value'] : '',
				'mfg_date'     => $date,
				'uuid'         => isset($data_uuid[$key]['value']) ? $data_uuid[$key]['value'] : ''
			];
		}
	}

	return $entity;
}

/**
 * try to find if device are using any mac addresses
 *
 * Queries a device via SNMP for the interface physical address table
 * (ifPhysAddress), normalizes and de-duplicates the resulting MAC
 * addresses, ignoring a known bogus Windows-server placeholder value.
 * Called from plugin_evidence_actual_data() as part of each scan.
 *
 * @param array $h The Cacti host row, providing SNMP connection
 *                 settings.
 *
 * @return array The sorted, unique, normalized MAC addresses found on
 *               the device.
 */
function plugin_evidence_get_mac($h) {
	$return = [];

	$macs = @cacti_snmp_walk($h['hostname'], $h['snmp_community'], '.1.3.6.1.2.1.2.2.1.6',
		$h['snmp_version'],$h['snmp_username'], $h['snmp_password'], $h['snmp_auth_protocol'],
		$h['snmp_priv_passphrase'], $h['snmp_priv_protocol'],$h['snmp_context'],
		$h['snmp_port'], $h['snmp_timeout'], 3);

	foreach ($macs as $mac) {
		if (strlen($mac['value']) > 1) {
			if ($mac['value'] == '0:0:0:0:0:0:0:e0') { // windows server reports this nonsense
				continue;
			}

			$mac = plugin_evidence_normalize_mac($mac['value']);

			if (!in_array($mac, $return, true)) {
				$return[] = $mac;
			}
		}
	}

	sort($return);

	return $return;
}

// try to find if device are using any IPv4/IPv6 addresses

/**
 * try to find if device are using any IPv4/IPv6 addresses
 *
 * Queries a device via SNMP for its configured IP addresses/prefix
 * lengths, preferring the modern ipAddressTable (with several vendor
 * quirks worked around, e.g. Fortigate's index/mask irregularities),
 * falling back to the deprecated ipAddrTable when the modern table
 * yields nothing. Called from plugin_evidence_actual_data() as part of
 * each scan.
 *
 * @param array $h The Cacti host row, providing SNMP connection
 *                 settings.
 *
 * @return array The sorted 'address/prefixlen' strings found on the
 *               device.
 */
function plugin_evidence_get_ip($h) {
	cacti_oid_numeric_format();

	$return = [];

	/*
		snmpwalk is:
		.1.3.6.1.2.1.4.34.1.3.1.4.10.21.160.222.32 = INTEGER: 32
		.1.3.6.1.2.1.4.34.1.3.1.4.10.253.255.254.30 = INTEGER: 30
		.1.3.6.1.2.1.4.34.1.3.1.4.169.254.1.1.7 = INTEGER: 7
		need parse IP from OID

		mask is here - value is reference to masktable, but a lot of devices doesn't support OID ....32.1.5
		so parse mask length from oid (last number)
		.1.3.6.1.2.1.4.34.1.5.1.4.10.21.160.222.32 = OID: .1.3.6.1.2.1.4.32.1.5.32.1.10.21.160.0.21
		.1.3.6.1.2.1.4.34.1.5.1.4.10.253.255.254.30 = OID: .1.3.6.1.2.1.4.32.1.5.30.1.10.253.240.0.20
		.1.3.6.1.2.1.4.34.1.5.1.4.169.254.1.1.7 = OID: .1.3.6.1.2.1.4.32.1.5.7.1.169.254.1.0.24
	*/

	$ips = @cacti_snmp_walk($h['hostname'], $h['snmp_community'], '.1.3.6.1.2.1.4.34.1.3',
		$h['snmp_version'],$h['snmp_username'], $h['snmp_password'], $h['snmp_auth_protocol'],
		$h['snmp_priv_passphrase'], $h['snmp_priv_protocol'],$h['snmp_context'],
		$h['snmp_port'], $h['snmp_timeout'], 3);

	$mask_oid = @cacti_snmp_walk($h['hostname'], $h['snmp_community'], '.1.3.6.1.2.1.4.34.1.5',
		$h['snmp_version'],$h['snmp_username'], $h['snmp_password'], $h['snmp_auth_protocol'],
		$h['snmp_priv_passphrase'], $h['snmp_priv_protocol'],$h['snmp_context'],
		$h['snmp_port'], $h['snmp_timeout'], 3);

	$masks = [];

	foreach ($mask_oid as $k => $v) {
		$masks[$v['oid']] = $v['value'];
	}

	foreach ($ips as $ip) {
		$pos = strpos($ip['oid'], '.1.3.6.1.2.1.4.34.1.3.1.4');

		if ($pos !== false) {
			$pos = strrpos($ip['oid'], '.');
			$pos = ($pos === false) ? 0 : $pos;

			$fin_ip = substr($ip['oid'], 26, strlen($ip['oid']) - $pos + 26);

			if (isset($masks['.1.3.6.1.2.1.4.34.1.5.1.4.' . $fin_ip])) {
				$pos = strrpos($masks['.1.3.6.1.2.1.4.34.1.5.1.4.' . $fin_ip], '.');
				$pos = ($pos === false) ? 0 : $pos;

				if (substr_count($fin_ip, '.') == 4) {	// some devices (fortigate) have index on last position
					$return[] = substr($fin_ip, 0, (int) strrpos($fin_ip, '.')) . '/' . substr($masks['.1.3.6.1.2.1.4.34.1.5.1.4.' . $fin_ip], ++$pos);
				} else {
					$return[] = $fin_ip . '/' . substr($masks['.1.3.6.1.2.1.4.34.1.5.1.4.' . $fin_ip], ++$pos);
				}
			}
		}
		/* fortigate issue, returns .1.3.6.1.2.1.4.34.1.5.1.192.168.12.254.16 = OID: .0.0.0
			betterdiscard this and use old deprecated OIDs
		*/

		$pos = strpos($ip['oid'], '.1.3.6.1.2.1.4.34.1.3.1');

		if ($pos !== false) {
			$pos    = strrpos($ip['oid'], '.');
			$pos    = ($pos === false) ? 0 : $pos;
			$fin_ip = substr($ip['oid'], 24, strlen($ip['oid']) - $pos + 24);
			/*
			if (isset($masks['.1.3.6.1.2.1.4.34.1.5.1.' . $fin_ip])) {
				$pos = strrpos($masks['.1.3.6.1.2.1.4.34.1.5.1.' . $fin_ip], '.');

				if (substr_count($fin_ip, '.') == 4) {	// some devices (fortigate) have index on last position
					$return[] = substr($ip, 0, strrpos($fin_ip, '.')) . '/' . substr($masks['.1.3.6.1.2.1.4.34.1.5.1.' . $fin_ip], ++$pos);
				} else {
					$return[] = $fin_ip . '/' . substr($masks['.1.3.6.1.2.1.4.34.1.5.1.' . $fin_ip], ++$pos);
				}
			}
			*/
		} else {
			$pos = strpos($ip['oid'], '.1.3.6.1.2.1.4.34.1.3.2.16');

			if ($pos !== false) {
				$fin_ip   = substr($ip['oid'], 27);
				$return[] = $fin_ip;
			} else {
				cacti_log('Device ' . $h['id'] . ' - cannot parse IP address from ' . $ip['oid']);
			}
		}
	}

	if (cacti_sizeof($return)) {
		sort($return);

		return ($return);
	}

	/*
	IP MIB contains deprecated IP table. A lot of devices are using deprecated instead of table above
	here is fall back 
	*/

	$ips = @cacti_snmp_walk($h['hostname'], $h['snmp_community'], '.1.3.6.1.2.1.4.20.1.1',
		$h['snmp_version'],$h['snmp_username'], $h['snmp_password'], $h['snmp_auth_protocol'],
		$h['snmp_priv_passphrase'], $h['snmp_priv_protocol'],$h['snmp_context'],
		$h['snmp_port'], $h['snmp_timeout'], 3);

	$masks = @cacti_snmp_walk($h['hostname'], $h['snmp_community'], '.1.3.6.1.2.1.4.20.1.3',
		$h['snmp_version'],$h['snmp_username'], $h['snmp_password'], $h['snmp_auth_protocol'],
		$h['snmp_priv_passphrase'], $h['snmp_priv_protocol'],$h['snmp_context'],
		$h['snmp_port'], $h['snmp_timeout'], 3);

	foreach ($ips as $k => $v) {
		$ip = $v['value'];

		if (isset($masks[$k])) {
			$return[] = $ip . '/' . $masks[$k]['value'];
		}
	}

	sort($return);

	return $return;
}

/* try to find vendor specific data

optional = false - This data doesn't change much over time, so it can be used for comparison
optional = true - There may be interesting information in this data, but it changes frequently.
		Therefore, they are not used for comparison, only for display
*/

/**
 * try to find vendor specific data
 *
 * optional = false - This data doesn't change much over time, so it can be used for comparison
 * optional = true - There may be interesting information in this data, but it changes frequently.
 *      Therefore, they are not used for comparison, only for display
 *
 * Runs this device's vendor-specific data-query definitions (from
 * plugin_evidence_specific_query, filtered by vendor organization id,
 * optional device type sysObjectID match, and mandatory/optional flag),
 * executing each as an SNMP get/walk/table query and extracting the
 * configured regex-matched result. Called from
 * plugin_evidence_actual_data() as part of each scan, once for the
 * mandatory data set and once for the optional data set.
 *
 * @param array $h        The Cacti host row, providing SNMP connection
 *                        settings and its detected vendor organization
 *                        id.
 * @param bool  $optional Whether to run the 'optional' (display-only,
 *                        not used for change comparison) query set
 *                        instead of the mandatory set; defaults to
 *                        false.
 *
 * @return array One entry per matched data-query definition, each with
 *               'description', 'oid', and 'value' (a scalar for 'get',
 *               a comma-joined string for 'walk'/'table').
 */
function plugin_evidence_get_data_specific($h, $optional = false) {
	$data_spec = [];

	if ($optional) {
		$cond = 'no';
	} else {
		$cond = 'yes';
	}

	$steps = db_fetch_assoc_prepared('SELECT * FROM plugin_evidence_specific_query
		WHERE org_id = ? AND mandatory = ?
		ORDER BY method',
		[$h['org_id'], $cond]);

	$sysobjectid = cacti_snmp_get($h['hostname'], $h['snmp_community'], '.1.3.6.1.2.1.1.2.0',
		$h['snmp_version'], $h['snmp_username'], $h['snmp_password'],
		$h['snmp_auth_protocol'], $h['snmp_priv_passphrase'], $h['snmp_priv_protocol'],
		$h['snmp_context'], $h['snmp_port'], $h['snmp_timeout'], 3);

	$i = 0;

	foreach ($steps as $step) {
		// device type limitation
		if (isset($step['sysobjectid']) && $step['sysobjectid'] != $sysobjectid) {
			continue;
		}

		if ($step['method'] == 'get') {
			$data_spec[$i]['description'] = $step['description'];
			$data_spec[$i]['oid']         = $step['oid'];

			$data = @cacti_snmp_get($h['hostname'], $h['snmp_community'], $step['oid'],
				$h['snmp_version'], $h['snmp_username'], $h['snmp_password'],
				$h['snmp_auth_protocol'], $h['snmp_priv_passphrase'], $h['snmp_priv_protocol'],
				$h['snmp_context'], $h['snmp_port'], $h['snmp_timeout'], 3);

			if (preg_match('#' . $step['result'] . '#', $data, $matches) === 1) {
				$data_spec[$i]['value'] = $matches[0];
			} elseif ($data !== 'U') {
				$data_spec[$i]['value'] = $data . ' (cannot find specified regexp, so display all ';
			}

			$i++;
		} elseif ($step['method'] == 'walk') {
			$data_spec[$i]['description'] = $step['description'];
			$data_spec[$i]['oid']         = $step['oid'];

			$data = @cacti_snmp_walk($h['hostname'], $h['snmp_community'], $step['oid'],
				$h['snmp_version'],$h['snmp_username'], $h['snmp_password'],
				$h['snmp_auth_protocol'], $h['snmp_priv_passphrase'], $h['snmp_priv_protocol'],
				$h['snmp_context'], $h['snmp_port'], $h['snmp_timeout'], 3);

			if (cacti_sizeof($data) > 0) {
				$values = [];

				foreach ($data as $row) {
					if (preg_match('#' . $step['result'] . '#', $row['value'], $matches) === 1) {
						if (strlen($matches[0]) > 0) {
							$values[] = $matches[0];
						}
					} else {
						$values[] = $row['value'] . ' (cannot find specified regexp, so display all ';
					}
				}

				$data_spec[$i]['value'] = implode(',', $values);
			}

			$i++;
		} elseif ($step['method'] == 'table') {
			$ind_des  = explode(',', $step['table_items']);
			$oid_suff = [];
			$desc     = [];

			foreach ($ind_des as $a) {
				[$in,$d]    = explode('-', $a);
				$oid_suff[] = $in;
				$desc[]     = $d;
			}

			foreach ($oid_suff as $key => $in) {
				$data_spec[$i]['description'] = $desc[$key];
				$data_spec[$i]['oid']         = $step['oid'] . '.' . $in;

				$table_data = @cacti_snmp_walk($h['hostname'], $h['snmp_community'],
					$step['oid'] . '.' . $in, $h['snmp_version'],
					$h['snmp_username'], $h['snmp_password'], $h['snmp_auth_protocol'],
					$h['snmp_priv_passphrase'], $h['snmp_priv_protocol'],
					$h['snmp_context'], $h['snmp_port'], $h['snmp_timeout']);

				if (cacti_sizeof($table_data)) {
					$data_spec[$i]['value'] = implode(',', array_column($table_data, 'value'));
				}
				$i++;
			}
		}
	}

	return plugin_evidence_answered_queries($data_spec);
}

/**
 * Drops vendor queries that the device did not answer. Such a query has no
 * value, so it is never stored and must not take part in a comparison.
 *
 * @param array $rows Vendor query results or stored vendor rows.
 *
 * @return array The rows that carry a value, renumbered from 0.
 */
function plugin_evidence_answered_queries($rows) {
	return array_values(array_filter($rows, function ($row) {
		return isset($row['value']) && $row['value'] !== '' && $row['value'] !== 'U';
	}));
}

/**
 * Reports whether a device answers SNMP right now. A scan is only compared
 * or stored when it does, so that a failed read is not taken for a change.
 * Some devices hide parts of the system group, so any of it will do.
 *
 * @param array $h The Cacti host row.
 *
 * @return bool True if sysUpTime, sysDescr, sysObjectID or sysName could be read.
 */
function plugin_evidence_device_answers($h) {
	foreach ([3, 1, 2, 5] as $object) {
		$value = cacti_snmp_get($h['hostname'], $h['snmp_community'], '.1.3.6.1.2.1.1.' . $object . '.0',
			$h['snmp_version'], $h['snmp_username'], $h['snmp_password'],
			$h['snmp_auth_protocol'], $h['snmp_priv_passphrase'], $h['snmp_priv_protocol'],
			$h['snmp_context'], $h['snmp_port'], $h['snmp_timeout'], 3);

		if ($value !== 'U' && $value !== '') {
			return true;
		}
	}

	return false;
}

/**
 * Reads a device for the periodic scan. A first scan, and a scan that differs
 * from the stored one, is read twice.
 *
 * @param array $h The Cacti host row.
 *
 * @return array|null The keys 'data', what to compare and store, and 'stored',
 *                    the latest stored scan or null. Null when the device does
 *                    not answer before or after the read.
 */
function plugin_evidence_read_device($h) {
	if (!plugin_evidence_device_answers($h)) {
		cacti_log('Plugin evidence - no SNMP answer, device skipped (id:' . $h['id'] . ')');

		return null;
	}

	$data   = plugin_evidence_collect($h);
	$stored = plugin_evidence_last_scan($h['id']);

	if ($stored === null || in_array(true, plugin_evidence_compare($data, $stored), true)) {
		$data = plugin_evidence_confirm($data, plugin_evidence_collect($h), $stored);
	}

	foreach ($data['unstable'] ?? [] as $category => $count) {
		cacti_log(sprintf('Plugin evidence - %d %s row(s) differ between two reads and keep their stored state (id:%s)', $count, $category, $h['id']));
	}

	if (!plugin_evidence_device_answers($h)) {
		cacti_log('Plugin evidence - SNMP answers stopped during the scan, device skipped (id:' . $h['id'] . ')');

		return null;
	}

	return ['data' => $data, 'stored' => $stored];
}

/**
 * Reads everything the periodic scan records about one device.
 *
 * @param array $h The Cacti host row.
 *
 * @return array The keys 'snmp_info', 'entity', 'mac', 'ip', 'spec' and 'opt'
 *               plus 'org_id' and 'org_name' of the vendor.
 */
function plugin_evidence_collect($h) {
	$data = [
		'snmp_info' => plugin_evidence_get_snmp_info($h),
		'entity'    => plugin_evidence_get_entity_data($h),
		'mac'       => plugin_evidence_get_mac($h),
		'ip'        => plugin_evidence_get_ip($h),
		'spec'      => [],
		'opt'       => [],
		'org_id'    => 0,
		'org_name'  => ''
	];

	$org_id = plugin_evidence_find_organization($h);

	if ($org_id) {
		$h['org_id']      = $org_id;
		$data['org_id']   = $org_id;
		$data['org_name'] = (string) db_fetch_cell_prepared('SELECT organization
			FROM plugin_evidence_organization
			WHERE id = ?',
			[$org_id]);

		foreach (['spec' => 'yes', 'opt' => 'no'] as $key => $mandatory) {
			$count = db_fetch_cell_prepared('SELECT count(*) FROM plugin_evidence_specific_query
				WHERE org_id = ? AND
				mandatory = ?',
				[$org_id, $mandatory]);

			if ($count > 0) {
				$data[$key] = plugin_evidence_get_data_specific($h, $mandatory === 'no');
			}
		}
	}

	return $data;
}

/**
 * Loads the compared categories of the most recent stored scan of a device.
 * All categories are read for the same scan date, so a category that was
 * empty in that scan stays empty.
 *
 * @param int $host_id The host.id.
 *
 * @return array|null The stored 'snmp_info', 'entity', 'mac', 'ip' and 'spec'
 *                    rows, or null if the device was never scanned.
 */
function plugin_evidence_last_scan($host_id) {
	$scan_date = plugin_evidence_latest_scan_date($host_id);

	if (!$scan_date) {
		return null;
	}

	$params = [$host_id, $scan_date];

	return [
		'snmp_info' => db_fetch_assoc_prepared('SELECT sysdescr, syscontact, sysname, syslocation
			FROM plugin_evidence_snmp_info
			WHERE host_id = ? AND scan_date = ? LIMIT 1',
			$params),
		'entity' => db_fetch_assoc_prepared('SELECT `index`, descr, name, hardware_rev, firmware_rev, software_rev,
			serial_num, mfg_name, model_name, alias, asset_id, mfg_date, uuid
			FROM plugin_evidence_entity
			WHERE host_id = ? AND scan_date = ?
			ORDER BY `index`',
			$params),
		'mac' => array_column(db_fetch_assoc_prepared('SELECT mac FROM plugin_evidence_mac
			WHERE host_id = ? AND scan_date = ?
			ORDER BY mac',
			$params), 'mac'),
		'ip' => array_column(db_fetch_assoc_prepared('SELECT ip_mask FROM plugin_evidence_ip
			WHERE host_id = ? AND scan_date = ?
			ORDER BY ip_mask',
			$params), 'ip_mask'),
		'spec' => db_fetch_assoc_prepared('SELECT description, oid, value FROM plugin_evidence_vendor_specific
			WHERE host_id = ? AND mandatory = "yes" AND scan_date = ?',
			$params),
	];
}

/**
 * The date of the most recent stored scan of a device. Every stored scan has
 * a system information row.
 *
 * @param int $host_id The host.id.
 *
 * @return string The scan date, or an empty value if there is none.
 */
function plugin_evidence_latest_scan_date($host_id) {
	return db_fetch_cell_prepared('SELECT MAX(scan_date)
		FROM plugin_evidence_snmp_info
		WHERE host_id = ?',
		[$host_id]);
}

/**
 * Brings live and stored rows of one category to the same form: text is cut
 * to the column size as the database does, numbers become text and the row
 * order does not matter.
 *
 * @param string $category One of 'snmp_info', 'entity', 'mac', 'ip', 'spec'.
 * @param array  $rows     Live or stored rows.
 *
 * @return array The comparable rows.
 */
function plugin_evidence_comparable($category, $rows) {
	if ($category === 'spec') {
		$rows = plugin_evidence_answered_queries($rows);
	}

	// column sizes; all other compared columns hold 255 characters
	$limit = ['mac' => 17, 'ip' => 79, 'spec' => 65535][$category] ?? 255;
	$out   = [];

	foreach ($rows as $row) {
		if (is_array($row)) {
			$clean = [];

			foreach ($row as $key => $value) {
				$clean[$key] = mb_substr((string) $value, 0, $limit);
			}

			$out[] = $clean;
		} else {
			$out[] = (string) $row;
		}
	}

	usort($out, function ($a, $b) {
		return strcmp(serialize($a), serialize($b));
	});

	return $out;
}

/**
 * Lists the categories of a scan that differ from the stored one.
 *
 * @param array $scan   Live data from plugin_evidence_collect().
 * @param array $stored Stored data from plugin_evidence_last_scan().
 *
 * @return array<string, bool> True for each category that differs.
 */
function plugin_evidence_compare($scan, $stored) {
	$diff = [];

	foreach (['snmp_info', 'entity', 'mac', 'ip', 'spec'] as $category) {
		$diff[$category] = plugin_evidence_comparable($category, $scan[$category])
			!== plugin_evidence_comparable($category, $stored[$category]);
	}

	return $diff;
}

/**
 * Combines two reads of a device. Against a stored scan each row takes its new
 * state only when both reads agree on it; a row on which they disagree keeps
 * its stored state, so that a lost answer or a value that is different on
 * every read is not recorded, and does not hold back the other rows. Without a
 * stored scan there is nothing to keep, so the read that answered more is
 * taken for each category.
 *
 * @param array      $first  First read.
 * @param array      $second Second read.
 * @param array|null $stored Stored data from plugin_evidence_last_scan().
 *
 * @return array The data to compare and store, with the key 'unstable' holding
 *               the number of rows per category on which the reads disagreed.
 */
function plugin_evidence_confirm($first, $second, $stored) {
	$data             = $second;
	$data['unstable'] = [];

	foreach (['snmp_info', 'entity', 'mac', 'ip', 'spec', 'opt'] as $category) {
		// optional values are not compared
		if ($stored === null || $category === 'opt') {
			if (plugin_evidence_answered($first[$category]) > plugin_evidence_answered($second[$category])) {
				$data[$category] = $first[$category];
			}

			continue;
		}

		$was   = plugin_evidence_rows($category, $stored[$category]);
		$read  = plugin_evidence_rows($category, $first[$category]);
		$again = plugin_evidence_rows($category, $second[$category]);

		// a read that returned fewer rows than the other may have been cut short
		$complete = count($read) === count($again);
		$rows     = [];
		$unstable = 0;

		foreach (array_keys($again + $read + $was) as $key) {
			$a = isset($read[$key]) ? plugin_evidence_comparable($category, $read[$key]) : null;
			$b = isset($again[$key]) ? plugin_evidence_comparable($category, $again[$key]) : null;

			if ($a !== $b) {
				$unstable++;
			}

			$take = $a === $b && ($b !== null || $complete) ? $again : $was;

			if (isset($take[$key])) {
				$rows[] = $take[$key];
			}
		}

		if ($category === 'snmp_info') {
			// its only row is compared field by field
			$data[$category] = [array_merge(...$rows)];
		} else {
			$data[$category] = $rows === [] ? [] : array_merge(...$rows);
		}

		if ($unstable > 0) {
			$data['unstable'][$category] = $unstable;
		}
	}

	if ($data['org_id'] === 0) {
		$data['org_id']   = $first['org_id'];
		$data['org_name'] = $first['org_name'];
	}

	return $data;
}

/**
 * The rows of one category under the key that identifies them in two reads:
 * the field for the system information, the index for an entity, the query
 * for a vendor value and the address itself for MAC and IP addresses.
 *
 * @param string $category One of 'snmp_info', 'entity', 'mac', 'ip', 'spec'.
 * @param array  $rows     Live or stored rows.
 *
 * @return array<string, array> For each key the rows it stands for.
 */
function plugin_evidence_rows($category, $rows) {
	$keyed = [];

	if ($category === 'snmp_info') {
		foreach ($rows[0] ?? [] as $field => $value) {
			$keyed[$field] = [$field => $value];
		}

		return $keyed;
	}

	if ($category === 'spec') {
		$rows = plugin_evidence_answered_queries($rows);
	}

	foreach ($rows as $row) {
		if ($category === 'entity') {
			$key = (string) $row['index'];
		} elseif ($category === 'spec') {
			$key = $row['description'] . "\x1f" . $row['oid'];
		} else {
			$key = plugin_evidence_comparable($category, [$row])[0];
		}

		$keyed[$key][] = $row;
	}

	return $keyed;
}

/**
 * How many values of one category were answered.
 *
 * @param array $rows Rows of the category.
 *
 * @return int
 */
function plugin_evidence_answered($rows) {
	$count = 0;

	array_walk_recursive($rows, function ($value) use (&$count) {
		if ((string) $value !== '' && $value !== 'U') {
			$count++;
		}
	});

	return $count;
}

/**
 * Normalizes a MAC address string from any of several common formats
 * (Cisco dotted-quad, plain hex, hyphen- or colon-separated, with or
 * without leading zero padding on each octet) into a canonical
 * uppercase colon-separated form. Called from plugin_evidence_get_mac()
 * for each discovered MAC address.
 *
 * @param string $mac The MAC address string to normalize, in any
 *                    recognized format.
 *
 * @return string The normalized 'XX:XX:XX:XX:XX:XX' uppercase MAC
 *                address, or the original (trimmed) input unchanged if
 *                its format is not recognized.
 */
function plugin_evidence_normalize_mac($mac) {
	$mac = trim($mac);

	if (preg_match('/^([a-fA-F0-9]{4}\.){2}[a-fA-F0-9]{4}$/', $mac)) { // 1234.5678.abcd
		$mac     = str_replace('.','', $mac);
		$tmp_mac = str_split($mac, 2);
		$mac     = implode(':', $tmp_mac);

		return strtoupper($mac);
	}

	if (preg_match('/^[a-fA-F0-9]{12}$/', $mac)) { // 12345678abcd
		$tmp_mac = str_split($mac, 2);
		$mac     = implode(':', $tmp_mac);

		return strtoupper($mac);
	}

	if (preg_match('/^[a-fA-F0-9]{11}$/', $mac)) { // 0345678abcd
		$tmp_mac = str_split('0' . $mac, 2);
		$mac     = implode(':', $tmp_mac);

		return strtoupper($mac);
	}

	if (preg_match('/^([a-fA-F0-9]{2}\-){5}[a-fA-F0-9]{2}$/', $mac)) { // 12-34-56-78-ab-cd
		$mac = str_replace('-', ':', $mac);

		return strtoupper($mac);
	}

	if (preg_match('/^([a-fA-F0-9]{1,2}\-){5}[a-fA-F0-9]{1,2}$/', $mac)) { // 0-34-0-78-ab-cd
		$words = explode('-', $mac);

		foreach ($words as $word) {
			if (strlen($word) == 1) {
				$tmp_mac[] = '0' . $word;
			} else {
				$tmp_mac[] = $word;
			}
		}

		return strtoupper(implode(':', $tmp_mac));
	}

	if (preg_match('/^([a-fA-F0-9]{2}:){5}[a-fA-F0-9]{2}$/', $mac)) { // 12:34:56:78:ab:cd
		return strtoupper($mac);
	}

	if (preg_match('/^([a-fA-F0-9]{1,2}:){5}[a-fA-F0-9]{1,2}$/', $mac)) { // 0:34:0:78:ab:cd
		$tmp_mac = [];
		$words   = explode(':', $mac);

		foreach ($words as $word) {
			if (strlen($word) == 1) {
				$tmp_mac[] = '0' . $word;
			} else {
				$tmp_mac[] = $word;
			}
		}

		return strtoupper(implode(':', $tmp_mac));
	} else {
		cacti_log('Unknown MAC address format "' . $mac . '"');

		return ($mac);
	}
}

/**
 * return all (snmp_info, entity, mac, ip, vendor specific and vendor optional) information
 * scan_date is index
 *
 * Retrieves a device's stored evidence history (SNMP system info,
 * Entity MIB data, MAC addresses, IP addresses, mandatory and optional
 * vendor-specific data), grouped by scan date, for either only the most
 * recent scan, all history, or a specific date. Called from
 * evidence_show_host_data() to fetch previously recorded evidence for
 * display/comparison.
 *
 * @param int        $host_id   The host.id to retrieve evidence history
 *                              for.
 * @param int|string $scan_date The scan date to retrieve: -2 for only
 *                              the most recent scan, -1 for all
 *                              history, or a specific 'Y-m-d' date
 *                              string.
 *
 * @return array An associative array with 'dates' (all distinct scan
 *               dates found) and per-category keys ('snmp_info',
 *               'entity', 'mac', 'ip', 'spec', 'opt'), each keyed by
 *               scan date.
 */
function plugin_evidence_history($host_id, $scan_date) {
	$out = [];

	$sql_order = 'scan_date DESC';

	if ($scan_date == -2) { // only last
		$sql_where = 'host_id = ? AND scan_date = ?';
		$sql_param = [$host_id, plugin_evidence_latest_scan_date($host_id)];
	} elseif ($scan_date == -1) { // all record
		$sql_where = 'host_id = ?';
		$sql_param = [$host_id];
	} else { // specific date
		$sql_where = 'host_id = ? AND date(scan_date) = ?';
		$sql_param = [$host_id, $scan_date];
	}

	$data = db_fetch_assoc_prepared('SELECT *
		FROM plugin_evidence_snmp_info
		WHERE ' . $sql_where .
		' ORDER BY ' . $sql_order,
		$sql_param);

	if (cacti_sizeof($data)) {
		foreach ($data as $row) {
			$tmp_date = $row['scan_date'];
			unset($row['scan_date'], $row['host_id']);
			$out['snmp_info'][$tmp_date][] = $row;
			$out['dates'][]                = $tmp_date;
		}
	}

	$data = db_fetch_assoc_prepared('SELECT *
		FROM plugin_evidence_entity
		WHERE ' . $sql_where .
		' ORDER BY ' . $sql_order . ', `index`',
		$sql_param);

	if (cacti_sizeof($data)) {
		foreach ($data as $row) {
			$tmp_date = $row['scan_date'];
			unset($row['scan_date'], $row['host_id'], $row['organization_id'], $row['organization_name']);
			$out['entity'][$tmp_date][] = $row;
			$out['dates'][]             = $tmp_date;
		}
	}

	$data = db_fetch_assoc_prepared('SELECT *
		FROM plugin_evidence_mac
		WHERE ' . $sql_where .
		' ORDER BY ' . $sql_order,
		$sql_param);

	if (cacti_sizeof($data)) {
		foreach ($data as $row) {
			$tmp_date = $row['scan_date'];
			unset($row['scan_date'], $row['host_id']);
			$out['mac'][$tmp_date][] = $row['mac'];
			$out['dates'][]          = $tmp_date;
		}
	}

	$data = db_fetch_assoc_prepared('SELECT *
		FROM plugin_evidence_ip
		WHERE ' . $sql_where .
		' ORDER BY ' . $sql_order,
		$sql_param);

	if (cacti_sizeof($data)) {
		foreach ($data as $row) {
			$tmp_date = $row['scan_date'];
			unset($row['scan_date'], $row['host_id']);
			$out['ip'][$tmp_date][] = $row['ip_mask'];
			$out['dates'][]         = $tmp_date;
		}
	}

	$data = db_fetch_assoc_prepared('SELECT *
		FROM plugin_evidence_vendor_specific
		WHERE ' . $sql_where .
		' AND mandatory = "yes"' .
		' ORDER BY ' . $sql_order,
		$sql_param);

	if (cacti_sizeof($data)) {
		foreach ($data as $row) {
			$tmp_date = $row['scan_date'];
			unset($row['scan_date'], $row['host_id'], $row['sysobjectid'], $row['mandatory']);
			$out['spec'][$tmp_date][] = $row;
			$out['dates'][]           = $tmp_date;
		}
	}

	$data = db_fetch_assoc_prepared('SELECT *
		FROM plugin_evidence_vendor_specific
		WHERE ' . $sql_where .
		' AND mandatory = "no"' .
		' ORDER BY ' . $sql_order,
		$sql_param);

	if (cacti_sizeof($data)) {
		foreach ($data as $row) {
			$tmp_date = $row['scan_date'];
			unset($row['scan_date'], $row['host_id'], $row['sysobjectid'], $row['mandatory']);
			$out['opt'][$tmp_date][] = $row;
			$out['dates'][]          = $tmp_date;
		}
	}

	return $out;
}

/**
 * Searches all of this plugin's collected evidence tables (SNMP system
 * info, Entity MIB fields, MAC/IP addresses, vendor-specific data) for a
 * submitted free-text pattern, printing per-category grouped links to
 * each matching device's evidence detail view. Invoked from
 * evidence_tab.php's evidence_find() when a search term is submitted.
 *
 * @return bool|void False (with a message printed) if history storage
 *                   is disabled; otherwise outputs the search results
 *                   HTML directly and returns nothing.
 *
 * @global array $config    Cacti global configuration array; used to
 *                          build result links.
 * @global array $datatypes Map of evidence datatype keys to their
 *                          display labels, used as section headings for
 *                          the results.
 */
function plugin_evidence_find() {
	global $config, $datatypes;

	if (read_config_option('evidence_records') == 0) {
		print __('Store history is not allowed. Nothing to do.', 'evidence');

		return false;
	}

	$f = trim((string) get_filter_request_var('find_text', FILTER_VALIDATE_REGEXP, ['options' => ['regexp' => '/^([a-zA-Z0-9_\-\.:\+ ]+)$/']]));

	$rlike = function ($columns) use ($f) {
		return [
			'(' . implode(' OR ', array_map(fn ($column) => $column . ' RLIKE ?', $columns)) . ')',
			array_fill(0, count($columns), $f)
		];
	};

	[$sql_where, $params] = $rlike(['sysdescr', 'syscontact', 'sysname', 'syslocation']);

	$data = db_fetch_assoc_prepared('SELECT host_id, MIN(scan_date) AS scan_date, COUNT(*) AS record_count
		FROM plugin_evidence_snmp_info
		WHERE ' . $sql_where . '
		GROUP BY host_id',
		$params);

	print '<div class="paragraph_info">';
	print '<br/><span class="bold">' . $datatypes['info'] . '</span><br/>';

	plugin_evidence_display_paragraph($data);

	print '</div>';

	[$sql_where, $params] = $rlike(['descr', 'name', 'hardware_rev', 'firmware_rev', 'software_rev', 'serial_num',
		'mfg_date', 'model_name', 'alias', 'asset_id', 'uuid']);

	$data = db_fetch_assoc_prepared('SELECT host_id, MIN(scan_date) AS scan_date, COUNT(*) AS record_count
		FROM plugin_evidence_entity
		WHERE ' . $sql_where . '
		GROUP BY host_id',
		$params);

	print '<div class="paragraph_entity">';
	print '<br/><span class="bold">' . $datatypes['entity'] . '</span><br/>';

	plugin_evidence_display_paragraph($data);

	print '</div>';

	$data = db_fetch_assoc_prepared('SELECT host_id, MIN(scan_date) AS scan_date, COUNT(*) AS record_count
		FROM plugin_evidence_mac
		WHERE mac RLIKE ?
		GROUP BY host_id',
		[$f]);

	print '<div class="paragraph_mac">';
	print '<br/><span class="bold">' . $datatypes['mac'] . '</span><br/>';

	plugin_evidence_display_paragraph($data);

	print '</div>';

	$data = db_fetch_assoc_prepared('SELECT host_id, MIN(scan_date) AS scan_date, COUNT(*) AS record_count
		FROM plugin_evidence_ip
		WHERE ip_mask RLIKE ?
		GROUP BY host_id',
		[$f]);

	print '<div class="paragraph_ip">';
	print '<br/><span class="bold">' . $datatypes['ip'] . '</span><br/>';

	plugin_evidence_display_paragraph($data);

	print '</div>';

	[$sql_where, $params] = $rlike(['oid', 'description', 'value']);

	// Keep vendor search matches separate so each checkbox controls its export.
	foreach (['spec' => 'yes', 'opt' => 'no'] as $type => $mandatory) {
		$data = db_fetch_assoc_prepared('SELECT host_id, MIN(scan_date) AS scan_date, COUNT(*) AS record_count
			FROM plugin_evidence_vendor_specific
			WHERE ' . $sql_where . '
			AND mandatory = ?
			GROUP BY host_id',
			array_merge($params, [$mandatory]));

		print '<div class="paragraph_' . $type . '">';
		print '<br/><span class="bold">' . $datatypes[$type] . '</span><br/>';

		plugin_evidence_display_paragraph($data);

		print '</div>';
	}

}

// query for actual data

/**
 * Performs a full live SNMP evidence scan of a single device: system
 * info, Entity MIB data, MAC/IP addresses, and (once the device's vendor
 * is identified) its mandatory and optional vendor-specific data-query
 * results. Called from poller_evidence.php's main flow for each device
 * being scanned, and from plugin_evidence_host_edit_bottom() to preview
 * a device's current evidence on its edit page.
 *
 * @param array $host The Cacti host row to scan, providing SNMP
 *                    connection settings.
 *
 * @return array The collected evidence data: 'snmp_info', 'entity',
 *               'mac', 'ip', 'org_id', and (when a vendor is
 *               identified and has data-query definitions) 'org_name',
 *               'spec', and 'opt'.
 */
function plugin_evidence_actual_data($host) {
	$out = [];

	$out['snmp_info'] = plugin_evidence_get_snmp_info($host);
	$out['entity']    = plugin_evidence_get_entity_data($host);
	$out['mac']       = plugin_evidence_get_mac($host);
	$out['ip']        = plugin_evidence_get_ip($host);
	$org_id           = plugin_evidence_find_organization($host);
	$out['org_id']    = $org_id;

	if ($org_id) { // we know vendor so we can try vendor specific query
		$org_name = db_fetch_cell_prepared('SELECT organization
			FROM plugin_evidence_organization
			WHERE id = ?',
			[$org_id]);

		$out['org_name'] = $org_name;
		$host['org_id']  = $org_id;

		$count = db_fetch_cell_prepared('SELECT count(*) FROM plugin_evidence_specific_query
			WHERE org_id = ? AND
			mandatory = "yes"',
			[$org_id]);

		if ($count > 0) {
			$data_spec   = plugin_evidence_get_data_specific($host, false);
			$data_spec_x = [];

			foreach ($data_spec as $key => $val) {
				$data_spec_x[$key]['description'] = $val['description'];
				$data_spec_x[$key]['oid']         = $val['oid'];

				if (isset($val['value']) && is_array($val['value'])) {
					$data_spec_x[$key]['value'][] = $val['value'];
				} else {
					if (isset($val['value'])) {
						$data_spec_x[$key]['value'] = $val['value'];
					} else {
						$data_spec_x[$key]['value'] = 'Data error #1';
					}
				}
			}

			$out['spec'] = $data_spec_x;
		}

		$count = db_fetch_cell_prepared('SELECT count(*) FROM plugin_evidence_specific_query
			WHERE org_id = ? AND
			mandatory = "no"',
			[$org_id]);

		if ($count > 0) {
			$data_opt   = plugin_evidence_get_data_specific($host, true);
			$data_opt_x = [];

			foreach ($data_opt as $key => $val) {
				$data_opt_x[$key]['description'] = $val['description'];
				$data_opt_x[$key]['oid']         = $val['oid'];

				if (isset($val['value']) && is_array($val['value'])) {
					$data_opt_x[$key]['value'][] = $val['value'];
				} else {
					if (isset($val['value'])) {
						$data_opt_x[$key]['value'] = $val['value'];
					}
				}
			}

			$out['opt'] = $data_opt_x;
		}
	}

	return $out;
}

/**
 * The latest scheduled clock time that is not after a given moment. Slots are
 * local clock times, the base time plus multiples of the frequency within a
 * day, so they keep the same time of day across daylight saving changes.
 *
 * @param int $moment Unix time.
 * @param int $hour   Hour of the base time.
 * @param int $minute Minute of the base time.
 * @param int $hours  Frequency in hours; a day or more gives one slot a day.
 *
 * @return int The slot as Unix time.
 */
function plugin_evidence_schedule_slot($moment, $hour, $minute, $hours) {
	$step = max(1, min(24, (int) $hours));
	$slot = 0;

	foreach ([-1, 0] as $offset) {
		for ($h = $hour % $step; $h < 24; $h += $step) {
			$time = (int) mktime($h, $minute, 0, (int) date('n', $moment),
				(int) date('j', $moment) + $offset, (int) date('Y', $moment));

			if ($time <= $moment) {
				$slot = max($slot, $time);
			}
		}
	}

	return $slot;
}

/**
 * Determines whether it is time for a new periodic evidence scan to run.
 * A scan runs once for each scheduled time, on the first poller cycle at or
 * after it, and the time of the run is then recorded. Called from
 * plugin_evidence_poller_bottom() once per poller cycle.
 *
 * Scheduled times before this function first ran are not caught up, so that
 * installing or upgrading the plugin does not start a scan by itself.
 *
 * @param int|null $now Unix time to evaluate; the current time by default.
 *
 * @return bool True if a scan should run now (and the last-run time has
 *              been updated accordingly), false otherwise.
 */
function plugin_evidence_time_to_run($now = null) {
	$now       = $now ?? time();
	$lastrun   = (int) read_config_option('plugin_evidence_lastrun');
	$from      = (int) read_config_option('plugin_evidence_schedule_from');
	$frequency = (int) read_config_option('evidence_frequency');

	if ($from === 0) {
		$from = $now;
		set_config_option('plugin_evidence_schedule_from', $from);
	}

	if ($frequency <= 0) {
		return false;
	}

	// only the clock time is read, so a date that skips this hour cannot shift it
	$base = date_parse((string) read_config_option('evidence_base_time'));

	if ($base['error_count'] > 0 || $base['hour'] === false) {
		cacti_log('WARNING: the base time cannot be read, using midnight', false, 'EVIDENCE');
		$base = ['hour' => 0, 'minute' => 0];
	}

	$slot = plugin_evidence_schedule_slot($now, $base['hour'], (int) $base['minute'], $frequency);
	$due  = $slot >= $from;

	if ($due && $lastrun > 0) {
		// releases before the schedule marker could start up to 300 seconds early
		$early = $lastrun < $from ? 300 : 0;
		$done  = plugin_evidence_schedule_slot($lastrun + $early, $base['hour'], (int) $base['minute'], $frequency);

		if ($frequency > 24) {
			$next = (int) strtotime('+' . intdiv($frequency, 24) . ' days', $done);
			$due  = date('Y-m-d', $next) <= date('Y-m-d', $slot);
		} else {
			$due = $done < $slot;
		}
	}

	cacti_log(sprintf('Last Run: %s, Frequency: %s hours, Scheduled: %s, %s',
		date('Y-m-d H:i:s', $lastrun), $frequency, date('Y-m-d H:i:s', $slot),
		$due ? 'time to run' : 'not time to run'), false, 'EVIDENCE', POLLER_VERBOSITY_HIGH);

	if ($due) {
		set_config_option('plugin_evidence_lastrun', $now);
	}

	return $due;
}

/**
 * show data in evidence tab
 *
 * Renders a single device's evidence data on the Evidence tab: header
 * with device identity, a link to also show live/actual data, then
 * either the historical evidence (from plugin_evidence_history()) and/
 * or a live SNMP scan's results (via plugin_evidence_actual_data())
 * when requested, rendering both inline (grouped and formatted per
 * data type/date), applying the current user's per-datatype and
 * expand-dates display preferences. Called from evidence_tab.php's
 * evidence_find() for each matching host.
 *
 * @param int    $host_id   The host.id whose evidence data to display.
 * @param string $scan_date The scan date filter: -2 for only the most
 *                          recent scan, -1 for all history, or a
 *                          specific 'Y-m-d' date string.
 *
 * @return void Outputs the evidence data HTML directly.
 *
 * @global array $config   Cacti global configuration array; used to
 *                         build result links.
 * @global array $entities Reserved/declared for parity with other
 *                         functions in this file; not used directly
 *                         here.
 */
function evidence_show_host_data($host_id, $scan_date) {
	global $config, $entities;

	$allowed_lookup = plugin_evidence_allowed_lookup();

	if (!isset($allowed_lookup[(int) $host_id])) {
		return;
	}

	$evidence_records       = read_config_option('evidence_records');
	$evidence_frequency     = read_config_option('evidence_frequency');
	$data_compare_snmp_info = [];
	$data_compare_entity    = [];
	$data_compare_mac       = [];
	$data_compare_ip        = [];
	$data_compare_spec      = [];
	$latest                 = true;
	$act_date               = '';

	$host = db_fetch_row_prepared('SELECT host.*, host_template.name as `template_name`
		FROM host
		LEFT JOIN host_template
		ON host.host_template_id = host_template.id
		WHERE host.id = ?',
		[$host_id]);

	$host = is_array($host) ? $host : [];

	// Load history once for both the device summary and the detailed listing.
	$history_data = ($evidence_records > 0 || get_filter_request_var('actual'))
		? plugin_evidence_history($host_id, $scan_date) : [];
	$record_count = 0;

	foreach (['snmp_info', 'entity', 'mac', 'ip', 'spec', 'opt'] as $type) {
		foreach ($history_data[$type] ?? [] as $records) {
			$record_count += count($records);
		}
	}

	print '<h3>' . html_escape($host['description'] ?? '') . ' (' . html_escape($host['hostname'] ?? '') . ', ' . html_escape($host['template_name'] ?? '') . ') — ' .
		__('ID: %d, stored records: %d', (int) $host_id, $record_count, 'evidence') . '</h3>';

	if (!get_filter_request_var('actual')) {
		print '<a href="' . $config['url_path'] . 'plugins/evidence/evidence_tab.php?' .
			'host_id=' . (int) $host_id .
			'&template_id=' . (int) get_filter_request_var('template_id') .
			'&scan_date=' . urlencode((string) $scan_date) .
			'&actual=1&action=find">' . __('Also show actual data', 'evidence') . '</a>';
		print '<br/>';
	} else {  // show actual data
		$data = plugin_evidence_actual_data($host);

		if (isset($data['org_name'])) {
			print html_escape($data['org_name']);
		}

		if (isset($data['org_id'])) {
			print ' (' . __('ID ORG', 'evidence') . ': ' . html_escape($data['org_id']) . ')' . '<br/>';
		}

		// prepare actual data
		$act_date = date('Y-m-d H:i:s');
		$act_data = [];

		foreach (['snmp_info', 'entity', 'mac', 'ip', 'spec', 'opt'] as $type) {
			if (isset($data[$type])) {
				$act_data[$type][$act_date] = $data[$type];
			}
		}
	}

	print '<dl>';

	if ($evidence_records > 0 || get_filter_request_var('actual')) {
		$data = $history_data;

		if (get_filter_request_var('actual')) {
			// A device without stored history still shows its live scan.
			foreach ($act_data as $type => $records) {
				$data[$type] = ($data[$type] ?? []) + $records;
			}

			$data['dates'] = $data['dates'] ?? [];
			array_unshift($data['dates'], $act_date);
		}

		if (!isset($data['dates'])) {
			print __('No older data yet', 'evidence');

			return;
		} else {
			$dates = array_unique($data['dates']);
			rsort($dates, SORT_STRING);

			foreach ($dates as $date) {
				$change = false;
				$where  = '';

				// some date selected, skip others
				if (!get_filter_request_var('actual') && $scan_date != -1 && $scan_date != -2 && $scan_date != substr($date, 0, 10)) {
					continue;
				}

				if (cacti_sizeof($data_compare_snmp_info) || cacti_sizeof($data_compare_entity) ||
					cacti_sizeof($data_compare_mac) || cacti_sizeof($data_compare_ip) ||
					cacti_sizeof($data_compare_spec)) {
					if (isset($data['snmp_info'][$date]) && cacti_sizeof($data['snmp_info'][$date])) {
						sort($data['snmp_info'][$date]);
					}

					if (isset($data['entity'][$date]) && cacti_sizeof($data['entity'][$date])) {
						foreach ($data['entity'][$date] as &$row) {
						}
					}

					if (isset($data['mac'][$date]) && cacti_sizeof($data['mac'][$date])) {
						sort($data_compare_mac);
						sort($data['mac'][$date]);
					}

					if (isset($data['ip'][$date]) && cacti_sizeof($data['ip'][$date])) {
						sort($data_compare_ip);
						sort($data['ip'][$date]);
					}

					if (cacti_sizeof($data_compare_snmp_info) > 0 && isset($data['snmp_info'][$date]) && $data_compare_snmp_info != $data['snmp_info'][$date]) {
						$change = true;
						$where .= __('SNMP info', 'evidence') . '<i class="fas fa-long-arrow-alt-up"></i>';
					}

					if (cacti_sizeof($data_compare_entity) > 0 && isset($data['entity'][$date]) && $data_compare_entity != $data['entity'][$date]) {
						$change = true;
						$where .= __('Entity', 'evidence') . '<i class="fas fa-long-arrow-alt-up"></i>';
					}

					if (cacti_sizeof($data_compare_mac) > 0 && isset($data['mac'][$date]) && $data_compare_mac != $data['mac'][$date]) {
						$change = true;
						$where .= __('MAC addresses', 'evidence') . '<i class="fas fa-long-arrow-alt-up"></i>';
					}

					if (cacti_sizeof($data_compare_ip) > 0 && isset($data['ip'][$date]) && $data_compare_ip != $data['ip'][$date]) {
						$change = true;
						$where .= __('IP addresses', 'evidence') . '<i class="fas fa-long-arrow-alt-up"></i>';
					}

					if (cacti_sizeof($data_compare_spec) > 0 && isset($data['spec'][$date]) && $data_compare_spec != $data['spec'][$date]) {
						$change = true;
						$where .= __('Vendor specific', 'evidence') . '<i class="fas fa-long-arrow-alt-up"></i>';
					}
				}

				if ($latest) {
					$lclass = 'latest';
					$latest = false;
				} else {
					$lclass = '';
				}

				$date_record_count = 0;
				foreach (['snmp_info', 'entity', 'mac', 'ip', 'spec', 'opt'] as $type) {
					$date_record_count += count($data[$type][$date] ?? []);
				}
				$date_count_label = ' (' . __('Records: %d', $date_record_count, 'evidence') . ')';

				$act = $date == $act_date ? __('Actual data', 'evidence') : '';

				if ($change) {
					print '<dt><span class="bold drillDown ' . $lclass . '">' . html_escape($date) . $date_count_label . ' ' . __('Changed', 'evidence') . ' - ' . $where . ' ' . $act . '</span></dt>';
				} else {
					print '<dt><span class="bold drillDown ' . $lclass . '">' . html_escape($date) . $date_count_label . ' ' . $act . '</span></dt>';
				}
				print '<dd>';

				if (isset($data['snmp_info'][$date])) {
					$count                  = 0;
					$data_compare_snmp_info = $data['snmp_info'][$date];

					print '<div class="paragraph_info" style="display:' . (read_user_setting('evidence_display_info', true) ? 'block' : 'none') . '">';
					print '<span class="bold">' . __('SNMP information', 'evidence') . ':</span><br/>';
					print '<table class="cactiTable"><tr><td>';

					foreach ($data['snmp_info'][$date] as $key => $value) {
						foreach ((is_array($value) ? $value : [$key => $value]) as $xkey => $xvalue) {
							print html_escape($xkey) . ': ' . plugin_evidence_html($xvalue) . '<br/>';
						}
					}
					print '</td></tr></table>';
					print '<br/><br/>';
					print '</div>';
				} else {
					$data_compare_snmp_info = [];
				}

				if (isset($data['entity'][$date])) {
					print '<div class="paragraph_entity" style="display:' . (read_user_setting('evidence_display_entity', true) ? 'block' : 'none') . '">';
					print '<span class="bold">' . __('Entity MIB', 'evidence') . ':</span><br/>';

					$data_compare_entity = $data['entity'][$date];

					foreach ($data['entity'][$date] as $entity) {
						foreach ($entity as $key => $value) {
							if ($value != '') {
								print html_escape($key) . ': ' . html_escape($value) . ' | ';
							}
						}

						print '<br/>';
					}
					print '<br/><br/>';
					print '</div>';
				} else {
					$data_compare_entity = [];
				}

				if (isset($data['mac'][$date])) {
					$count = 0;

					$data_compare_mac = $data['mac'][$date];

					print '<div class="paragraph_mac" style="display:' . (read_user_setting('evidence_display_mac', true) ? 'block' : 'none') . '">';
					print '<span class="bold">' . __('MAC addresses', 'evidence') . ':</span><br/>';
					print '<table class="cactiTable"><tr>';

					foreach ($data['mac'][$date] as $mac) {
						print '<td>' . html_escape($mac) . '</td>';
						$count++;

						if ($count > 5) {
							$count = 0;
							print '</tr><tr>';
						}
					}
					print '</tr></table>';
					print '<br/><br/>';
					print '</div>';
				} else {
					$data_compare_mac = [];
				}

				if (isset($data['ip'][$date])) {
					$count = 0;

					$data_compare_ip = $data['ip'][$date];

					print '<div class="paragraph_ip" style="display:' . (read_user_setting('evidence_display_ip', true) ? 'block' : 'none') . '">';
					print '<span class="bold">' . __('IP addresses', 'evidence') . ':</span><br/>';
					print '<table class="cactiTable"><tr>';

					foreach ($data['ip'][$date] as $ip) {
						print '<td>' . html_escape($ip) . '</td>';
						$count++;

						if ($count > 5) {
							$count = 0;
							print '</tr><tr>';
						}
					}
					print '</tr></table>';
					print '<br/><br/>';
					print '</div>';
				} else {
					$data_compare_ip = [];
				}

				if (isset($data['spec'][$date])) {
					$data_compare_spec = $data['spec'][$date];

					print '<div class="paragraph_spec" style="display:' . (read_user_setting('evidence_display_spec', true) ? 'block' : 'none') . '">';
					print '<span class="bold">' . __('Vendor specific information', 'evidence') . ':</span><br/>';

					foreach ($data['spec'][$date] as $spec) {
						print html_escape($spec['description']) . ': ';
						print display_tooltip(html_escape('OID: ' . $spec['oid']));
						print plugin_evidence_html($spec['value']);

						print '<br/>';
					}
					print '<br/><br/>';
					print '</div>';
				} else {
					$data_compare_spec = [];
				}

				if (isset($data['opt'][$date])) {
					print '<div class="paragraph_opt" style="display:' . (read_user_setting('evidence_display_opt', true) ? 'block' : 'none') . '">';
					print '<span class="bold">' . __('Vendor optional information', 'evidence') . ':</span><br/>';

					foreach ($data['opt'][$date] as $opt) {
						print html_escape($opt['description']) . ': ';
						print display_tooltip(html_escape('OID: ' . $opt['oid']));
						print plugin_evidence_html($opt['value']);

						print '<br/>';
					}
					print '<br/><br/>';
					print '</div>';
				}
				print '</dd>';
			}
		}
	} else {
		print __('History data store disabled', 'evidence');
	}
	print '</dl>';
}

// show actual data for device on host edit page

/**
 * show actual data for device on host edit page
 *
 * Renders a live-scanned device's evidence data (system info, Entity
 * MIB entries capped to the first 3 with a 'show more' link, MAC/IP
 * addresses, mandatory and optional vendor-specific data) in a compact
 * form suitable for embedding on the device edit page. Called from
 * plugin_evidence_host_edit_bottom() to preview a device's current
 * evidence.
 *
 * @param array $data    The evidence data as returned by
 *                       plugin_evidence_actual_data().
 * @param int   $host_id The host.id being displayed, used to build the
 *                       'show full listing' link.
 *
 * @return void Outputs the evidence data HTML directly.
 *
 * @global array $config    Cacti global configuration array; used to
 *                          locate include/arrays.php and build result
 *                          links.
 * @global array $datatypes Map of evidence datatype keys to their
 *                          display labels, used as section headings.
 */
function evidence_show_host_info($data, $host_id) {
	global $config, $datatypes;

	include_once($config['base_path'] . '/plugins/evidence/includes/arrays.php');

	$short = false;

	if (isset($data['org_name'])) {
		print html_escape($data['org_name']);
	}

	if (isset($data['org_id'])) {
		print ' (' . html_escape($data['org_id']) . ')';
	}

	if (isset($data['snmp_info'])) {
		print '<br/><br/><span class="bold">' . $datatypes['info'] . ':</span><br/>';

		print '<table class="cactiTable"><tr class="top">';

		foreach ($data['snmp_info'][0] as $key => $value) {
			print '<tr><td>' . html_escape(preg_replace('/[^[:print:]\r\n]/', '', $key)) . ':</td><td> ' . html_escape(preg_replace('/[^[:print:]\r\n]/', '', (string) $value)) . '</td></tr>';
		}
		print '</table>';
	}

	if (isset($data['entity'])) {
		print '<br/><br/><span class="bold">' . $datatypes['entity'] . ':</span><br/>';

		if (cacti_sizeof($data['entity']) > 4) {
			$data['entity'] = array_slice($data['entity'], 0, 3);
			$short          = true;
		}

		print '<table class="cactiTable"><tr class="top">';

		foreach ($data['entity'] as $row) {
			print '<td>';

			foreach ($row as $key => $value) {
				if ($value != '') {
					print html_escape($key) . ': ' . html_escape($value) . '<br/>';
				}
			}
			print '</td>';
		}
		print '</tr></table>';

		if ($short) {
			print '<a href="' . $config['url_path'] . 'plugins/evidence/evidence_tab.php?host_id=' . (int) $host_id .
			'&action=find&template_id=-1&scan_date=-2">' .
			__('Show only first 3 items, for the full listing click here', 'evidence') . '</a><br/>';
		}
	}

	if (isset($data['mac'])) {
		$count = 0;
		print '<br/><span class="bold">' . $datatypes['mac'] . ':</span><br/>';
		print '<table class="cactiTable"><tr>';

		foreach ($data['mac'] as $mac) {
			print '<td>' . html_escape($mac) . '</td>';
			$count++;

			if ($count > 4) {
				$count = 0;
				print '</tr><tr>';
			}
		}
		print '</tr></table>';
	}

	if (isset($data['ip'])) {
		$count = 0;
		print '<br/><span class="bold">' . $datatypes['ip'] . ':</span><br/>';
		print '<table class="cactiTable"><tr>';

		foreach ($data['ip'] as $ip) {
			print '<td>' . html_escape($ip) . '</td>';
			$count++;

			if ($count > 4) {
				$count = 0;
				print '</tr><tr>';
			}
		}
		print '</tr></table>';
	}

	if (isset($data['spec'])) {
		print '<br/><span class="bold">' . $datatypes['spec'] . ':</span><br/>';

		foreach ($data['spec'] as $row) {
			print html_escape($row['description']) . ': ';
			print display_tooltip(html_escape('OID: ' . $row['oid']));
			print plugin_evidence_html($row['value']) . '<br/>';
		}
	}

	if (isset($data['opt'])) {
		print '<br/><span class="bold">' . $datatypes['opt'] . ':</span><br/>';

		foreach ($data['opt'] as $row) {
			print html_escape($row['description']) . ': ';
			print display_tooltip(html_escape('OID: ' . $row['oid']));
			print plugin_evidence_html($row['value']) . '<br/>';
		}
	}
}

/**
 * Escapes an evidence value for HTML output. Nested vendor-specific values
 * are flattened and joined, because SNMP walks return arrays of rows.
 *
 * @param mixed  $value The value to escape.
 * @param string $glue  Separator placed between flattened values.
 *
 * @return string The escaped value.
 */
function plugin_evidence_html($value, $glue = ', ') {
	if (is_array($value)) {
		$values = [];

		array_walk_recursive($value, function ($entry) use (&$values) {
			$values[] = (string) $entry;
		});

		$value = implode($glue, $values);
	}

	return html_escape((string) $value);
}

/**
 * Renders an array of associative sub-arrays as an HTML table, wrapping
 * to a new row after the configured number of columns. Called several
 * times from poller_evidence.php when composing change-notification
 * messages (rendering the actual/older SNMP info, entity, MAC, IP, and
 * vendor-specific data sections).
 *
 * @param array $array   The array of associative sub-arrays to render;
 *                       each key/value pair becomes one 'key = value'
 *                       table cell.
 * @param int   $columns The number of cells to place per row before
 *                       wrapping; defaults to 1.
 *
 * @return string The generated HTML table markup.
 */
function plugin_evidence_array_to_table($array, $columns = 1) {
	$output = '';
	$col    = 0;

	if (cacti_sizeof($array)) {
		$output .= '<table>';
		$output .= '<tr>';

		foreach ($array as $item) {
			if (is_array($item)) {
				foreach ($item as $key => $value) {
					$output .= '<td>' . plugin_evidence_html($key) . ' = ' . plugin_evidence_html($value) . '</td>';
					$col++;

					if ($col >= $columns) {
						$output .= '</tr><tr>';
						$col = 0;
					}
				}
			} else {
				$output .= '<td>' . plugin_evidence_html($item) . '</td>';
			}

			$col++;

			if ($col >= $columns) {
				$output .= '</tr><tr>';
				$col = 0;
			}
		}
		$output .= '</table>';
	}

	return $output;
}

/**
 * Display data
 *
 * @param array $array   The array of associative sub-arrays to render;
 *
 * @return void
 *
 * @global array $config Cacti global configuration array; used to
 *                       resolve the PHP binary and this plugin's poller
 *                       script path.
 */

function plugin_evidence_display_paragraph($data) {
	global $config;

	// db_fetch_assoc*() returns false when the query fails, for example when
	// the RLIKE search text is not a valid regular expression ('+++').
	if (!is_array($data)) {
		$data = [];
	}

	$allowed_lookup = plugin_evidence_allowed_lookup();

	$data = array_filter($data, static fn ($row) => isset($row['host_id']) && isset($allowed_lookup[(int) $row['host_id']]));

	if (cacti_sizeof($data)) {
		foreach ($data as $row) {
			$desc = db_fetch_cell_prepared('SELECT description FROM host WHERE id = ?', [$row['host_id']]);

			print '<a href="' . html_escape($config['url_path'] . 'plugins/evidence/evidence_tab.php?action=find&scan_date=' .
			urlencode(substr((string) $row['scan_date'], 0, 10)) . '&host_id=' . (int) $row['host_id']) . '">' . html_escape((string) $desc) .
			'</a> (' . html_escape((string) $row['scan_date']) . '), ' .
				__('ID: %d, found in %d records', (int) $row['host_id'], (int) $row['record_count'], 'evidence') . '<br/>';
		}
	} else {
		print __('Not found', 'evidence') . '<br/>';
	}

}

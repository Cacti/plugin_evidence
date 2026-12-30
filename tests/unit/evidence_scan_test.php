<?php

/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Behaviour of the periodic scan helpers: unanswered vendor queries, a
 * failed read compared with stored data, and the "latest scan" listing.
 */

require_once dirname(__DIR__) . '/bootstrap-unit.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';

beforeEach(function () {
	evidence_test_reset_db_mocks();
	unset($GLOBALS['__test_snmp_get'], $GLOBALS['__test_snmp_walk']);
	$GLOBALS['__test_db_calls'] = [];
	$GLOBALS['__test_snmp']     = [];
});

afterEach(function () {
	evidence_test_reset_db_mocks();
});

function evidence_scan_host() {
	return [
		'id'                   => 7,
		'org_id'               => 9,
		'hostname'             => 'dev',
		'snmp_community'       => 'x',
		'snmp_version'         => 2,
		'snmp_username'        => '',
		'snmp_password'        => '',
		'snmp_auth_protocol'   => '',
		'snmp_priv_passphrase' => '',
		'snmp_priv_protocol'   => '',
		'snmp_context'         => '',
		'snmp_port'            => 161,
		'snmp_timeout'         => 500,
	];
}

function evidence_scan_queries(array $queries) {
	evidence_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_evidence_specific_query', $queries);
}

function evidence_scan_data(array $override = []) {
	return $override + [
		'snmp_info' => [['sysdescr' => 'd', 'syscontact' => '', 'sysname' => 'n', 'syslocation' => '']],
		'entity'    => [],
		'mac'       => ['00:00:00:00:00:01'],
		'ip'        => [],
		'spec'      => [],
		'opt'       => [],
		'org_id'    => 9,
		'org_name'  => 'Cisco',
	];
}

test('vendor queries without an answer are left out of the scan', function () {
	evidence_scan_queries([
		['description' => 'a', 'oid' => '.1.1.0', 'result' => '.*', 'method' => 'get'],
		['description' => 'b', 'oid' => '.1.2', 'result' => '.*', 'method' => 'walk'],
		['description' => 'c', 'oid' => '.1.3', 'result' => '.*', 'method' => 'table', 'table_items' => '1-mac'],
		['description' => 'd', 'oid' => '.1.4.0', 'result' => '.*', 'method' => 'get'],
	]);
	$GLOBALS['__test_snmp'] = ['.1.4.0' => 'serial'];

	expect(plugin_evidence_get_data_specific(evidence_scan_host()))
		->toBe([['description' => 'd', 'oid' => '.1.4.0', 'value' => 'serial']]);
});

test('a value that does not match the expression is kept whole with a note', function () {
	evidence_scan_queries([
		['description' => 'a', 'oid' => '.1.1.0', 'result' => '[0-9]+', 'method' => 'get'],
		['description' => 'b', 'oid' => '.1.2', 'result' => '[0-9]+', 'method' => 'walk'],
	]);
	$GLOBALS['__test_snmp'] = ['.1.1.0' => 'abc', '.1.2.1' => 'def', '.1.2.2' => '42'];

	$values = array_column(plugin_evidence_get_data_specific(evidence_scan_host()), 'value');

	expect($values[0])->toStartWith('abc (cannot find')
		->and($values[1])->toStartWith('def (cannot find')->toEndWith(',42');
});

test('row order, column truncation and old unanswered rows are not changes', function () {
	$live   = evidence_scan_data([
		'snmp_info' => [['sysdescr' => str_repeat('x', 300), 'syscontact' => '', 'sysname' => 'n', 'syslocation' => '']],
		'mac'       => ['B', 'A'],
		'entity'    => [['index' => 1, 'descr' => 'e']],
	]);
	$stored = evidence_scan_data([
		'snmp_info' => [['sysdescr' => str_repeat('x', 255), 'syscontact' => null, 'sysname' => 'n', 'syslocation' => '']],
		'mac'       => ['A', 'B'],
		'entity'    => [['index' => '1', 'descr' => 'e']],
		'spec'      => [['description' => 'a', 'oid' => '.1', 'value' => 'U']],
	]);

	expect(plugin_evidence_compare($live, $stored))->not->toContain(true);
});

test('a category that one of two reads finds unchanged is not a change', function () {
	$stored = evidence_scan_data();
	$lost   = evidence_scan_data(['mac' => [], 'org_id' => 0, 'org_name' => '']);
	$good   = evidence_scan_data();

	foreach ([[$lost, $good], [$good, $lost]] as [$first, $second]) {
		$data = plugin_evidence_confirm($first, $second, $stored);

		expect(plugin_evidence_compare($data, $stored))->not->toContain(true)
			->and($data['org_id'])->toBe(9)
			->and($data['org_name'])->toBe('Cisco');
	}
});

test('a value that both reads are missing is a change', function () {
	$lost = evidence_scan_data(['mac' => []]);

	expect(plugin_evidence_compare(plugin_evidence_confirm($lost, $lost, evidence_scan_data()), evidence_scan_data()))
		->toBe(['snmp_info' => false, 'entity' => false, 'mac' => true, 'ip' => false, 'spec' => false]);
});

test('a device answers only when its uptime can be read', function () {
	expect(plugin_evidence_device_answers(evidence_scan_host()))->toBeFalse();

	$GLOBALS['__test_snmp'] = ['.1.3.6.1.2.1.1.3.0' => '123'];

	expect(plugin_evidence_device_answers(evidence_scan_host()))->toBeTrue();
});

test('a scan collects every category and the vendor queries', function () {
	$GLOBALS['__test_snmp'] = [
		'.1.3.6.1.2.1.1.2.0' => 'OID: .1.3.6.1.4.1.9.1.1',
		'.1.3.6.1.2.1.1.5.0' => 'n',
		'.1.4.0'             => 'serial',
	];
	evidence_test_mock_db('db_fetch_cell_prepared', 'SELECT organization', 'Cisco');
	evidence_test_mock_db('db_fetch_cell_prepared', 'count(*)', 1);
	evidence_scan_queries([['description' => 'd', 'oid' => '.1.4.0', 'result' => '.*', 'method' => 'get']]);

	$data = plugin_evidence_collect(evidence_scan_host());

	expect($data['org_id'])->toEqual('9')
		->and($data['org_name'])->toBe('Cisco')
		->and($data['snmp_info'][0]['sysname'])->toBe('n')
		->and(array_column($data['spec'], 'value'))->toBe(['serial'])
		->and(array_column($data['opt'], 'value'))->toBe(['serial']);
});

test('stored categories are all read for the latest scan date', function () {
	expect(plugin_evidence_last_scan(7))->toBeNull();

	evidence_test_mock_db('db_fetch_cell_prepared', 'MAX(scan_date)', '2026-01-02 03:04:05');
	$params = [];
	evidence_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_evidence_', function ($sql, $bound) use (&$params) {
		$params[] = $bound;

		return [];
	});

	expect(array_keys(plugin_evidence_last_scan(7)))->toBe(['snmp_info', 'entity', 'mac', 'ip', 'spec'])
		->and($params)->toBe(array_fill(0, 5, [7, '2026-01-02 03:04:05']));
});

test('the latest-only history lists every row of the latest scan', function () {
	evidence_test_mock_db('db_fetch_cell_prepared', 'MAX(scan_date)', '2026-01-02 03:04:05');
	$sqls = [];
	evidence_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_evidence_', function ($sql, $bound) use (&$sqls) {
		$sqls[] = [$sql, $bound];

		return [];
	});

	plugin_evidence_history(7, -2);

	expect($sqls)->toHaveCount(6);

	foreach ($sqls as [$sql, $bound]) {
		expect($sql)->toContain('scan_date = ?')->not->toContain('LIMIT')->not->toContain("'index'")
			->and($bound)->toBe([7, '2026-01-02 03:04:05']);
	}
});

/* A stored scan with a system name and two MAC addresses. */
function evidence_scan_stored(array $macs = ['00:00:00:00:00:0A', '00:00:00:00:00:0B']) {
	evidence_test_mock_db('db_fetch_cell_prepared', 'MAX(scan_date)', '2026-03-01 10:00:00');
	evidence_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_evidence_snmp_info', [['sysdescr' => 'd', 'syscontact' => 'c', 'sysname' => 'n', 'syslocation' => 'l']]);
	evidence_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_evidence_mac', array_map(fn ($mac) => ['mac' => $mac], $macs));
}

function evidence_scan_stored_data(array $macs) {
	return [
		'snmp_info' => [['sysdescr' => 'd', 'syscontact' => 'c', 'sysname' => 'n', 'syslocation' => 'l']],
		'entity'    => [],
		'mac'       => $macs,
		'ip'        => [],
		'spec'      => [],
	];
}

test('a change is taken only when both reads agree', function (array $second, array $expected) {
	$stored = evidence_scan_stored_data(['A', 'B']);
	$first  = evidence_scan_data(['mac' => ['A', 'C']] + $stored);
	$data   = plugin_evidence_confirm($first, evidence_scan_data(['mac' => $second] + $stored), $stored);

	expect($data['mac'])->toBe($expected);
})->with([
	'second read lost'    => [[], ['A', 'B']],
	'second read partial' => [['A'], ['A', 'B']],
	'second read differs' => [['A', 'D'], ['A']],
	'both agree'          => [['C', 'A'], ['C', 'A']],
]);

test('a first scan keeps the fuller of two reads', function () {
	$full = evidence_scan_data(['ip' => ['192.0.2.1'], 'opt' => [['description' => 'o', 'value' => '1']]]);
	$lost = evidence_scan_data(['mac' => [], 'ip' => [], 'org_id' => 0, 'org_name' => '',
		'snmp_info' => [['sysdescr' => 'd', 'syscontact' => '', 'sysname' => 'U', 'syslocation' => '']]]);

	foreach ([[$full, $lost], [$lost, $full]] as [$first, $second]) {
		$data = plugin_evidence_confirm($first, $second, null);

		expect($data['mac'])->toBe($full['mac'])
			->and($data['ip'])->toBe($full['ip'])
			->and($data['opt'])->toBe($full['opt'])
			->and($data['snmp_info'])->toBe($full['snmp_info'])
			->and($data['org_id'])->toBe(9);
	}
});

test('any answer of the system group means the device answers', function (string $oid) {
	$GLOBALS['__test_snmp'] = [$oid => 'value'];

	expect(plugin_evidence_device_answers(evidence_scan_host()))->toBeTrue();
})->with(['.1.3.6.1.2.1.1.1.0', '.1.3.6.1.2.1.1.2.0', '.1.3.6.1.2.1.1.5.0']);

test('a device that does not answer is not read, even if it answers again later', function () {
	evidence_scan_stored([]);
	$gets = 0;

	// none of the four objects of the first probe answers
	$GLOBALS['__test_snmp_get'] = function (string $oid) use (&$gets) {
		return $gets++ < 4 ? 'U' : '1';
	};

	expect(plugin_evidence_read_device(evidence_scan_host()))->toBeNull()
		->and($gets)->toBe(4);
});

test('a scan is dropped when the answers stop while it is read', function () {
	evidence_scan_stored([]);
	$up = 0;

	// the device answers the first probe only
	$GLOBALS['__test_snmp_get'] = function (string $oid) use (&$up) {
		return $up++ === 0 ? '1' : 'U';
	};

	expect(plugin_evidence_read_device(evidence_scan_host()))->toBeNull();
});

test('a device is read a second time when it differs from the stored scan', function () {
	evidence_scan_stored(['00:00:00:00:00:0A']);
	$GLOBALS['__test_snmp'] = [
		'.1.3.6.1.2.1.1.1.0' => 'd',
		'.1.3.6.1.2.1.1.4.0' => 'c',
		'.1.3.6.1.2.1.1.5.0' => 'n',
		'.1.3.6.1.2.1.1.6.0' => 'l',
	];

	// no MAC address answers in either read, which is a change
	$read = plugin_evidence_read_device(evidence_scan_host());

	expect($read['data']['mac'])->toBe([])
		->and($read['stored']['mac'])->toBe(['00:00:00:00:00:0A']);
});

test('one lost read does not become the stored state', function () {
	evidence_scan_stored([]);
	$reads = 0;

	// the system name is lost in the first read of the two
	$GLOBALS['__test_snmp_get'] = function (string $oid) use (&$reads) {
		if ($oid === '.1.3.6.1.2.1.1.5.0') {
			return $reads++ === 0 ? 'U' : 'n';
		}

		return ['.1.3.6.1.2.1.1.1.0' => 'd', '.1.3.6.1.2.1.1.3.0' => '1', '.1.3.6.1.2.1.1.4.0' => 'c', '.1.3.6.1.2.1.1.6.0' => 'l'][$oid] ?? 'U';
	};

	$read = plugin_evidence_read_device(evidence_scan_host());

	expect($reads)->toBe(2)
		->and($read['data']['snmp_info'][0]['sysname'])->toBe('n');
});

test('a row that both reads no longer have is removed', function () {
	$stored = evidence_scan_stored_data(['A', 'B']);
	$read   = evidence_scan_data(['mac' => ['A']] + $stored);

	expect(plugin_evidence_confirm($read, $read, $stored)['mac'])->toBe(['A']);
});

/* A stored scan and a device with two vendor values, the second of them as given. */
function evidence_scan_vendor_device(Closure $second) {
	evidence_scan_stored([]);
	evidence_test_mock_db('db_fetch_assoc_prepared', 'FROM plugin_evidence_vendor_specific', [
		['description' => 'serial', 'oid' => '.1.9.1.0', 'value' => 'old'],
		['description' => 'clock', 'oid' => '.1.9.2.0', 'value' => '1'],
	]);
	evidence_test_mock_db('db_fetch_cell_prepared', 'count(*) FROM plugin_evidence_specific_query', 2);
	evidence_scan_queries([
		['description' => 'serial', 'oid' => '.1.9.1.0', 'result' => '.*', 'method' => 'get'],
		['description' => 'clock', 'oid' => '.1.9.2.0', 'result' => '.*', 'method' => 'get'],
	]);
	evidence_test_mock_db('db_fetch_cell_prepared', 'SELECT organization', 'Cisco');
	evidence_test_mock_db('db_fetch_cell_prepared', 'SELECT id', 9);

	$GLOBALS['__test_snmp_get'] = function (string $oid) use ($second) {
		return [
			'.1.3.6.1.2.1.1.1.0' => 'd',
			'.1.3.6.1.2.1.1.2.0' => 'OID: .1.3.6.1.4.1.9.1',
			'.1.3.6.1.2.1.1.3.0' => '1',
			'.1.3.6.1.2.1.1.4.0' => 'c',
			'.1.3.6.1.2.1.1.5.0' => 'n',
			'.1.3.6.1.2.1.1.6.0' => 'l',
		][$oid] ?? $second($oid);
	};
}

test('a value that is different on every read does not hold back a real change', function (string $serial, bool $changed) {
	$ticks = 0;

	evidence_scan_vendor_device(function (string $oid) use (&$ticks, $serial) {
		return $oid === '.1.9.1.0' ? $serial : ($oid === '.1.9.2.0' ? (string) (++$ticks + 1) : 'U');
	});
	$GLOBALS["__test_cacti_log"] = [];

	$read = plugin_evidence_read_device(evidence_scan_host());

	expect(array_column($read['data']['spec'], 'value', 'description'))->toBe(['serial' => $serial, 'clock' => '1'])
		->and(plugin_evidence_compare($read['data'], $read['stored'])['spec'])->toBe($changed)
		->and($read['data']['unstable'])->toBe(['spec' => 1])
		->and(array_values(array_filter($GLOBALS['__test_cacti_log'], fn ($line) => str_contains($line, 'differ between two reads'))))
		->toBe(['Plugin evidence - 1 spec row(s) differ between two reads and keep their stored state (id:7)']);
})->with([
	'with a real change' => ['new', true],
	'alone'              => ['old', false],
]);

test('an entity is compared by its index', function () {
	$entity = fn (int $index, string $serial) => ['index' => $index, 'serial_num' => $serial];
	$stored = evidence_scan_stored_data(['A']);
	$stored['entity'] = [$entity(1, 'old'), $entity(2, 'x'), $entity(3, 'gone')];

	$first  = evidence_scan_data(['entity' => [$entity(1, 'new'), $entity(2, 'y1')]] + $stored);
	$second = evidence_scan_data(['entity' => [$entity(1, 'new'), $entity(2, 'y2')]] + $stored);
	$data   = plugin_evidence_confirm($first, $second, $stored);

	expect($data['entity'])->toBe([$entity(1, 'new'), $entity(2, 'x')])
		->and($data['unstable'])->toBe(['entity' => 1]);
});

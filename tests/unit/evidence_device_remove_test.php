<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Unit coverage for plugin_evidence_device_remove(), the 'device_remove'
 * hook. Cacti calls it with an array of host ids, so every id must be bound
 * as its own placeholder.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../includes/functions.php';
});

beforeEach(function () {
	evidence_test_reset_db_mocks();
	$GLOBALS['__test_db_calls'] = array();
});

/**
 * The DELETE statements the hook issued.
 *
 * @return array<int, array<string, mixed>>
 */
function evidence_test_device_deletes(): array {
	return array_values(array_filter($GLOBALS['__test_db_calls'], function ($call) {
		return $call['fn'] === 'db_execute_prepared' && stripos($call['sql'], 'DELETE FROM') !== false;
	}));
}

it('deletes the evidence of every device in the array Cacti passes', function () {
	$ids = array(12, '15', 12);

	expect(plugin_evidence_device_remove($ids))->toBe($ids);

	$deletes = evidence_test_device_deletes();

	expect(array_map(function ($call) {
		return preg_replace('/^DELETE FROM (\S+).*$/s', '$1', $call['sql']);
	}, $deletes))->toBe(array('plugin_evidence_snmp_info', 'plugin_evidence_entity', 'plugin_evidence_mac', 'plugin_evidence_ip', 'plugin_evidence_vendor_specific'));

	foreach ($deletes as $call) {
		expect($call['sql'])->toContain('WHERE host_id IN (?, ?)');
		expect($call['params'])->toBe(array(12, 15));
	}
});

it('still accepts a single device id', function () {
	expect(plugin_evidence_device_remove(7))->toBe(7);

	$deletes = evidence_test_device_deletes();

	expect($deletes)->toHaveCount(5);

	foreach ($deletes as $call) {
		expect($call['sql'])->toContain('WHERE host_id IN (?)');
		expect($call['params'])->toBe(array(7));
	}
});

it('ignores ids that are not positive integers and does nothing without any', function ($input) {
	expect(plugin_evidence_device_remove($input))->toBe($input);
	expect(evidence_test_device_deletes())->toBe(array());
})->with(array(
	'empty array'       => array(array()),
	'zero'              => array(0),
	'negative and text' => array(array(-3, 'abc', array(1))),
	'fractional'        => array(array('12.9', 12.9, '1e3')),
	'booleans, floats'  => array(array(true, false, 6.0, null)),
));

it('ignores a boolean next to a valid id instead of treating true as device 1', function () {
	plugin_evidence_device_remove(array(12, true));

	$deletes = evidence_test_device_deletes();

	expect($deletes)->toHaveCount(5);

	foreach ($deletes as $call) {
		expect($call['params'])->toBe(array(12));
	}
});

it('keeps the valid ids when fractional ones are mixed in', function () {
	plugin_evidence_device_remove(array('12.9', 5));

	$deletes = evidence_test_device_deletes();

	expect($deletes)->toHaveCount(5);

	foreach ($deletes as $call) {
		expect($call['params'])->toBe(array(5));
	}
});

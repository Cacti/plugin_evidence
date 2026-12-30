<?php

/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The periodic scan schedule, driven by a simulated poller.
 */

require_once dirname(__DIR__) . '/bootstrap-unit.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';

if (!defined('POLLER_VERBOSITY_HIGH')) {
	define('POLLER_VERBOSITY_HIGH', 4);
}

beforeEach(function () {
	$this->timezone = date_default_timezone_get();
	date_default_timezone_set('Europe/Prague');
	evidence_test_reset_inputs();
});

afterEach(function () {
	date_default_timezone_set($this->timezone);
});

function evidence_schedule_settings($hours, $base = '01:30am', $from = '2026-03-01 12:00', $lastrun = '') {
	evidence_test_set_config_option('evidence_frequency', $hours);
	evidence_test_set_config_option('evidence_base_time', $base);
	evidence_test_set_config_option('plugin_evidence_schedule_from', $from === '' ? '' : strtotime($from));
	evidence_test_set_config_option('plugin_evidence_lastrun', $lastrun === '' ? '' : strtotime($lastrun));
}

/* Polls every five minutes with a few seconds of jitter; returns the run times. */
function evidence_schedule_runs($start, $end, array $down = []) {
	$runs = [];
	$i    = 0;

	for ($t = strtotime($start); $t < strtotime($end); $t += 300) {
		$now = $t + [0, 7, 3, 11, 1][$i++ % 5];

		foreach ($down as [$a, $b]) {
			if ($now >= strtotime($a) && $now < strtotime($b)) {
				continue 2;
			}
		}

		if (plugin_evidence_time_to_run($now)) {
			$runs[] = date('Y-m-d H:i', $now);
		}
	}

	return $runs;
}

test('a daily scan runs once every day, also on both daylight saving changes', function ($base) {
	foreach ([['2026-03-27', '2026-04-01'], ['2026-10-23', '2026-10-28']] as [$start, $end]) {
		evidence_schedule_settings('24', $base, "$start 00:00", date('Y-m-d H:i', strtotime("$start 00:00 -1 day")));

		$days = array_map(fn ($run) => substr($run, 0, 10), evidence_schedule_runs("$start 00:00", "$end 00:00"));

		expect($days)->toHaveCount(5)
			->and(array_unique($days))->toHaveCount(5);
	}
})->with(['01:30am', '02:30am', '12:00am']);

test('a six hour scan runs four times a day', function () {
	evidence_schedule_settings('6', '01:30am', '2026-05-01 00:00');

	expect(evidence_schedule_runs('2026-05-01 00:00', '2026-05-02 00:00'))->toBe([
		'2026-05-01 01:30', '2026-05-01 07:30', '2026-05-01 13:30', '2026-05-01 19:30',
	]);
});

test('a weekly scan runs every seventh day', function () {
	evidence_schedule_settings('168', '01:30am', '2026-03-20 12:00', '2026-03-20 01:28:00');

	expect(evidence_schedule_runs('2026-03-21 00:00', '2026-04-11 00:00'))->toBe([
		'2026-03-27 01:30', '2026-04-03 01:30', '2026-04-10 01:30',
	]);
});

test('a run missed while the poller was down happens once when it is back', function () {
	evidence_schedule_settings('6', '01:30am', '2026-05-01 00:00', '2026-05-01 01:30');

	expect(evidence_schedule_runs('2026-05-01 02:00', '2026-05-03 14:00', [['2026-05-01 05:00', '2026-05-03 09:00']]))
		->toBe(['2026-05-03 09:00', '2026-05-03 13:30']);
});

test('the first poll after an upgrade does not start a scan', function ($hours, $lastrun) {
	evidence_schedule_settings($hours, '01:30am', '', $lastrun);

	$runs = evidence_schedule_runs('2026-05-10 15:00', '2026-05-12 00:00');

	expect($runs[0] ?? '')->toBeGreaterThan('2026-05-10 19:00');
})->with([
	'never ran'             => ['24', ''],
	'skipped days'          => ['24', '2026-05-08 01:28'],
	'daily run this morning' => ['6', '2026-05-10 01:28'],
]);

test('a run that the previous release started early is not repeated', function () {
	evidence_schedule_settings('24', '01:30am', '', '2026-05-10 01:27');

	expect(evidence_schedule_runs('2026-05-10 01:30', '2026-05-11 03:00'))->toBe(['2026-05-11 01:30']);
});

test('nothing runs when the schedule is disabled', function () {
	evidence_schedule_settings('0');

	expect(evidence_schedule_runs('2026-05-01 00:00', '2026-05-02 00:00'))->toBe([]);
});

test('an unreadable base time falls back to midnight', function () {
	evidence_schedule_settings('24', 'not a time', '2026-05-01 00:00');

	expect(evidence_schedule_runs('2026-05-01 00:00', '2026-05-02 00:00'))->toBe(['2026-05-01 00:00']);
});

test('a time shortly before midnight is still run after it', function () {
	evidence_schedule_settings(24, '11:58pm', '2026-03-01 12:00', '2026-03-08 23:59');

	// the poller is down over the scheduled time of 9 March
	expect(evidence_schedule_runs('2026-03-09 23:00', '2026-03-10 02:00', [['2026-03-09 23:50', '2026-03-10 00:10']]))
		->toHaveCount(1);
});

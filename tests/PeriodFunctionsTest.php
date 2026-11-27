#!/usr/bin/env php
<?php
require_once __DIR__ . '/../src/PeriodFunctions.php';

$passed = 0;
$failed = 0;

function assert_eq($actual, $expected, $msg = '') {
    global $passed, $failed;
    if ($actual === $expected) { $passed++; return; }
    $failed++;
    echo "  FAIL: $msg: expected " . var_export($expected, true) . ", got " . var_export($actual, true) . "\n";
}

$today = '2026-11-27';
$empty = periodData(['events' => []]);

assert_eq($empty['periods'], [], 'Missing file gives no periods');
assert_eq($empty['settings'], ['cycle_length' => 28, 'period_length' => 5, 'show_on_calendar' => true], 'Default settings');

$dirty = periodData(['periods' => [['start' => '2026-02-01', 'end' => 'junk'], ['start' => '<x>'], 'str', ['start' => '2026-01-01']]]);
assert_eq($dirty['periods'], [['start' => '2026-01-01', 'end' => null], ['start' => '2026-02-01', 'end' => null]], 'Stored junk is dropped, rest sorted');

foreach (['2026-02-29', '2026-13-01', '1999-01-01', '2026-1-1', "2026-01-01\n", '', null, 20260101, []] as $bad) {
    assert_eq(periodDate($bad), false, 'Rejects date ' . var_export($bad, true));
}
assert_eq(periodDate('2028-02-29'), true, 'Leap day accepted');
assert_eq(periodDaysBetween('2026-03-28', '2026-03-30'), 2, 'DST weekend is two days');
assert_eq(periodDaysBetween('2026-03-30', '2026-03-28'), -2, 'Signed difference');

$r = periodSave($empty, '2026-11-01', null, null, $today);
assert_eq($r['ok'], true, 'Saves a first day');
$one = $r['data'];
assert_eq($one['periods'], [['start' => '2026-11-01', 'end' => null]], 'Stored without an end');

assert_eq(periodSave($empty, '2026-11-28', null, null, $today)['ok'], true, 'Tomorrow tolerated (time zones)');
assert_eq(periodSave($empty, '2026-11-29', null, null, $today)['ok'], false, 'Future start rejected');
assert_eq(periodSave($empty, '2026-11-20', '2026-12-02', null, $today)['ok'], false, 'Future end rejected');
assert_eq(periodSave($empty, '2026-11-20', '2026-11-19', null, $today)['ok'], false, 'End before start rejected');
assert_eq(periodSave($empty, '2026-11-01', '2026-11-21', null, $today)['ok'], true, '21 days accepted');
assert_eq(periodSave($empty, '2026-11-01', '2026-11-22', null, $today)['ok'], false, '22 days rejected');
assert_eq(periodSave($empty, '2026-11-01', 'nope', null, $today)['ok'], false, 'Bad end rejected');
assert_eq(periodSave($empty, '2026-11-01', '', null, $today)['data']['periods'][0]['end'], null, 'Empty end means none');

assert_eq(periodSave($one, '2026-11-01', null, null, $today)['ok'], false, 'Same day twice rejected');
assert_eq(periodSave($one, '2026-10-23', null, null, $today)['ok'], false, '9 days apart rejected');
assert_eq(periodSave($one, '2026-10-22', null, null, $today)['ok'], true, '10 days apart accepted');
assert_eq(periodSave($one, '2026-10-20', '2026-11-01', null, $today)['ok'], false, 'End overlapping the next entry rejected');
$long = periodSave($empty, '2026-10-01', '2026-10-15', null, $today)['data'];
assert_eq(periodSave($long, '2026-10-14', null, null, $today)['ok'], false, 'Start inside an earlier period rejected');

$edit = periodSave($one, '2026-11-02', '2026-11-06', '2026-11-01', $today);
assert_eq($edit['data']['periods'], [['start' => '2026-11-02', 'end' => '2026-11-06']], 'Edit replaces the entry');
assert_eq(periodSave($one, '2026-11-02', null, '2026-01-01', $today)['ok'], false, 'Editing a missing entry rejected');

$earlier = periodSave($one, '2026-10-01', null, null, $today)['data'];
assert_eq(array_column($earlier['periods'], 'start'), ['2026-10-01', '2026-11-01'], 'Kept in date order');

assert_eq(periodDelete($earlier, '2026-10-01')['data']['periods'], $one['periods'], 'Delete removes one entry');
assert_eq(periodDelete($earlier, '2026-01-01')['ok'], false, 'Deleting a missing entry fails');

$s = periodSettings($empty, ['cycle_length' => '31', 'period_length' => 6]);
assert_eq([$s['data']['settings']['cycle_length'], $s['data']['settings']['period_length']], [31, 6], 'Settings saved as integers');
assert_eq(periodSettings($empty, ['show_on_calendar' => false])['data']['settings'], ['cycle_length' => 28, 'period_length' => 5, 'show_on_calendar' => false], 'Partial update leaves the rest');
foreach ([['cycle_length' => 14], ['cycle_length' => 61], ['period_length' => 0], ['period_length' => 15], ['cycle_length' => 'x'], ['cycle_length' => 28.5]] as $bad) {
    assert_eq(periodSettings($empty, $bad)['ok'], false, 'Rejects ' . json_encode($bad));
}

echo "PeriodFunctions Tests: $passed passed, $failed failed (" . ($passed + $failed) . " total)\n";
exit($failed > 0 ? 1 : 0);

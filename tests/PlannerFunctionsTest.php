#!/usr/bin/env php
<?php
require_once __DIR__ . '/../src/PlannerFunctions.php';

$passed = 0;
$failed = 0;
$errors = [];

function assert_eq($actual, $expected, $msg = '') {
    global $passed, $failed, $errors;
    if ($actual === $expected) { $passed++; return; }
    $failed++;
    $errors[] = ($msg ? "$msg: " : '') . "Expected " . var_export($expected, true) . ", got " . var_export($actual, true);
    echo "  FAIL: " . end($errors) . "\n";
}

function assert_contains($haystack, $needle, $msg = '') {
    global $passed, $failed, $errors;
    if (str_contains($haystack, $needle)) { $passed++; return; }
    $failed++;
    $errors[] = ($msg ? "$msg: " : '') . "Expected to find: " . var_export($needle, true);
    echo "  FAIL: " . end($errors) . "\n";
}

function assert_true($value, $msg = '') { assert_eq($value, true, $msg); }
function assert_not_null($value, $msg = '') { assert_eq($value !== null, true, $msg); }

echo "=== PlannerFunctions Unit Tests ===\n";

// ============================================================
echo "\nTest 1: expandRecurrence passes through non-recurring events\n";
$events = [
    ['id' => 'evt_1', 'title' => 'Meeting', 'date' => '2026-06-18', 'recurrence' => 'none'],
];
$expanded = expandRecurrence($events);
assert_eq(count($expanded), 1, 'Single non-recurring event');
assert_eq($expanded[0]['title'], 'Meeting', 'Title preserved');

// ============================================================
echo "\nTest 2: expandRecurrence expands weekly event\n";
$events = [
    ['id' => 'evt_weekly', 'title' => 'Standup', 'date' => date('Y-m-d'), 'recurrence' => 'weekly'],
];
$expanded = expandRecurrence($events);
assert_true(count($expanded) > 1, 'Should expand to multiple occurrences');
assert_true(str_contains($expanded[1]['id'], 'evt_weekly'), 'Id has parent prefix');

// ============================================================
echo "\nTest 3: expandRecurrence expands daily event\n";
$events = [
    ['id' => 'evt_daily', 'title' => 'Daily', 'date' => date('Y-m-d'), 'recurrence' => 'daily'],
];
$expanded = expandRecurrence($events);
assert_true(count($expanded) > 2, 'Daily expands to many occurrences');

// ============================================================
echo "\nTest 4: expandRecurrence respects recurrence_end\n";
$events = [
    ['id' => 'evt_limited', 'title' => 'Limited', 'date' => date('Y-m-d'), 'recurrence' => 'daily', 'recurrence_end' => date('Y-m-d', strtotime('+3 days'))],
];
$expanded = expandRecurrence($events);
assert_true(count($expanded) >= 3 && count($expanded) <= 5, 'Limited by end date (got ' . count($expanded) . ')');

// ============================================================
echo "\nTest 5: expandRecurrence handles BYDAY filter\n";
// Next Monday
$nextMon = date('Y-m-d', strtotime('next Monday'));
$events = [
    ['id' => 'evt_byday', 'title' => 'MWF', 'date' => $nextMon, 'recurrence' => 'weekly', 'recurrence_byday' => 'MO,WE,FR'],
];
$expanded = expandRecurrence($events);
assert_true(count($expanded) > 0, 'Should expand BYDAY event');
// Each occurrence should be Mon, Wed, or Fri
foreach ($expanded as $occ) {
    $dayOfWeek = date('w', strtotime($occ['date']));
    assert_true(in_array($dayOfWeek, [1, 3, 5]), "BYDAY filter: day $dayOfWeek should be Mon(1), Wed(3), or Fri(5)");
}

// ============================================================
echo "\nTest 6: expandRecurrence handles interval > 1\n";
$events = [
    ['id' => 'evt_biweekly', 'title' => 'Biweekly', 'date' => date('Y-m-d'), 'recurrence' => 'weekly', 'recurrence_interval' => 2],
];
$expanded = expandRecurrence($events);
assert_true(count($expanded) > 0, 'Biweekly event expands');

// ============================================================
echo "\nTest 7: expandRecurrence shifts end_date for multi-day recurring events\n";
$events = [
    ['id' => 'evt_multiday', 'title' => 'Multi', 'date' => '2026-06-18', 'end_date' => '2026-06-20', 'recurrence' => 'weekly'],
];
$expanded = expandRecurrence($events);
if (count($expanded) > 1) {
    $second = $expanded[1];
    assert_true(strlen($second['end_date'] ?? '') > 0, 'Second occurrence has end_date');
    $diff = (strtotime($second['end_date']) - strtotime($second['date'])) / 86400;
    assert_eq($diff, 2, 'End date shifted by same duration as original');
}

// ============================================================
echo "\nTest 8: generateICS creates valid basic event\n";
$events = [
    ['id' => 'evt_001', 'title' => 'Test Event', 'date' => '2026-06-18', 'type' => 'task', 'all_day' => false, 'completed' => false, 'recurrence' => 'none'],
];
$ics = generateICS($events);
assert_contains($ics, 'BEGIN:VCALENDAR', 'Has VCALENDAR');
assert_contains($ics, 'BEGIN:VEVENT', 'Has VEVENT');
assert_contains($ics, 'SUMMARY:Test Event', 'Has summary');
assert_contains($ics, 'UID:evt_001@planner', 'Has UID');
assert_contains($ics, 'END:VEVENT', 'Has END:VEVENT');
assert_contains($ics, 'END:VCALENDAR', 'Has END:VCALENDAR');

// ============================================================
echo "\nTest 9: generateICS handles all-day events\n";
$events = [
    ['id' => 'evt_allday', 'title' => 'All Day', 'date' => '2026-06-18', 'type' => 'meeting', 'all_day' => true, 'completed' => false, 'recurrence' => 'none'],
];
$ics = generateICS($events);
assert_contains($ics, 'DTSTART;VALUE=DATE:20260618', 'All-day DTSTART');
assert_contains($ics, 'DTEND;VALUE=DATE:20260619', 'All-day DTEND (+1 day)');

// ============================================================
echo "\nTest 10: generateICS handles timed events\n";
$events = [
    ['id' => 'evt_timed', 'title' => 'Timed', 'date' => '2026-06-18', 'start_time' => '14:30', 'end_time' => '15:00', 'type' => 'meeting', 'all_day' => false, 'completed' => false, 'recurrence' => 'none'],
];
$ics = generateICS($events);
assert_contains($ics, 'DTSTART:20260618T143000', 'DTSTART with time');
assert_contains($ics, 'DTEND:20260618T150000', 'DTEND with time');

// ============================================================
echo "\nTest 11: generateICS handles recurring event RRULE\n";
$events = [
    ['id' => 'evt_recur', 'title' => 'Recurring', 'date' => '2026-06-18', 'type' => 'meeting', 'all_day' => false, 'completed' => false, 'recurrence' => 'weekly', 'recurrence_byday' => 'MO,WE'],
];
$ics = generateICS($events);
assert_contains($ics, 'RRULE:', 'Has RRULE');
assert_contains($ics, 'FREQ=WEEKLY', 'Weekly frequency');
assert_contains($ics, 'BYDAY=MO,WE', 'BYDAY filter');

// ============================================================
echo "\nTest 12: generateICS handles RRULE with interval\n";
$events = [
    ['id' => 'evt_bi', 'title' => 'Biweekly', 'date' => '2026-06-18', 'type' => 'meeting', 'all_day' => false, 'completed' => false, 'recurrence' => 'weekly', 'recurrence_interval' => 2],
];
$ics = generateICS($events);
assert_contains($ics, 'INTERVAL=2', 'Has interval');

// ============================================================
echo "\nTest 13: generateICS handles RRULE with UNTIL\n";
$events = [
    ['id' => 'evt_until', 'title' => 'Limited', 'date' => '2026-06-18', 'type' => 'task', 'all_day' => false, 'completed' => false, 'recurrence' => 'daily', 'recurrence_end' => '2026-06-25'],
];
$ics = generateICS($events);
assert_contains($ics, 'UNTIL=20260625T235959', 'Has UNTIL');

// ============================================================
echo "\nTest 14: generateICS multiple events\n";
$events = [
    ['id' => 'evt_a', 'title' => 'Event A', 'date' => '2026-06-18', 'type' => 'task', 'all_day' => true, 'completed' => false, 'recurrence' => 'none'],
    ['id' => 'evt_b', 'title' => 'Event B', 'date' => '2026-06-19', 'type' => 'meeting', 'all_day' => false, 'start_time' => '10:00', 'end_time' => '11:00', 'completed' => false, 'recurrence' => 'none'],
];
$ics = generateICS($events);
assert_eq(substr_count($ics, 'BEGIN:VEVENT'), 2, 'Two VEVENT blocks');
assert_contains($ics, 'Event A', 'First event');
assert_contains($ics, 'Event B', 'Second event');

// ============================================================
echo "\nTest 15: generateICS escapes special characters in summary\n";
$events = [
    ['id' => 'evt_esc', 'title' => "Lunch; Meeting, Special: Characters", 'date' => '2026-06-18', 'type' => 'task', 'all_day' => false, 'completed' => false, 'recurrence' => 'none'],
];
$ics = generateICS($events);
assert_contains($ics, 'Lunch\; Meeting\, Special\: Characters', 'Special chars escaped');

// ============================================================
echo "\nTest 16: normalizeCalendarUrl passes a real Google iCal feed through\n";
$feed = 'https://calendar.google.com/calendar/ical/en.usa%23holiday%40group.v.calendar.google.com/public/basic.ics';
assert_eq(normalizeCalendarUrl($feed), $feed, 'Already-correct feed URL unchanged');
assert_eq(
    normalizeCalendarUrl('  ' . $feed . '  '),
    $feed,
    'Surrounding whitespace trimmed'
);
assert_eq(
    normalizeCalendarUrl('<' . $feed . '>'),
    $feed,
    'Angle brackets from a pasted mail link trimmed'
);

// ============================================================
echo "\nTest 17: normalizeCalendarUrl percent-encodes an unencoded calendar ID\n";
// An unencoded '#' would be dropped as a URL fragment and Google would 404 a public calendar
assert_eq(
    normalizeCalendarUrl('https://calendar.google.com/calendar/ical/en.usa#holiday@group.v.calendar.google.com/public/basic.ics'),
    $feed,
    'Unencoded # and @ encoded'
);
assert_eq(
    normalizeCalendarUrl('https://calendar.google.com/calendar/ical/team%40group.calendar.google.com/public/basic'),
    'https://calendar.google.com/calendar/ical/team%40group.calendar.google.com/public/basic.ics',
    'Missing .ics suffix added'
);
assert_eq(
    normalizeCalendarUrl('https://calendar.google.com/calendar/ical/team%40group.calendar.google.com/private-abc123/basic.ics'),
    'https://calendar.google.com/calendar/ical/team%40group.calendar.google.com/private-abc123/basic.ics',
    'Secret address preserved'
);

// ============================================================
echo "\nTest 18: normalizeCalendarUrl converts webcal and a missing scheme\n";
assert_eq(
    normalizeCalendarUrl('webcal://calendar.google.com/calendar/ical/team%40group.calendar.google.com/public/basic.ics'),
    'https://calendar.google.com/calendar/ical/team%40group.calendar.google.com/public/basic.ics',
    'webcal:// becomes https://'
);
assert_eq(
    normalizeCalendarUrl('webcals://example.com/cal.ics'),
    'https://example.com/cal.ics',
    'webcals:// becomes https://'
);
assert_eq(
    normalizeCalendarUrl('calendar.google.com/calendar/ical/team%40group.calendar.google.com/public/basic.ics'),
    'https://calendar.google.com/calendar/ical/team%40group.calendar.google.com/public/basic.ics',
    'Missing scheme filled in'
);

// ============================================================
echo "\nTest 19: normalizeCalendarUrl rewrites Google page links to the feed\n";
assert_eq(
    normalizeCalendarUrl('https://calendar.google.com/calendar/embed?src=en.usa%23holiday%40group.v.calendar.google.com&ctz=Europe%2FBerlin'),
    $feed,
    'embed?src= link becomes the iCal feed'
);
assert_eq(
    normalizeCalendarUrl('https://calendar.google.com/calendar/embed?src=a%40group.calendar.google.com&src=b%40group.calendar.google.com'),
    'https://calendar.google.com/calendar/ical/a%40group.calendar.google.com/public/basic.ics',
    'First src wins when an embed link carries several'
);
// cid is base64url of the calendar ID — the "get shareable link" form
$cid = rtrim(strtr(base64_encode('en.usa#holiday@group.v.calendar.google.com'), '+/', '-_'), '=');
assert_eq(
    normalizeCalendarUrl('https://calendar.google.com/calendar/u/0?cid=' . $cid),
    $feed,
    'cid= share link becomes the iCal feed'
);
assert_eq(
    normalizeCalendarUrl('https://calendar.google.com/calendar/r?cid=team%40group.calendar.google.com'),
    'https://calendar.google.com/calendar/ical/team%40group.calendar.google.com/public/basic.ics',
    'cid carrying a raw ID also works'
);

// ============================================================
echo "\nTest 20: normalizeCalendarUrl accepts a bare Calendar ID\n";
assert_eq(
    normalizeCalendarUrl('en.usa#holiday@group.v.calendar.google.com'),
    $feed,
    'Bare Calendar ID becomes a public feed URL'
);
assert_eq(
    normalizeCalendarUrl('someone@gmail.com'),
    'https://calendar.google.com/calendar/ical/someone%40gmail.com/public/basic.ics',
    'A personal calendar address is a Calendar ID too'
);

// ============================================================
echo "\nTest 21: normalizeCalendarUrl leaves other providers alone\n";
assert_eq(
    normalizeCalendarUrl('https://outlook.office365.com/owa/calendar/abc/reachcalendar.ics'),
    'https://outlook.office365.com/owa/calendar/abc/reachcalendar.ics',
    'Non-Google feed untouched'
);
assert_eq(normalizeCalendarUrl(''), null, 'Empty input rejected');
assert_eq(normalizeCalendarUrl('   '), null, 'Whitespace-only input rejected');
assert_eq(normalizeCalendarUrl('not a url at all'), null, 'Prose rejected');
assert_eq(normalizeCalendarUrl('file:///etc/passwd'), null, 'A hostless scheme like file:// is rejected');

// ============================================================
echo "\nTest 22: icsContentError accepts a calendar and names what else arrived\n";
assert_eq(
    icsContentError("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nEND:VCALENDAR\r\n", 'text/calendar; charset=utf-8', 'https://calendar.google.com/x'),
    null,
    'A real calendar passes'
);
assert_eq(
    icsContentError("\xEF\xBB\xBF\r\nBEGIN:VCALENDAR\r\nEND:VCALENDAR", 'text/plain', 'https://example.com/c.ics'),
    null,
    'Leading BOM and blank lines tolerated'
);
$err = icsContentError('<!DOCTYPE html><html><body>Calendar</body></html>', 'text/html; charset=utf-8', 'https://calendar.google.com/calendar/embed?src=x');
assert_not_null($err, 'A Google HTML page is an error');
assert_contains($err, 'Public address in iCal format', 'Google page error says which link to copy');
$err = icsContentError('<html></html>', 'text/html', 'https://example.com/cal');
assert_not_null($err, 'A non-Google HTML page is an error');
assert_contains($err, '.ics', 'Non-Google page error points at .ics');
$err = icsContentError('{"events":[]}', 'application/json', 'https://example.com/cal');
assert_contains($err, 'application/json', 'Content type reported back');
$err = icsContentError('nope', "text/plain\r\nX-Injected: <script>", 'https://example.com/cal');
assert_eq(strpos($err, '<script>'), false, 'Content type sanitised before being echoed');

// ============================================================
$total = $passed + $failed;
echo "\n" . str_repeat('=', 50) . "\n";
echo "PlannerFunctions Tests: $passed passed, $failed failed ($total total)\n";
if (count($errors) > 0) {
    echo "\nFailures:\n";
    foreach ($errors as $err) echo "  - $err\n";
}
echo str_repeat('=', 50) . "\n";

exit($failed > 0 ? 1 : 0);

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
echo "\nTest 1b: weekly on several weekdays\n";
$next = date('Y-m-d', strtotime('monday next week'));
$days = fn(array $more) => array_map(fn($e) => (int)round((strtotime($e['date']) - strtotime($next)) / 86400), expandRecurrence([$more + ['id' => 'b', 'title' => 'B', 'date' => date('Y-m-d', strtotime("$next +1 day")),
    'recurrence' => 'weekly', 'recurrence_byday' => 'TU,TH', 'recurrence_end' => date('Y-m-d', strtotime("$next +30 days"))]]));
if ($days([]) !== [1, 3, 8, 10, 15, 17, 22, 24, 29]) { echo "  FAIL: Tuesdays and Thursdays " . json_encode($days([])) . "\n"; exit(1); }
if ($days(['recurrence_interval' => 2]) !== [1, 3, 15, 17, 29]) { echo "  FAIL: every other week " . json_encode($days(['recurrence_interval' => 2])) . "\n"; exit(1); }
if ($days(['recurrence_count' => 3]) !== [1, 3, 8]) { echo "  FAIL: three times\n"; exit(1); }
if ($days(['recurrence_byday' => 'TU']) !== [1, 8, 15, 22, 29]) { echo "  FAIL: one weekday\n"; exit(1); }
echo "  PASS\n";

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
echo "\nTest 23: parseIcs reads a minimal calendar\n";
$ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:abc-1\r\nSUMMARY:Standup\r\nDTSTART:20260910T090000\r\nDTEND:20260910T091500\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
$parsed = parseIcs($ics, 'Calendar: Work');
assert_eq(count($parsed), 1, 'One event parsed');
assert_eq($parsed[0]['title'], 'Standup', 'Title read');
assert_eq($parsed[0]['date'], '2026-09-10', 'Date read');
assert_eq($parsed[0]['start_time'], '09:00', 'Start time read');
assert_eq($parsed[0]['import_uid'], 'abc-1', 'UID kept for re-sync matching');
assert_eq($parsed[0]['import_source'], 'Calendar: Work', 'Import source stamped');

// ============================================================
echo "\nTest 24: maskCalendarUrl hides a Google secret address\n";
assert_eq(
    maskCalendarUrl('https://calendar.google.com/calendar/ical/me%40gmail.com/private-9f8e7d6c/basic.ics'),
    'https://calendar.google.com/calendar/ical/me%40gmail.com/private-…/basic.ics',
    'The private key is masked'
);
assert_eq(
    maskCalendarUrl('https://calendar.google.com/calendar/ical/x%40group.calendar.google.com/public/basic.ics'),
    'https://calendar.google.com/calendar/ical/x%40group.calendar.google.com/public/basic.ics',
    'A public address has nothing to hide and is unchanged'
);
assert_eq(
    maskCalendarUrl('https://example.com/feed.ics?key=s3cret&days=30'),
    'https://example.com/feed.ics?key=…&days=30',
    'A token in the query string is masked too'
);

// ============================================================
echo "\nTest 25: calendarLabel prefers the calendar's own name\n";
assert_eq(
    icsCalendarName("BEGIN:VCALENDAR\r\nX-WR-CALNAME:Work calendar\r\nEND:VCALENDAR"),
    'Work calendar',
    'X-WR-CALNAME read'
);
assert_eq(
    icsCalendarName("BEGIN:VCALENDAR\r\nX-WR-CALNAME;VALUE=TEXT:Family\r\nEND:VCALENDAR"),
    'Family',
    'X-WR-CALNAME with a parameter read'
);
assert_eq(icsCalendarName("BEGIN:VCALENDAR\r\nEND:VCALENDAR"), null, 'Absent name is null');
assert_eq(
    calendarLabel("BEGIN:VCALENDAR\r\nEND:VCALENDAR", 'https://calendar.google.com/calendar/ical/x/private-k/basic.ics'),
    'calendar.google.com',
    'Falls back to the host, never to the secret URL'
);

// ============================================================
echo "\nTest 26: syncCalendarEvents updates in place instead of duplicating\n";
$feed = [
    ['title' => 'Standup', 'date' => '2026-09-10', 'import_uid' => 'a', 'id' => 'evt_new1', 'created_at' => 'now'],
    ['title' => 'Retro', 'date' => '2026-09-11', 'import_uid' => 'b', 'id' => 'evt_new2', 'created_at' => 'now'],
];
[$events, $counts] = syncCalendarEvents([], $feed, 'cal_1');
assert_eq($counts['added'], 2, 'First sync adds both');
assert_eq($counts['updated'], 0, 'Nothing to update on a first sync');
assert_eq(count($events), 2, 'Two events stored');
assert_eq($events[0]['calendar_id'], 'cal_1', 'Events are stamped with the calendar');

// The same feed again must not grow the calendar
$feed2 = [
    ['title' => 'Standup', 'date' => '2026-09-10', 'import_uid' => 'a', 'id' => 'evt_other1', 'created_at' => 'later'],
    ['title' => 'Retro (moved)', 'date' => '2026-09-12', 'import_uid' => 'b', 'id' => 'evt_other2', 'created_at' => 'later'],
];
[$events2, $counts2] = syncCalendarEvents($events, $feed2, 'cal_1');
assert_eq($counts2['added'], 0, 'Re-syncing the same feed adds nothing');
assert_eq($counts2['updated'], 2, 'Both events updated in place');
assert_eq(count($events2), 2, 'Still two events, not four');
assert_eq($events2[0]['id'], $events[0]['id'], 'The stored id survives a re-sync');
assert_eq($events2[0]['created_at'], 'now', 'created_at is when we first saw it, not when we last synced');
assert_eq($events2[1]['title'], 'Retro (moved)', 'A changed title is taken from the feed');
assert_eq($events2[1]['date'], '2026-09-12', 'A moved event moves');

// ============================================================
echo "\nTest 27: syncCalendarEvents removes what the feed dropped, keeps everything else\n";
$mine = ['id' => 'evt_mine', 'title' => 'Dentist', 'date' => '2026-09-10'];
$otherCal = ['id' => 'evt_other', 'title' => 'From another feed', 'date' => '2026-09-10', 'calendar_id' => 'cal_2', 'import_uid' => 'a'];
$stored = array_merge([$mine, $otherCal], $events);
[$events3, $counts3] = syncCalendarEvents($stored, [$feed[0]], 'cal_1');
assert_eq($counts3['removed'], 1, 'The event the feed no longer lists is removed');
assert_eq($counts3['updated'], 1, 'The surviving event is updated');
assert_eq(count($events3), 3, 'Own event and the other calendar are untouched');
$titles = array_map(fn($e) => $e['title'], $events3);
assert_true(in_array('Dentist', $titles, true), 'A hand-made event is never touched by a sync');
assert_true(in_array('From another feed', $titles, true), 'Another calendar sharing a UID is not touched');

// ============================================================
echo "\nTest 28: a ticked-off imported task stays ticked across a re-sync\n";
$stored = [['id' => 'evt_1', 'title' => 'Standup', 'date' => '2026-09-10', 'import_uid' => 'a', 'calendar_id' => 'cal_1', 'completed' => true]];
[$events4, ] = syncCalendarEvents($stored, [$feed[0]], 'cal_1');
assert_eq($events4[0]['completed'], true, 'completed survives a re-sync');

// ============================================================
echo "\nTest 29: syncCalendarEvents matches an event that has no UID\n";
// Not every feed writes a UID; without a fallback key each refresh appends a copy
$noUid = [['title' => 'Yoga', 'date' => '2026-09-15', 'start_time' => '18:00', 'id' => 'evt_x', 'created_at' => 'now']];
[$e1, ] = syncCalendarEvents([], $noUid, 'cal_1');
[$e2, $c2] = syncCalendarEvents($e1, $noUid, 'cal_1');
assert_eq($c2['added'], 0, 'A UID-less event is matched by title, date and time');
assert_eq(count($e2), 1, 'It is not duplicated');
// The same feed listing one event twice must not store it twice either
[$e3, $c3] = syncCalendarEvents([], array_merge($noUid, $noUid), 'cal_1');
assert_eq(count($e3), 1, 'A feed repeating an event stores it once');

// ============================================================
echo "\nTest 30: findCalendar\n";
$cals = [['id' => 'cal_1', 'label' => 'Work'], ['id' => 'cal_2', 'label' => 'Home']];
assert_eq(findCalendar($cals, 'cal_2')['label'], 'Home', 'Finds by id');
assert_eq(findCalendar($cals, 'cal_9'), null, 'Missing id is null');

// ============================================================
echo "\nTest 31: generateICS writes a LOCATION, and only when there is one\n";
$ics = generateICS([
    ['id' => 'evt_loc', 'title' => 'Standup', 'date' => '2026-09-18', 'type' => 'meeting', 'all_day' => false, 'completed' => false, 'recurrence' => 'none', 'location' => 'Drottninggatan 1, Stockholm'],
]);
assert_contains($ics, 'LOCATION:Drottninggatan 1\, Stockholm', 'Address exported, comma escaped');
$ics = generateICS([
    ['id' => 'evt_noloc', 'title' => 'Standup', 'date' => '2026-09-18', 'type' => 'meeting', 'all_day' => false, 'completed' => false, 'recurrence' => 'none'],
]);
assert_eq(str_contains($ics, 'LOCATION:'), false, 'No LOCATION line for an event without one');

// ============================================================
echo "\nTest 32: parseIcs reads LOCATION and unescapes it\n";
// The address becomes a map query, so the feed's backslashes must not survive:
// searching for "Street 1\, 12345 City" finds nothing.
$ics = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nSUMMARY:Dentist\r\nLOCATION:Tandl\u{e4}kargatan 5\\, 111 22 Stockholm\\; SE\r\nDTSTART:20260918T090000\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
$parsed = parseIcs($ics);
assert_eq(count($parsed), 1, 'One event parsed');
assert_eq($parsed[0]['location'], "Tandl\u{e4}kargatan 5, 111 22 Stockholm; SE", 'Escaped comma and semicolon are undone');

echo "\nTest 33: a folded LOCATION line is unfolded, and an event without one has no location\n";
$ics = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nSUMMARY:Long\r\nLOCATION:Some Very Long Conference Centre\\,\r\n  Hall B\r\nDTSTART:20260918T090000\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
$parsed = parseIcs($ics);
assert_eq($parsed[0]['location'], 'Some Very Long Conference Centre, Hall B', 'Folded continuation joined');
$ics = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nSUMMARY:Bare\r\nDTSTART:20260918T090000\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
$parsed = parseIcs($ics);
assert_eq(isset($parsed[0]['location']), false, 'No location key when the feed writes none');

echo "\nTest 34: an address survives an export/import round trip unchanged\n";
// generateICS escapes ':' as well (see the SUMMARY escaping test above), so a
// location with one comes back with a stray backslash unless parseIcs undoes it.
$addr = 'Main St: Suite 3, Gate 7; Level 2';
$ics = generateICS([
    ['id' => 'evt_rt', 'title' => 'Site visit', 'date' => '2026-09-18', 'type' => 'meeting', 'all_day' => false, 'completed' => false, 'recurrence' => 'none', 'location' => $addr],
]);
$parsed = parseIcs($ics);
assert_eq($parsed[0]['location'], $addr, 'Round trip is lossless');

// ============================================================
echo "\nTest 34b: SUMMARY and DESCRIPTION are unescaped\n";
$ics = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:esc1\r\nDTSTART;VALUE=DATE:20261208\r\nSUMMARY:Japan\\, Osaka\\; trip\r\nDESCRIPTION:Line one\\nLine\\, two\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
$parsed = parseIcs($ics);
assert_eq($parsed[0]['title'], 'Japan, Osaka; trip', 'Escaped comma and semicolon in SUMMARY are decoded');
assert_eq($parsed[0]['description'], 'Line one Line, two', 'DESCRIPTION is decoded, newline becomes a space');
$round = parseIcs(generateICS([['id' => 'r1', 'title' => 'A, B; C: D', 'description' => 'x, y', 'date' => '2026-12-08', 'all_day' => true, 'type' => 'task']]));
assert_eq($round[0]['title'], 'A, B; C: D', 'A title survives an export/import round trip');

echo "\nTest 35: icsUnescapeText\n";
assert_eq(icsUnescapeText('A\\nB'), 'A B', 'An escaped newline becomes a space');
assert_eq(icsUnescapeText('C:\\\\path\\nx'), 'C:\\path x', 'An escaped backslash is not re-read as the next escape');
assert_eq(icsUnescapeText('  padded  '), 'padded', 'Trimmed');

// ============================================================
echo "\nTest 36: expandRecurrence handles exdates, overrides, and completed_dates\n";
$today = date('Y-m-d');
$nextWeek = date('Y-m-d', strtotime('+7 days'));
$twoWeeks = date('Y-m-d', strtotime('+14 days'));
$res = expandRecurrence([[
    'id' => 'evt_ex',
    'title' => 'Standup',
    'date' => $today,
    'type' => 'meeting',
    'start_time' => '09:00',
    'recurrence' => 'weekly',
    'recurrence_end' => $twoWeeks,
    'exdates' => [$nextWeek],
    'completed_dates' => [$today],
    'overrides' => [$twoWeeks => ['title' => 'Special Standup', 'start_time' => '10:30']]
]]);
assert_eq(count($res), 2, 'Exdate skipped one of 3 occurrences');
assert_eq($res[0]['completed'], true, 'First occurrence marked completed via completed_dates');
assert_eq($res[1]['title'], 'Special Standup', 'Third occurrence overridden title');
assert_eq($res[1]['start_time'], '10:30', 'Third occurrence overridden time');

echo "\nTest 37: expandRecurrence handles COUNT and monthly BYSETPOS\n";
$resCount = expandRecurrence([[
    'id' => 'evt_cnt',
    'title' => 'Limited',
    'date' => $today,
    'type' => 'task',
    'recurrence' => 'daily',
    'recurrence_count' => 3
]]);
assert_eq(count($resCount), 3, 'COUNT=3 stops at 3 occurrences');

$firstOfMonth = date('Y-m-01');
$resPos = expandRecurrence([[
    'id' => 'evt_pos',
    'title' => 'Last Friday',
    'date' => $firstOfMonth,
    'type' => 'meeting',
    'recurrence' => 'monthly',
    'recurrence_byday' => 'FR',
    'recurrence_bysetpos' => -1,
    'recurrence_count' => 2
]]);
assert_eq(count($resPos), 2, 'Monthly BYSETPOS=-1 emitted 2 occurrences');
assert_eq(date('N', strtotime($resPos[0]['date'])), '5', 'First occurrence is a Friday');

echo "\nTest 38: parseIcs & generateICS handle EXDATE, ATTENDEE, and VALARM\n";
$icsRich = generateICS([[
    'id' => 'evt_rich',
    'title' => 'Sync',
    'date' => '2026-10-01',
    'start_time' => '14:00',
    'end_time' => '15:00',
    'type' => 'meeting',
    'all_day' => false,
    'recurrence' => 'weekly',
    'exdates' => ['2026-10-08'],
    'attendees' => [['email' => 'alice@example.com', 'name' => 'Alice']],
    'reminder_minutes' => 30,
]]);
$parsedRich = parseIcs($icsRich);
assert_eq($parsedRich[0]['exdates'], ['2026-10-08'], 'EXDATE round-tripped');
assert_eq($parsedRich[0]['attendees'][0]['email'], 'alice@example.com', 'ATTENDEE email round-tripped');
assert_eq($parsedRich[0]['reminder_minutes'], 30, 'VALARM trigger round-tripped');

echo "\nTest 39: extractMeetingUrl and resolveBaseEventId\n";
assert_eq(extractMeetingUrl('https://meet.google.com/abc-defg-hij', ''), 'https://meet.google.com/abc-defg-hij', 'Extracts Google Meet URL');
assert_eq(extractMeetingUrl('', 'Join https://zoom.us/j/123456789 now.'), 'https://zoom.us/j/123456789', 'Extracts Zoom URL from description');
assert_eq(extractMeetingUrl('Office', 'No link'), null, 'Returns null when no meeting URL');
assert_eq(resolveBaseEventId('evt_abc123_20261121'), 'evt_abc123', 'Strips occurrence date suffix');
assert_eq(resolveBaseEventId('evt_abc123'), 'evt_abc123', 'Leaves base ID intact');

echo "\nTest 40: withLockedData atomically updates JSON\n";
$tmpJson = sys_get_temp_dir() . '/planner_lock_test_' . bin2hex(random_bytes(4)) . '.json';
$tx = withLockedData($tmpJson, function ($d) {
    $d['events'][] = ['id' => 'evt_1', 'title' => 'Locked'];
    return ['save' => true, 'data' => $d, 'response' => 'ok'];
});
assert_eq($tx['ok'], true, 'withLockedData succeeded');
$readBack = json_decode(file_get_contents($tmpJson), true);
assert_eq($readBack['events'][0]['title'], 'Locked', 'Data persisted atomically');
@unlink($tmpJson);
@unlink($tmpJson . '.lock');

echo "\nTest 41: dueReminders\n";
date_default_timezone_set('Europe/Berlin');
$at = fn($t) => strtotime('2026-12-22 ' . $t);
$cal = ['settings' => ['gotify_enabled' => true], 'events' => [
    ['id' => 'a', 'title' => 'Dentist', 'date' => '2026-12-22', 'start_time' => '14:00', 'location' => 'Solna'],
    ['id' => 'b', 'title' => 'Early', 'date' => '2026-12-22', 'start_time' => '14:00', 'reminder_minutes' => 60],
    ['id' => 'c', 'title' => 'Never', 'date' => '2026-12-22', 'start_time' => '14:00', 'reminder_minutes' => -1],
    ['id' => 'd', 'title' => 'Done', 'date' => '2026-12-22', 'start_time' => '14:00', 'completed' => true],
    ['id' => 'e', 'title' => 'All day', 'date' => '2026-12-22', 'start_time' => '14:00', 'all_day' => true],
]];
$titles = fn($now, $sent = [], $c = null) => array_column(dueReminders($c ?? $cal, $sent, $now), 'title');
assert_eq($titles($at('12:59')), [], 'Nothing is due yet');
assert_eq($titles($at('13:00')), ['Early'], 'An event\'s own lead time wins over the default');
assert_eq($titles($at('13:45')), ['Dentist', 'Early'], 'Default is 15 minutes; never, done and all-day are skipped');
assert_eq($titles($at('14:01')), [], 'Not after the start');
$first = dueReminders($cal, [], $at('13:45'))[0];
assert_eq($first['message'], 'Starting at 14:00 · Solna', 'Time and place in the message');
assert_eq($titles($at('13:46'), [$first['key'] => 1]), ['Early'], 'A sent reminder is not repeated');
assert_eq($titles($at('13:45'), [], ['settings' => [], 'events' => $cal['events']]), [], 'Off unless switched on');

echo "\nTest 42: appCalendars\n";
require_once __DIR__ . '/../src/AppCalendars.php';
$www = sys_get_temp_dir() . '/planner_apps_' . bin2hex(random_bytes(4));
foreach (['hemkoll/src', 'hemkoll/data', 'housematch/src', 'housematch/data/viewings', 'travel/data/watches'] as $d) mkdir("$www/$d", 0775, true);
$real = dirname(__DIR__, 2);
copy("$real/hemkoll/src/Hemkoll.php", "$www/hemkoll/src/Hemkoll.php");
copy("$real/housematch/src/Viewings.php", "$www/housematch/src/Viewings.php");
touch("$www/hemkoll/config.php");
$put = fn($f, $d) => file_put_contents("$www/$f", json_encode($d));
$put('hemkoll/data/Ann.json', ['items' => [['id' => 'i1', 'name' => 'Diskmaskin', 'warrantyEnd' => '2027-05-01'], ['id' => 'i2', 'name' => 'Gammal', 'warrantyEnd' => '2020-01-01']],
    'jobs' => [['id' => 'j1', 'name' => 'Rensa filter', 'itemId' => 'i1', 'interval' => ['unit' => 'months', 'every' => 1], 'lastDone' => '2026-12-10', 'notes' => ''],
               ['id' => 'j2', 'name' => 'Sen', 'itemId' => null, 'interval' => ['unit' => 'days', 'every' => 1], 'lastDone' => '2026-12-01', 'notes' => '']]]);
$put('housematch/data/viewings/ann+bo.json', ['h1' => ['when' => '2027-01-03T23:30', 'status' => 'booked', 'address' => 'Gatan 1', 'municipality' => 'Tyresö', 'url' => 'https://x/1', 'note' => ''],
    'h2' => ['when' => '2027-01-04T10:00', 'status' => 'passed', 'address' => 'Gatan 2', 'municipality' => '', 'url' => '', 'note' => '']]);
$trip = ['active' => true, 'id' => 't1', 'label' => 'Prag', 'origin' => 'STO', 'destination' => 'PRG', 'depart_from' => '2027-08-26', 'depart_to' => '2027-08-26', 'return_from' => '2027-08-29', 'return_to' => '2027-08-29', 'currency' => 'SEK', 'hits' => [['price' => 1250], ['price' => 1400]]];
$put('travel/data/watches/Ann.json', [$trip, ['id' => 't2', 'return_to' => '2027-09-05'] + $trip, ['id' => 't3', 'active' => false] + $trip]);
$apps = appCalendars('Ann', ['app:travel'], '2026-12-22', $www);
$by = array_column($apps['events'], null, 'title');
assert_eq(array_keys($by), ['Sen', 'Rensa filter (Diskmaskin)', 'Garantin går ut: Diskmaskin', 'Visning: Gatan 1', '✈ Prag'], 'jobs, a live warranty, a viewing and a trip with fixed dates');
assert_eq($by['Sen']['date'], '2026-12-22', 'an overdue job is shown today');
assert_eq($by['Rensa filter (Diskmaskin)']['date'], '2027-01-10', 'a job is shown on its due date');
assert_eq([$by['Visning: Gatan 1']['start_time'], $by['Visning: Gatan 1']['end_time'], $by['Visning: Gatan 1']['all_day']], ['23:30', '23:59', false], 'a late viewing ends the same day');
assert_eq([$by['✈ Prag']['date'], $by['✈ Prag']['end_date'], str_contains($by['✈ Prag']['description'], '1 250 SEK')], ['2027-08-26', '2027-08-29', true], 'trip dates and lowest price');
assert_eq(array_column($apps['calendars'], 'visible', 'id'), ['app:hemkoll' => true, 'app:housematch' => true, 'app:travel' => false], 'a hidden calendar stays listed');
assert_eq(array_unique(array_column($apps['events'], 'readonly')), [true], 'everything is read-only');
assert_eq(count(appCalendars('bo', [], '2026-12-22', $www)['events']), 1, 'the partner sees the viewing, and nothing else of mine');
assert_eq(appCalendars('nobody', [], '2026-12-22', $www), ['calendars' => [], 'events' => []], 'nothing for a stranger');
$viewing = ['settings' => ['gotify_enabled' => true], 'events' => $apps['events']];
date_default_timezone_set('Europe/Berlin');
assert_eq(array_column(dueReminders($viewing, [], strtotime('2027-01-03 23:15')), 'title'), ['Visning: Gatan 1'], 'a viewing reminds like an event');
exec('rm -rf ' . escapeshellarg($www));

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

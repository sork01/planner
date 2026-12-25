<?php
// php tests/PollsTest.php
define('DATA_DIR', sys_get_temp_dir() . '/planner_polls_' . getmypid() . '/');
mkdir(DATA_DIR);
date_default_timezone_set('Europe/Berlin');
require __DIR__ . '/../src/PlannerFunctions.php';
require __DIR__ . '/../src/Polls.php';
register_shutdown_function(function () { foreach (glob(DATA_DIR . '*') as $f) unlink($f); rmdir(DATA_DIR); });
$n = $bad = 0;
function same($want, $got, $what) {
    global $n, $bad;
    $n++;
    if ($want === $got) return;
    $bad++;
    echo "FAIL $what: want " . json_encode($want) . ", got " . json_encode($got) . "\n";
}
$now = strtotime('2027-01-07 12:00');
$at = strtotime('2027-01-08 18:00');

for ($i = 0; $i < 50; $i++) same(true, pollId($x = pollNewId()) === $x, "an id is valid: $x");
foreach (['', 'abc', '../../../../x', 'abcdefghjkm0', "abcdefghjkmn\n", null, ['a']] as $x) same(null, pollId($x), 'no id');

same('a b', pollText("  a\t\n b\u{202E} ", 40), 'one line, no hidden letters');
same("a\nb", pollText("a\r\nb\0", 40, true), 'lines are kept where they may be');
same('', pollText("\xff\xfe", 40), 'not text');
foreach ([[['at' => $at, 'min' => 60], true], [['at' => (string)$at, 'min' => 60], false], [['at' => $now - 7200, 'min' => 60], false], [['at' => $at, 'min' => 0], false], [['at' => $at, 'min' => 100000], false],
    [['day' => '2027-01-08'], true], [['day' => '2027-02-30'], false], [['day' => '2020-01-01'], false], [['day' => ['x']], false], ['x', false]] as [$o, $ok]) same($ok, pollOption($o, $now) !== null, 'time ' . json_encode($o));

$in = ['title' => ' Dinner ', 'place' => 'Home', 'zone' => 'Europe/Stockholm', 'options' => [['at' => $at + 86400, 'min' => 120], ['at' => $at, 'min' => 120], ['at' => $at, 'min' => 120]]];
$poll = pollMake($in, 'Eva', 'Eva', $now);
same(['Dinner', [$at, $at + 86400], ['o0', 'o1']], [$poll['title'], array_column($poll['options'], 'at'), array_column($poll['options'], 'id')], 'in order, once each');
foreach ([['title' => ''], ['options' => []], ['options' => [['at' => 1, 'min' => 5]]], ['options' => 'x'], ['options' => array_map(fn($i) => ['at' => $at + $i * 60, 'min' => 60], range(1, 21))]] as $x) same(true, is_string(pollMake($x + $in, 'Eva', 'Eva', $now)), 'refused');
same('Europe/Berlin', pollMake(['zone' => 'Mars/One'] + $in, 'Eva', 'Eva', $now)['zone'], 'an unknown zone');

[$one, $key] = pollAnswer($poll, ['name' => 'Bo', 'votes' => ['o0' => 'yes', 'o1' => 'perhaps', 'x' => 'yes']], $now);
same(['o0' => 'yes'], $one['answers'][0]['votes'], 'only what was asked');
same(true, is_string(pollAnswer($one, ['name' => 'bo', 'votes' => ['o0' => 'no']], $now)), 'nobody answers for Bo');
[$two, $again] = pollAnswer($one, ['name' => 'Bosse', 'votes' => ['o1' => 'yes'], 'key' => $key], $now);
same([1, 'Bosse', ['o1' => 'yes'], $key], [count($two['answers']), $two['answers'][0]['name'], $two['answers'][0]['votes'], $again], 'Bo changes the answer');
same(2, count(pollAnswer($one, ['name' => 'Cia', 'votes' => ['o1' => 'no'], 'key' => str_repeat('a', 32)], $now)[0]['answers']), 'a wrong key is a new person');
foreach ([['name' => ' ', 'votes' => ['o0' => 'yes']], ['name' => 'D', 'votes' => []], ['name' => 'D', 'votes' => 'yes']] as $x) same(true, is_string(pollAnswer($poll, $x, $now)), 'refused');
same(true, is_string(pollAnswer(['chosen' => 'o0'] + $poll, ['name' => 'D', 'votes' => ['o0' => 'yes']], $now)), 'too late');
$full = $poll;
for ($i = 0; $i < POLL_MAX_ANSWERS; $i++) $full = pollAnswer($full, ['name' => "P$i", 'votes' => ['o0' => 'yes']], $now)[0];
same(true, is_string(pollAnswer($full, ['name' => 'Last', 'votes' => ['o0' => 'yes']], $now)), 'full');

$view = pollView('abc', $one, $key);
same([true, false], [$view['answers'][0]['mine'], str_contains(json_encode($view), hash('sha256', $key)) || isset($view['owner'])], 'no keys go out');

$e = pollEvent($one, $one['options'][0]);
same(['2027-01-08', '18:00', '20:00', null, false, 'Coming: Bo', 'Home'], [$e['date'], $e['start_time'], $e['end_time'], $e['end_date'], $e['all_day'], $e['description'], $e['location']], 'the event');
same('2027-01-09 01:00', (fn($e) => $e['date'] . ' ' . $e['start_time'])(pollEvent(['zone' => 'Asia/Manila'] + $one, $one['options'][0])), 'in the owner’s time zone');
same(['2027-01-08', '02:00', '2027-01-09'], (fn($e) => [$e['date'], $e['end_time'], $e['end_date']])(pollEvent($one, ['id' => 'o0', 'at' => strtotime('2027-01-08 22:00'), 'min' => 240])), 'past midnight');
same([true, '2027-01-08'], (fn($e) => [$e['all_day'], $e['date']])(pollEvent($one, ['id' => 'o0', 'day' => '2027-01-08'])), 'a whole day');
$ics = pollIcs('abc', ['title' => 'Dinner; with, all', 'note' => str_repeat('å', 200)] + $one, $one['options'][0]);
same([true, true, true], [str_contains($ics, "DTSTART:20270108T170000Z\r\nDTEND:20270108T190000Z"), str_contains($ics, 'SUMMARY:Dinner\; with\, all'), max(array_map('strlen', explode("\r\n", $ics))) <= 75], 'the calendar file');
same('Dinner; with, all', parseIcs($ics)[0]['title'] ?? null, 'and Planner can read it');

withLockedData(pollFile('abcdefghjkmn'), fn() => ['save' => true, 'data' => $one]);
withLockedData(pollFile('abcdefghjkmp'), fn() => ['save' => true, 'data' => ['owner' => 'Bo'] + $one]);
same(['abcdefghjkmn'], array_keys(pollsOf('Eva', $now)), 'one’s own');
same([[], false], [pollsOf('Eva', $now + 70 * 86400), is_file(pollFile('abcdefghjkmn'))], 'old ones go');
echo "$n checks, $bad failed\n";
exit($bad ? 1 : 0);

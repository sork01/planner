<?php
/** "Find a time": somebody suggests some times, others say which ones suit them. One file per question. */

const POLL_ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';      // no letters that look like others
const POLL_MAX_OPTIONS = 20;
const POLL_MAX_ANSWERS = 40;
const POLL_MAX_OPEN = 40;                                     // per person
const POLL_KEEP_DAYS = 60;                                    // after the last suggested time

function pollId(mixed $s): ?string {
    return is_string($s) && preg_match('/^[a-hjkmnp-z2-9]{12}$/D', $s) ? $s : null;
}

function pollNewId(): string {
    $id = '';
    for ($i = 0; $i < 12; $i++) $id .= POLL_ALPHABET[random_int(0, strlen(POLL_ALPHABET) - 1)];
    return $id;
}

/** In milliseconds: an answer in the same second as the owner's last look is still new. */
function pollStamp(): int {
    return (int)(microtime(true) * 1000);
}

function pollFile(string $id): string {
    return DATA_DIR . "poll_$id.json";
}

/** One line of text: no control characters, no more than $max letters. */
function pollText(mixed $s, int $max, bool $lines = false): string {
    if (!is_string($s) || !mb_check_encoding($s, 'UTF-8')) return '';
    $s = $lines ? preg_replace('/[^\P{C}\n]/u', '', str_replace("\r", '', $s)) : preg_replace('/[\p{C}\s]+/u', ' ', $s);
    return mb_substr(trim($s), 0, $max);
}

/** A suggestion is a moment ({at, min}: seconds since 1970 and minutes) or a whole day ({day}). Null when it is neither. */
function pollOption(mixed $o, int $now): ?array {
    if (!is_array($o)) return null;
    if (isset($o['day'])) {
        $d = is_string($o['day']) ? DateTimeImmutable::createFromFormat('!Y-m-d', $o['day']) : false;
        return $d && $d->format('Y-m-d') === $o['day'] && $d->getTimestamp() > $now - 2 * 86400 && $d->getTimestamp() < $now + 2 * 366 * 86400 ? ['day' => $o['day']] : null;
    }
    $at = $o['at'] ?? null;
    $min = $o['min'] ?? null;
    return is_int($at) && is_int($min) && $at > $now - 3600 && $at < $now + 2 * 366 * 86400 && $min >= 5 && $min <= 24 * 60 ? ['at' => $at, 'min' => $min] : null;
}

/** When it is over, as seconds. */
function pollEnds(array $option): int {
    return isset($option['day']) ? strtotime($option['day'] . ' 23:59:59') : $option['at'] + $option['min'] * 60;
}

/** The question as it is kept, or what is wrong with it. */
function pollMake(array $in, string $owner, string $name, int $now): array|string {
    $title = pollText($in['title'] ?? '', 100);
    if ($title === '') return 'Say what it is about';
    $options = [];
    foreach (is_array($in['options'] ?? null) ? $in['options'] : [] as $o) {
        $o = pollOption($o, $now);
        if (!$o) return 'One of the times is in the past, or is not a time';
        $options[json_encode($o)] = $o;
    }
    if (count($options) < 1) return 'Suggest at least one time';
    if (count($options) > POLL_MAX_OPTIONS) return 'That is more than ' . POLL_MAX_OPTIONS . ' times';
    $options = array_values($options);
    usort($options, fn($a, $b) => pollEnds($a) <=> pollEnds($b));
    foreach ($options as $i => $o) $options[$i] = ['id' => 'o' . $i] + $o;
    $zone = is_string($in['zone'] ?? null) && in_array($in['zone'], timezone_identifiers_list(DateTimeZone::ALL_WITH_BC), true) ? $in['zone'] : date_default_timezone_get();
    return ['owner' => $owner, 'name' => pollText($name, 40), 'title' => $title, 'place' => pollText($in['place'] ?? '', 120), 'note' => pollText($in['note'] ?? '', 500, true),
        'zone' => $zone, 'created' => $now, 'seen' => pollStamp(), 'options' => $options, 'answers' => [], 'chosen' => null];
}

/** Puts an answer in the question. Returns [question, key], or what is wrong. A known key changes its own answer. */
function pollAnswer(array $poll, array $in, int $now): array|string {
    if ($poll['chosen'] !== null) return 'The time is already decided';
    $name = pollText($in['name'] ?? '', 40);
    if ($name === '') return 'Write your name first';
    $votes = [];
    foreach ($poll['options'] as $o) {
        $v = is_array($in['votes'] ?? null) ? ($in['votes'][$o['id']] ?? '') : '';
        if (in_array($v, ['yes', 'maybe', 'no'], true)) $votes[$o['id']] = $v;
    }
    if (!$votes) return 'Tick at least one time first';
    $key = is_string($in['key'] ?? null) && preg_match('/^[a-f0-9]{32}$/D', $in['key']) ? $in['key'] : null;
    $mine = null;
    foreach ($poll['answers'] as $i => $a) {
        if ($key && hash_equals($a['key'], hash('sha256', $key))) $mine = $i;
        elseif (mb_strtolower($a['name']) === mb_strtolower($name)) return "$name has already answered. Use another name, or open the link where you answered first to change it";
    }
    if ($mine === null) {
        if (count($poll['answers']) >= POLL_MAX_ANSWERS) return 'No more answers fit here';
        $key = bin2hex(random_bytes(16));
        $mine = count($poll['answers']);
    }
    $poll['answers'][$mine] = ['name' => $name, 'key' => hash('sha256', $key), 'votes' => $votes, 'at' => pollStamp()];
    return [$poll, $key];
}

/** What people with the link see: no keys and no account name. */
function pollView(string $id, array $poll, ?string $key = null): array {
    $hash = $key ? hash('sha256', $key) : null;
    return ['id' => $id, 'from' => $poll['name'], 'title' => $poll['title'], 'place' => $poll['place'], 'note' => $poll['note'], 'zone' => $poll['zone'], 'options' => $poll['options'], 'chosen' => $poll['chosen'],
        'answers' => array_map(fn($a) => ['name' => $a['name'], 'votes' => (object)$a['votes'], 'at' => $a['at'], 'mine' => $hash !== null && hash_equals($a['key'], $hash)], $poll['answers'])];
}

function pollRead(string $id): ?array {
    $poll = is_file(pollFile($id)) ? json_decode((string)file_get_contents(pollFile($id)), true) : null;
    return isset($poll['options']) ? $poll : null;
}

/** Everything $owner has asked, newest first. Clears away what was over long ago. */
function pollsOf(string $owner, int $now): array {
    $all = [];
    foreach (glob(DATA_DIR . 'poll_*.json') as $f) {
        $id = pollId(substr(basename($f, '.json'), 5));
        $poll = $id ? pollRead($id) : null;
        if (!$poll || $poll['owner'] !== $owner) continue;
        if (max(array_map('pollEnds', $poll['options'])) < $now - POLL_KEEP_DAYS * 86400) { pollDelete($id); continue; }
        $all[$id] = $poll;
    }
    uasort($all, fn($a, $b) => $b['created'] <=> $a['created']);
    return $all;
}

function pollDelete(string $id): void {
    @unlink(pollFile($id));
    @unlink(pollFile($id) . '.lock');
}

/** The chosen time as an event in the owner's calendar, in the owner's own time zone. */
function pollEvent(array $poll, array $option): array {
    $who = array_column(array_filter($poll['answers'], fn($a) => in_array($a['votes'][$option['id']] ?? '', ['yes', 'maybe'], true)), 'name');
    $event = ['title' => $poll['title'], 'type' => 'meeting', 'location' => $poll['place'], 'color' => 'violet', 'completed' => false, 'recurrence' => 'none', 'recurrence_interval' => 1, 'recurrence_byday' => null,
        'description' => trim($poll['note'] . ($who ? "\nComing: " . implode(', ', $who) : '')), 'end_date' => null, 'all_day' => isset($option['day'])];
    if (isset($option['day'])) return $event + ['date' => $option['day'], 'start_time' => '', 'end_time' => ''];
    $zone = new DateTimeZone($poll['zone']);
    $from = (new DateTimeImmutable('@' . $option['at']))->setTimezone($zone);
    $to = $from->modify("+{$option['min']} minutes");
    if ($to->format('Y-m-d') !== $from->format('Y-m-d') && $to->format('H:i') !== '00:00') $event['end_date'] = $to->format('Y-m-d');
    return $event + ['date' => $from->format('Y-m-d'), 'start_time' => $from->format('H:i'), 'end_time' => $to->format('H:i') === '00:00' ? '23:59' : $to->format('H:i')];
}

/** The chosen time as a calendar file for the guests. */
function pollIcs(string $id, array $poll, array $option): string {
    $text = fn($s) => str_replace(["\\", ';', ',', "\n"], ["\\\\", '\;', '\,', '\n'], $s);
    $lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//gunning.se//Planner//EN', 'BEGIN:VEVENT', "UID:$id@gunning.se", 'DTSTAMP:' . gmdate('Ymd\THis\Z', $poll['created'])];
    if (isset($option['day'])) {
        $lines[] = 'DTSTART;VALUE=DATE:' . str_replace('-', '', $option['day']);
        $lines[] = 'DTEND;VALUE=DATE:' . date('Ymd', strtotime($option['day'] . ' +1 day'));
    } else {
        $lines[] = 'DTSTART:' . gmdate('Ymd\THis\Z', $option['at']);
        $lines[] = 'DTEND:' . gmdate('Ymd\THis\Z', $option['at'] + $option['min'] * 60);
    }
    $lines[] = 'SUMMARY:' . $text($poll['title']);
    if ($poll['place'] !== '') $lines[] = 'LOCATION:' . $text($poll['place']);
    if ($poll['note'] !== '') $lines[] = 'DESCRIPTION:' . $text($poll['note']);
    array_push($lines, 'END:VEVENT', 'END:VCALENDAR');
    $fold = function (string $l): string {                    // no line longer than 75 bytes, and no letter cut in two
        for ($out = [], $i = 0; $i < strlen($l); $i += strlen(end($out))) $out[] = mb_strcut($l, $i, 73);
        return implode("\r\n ", $out);
    };
    return implode("\r\n", array_map($fold, $lines)) . "\r\n";
}

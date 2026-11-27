<?php

// Server-side storage rules for the period tracker. Predictions are computed in
// js/period.js; this file only decides what may be written to {user}_period.json.
// It is a separate file from the events on purpose: nothing that exports or shares
// events (ICS export, the public tokenized feed, reminders) ever reads it.

const PERIOD_MIN_GAP = 10;       // two starts closer than this are one period logged twice
const PERIOD_MAX_DAYS = 21;      // longest single period accepted
const PERIOD_MAX_ENTRIES = 600;  // decades of history

/** Normalise stored data (a missing file arrives as ['events' => []]). */
function periodData($raw) {
    $periods = [];
    foreach (($raw['periods'] ?? []) as $p) {
        if (is_array($p) && periodDate($p['start'] ?? null)) {
            $periods[] = ['start' => $p['start'], 'end' => periodDate($p['end'] ?? null) ? $p['end'] : null];
        }
    }
    usort($periods, fn($a, $b) => strcmp($a['start'], $b['start']));
    $s = is_array($raw['settings'] ?? null) ? $raw['settings'] : [];
    return [
        'periods' => $periods,
        'settings' => [
            'cycle_length' => (int)($s['cycle_length'] ?? 28),
            'period_length' => (int)($s['period_length'] ?? 5),
            'show_on_calendar' => (bool)($s['show_on_calendar'] ?? true),
        ],
    ];
}

/** A real calendar date written as YYYY-MM-DD. */
function periodDate($s) {
    return is_string($s)
        && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $s, $m)
        && (int)$m[1] >= 2000
        && checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
}

/** Whole days from $a to $b (negative when $b is earlier). */
function periodDaysBetween($a, $b) {
    $utc = new DateTimeZone('UTC');
    return (int)(new DateTime($a, $utc))->diff(new DateTime($b, $utc))->format('%r%a');
}

/**
 * Add a period, or edit the one that starts on $originalStart.
 * Returns ['ok' => true, 'data' => ...] or ['ok' => false, 'message' => ...].
 */
function periodSave($data, $start, $end, $originalStart, $today) {
    $fail = fn($msg) => ['ok' => false, 'message' => $msg];
    if (!periodDate($start)) return $fail('Enter the first day of the period.');
    if ($end === '') $end = null;
    if ($end !== null && !periodDate($end)) return $fail('The last day is not a valid date.');
    // One day of slack: a phone east of the server is already on tomorrow.
    $limit = (new DateTime($today))->modify('+1 day')->format('Y-m-d');
    if ($start > $limit) return $fail('The first day cannot be in the future.');
    if ($end !== null) {
        if ($end < $start) return $fail('The last day is before the first day.');
        if ($end > $limit) return $fail('The last day cannot be in the future. Leave it empty until the period ends.');
        if (periodDaysBetween($start, $end) >= PERIOD_MAX_DAYS) {
            return $fail('A period can be at most ' . PERIOD_MAX_DAYS . ' days. Check the dates.');
        }
    }

    $periods = $data['periods'];
    if ($originalStart !== null && $originalStart !== '') {
        $kept = array_values(array_filter($periods, fn($p) => $p['start'] !== $originalStart));
        if (count($kept) === count($periods)) return $fail('That entry no longer exists. Reload the page.');
        $periods = $kept;
    }

    foreach ($periods as $p) {
        if (abs(periodDaysBetween($p['start'], $start)) < PERIOD_MIN_GAP) {
            return $fail('A period starting ' . $p['start'] . ' is already logged. Edit that entry instead.');
        }
        $overlaps = $p['start'] < $start
            ? $p['end'] !== null && $p['end'] >= $start
            : $end !== null && $end >= $p['start'];
        if ($overlaps) return $fail('Those dates overlap the period starting ' . $p['start'] . '.');
    }
    if (count($periods) >= PERIOD_MAX_ENTRIES) return $fail('The history is full. Delete old entries first.');

    $periods[] = ['start' => $start, 'end' => $end];
    usort($periods, fn($a, $b) => strcmp($a['start'], $b['start']));
    $data['periods'] = $periods;
    return ['ok' => true, 'data' => $data];
}

function periodDelete($data, $start) {
    $kept = array_values(array_filter($data['periods'], fn($p) => $p['start'] !== $start));
    if (count($kept) === count($data['periods'])) {
        return ['ok' => false, 'message' => 'No period is logged on that date.'];
    }
    $data['periods'] = $kept;
    return ['ok' => true, 'data' => $data];
}

/** Apply only the settings that were sent. */
function periodSettings($data, $incoming) {
    $ranges = ['cycle_length' => [15, 60, 'Cycle length'], 'period_length' => [1, 14, 'Period length']];
    foreach ($ranges as $key => [$min, $max, $label]) {
        if (!array_key_exists($key, $incoming)) continue;
        $v = filter_var($incoming[$key], FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
        if ($v === false) return ['ok' => false, 'message' => "$label must be between $min and $max days."];
        $data['settings'][$key] = $v;
    }
    if (array_key_exists('show_on_calendar', $incoming)) {
        $data['settings']['show_on_calendar'] = (bool)$incoming['show_on_calendar'];
    }
    return ['ok' => true, 'data' => $data];
}

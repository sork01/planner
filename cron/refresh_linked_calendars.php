#!/usr/bin/env php
<?php

/** Refresh every linked calendar. Intended to run from cron, never from HTTP. */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../src/PlannerFunctions.php';
require_once __DIR__ . '/../src/CalendarFeed.php';

function cronLoadData($file) {
    $data = json_decode((string)file_get_contents($file), true);
    return is_array($data) ? $data : null;
}

function cronSaveData($file, $data) {
    $tmp = $file . '.' . bin2hex(random_bytes(8)) . '.tmp';
    if (file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) === false) {
        @unlink($tmp);
        return false;
    }
    if (!rename($tmp, $file)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

// Avoid two cron invocations updating the same files at once. The HTTP API
// continues to use its atomic writes, so a partially written calendar is never
// exposed even if someone manually refreshes at the same time.
$lock = fopen(sys_get_temp_dir() . '/planner-linked-calendar-refresh.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "Linked-calendar refresh is already running.\n");
    exit(0);
}

$files = glob(DATA_DIR . '*_events.json') ?: [];
$stats = ['calendars' => 0, 'updated' => 0, 'errors' => 0, 'files' => 0];

foreach ($files as $file) {
    $data = cronLoadData($file);
    if ($data === null || empty($data['calendars']) || !is_array($data['calendars'])) continue;

    $changed = false;
    foreach ($data['calendars'] as &$calendar) {
        if (empty($calendar['id']) || empty($calendar['url'])) continue;
        $stats['calendars']++;
        $fetched = fetchCalendarFeed($calendar['url']);
        $now = date('Y-m-d H:i:s');

        if (!$fetched['ok']) {
            $calendar['last_sync'] = $now;
            $calendar['last_error'] = $fetched['message'];
            $changed = true;
            $stats['errors']++;
            // Do not log $calendar['url']: private iCal addresses are credentials.
            fwrite(STDERR, "Calendar {$calendar['id']} could not be refreshed: {$fetched['message']}\n");
            continue;
        }

        $label = calendarLabel($fetched['body'], $fetched['url']);
        $parsed = parseIcs($fetched['body'], 'Calendar: ' . $label);
        if (empty($parsed)) {
            $stats['errors']++;
            fwrite(STDERR, "Calendar {$calendar['id']} could not be refreshed: feed contains no events.\n");
            continue;
        }

        [$events, $counts] = syncCalendarEvents($data['events'] ?? [], $parsed, $calendar['id']);
        $data['events'] = $events;
        $calendar['url'] = $fetched['url'];
        $calendar['display_url'] = maskCalendarUrl($fetched['url']);
        if (empty($calendar['label_custom'])) $calendar['label'] = mb_substr($label, 0, 80);
        $calendar['last_sync'] = $now;
        $calendar['last_error'] = null;
        $calendar['event_count'] = count($parsed);
        $changed = true;
        $stats['updated'] += $counts['updated'];
    }
    unset($calendar);

    if ($changed) {
        $refreshedCals = $data['calendars'];
        $refreshedEvents = $data['events'];
        $res = withLockedData($file, function ($latest) use ($refreshedCals, $refreshedEvents) {
            // Merge updated linked calendars and their events while preserving any concurrent user edits to local events
            $linkedIds = [];
            foreach ($refreshedCals as $rc) {
                if (!empty($rc['id'])) $linkedIds[$rc['id']] = true;
            }
            $localEvents = array_values(array_filter($latest['events'] ?? [], fn($e) => empty($e['calendar_id']) || !isset($linkedIds[$e['calendar_id']])));
            $syncedEvents = array_values(array_filter($refreshedEvents, fn($e) => !empty($e['calendar_id']) && isset($linkedIds[$e['calendar_id']])));
            $latest['events'] = array_merge($localEvents, $syncedEvents);
            $latest['calendars'] = $refreshedCals;
            return ['save' => true, 'data' => $latest];
        });
        if ($res['ok']) {
            $stats['files']++;
        } else {
            $stats['errors']++;
            fwrite(STDERR, "Could not save refreshed linked calendars.\n");
        }
    }
}

fwrite(STDOUT, sprintf(
    "Linked-calendar refresh complete: %d calendars checked, %d events updated, %d errors, %d data files saved.\n",
    $stats['calendars'], $stats['updated'], $stats['errors'], $stats['files']
));
exit($stats['errors'] > 0 ? 1 : 0);

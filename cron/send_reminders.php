#!/usr/bin/env php
<?php

/** Push reminders for upcoming events, for users who switched it on. `--dry-run` only prints them. */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../src/PlannerFunctions.php';
require_once __DIR__ . '/../src/AppCalendars.php';
require_once __DIR__ . '/../../lib/gotify.php';

$dryRun = in_array('--dry-run', $argv, true);

$lock = fopen(sys_get_temp_dir() . '/planner-reminders.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0);
}

$sentFile = DATA_DIR . '.reminders_sent.json';
$sentMap = file_exists($sentFile) ? (json_decode((string)file_get_contents($sentFile), true) ?: []) : [];
$now = time();

// Prune sent entries older than 48h
foreach ($sentMap as $k => $ts) {
    if ($now - (int)$ts > 172800) unset($sentMap[$k]);
}

// The push goes to the server owner's phone, so nobody else's calendar may be reported there.
$sentCount = 0;
foreach (REMINDER_PUSH_USERS as $user) {
    $data = json_decode((string)@file_get_contents(DATA_DIR . $user . '_events.json'), true);
    if (!is_array($data)) continue;
    // House viewings have a time too; the other app calendars are all-day and never remind.
    $data['events'] = array_merge($data['events'] ?? [], appCalendars($user, [], date('Y-m-d'))['events']);
    foreach (dueReminders($data, $sentMap, $now) as $due) {
        if ($dryRun) {
            echo "would send: {$due['title']} / {$due['message']}\n";
        } elseif (sendGotify('📅 ' . $due['title'], $due['message'], 5)) {
            $sentMap[$due['key']] = $now;
            $sentCount++;
        }
    }
}
if ($dryRun) exit(0);

$tmp = $sentFile . '.' . bin2hex(random_bytes(6)) . '.tmp';
if (file_put_contents($tmp, json_encode($sentMap)) !== false) {
    @rename($tmp, $sentFile);
}

if ($sentCount > 0) {
    fwrite(STDOUT, "Sent {$sentCount} reminder(s).\n");
}

#!/usr/bin/env php
<?php

/** Send upcoming event reminders via Gotify for users who enabled it. */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../src/PlannerFunctions.php';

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

$files = glob(DATA_DIR . '*_events.json') ?: [];
$sentCount = 0;

foreach ($files as $file) {
    $data = json_decode((string)file_get_contents($file), true);
    if (!is_array($data)) continue;
    $settings = $data['settings'] ?? [];
    if (empty($settings['gotify_enabled']) || empty($settings['gotify_url']) || empty($settings['gotify_token'])) {
        continue;
    }
    $defaultMins = isset($settings['default_reminder_minutes']) && $settings['default_reminder_minutes'] !== ''
        ? intval($settings['default_reminder_minutes']) : 15;

    $expanded = expandRecurrence($data['events'] ?? []);
    foreach ($expanded as $evt) {
        if (!empty($evt['all_day']) || empty($evt['start_time']) || !empty($evt['completed'])) continue;
        $mins = isset($evt['reminder_minutes']) && $evt['reminder_minutes'] !== null && $evt['reminder_minutes'] !== ''
            ? intval($evt['reminder_minutes']) : $defaultMins;
        if ($mins < 0) continue;

        $startTs = strtotime($evt['date'] . ' ' . $evt['start_time'] . ':00');
        if (!$startTs) continue;
        $triggerTs = $startTs - ($mins * 60);
        // Fire if we are within [triggerTs, startTs]
        if ($now < $triggerTs || $now > $startTs) continue;

        $key = ($evt['id'] ?? '') . '@' . $evt['date'] . 'T' . $evt['start_time'] . '#' . $mins;
        if (isset($sentMap[$key])) continue;

        $url = rtrim((string)$settings['gotify_url'], '/') . '/message?token=' . urlencode((string)$settings['gotify_token']);
        $msg = 'Starting at ' . $evt['start_time'] . (!empty($evt['location']) ? ' · ' . $evt['location'] : '');
        $payload = json_encode([
            'title' => 'Planner: ' . ($evt['title'] ?? 'Event'),
            'message' => $msg,
            'priority' => 5,
        ]);
        $ctx = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\n",
                'content' => $payload,
                'timeout' => 5,
            ]
        ]);
        $resp = @file_get_contents($url, false, $ctx);
        if ($resp !== false) {
            $sentMap[$key] = $now;
            $sentCount++;
        }
    }
}

$tmp = $sentFile . '.' . bin2hex(random_bytes(6)) . '.tmp';
if (file_put_contents($tmp, json_encode($sentMap)) !== false) {
    @rename($tmp, $sentFile);
}

if ($sentCount > 0) {
    fwrite(STDOUT, "Sent {$sentCount} reminder(s).\n");
}

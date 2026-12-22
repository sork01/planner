#!/usr/bin/env php
<?php

$passed = 0;
$failed = 0;
$errors = [];
$base = 'https://localhost/planner/';
$ssoBase = 'https://localhost/sso/';
$cookieJar = sys_get_temp_dir() . '/planner_inttest_cookies.txt';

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
function assert_false($value, $msg = '') { assert_eq($value, false, $msg); }
function assert_not_null($value, $msg = '') { assert_eq($value !== null, true, $msg); }

function request($method, $path, $data = null, $csrf = null) {
    global $cookieJar;
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => $path,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_COOKIEFILE => $cookieJar,
        CURLOPT_COOKIEJAR => $cookieJar,
    ]);
    $headers = [];
    if ($csrf) $headers[] = 'X-CSRF-Token: ' . $csrf;
    if ($data !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        $headers[] = 'Content-Type: application/json';
    }
    if (!empty($headers)) curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $error = curl_error($ch);
    curl_close($ch);
    if ($error) return ['http_code' => 0, 'headers' => '', 'body' => '', 'error' => $error];
    return ['http_code' => $httpCode, 'headers' => substr($response, 0, $headerSize), 'body' => substr($response, $headerSize), 'error' => null];
}

function get($path) { return request('GET', $path); }
function post($path, $data = null, $csrf = null) { return request('POST', $path, $data, $csrf); }

function extract_csrf($html) {
    if (preg_match('/<meta name="csrf-token" content="([^"]+)">/', $html, $m)) return $m[1];
    return null;
}

// ============================================================
echo "=== Environment Check ===\n";
$check = get($base);
if ($check['error'] || $check['http_code'] === 0) {
    echo "SKIP: Server not reachable: " . ($check['error'] ?? 'no response') . "\n";
    exit(0);
}
echo "Server reachable (HTTP {$check['http_code']})\n";

// ============================================================
echo "\n=== Unauthenticated Tests ===\n";

echo "\nTest 1: Unauthenticated access redirects to SSO\n";
$res = get($base);
assert_true(in_array($res['http_code'], [302, 303, 307]), "Should redirect to SSO, got HTTP {$res['http_code']}");
assert_contains($res['headers'], 'Location: /sso/', 'Should redirect to /sso/');

echo "\nTest 2: Unauthenticated API redirects to SSO\n";
$res = get($base . 'api.php');
assert_contains($res['headers'], 'Location: /sso/', 'Should redirect to SSO');

// ============================================================
echo "\n=== Security Headers Tests ===\n";

echo "\nTest 3: .git directory is blocked\n";
$res = get($base . '.git/config');
assert_true(in_array($res['http_code'], [403, 404]), ".git blocked, got HTTP {$res['http_code']}");

echo "\nTest 4: .htaccess is blocked\n";
$res = get($base . '.htaccess');
assert_true(in_array($res['http_code'], [403, 404]), ".htaccess blocked, got HTTP {$res['http_code']}");

echo "\nTest 5: JSON files are blocked\n";
$res = get($base . 'data/Sork_events.json');
assert_true(in_array($res['http_code'], [403, 404]), "JSON data blocked, got HTTP {$res['http_code']}");

echo "\nTest 6: Static assets are served\n";
$res = get($base . 'js/app.js');
assert_true($res['http_code'] === 200 || $res['http_code'] === 304, 'JS should be accessible');

// ============================================================
echo "\n=== Setup: Register test user via SSO ===\n";

$testUser = 'inttest_' . bin2hex(random_bytes(4));
$testPassword = 'TestPass123!';

register_shutdown_function(function() {
    global $cookieJar, $testUser, $base;
    @unlink($cookieJar);
    exec("docker exec php8site sh -c 'rm -f /var/www/planner/data/{$testUser}_*' 2>/dev/null");
});

echo "Getting CSRF token from SSO...\n";
$res = get($ssoBase);
assert_eq($res['http_code'], 200, 'SSO page should load');
$csrf = extract_csrf($res['body']);
assert_not_null($csrf, 'Should extract CSRF token');
echo "  CSRF token: " . substr($csrf, 0, 16) . "...\n";

echo "Registering test user '$testUser'...\n";
$res = post($ssoBase . 'api.php?action=register', [
    'invite' => trim((string)@file_get_contents(__DIR__ . '/../../sso/data/.test_invite')), 'username' => $testUser,
    'password' => $testPassword,
    'email' => '',
], $csrf);
assert_eq($res['http_code'], 200, 'Registration should return 200');
$body = json_decode($res['body'], true);
assert_true($body['success'] ?? false, 'Registration should succeed');
echo "  User registered successfully\n";

// ============================================================
echo "\n=== Authenticated Tests ===\n";

echo "\nTest 7: Authenticated page loads\n";
$res = get($base);
assert_eq($res['http_code'], 200, 'Authenticated page should load');

echo "\nTest 8: API POST without CSRF returns 403\n";
$res = post($base . 'api.php', ['action' => 'list']);
assert_eq($res['http_code'], 403, 'No-CSRF POST returns 403');

echo "\nTest 9: API POST with valid CSRF and add event\n";
$res = get($base);
$csrf2 = extract_csrf($res['body']);
assert_not_null($csrf2, 'Should extract CSRF from planner page');

$res = post($base . 'api.php', [
    'action' => 'add',
    'event' => [
        'title' => 'Test Event',
        'date' => date('Y-m-d'),
        'type' => 'task',
    ],
], $csrf2);
assert_eq($res['http_code'], 200, 'Add event should respond');
$body = json_decode($res['body'], true);
assert_true(($body['status'] ?? '') === 'success', 'Event should be created');

echo "\nTest 10: API POST with unknown action returns error\n";
$res = post($base . 'api.php', ['action' => 'nonexistent'], $csrf2);
$body = json_decode($res['body'], true);
assert_eq($body['status'] ?? '', 'error', 'Unknown action returns error');
assert_eq($body['message'] ?? '', 'Unknown action', 'Unknown action message');

echo "\nTest 11: GET api.php without CSRF succeeds (read-only, not CSRF-gated)\n";
$res = get($base . 'api.php');
assert_eq($res['http_code'], 200, 'GET without CSRF returns 200');

echo "\nTest 12: GET export_ics without CSRF succeeds (real <a> navigation can't set headers)\n";
$res = get($base . 'api.php?action=export_ics');
assert_eq($res['http_code'], 200, 'export_ics without CSRF returns 200');
assert_contains($res['body'] ?? '', 'BEGIN:VCALENDAR', 'export_ics returns ICS content');

echo "\nTest 13: POST still requires CSRF even though GET does not\n";
$res = post($base . 'api.php', ['action' => 'add', 'event' => ['title' => 'no csrf', 'date' => '2026-01-01', 'type' => 'event']], null);
assert_eq($res['http_code'], 403, 'POST without CSRF still returns 403');

echo "\nTest 14: link_calendar blocks localhost (SSRF)\n";
$res = post($base . 'api.php', ['action' => 'link_calendar', 'url' => 'http://localhost/'], $csrf2);
$body = json_decode($res['body'], true);
assert_eq($body['status'] ?? '', 'error', 'localhost URL should be rejected');

echo "\nTest 15: link_calendar blocks loopback IP (SSRF)\n";
$res = post($base . 'api.php', ['action' => 'link_calendar', 'url' => 'http://127.0.0.1/'], $csrf2);
$body = json_decode($res['body'], true);
assert_eq($body['status'] ?? '', 'error', '127.0.0.1 URL should be rejected');

echo "\nTest 16: link_calendar blocks internal Docker-network hostname (SSRF)\n";
$res = post($base . 'api.php', ['action' => 'link_calendar', 'url' => 'http://gotify/'], $csrf2);
$body = json_decode($res['body'], true);
assert_eq($body['status'] ?? '', 'error', 'internal Docker hostname should be rejected');

echo "\nTest 17: link_calendar links a public Google Calendar from its embed link\n";
// The link Google's UI puts in front of people is the embed page, not the feed;
// it must be rewritten to the iCal address before fetching. Needs outbound HTTPS.
$res = post($base . 'api.php', [
    'action' => 'link_calendar',
    'url' => 'https://calendar.google.com/calendar/embed?src=en.usa%23holiday%40group.v.calendar.google.com&ctz=Europe%2FBerlin',
], $csrf2);
$body = json_decode($res['body'], true);
assert_eq($body['status'] ?? ($body['message'] ?? 'no response'), 'success', 'Google embed link links (needs outbound HTTPS)');
assert_true(($body['added'] ?? 0) > 0, 'First link adds events');
assert_eq($body['updated'] ?? -1, 0, 'Nothing to update on a first link');
assert_true(!empty($body['new_link']), 'Reported as a new link');
$calId = $body['calendar']['id'] ?? '';
$firstCount = $body['added'];
assert_true($calId !== '', 'A calendar id came back');
assert_contains($body['calendar']['label'] ?? '', 'Holidays', 'Labelled from the calendar\'s own X-WR-CALNAME');
assert_eq(isset($body['calendar']['url']), false, 'The raw feed URL is never sent to the client');

echo "\nTest 18: refreshing a linked calendar does not duplicate its events\n";
$res = post($base . 'api.php', ['action' => 'sync_calendar', 'id' => $calId], $csrf2);
$body = json_decode($res['body'], true);
assert_eq($body['status'] ?? ($body['message'] ?? 'no response'), 'success', 'Refresh succeeds');
assert_eq($body['added'] ?? -1, 0, 'A refresh of an unchanged feed adds nothing');
assert_eq($body['removed'] ?? -1, 0, 'and removes nothing');
assert_eq($body['updated'] ?? -1, $firstCount, 'every event is matched and updated in place');

echo "\nTest 19: linking the same feed again re-syncs instead of making a second calendar\n";
$res = post($base . 'api.php', [
    'action' => 'link_calendar',
    'url' => 'en.usa#holiday@group.v.calendar.google.com',
], $csrf2);
$body = json_decode($res['body'], true);
assert_eq($body['status'] ?? '', 'success', 'Bare Calendar ID resolves to the same feed');
assert_eq($body['calendar']['id'] ?? '', $calId, 'Same calendar id, not a new link');
assert_true(empty($body['new_link']), 'Reported as a re-sync');
$res = get($base . 'api.php');
$body = json_decode($res['body'], true);
assert_eq(count($body['calendars'] ?? []), 1, 'Still exactly one linked calendar');
assert_eq(isset($body['calendars'][0]['url']), false, 'GET never exposes the raw feed URL');
assert_true(!empty($body['calendars'][0]['display_url']), 'A masked URL is exposed instead');

echo "\nTest 20: unlink_calendar can keep the events it added\n";
$res = post($base . 'api.php', ['action' => 'unlink_calendar', 'id' => $calId, 'keep_events' => true], $csrf2);
$body = json_decode($res['body'], true);
assert_eq($body['status'] ?? '', 'success', 'Unlink succeeds');
$res = get($base . 'api.php');
$body = json_decode($res['body'], true);
assert_eq(count($body['calendars'] ?? []), 0, 'The link is gone');
assert_true(count($body['events'] ?? []) > 0, 'The events it added are still there');
$stillLinked = array_filter($body['events'], fn($e) => !empty($e['calendar_id']));
assert_eq(count($stillLinked), 0, 'and none of them still points at a calendar');

echo "\nTest 21: sync_calendar rejects an unknown calendar id\n";
$res = post($base . 'api.php', ['action' => 'sync_calendar', 'id' => 'cal_nope'], $csrf2);
$body = json_decode($res['body'], true);
assert_eq($body['status'] ?? '', 'error', 'Unknown id is an error');

echo "\nTest 22: link_calendar explains a Google page that is not a feed\n";
$res = post($base . 'api.php', ['action' => 'link_calendar', 'url' => 'https://calendar.google.com/calendar/'], $csrf2);
$body = json_decode($res['body'], true);
assert_eq($body['status'] ?? '', 'error', 'A Google web page is an error');
assert_contains($body['message'] ?? '', 'Public address in iCal format', 'Error says which link to copy instead');

echo "\nTest 23: link_calendar rejects something that is not an address at all\n";
$res = post($base . 'api.php', ['action' => 'link_calendar', 'url' => 'my work calendar'], $csrf2);
$body = json_decode($res['body'], true);
assert_eq($body['status'] ?? '', 'error', 'Prose is rejected');
assert_contains($body['message'] ?? '', 'calendar address', 'Rejection names what is expected');

echo "\nTest 24: an event's address round-trips through the API and into the export\n";
$addr = 'Drottninggatan 1, 111 51 Stockholm';
$res = post($base . 'api.php', [
    'action' => 'add',
    'event' => [
        'title' => 'Where test',
        'date' => date('Y-m-d'),
        'type' => 'meeting',
        'location' => $addr,
    ],
], $csrf2);
$body = json_decode($res['body'], true);
assert_eq($body['status'] ?? '', 'success', 'Event with a location is created');
assert_eq($body['event']['location'] ?? '', $addr, 'The API echoes the address back');
$evtId = $body['event']['id'] ?? '';
$res = get($base . 'api.php');
$body = json_decode($res['body'], true);
$stored = null;
foreach ($body['events'] ?? [] as $e) { if (($e['id'] ?? '') === $evtId) $stored = $e; }
assert_eq($stored['location'] ?? '', $addr, 'and it is stored with the event');
$res = get($base . 'api.php?action=export_ics');
assert_contains($res['body'] ?? '', 'LOCATION:Drottninggatan 1\, 111 51 Stockholm', 'The export carries it as LOCATION');

echo "\nTest 25: the Where field and its Map button are on the page\n";
$res = get($base);
assert_contains($res['body'], 'id="eventLocation"', 'The event modal has a Where field');
assert_contains($res['body'], 'openMapForField()', 'and a Map button wired to it');
// js/app.js calls window.PlannerMaps, so a page that forgets the script tag
// leaves a button that silently does nothing.
assert_contains($res['body'], 'js/maps.js?v=', 'maps.js is loaded, and cache-busted like app.js');
$res = get($base . 'js/maps.js');
assert_true($res['http_code'] === 200 || $res['http_code'] === 304, 'maps.js is served');

echo "\nTest 26: period tracker saves, validates and stays out of exports\n";
$periodStart = date('Y-m-d', strtotime('-3 days'));
$res = post($base . 'api.php', ['action' => 'period_save', 'start' => $periodStart]);
assert_eq($res['http_code'], 403, 'Saving a period needs CSRF');
$res = post($base . 'api.php', ['action' => 'period_save', 'start' => $periodStart], $csrf2);
$body = json_decode($res['body'], true);
assert_eq($body['status'] ?? '', 'success', 'First day saved');
$res = post($base . 'api.php', ['action' => 'period_save', 'start' => date('Y-m-d', strtotime('+10 days'))], $csrf2);
assert_eq(json_decode($res['body'], true)['status'] ?? '', 'error', 'Future first day rejected');
$res = post($base . 'api.php', ['action' => 'period_settings', 'settings' => ['cycle_length' => 30]], $csrf2);
assert_eq(json_decode($res['body'], true)['period']['settings']['cycle_length'] ?? null, 30, 'Cycle length saved');
$body = json_decode(get($base . 'api.php')['body'], true);
assert_eq($body['period']['periods'] ?? null, [['start' => $periodStart, 'end' => null]], 'GET returns the history');
assert_false(str_contains(json_encode($body['events']), $periodStart . '","end'), 'It is not stored among the events');
$token = json_decode(post($base . 'api.php', ['action' => 'get_feed_token'], $csrf2)['body'], true)['token'] ?? '';
foreach (['export_ics', 'feed&token=' . $token] as $q) {
    $ics = get($base . 'api.php?action=' . $q)['body'];
    assert_contains($ics, 'BEGIN:VCALENDAR', 'Calendar produced');
    assert_false((bool)preg_match('/period|ovulation|fertil/i', $ics), 'No period data in ' . strtok($q, '&'));
}
$res = get($base . 'data/' . $testUser . '_period.json');
assert_true(in_array($res['http_code'], [403, 404]), 'Period file is not served');
$res = post($base . 'api.php', ['action' => 'period_delete', 'start' => $periodStart], $csrf2);
assert_eq(json_decode($res['body'], true)['period']['periods'] ?? null, [], 'Entry deleted');
$res = get($base);
foreach (['id="periodModal"', 'id="periodCard"', 'js/period.js?v='] as $needle) {
    assert_contains($res['body'], $needle, 'Page carries the tracker');
}

// ============================================================
echo "\n=== Cleanup ===\n";

exec("docker exec php8site sh -c 'rm -f /var/www/sso/data/{$testUser}.json' 2>/dev/null");
echo "  Cleaned up SSO test user\n";
exec("docker exec php8site sh -c 'rm -f /var/www/sso/data/rate_limits/*.json /var/www/sso/data/rate_limits/*.lock' 2>/dev/null");
echo "  Cleaned up rate limiter\n";
exec("docker exec php8site sh -c 'rm -f /var/www/planner/data/{$testUser}_*' 2>/dev/null");
echo "  Cleaned up planner test data\n";
// Test 26 asks for a feed token; drop this test user's entry from the shared token map.
$prune = '$f="/var/www/planner/data/feed_tokens.json"; if (is_file($f)) { require "/var/www/planner/src/PlannerFunctions.php"; '
    . 'withLockedData($f, fn($m) => ["save" => true, "data" => array_filter($m, fn($u) => $u !== $argv[1])]); }';
exec('docker exec -u www-data php8site php -r ' . escapeshellarg($prune) . ' ' . escapeshellarg($testUser));
echo "  Cleaned up feed token\n";
@unlink($cookieJar);
echo "  Cleaned up cookie jar\n";

// ============================================================
$total = $passed + $failed;
echo "\n" . str_repeat('=', 50) . "\n";
echo "Planner Integration Tests: $passed passed, $failed failed ($total total)\n";
if (count($errors) > 0) {
    echo "\nFailures:\n";
    foreach ($errors as $err) echo "  - $err\n";
}
echo str_repeat('=', 50) . "\n";

exit($failed > 0 ? 1 : 0);

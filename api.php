<?php
require_once __DIR__ . '/../sso/auth.php';
require_once __DIR__ . '/src/PlannerFunctions.php';
require 'config.php';

$user = requireAuth();

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    $csrfToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!ssoVerifyCsrf($csrfToken)) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'CSRF validation failed']);
        exit;
    }
}

$username = preg_replace('/[^a-zA-Z0-9_-]/', '', $user['username']);
if (empty($username)) {
    echo json_encode(['status' => 'error', 'message' => 'Invalid username']);
    exit;
}

$dataFile = DATA_DIR . $username . '_events.json';

function loadData($file) {
    if (!file_exists($file)) return ['events' => []];
    $data = json_decode(file_get_contents($file), true);
    return $data ?: ['events' => []];
}

function saveData($file, $data) {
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

/**
 * Resolve, validate and fetch a calendar feed. Returns
 * ['ok' => true, 'url' => <the URL actually fetched>, 'body' => <ICS text>] or
 * ['ok' => false, 'message' => <what to tell the user>].
 * Every caller that reaches the network goes through this, so the SSRF rules and
 * the "what came back was not a calendar" messages cannot diverge between the
 * first link and every later re-sync.
 */
function fetchCalendarFeed($rawUrl) {
    $fail = fn($msg) => ['ok' => false, 'message' => $msg];

    // Accept every form Google Calendar offers (page link, cid link, bare
    // Calendar ID, webcal) and turn it into the iCal feed before validating.
    $url = normalizeCalendarUrl($rawUrl);
    if ($url === null || !filter_var($url, FILTER_VALIDATE_URL)) {
        return $fail('That does not look like a calendar address. Paste a link ending in .ics, or a Google Calendar ID.');
    }
    $allowed = false;
    foreach (['http://', 'https://'] as $prefix) {
        if (stripos($url, $prefix) === 0) { $allowed = true; break; }
    }
    if (!$allowed) {
        return $fail('Only http/https/webcal URLs are allowed');
    }

    // SSRF mitigation: resolve the hostname, reject anything resolving to a
    // private/internal/reserved address (blocks probing the Docker network),
    // then pin curl to that exact IP via CURLOPT_RESOLVE (blocks DNS rebinding).
    // Redirects are not followed, since a redirect target would otherwise
    // bypass the IP check entirely. See dybtracker2/public/proxy.php for the
    // reference implementation of this pattern.
    $scheme = parse_url($url, PHP_URL_SCHEME);
    $host = parse_url($url, PHP_URL_HOST);
    $port = parse_url($url, PHP_URL_PORT) ?: ($scheme === 'https' ? 443 : 80);
    if (!$host || strtolower($host) === 'localhost') {
        return $fail('Invalid URL');
    }
    $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
    if (empty($ips)) {
        return $fail('Could not resolve host');
    }
    foreach ($ips as $ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return $fail('Host resolves to a disallowed address');
        }
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_USERAGENT => 'Planner/1.0',
        CURLOPT_RESOLVE => ["{$host}:{$port}:{$ips[0]}"],
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_HTTPHEADER => ['Accept: text/calendar, text/plain;q=0.5'],
        // A feed is not a download; cap it rather than reading it all into memory.
        CURLOPT_MAXFILESIZE => ICS_MAX_BYTES,
        CURLOPT_NOPROGRESS => false,
        CURLOPT_PROGRESSFUNCTION => function ($ch, $dlTotal, $dlNow) {
            return $dlNow > ICS_MAX_BYTES ? 1 : 0;
        },
    ]);
    $icsData = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $contentType = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    curl_close($ch);

    if ($icsData !== false && strlen($icsData) > ICS_MAX_BYTES) {
        return $fail('That calendar is too large to import (over ' . (int)(ICS_MAX_BYTES / 1048576) . ' MB).');
    }
    $isGoogle = stripos($url, 'google.com') !== false;
    if ($icsData === false || $httpCode >= 400) {
        if ($isGoogle && ($httpCode === 404 || $httpCode === 403)) {
            // Two different things produce this, and they have different fixes:
            // a public calendar that was never shared, and a private one reached
            // by its public address instead of its secret one.
            return $fail('Google returned "not found" for that calendar. Either set it to "Make available to public" under Access permissions, or use its "Secret address in iCal format" from Settings, Integrate calendar — that one works without making the calendar public.');
        }
        return $fail('Could not fetch the URL. Check that it\'s accessible.');
    }
    if ($httpCode >= 300 && $httpCode < 400) {
        // Redirects are deliberately not followed — the target would bypass the IP
        // check above. A Google page link redirects to a sign-in; say so, because
        // the body of such a response is empty and explains nothing on its own.
        return $fail($isGoogle
            ? 'That link sends a browser somewhere else to sign in, so it is not a calendar feed. ' . googleFeedHint()
            : 'That URL redirects elsewhere, and redirects are not followed. Use the address it points at directly.');
    }
    $contentError = icsContentError($icsData, $contentType, $url);
    if ($contentError !== null) {
        return $fail($contentError);
    }
    return ['ok' => true, 'url' => $url, 'body' => $icsData];
}

$method = $_SERVER['REQUEST_METHOD'];
$input = json_decode(file_get_contents('php://input'), true);

if ($method === 'GET') {
    $action = $_GET['action'] ?? '';
    if ($action === 'export_ics') {
        $data = loadData($dataFile);
        $ics = generateICS($data['events']);
        $ics = str_replace("\r\n", "\r\n", $ics);
        header('Content-Type: text/calendar; charset=utf-8');
        header('Content-Disposition: attachment; filename="planner.ics"');
        echo $ics;
        exit;
    }
    if ($action === 'import_ics') {
        echo json_encode(['status' => 'error', 'message' => 'Use POST for import']);
        exit;
    }
    $data = loadData($dataFile);
    $data['events'] = expandRecurrence($data['events']);
    // The client never needs a linked calendar's raw URL — it syncs by id — and a
    // secret address in the page is one screenshot away from being shared.
    $data['calendars'] = array_map(function ($c) {
        unset($c['url']);
        return $c;
    }, $data['calendars'] ?? []);
    echo json_encode($data);
    exit;
}

if ($method === 'POST') {
    $action = $input['action'] ?? '';

    if ($action === 'add') {
        $event = $input['event'] ?? null;
        if (!$event || !isset($event['title'], $event['date'], $event['type'])) {
            echo json_encode(['status' => 'error', 'message' => 'Missing required fields']);
            exit;
        }
        $data = loadData($dataFile);
        $event['id'] = uniqid('evt_', true);
        $event['created_at'] = date('Y-m-d H:i:s');
        if (!isset($event['completed'])) $event['completed'] = false;
        if (!isset($event['all_day'])) $event['all_day'] = false;
        if (!isset($event['recurrence'])) $event['recurrence'] = 'none';
        if (empty($event['end_date'])) $event['end_date'] = null;
        if (empty($event['recurrence_interval'])) $event['recurrence_interval'] = 1;
        if (empty($event['recurrence_byday'])) $event['recurrence_byday'] = null;
        $data['events'][] = $event;
        if (saveData($dataFile, $data)) {
            $expanded = expandRecurrence([$event]);
            echo json_encode(['status' => 'success', 'event' => $expanded[0] ?? $event]);
        } else {
            echo json_encode(['status' => 'error', 'message' => 'Failed to save']);
        }
        exit;
    }

    if ($action === 'update') {
        $event = $input['event'] ?? null;
        $id = $input['id'] ?? null;
        if (!$id || !$event) {
            echo json_encode(['status' => 'error', 'message' => 'Missing id or event data']);
            exit;
        }
        $data = loadData($dataFile);
        $baseId = $id;
        if (strpos($id, '_') !== false) {
            $parts = explode('_', $id);
            array_pop($parts);
            $baseId = implode('_', $parts);
        }
        if (strpos($baseId, 'evt_') !== 0) $baseId = $id;
        $found = false;
        foreach ($data['events'] as $i => $e) {
            if ($e['id'] === $baseId || $e['id'] === $id) {
                $event['id'] = $e['id'];
                $event['created_at'] = $e['created_at'] ?? date('Y-m-d H:i:s');
                if (!isset($event['completed'])) $event['completed'] = $e['completed'] ?? false;
                if (!isset($event['all_day'])) $event['all_day'] = $e['all_day'] ?? false;
                if (!isset($event['recurrence'])) $event['recurrence'] = $e['recurrence'] ?? 'none';
                if (!isset($event['end_date'])) $event['end_date'] = $e['end_date'] ?? null;
                if (!isset($event['recurrence_interval'])) $event['recurrence_interval'] = $e['recurrence_interval'] ?? 1;
                if (!isset($event['recurrence_byday'])) $event['recurrence_byday'] = $e['recurrence_byday'] ?? null;
                $data['events'][$i] = $event;
                $found = true;
                break;
            }
        }
        if (!$found) {
            echo json_encode(['status' => 'error', 'message' => 'Event not found']);
            exit;
        }
        if (saveData($dataFile, $data)) {
            echo json_encode(['status' => 'success', 'event' => $event]);
        } else {
            echo json_encode(['status' => 'error', 'message' => 'Failed to save']);
        }
        exit;
    }

    if ($action === 'toggle_complete') {
        $id = $input['id'] ?? null;
        if (!$id) {
            echo json_encode(['status' => 'error', 'message' => 'Missing id']);
            exit;
        }
        $data = loadData($dataFile);
        $baseId = $id;
        if (strpos($id, '_') !== false) {
            $parts = explode('_', $id);
            array_pop($parts);
            $baseId = implode('_', $parts);
        }
        $found = false;
        foreach ($data['events'] as $i => $e) {
            if ($e['id'] === $baseId || $e['id'] === $id) {
                $data['events'][$i]['completed'] = empty($e['completed']);
                $found = true;
                break;
            }
        }
        if (!$found) {
            echo json_encode(['status' => 'error', 'message' => 'Event not found']);
            exit;
        }
        if (saveData($dataFile, $data)) {
            echo json_encode(['status' => 'success', 'completed' => $data['events'][$i]['completed']]);
        } else {
            echo json_encode(['status' => 'error', 'message' => 'Failed to save']);
        }
        exit;
    }

    if ($action === 'delete') {
        $id = $input['id'] ?? null;
        if (!$id) {
            echo json_encode(['status' => 'error', 'message' => 'Missing id']);
            exit;
        }
        $data = loadData($dataFile);
        $baseId = $id;
        if (strpos($id, '_') !== false) {
            $parts = explode('_', $id);
            array_pop($parts);
            $baseId = implode('_', $parts);
        }
        $data['events'] = array_values(array_filter($data['events'], fn($e) => $e['id'] !== $baseId && $e['id'] !== $id));
        if (saveData($dataFile, $data)) {
            echo json_encode(['status' => 'success']);
        } else {
            echo json_encode(['status' => 'error', 'message' => 'Failed to save']);
        }
        exit;
    }

    if ($action === 'delete_selected') {
        $ids = $input['ids'] ?? [];
        if (empty($ids) || !is_array($ids)) {
            echo json_encode(['status' => 'error', 'message' => 'No IDs provided']);
            exit;
        }
        $data = loadData($dataFile);
        $idSet = array_flip($ids);
        foreach ($ids as &$idRef) {
            if (strpos($idRef, '_') !== false) {
                $parts = explode('_', $idRef);
                array_pop($parts);
                $idSet[implode('_', $parts)] = true;
            }
        }
        unset($idRef);
        $before = count($data['events']);
        $data['events'] = array_values(array_filter($data['events'], fn($e) => !isset($idSet[$e['id']])));
        $deleted = $before - count($data['events']);
        if (saveData($dataFile, $data)) {
            echo json_encode(['status' => 'success', 'deleted' => $deleted]);
        } else {
            echo json_encode(['status' => 'error', 'message' => 'Failed to save']);
        }
        exit;
    }

    if ($action === 'link_calendar' || $action === 'sync_calendar') {
        $data = loadData($dataFile);
        $calendars = $data['calendars'] ?? [];

        if ($action === 'sync_calendar') {
            $calId = $input['id'] ?? '';
            $cal = findCalendar($calendars, $calId);
            if (!$cal) {
                echo json_encode(['status' => 'error', 'message' => 'No such linked calendar']);
                exit;
            }
            $sourceUrl = $cal['url'];
        } else {
            $sourceUrl = $input['url'] ?? '';
            $calId = null;
        }

        $fetched = fetchCalendarFeed($sourceUrl);
        if (!$fetched['ok']) {
            // Record why, so a calendar that has stopped working says so in the list
            // instead of merely looking as though it has not been refreshed lately.
            if ($calId !== null) {
                foreach ($calendars as &$c) {
                    if ($c['id'] === $calId) {
                        $c['last_sync'] = date('Y-m-d H:i:s');
                        $c['last_error'] = $fetched['message'];
                    }
                }
                unset($c);
                $data['calendars'] = $calendars;
                saveData($dataFile, $data);
            }
            echo json_encode(['status' => 'error', 'message' => $fetched['message']]);
            exit;
        }

        $url = $fetched['url'];
        if ($calId === null) {
            // Linking the same feed twice re-syncs it rather than making a second copy.
            foreach ($calendars as $c) {
                if (($c['url'] ?? '') === $url) { $calId = $c['id']; break; }
            }
        }
        $isNew = $calId === null;
        if ($isNew) $calId = uniqid('cal_', true);

        $label = trim((string)($input['label'] ?? ''));
        if ($label === '') $label = calendarLabel($fetched['body'], $url);

        $parsed = parseIcs($fetched['body'], 'Calendar: ' . $label);
        if (empty($parsed)) {
            echo json_encode(['status' => 'error', 'message' => 'That calendar loaded, but it contains no events.']);
            exit;
        }

        [$events, $counts] = syncCalendarEvents($data['events'], $parsed, $calId);
        $data['events'] = $events;

        $entry = [
            'id' => $calId,
            // The raw URL lives here and nowhere else — a secret address is a
            // bearer credential for the whole calendar.
            'url' => $url,
            'display_url' => maskCalendarUrl($url),
            'label' => mb_substr($label, 0, 80),
            'last_sync' => date('Y-m-d H:i:s'),
            'last_error' => null,
            'event_count' => count($parsed),
        ];
        $found = false;
        foreach ($calendars as &$c) {
            if ($c['id'] === $calId) {
                $entry['added_at'] = $c['added_at'] ?? date('Y-m-d H:i:s');
                // A label the user set by hand survives a re-sync.
                if (!empty($c['label_custom'])) {
                    $entry['label'] = $c['label'];
                    $entry['label_custom'] = true;
                }
                $c = $entry;
                $found = true;
            }
        }
        unset($c);
        if (!$found) {
            $entry['added_at'] = date('Y-m-d H:i:s');
            $calendars[] = $entry;
        }
        $data['calendars'] = array_values($calendars);

        if (!saveData($dataFile, $data)) {
            echo json_encode(['status' => 'error', 'message' => 'Failed to save']);
            exit;
        }
        $publicEntry = $entry;
        unset($publicEntry['url']);
        echo json_encode([
            'status' => 'success',
            'calendar' => $publicEntry,
            'added' => $counts['added'],
            'updated' => $counts['updated'],
            'removed' => $counts['removed'],
            'new_link' => $isNew,
        ]);
        exit;
    }

    if ($action === 'unlink_calendar') {
        $calId = $input['id'] ?? '';
        $data = loadData($dataFile);
        $calendars = $data['calendars'] ?? [];
        if (!findCalendar($calendars, $calId)) {
            echo json_encode(['status' => 'error', 'message' => 'No such linked calendar']);
            exit;
        }
        $keepEvents = !empty($input['keep_events']);
        $removed = 0;
        $events = [];
        foreach ($data['events'] as $evt) {
            if (($evt['calendar_id'] ?? null) !== $calId) { $events[] = $evt; continue; }
            if ($keepEvents) {
                // Cut the link but leave the events behind as ordinary ones, or a
                // later re-link would treat them as strangers and duplicate them.
                unset($evt['calendar_id']);
                $events[] = $evt;
            } else {
                $removed++;
            }
        }
        $data['events'] = $events;
        $data['calendars'] = array_values(array_filter($calendars, fn($c) => ($c['id'] ?? null) !== $calId));
        if (!saveData($dataFile, $data)) {
            echo json_encode(['status' => 'error', 'message' => 'Failed to save']);
            exit;
        }
        echo json_encode(['status' => 'success', 'removed' => $removed]);
        exit;
    }

    if ($action === 'import_ics') {
        $icsData = $input['ics_content'] ?? '';
        $importSource = $input['import_source'] ?? null;
        // A URL is not imported here any more — it is linked, so that a refresh can
        // update its events instead of appending a second copy of all of them.
        if ($importSource === 'file' && !empty($input['import_filename'])) {
            $importSource = 'File: ' . $input['import_filename'];
        } elseif ($importSource === 'paste') {
            $importSource = 'Pasted ICS ' . date('Y-m-d H:i:s');
        }
        if (empty($icsData)) {
            echo json_encode(['status' => 'error', 'message' => 'No ICS data provided']);
            exit;
        }
        $parsed = parseIcs($icsData, $importSource);
        if (empty($parsed)) {
            echo json_encode(['status' => 'error', 'message' => 'No valid events found in ICS file']);
            exit;
        }
        $data = loadData($dataFile);
        foreach ($parsed as $evt) {
            $data['events'][] = $evt;
        }
        if (saveData($dataFile, $data)) {
            echo json_encode(['status' => 'success', 'count' => count($parsed)]);
        } else {
            echo json_encode(['status' => 'error', 'message' => 'Failed to save']);
        }
        exit;
    }

    echo json_encode(['status' => 'error', 'message' => 'Unknown action']);
    exit;
}

echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
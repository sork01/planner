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

    if ($action === 'import_ics_url') {
        // Accept every form Google Calendar offers (page link, cid link, bare
        // Calendar ID, webcal) and turn it into the iCal feed before validating.
        $url = normalizeCalendarUrl($input['url'] ?? '');
        if ($url === null || !filter_var($url, FILTER_VALIDATE_URL)) {
            echo json_encode(['status' => 'error', 'message' => 'That does not look like a calendar address. Paste a link ending in .ics, or a Google Calendar ID.']);
            exit;
        }
        $allowed = false;
        foreach (['http://', 'https://'] as $prefix) {
            if (stripos($url, $prefix) === 0) { $allowed = true; break; }
        }
        if (!$allowed) {
            echo json_encode(['status' => 'error', 'message' => 'Only http/https/webcal URLs are allowed']);
            exit;
        }
        // Report the URL that was actually fetched, not the one that was pasted.
        $input['url'] = $url;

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
            echo json_encode(['status' => 'error', 'message' => 'Invalid URL']);
            exit;
        }
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
        if (empty($ips)) {
            echo json_encode(['status' => 'error', 'message' => 'Could not resolve host']);
            exit;
        }
        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                echo json_encode(['status' => 'error', 'message' => 'Host resolves to a disallowed address']);
                exit;
            }
        }
        $resolveIp = $ips[0];

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_USERAGENT => 'Planner/1.0',
            CURLOPT_RESOLVE => ["{$host}:{$port}:{$resolveIp}"],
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
            echo json_encode(['status' => 'error', 'message' => 'That calendar is too large to import (over ' . (int)(ICS_MAX_BYTES / 1048576) . ' MB).']);
            exit;
        }
        $isGoogle = stripos($url, 'google.com') !== false;
        if ($icsData === false || $httpCode >= 400) {
            // Google answers 404 for a calendar that exists but is not shared publicly,
            // which is the single most likely reason an otherwise correct link fails.
            if ($isGoogle && ($httpCode === 404 || $httpCode === 403)) {
                $msg = 'Google returned "not found" for that calendar. It has to be set to "Make available to public" under the calendar\'s Access permissions before its iCal address works.';
            } else {
                $msg = 'Could not fetch the URL. Check that it\'s accessible.';
            }
            echo json_encode(['status' => 'error', 'message' => $msg]);
            exit;
        }
        if ($httpCode >= 300 && $httpCode < 400) {
            // Redirects are deliberately not followed — the target would bypass the IP
            // check above. A Google page link redirects to a sign-in; say so, because
            // the body of such a response is empty and explains nothing on its own.
            echo json_encode(['status' => 'error', 'message' => $isGoogle
                ? 'That link sends a browser somewhere else to sign in, so it is not a calendar feed. ' . googleFeedHint()
                : 'That URL redirects elsewhere, and redirects are not followed. Use the address it points at directly.']);
            exit;
        }
        $contentError = icsContentError($icsData, $contentType, $url);
        if ($contentError !== null) {
            echo json_encode(['status' => 'error', 'message' => $contentError]);
            exit;
        }
        $input['ics_content'] = $icsData;
    }

    if ($action === 'import_ics' || $action === 'import_ics_url') {
        $icsData = $input['ics_content'] ?? '';
        $importSource = $input['import_source'] ?? null;
        if ($importSource === 'url' && !empty($input['url'])) {
            $importSource = 'URL: ' . $input['url'];
        } elseif ($importSource === 'file' && !empty($input['import_filename'])) {
            $importSource = 'File: ' . $input['import_filename'];
        } elseif ($importSource === 'paste') {
            $importSource = 'Pasted ICS ' . date('Y-m-d H:i:s');
        }
        if (empty($icsData)) {
            echo json_encode(['status' => 'error', 'message' => 'No ICS data provided']);
            exit;
        }
        $icsData = preg_replace('/\r?\n[ \t]/', '', $icsData);
        $parsed = [];
        $lines = preg_split('/\r?\n/', $icsData);
        $inEvent = false;
        $current = [];
        foreach ($lines as $line) {
            $line = rtrim($line);
            if ($line === '') continue;
            if ($line === 'BEGIN:VEVENT') {
                $inEvent = true;
                $current = ['type' => 'task', 'color' => 'violet', 'all_day' => false, 'completed' => false, 'recurrence' => 'none', 'end_date' => null, 'recurrence_interval' => 1, 'recurrence_byday' => null];
                if ($importSource) $current['import_source'] = $importSource;
            } elseif ($line === 'END:VEVENT') {
                $inEvent = false;
                if (!empty($current['title']) && !empty($current['date'])) {
                    $current['id'] = uniqid('evt_', true);
                    $current['created_at'] = date('Y-m-d H:i:s');
                    $parsed[] = $current;
                }
                $current = [];
            } elseif ($inEvent) {
                $colonPos = strpos($line, ':');
                if ($colonPos === false) continue;
                $propPart = substr($line, 0, $colonPos);
                $val = substr($line, $colonPos + 1);
                $propUpper = strtoupper(strtok($propPart, ';'));
                if ($propUpper === 'SUMMARY') {
                    $current['title'] = rtrim(str_replace(['\\n', '\\N', "\r\n", "\n", "\r"], ' ', $val));
                } elseif ($propUpper === 'DESCRIPTION') {
                    $current['description'] = rtrim(str_replace(['\\n', '\\N', "\r\n", "\n", "\r"], ' ', $val));
                } elseif ($propUpper === 'DTSTART') {
                    $isDateOnly = stripos($propPart, 'VALUE=DATE') !== false;
                    $isUtc = substr($val, -1) === 'Z';
                    $tzid = null;
                    if (preg_match('/TZID=([^;:]+)/i', $propPart, $tzMatch)) {
                        $tzid = $tzMatch[1];
                    }
                    $val = rtrim($val, 'Z');
                    if ($isDateOnly) {
                        $current['date'] = substr($val, 0, 4) . '-' . substr($val, 4, 2) . '-' . substr($val, 6, 2);
                        $current['all_day'] = true;
                    } else {
                        if ($isUtc || $tzid) {
                            $dtStr = substr($val, 0, 4) . '-' . substr($val, 4, 2) . '-' . substr($val, 6, 2) . ' ' . substr($val, 9, 2) . ':' . substr($val, 11, 2) . ':' . substr($val, 13, 2);
                            $dt = new DateTime($dtStr, $isUtc ? new DateTimeZone('UTC') : new DateTimeZone($tzid));
                            $dt->setTimezone(new DateTimeZone(date_default_timezone_get()));
                            $current['date'] = $dt->format('Y-m-d');
                            $current['start_time'] = $dt->format('H:i');
                        } else {
                            $current['date'] = substr($val, 0, 4) . '-' . substr($val, 4, 2) . '-' . substr($val, 6, 2);
                            if (strlen($val) >= 13 && $val[8] === 'T') {
                                $current['start_time'] = substr($val, 9, 2) . ':' . substr($val, 11, 2);
                            }
                        }
                    }
                } elseif ($propUpper === 'DTEND') {
                    $isDateOnly = stripos($propPart, 'VALUE=DATE') !== false;
                    $isUtc = substr($val, -1) === 'Z';
                    $tzid = null;
                    if (preg_match('/TZID=([^;:]+)/i', $propPart, $tzMatch)) {
                        $tzid = $tzMatch[1];
                    }
                    $val = rtrim($val, 'Z');
                    if ($isDateOnly) {
                        $endDate = substr($val, 0, 4) . '-' . substr($val, 4, 2) . '-' . substr($val, 6, 2);
                        $startDate = $current['date'] ?? null;
                        if ($startDate) {
                            $inclEnd = (new DateTime($endDate))->modify('-1 day')->format('Y-m-d');
                            if ($inclEnd > $startDate) {
                                $current['end_date'] = $inclEnd;
                            }
                        }
                    } else {
                        if ($isUtc || $tzid) {
                            $dtStr = substr($val, 0, 4) . '-' . substr($val, 4, 2) . '-' . substr($val, 6, 2) . ' ' . substr($val, 9, 2) . ':' . substr($val, 11, 2) . ':' . (strlen($val) >= 15 ? substr($val, 13, 2) : '00');
                            $dt = new DateTime($dtStr, $isUtc ? new DateTimeZone('UTC') : new DateTimeZone($tzid));
                            $dt->setTimezone(new DateTimeZone(date_default_timezone_get()));
                            $current['end_time'] = $dt->format('H:i');
                            $endDateStr = $dt->format('Y-m-d');
                        } else {
                            $endDateStr = substr($val, 0, 4) . '-' . substr($val, 4, 2) . '-' . substr($val, 6, 2);
                            if (strlen($val) >= 13 && $val[8] === 'T') {
                                $current['end_time'] = substr($val, 9, 2) . ':' . substr($val, 11, 2);
                            }
                        }
                        $startDate = $current['date'] ?? null;
                        if ($startDate && $endDateStr !== $startDate) {
                            $current['end_date'] = $endDateStr;
                        }
                    }
                } elseif ($propUpper === 'RRULE') {
                    $rrule = $val;
                    if (stripos($rrule, 'FREQ=DAILY') !== false) $current['recurrence'] = 'daily';
                    elseif (stripos($rrule, 'FREQ=WEEKLY') !== false) $current['recurrence'] = 'weekly';
                    elseif (stripos($rrule, 'FREQ=MONTHLY') !== false) $current['recurrence'] = 'monthly';
                    elseif (stripos($rrule, 'FREQ=YEARLY') !== false) $current['recurrence'] = 'yearly';
                    if (preg_match('/INTERVAL=(\d+)/i', $rrule, $m)) {
                        $current['recurrence_interval'] = intval($m[1]);
                    }
                    if (preg_match('/BYDAY=([A-Z,]+)/i', $rrule, $m)) {
                        $current['recurrence_byday'] = strtoupper($m[1]);
                    }
                    if (stripos($rrule, 'UNTIL=') !== false) {
                        $untilVal = substr($rrule, stripos($rrule, 'UNTIL=') + 6);
                        $untilVal = rtrim(explode(';', $untilVal)[0], 'Z');
                        $untilClean = preg_replace('/[^0-9]/', '', substr($untilVal, 0, 8));
                        if (strlen($untilClean) === 8) {
                            $current['recurrence_end'] = substr($untilClean, 0, 4) . '-' . substr($untilClean, 4, 2) . '-' . substr($untilClean, 6, 2);
                        }
                    }
                } elseif ($propUpper === 'UID') {
                    $current['import_uid'] = $val;
                }
            }
        }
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
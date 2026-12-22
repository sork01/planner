<?php
require_once __DIR__ . '/../sso/auth.php';
require_once __DIR__ . '/src/PlannerFunctions.php';
require_once __DIR__ . '/src/AppCalendars.php';
require 'config.php';
require_once __DIR__ . '/src/CalendarFeed.php';
require_once __DIR__ . '/src/PeriodFunctions.php';

// Public tokenized ICS subscription feed (for Apple Calendar, Google Calendar, etc.)
if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'feed') {
    $token = $_GET['token'] ?? '';
    $tokensFile = DATA_DIR . 'feed_tokens.json';
    $feedUser = null;
    if (preg_match('/^[a-f0-9]{32,64}$/', $token) && file_exists($tokensFile)) {
        $map = json_decode((string)file_get_contents($tokensFile), true);
        if (is_array($map) && isset($map[$token])) {
            $feedUser = preg_replace('/[^a-zA-Z0-9_-]/', '', $map[$token]);
        }
    }
    if (!$feedUser) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Invalid or expired feed token';
        exit;
    }
    $feedDataFile = DATA_DIR . $feedUser . '_events.json';
    $res = withLockedData($feedDataFile, fn($d) => ['save' => false, 'data' => $d]);
    $events = $res['ok'] ? ($res['data']['events'] ?? []) : [];
    header('Content-Type: text/calendar; charset=utf-8');
    header('Content-Disposition: inline; filename="planner.ics"');
    echo generateICS($events);
    exit;
}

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
// Health data, kept apart from the events so no export or feed can pick it up.
$periodFile = DATA_DIR . $username . '_period.json';

function loadData($file) {
    $res = withLockedData($file, fn($d) => ['save' => false, 'data' => $d]);
    return $res['ok'] ? $res['data'] : ['events' => []];
}

function saveData($file, $data) {
    $res = withLockedData($file, fn($_d) => ['save' => true, 'data' => $data]);
    return $res['ok'];
}

function updateFeedTokenMap($username, $newToken, $oldToken = null) {
    $tokensFile = DATA_DIR . 'feed_tokens.json';
    withLockedData($tokensFile, function ($map) use ($username, $newToken, $oldToken) {
        if (!is_array($map)) $map = [];
        if ($oldToken && isset($map[$oldToken])) unset($map[$oldToken]);
        foreach ($map as $tok => $u) {
            if ($u === $username) unset($map[$tok]);
        }
        $map[$newToken] = $username;
        return ['save' => true, 'data' => $map];
    });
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
        if (!isset($c['visible'])) $c['visible'] = true;
        return $c;
    }, $data['calendars'] ?? []);
    $settings = $data['settings'] ?? [];
    unset($settings['gotify_url'], $settings['gotify_token']);   // left over from the old per-user set-up
    $settings['push_available'] = in_array($username, REMINDER_PUSH_USERS, true);
    $data['settings'] = $settings;
    $apps = appCalendars($username, $settings['hidden_app_calendars'] ?? [], date('Y-m-d'));
    $data['calendars'] = array_merge($data['calendars'], $apps['calendars']);
    $data['events'] = array_merge($data['events'], $apps['events']);
    $period = withLockedData($periodFile, fn($d) => ['save' => false, 'data' => $d]);
    // null (not an empty history) when it could not be read.
    $data['period'] = $period['ok'] ? periodData($period['data']) : null;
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
        $scope = $input['scope'] ?? 'all'; // 'all' | 'single' | 'following'
        $occDate = $input['occurrence_date'] ?? null;
        if (!$id || !$event) {
            echo json_encode(['status' => 'error', 'message' => 'Missing id or event data']);
            exit;
        }
        $baseId = resolveBaseEventId($id);
        $tx = withLockedData($dataFile, function ($data) use ($baseId, $id, $event, $scope, $occDate) {
            $foundIdx = null;
            foreach ($data['events'] as $i => $e) {
                if ($e['id'] === $baseId || $e['id'] === $id) {
                    $foundIdx = $i;
                    break;
                }
            }
            if ($foundIdx === null) {
                return ['save' => false, 'response' => ['status' => 'error', 'message' => 'Event not found']];
            }
            $orig = $data['events'][$foundIdx];
            $isRecurring = !empty($orig['recurrence']) && $orig['recurrence'] !== 'none';

            if ($isRecurring && $scope === 'single' && $occDate) {
                $override = $event;
                unset($override['id'], $override['created_at'], $override['recurrence'], $override['recurrence_interval'], $override['recurrence_byday'], $override['recurrence_end'], $override['recurrence_parent'], $override['occurrence_date'], $override['exdates'], $override['overrides']);
                if (!isset($orig['overrides']) || !is_array($orig['overrides'])) $orig['overrides'] = [];
                $orig['overrides'][$occDate] = $override;
                $data['events'][$foundIdx] = $orig;
                return ['save' => true, 'data' => $data, 'response' => ['status' => 'success', 'event' => $orig]];
            }

            if ($isRecurring && $scope === 'following' && $occDate && $occDate > $orig['date']) {
                $prevDay = (new DateTime($occDate))->modify('-1 day')->format('Y-m-d');
                $orig['recurrence_end'] = $prevDay;
                $data['events'][$foundIdx] = $orig;

                $newSeries = $event;
                $newSeries['id'] = uniqid('evt_', true);
                $newSeries['created_at'] = date('Y-m-d H:i:s');
                $newSeries['date'] = $event['date'] ?? $occDate;
                unset($newSeries['recurrence_parent'], $newSeries['occurrence_date'], $newSeries['is_override'], $newSeries['exdates'], $newSeries['overrides']);
                $data['events'][] = $newSeries;
                return ['save' => true, 'data' => $data, 'response' => ['status' => 'success', 'event' => $newSeries]];
            }

            $event['id'] = $orig['id'];
            $event['created_at'] = $orig['created_at'] ?? date('Y-m-d H:i:s');
            if (!isset($event['completed'])) $event['completed'] = $orig['completed'] ?? false;
            if (!isset($event['all_day'])) $event['all_day'] = $orig['all_day'] ?? false;
            if (!isset($event['recurrence'])) $event['recurrence'] = $orig['recurrence'] ?? 'none';
            if (!isset($event['end_date'])) $event['end_date'] = $orig['end_date'] ?? null;
            if (!isset($event['recurrence_interval'])) $event['recurrence_interval'] = $orig['recurrence_interval'] ?? 1;
            if (!isset($event['recurrence_byday'])) $event['recurrence_byday'] = $orig['recurrence_byday'] ?? null;
            if (!empty($orig['exdates']) && !isset($event['exdates'])) $event['exdates'] = $orig['exdates'];
            if (!empty($orig['overrides']) && !isset($event['overrides'])) $event['overrides'] = $orig['overrides'];
            if (!empty($orig['completed_dates']) && !isset($event['completed_dates'])) $event['completed_dates'] = $orig['completed_dates'];
            unset($event['recurrence_parent'], $event['occurrence_date'], $event['is_override']);
            $data['events'][$foundIdx] = $event;
            return ['save' => true, 'data' => $data, 'response' => ['status' => 'success', 'event' => $event]];
        });
        echo json_encode($tx['ok'] ? $tx['result'] : ['status' => 'error', 'message' => $tx['message']]);
        exit;
    }

    if ($action === 'toggle_complete') {
        $id = $input['id'] ?? null;
        $occDate = $input['occurrence_date'] ?? null;
        if (!$id) {
            echo json_encode(['status' => 'error', 'message' => 'Missing id']);
            exit;
        }
        $baseId = resolveBaseEventId($id);
        $tx = withLockedData($dataFile, function ($data) use ($baseId, $id, $occDate) {
            foreach ($data['events'] as $i => $e) {
                if ($e['id'] === $baseId || $e['id'] === $id) {
                    $isRecurring = !empty($e['recurrence']) && $e['recurrence'] !== 'none';
                    if ($isRecurring && $occDate) {
                        $completedDates = $e['completed_dates'] ?? [];
                        $idx = array_search($occDate, $completedDates, true);
                        if ($idx !== false) {
                            array_splice($completedDates, $idx, 1);
                            $newState = false;
                        } else {
                            $completedDates[] = $occDate;
                            $newState = true;
                        }
                        $data['events'][$i]['completed_dates'] = array_values(array_unique($completedDates));
                        if (isset($data['events'][$i]['overrides'][$occDate])) {
                            $data['events'][$i]['overrides'][$occDate]['completed'] = $newState;
                        }
                    } else {
                        $newState = empty($e['completed']);
                        $data['events'][$i]['completed'] = $newState;
                    }
                    return ['save' => true, 'data' => $data, 'response' => ['status' => 'success', 'completed' => $newState]];
                }
            }
            return ['save' => false, 'response' => ['status' => 'error', 'message' => 'Event not found']];
        });
        echo json_encode($tx['ok'] ? $tx['result'] : ['status' => 'error', 'message' => $tx['message']]);
        exit;
    }

    if ($action === 'delete') {
        $id = $input['id'] ?? null;
        $scope = $input['scope'] ?? 'all';
        $occDate = $input['occurrence_date'] ?? null;
        if (!$id) {
            echo json_encode(['status' => 'error', 'message' => 'Missing id']);
            exit;
        }
        $baseId = resolveBaseEventId($id);
        $tx = withLockedData($dataFile, function ($data) use ($baseId, $id, $scope, $occDate) {
            if ($scope === 'single' && $occDate) {
                foreach ($data['events'] as $i => $e) {
                    if ($e['id'] === $baseId || $e['id'] === $id) {
                        $ex = $e['exdates'] ?? [];
                        $ex[] = $occDate;
                        $data['events'][$i]['exdates'] = array_values(array_unique($ex));
                        return ['save' => true, 'data' => $data, 'response' => ['status' => 'success']];
                    }
                }
                return ['save' => false, 'response' => ['status' => 'error', 'message' => 'Event not found']];
            }
            if ($scope === 'following' && $occDate) {
                foreach ($data['events'] as $i => $e) {
                    if ($e['id'] === $baseId || $e['id'] === $id) {
                        if ($occDate <= $e['date']) {
                            array_splice($data['events'], $i, 1);
                        } else {
                            $data['events'][$i]['recurrence_end'] = (new DateTime($occDate))->modify('-1 day')->format('Y-m-d');
                        }
                        return ['save' => true, 'data' => $data, 'response' => ['status' => 'success']];
                    }
                }
                return ['save' => false, 'response' => ['status' => 'error', 'message' => 'Event not found']];
            }
            $data['events'] = array_values(array_filter($data['events'], fn($e) => $e['id'] !== $baseId && $e['id'] !== $id));
            return ['save' => true, 'data' => $data, 'response' => ['status' => 'success']];
        });
        echo json_encode($tx['ok'] ? $tx['result'] : ['status' => 'error', 'message' => $tx['message']]);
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

    if ($action === 'update_calendar') {
        $calId = $input['id'] ?? '';
        $tx = withLockedData($dataFile, function ($data) use ($calId, $input) {
            $calendars = $data['calendars'] ?? [];
            $updated = null;
            foreach ($calendars as &$c) {
                if (($c['id'] ?? '') === $calId) {
                    if (isset($input['label']) && trim((string)$input['label']) !== '') {
                        $c['label'] = mb_substr(trim((string)$input['label']), 0, 80);
                        $c['label_custom'] = true;
                    }
                    if (isset($input['color'])) {
                        $c['color'] = preg_replace('/[^a-z]/', '', (string)$input['color']) ?: null;
                    }
                    if (isset($input['visible'])) {
                        $c['visible'] = (bool)$input['visible'];
                    }
                    $updated = $c;
                    unset($updated['url']);
                    break;
                }
            }
            unset($c);
            if (!$updated) {
                return ['save' => false, 'response' => ['status' => 'error', 'message' => 'No such linked calendar']];
            }
            $data['calendars'] = $calendars;
            return ['save' => true, 'data' => $data, 'response' => ['status' => 'success', 'calendar' => $updated]];
        });
        echo json_encode($tx['ok'] ? $tx['result'] : ['status' => 'error', 'message' => $tx['message']]);
        exit;
    }

    if ($action === 'update_settings') {
        $incoming = $input['settings'] ?? [];
        if (!is_array($incoming)) $incoming = [];
        $tx = withLockedData($dataFile, function ($data) use ($incoming, $username) {
            $settings = $data['settings'] ?? [];
            $allowedKeys = ['secondary_timezone', 'default_reminder_minutes', 'gotify_enabled', 'local_calendar_visible'];
            if (is_array($incoming['hidden_app_calendars'] ?? null)) {
                $settings['hidden_app_calendars'] = array_values(array_intersect(array_keys(APP_CALENDARS), $incoming['hidden_app_calendars']));
            }
            foreach ($allowedKeys as $k) {
                if (array_key_exists($k, $incoming)) {
                    $settings[$k] = $incoming[$k];
                }
            }
            unset($settings['gotify_url'], $settings['gotify_token']);
            $data['settings'] = $settings;
            $pub = $settings + ['push_available' => in_array($username, REMINDER_PUSH_USERS, true)];
            return ['save' => true, 'data' => $data, 'response' => ['status' => 'success', 'settings' => $pub]];
        });
        echo json_encode($tx['ok'] ? $tx['result'] : ['status' => 'error', 'message' => $tx['message']]);
        exit;
    }

    if ($action === 'get_feed_token' || $action === 'rotate_feed_token') {
        $rotate = ($action === 'rotate_feed_token');
        $tx = withLockedData($dataFile, function ($data) use ($rotate) {
            $settings = $data['settings'] ?? [];
            $oldToken = $settings['feed_token'] ?? null;
            if ($rotate || empty($oldToken)) {
                $newToken = bin2hex(random_bytes(24));
                $settings['feed_token'] = $newToken;
                $data['settings'] = $settings;
                return ['save' => true, 'data' => $data, 'response' => ['status' => 'success', 'token' => $newToken, 'old_token' => $oldToken]];
            }
            return ['save' => false, 'response' => ['status' => 'success', 'token' => $oldToken, 'old_token' => null]];
        });
        if ($tx['ok'] && ($tx['result']['status'] ?? '') === 'success') {
            updateFeedTokenMap($username, $tx['result']['token'], $tx['result']['old_token'] ?? null);
            unset($tx['result']['old_token']);
        }
        echo json_encode($tx['ok'] ? $tx['result'] : ['status' => 'error', 'message' => $tx['message']]);
        exit;
    }

    if (in_array($action, ['period_save', 'period_delete', 'period_settings'], true)) {
        $tx = withLockedData($periodFile, function ($raw) use ($action, $input) {
            $data = periodData($raw);
            $str = fn($k) => is_string($input[$k] ?? null) ? $input[$k] : '';
            if ($action === 'period_save') {
                $res = periodSave($data, $str('start'), $str('end'), $str('original_start'), date('Y-m-d'));
            } elseif ($action === 'period_delete') {
                $res = periodDelete($data, $str('start'));
            } else {
                $res = periodSettings($data, is_array($input['settings'] ?? null) ? $input['settings'] : []);
            }
            if (!$res['ok']) {
                return ['save' => false, 'response' => ['status' => 'error', 'message' => $res['message']]];
            }
            return ['save' => true, 'data' => $res['data'], 'response' => ['status' => 'success', 'period' => $res['data']]];
        });
        echo json_encode($tx['ok'] ? $tx['result'] : ['status' => 'error', 'message' => $tx['message']]);
        exit;
    }

    echo json_encode(['status' => 'error', 'message' => 'Unknown action']);
    exit;
}

echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);

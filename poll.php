<?php
/** "Find a time". Guests: GET see, GET ics, POST answer, POST withdraw. The owner, signed in: POST mine, create, choose, reopen, drop, remove, seen. */
require_once __DIR__ . '/../sso/auth.php';
require 'config.php';
require_once __DIR__ . '/src/PlannerFunctions.php';
require_once __DIR__ . '/src/Polls.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');

function out(array $d, int $status = 200): never {
    http_response_code($status);
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/** Changes the question under its lock. $fn returns the new question, or what is wrong. */
function change(string $id, callable $fn): array {
    if (!is_file(pollFile($id))) out(['error' => 'This link no longer works'], 404);
    $r = withLockedData(pollFile($id), function ($poll) use ($fn) {
        if (!isset($poll['options'])) return ['save' => false, 'response' => 'This link no longer works'];
        $new = $fn($poll);
        return is_string($new) ? ['save' => false, 'response' => $new] : ['save' => true, 'data' => $new];
    });
    if (!$r['ok']) out(['error' => 'It could not be saved. Try again'], 500);
    if (is_string($r['result'])) out(['error' => $r['result']], 409);
    return $r['data'];
}

$action = $_GET['action'] ?? '';
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
$in = $post ? json_decode((string)file_get_contents('php://input', false, null, 0, 20000), true) : $_GET;
if (!is_array($in)) out(['error' => 'That could not be read'], 400);
$id = pollId($in['p'] ?? null);
$now = time();

if (!$post) {
    $poll = $id ? pollRead($id) : null;
    if (!$poll) out(['error' => 'This link no longer works'], 404);
    if ($action === 'ics') {
        $option = array_column($poll['options'], null, 'id')[$poll['chosen'] ?? ''] ?? null;
        if (!$option) out(['error' => 'No time has been chosen yet'], 409);
        header('Content-Type: text/calendar; charset=utf-8');
        header('Content-Disposition: attachment; filename="event.ics"');
        exit(pollIcs($id, $poll, $option));
    }
    out(['error' => 'Unknown'], 400);
}

if ($action === 'see') {
    $poll = $id ? pollRead($id) : null;
    if (!$poll) out(['error' => 'This link no longer works'], 404);
    out(pollView($id, $poll, is_string($in['key'] ?? null) ? $in['key'] : null));
}
if ($action === 'answer') {
    if (!$id) out(['error' => 'This link no longer works'], 404);
    $key = null;
    $poll = change($id, function ($poll) use ($in, $now, &$key) {
        $r = pollAnswer($poll, $in, $now);
        if (is_string($r)) return $r;
        [$poll, $key] = $r;
        return $poll;
    });
    out(['key' => $key] + pollView($id, $poll, $key));
}

$user = optionalAuth();
if (!$user) out(['error' => 'You are signed out'], 401);
if (!ssoVerifyCsrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) out(['error' => 'The page is too old. Reload it'], 403);
$username = preg_replace('/[^a-zA-Z0-9_-]/', '', $user['username']);
if ($username === '') out(['error' => 'You are signed out'], 401);
$own = fn($poll, $fn) => $poll['owner'] === $username ? $fn($poll) : 'This is not your question';

switch ($action) {
    case 'mine':
        $all = [];
        foreach (pollsOf($username, $now) as $pid => $poll) $all[] = pollView($pid, $poll) + ['created' => $poll['created'], 'seen' => $poll['seen']];
        out(['polls' => $all]);

    case 'create':
        if (count(pollsOf($username, $now)) >= POLL_MAX_OPEN) out(['error' => 'Remove some old questions first'], 409);
        $poll = pollMake($in, $username, $user['display_name'] ?: $username, $now);
        if (is_string($poll)) out(['error' => $poll], 422);
        $pid = pollNewId();
        $r = withLockedData(pollFile($pid), fn() => ['save' => true, 'data' => $poll]);
        if (!$r['ok']) out(['error' => 'It could not be saved. Try again'], 500);
        out(pollView($pid, $poll) + ['created' => $poll['created'], 'seen' => $poll['seen']]);

    case 'choose':
        if (!$id) out(['error' => 'This link no longer works'], 404);
        $poll = change($id, fn($poll) => $own($poll, function ($poll) use ($in) {
            if ($poll['chosen'] !== null) return 'The time is already decided';
            if (!in_array($in['option'] ?? null, array_column($poll['options'], 'id'), true)) return 'That time is not among the suggestions';
            return ['chosen' => $in['option']] + $poll;
        }));
        $option = array_column($poll['options'], null, 'id')[$poll['chosen']];
        $event = ['id' => uniqid('evt_', true), 'created_at' => date('Y-m-d H:i:s'), 'poll' => $id] + pollEvent($poll, $option);
        $r = withLockedData(DATA_DIR . $username . '_events.json', function ($d) use ($event) {
            $d['events'][] = $event;
            return ['save' => true, 'data' => $d];
        });
        out(['event' => $r['ok'] ? $event : null] + pollView($id, $poll));

    case 'reopen':
        if (!$id) out(['error' => 'This link no longer works'], 404);
        $poll = change($id, fn($poll) => $own($poll, fn($poll) => ['chosen' => null] + $poll));
        // The event that was made from it goes too
        withLockedData(DATA_DIR . $username . '_events.json', function ($d) use ($id) {
            $left = array_values(array_filter($d['events'] ?? [], fn($e) => ($e['poll'] ?? null) !== $id));
            return ['save' => count($left) !== count($d['events'] ?? []), 'data' => ['events' => $left] + $d];
        });
        out(pollView($id, $poll));

    case 'drop':
        if (!$id) out(['error' => 'This link no longer works'], 404);
        out(pollView($id, change($id, fn($poll) => $own($poll, function ($poll) use ($in) {
            $poll['answers'] = array_values(array_filter($poll['answers'], fn($a) => $a['name'] !== ($in['name'] ?? null)));
            return $poll;
        }))));

    case 'seen':
        if (!$id) out(['error' => 'This link no longer works'], 404);
        change($id, fn($poll) => $own($poll, fn($poll) => ['seen' => pollStamp()] + $poll));
        out(['ok' => true]);

    case 'remove':
        $poll = $id ? pollRead($id) : null;
        if (!$poll || $poll['owner'] !== $username) out(['error' => 'This is not your question'], 404);
        pollDelete($id);
        out(['ok' => true]);
}
out(['error' => 'Unknown'], 400);

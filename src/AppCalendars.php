<?php
/**
 * Read-only calendars from the sibling apps: Hemkoll's jobs and warranties, HouseMatch's viewings and
 * Travel's trips with fixed dates. Built on every read, never stored, so they are not in the ICS export
 * or the public feed. A sibling that is missing or unreadable just shows nothing.
 */

const APP_CALENDARS = [
    'app:hemkoll'    => ['label' => 'Hemkoll', 'color' => 'orange', 'url' => '/hemkoll/'],
    'app:housematch' => ['label' => 'Husvisningar', 'color' => 'pink', 'url' => '/housematch/'],
    'app:travel'     => ['label' => 'Resor (bevakade)', 'color' => 'cyan', 'url' => '/travel/'],
];

/** ['calendars' => [...], 'events' => [...]]; a calendar with no events is left out. */
function appCalendars(string $username, array $hidden, string $today, string $www = __DIR__ . '/../..'): array
{
    $byCal = [];
    foreach (['app:hemkoll' => 'hemkollEvents', 'app:housematch' => 'viewingEvents', 'app:travel' => 'tripEvents'] as $id => $fn) {
        try {
            $byCal[$id] = $fn($username, $today, $www);
        } catch (Throwable $e) {
            error_log("planner: $id: " . $e->getMessage());
            $byCal[$id] = [];
        }
    }
    $out = ['calendars' => [], 'events' => []];
    foreach ($byCal as $id => $events) {
        if (!$events) continue;
        $cal = APP_CALENDARS[$id];
        $out['calendars'][] = ['id' => $id, 'app' => true, 'visible' => !in_array($id, $hidden, true)] + $cal;
        foreach ($events as $e) {
            $out['events'][] = $e + ['end_date' => null, 'start_time' => null, 'end_time' => null, 'all_day' => empty($e['start_time']), 'type' => 'deadline',
                'location' => '', 'description' => '', 'completed' => false, 'recurrence' => 'none',
                'calendar_id' => $id, 'color' => $cal['color'], 'readonly' => true, 'app_url' => $cal['url'], 'app_label' => $cal['label']];
        }
    }
    return $out;
}

function appUserJson(string $dir, string $username): array
{
    $name = preg_replace('/[^a-zA-Z0-9_-]/', '', $username);
    $file = "$dir/$name.json";
    return $name !== '' && is_file($file) ? (json_decode((string)file_get_contents($file), true) ?: []) : [];
}

function hemkollEvents(string $username, string $today, string $www): array
{
    if (!is_file("$www/hemkoll/config.php")) return [];
    require_once "$www/hemkoll/src/Hemkoll.php";
    $state = appUserJson("$www/hemkoll/data", $username);
    if (!$state) return [];
    $view = Hemkoll::view($state, $today);
    $names = array_column($view['items'], 'name', 'id');
    $out = [];
    foreach ($view['jobs'] as $j) {
        $late = $j['nextDue'] < $today;
        $out[] = ['id' => 'app_hemkoll_' . $j['id'], 'date' => $late ? $today : $j['nextDue'],
            'title' => $j['name'] . (isset($names[$j['itemId']]) ? ' (' . $names[$j['itemId']] . ')' : ''),
            'description' => trim(($late ? "Försenat sedan {$j['nextDue']}.\n" : '') . ($j['notes'] ?? '')), 'app_url' => '/hemkoll/#jobb'];
    }
    foreach ($view['items'] as $i) {
        if (empty($i['warrantyEnd']) || $i['warrantyEnd'] < $today) continue;
        $out[] = ['id' => 'app_warranty_' . $i['id'], 'date' => $i['warrantyEnd'], 'title' => 'Garantin går ut: ' . $i['name'], 'app_url' => '/hemkoll/#saker'];
    }
    return $out;
}

function viewingEvents(string $username, string $today, string $www): array
{
    if (!is_file("$www/housematch/src/Viewings.php")) return [];
    require_once "$www/housematch/src/Viewings.php";
    $out = [];
    foreach (hvForUser("$www/housematch/data/viewings", $username) as $id => $v) {
        if (empty($v['when']) || $v['status'] === 'passed') continue;
        [$date, $time] = explode('T', $v['when']);
        // Viewings are short; an hour from 23:00 would end on the next day.
        $end = date('H:i', min(strtotime("$date $time +45 minutes"), strtotime("$date 23:59")));
        $place = trim($v['address'] . ', ' . $v['municipality'], ', ');
        $out[] = ['id' => 'app_viewing_' . substr(md5((string)$id), 0, 12), 'date' => $date, 'start_time' => $time, 'end_time' => $end, 'type' => 'meeting',
            'title' => 'Visning: ' . $v['address'], 'location' => $place, 'description' => trim($v['note'] . "\n" . $v['url'])];
    }
    return $out;
}

function tripEvents(string $username, string $today, string $www): array
{
    $out = [];
    foreach (appUserJson("$www/travel/data/watches", $username) as $w) {
        // A watch over a span of dates is a search; one departure and one return date is a trip.
        if (empty($w['active']) || empty($w['depart_from']) || $w['depart_from'] !== ($w['depart_to'] ?? null)) continue;
        if (empty($w['one_way']) && (empty($w['return_from']) || $w['return_from'] !== ($w['return_to'] ?? null))) continue;
        $prices = array_filter(array_column($w['hits'] ?? [], 'price'), 'is_numeric');
        $out[] = ['id' => 'app_trip_' . $w['id'], 'date' => $w['depart_from'], 'end_date' => empty($w['one_way']) ? $w['return_from'] : null, 'type' => 'meeting',
            'title' => '✈ ' . ($w['label'] ?: $w['origin'] . '–' . $w['destination']),
            'description' => 'Prisbevakad resa, inte bokad här.' . ($prices ? ' Billigast nu: ' . number_format(min($prices), 0, ',', ' ') . ' ' . ($w['currency'] ?? 'SEK') . '.' : '')];
    }
    return $out;
}

<?php

function expandRecurrence($events) {
    $DAY_MAP = ['SU'=>0,'MO'=>1,'TU'=>2,'WE'=>3,'TH'=>4,'FR'=>5,'SA'=>6];
    $expanded = [];
    $now = new DateTime();
    $limit = clone $now;
    $limit->modify('+1 year');
    $pastLimit = clone $now;
    $pastLimit->modify('-1 year');
    foreach ($events as $evt) {
        if (empty($evt['recurrence']) || $evt['recurrence'] === 'none') {
            $expanded[] = $evt;
            continue;
        }
        $start = new DateTime($evt['date']);
        $until = isset($evt['recurrence_end']) && $evt['recurrence_end'] ? new DateTime($evt['recurrence_end']) : clone $limit;
        if ($until > $limit) $until = clone $limit;
        $interval = ['daily' => 'P1D', 'weekly' => 'P1W', 'monthly' => 'P1M', 'yearly' => 'P1Y'][$evt['recurrence']] ?? 'P1W';
        $intervalN = isset($evt['recurrence_interval']) && intval($evt['recurrence_interval']) > 1 ? intval($evt['recurrence_interval']) : 1;
        $byday = isset($evt['recurrence_byday']) && !empty($evt['recurrence_byday']) ? explode(',', $evt['recurrence_byday']) : [];
        $bydayNums = array_map(function($d) use ($DAY_MAP) { return $DAY_MAP[strtoupper($d)] ?? null; }, $byday);
        $bydayNums = array_filter($bydayNums, function($d) { return $d !== null; });

        $di = new DateInterval($interval);
        if ($intervalN > 1) $di = new DateInterval(str_replace('P1', 'P' . $intervalN, $interval));

        $period = new DatePeriod($start, $di, $until);
        $idx = 0;
        foreach ($period as $d) {
            if (!empty($bydayNums)) {
                if (!in_array((int)$d->format('w'), $bydayNums)) continue;
            }
            if ($d < $pastLimit) { $idx++; continue; }
            if ($d > $until) break;
            $occ = $evt;
            $occ['date'] = $d->format('Y-m-d');
            $occ['id'] = $evt['id'] . '_' . $d->format('Ymd');
            $occ['recurrence_parent'] = $evt['id'];
            $occ['recurrence_idx'] = $idx;
            if (!empty($occ['end_date']) && $occ['end_date'] !== $evt['date']) {
                $startDt = new DateTime($evt['date']);
                $endDt = new DateTime($evt['end_date']);
                $diffDays = $startDt->diff($endDt)->days;
                $occEnd = clone $d;
                $occEnd->modify('+' . $diffDays . ' days');
                $occ['end_date'] = $occEnd->format('Y-m-d');
            }
            $expanded[] = $occ;
            $idx++;
        }
    }
    return $expanded;
}

function generateICS($events) {
    $ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Planner//EN\r\nCALSCALE:GREGORIAN\r\n";
    foreach ($events as $evt) {
        $dtStart = str_replace('-', '', $evt['date']);
        $dtEnd = $dtStart;
        if (!empty($evt['start_time'])) {
            $dtStart .= 'T' . str_replace(':', '', $evt['start_time']) . '00';
            if (!empty($evt['end_time'])) {
                if (!empty($evt['end_date'])) {
                    $dtEnd = str_replace('-', '', $evt['end_date']) . 'T' . str_replace(':', '', $evt['end_time']) . '00';
                } else {
                    $dtEnd = str_replace('-', '', $evt['date']) . 'T' . str_replace(':', '', $evt['end_time']) . '00';
                }
            } else {
                $h = intval($evt['start_time']);
                $dtEnd = str_replace('-', '', $evt['date']) . 'T' . sprintf('%02d', $h + 1) . str_replace(':', '', substr($evt['start_time'], 2)) . '00';
            }
        }
        if ($evt['all_day'] ?? false) {
            $dtStart = str_replace('-', '', $evt['date']);
            if (!empty($evt['end_date'])) {
                $endDay = (new DateTime($evt['end_date']))->modify('+1 day')->format('Ymd');
            } else {
                $endDay = (new DateTime($evt['date']))->modify('+1 day')->format('Ymd');
            }
            $dtEnd = $endDay;
            $ics .= "BEGIN:VEVENT\r\nDTSTART;VALUE=DATE:{$dtStart}\r\nDTEND;VALUE=DATE:{$dtEnd}\r\n";
        } elseif (!empty($evt['start_time'])) {
            $ics .= "BEGIN:VEVENT\r\nDTSTART:{$dtStart}\r\nDTEND:{$dtEnd}\r\n";
        } else {
            $dtStart = str_replace('-', '', $evt['date']);
            if (!empty($evt['end_date'])) {
                $dtEnd = (new DateTime($evt['end_date']))->modify('+1 day')->format('Ymd');
            } else {
                $dtEnd = (new DateTime($evt['date']))->modify('+1 day')->format('Ymd');
            }
            $ics .= "BEGIN:VEVENT\r\nDTSTART;VALUE=DATE:{$dtStart}\r\nDTEND;VALUE=DATE:{$dtEnd}\r\n";
        }
        $ics .= "SUMMARY:" . addcslashes($evt['title'], "\r\n;,:") . "\r\n";
        if (!empty($evt['description'])) {
            $ics .= "DESCRIPTION:" . addcslashes($evt['description'], "\r\n;,:") . "\r\n";
        }
        if (!empty($evt['recurrence']) && $evt['recurrence'] !== 'none') {
            $rrule = ['daily' => 'FREQ=DAILY', 'weekly' => 'FREQ=WEEKLY', 'monthly' => 'FREQ=MONTHLY', 'yearly' => 'FREQ=YEARLY'][$evt['recurrence']] ?? '';
            if ($rrule) {
                if (!empty($evt['recurrence_interval']) && intval($evt['recurrence_interval']) > 1) {
                    $rrule .= ';INTERVAL=' . intval($evt['recurrence_interval']);
                }
                if (!empty($evt['recurrence_byday'])) {
                    $rrule .= ';BYDAY=' . $evt['recurrence_byday'];
                }
                if (!empty($evt['recurrence_end'])) {
                    $until = str_replace('-', '', $evt['recurrence_end']) . 'T235959';
                    $rrule .= ";UNTIL={$until}";
                }
                $ics .= "RRULE:{$rrule}\r\n";
            }
        }
        $ics .= "UID:{$evt['id']}@planner\r\nEND:VEVENT\r\n";
    }
    $ics .= "END:VCALENDAR\r\n";
    return $ics;
}

/**
 * Google Calendar hands out at least four different links for one calendar and
 * only one of them is a feed a calendar app can read. Turn whatever was pasted
 * into a fetchable ICS URL, or return null if it cannot be one at all.
 *
 * Handled:
 *   - the iCal feed itself (public/basic.ics, private-<key>/basic.ics, .../full)
 *   - the embed/render page link      (…/calendar/embed?src=<id>)
 *   - the "get shareable link" form   (…/calendar/u/0?cid=<base64url of id>)
 *   - a bare Calendar ID              (abc123@group.calendar.google.com)
 *   - webcal:// and webcals://
 *   - a missing scheme (calendar.google.com/calendar/ical/…)
 * A feed on any other host is passed through untouched.
 */
function normalizeCalendarUrl($raw) {
    $url = trim((string)$raw);
    $url = trim($url, "<>\"' \t\r\n");
    if ($url === '') return null;

    // webcal is a scheme for handing a URL to a calendar app; on the wire it is https
    if (preg_match('#^webcals?://#i', $url)) {
        $url = 'https://' . preg_replace('#^webcals?://#i', '', $url);
    }

    // A bare Calendar ID is what Google's settings page shows above the feed URLs,
    // and it is the shortest thing on that page, so it is what people copy.
    if (isGoogleCalendarId($url)) {
        return googleIcalUrl($url);
    }

    if (!preg_match('#^[a-z][a-z0-9+.\-]*://#i', $url)) {
        // "calendar.google.com/calendar/ical/…" — no scheme, but still a URL
        if (!preg_match('#^[A-Za-z0-9.\-]+\.[A-Za-z]{2,}([/?]|$)#', $url)) return null;
        $url = 'https://' . $url;
    }

    $parts = parse_url($url);
    if (!$parts || empty($parts['host'])) return null;
    $host = strtolower($parts['host']);
    if ($host !== 'calendar.google.com' && $host !== 'www.google.com' && $host !== 'google.com') {
        return $url; // another provider's feed — not ours to rewrite
    }

    $query = $parts['query'] ?? '';

    // Already a feed URL: normalise the ID's encoding and make sure it ends in .ics.
    // Split the raw string rather than parse_url()'s path: an unencoded '#' in an ID
    // (en.usa#holiday@…) is a URL fragment to parse_url and to curl, so the path stops
    // at "en.usa" and Google answers 404 for a calendar that is public.
    $icalPos = stripos($url, '/calendar/ical/');
    if ($icalPos !== false) {
        $rest = explode('?', substr($url, $icalPos + 15), 2)[0];
        $seg = explode('/', $rest);
        if (count($seg) >= 3 && $seg[0] !== '' && $seg[1] !== '' && $seg[2] !== '') {
            $id = rawurldecode($seg[0]);
            $access = preg_match('/^(public|private(-[A-Za-z0-9_\-]+)?)$/i', $seg[1]) ? strtolower($seg[1]) : $seg[1];
            $file = $seg[2];
            if (!preg_match('/\.ics$/i', $file)) $file .= '.ics';
            return 'https://calendar.google.com/calendar/ical/' . rawurlencode($id) . '/' . $access . '/' . $file;
        }
    }

    // A page link (embed / render / the cid share link) — dig the calendar ID out of it.
    $srcs = googleQueryValues($query, 'src');
    foreach ($srcs as $src) {
        if (isGoogleCalendarId($src)) return googleIcalUrl($src);
    }
    foreach (googleQueryValues($query, 'cid') as $cid) {
        $id = decodeGoogleCid($cid);
        if ($id !== null) return googleIcalUrl($id);
    }

    return $url; // a Google page we cannot rewrite; the content check explains why
}

/** Is this a Google calendar ID? Note '#' is legal in one (en.usa#holiday@…). */
function isGoogleCalendarId($s) {
    return (bool)preg_match('/^[A-Za-z0-9._%+#\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}$/', (string)$s);
}

function googleIcalUrl($id) {
    return 'https://calendar.google.com/calendar/ical/' . rawurlencode($id) . '/public/basic.ics';
}

/** All values for one query key, in order — Google's embed links repeat src=. */
function googleQueryValues($query, $key) {
    $out = [];
    foreach (explode('&', (string)$query) as $pair) {
        if ($pair === '') continue;
        $eq = strpos($pair, '=');
        if ($eq === false) continue;
        if (urldecode(substr($pair, 0, $eq)) !== $key) continue;
        $out[] = urldecode(substr($pair, $eq + 1));
    }
    return $out;
}

/** cid is base64url of the calendar ID — except when it is already the ID. */
function decodeGoogleCid($cid) {
    if (isGoogleCalendarId($cid)) return $cid;
    $b64 = strtr($cid, '-_', '+/');
    $pad = strlen($b64) % 4;
    if ($pad) $b64 .= str_repeat('=', 4 - $pad);
    $decoded = base64_decode($b64, true);
    if ($decoded !== false && isGoogleCalendarId($decoded)) return $decoded;
    return null;
}

/**
 * A fetch that returns something other than a calendar must say so. Every failure
 * mode here otherwise arrives as "No valid events found", which reads as an empty
 * calendar rather than as the wrong link.
 * Returns an error message, or null when the body really is a calendar.
 */
function icsContentError($body, $contentType, $url) {
    $head = ltrim(substr((string)$body, 0, 8192), "\xEF\xBB\xBF \t\r\n");
    if (stripos($head, 'BEGIN:VCALENDAR') !== false) return null;

    $isGoogle = stripos((string)$url, 'google.com') !== false;
    $looksHtml = stripos((string)$contentType, 'html') !== false
        || stripos($head, '<html') !== false
        || stripos($head, '<!doctype') !== false;

    if ($looksHtml) {
        return $isGoogle
            ? 'That is a Google Calendar web page, not a calendar feed. ' . googleFeedHint()
            : 'That URL returned a web page, not a calendar feed. Look for a link ending in .ics.';
    }
    $ct = preg_replace('/[^A-Za-z0-9\/;=. \-]/', '', substr((string)$contentType, 0, 60));
    return 'That URL did not return calendar data' . ($ct !== '' ? ' (got ' . $ct . ')' : '') . '.';
}

/** Where the one link that actually is a feed lives in Google's UI. */
function googleFeedHint() {
    return 'In Google Calendar go to Settings, pick the calendar, open "Integrate calendar" and copy the "Public address in iCal format" (it ends in .ics).';
}

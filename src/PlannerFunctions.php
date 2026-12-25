<?php

/**
 * Atomically read-modify-write a JSON data file under an exclusive advisory lock.
 */
function withLockedData($file, callable $fn) {
    $lockFile = $file . '.lock';
    $fp = fopen($lockFile, 'c');
    if (!$fp || !flock($fp, LOCK_EX)) {
        if ($fp) fclose($fp);
        return ['ok' => false, 'message' => 'Could not acquire data lock'];
    }
    try {
        $data = ['events' => []];
        if (file_exists($file)) {
            $decoded = json_decode((string)file_get_contents($file), true);
            if (is_array($decoded)) $data = $decoded;
        }
        $result = $fn($data);
        if (!empty($result['save'])) {
            $toWrite = $result['data'] ?? $data;
            $tmp = $file . '.' . bin2hex(random_bytes(8)) . '.tmp';
            if (file_put_contents($tmp, json_encode($toWrite, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) === false) {
                @unlink($tmp);
                return ['ok' => false, 'message' => 'Failed to save'];
            }
            if (!rename($tmp, $file)) {
                @unlink($tmp);
                return ['ok' => false, 'message' => 'Failed to save'];
            }
        }
        return ['ok' => true, 'result' => $result['response'] ?? null, 'data' => $result['data'] ?? $data];
    } finally {
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}

/**
 * Resolve a possibly occurrence-suffixed event ID (evt_xxx_YYYYMMDD) to its base ID.
 */
function resolveBaseEventId($id) {
    $id = (string)$id;
    if (preg_match('/^(evt_.+)_\d{8}$/', $id, $m)) {
        return $m[1];
    }
    return $id;
}

/**
 * Extract a video conferencing URL (Zoom, Google Meet, Teams, Jitsi, Webex) from text.
 */
function extractMeetingUrl($location = '', $description = '') {
    $haystack = (string)$location . "\n" . (string)$description;
    if (preg_match('#https?://(?:[a-z0-9-]+\.)?(?:zoom\.us/(?:j|my)/[^\s<>"\']+|meet\.google\.com/[a-z]{3}-[a-z]{4}-[a-z]{3}[^\s<>"\']*|teams\.microsoft\.com/l/meetup-join/[^\s<>"\']+|meet\.jit\.si/[^\s<>"\']+|webex\.com/[^\s<>"\']+)#i', $haystack, $m)) {
        return rtrim($m[0], '.,;)');
    }
    return null;
}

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
        $maxCount = isset($evt['recurrence_count']) && intval($evt['recurrence_count']) > 0 ? intval($evt['recurrence_count']) : null;
        $exdates = array_flip($evt['exdates'] ?? []);
        $overrides = $evt['overrides'] ?? [];
        $completedDates = array_flip($evt['completed_dates'] ?? []);

        $interval = ['daily' => 'P1D', 'weekly' => 'P1W', 'monthly' => 'P1M', 'yearly' => 'P1Y'][$evt['recurrence']] ?? 'P1W';
        $intervalN = isset($evt['recurrence_interval']) && intval($evt['recurrence_interval']) > 1 ? intval($evt['recurrence_interval']) : 1;
        $byday = isset($evt['recurrence_byday']) && !empty($evt['recurrence_byday']) ? explode(',', $evt['recurrence_byday']) : [];
        $bydayNums = array_map(function($d) use ($DAY_MAP) {
            $clean = preg_replace('/^-?\d+/', '', strtoupper(trim($d)));
            return $DAY_MAP[$clean] ?? null;
        }, $byday);
        $bydayNums = array_filter($bydayNums, function($d) { return $d !== null; });
        $bysetpos = isset($evt['recurrence_bysetpos']) && $evt['recurrence_bysetpos'] !== '' && $evt['recurrence_bysetpos'] !== null
            ? intval($evt['recurrence_bysetpos']) : null;
        $bymonthday = isset($evt['recurrence_bymonthday']) && intval($evt['recurrence_bymonthday']) > 0
            ? intval($evt['recurrence_bymonthday']) : null;

        $di = new DateInterval($interval);
        if ($intervalN > 1) $di = new DateInterval(str_replace('P1', 'P' . $intervalN, $interval));

        // Monthly with BYDAY + BYSETPOS (e.g. last Friday of the month)
        if ($evt['recurrence'] === 'monthly' && !empty($bydayNums) && $bysetpos !== null) {
            $cursor = new DateTime($start->format('Y-m-01'));
            $idx = 0;
            $emitted = 0;
            while ($cursor <= $until) {
                $year = (int)$cursor->format('Y');
                $month = (int)$cursor->format('m');
                $daysInMonth = (int)$cursor->format('t');
                $matches = [];
                for ($day = 1; $day <= $daysInMonth; $day++) {
                    $cand = new DateTime(sprintf('%04d-%02d-%02d', $year, $month, $day));
                    if (in_array((int)$cand->format('w'), $bydayNums, true)) {
                        $matches[] = $cand;
                    }
                }
                if (!empty($matches)) {
                    $posIdx = $bysetpos > 0 ? $bysetpos - 1 : count($matches) + $bysetpos;
                    if (isset($matches[$posIdx])) {
                        $d = $matches[$posIdx];
                        if ($d >= $start && $d <= $until) {
                            $dateStr = $d->format('Y-m-d');
                            if (!isset($exdates[$dateStr])) {
                                $emitted++;
                                if ($maxCount !== null && $emitted > $maxCount) break;
                                if ($d >= $pastLimit) {
                                    $occ = buildOccurrence($evt, $dateStr, $idx, $overrides, $completedDates);
                                    $expanded[] = $occ;
                                }
                                $idx++;
                            }
                        }
                    }
                }
                $cursor->modify('+' . $intervalN . ' months');
            }
            continue;
        }

        // DatePeriod excludes the end date by default, so include $until by adding 1 second.
        $periodEnd = clone $until;
        $periodEnd->modify('+1 second');
        // Weekly on chosen weekdays ("Tuesdays and Thursdays") goes day by day, in every Nth week counted from Monday.
        $weekly = $evt['recurrence'] === 'weekly' && !empty($bydayNums);
        $firstMonday = (clone $start)->setTime(0, 0)->modify('-' . ((int)$start->format('N') - 1) . ' days');
        $period = new DatePeriod($start, $weekly ? new DateInterval('P1D') : $di, $periodEnd);
        $idx = 0;
        $emitted = 0;
        foreach ($period as $d) {
            if (!empty($bydayNums)) {
                if (!in_array((int)$d->format('w'), $bydayNums, true)) continue;
            }
            if ($weekly && $intervalN > 1 && intdiv((int)$firstMonday->diff($d)->days, 7) % $intervalN !== 0) continue;
            if ($bymonthday !== null && (int)$d->format('j') !== $bymonthday) continue;
            if ($d > $until) break;
            $dateStr = $d->format('Y-m-d');
            if (isset($exdates[$dateStr])) {
                $idx++;
                continue;
            }
            $emitted++;
            if ($maxCount !== null && $emitted > $maxCount) break;
            if ($d < $pastLimit) { $idx++; continue; }
            $expanded[] = buildOccurrence($evt, $dateStr, $idx, $overrides, $completedDates);
            $idx++;
        }
    }
    return $expanded;
}

function buildOccurrence($evt, $dateStr, $idx, $overrides, $completedDates) {
    $occ = $evt;
    $occ['occurrence_date'] = $dateStr;
    $occ['date'] = $dateStr;
    $occ['id'] = $evt['id'] . '_' . str_replace('-', '', $dateStr);
    $occ['recurrence_parent'] = $evt['id'];
    $occ['recurrence_idx'] = $idx;
    if (!empty($occ['end_date']) && $occ['end_date'] !== $evt['date']) {
        $startDt = new DateTime($evt['date']);
        $endDt = new DateTime($evt['end_date']);
        $diffDays = $startDt->diff($endDt)->days;
        $occEnd = new DateTime($dateStr);
        $occEnd->modify('+' . $diffDays . ' days');
        $occ['end_date'] = $occEnd->format('Y-m-d');
    }
    if (isset($completedDates[$dateStr])) {
        $occ['completed'] = true;
    }
    if (isset($overrides[$dateStr]) && is_array($overrides[$dateStr])) {
        foreach ($overrides[$dateStr] as $k => $v) {
            if ($k === 'id' || $k === 'recurrence_parent') continue;
            $occ[$k] = $v;
        }
        $occ['is_override'] = true;
    }
    return $occ;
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
        if (!empty($evt['location'])) {
            $ics .= "LOCATION:" . addcslashes($evt['location'], "\r\n;,:") . "\r\n";
        }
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
                if (!empty($evt['recurrence_bysetpos'])) {
                    $rrule .= ';BYSETPOS=' . intval($evt['recurrence_bysetpos']);
                }
                if (!empty($evt['recurrence_bymonthday'])) {
                    $rrule .= ';BYMONTHDAY=' . intval($evt['recurrence_bymonthday']);
                }
                if (!empty($evt['recurrence_count']) && intval($evt['recurrence_count']) > 0) {
                    $rrule .= ';COUNT=' . intval($evt['recurrence_count']);
                }
                if (!empty($evt['recurrence_end'])) {
                    $until = str_replace('-', '', $evt['recurrence_end']) . 'T235959';
                    $rrule .= ";UNTIL={$until}";
                }
                $ics .= "RRULE:{$rrule}\r\n";
            }
        }
        if (!empty($evt['exdates']) && is_array($evt['exdates'])) {
            $exList = array_map(fn($d) => str_replace('-', '', $d), $evt['exdates']);
            $ics .= "EXDATE;VALUE=DATE:" . implode(',', $exList) . "\r\n";
        }
        if (!empty($evt['attendees']) && is_array($evt['attendees'])) {
            foreach ($evt['attendees'] as $att) {
                $email = is_array($att) ? ($att['email'] ?? '') : (string)$att;
                if (!$email) continue;
                $cn = is_array($att) && !empty($att['name']) ? ';CN=' . addcslashes($att['name'], ';,:') : '';
                $ics .= "ATTENDEE{$cn}:mailto:{$email}\r\n";
            }
        }
        if (isset($evt['reminder_minutes']) && $evt['reminder_minutes'] !== null && $evt['reminder_minutes'] !== '') {
            $mins = intval($evt['reminder_minutes']);
            $ics .= "BEGIN:VALARM\r\nACTION:DISPLAY\r\nDESCRIPTION:Reminder\r\nTRIGGER:-PT{$mins}M\r\nEND:VALARM\r\n";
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

/**
 * Undo RFC 5545 text escaping: \, \; \n and a literal backslash. Our own export
 * also escapes ':' (see generateICS), so that one is undone here as well and a
 * location survives an export/import round trip unchanged.
 */
function icsUnescapeText($val) {
    // One left-to-right pass, so an escaped backslash cannot be re-read as the
    // start of the next escape ("\\\\n" is a backslash then an n, not a newline).
    $out = preg_replace_callback('/\\\\(.)/s', function ($m) {
        return ($m[1] === 'n' || $m[1] === 'N') ? ' ' : $m[1];
    }, (string)$val);
    return trim(str_replace(["\r\n", "\n", "\r"], ' ', $out));
}

/**
 * Parse ICS text into event records. Lifted out of api.php unchanged so that the
 * one-off import and a linked calendar's re-sync cannot drift apart, and so the
 * parser is reachable from a unit test at all.
 */
function parseIcs($icsData, $importSource = null) {
    $icsData = preg_replace('/\r?\n[ \t]/', '', $icsData);
    $parsed = [];
    $lines = preg_split('/\r?\n/', $icsData);
    $inEvent = false;
    $inAlarm = false;
    $current = [];
    foreach ($lines as $line) {
        $line = rtrim($line);
        if ($line === '') continue;
        if ($line === 'BEGIN:VEVENT') {
            $inEvent = true;
            $inAlarm = false;
            $current = ['type' => 'task', 'color' => 'violet', 'all_day' => false, 'completed' => false, 'recurrence' => 'none', 'end_date' => null, 'recurrence_interval' => 1, 'recurrence_byday' => null];
            if ($importSource) $current['import_source'] = $importSource;
        } elseif ($line === 'END:VEVENT') {
            $inEvent = false;
            $inAlarm = false;
            if (!empty($current['title']) && !empty($current['date'])) {
                $current['id'] = uniqid('evt_', true);
                $current['created_at'] = date('Y-m-d H:i:s');
                $parsed[] = $current;
            }
            $current = [];
        } elseif ($inEvent && $line === 'BEGIN:VALARM') {
            $inAlarm = true;
        } elseif ($inEvent && $line === 'END:VALARM') {
            $inAlarm = false;
        } elseif ($inEvent) {
            $colonPos = strpos($line, ':');
            if ($colonPos === false) continue;
            $propPart = substr($line, 0, $colonPos);
            $val = substr($line, $colonPos + 1);
            $propUpper = strtoupper(strtok($propPart, ';'));
            if ($inAlarm) {
                if ($propUpper === 'TRIGGER' && !isset($current['reminder_minutes'])) {
                    if (preg_match('/^-P(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?)?$/i', trim($val), $tm)) {
                        $mins = intval($tm[1] ?? 0) * 1440 + intval($tm[2] ?? 0) * 60 + intval($tm[3] ?? 0);
                        $current['reminder_minutes'] = $mins;
                    }
                }
                continue;
            }
            // RFC 5545 TEXT values escape , ; \ and newlines. SUMMARY and DESCRIPTION used to
            // keep the backslashes, so an imported "Japan\, trip" showed as "Japan\,".
            if ($propUpper === 'SUMMARY') {
                $current['title'] = icsUnescapeText($val);
            } elseif ($propUpper === 'DESCRIPTION') {
                $current['description'] = icsUnescapeText($val);
            } elseif ($propUpper === 'LOCATION') {
                // Also a map query: "Street 1\, 12345 City" must not search for backslashes.
                $current['location'] = icsUnescapeText($val);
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
                if (preg_match('/COUNT=(\d+)/i', $rrule, $m)) {
                    $current['recurrence_count'] = intval($m[1]);
                }
                if (preg_match('/BYMONTHDAY=(\d+)/i', $rrule, $m)) {
                    $current['recurrence_bymonthday'] = intval($m[1]);
                }
                if (preg_match('/BYSETPOS=(-?\d+)/i', $rrule, $m)) {
                    $current['recurrence_bysetpos'] = intval($m[1]);
                }
                if (preg_match('/BYDAY=([+-]?\d*[A-Z,+-]+)/i', $rrule, $m)) {
                    $rawByday = strtoupper($m[1]);
                    if (preg_match('/^(-?\d+)([A-Z]{2})$/', $rawByday, $bm)) {
                        $current['recurrence_bysetpos'] = intval($bm[1]);
                        $current['recurrence_byday'] = $bm[2];
                    } else {
                        $current['recurrence_byday'] = $rawByday;
                    }
                }
                if (stripos($rrule, 'UNTIL=') !== false) {
                    $untilVal = substr($rrule, stripos($rrule, 'UNTIL=') + 6);
                    $untilVal = rtrim(explode(';', $untilVal)[0], 'Z');
                    $untilClean = preg_replace('/[^0-9]/', '', substr($untilVal, 0, 8));
                    if (strlen($untilClean) === 8) {
                        $current['recurrence_end'] = substr($untilClean, 0, 4) . '-' . substr($untilClean, 4, 2) . '-' . substr($untilClean, 6, 2);
                    }
                }
            } elseif ($propUpper === 'EXDATE') {
                foreach (explode(',', $val) as $exItem) {
                    $exClean = preg_replace('/[^0-9]/', '', substr(trim($exItem), 0, 8));
                    if (strlen($exClean) === 8) {
                        $current['exdates'][] = substr($exClean, 0, 4) . '-' . substr($exClean, 4, 2) . '-' . substr($exClean, 6, 2);
                    }
                }
            } elseif ($propUpper === 'ATTENDEE') {
                $email = preg_replace('/^mailto:/i', '', trim($val));
                $cn = null;
                if (preg_match('/CN=([^;:]+)/i', $propPart, $cnM)) {
                    $cn = trim($cnM[1], '"');
                }
                $partstat = null;
                if (preg_match('/PARTSTAT=([^;:]+)/i', $propPart, $psM)) {
                    $partstat = strtoupper(trim($psM[1]));
                }
                if ($email !== '') {
                    $current['attendees'][] = ['email' => $email, 'name' => $cn, 'status' => $partstat];
                }
            } elseif ($propUpper === 'UID') {
                $current['import_uid'] = $val;
            }
        }
    }
    return $parsed;
}

/**
 * A Google "Secret address in iCal format" carries a bearer key for the whole
 * calendar in its path. Never put the raw URL anywhere it will be displayed or
 * copied into an event record — the linked-calendar entry is its only home.
 */
function maskCalendarUrl($url) {
    $masked = preg_replace('#/private-[^/]+/#i', '/private-…/', (string)$url);
    // The same applies to a bare ?key= or ?token= on any other provider's feed.
    return preg_replace('/([?&](?:key|token|secret)=)[^&]+/i', '${1}…', $masked);
}

/** X-WR-CALNAME is the calendar's own name; Google sets it, so it is a better label than a URL. */
function icsCalendarName($icsData) {
    $icsData = preg_replace('/\r?\n[ \t]/', '', (string)$icsData);
    if (!preg_match('/^X-WR-CALNAME(?:;[^:\r\n]*)?:(.*)$/mi', $icsData, $m)) return null;
    $name = trim(str_replace(['\\,', '\;', '\\n', '\\N'], [',', ';', ' ', ' '], rtrim($m[1], "\r")));
    return $name === '' ? null : $name;
}

/** A label for a linked calendar: its own name, else the host it came from. */
function calendarLabel($icsData, $url) {
    $name = icsCalendarName($icsData);
    if ($name !== null) return mb_substr($name, 0, 80);
    $host = parse_url((string)$url, PHP_URL_HOST);
    return $host ?: 'Calendar';
}

/**
 * The key an event is matched by across a re-sync. Prefer the feed's own UID;
 * an event without one still has to match itself next time or every refresh
 * appends a fresh copy of it.
 */
function calendarEventKey($event) {
    if (!empty($event['import_uid'])) return 'uid:' . $event['import_uid'];
    return 'k:' . ($event['title'] ?? '') . '|' . ($event['date'] ?? '') . '|' . ($event['start_time'] ?? '');
}

/**
 * Merge a freshly fetched calendar into the stored events.
 * Only events carrying this calendar_id are touched: an event the user typed in
 * by hand, or imported from a file, is never matched, updated or removed.
 * Returns [$events, ['added' => n, 'updated' => n, 'removed' => n]].
 */
function syncCalendarEvents($events, $parsed, $calendarId) {
    $kept = [];
    $existing = [];
    foreach ($events as $evt) {
        if (($evt['calendar_id'] ?? null) === $calendarId) {
            $existing[calendarEventKey($evt)] = $evt;
        } else {
            $kept[] = $evt;
        }
    }

    $added = 0;
    $updated = 0;
    $seen = [];
    $result = [];
    foreach ($parsed as $evt) {
        $key = calendarEventKey($evt);
        if (isset($seen[$key])) continue; // the same feed listing one event twice
        $seen[$key] = true;
        $evt['calendar_id'] = $calendarId;
        if (isset($existing[$key])) {
            $old = $existing[$key];
            // Keep what belongs to this planner rather than to the feed: the event's
            // own id (a recurrence occurrence id is derived from it), when it was
            // first seen, and whether the user has ticked it off.
            $evt['id'] = $old['id'];
            $evt['created_at'] = $old['created_at'] ?? $evt['created_at'];
            $evt['completed'] = $old['completed'] ?? false;
            if (!empty($old['completed_dates'])) $evt['completed_dates'] = $old['completed_dates'];
            if (!empty($old['exdates'])) $evt['exdates'] = $old['exdates'];
            if (!empty($old['overrides'])) $evt['overrides'] = $old['overrides'];
            $updated++;
        } else {
            $added++;
        }
        $result[] = $evt;
    }

    $removed = 0;
    foreach ($existing as $key => $old) {
        if (!isset($seen[$key])) $removed++;
    }

    return [array_merge($kept, $result), ['added' => $added, 'updated' => $updated, 'removed' => $removed]];
}

/** Find a linked calendar by id. */
function findCalendar($calendars, $id) {
    foreach ($calendars as $cal) {
        if (($cal['id'] ?? null) === $id) return $cal;
    }
    return null;
}

/**
 * The reminders to push now: [['key' =>, 'title' =>, 'message' =>], ...]. A reminder is due from its
 * lead time until the event starts, once per occurrence and lead time ($sent holds the keys already sent).
 */
function dueReminders(array $data, array $sent, int $now): array
{
    $settings = $data['settings'] ?? [];
    if (empty($settings['gotify_enabled'])) return [];
    $isSet = fn($v) => $v !== null && $v !== '';
    $default = $isSet($settings['default_reminder_minutes'] ?? null) ? (int)$settings['default_reminder_minutes'] : 15;

    $due = [];
    foreach (expandRecurrence($data['events'] ?? []) as $evt) {
        if (!empty($evt['all_day']) || empty($evt['start_time']) || !empty($evt['completed'])) continue;
        $mins = $isSet($evt['reminder_minutes'] ?? null) ? (int)$evt['reminder_minutes'] : $default;
        if ($mins < 0) continue;
        $start = strtotime($evt['date'] . ' ' . $evt['start_time']);
        if (!$start || $now < $start - $mins * 60 || $now > $start) continue;
        $key = ($evt['id'] ?? '') . '@' . $evt['date'] . 'T' . $evt['start_time'] . '#' . $mins;
        if (isset($sent[$key])) continue;
        $due[] = [
            'key' => $key,
            'title' => (string)($evt['title'] ?? 'Event'),
            'message' => 'Starting at ' . $evt['start_time'] . (!empty($evt['location']) ? ' · ' . $evt['location'] : ''),
        ];
    }
    return $due;
}

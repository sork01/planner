<?php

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
    if (!$allowed) return $fail('Only http/https/webcal URLs are allowed');

    // Resolve before connecting, reject private addresses, and pin curl to the
    // validated address. Redirects stay disabled so their target cannot bypass
    // these SSRF checks.
    $scheme = parse_url($url, PHP_URL_SCHEME);
    $host = parse_url($url, PHP_URL_HOST);
    $port = parse_url($url, PHP_URL_PORT) ?: ($scheme === 'https' ? 443 : 80);
    if (!$host || strtolower($host) === 'localhost') return $fail('Invalid URL');
    $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
    if (empty($ips)) return $fail('Could not resolve host');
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
            return $fail('Google returned "not found" for that calendar. Either set it to "Make available to public" under Access permissions, or use its "Secret address in iCal format" from Settings, Integrate calendar — that one works without making the calendar public.');
        }
        return $fail('Could not fetch the URL. Check that it\'s accessible.');
    }
    if ($httpCode >= 300 && $httpCode < 400) {
        return $fail($isGoogle
            ? 'That link sends a browser somewhere else to sign in, so it is not a calendar feed. ' . googleFeedHint()
            : 'That URL redirects elsewhere, and redirects are not followed. Use the address it points at directly.');
    }
    $contentError = icsContentError($icsData, $contentType, $url);
    if ($contentError !== null) return $fail($contentError);
    return ['ok' => true, 'url' => $url, 'body' => $icsData];
}

<?php

date_default_timezone_set('Europe/Berlin');

define('DATA_DIR', __DIR__ . '/data/');

// Whose reminders may be pushed: lib/gotify.php reaches the server owner's phone only.
const REMINDER_PUSH_USERS = ['Sork'];

// Ceiling on a fetched ICS feed. A busy shared calendar is a few hundred KB;
// this is a bound on what one import can pull into memory, not a target.
define('ICS_MAX_BYTES', 5 * 1024 * 1024);

if (!is_dir(DATA_DIR)) {
    mkdir(DATA_DIR, 0775, true);
}
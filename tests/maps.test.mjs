#!/usr/bin/env node
// Unit tests for js/maps.js — the rules behind the "Map" button.
// No dependencies: run with `node tests/maps.test.mjs`.
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';

const require = createRequire(import.meta.url);
const here = dirname(fileURLToPath(import.meta.url));
const { mapUrl, cleanLocation, SEARCH_BASE } = require(join(here, '..', 'js', 'maps.js'));

let passed = 0;
const errors = [];
function eq(actual, expected, msg) {
    if (actual === expected) { passed++; return; }
    errors.push(`${msg}: expected ${JSON.stringify(expected)}, got ${JSON.stringify(actual)}`);
    console.log('  FAIL: ' + errors[errors.length - 1]);
}

console.log('=== planner maps.js ===');

console.log('\nTest 1: nothing to show');
eq(mapUrl(''), null, 'Empty string has no map');
eq(mapUrl('   '), null, 'Whitespace has no map');
eq(mapUrl(null), null, 'null has no map');
eq(mapUrl(undefined), null, 'undefined has no map');

console.log('\nTest 2: an address becomes a search');
eq(mapUrl('Drottninggatan 1, Stockholm'),
   SEARCH_BASE + 'Drottninggatan%201%2C%20Stockholm',
   'Address is encoded into the query');
// & and # in an address must not become extra query parameters or a fragment
eq(mapUrl('Bed & Breakfast #3'), SEARCH_BASE + 'Bed%20%26%20Breakfast%20%233',
   'Ampersand and hash are encoded, not passed through');

console.log('\nTest 3: a location that is already a link opens as it stands');
eq(mapUrl('https://maps.app.goo.gl/abc123'), 'https://maps.app.goo.gl/abc123', 'https link passed through');
eq(mapUrl('http://example.com/venue'), 'http://example.com/venue', 'http link passed through');
// Only http/https. Anything else is searched for, so nothing executable can ever
// reach window.open — escaping would not be enough here.
eq(mapUrl('javascript:alert(1)'), SEARCH_BASE + 'javascript%3Aalert(1)', 'javascript: is searched, never opened');
eq(mapUrl('data:text/html,<script>'), SEARCH_BASE + 'data%3Atext%2Fhtml%2C%3Cscript%3E', 'data: is searched, never opened');
eq(mapUrl('https://example.com/a b'), SEARCH_BASE + 'https%3A%2F%2Fexample.com%2Fa%20b',
   'A "link" with a space is not a link');

console.log('\nTest 4: whitespace from an ICS feed is collapsed');
// parseIcs turns a folded LOCATION and its escaped newlines into spaces, but a
// feed can still hand over runs of them.
eq(cleanLocation('  Hall B\n  Level 2 '), 'Hall B Level 2', 'Newlines and runs collapse to one space');
eq(mapUrl('\tKungsgatan 12\n'), SEARCH_BASE + 'Kungsgatan%2012', 'Trimmed before encoding');

const total = passed + errors.length;
console.log('\n' + '='.repeat(50));
console.log(`planner maps tests: ${passed} passed, ${errors.length} failed (${total} total)`);
if (errors.length) { console.log('\nFailures:'); errors.forEach(e => console.log('  - ' + e)); }
console.log('='.repeat(50));
process.exit(errors.length ? 1 : 0);

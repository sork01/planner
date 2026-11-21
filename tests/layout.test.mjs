import assert from 'node:assert/strict';
import layout from '../js/layout.js';

let passed = 0;
let failed = 0;

function check(cond, msg) {
    if (cond) passed++;
    else { failed++; console.error('FAIL:', msg); }
}

// 1. Non-overlapping events get col=0, totalCols=1
const nonOverlap = layout.packOverlappingEvents([
    { id: '1', start_time: '09:00', end_time: '10:00' },
    { id: '2', start_time: '10:00', end_time: '11:00' }
]);
check(nonOverlap.length === 2, 'non-overlap count');
check(nonOverlap[0].col === 0 && nonOverlap[0].totalCols === 1, 'first event full width');
check(nonOverlap[1].col === 0 && nonOverlap[1].totalCols === 1, 'back-to-back event full width');

// 2. Overlapping cluster gets side-by-side columns
const overlap = layout.packOverlappingEvents([
    { id: 'a', start_time: '09:00', end_time: '11:00' },
    { id: 'b', start_time: '09:30', end_time: '10:30' },
    { id: 'c', start_time: '10:00', end_time: '12:00' }
]);
check(overlap[0].totalCols === 3, 'three concurrent events -> 3 cols');
check(new Set(overlap.map(x => x.col)).size === 3, 'each gets a distinct column');

// 3. Reuses freed column within same cluster
const reuse = layout.packOverlappingEvents([
    { id: 'a', start_time: '09:00', end_time: '12:00' },
    { id: 'b', start_time: '09:00', end_time: '10:00' },
    { id: 'c', start_time: '10:00', end_time: '11:00' }
]);
check(reuse[0].totalCols === 2, 'reuses column 1 so totalCols=2');
check(reuse[2].col === reuse[1].col, 'third event reuses second column');

// 4. Meeting URL extraction
check(layout.extractMeetingUrl('https://meet.google.com/abc-defg-hij', '') === 'https://meet.google.com/abc-defg-hij', 'Google Meet');
check(layout.extractMeetingUrl('', 'Link: https://zoom.us/j/999888777.') === 'https://zoom.us/j/999888777', 'Zoom strips trailing dot');
check(layout.extractMeetingUrl('Room 4', 'No link') === null, 'No meeting link -> null');

console.log(`layout.test.mjs: ${passed} passed, ${failed} failed`);
if (failed > 0) process.exit(1);

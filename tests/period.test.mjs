import assert from 'node:assert/strict';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const P = require('../js/period.js');

let passed = 0;
let failed = 0;
function test(name, fn) {
    try { fn(); passed++; }
    catch (e) { failed++; console.log(`  FAIL: ${name}: ${e.message}`); }
}

const S = { cycle_length: 28, period_length: 5 };
const add = (date, n) => P.fromDay(P.toDay(date) + n);
// Periods separated by the given cycle lengths, the first starting on `first`.
function history(first, gaps) {
    const out = [{ start: first, end: null }];
    for (const g of gaps) out.push({ start: add(out[out.length - 1].start, g), end: null });
    return out;
}
const last = (list) => list[list.length - 1].start;
// Cycle day (1 = first day of the latest period) -> fertility kind or 'unknown'.
function kinds(list, today, days) {
    const pr = P.predict(list, S, today);
    return days.map((n) => P.dayInfo(list, pr, add(last(list), n - 1))?.fertility?.kind ?? 'unknown');
}

test('nothing logged gives no prediction', () => {
    assert.equal(P.predict([], S, '2026-11-27'), null);
    assert.equal(P.dayInfo([], null, '2026-11-27'), null);
});

test('one start predicts next period and both ends from the settings', () => {
    const pr = P.predict([{ start: '2026-11-01', end: null }], S, '2026-11-02');
    assert.deepEqual(pr.current, { start: '2026-11-01', end: '2026-11-05', estimated: true });
    assert.deepEqual(pr.next, { start: '2026-11-29', end: '2026-12-03' });
    assert.deepEqual(pr.status, { state: 'period', day: 2 });
});

test('custom settings are used until there is history', () => {
    const pr = P.predict([{ start: '2026-11-01' }], { cycle_length: 31, period_length: 7 }, '2026-11-02');
    assert.deepEqual(pr.next, { start: '2026-12-02', end: '2026-12-08' });
});

test('logged history overrides the settings', () => {
    const list = [
        { start: '2026-09-01', end: '2026-09-04' },
        { start: '2026-10-01', end: '2026-10-04' },
        { start: '2026-10-31', end: null },
    ];
    const pr = P.predict(list, S, '2026-11-10');
    assert.equal(pr.cycleLength, 30);
    assert.equal(pr.periodLength, 4);
    assert.deepEqual(pr.next, { start: '2026-11-30', end: '2026-12-03' });
});

test('a logged last day beats the estimate', () => {
    const pr = P.predict([{ start: '2026-11-01', end: '2026-11-07' }], S, '2026-11-07');
    assert.equal(pr.current.end, '2026-11-07');
    assert.equal(pr.current.estimated, false);
});

test('order of entries does not matter', () => {
    const list = history('2026-08-01', [27, 29, 28]).reverse();
    assert.equal(P.predict(list, S, '2026-11-01').cycleLength, 28);
});

test('a missed log does not stretch the cycle', () => {
    const pr = P.predict(history('2026-05-01', [28, 28, 84, 28]), S, '2026-10-20');
    assert.equal(pr.cycleLength, 28);
    assert.equal(pr.longest, 28);
});

test('only the last six cycles are averaged', () => {
    const pr = P.predict(history('2025-01-01', [40, 40, 40, 26, 26, 26, 26, 26, 26]), S, '2025-11-01');
    assert.equal(pr.cycleLength, 26);
    assert.equal(pr.longest, 40, 'but older ones still widen the range');
});

test('status: waiting, due, late', () => {
    const list = [{ start: '2026-11-01' }];
    assert.deepEqual(P.predict(list, S, '2026-11-19').status, { state: 'waiting', days: 10 });
    assert.deepEqual(P.predict(list, S, '2026-11-29').status, { state: 'due' });
    assert.deepEqual(P.predict(list, S, '2026-12-02').status, { state: 'late', days: 3 });
});

test('DST changes do not shift dates', () => {
    assert.equal(P.predict([{ start: '2026-03-15' }], S, '2026-03-16').next.start, '2026-04-12');
    assert.equal(P.predict([{ start: '2026-10-15' }], S, '2026-10-16').next.start, '2026-11-12');
});

test('ovulation is 14 days before the next period', () => {
    const list = [{ start: '2026-11-01' }];
    const pr = P.predict(list, S, '2026-11-02');
    const current = pr.cycles.find((c) => c.kind === 'current');
    assert.equal(current.ovulation, '2026-11-15');
    assert.equal(current.fertileFrom, '2026-11-10');
    assert.equal(current.fertileTo, '2026-11-17');
    assert.equal(P.dayInfo(list, pr, '2026-11-15').fertility.kind, 'ovulation');
});

test('without enough history no day is ever lower chance', () => {
    for (let n = 0; n <= 5; n++) {
        const list = history('2026-01-01', Array(n).fill(28));
        const today = add(last(list), 2);
        const pr = P.predict(list, S, today);
        assert.equal(pr.lowBlocker.reason, 'history');
        assert.equal(pr.lowBlocker.have, n);
        for (let d = 0; d < 420; d++) {
            const info = P.dayInfo(list, pr, add('2026-01-01', d));
            assert.notEqual(info?.fertility?.kind, 'low', `${n} cycles, day ${d}`);
        }
    }
});

test('six regular cycles: lower chance only outside the calendar-method window', () => {
    const list = history('2026-01-01', [26, 30, 28, 27, 29, 28]);
    const today = add(last(list), 1);
    assert.equal(P.predict(list, S, today).lowBlocker, null);
    // shortest 26 -> fertile from day 8; longest 30 -> fertile through day 19
    assert.deepEqual(kinds(list, today, [1, 7, 8, 15, 19, 20, 28]),
        ['low', 'low', 'fertile', 'ovulation', 'fertile', 'low', 'unknown']);
    assert.deepEqual(kinds(list, today, [26, 27]), ['low', 'unknown'], 'ends with the shortest cycle');
});

test('a short next cycle cannot turn a lower-chance day fertile', () => {
    const list = history('2026-01-01', [21, 28, 28, 28, 28, 28]);
    const today = add(last(list), 22);
    const before = P.predict(list, S, today);
    assert.equal(before.lowBlocker, null);
    // the next period arrives as early as this history allows
    const longer = [...list, { start: add(last(list), 21), end: null }];
    const after = P.predict(longer, S, today);
    for (let d = 0; d < 35; d++) {
        const date = add(last(list), d);
        if (P.dayInfo(list, before, date)?.fertility?.kind !== 'low') continue;
        const now = P.dayInfo(longer, after, date)?.fertility?.kind;
        assert.ok(now !== 'fertile' && now !== 'ovulation', `cycle day ${d + 1} was low, is ${now}`);
    }
});

test('cycles outside 21-35 days never get lower chance', () => {
    for (const gaps of [[56, 56, 57, 56, 55, 56], [36, 36, 36, 36, 36, 36], [20, 22, 22, 22, 22, 22]]) {
        const list = history('2025-01-01', gaps);
        const pr = P.predict(list, S, add(last(list), 1));
        assert.equal(pr.lowBlocker.reason, 'range', String(gaps));
        for (let n = 1; n <= 60; n++) assert.notEqual(kinds(list, add(last(list), 1), [n])[0], 'low');
    }
    for (const g of [21, 35]) {
        const list = history('2025-01-01', Array(6).fill(g));
        assert.equal(P.predict(list, S, add(last(list), 1)).lowBlocker, null, `${g} is inside`);
    }
});

test('lower chance stops at the expected next period and never in a forecast cycle', () => {
    const list = history('2026-01-01', Array(6).fill(28));
    const pr = P.predict(list, S, add(last(list), 1));
    for (let d = 28; d < 400; d++) {
        const info = P.dayInfo(list, pr, add(last(list), d));
        assert.notEqual(info?.fertility?.kind, 'low', `day offset ${d}`);
    }
    for (let d = -200; d < 0; d++) {
        const info = P.dayInfo(list, pr, add(last(list), d));
        assert.notEqual(info?.fertility?.kind, 'low', `past offset ${d}`);
    }
});

test('irregular cycles block lower chance and widen the fertile window', () => {
    const list = history('2026-01-01', [24, 35, 28, 28, 28, 28]);
    const today = add(last(list), 1);
    const pr = P.predict(list, S, today);
    assert.deepEqual(pr.lowBlocker, { reason: 'irregular', spread: 11 });
    assert.deepEqual(kinds(list, today, [5, 6, 24, 25]), ['unknown', 'fertile', 'fertile', 'unknown']);
});

test('a spread of exactly 7 is allowed, 8 is not', () => {
    assert.equal(P.predict(history('2026-01-01', [25, 32, 28, 28, 28, 28]), S, '2026-06-20').lowBlocker, null);
    assert.equal(P.predict(history('2026-01-01', [25, 33, 28, 28, 28, 28]), S, '2026-06-21').lowBlocker.reason, 'irregular');
});

test('a gap in recent history blocks lower chance', () => {
    const list = history('2026-01-01', [28, 28, 28, 84, 28, 28, 28]);
    assert.deepEqual(P.predict(list, S, add(last(list), 1)).lowBlocker, { reason: 'gap', days: 84 });
});

test('an overdue period removes lower chance and future fertility', () => {
    const list = history('2026-01-01', Array(6).fill(28));
    for (const offset of [28, 35]) {
        const today = add(last(list), offset);
        const pr = P.predict(list, S, today);
        assert.equal(pr.lowBlocker.reason, 'late');
        assert.equal(pr.cycles.some((c) => c.kind === 'predicted'), false);
        assert.deepEqual(kinds(list, today, [1, 25, 45]), ['unknown', 'unknown', 'unknown']);
    }
});

test('short cycles: fertile days can fall inside the period', () => {
    const list = history('2026-01-01', Array(6).fill(21));
    const pr = P.predict(list, S, add(last(list), 1));
    const info = P.dayInfo(list, pr, add(last(list), 3));
    assert.equal(info.period.kind, 'estimated');
    assert.equal(info.fertility.kind, 'fertile');
});

test('period days report logged, estimated and predicted', () => {
    const list = [{ start: '2026-10-01', end: '2026-10-05' }, { start: '2026-10-29' }];
    const pr = P.predict(list, S, '2026-10-30');
    assert.deepEqual(P.dayInfo(list, pr, '2026-10-02').period, { kind: 'logged', day: 2, length: 5 });
    assert.equal(P.dayInfo(list, pr, '2026-10-29').period.kind, 'estimated');
    assert.equal(P.dayInfo(list, pr, '2026-11-26').period.kind, 'predicted');
    assert.equal(P.dayInfo(list, pr, '2026-10-24'), null, 'an ordinary past day says nothing');
});

console.log(`planner period tests: ${passed} passed, ${failed} failed (${passed + failed} total)`);
process.exit(failed ? 1 : 0);

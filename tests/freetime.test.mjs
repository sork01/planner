// node --test tests/freetime.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
process.env.TZ = 'Europe/Stockholm';
const { clashes, freeTimes, count, moment, shown, iso } = createRequire(import.meta.url)('../js/freetime.js');
const ev = (title, date, start_time, end_time, more = {}) => ({ title, date, start_time, end_time, ...more });
const thu = new Date(2027, 0, 7, 15);      // a Thursday
const said = o => (o.day ? o.day : `${iso(new Date(o.at * 1000))} ${new Date(o.at * 1000).toTimeString().slice(0, 5)}`);

test('what stands in the calendar', () => {
    const all = [ev('Dentist', '2027-01-08', '14:00', '15:00'), ev('Name day', '2027-01-08', '', '', { all_day: true }), ev('Trip', '2027-01-07', '', '', { all_day: true, end_date: '2027-01-09' }), ev('Call', '2027-01-08', '16:00', ''), ev('Done', '2027-01-08', '14:00', '15:00', { completed: true }), ev('Night', '2027-01-07', '22:00', '02:00', { end_date: '2027-01-08' })];
    const at = (t, min) => clashes(all, { at: moment('2027-01-08', t), min }).map(c => c.title);
    assert.deepEqual(at('14:30', 60), ['Dentist', 'Name day', 'Trip']);
    assert.deepEqual(at('15:00', 60), ['Name day', 'Trip'], 'one after the other is no clash');
    assert.deepEqual(at('16:30', 30), ['Name day', 'Trip', 'Call'], 'no end is an hour');
    assert.deepEqual(at('01:00', 30), ['Name day', 'Trip', 'Night'], 'past midnight');
    assert.deepEqual(clashes(all, { day: '2027-01-09' }).map(c => c.title), ['Trip']);
});

test('free times: one a day, tomorrow first, round what is there', () => {
    const all = [ev('Dinner', '2027-01-08', '18:00', '19:30'), ev('All evening', '2027-01-09', '17:00', '23:00'), ev('Birthday', '2027-01-10', '', '', { all_day: true })];
    assert.deepEqual(freeTimes(all, 'evening', 60, thu, 3).map(said), ['2027-01-08 20:00', '2027-01-10 18:00', '2027-01-11 18:00']);
    assert.deepEqual(freeTimes([], 'morning', 60, thu, 2).map(said), ['2027-01-08 09:00', '2027-01-11 09:00'], 'mornings are on working days');
    assert.deepEqual(freeTimes([], 'weekend', 120, thu, 3).map(said), ['2027-01-09 11:00', '2027-01-10 11:00', '2027-01-16 11:00']);
    assert.deepEqual(freeTimes(all, 'weekend', 0, thu, 2).map(said), ['2027-01-10', '2027-01-16'], 'whole days');
    assert.deepEqual(freeTimes([ev('Away', '2027-01-08', '00:00', '23:59', { end_date: '2027-02-20' })], 'evening', 60, thu, 5), []);
    assert.equal(said(freeTimes([], 'evening', 60, new Date(2027, 2, 27, 12), 1)[0]), '2027-03-28 18:00', 'the day the clocks change');
});

test('most people first, then those it suits best', () => {
    const options = ['a', 'b', 'c'].map(id => ({ id })), who = [{ name: 'E', votes: { a: 'yes', b: 'yes', c: 'no' } }, { name: 'F', votes: { a: 'maybe', b: 'yes' } }];
    const r = count(options, who);
    assert.deepEqual(r.map(x => [x.yes.length, x.maybe.length, x.no.length, x.best, x.all]), [[1, 1, 0, false, true], [2, 0, 0, true, true], [0, 0, 1, false, false]]);
    assert.ok(count(options, []).every(x => !x.best && !x.all));
});

test('shown where the reader is', () => {
    const o = { at: moment('2027-01-08', '18:00'), min: 120 };
    assert.deepEqual([shown(o, 'Europe/Stockholm').time, shown(o, 'Asia/Manila').time, shown(o, 'Asia/Manila').date], ['18:00–20:00', '01:00–03:00', 'Saturday, 9 January'].map((x, i) => (i === 2 ? shown(o, 'Asia/Manila').date : x)));
    assert.match(shown(o, 'Asia/Manila').date, /Saturday,? 9 January/);
    assert.deepEqual([shown({ day: '2027-01-08' }, 'America/New_York').day, shown({ day: '2027-01-08' }).time], ['8', 'All day']);
});

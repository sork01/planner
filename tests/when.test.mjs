import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
const { readWhen } = createRequire(import.meta.url)('../js/when.js');
const now = new Date(2026, 11, 25, 12, 0);           // a Friday
const read = (t) => { const r = readWhen(t, now); return [r.title, r.date, r.start, r.end, r.repeat, r.byday].map((x) => x ?? '-').join(' | '); };

test('reads what people write, in both languages', () => {
  const cases = {
    'Lunch with Alex tomorrow 12pm': 'Lunch with Alex | 2026-12-26 | 12:00 | 13:00 | - | -',
    'Tandläkare på onsdag kl 14.30': 'Tandläkare | 2026-12-30 | 14:30 | 15:30 | - | -',
    'Tandläkare imorgon 8:15': 'Tandläkare | 2026-12-26 | 08:15 | 09:15 | - | -',
    'Gym every monday 18-19': 'Gym | 2026-12-28 | 18:00 | 19:00 | weekly | MO',
    'Städa varje lördag': 'Städa | 2026-12-26 | - | - | weekly | SA',
    'Semester 15 juli': 'Semester | 2027-07-15 | - | - | - | -',
    'Flight Jan 3 2027 at 6:40': 'Flight | 2027-01-03 | 06:40 | 07:40 | - | -',
    'Möte 7/1 kl 9-11': 'Möte | 2027-01-07 | 09:00 | 11:00 | - | -',
    'Car service in 2 weeks': 'Car service | 2027-01-08 | - | - | - | -',
    'Ring mamma om 3 dagar': 'Ring mamma | 2026-12-28 | - | - | - | -',
    'Dinner next friday 7pm': 'Dinner | 2027-01-01 | 19:00 | 20:00 | - | -',
    'Bio på fredag 19.30 2 tim': 'Bio | 2027-01-01 | 19:30 | 21:30 | - | -',
    'Rent every month': 'Rent | 2026-12-25 | - | - | monthly | -',
    'Call at 15': 'Call | 2026-12-25 | 15:00 | 16:00 | - | -',
    'Call at 9': 'Call | 2026-12-26 | 09:00 | 10:00 | - | -',            // nine has passed
    'Boka 2027-02-28': 'Boka | 2027-02-28 | - | - | - | -',
  };
  for (const [text, want] of Object.entries(cases)) assert.equal(read(text), want, text);
});

test('leaves ordinary titles alone', () => {
  for (const t of ['Order 3 pizzas', 'Lunch with Monica', 'Money transfer', 'Buy 2 tickets', 'Read chapter 12', 'Sunflower seeds', 'Fredagsmys', 'Kapitel 31/4', '', 'Marsvin']) {
    const r = readWhen(t, now);
    assert.equal(r.found, false, t); assert.equal(r.title, t.trim());
  }
});

test('a year or a month end is no trouble', () => {
  assert.equal(readWhen('Fest imorgon', new Date(2026, 11, 31, 23, 0)).date, '2027-01-01');
  assert.equal(readWhen('x 29 feb 2028', now).date, '2028-02-29');
  assert.equal(readWhen('x 30 feb', now).found, false);
  assert.equal(readWhen('Late 23:30', now).end, '23:59');
});

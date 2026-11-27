(function (root, factory) {
    if (typeof module === 'object' && module.exports) {
        module.exports = factory();
    } else {
        root.PlannerPeriod = factory();
    }
}(typeof self !== 'undefined' ? self : this, function () {
    'use strict';

    var DEFAULT_CYCLE = 28;
    var DEFAULT_LENGTH = 5;
    // How many recent cycles feed the averages. Cycles drift, so old ones stop counting.
    var AVERAGE_OVER = 6;
    // The shortest and longest cycle are taken over a longer stretch, which can
    // only widen the fertile window.
    var RANGE_OVER = 12;
    // A gap outside this range is almost always a period that was never logged
    // (or a mistake), and must not drag the prediction with it.
    var MIN_CYCLE = 15;
    var MAX_CYCLE = 60;
    var MAX_LENGTH = 14;
    var FORECAST = 13; // a little over a year ahead
    // Calendar (Ogino-Knaus) method, in cycle days where day 1 is the first day
    // of the period: fertile from (shortest cycle - 18) to (longest cycle - 11).
    var FERTILE_BEFORE = 18;
    var FERTILE_AFTER = 11;
    var LUTEAL_DAYS = 14; // ovulation is about this long before the next period
    // A day is only ever marked "lower chance" with this much history, this even.
    var MIN_CYCLES_FOR_LOW = 6;
    var MAX_SPREAD_FOR_LOW = 7;
    // Calendar methods are not meant for cycles outside this range, and a long
    // "cycle" is often two with one period left unlogged.
    var MIN_CYCLE_FOR_LOW = 21;
    var MAX_CYCLE_FOR_LOW = 35;

    // Whole days since the epoch, computed in UTC so a DST change can never turn
    // a 28-day cycle into 27.96 days.
    function toDay(s) {
        var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(s || '');
        if (!m) return NaN;
        return Date.UTC(+m[1], +m[2] - 1, +m[3]) / 86400000;
    }

    function fromDay(n) {
        return new Date(n * 86400000).toISOString().slice(0, 10);
    }

    function median(values) {
        var v = values.slice().sort(function (a, b) { return a - b; });
        var mid = Math.floor(v.length / 2);
        return Math.round(v.length % 2 ? v[mid] : (v[mid - 1] + v[mid]) / 2);
    }

    function sortPeriods(periods) {
        return (Array.isArray(periods) ? periods : [])
            .filter(function (p) { return p && !isNaN(toDay(p.start)); })
            .sort(function (a, b) { return a.start < b.start ? -1 : a.start > b.start ? 1 : 0; });
    }

    function plausible(gap) {
        return gap >= MIN_CYCLE && gap <= MAX_CYCLE;
    }

    // Ovulation and fertile window for a cycle beginning on day number `start`
    // whose next period begins `length` days later.
    function cycleWindow(start, length, shortest, longest) {
        var first = Math.max(1, Math.min(shortest, length) - FERTILE_BEFORE);
        var last = Math.max(longest, length) - FERTILE_AFTER;
        return {
            ovulation: start + length - LUTEAL_DAYS,
            from: start + first - 1,
            to: start + last - 1
        };
    }

    // Why days cannot be marked "lower chance", or null when they can.
    function lowBlocker(gaps, state) {
        var recent = gaps.slice(-RANGE_OVER);
        if (recent.length < MIN_CYCLES_FOR_LOW) {
            return { reason: 'history', have: recent.length, need: MIN_CYCLES_FOR_LOW };
        }
        var odd = recent.filter(function (g) { return !plausible(g); });
        if (odd.length) return { reason: 'gap', days: odd[odd.length - 1] };
        var outside = recent.filter(function (g) { return g < MIN_CYCLE_FOR_LOW || g > MAX_CYCLE_FOR_LOW; });
        if (outside.length) {
            return { reason: 'range', days: outside[outside.length - 1], min: MIN_CYCLE_FOR_LOW, max: MAX_CYCLE_FOR_LOW };
        }
        var spread = Math.max.apply(null, recent) - Math.min.apply(null, recent);
        if (spread > MAX_SPREAD_FOR_LOW) return { reason: 'irregular', spread: spread };
        // An overdue period may mean ovulation came late, which would make days
        // already marked as lower chance wrong.
        if (state === 'due' || state === 'late') return { reason: 'late' };
        return null;
    }

    /**
     * Predict from the logged periods.
     *   periods:  [{ start: 'YYYY-MM-DD', end: 'YYYY-MM-DD' | null }]
     *   settings: { cycle_length, period_length } used until there is history
     *   today:    'YYYY-MM-DD'
     * Returns null when nothing has been logged.
     */
    function predict(periods, settings, today) {
        var list = sortPeriods(periods);
        if (!list.length) return null;
        settings = settings || {};

        var gaps = [];
        var lengths = [];
        for (var i = 0; i < list.length; i++) {
            if (i > 0) gaps.push(toDay(list[i].start) - toDay(list[i - 1].start));
            if (list[i].end) {
                var len = toDay(list[i].end) - toDay(list[i].start) + 1;
                if (len >= 1 && len <= MAX_LENGTH) lengths.push(len);
            }
        }
        var good = gaps.filter(plausible);
        var averaged = good.slice(-AVERAGE_OVER);
        lengths = lengths.slice(-AVERAGE_OVER);

        var cycle = averaged.length ? median(averaged) : (settings.cycle_length || DEFAULT_CYCLE);
        var length = lengths.length ? median(lengths) : (settings.period_length || DEFAULT_LENGTH);
        var ranged = good.slice(-RANGE_OVER);
        var shortest = ranged.length ? Math.min.apply(null, ranged) : cycle;
        var longest = ranged.length ? Math.max.apply(null, ranged) : cycle;

        var last = list[list.length - 1];
        var lastStart = toDay(last.start);
        var current = {
            start: last.start,
            end: last.end || fromDay(lastStart + length - 1),
            estimated: !last.end
        };

        var upcoming = [];
        for (var k = 1; k <= FORECAST; k++) {
            var s = lastStart + k * cycle;
            upcoming.push({ start: fromDay(s), end: fromDay(s + length - 1) });
        }

        var t = toDay(today);
        var nextStart = lastStart + cycle;
        var status;
        if (t >= lastStart && t <= toDay(current.end)) {
            status = { state: 'period', day: t - lastStart + 1 };
        } else if (t < nextStart) {
            status = { state: 'waiting', days: nextStart - t };
        } else if (t === nextStart) {
            status = { state: 'due' };
        } else {
            status = { state: 'late', days: t - nextStart };
        }

        var blocker = lowBlocker(gaps, status.state);

        // One entry per cycle: the logged past, the current one, then forecasts.
        // Once a period is overdue the forecast has no reliable starting point,
        // so no fertility is shown for the cycles that would follow.
        var cycles = [];
        for (var j = 1; j < list.length; j++) {
            if (!plausible(gaps[j - 1])) continue;
            var from = toDay(list[j - 1].start);
            cycles.push(withKind(cycleWindow(from, gaps[j - 1], gaps[j - 1], gaps[j - 1]), from, gaps[j - 1], 'past'));
        }
        var currentCycle = withKind(cycleWindow(lastStart, cycle, shortest, longest), lastStart, cycle, 'current');
        // From the day the next period could arrive at the earliest, a date may
        // already belong to a new cycle with its own early fertile days, so
        // nothing past the shortest cycle can be lower chance.
        currentCycle.lowUntil = fromDay(lastStart + shortest - 1);
        cycles.push(currentCycle);
        if (status.state !== 'late' && status.state !== 'due') {
            for (var f = 1; f < FORECAST; f++) {
                var begin = lastStart + f * cycle;
                cycles.push(withKind(cycleWindow(begin, cycle, shortest, longest), begin, cycle, 'predicted'));
            }
        }

        return {
            cycleLength: cycle,
            periodLength: length,
            shortest: shortest,
            longest: longest,
            cyclesUsed: averaged.length,
            lengthsUsed: lengths.length,
            current: current,
            next: upcoming[0],
            upcoming: upcoming,
            status: status,
            lowBlocker: blocker,
            cycles: cycles
        };
    }

    function withKind(w, start, length, kind) {
        return {
            kind: kind,
            start: fromDay(start),
            last: fromDay(start + length - 1),
            ovulation: fromDay(w.ovulation),
            fertileFrom: fromDay(w.from),
            fertileTo: fromDay(w.to)
        };
    }

    function periodOn(list, prediction, dateStr) {
        var d = toDay(dateStr);
        function hit(start, end, kind) {
            var s = toDay(start);
            var e = toDay(end);
            if (d < s || d > e) return null;
            return { kind: kind, day: d - s + 1, length: e - s + 1 };
        }
        for (var i = 0; i < list.length; i++) {
            var p = list[i];
            var end = p.end || fromDay(toDay(p.start) + prediction.periodLength - 1);
            var found = hit(p.start, end, p.end ? 'logged' : 'estimated');
            if (found) return found;
        }
        for (var k = 0; k < prediction.upcoming.length; k++) {
            var u = prediction.upcoming[k];
            var guess = hit(u.start, u.end, 'predicted');
            if (guess) return guess;
        }
        return null;
    }

    // Dates are compared as strings: YYYY-MM-DD sorts chronologically.
    function fertilityOn(prediction, dateStr) {
        var low = null;
        var cycles = prediction.cycles;
        // Fertile windows can reach into a neighbouring cycle, so every cycle is
        // checked for ovulation and fertility before "lower chance" is allowed.
        for (var i = 0; i < cycles.length; i++) {
            var c = cycles[i];
            if (dateStr === c.ovulation) return { kind: 'ovulation', predicted: c.kind === 'predicted' };
        }
        for (var j = 0; j < cycles.length; j++) {
            var w = cycles[j];
            if (dateStr >= w.fertileFrom && dateStr <= w.fertileTo) {
                return { kind: 'fertile', predicted: w.kind === 'predicted' };
            }
            // Only the current cycle, anchored on a logged first day, can have
            // lower-chance days. A forecast cycle never does.
            if (w.kind === 'current' && !prediction.lowBlocker && dateStr >= w.start && dateStr <= w.lowUntil) {
                low = { kind: 'low', predicted: false };
            }
        }
        return low;
    }

    /**
     * What is known about one date, or null:
     * { period:    { kind: 'logged' | 'estimated' | 'predicted', day, length } | null,
     *   fertility: { kind: 'ovulation' | 'fertile' | 'low', predicted } | null }
     * 'estimated' is a logged period whose last day has not been entered.
     * A null fertility means unknown, never "no chance".
     */
    function dayInfo(periods, prediction, dateStr) {
        if (!prediction || isNaN(toDay(dateStr))) return null;
        var period = periodOn(sortPeriods(periods), prediction, dateStr);
        var fertility = fertilityOn(prediction, dateStr);
        return period || fertility ? { period: period, fertility: fertility } : null;
    }

    return {
        predict: predict,
        dayInfo: dayInfo,
        sortPeriods: sortPeriods,
        toDay: toDay,
        fromDay: fromDay,
        DEFAULT_CYCLE: DEFAULT_CYCLE,
        DEFAULT_LENGTH: DEFAULT_LENGTH
    };
}));

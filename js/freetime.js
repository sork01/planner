// Times: what is already in the calendar then, which times are free, and which suggestion suits most people.
// UMD: used by meet.php, m.php and tests/freetime.test.mjs. Moments are seconds since 1970; dates are read in this browser's time zone.
(function(root, make) { if (typeof module !== 'undefined') module.exports = make(); else Object.assign(root, make()); })(typeof self !== 'undefined' ? self : this, function() {
    'use strict';
    var pad = function(n) { return String(n).padStart(2, '0'); };
    var iso = function(d) { return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()); };
    var moment = function(day, time) { return Math.round(new Date(day + 'T' + time + ':00').getTime() / 1000); };

    /** From and to of an event, in seconds. An event with a start and no end is taken to be an hour. Null for whole days. */
    function span(e) {
        if (e.all_day || !/^\d\d:\d\d/.test(e.start_time || '')) return null;
        var from = moment(e.date, e.start_time.slice(0, 5)), to = /^\d\d:\d\d/.test(e.end_time || '') ? moment(e.end_date || e.date, e.end_time.slice(0, 5)) : from + 3600;
        return [from, to > from ? to : from + 3600];
    }

    /** What stands in the calendar at this suggestion: [{title, time}], whole days too (time is then empty). */
    function clashes(events, option) {
        var from = option.day ? moment(option.day, '00:00') : option.at, to = option.day ? from + 86400 : from + option.min * 60;
        var day = iso(new Date(from * 1000));
        return events.filter(function(e) {
            if (e.completed) return false;
            var s = span(e);
            return s ? s[0] < to && s[1] > from : e.date <= day && (e.end_date || e.date) >= day;
        }).map(function(e) { return { title: e.title, time: span(e) ? e.start_time.slice(0, 5) : '' }; });
    }

    var WHEN = { morning: ['09:00', '10:00', '11:00'], afternoon: ['13:00', '14:00', '15:00', '16:00'], evening: ['18:00', '19:00', '20:00'], weekend: ['11:00', '14:00', '17:00'] };

    /** Up to `count` free times on different days, from tomorrow and three weeks on. Whole days (birthdays, holidays) do not make a day busy. */
    function freeTimes(events, when, minutes, now, count) {
        var out = [];
        for (var i = 1; i <= 21 && out.length < count; i++) {
            var d = new Date(now.getFullYear(), now.getMonth(), now.getDate() + i), weekend = d.getDay() === 0 || d.getDay() === 6;
            if (when === 'weekend' ? !weekend : when !== 'evening' && weekend) continue;
            var day = iso(d);
            if (!minutes) {
                if (!events.some(function(e) { var s = span(e); return !e.completed && s && s[0] < moment(day, '23:59') && s[1] > moment(day, '00:00'); })) out.push({ day: day });
                continue;
            }
            var time = WHEN[when].find(function(t) { return !clashes(events, { at: moment(day, t), min: minutes }).some(function(c) { return c.time; }); });
            if (time) out.push({ at: moment(day, time), min: minutes });
        }
        return out;
    }

    /** For every suggestion: how many can, how many can if they must, and whether nobody beats it. */
    function count(options, answers) {
        var rows = options.map(function(o) {
            var of = function(v) { return answers.filter(function(a) { return a.votes[o.id] === v; }).map(function(a) { return a.name; }); };
            return { id: o.id, yes: of('yes'), maybe: of('maybe'), no: of('no') };
        });
        var score = function(r) { return (r.yes.length + r.maybe.length) * 100 + r.yes.length; };       // most people first, then those it really suits
        var top = Math.max.apply(null, rows.map(score));
        rows.forEach(function(r) { r.best = top > 0 && score(r) === top; r.all = answers.length > 0 && r.yes.length + r.maybe.length === answers.length; });
        return rows;
    }

    /** The parts of a suggestion as they are shown in `zone` (default: where the reader is). */
    function shown(option, zone) {
        var d = option.day ? new Date(option.day + 'T12:00:00Z') : new Date(option.at * 1000), z = option.day ? 'UTC' : zone;
        var f = function(o) { return new Intl.DateTimeFormat('en-GB', Object.assign({ timeZone: z }, o)).format(d); };
        var clock = function(x) { return new Intl.DateTimeFormat('en-GB', { timeZone: z, hour: '2-digit', minute: '2-digit' }).format(x); };
        return { weekday: f({ weekday: 'long' }), day: f({ day: 'numeric' }), month: f({ month: 'short' }), date: f({ weekday: 'long', day: 'numeric', month: 'long' }),
            time: option.day ? 'All day' : clock(d) + '–' + clock(new Date((option.at + option.min * 60) * 1000)) };
    }

    return { iso: iso, moment: moment, clashes: clashes, freeTimes: freeTimes, count: count, shown: shown };
});

/* Reads a date, a time and a repeat out of a title, in English and Swedish: "Lunch with Alex tomorrow 12pm", "Tandläkare på fredag
 * kl 14.30", "Gym every monday 18-19", "Semester 15 juli". Pure: today is passed in. Only whole words count, and a bare number is
 * never a time ("Order 3 pizzas"). UMD, so that Node can test it. */
(function(root, make) { if (typeof module === 'object' && module.exports) module.exports = make(); else root.readWhen = make().readWhen; })(typeof self !== 'undefined' ? self : this, function() {
    'use strict';
    var W = '[^0-9a-zåäöé]';                                                   // what ends a word (\b does not know å ä ö)
    var DAYS = { sunday: 0, 'söndag': 0, monday: 1, 'måndag': 1, tuesday: 2, tisdag: 2, wednesday: 3, onsdag: 3, thursday: 4, torsdag: 4, friday: 5, fredag: 5, saturday: 6, 'lördag': 6, mon: 1, tue: 2, tues: 2, wed: 3, thu: 4, thur: 4, thurs: 4, fri: 5, 'mån': 1, tis: 2, ons: 3, tors: 4, fre: 5 };
    var MONTHS = { jan: 0, january: 0, januari: 0, feb: 1, february: 1, februari: 1, mar: 2, march: 2, mars: 2, apr: 3, april: 3, may: 4, maj: 4, jun: 5, june: 5, juni: 5, jul: 6, july: 6, juli: 6, aug: 7, august: 7, augusti: 7, sep: 8, sept: 8, september: 8, oct: 9, october: 9, okt: 9, oktober: 9, nov: 10, november: 10, dec: 11, december: 11 };
    var alt = function(o) { return Object.keys(o).sort(function(a, b) { return b.length - a.length; }).join('|'); };
    var two = function(n) { return String(n).padStart(2, '0'); };
    var iso = function(d) { return d.getFullYear() + '-' + two(d.getMonth() + 1) + '-' + two(d.getDate()); };

    function readWhen(text, now) {
        var left = ' ' + String(text) + ' ', out = { title: String(text).trim(), date: null, start: null, end: null, repeat: null, byday: null, found: false };
        var today = new Date(now.getFullYear(), now.getMonth(), now.getDate());
        var plus = function(n) { return new Date(today.getFullYear(), today.getMonth(), today.getDate() + n); };
        // takes the first match out of the text; the pattern stands between two word ends
        function take(pattern) {
            var m = new RegExp('(' + W + ')(?:' + pattern + ')(?=' + W + ')', 'i').exec(left);
            if (!m) return null;
            left = left.slice(0, m.index) + m[1] + left.slice(m.index + m[0].length);
            return [m[0]].concat(m.slice(2)).map(function(x) { return x === undefined ? undefined : x.toLowerCase(); });
        }
        function day(year, month, date) {
            var d = new Date(year === null ? today.getFullYear() : year, month, date);
            if (d.getMonth() !== month || d.getDate() !== date) return null;            // 31 April
            if (year === null && d < today) d = new Date(d.getFullYear() + 1, month, date);
            return d;
        }
        var m, date = null;

        // repeats: "every monday", "varje dag"
        if ((m = take('(?:every|varje)\\s+(' + alt(DAYS) + ')'))) {
            out.repeat = 'weekly'; var wanted = DAYS[m[1]];
            out.byday = ['SU', 'MO', 'TU', 'WE', 'TH', 'FR', 'SA'][wanted]; date = plus((wanted - today.getDay() + 7) % 7);
        } else if ((m = take('(?:every|varje)\\s+(day|dag|week|vecka|month|månad|year|år)|(daily|weekly|monthly|yearly|dagligen|årligen)'))) {
            out.repeat = { day: 'daily', dag: 'daily', daily: 'daily', dagligen: 'daily', week: 'weekly', vecka: 'weekly', weekly: 'weekly', month: 'monthly', 'månad': 'monthly', monthly: 'monthly' }[m[1] || m[2]] || 'yearly';
        }

        // the date
        if ((m = take('(?:on\\s+|den\\s+)?(\\d{4})-(\\d{1,2})-(\\d{1,2})'))) date = day(+m[1], +m[2] - 1, +m[3]);
        else if ((m = take('(?:on\\s+|the\\s+|den\\s+)*(\\d{1,2})(?::?e|:?a|st|nd|rd|th)?\\s+(?:of\\s+)?(' + alt(MONTHS) + ')(?:\\s+(\\d{4}))?'))) date = day(m[3] ? +m[3] : null, MONTHS[m[2]], +m[1]);
        else if ((m = take('(?:on\\s+)?(' + alt(MONTHS) + ')\\s+(\\d{1,2})(?:st|nd|rd|th)?(?:,?\\s+(\\d{4}))?'))) date = day(m[3] ? +m[3] : null, MONTHS[m[1]], +m[2]);
        else if ((m = take('(?:on\\s+|den\\s+)?(\\d{1,2})/(\\d{1,2})(?:/(\\d{4}|\\d{2}))?'))) date = day(m[3] ? (m[3].length === 2 ? 2000 + +m[3] : +m[3]) : null, +m[2] - 1, +m[1]);
        else if ((m = take('(?:in|om)\\s+(\\d{1,3}|a|an|en|ett)\\s+(days?|dag|dagar|weeks?|vecka|veckor|months?|månad|månader)'))) {
            var n = /^\d/.test(m[1]) ? +m[1] : 1;
            date = /^m/.test(m[2]) ? new Date(today.getFullYear(), today.getMonth() + n, today.getDate()) : plus(/^d/.test(m[2]) ? n : 7 * n);
        }
        else if ((m = take('the\\s+day\\s+after\\s+tomorrow|day\\s+after\\s+tomorrow|i\\s?övermorgon|övermorgon'))) date = plus(2);
        else if ((m = take('tomorrow|tmrw|tmr|i\\s?morgon'))) date = plus(1);
        else if ((m = take('today|i\\s?dag|tonight|i\\s?kväll'))) date = plus(0);
        else if (!date && (m = take('(?:on\\s+|(?:nu\\s+)?på\\s+)?(next\\s+|nästa\\s+|this\\s+|nu\\s+)?(' + alt(DAYS) + ')'))) {
            var ahead = (DAYS[m[2]] - today.getDay() + 7) % 7 || 7;
            // "next friday" said on a Tuesday is the Friday of next week
            if (/^(next|nästa)/.test(m[1] || '')) { var monday = 8 - (today.getDay() || 7); ahead = monday + (DAYS[m[2]] + 6) % 7; }
            date = plus(ahead);
        }
        else if ((m = take('next\\s+week|nästa\\s+vecka'))) date = plus(7);

        // the time
        var clock = function(h, min, half) {
            h = +h; min = min ? +min : 0;
            if (half === 'pm' && h < 12) h += 12; if (half === 'am' && h === 12) h = 0;
            return h < 24 && min < 60 ? h * 60 + min : null;
        };
        var at = '(?:at\\s+|kl\\.?\\s*|klockan\\s+|from\\s+|från\\s+)', start = null, end = null;
        if ((m = take(at + '?(\\d{1,2})[:.](\\d{2})\\s*(?:-|–|to|till|until)\\s*(\\d{1,2})(?:[:.](\\d{2}))?')) || (m = take(at + '(\\d{1,2})()\\s*(?:-|–|to|till|until)\\s*(\\d{1,2})(?:[:.](\\d{2}))?')) ||
            ((date || out.repeat) && (m = take('(\\d{1,2})()\\s*[-–]\\s*(\\d{1,2})(?:[:.](\\d{2}))?')))) { start = clock(m[1], m[2]); end = clock(m[3], m[4]); }
        else if ((m = take(at + '?(\\d{1,2})(?:[:.](\\d{2}))?\\s*(am|pm)(?:\\s*(?:-|–|to|until)\\s*(\\d{1,2})(?:[:.](\\d{2}))?\\s*(am|pm))?'))) { start = clock(m[1], m[2], m[3]); if (m[4]) end = clock(m[4], m[5], m[6]); }
        else if ((m = take(at + '?(\\d{1,2})[:.](\\d{2})'))) start = clock(m[1], m[2]);
        else if ((m = take(at + '(\\d{1,2})'))) start = clock(m[1]);
        if (start !== null) {
            var long = 60;
            if (end === null && (m = take('(?:for\\s+|i\\s+)?(\\d{1,2}(?:[.,]5)?)\\s*(h|hours?|tim|timme|timmar)|(?:for\\s+|i\\s+)?(\\d{1,3})\\s*(min|minutes|minuter)'))) long = m[1] ? parseFloat(m[1].replace(',', '.')) * 60 : +m[3];
            if (end === null || end <= start) end = Math.min(start + long, 23 * 60 + 59);
            out.start = two(Math.floor(start / 60)) + ':' + two(start % 60); out.end = two(Math.floor(end / 60)) + ':' + two(end % 60);
            if (!date) date = start <= now.getHours() * 60 + now.getMinutes() && !out.repeat ? plus(1) : plus(0);
        }
        if (!date && out.repeat) date = plus(0);
        if (!date) return out;
        out.date = iso(date); out.found = true;
        out.title = left.replace(/\s+/g, ' ').replace(/\s+([,.!?])/g, '$1').replace(/^[\s,;–-]+|[\s,;–-]+$/g, '').replace(/\s+(?:on|at|kl|på|den)$/i, '') || String(text).trim();
        return out;
    }
    return { readWhen: readWhen };
});

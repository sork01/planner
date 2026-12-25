(function() {
    const DAY_NAMES = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
    const DAY_NAMES_SHORT = ['M','T','W','T','F','S','S'];
    const MONTH_NAMES = ['January','February','March','April','May','June','July','August','September','October','November','December'];
    const TYPE_COLORS = { task: 'violet', meeting: 'blue', deadline: 'red' };
    const TYPE_ICONS = { task: '☑', meeting: '👥', deadline: '⏰' };
    const COLOR_MAP = {
        violet: { bg: 'rgba(139,92,246,0.25)', border: '#8b5cf6', text: '#c4b5fd' },
        blue: { bg: 'rgba(59,130,246,0.25)', border: '#3b82f6', text: '#93c5fd' },
        emerald: { bg: 'rgba(16,185,129,0.25)', border: '#10b981', text: '#6ee7b7' },
        amber: { bg: 'rgba(245,158,11,0.25)', border: '#f59e0b', text: '#fcd34d' },
        red: { bg: 'rgba(239,68,68,0.25)', border: '#ef4444', text: '#fca5a5' },
        pink: { bg: 'rgba(236,72,153,0.25)', border: '#ec4899', text: '#f9a8d4' },
        cyan: { bg: 'rgba(6,182,212,0.25)', border: '#06b6d4', text: '#67e8f9' },
        orange: { bg: 'rgba(249,115,22,0.25)', border: '#f97316', text: '#fdba74' }
    };
    const START_HOUR = 0;
    const END_HOUR = 24;
    const SLOT_HEIGHT = 48;
    const MOBILE_SLOT_HEIGHT = 40;
    // Week view all-day rows: py-1 (8px) + 1px border + one 22px chip (text-xs line 16 + py-0.5 4 + mb-0.5 2) per item
    const ALLDAY_CHIP_HEIGHT = 22;
    function allDayRowHeight(items, minHeight) {
        return Math.max(minHeight, 9 + items * ALLDAY_CHIP_HEIGHT);
    }
    const RECURRENCE_LABELS = { none: 'Does not repeat', daily: 'Daily', weekly: 'Weekly', monthly: 'Monthly', yearly: 'Yearly' };
    const DAY_ABBR = { SU: 'Sun', MO: 'Mon', TU: 'Tue', WE: 'Wed', TH: 'Thu', FR: 'Fri', SA: 'Sat' };
    var userSettings = {};
    var hiddenCalendars = {};
    var miniMonthDate = new Date();
    var initialScrollDone = false;

    function isMobile() { return window.innerWidth <= 768; }

    function recurrenceLabel(evt) {
        if (!evt.recurrence || evt.recurrence === 'none') return '';
        var label = RECURRENCE_LABELS[evt.recurrence] || evt.recurrence;
        var interval = evt.recurrence_interval || 1;
        if (interval > 1) {
            label = 'Every ' + interval + ' ' + ({daily:'days',weekly:'weeks',monthly:'months',yearly:'years'}[evt.recurrence] || 'periods');
        }
        if (evt.recurrence_byday) {
            var days = evt.recurrence_byday.split(',').map(function(d) { return DAY_ABBR[d] || d; }).join(', ');
            label += ' on ' + days;
        }
        return ' ↻' + label;
    }

    let events = [];
    let linkedCalendars = [];
    var periodState = emptyPeriodState();
    var periodPrediction = null;
    var periodEditing = null; // first day of the entry being edited
    let currentView = 'week';
    let currentDate = new Date();
    let selectedColor = 'violet';
    let activeFilter = 'all';
    let searchQuery = '';
    let dragState = null;
    let notificationTimers = [];
    let sidebarWidth = 288;

    function getMonday(d) {
        d = new Date(d);
        const day = d.getDay();
        const diff = d.getDate() - day + (day === 0 ? -6 : 1);
        d.setDate(diff);
        d.setHours(0,0,0,0);
        return d;
    }

    function getISOWeek(d) {
        const date = new Date(d.getTime());
        date.setHours(0,0,0,0);
        date.setDate(date.getDate() + 3 - (date.getDay() + 6) % 7);
        const week1 = new Date(date.getFullYear(), 0, 4);
        return 1 + Math.round(((date.getTime() - week1.getTime()) / 86400000 - 3 + (week1.getDay() + 6) % 7) / 7);
    }

    function formatDate(d) {
        return d.getFullYear() + '-' + String(d.getMonth()+1).padStart(2,'0') + '-' + String(d.getDate()).padStart(2,'0');
    }

function initTimeSelects() {
        var hourSelects = [document.getElementById('eventStartHour'), document.getElementById('eventEndHour')];
        var minSelects = [document.getElementById('eventStartMin'), document.getElementById('eventEndMin')];
        hourSelects.forEach(function(sel) {
            sel.innerHTML = '<option value="">--</option>';
            for (var h = 0; h < 24; h++) {
                var opt = document.createElement('option');
                opt.value = String(h).padStart(2, '0');
                opt.textContent = String(h).padStart(2, '0');
                sel.appendChild(opt);
            }
        });
        minSelects.forEach(function(sel) {
            sel.innerHTML = '<option value="">--</option>';
            [0, 5, 10, 15, 20, 25, 30, 35, 40, 45, 50, 55].forEach(function(m) {
                var opt = document.createElement('option');
                opt.value = String(m).padStart(2, '0');
                opt.textContent = String(m).padStart(2, '0');
                sel.appendChild(opt);
            });
        });
        document.getElementById('eventStartHour').addEventListener('change', syncTimeToHidden);
        document.getElementById('eventStartMin').addEventListener('change', syncTimeToHidden);
        document.getElementById('eventEndHour').addEventListener('change', syncTimeToHidden);
        document.getElementById('eventEndMin').addEventListener('change', syncTimeToHidden);
    }

    function syncTimeToHidden() {
        var sh = document.getElementById('eventStartHour').value;
        var sm = document.getElementById('eventStartMin').value;
        var eh = document.getElementById('eventEndHour').value;
        var em = document.getElementById('eventEndMin').value;
        document.getElementById('eventStart').value = (sh && sm) ? sh + ':' + sm : '';
        document.getElementById('eventEnd').value = (eh && em) ? eh + ':' + em : '';
    }

    function syncHiddenToSelects() {
        var startVal = document.getElementById('eventStart').value;
        var endVal = document.getElementById('eventEnd').value;
        if (startVal) {
            var sp = startVal.split(':');
            document.getElementById('eventStartHour').value = sp[0];
            document.getElementById('eventStartMin').value = sp[1];
        } else {
            document.getElementById('eventStartHour').value = '';
            document.getElementById('eventStartMin').value = '';
        }
        if (endVal) {
            var ep = endVal.split(':');
            document.getElementById('eventEndHour').value = ep[0];
            document.getElementById('eventEndMin').value = ep[1];
        } else {
            document.getElementById('eventEndHour').value = '';
            document.getElementById('eventEndMin').value = '';
        }
    }

    function formatTime(timeStr) {
        if (!timeStr) return '';
        var parts = timeStr.split(':').map(Number);
        return parts[0].toString().padStart(2, '0') + ':' + parts[1].toString().padStart(2, '0');
    }

    function sameDay(a,b) {
        return a.getFullYear()===b.getFullYear() && a.getMonth()===b.getMonth() && a.getDate()===b.getDate();
    }

    function isToday(d) { return sameDay(d, new Date()); }

    // Text-node serialisation escapes only & < >, so the usual textContent/innerHTML
    // idiom is wrong the moment its result lands inside a quoted attribute (this file
    // puts a title= on every timed event). Escape the quotes too — see the escaper
    // note in www/AGENTS.md.
    var ESC_MAP = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };
    function escHtml(str) {
        return String(str === null || str === undefined ? '' : str)
            .replace(/[&<>"']/g, function(c) { return ESC_MAP[c]; });
    }

    // js/maps.js — a separate file because it is the one piece of this that can be
    // unit tested under Node (tests/maps.test.mjs).
    function mapUrlFor(location) {
        return (window.PlannerMaps && window.PlannerMaps.mapUrl(location)) || null;
    }

    function openMap(location) {
        var url = mapUrlFor(location);
        if (!url) { showToast('Add an address in the Where field first.'); return; }
        window.open(url, '_blank', 'noopener');
    }

    // The Map button beside the Where field, which reads what is typed right now
    // rather than what was saved.
    function openMapForField() {
        openMap(document.getElementById('eventLocation').value);
    }

    function showToast(message, undoCallback) {
        var container = document.getElementById('toastContainer');
        var toast = document.createElement('div');
        toast.className = 'toast-enter bg-zinc-800 border border-zinc-700 rounded-xl px-4 py-3 text-sm text-zinc-200 flex items-center gap-3 shadow-lg';
        toast.innerHTML = '<span>' + escHtml(message) + '</span>';
        if (undoCallback) {
            var btn = document.createElement('button');
            btn.className = 'text-violet-400 hover:text-violet-300 font-medium';
            btn.textContent = 'Undo';
            btn.onclick = function() {
                undoCallback();
                toast.classList.add('toast-exit');
                setTimeout(function() { toast.remove(); }, 300);
            };
            toast.appendChild(btn);
        }
        container.appendChild(toast);
        setTimeout(function() {
            toast.classList.add('toast-exit');
            setTimeout(function() { toast.remove(); }, 300);
        }, 5000);
    }

    function parseNaturalDate(text) {
        var now = new Date();
        var result = { date: null, start_time: null, end_time: null, title: text };
        var lower = text.toLowerCase();

        var dayMap = {
            'today': 0, 'tonight': 0,
            'tomorrow': 1, 'tmrw': 1, 'tmr': 1,
            'monday': nextDayOffset(1), 'mon': nextDayOffset(1),
            'tuesday': nextDayOffset(2), 'tue': nextDayOffset(2), 'tues': nextDayOffset(2),
            'wednesday': nextDayOffset(3), 'wed': nextDayOffset(3),
            'thursday': nextDayOffset(4), 'thu': nextDayOffset(4), 'thur': nextDayOffset(4), 'thurs': nextDayOffset(4),
            'friday': nextDayOffset(5), 'fri': nextDayOffset(5),
            'saturday': nextDayOffset(6), 'sat': nextDayOffset(6),
            'sunday': nextDayOffset(0), 'sun': nextDayOffset(0)
        };

        function nextDayOffset(targetDay) {
            var current = now.getDay();
            var diff = targetDay - current;
            if (diff <= 0) diff += 7;
            return diff;
        }

        var timeRegex = /(\d{1,2})(?::(\d{2}))?\s*(am|pm)?/i;
        var timeMatch = text.match(timeRegex);
        if (timeMatch) {
            var h = parseInt(timeMatch[1]);
            var m = timeMatch[2] ? parseInt(timeMatch[2]) : 0;
            var ampm = (timeMatch[3] || '').toLowerCase();
            if (ampm === 'pm' && h !== 12) h += 12;
            else if (ampm === 'am' && h === 12) h = 0;
            else if (!ampm && h >= 1 && h <= 6) h += 12;
            result.start_time = String(h).padStart(2,'0') + ':' + String(m).padStart(2,'0');
            var endH = Math.min(h + 1, 23);
            result.end_time = String(endH).padStart(2,'0') + ':' + String(m).padStart(2,'0');
            text = text.replace(timeMatch[0], '').trim();
        }

        var dateStr = null;
        for (var word in dayMap) {
            if (lower.includes(word)) {
                var d = new Date(now.getTime() + dayMap[word] * 86400000);
                dateStr = formatDate(d);
                text = text.replace(new RegExp(word, 'gi'), '').trim();
                break;
            }
        }

        var dateRegex = /(\d{1,2})[\/\-](\d{1,2})(?:[\/\-](\d{2,4}))?/;
        var dateMatch = text.match(dateRegex);
        if (dateMatch && !dateStr) {
            var mm = parseInt(dateMatch[1]);
            var dd = parseInt(dateMatch[2]);
            var yyyy = dateMatch[3] ? (dateMatch[3].length === 2 ? '20' + dateMatch[3] : dateMatch[3]) : now.getFullYear();
            dateStr = yyyy + '-' + String(mm).padStart(2,'0') + '-' + String(dd).padStart(2,'0');
            text = text.replace(dateMatch[0], '').trim();
        }

        if (dateStr) result.date = dateStr;
        else result.date = formatDate(now);

        var nextWeekMatch = text.match(/next\s+week/i);
        if (nextWeekMatch && !dateStr) {
            var d2 = new Date(now.getTime() + 7 * 86400000);
            result.date = formatDate(d2);
            text = text.replace(nextWeekMatch[0], '').trim();
        }

        if (result.start_time && !result.end_time) {
            var endH2 = Math.min(parseInt(result.start_time.split(':')[0]) + 1, 23);
            result.end_time = String(endH2).padStart(2,'0') + ':00';
        }

        result.title = text.replace(/\s+/g, ' ').trim() || 'New Event';
        return result;
    }

    async function apiCall(action, data) {
        if (window.isDemo) {
            if (action === 'add') {
                data.event.id = uniqId();
                data.event.created_at = new Date().toISOString();
                if (!data.event.hasOwnProperty('completed')) data.event.completed = false;
                if (!data.event.hasOwnProperty('all_day')) data.event.all_day = false;
                if (!data.event.hasOwnProperty('recurrence')) data.event.recurrence = 'none';
                if (!data.event.hasOwnProperty('recurrence_interval')) data.event.recurrence_interval = 1;
                if (!data.event.hasOwnProperty('recurrence_byday')) data.event.recurrence_byday = null;
                events.push(data.event);
                renderAll();
                return { status: 'success', event: data.event };
            }
            if (action === 'update') {
                var idx = events.findIndex(function(e) { return e.id === data.id; });
                if (idx !== -1) { events[idx] = data.event; renderAll(); }
                return { status: 'success' };
            }
            if (action === 'delete') {
                events = events.filter(function(e) { return e.id !== data.id; });
                renderAll();
                return { status: 'success' };
            }
            if (action === 'toggle_complete') {
                var idx2 = events.findIndex(function(e) { return e.id === data.id; });
                if (idx2 !== -1) {
                    events[idx2].completed = !events[idx2].completed;
                    renderAll();
                    return { status: 'success', completed: events[idx2].completed };
                }
                return { status: 'success' };
            }
        }
        var resp = await fetch('api.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': window.csrfToken },
            body: JSON.stringify({ action: action, data: data ? data.data || undefined : undefined, ...data })
        });
        return resp.json();
    }

    function makeApiCall(action, payload) {
        if (window.isDemo) {
            if (action === 'add') {
                payload.event.id = uniqId();
                payload.event.created_at = new Date().toISOString();
                if (!payload.event.hasOwnProperty('completed')) payload.event.completed = false;
                if (!payload.event.hasOwnProperty('all_day')) payload.event.all_day = false;
                if (!payload.event.hasOwnProperty('recurrence')) payload.event.recurrence = 'none';
                events.push(payload.event);
                renderAll();
                return Promise.resolve({ status: 'success', event: payload.event });
            }
            if (action === 'update') {
                var idx = events.findIndex(function(e) { return e.id === payload.id; });
                if (idx !== -1) { events[idx] = payload.event; renderAll(); }
                return Promise.resolve({ status: 'success' });
            }
            if (action === 'delete') {
                events = events.filter(function(e) { return e.id !== payload.id; });
                renderAll();
                return Promise.resolve({ status: 'success' });
            }
            if (action === 'toggle_complete') {
                var idx2 = events.findIndex(function(e) { return e.id === payload.id; });
                if (idx2 !== -1) {
                    events[idx2].completed = !events[idx2].completed;
                    renderAll();
                    return Promise.resolve({ status: 'success', completed: events[idx2].completed });
                }
                return Promise.resolve({ status: 'success' });
            }
        }
        return fetch('api.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': window.csrfToken },
            body: JSON.stringify({ action: action, ...payload })
        }).then(function(r) { return r.json(); });
    }

    function uniqId() {
        return 'evt_' + Date.now().toString(36) + Math.random().toString(36).substr(2, 5);
    }

    async function loadEvents() {
        if (window.isDemo) {
            var now = new Date();
            var today = formatDate(now);
            var tomorrow = formatDate(new Date(now.getTime() + 86400000));
            var dayAfter = formatDate(new Date(now.getTime() + 2*86400000));
            var yesterday = formatDate(new Date(now.getTime() - 86400000));
            var nextWeek = formatDate(new Date(now.getTime() + 7*86400000));
            events = [
                { id: 'd1', title: 'Team standup', date: today, type: 'meeting', start_time: '09:00', end_time: '09:30', description: 'Daily sync', color: 'blue', created_at: '', completed: false, all_day: false, recurrence: 'none' },
                { id: 'd2', title: 'Review PRs', date: today, type: 'task', start_time: '10:00', end_time: '11:30', description: 'Review open pull requests', color: 'violet', created_at: '', completed: false, all_day: false, recurrence: 'none' },
                { id: 'd3', title: 'Project deadline', date: tomorrow, type: 'deadline', start_time: '17:00', end_time: '', description: 'Submit final deliverables', color: 'red', created_at: '', completed: false, all_day: false, recurrence: 'none' },
                { id: 'd4', title: 'Lunch with Alex', date: tomorrow, type: 'meeting', start_time: '12:00', end_time: '13:00', location: 'Kungsgatan 12, Stockholm', description: '', color: 'emerald', created_at: '', completed: false, all_day: false, recurrence: 'none' },
                { id: 'd5', title: 'Write docs', date: dayAfter, type: 'task', start_time: '14:00', end_time: '16:00', description: 'API documentation', color: 'amber', created_at: '', completed: false, all_day: false, recurrence: 'none' },
                { id: 'd6', title: 'Gym', date: yesterday, type: 'task', start_time: '07:00', end_time: '08:00', description: 'Morning workout', color: 'cyan', created_at: '', completed: true, all_day: false, recurrence: 'none' },
                { id: 'd7', title: 'Weekly review', date: nextWeek, type: 'meeting', start_time: '10:00', end_time: '11:00', description: 'Team retrospective', color: 'blue', created_at: '', completed: false, all_day: false, recurrence: 'weekly', recurrence_interval: 1, recurrence_byday: null },
                { id: 'd8', title: 'Birthday party', date: dayAfter, type: 'meeting', start_time: '', end_time: '', description: "Sam's birthday", color: 'pink', created_at: '', completed: false, all_day: true, recurrence: 'none' },
                { id: 'd9', title: 'Conference', date: today, type: 'meeting', start_time: '09:00', end_time: '17:00', location: 'Stockholm Waterfront Congress Centre', description: 'Tech summit downtown', color: 'blue', created_at: '', completed: false, all_day: false, recurrence: 'none', end_date: dayAfter }
            ];
            return;
        }
        var resp = await fetch('api.php', { headers: { 'X-CSRF-Token': window.csrfToken } });
        var data = await resp.json();
        events = data.events || [];
        linkedCalendars = data.calendars || [];
        userSettings = data.settings || {};
        periodState = data.period || emptyPeriodState();
        linkedCalendars.forEach(function(c) {
            if (c.visible === false) hiddenCalendars[c.id] = true;
            else delete hiddenCalendars[c.id];
        });
        if (userSettings.local_calendar_visible === false) hiddenCalendars['local'] = true;
        else delete hiddenCalendars['local'];
    }

    function getEventColorKey(evt) {
        if (evt.calendar_id) {
            var cal = linkedCalendars.find(function(c) { return c.id === evt.calendar_id; });
            if (cal && cal.color) return cal.color;
        }
        return evt.color || TYPE_COLORS[evt.type] || 'violet';
    }

    function getFilteredEvents() {
        var filtered = events.filter(function(e) {
            var calKey = e.calendar_id || 'local';
            return !hiddenCalendars[calKey];
        });
        if (activeFilter !== 'all') {
            filtered = filtered.filter(function(e) { return e.type === activeFilter; });
        }
        if (searchQuery) {
            var q = searchQuery.toLowerCase();
            filtered = filtered.filter(function(e) {
                return e.title.toLowerCase().includes(q) || (e.description || '').toLowerCase().includes(q) || (e.location || '').toLowerCase().includes(q);
            });
        }
        return filtered;
    }

    function setView(view) {
        currentView = view;
        ['Day', 'Week', 'Month', 'Agenda'].forEach(function(v) {
            var btn = document.getElementById('btn' + v);
            if (btn) btn.className = 'px-3 py-1.5 text-sm font-medium transition ' + (view === v.toLowerCase() ? 'bg-zinc-700 text-white' : 'text-zinc-400 hover:text-white');
        });
        document.getElementById('dayView').classList.toggle('hidden', view !== 'day');
        document.getElementById('weekView').classList.toggle('hidden', view !== 'week');
        document.getElementById('monthView').classList.toggle('hidden', view !== 'month');
        document.getElementById('agendaView').classList.toggle('hidden', view !== 'agenda');
        var mw = document.getElementById('mobileWeek');
        var mm = document.getElementById('mobileMonth');
        if (mw && mm) {
            mw.className = 'flex flex-col items-center text-xs ' + (view === 'week' ? 'text-violet-400' : 'text-zinc-400');
            mm.className = 'flex flex-col items-center text-xs ' + (view === 'month' ? 'text-violet-400' : 'text-zinc-400');
        }
        var mobileWeekLabel = document.getElementById('mobileWeekLabel');
        if (mobileWeekLabel) mobileWeekLabel.textContent = isMobile() ? 'Day' : 'Week';
        renderAll();
    }

    function navPrev() {
        if ((isMobile() && currentView === 'week') || currentView === 'day') {
            currentDate = new Date(currentDate.getTime() - 86400000);
        } else if (currentView === 'week' || currentView === 'agenda') {
            currentDate = new Date(currentDate.getTime() - 7*86400000);
        } else {
            currentDate.setMonth(currentDate.getMonth() - 1);
        }
        miniMonthDate = new Date(currentDate.getFullYear(), currentDate.getMonth(), 1);
        renderAll();
    }

    function navNext() {
        if ((isMobile() && currentView === 'week') || currentView === 'day') {
            currentDate = new Date(currentDate.getTime() + 86400000);
        } else if (currentView === 'week' || currentView === 'agenda') {
            currentDate = new Date(currentDate.getTime() + 7*86400000);
        } else {
            currentDate.setMonth(currentDate.getMonth() + 1);
        }
        miniMonthDate = new Date(currentDate.getFullYear(), currentDate.getMonth(), 1);
        renderAll();
    }

    function goToday() {
        currentDate = new Date();
        miniMonthDate = new Date(currentDate.getFullYear(), currentDate.getMonth(), 1);
        renderAll();
    }

    function renderNavTitle() {
        var el = document.getElementById('navTitle');
        if (currentView === 'day' || (currentView === 'week' && isMobile())) {
            var d = currentDate;
            el.textContent = DAY_NAMES[d.getDay() === 0 ? 6 : d.getDay() - 1] + ', ' + MONTH_NAMES[d.getMonth()] + ' ' + d.getDate() + ', ' + d.getFullYear();
        } else if (currentView === 'week') {
            var mon = getMonday(currentDate);
            var sun = new Date(mon.getTime() + 6*86400000);
            var wk = getISOWeek(mon);
            if (mon.getMonth() === sun.getMonth()) {
                el.textContent = MONTH_NAMES[mon.getMonth()] + ' ' + mon.getDate() + ' \u2013 ' + sun.getDate() + ', ' + mon.getFullYear() + ' (W' + wk + ')';
            } else {
                el.textContent = mon.toLocaleDateString('en-US',{month:'short',day:'numeric'}) + ' \u2013 ' + sun.toLocaleDateString('en-US',{month:'short',day:'numeric'}) + ', ' + mon.getFullYear() + ' (W' + wk + ')';
            }
        } else if (currentView === 'agenda') {
            el.textContent = 'Agenda \u2014 ' + MONTH_NAMES[currentDate.getMonth()] + ' ' + currentDate.getFullYear();
        } else {
            el.textContent = MONTH_NAMES[currentDate.getMonth()] + ' ' + currentDate.getFullYear() + ' (W' + getISOWeek(currentDate) + ')';
        }
        var weekLabel = document.getElementById('weekNumLabel');
        if (weekLabel && currentView === 'week') {
            weekLabel.textContent = 'W' + getISOWeek(getMonday(currentDate));
        } else if (weekLabel) {
            weekLabel.textContent = '';
        }
    }

    function getEventsForDate(dateStr) {
        return getFilteredEvents().filter(function(e) {
            if (e.end_date && e.end_date !== e.date) {
                return dateStr >= e.date && dateStr <= e.end_date;
            }
            return e.date === dateStr;
        }).sort(function(a,b) {
            if (a.all_day && !b.all_day) return -1;
            if (!a.all_day && b.all_day) return 1;
            return (a.start_time || '').localeCompare(b.start_time || '');
        });
    }

    function isMultiDayEvent(evt) {
        return evt.end_date && evt.end_date !== evt.date;
    }

    function getEventContinuation(evt, dateStr) {
        if (!isMultiDayEvent(evt)) return null;
        if (evt.date === dateStr) return 'start';
        if (evt.end_date === dateStr) return 'end';
        if (dateStr > evt.date && dateStr < evt.end_date) return 'middle';
        return null;
    }

    function renderWeekHeaders() {
        var headerRow = document.querySelector('.week-header-row');
        if (headerRow) headerRow.style.display = isMobile() ? 'none' : '';
        if (isMobile()) return;
        var mon = getMonday(currentDate);
        for (var i = 0; i < 7; i++) {
            var d = new Date(mon.getTime() + i*86400000);
            var el = document.getElementById('dayHead' + i);
            var today = isToday(d);
            el.className = 'py-2 px-1 text-center text-sm week-day-header' + (today ? ' is-today font-semibold' : ' text-zinc-400');
            el.innerHTML = '<span class="block text-xs">' + DAY_NAMES[i] + '</span>' +
                '<span class="block text-lg' + (today ? ' bg-violet-600 text-white rounded-full w-8 h-8 leading-8 mx-auto' : '') + '">' + d.getDate() + '</span>' +
                periodMarks(formatDate(d));
        }
    }

    function formatSecondaryHour(h, tz) {
        if (!tz) return '';
        try {
            var d = new Date(currentDate.getFullYear(), currentDate.getMonth(), currentDate.getDate(), h, 0, 0);
            return new Intl.DateTimeFormat('en-GB', { hour: '2-digit', minute: '2-digit', hour12: false, timeZone: tz }).format(d).slice(0, 2);
        } catch (e) {
            return '';
        }
    }

    function renderTimedEventCard(item, slotH, dateStr) {
        var evt = item.event;
        var color = COLOR_MAP[getEventColorKey(evt)] || COLOR_MAP.violet;
        var topOffset = Math.max(0, (item.startMin - START_HOUR * 60) / 60 * slotH);
        var height = Math.max(slotH / 2, (item.endMin - item.startMin) / 60 * slotH);
        var timeLabel = (evt.start_time ? formatTime(evt.start_time) : '') + (evt.end_time ? ' \u2013 ' + formatTime(evt.end_time) : '');
        var completedClass = evt.completed ? ' completed-event' : '';
        var recurrenceBadge = evt.recurrence && evt.recurrence !== 'none' ? recurrenceLabel(evt) : '';
        var widthPct = 100 / item.totalCols;
        var leftPct = item.col * widthPct;
        var posStyle = 'top:' + topOffset + 'px;height:' + height + 'px;left:calc(' + leftPct + '% + 2px);width:calc(' + widthPct + '% - 4px);';

        return '<div class="cal-event absolute rounded-lg px-2 py-1 text-xs overflow-hidden z-20 cursor-pointer select-none' + completedClass + '" ' +
            'style="' + posStyle + 'background:' + color.bg + ';border-left:3px solid ' + color.border + ';" ' +
            'draggable="' + !evt.readonly + '" data-event-id="' + evt.id + '" data-date="' + dateStr + '" ' +
            'onclick="event.stopPropagation();window._previewEvent(\'' + evt.id + '\', event)" title="' + escHtml(evt.title + (evt.location ? ' \u2014 ' + evt.location : '')) + '">' +
            '<div class="font-medium truncate evt-title" style="color:' + color.text + '">' + TYPE_ICONS[evt.type] + ' ' + escHtml(evt.title) + recurrenceBadge + (evt.completed ? ' ✓' : '') + '</div>' +
            (timeLabel && height >= 36 ? '<div class="text-zinc-400 truncate">' + timeLabel + '</div>' : '') +
            (evt.readonly ? '' : '<div class="resize-handle" data-resize-id="' + evt.id + '"></div>') +
            '</div>';
    }

    function renderWeekView() {
        if (isMobile()) {
            renderMobileDayView();
            return;
        }
        renderWeekHeaders();
        var grid = document.getElementById('weekGrid');
        var mon = getMonday(currentDate);
        var now = new Date();
        var weekDates = [];
        for (var i = 0; i < 7; i++) {
            weekDates.push(formatDate(new Date(mon.getTime() + i * 86400000)));
        }

        var multiDayEvents = getFilteredEvents().filter(function(e) {
            if (!isMultiDayEvent(e)) return false;
            var eEnd = e.end_date;
            return eEnd >= weekDates[0] && e.date <= weekDates[6];
        }).sort(function(a,b) {
            if (a.date !== b.date) return a.date.localeCompare(b.date);
            return (a.start_time||'').localeCompare(b.start_time||'');
        });

        var singleDayByDate = {};
        weekDates.forEach(function(ds) { singleDayByDate[ds] = []; });
        getFilteredEvents().forEach(function(e) {
            if (isMultiDayEvent(e)) return;
            if (singleDayByDate[e.date]) singleDayByDate[e.date].push(e);
        });
        weekDates.forEach(function(ds) {
            singleDayByDate[ds].sort(function(a,b) {
                if (a.all_day && !b.all_day) return -1;
                if (!a.all_day && b.all_day) return 1;
                return (a.start_time||'').localeCompare(b.start_time||'');
            });
        });

        // Every column's multi-day and all-day rows get the week's tallest height, so the hour
        // grids below line up with the time labels (a day with 3 all-day items used to push its
        // whole grid down by two rows).
        var maxMulti = 0, maxAllday = 0;
        weekDates.forEach(function(ds) {
            var m = multiDayEvents.filter(function(evt) { return ds >= evt.date && ds <= evt.end_date; }).length;
            var a = singleDayByDate[ds].filter(function(e) { return e.all_day; }).length;
            if (m > maxMulti) maxMulti = m;
            if (a > maxAllday) maxAllday = a;
        });
        var hasAnyAllday = maxAllday > 0;
        var multiRowStyle = 'height:' + allDayRowHeight(maxMulti, 28) + 'px';
        var alldayRowStyle = 'height:' + allDayRowHeight(maxAllday, 24) + 'px';

        var html = '<div class="grid grid-cols-8 relative">';

        html += '<div class="border-r border-zinc-800">';
        if (multiDayEvents.length > 0) {
            html += '<div class="border-b border-transparent text-xs text-zinc-500 text-right pr-2 pt-1" style="' + multiRowStyle + '">All day</div>';
        }
        if (hasAnyAllday) {
            html += '<div class="border-b border-transparent text-xs text-zinc-500 text-right pr-2 pt-1" style="' + alldayRowStyle + '">' + (multiDayEvents.length === 0 ? 'All day' : '') + '</div>';
        }
        for (var h = START_HOUR; h < END_HOUR; h++) {
            var secH = userSettings.secondary_timezone ? formatSecondaryHour(h, userSettings.secondary_timezone) : '';
            var nightCls = (h < 6 || h >= 22) ? ' text-zinc-600' : ' text-zinc-500';
            html += '<div class="text-xs text-right pr-2 pt-1' + nightCls + '" style="height:' + SLOT_HEIGHT + 'px">' +
                (secH ? '<span class="text-[10px] text-zinc-600 mr-1">' + secH + '</span>' : '') +
                (h < 10 ? '0' : '') + h + ':00</div>';
        }
        html += '</div>';

        for (var col = 0; col < 7; col++) {
            var d = new Date(mon.getTime() + col * 86400000);
            var dateStr = weekDates[col];
            var todayClass = isToday(d) ? ' bg-zinc-900/50' : '';

html += '<div class="border-r border-zinc-800' + todayClass + '" data-drop-date="' + dateStr + '">';

            if (multiDayEvents.length > 0) {
                html += '<div class="border-b border-zinc-800/50 px-1 py-1 overflow-hidden" style="' + multiRowStyle + '">';
                multiDayEvents.forEach(function(evt) {
                    if (dateStr < evt.date || dateStr > evt.end_date) return;
                    var color = COLOR_MAP[evt.color || TYPE_COLORS[evt.type]] || COLOR_MAP.violet;
                    var cont = getEventContinuation(evt, dateStr);
                    var completedClass = evt.completed ? ' completed-event' : '';
                    var isStart = cont === 'start';
                    var isEnd = cont === 'end';
                    var dayNum = Math.round((new Date(dateStr).getTime() - new Date(evt.date).getTime()) / 86400000) + 1;
                    var totalDays = Math.round((new Date(evt.end_date).getTime() - new Date(evt.date).getTime()) / 86400000) + 1;
                    var label = escHtml(evt.title);
                    if (totalDays > 1 && !isStart) label = '\u2192 ' + label;
                    if (isStart && evt.start_time) label = formatTime(evt.start_time) + ' ' + label;
                    if (isEnd && evt.end_time) label = label + ' ' + formatTime(evt.end_time);
                    html += '<div class="cal-event text-xs px-1.5 py-0.5 rounded truncate mb-0.5 cursor-pointer' + completedClass + '" ' +
                        'style="background:' + color.bg + ';color:' + color.text + ';border-left:2px solid ' + color.border + ';" ' +
                        'draggable="' + !evt.readonly + '" data-event-id="' + evt.id + '" ' +
                        'onclick="window._editEvent(\'' + evt.id + '\')">' +
                        TYPE_ICONS[evt.type] + ' <span class="evt-title">' + label + '</span>' +
                        (evt.completed ? ' ✓' : '') +
                        (evt.recurrence && evt.recurrence !== 'none' ? ' ↻' : '') +
                        '</div>';
                });
                html += '</div>';
            }

            var dayEvents = singleDayByDate[dateStr];
            var alldayEvents = dayEvents.filter(function(e) { return e.all_day; });
            if (hasAnyAllday) {
                html += '<div class="border-b border-zinc-800/50 px-1 py-1 overflow-hidden" style="' + alldayRowStyle + '">';
                alldayEvents.forEach(function(evt) {
                    var color = COLOR_MAP[evt.color || TYPE_COLORS[evt.type]] || COLOR_MAP.violet;
                    var completedClass = evt.completed ? ' completed-event' : '';
                    html += '<div class="cal-event text-xs px-1.5 py-0.5 rounded truncate mb-0.5 cursor-pointer' + completedClass + '" ' +
                        'style="background:' + color.bg + ';color:' + color.text + ';border-left:2px solid ' + color.border + ';" ' +
                        'draggable="' + !evt.readonly + '" data-event-id="' + evt.id + '" ' +
                        'onclick="window._editEvent(\'' + evt.id + '\')">' +
                        TYPE_ICONS[evt.type] + ' <span class="evt-title">' + escHtml(evt.title) + '</span>' +
                        (evt.completed ? ' ✓' : '') + '</div>';
                });
                html += '</div>';
            }

            html += '<div class="relative" data-drop-date="' + dateStr + '">';

            for (var h2 = START_HOUR; h2 < END_HOUR; h2++) {
                var isNowLine = isToday(d) && now.getHours() === h2;
                html += '<div class="border-t border-zinc-800/50 time-slot relative cursor-pointer" style="height:' + SLOT_HEIGHT + 'px" data-date="' + dateStr + '" data-hour="' + h2 + '" onclick="window._addAtSlot(this)">';
                if (isNowLine) {
                    var mins = now.getMinutes();
                    html += '<div class="absolute left-0 right-0 z-10" style="top:' + (mins/60*SLOT_HEIGHT) + 'px"><div class="h-px bg-red-500 w-full"></div><div class="w-2 h-2 rounded-full bg-red-500 absolute -left-1 -top-1"></div></div>';
                }
                html += '</div>';
            }

            var timedEvents = dayEvents.filter(function(e) { return !e.all_day && !isMultiDayEvent(e); });
            var packed = window.PlannerLayout ? window.PlannerLayout.packOverlappingEvents(timedEvents) : timedEvents.map(function(e) { return { event: e, startMin: 0, endMin: 60, col: 0, totalCols: 1 }; });
            packed.forEach(function(item) {
                html += renderTimedEventCard(item, SLOT_HEIGHT, dateStr);
            });

            html += '</div>';
            html += '</div>';
        }

        html += '</div>';
        grid.innerHTML = html;

        setupDragDrop();
        setupResizeHandles();
        setupDragToCreate(grid, SLOT_HEIGHT);

        if (!initialScrollDone) {
            var nowHour = now.getHours();
            grid.scrollTop = Math.max(0, ((nowHour >= 6 && nowHour <= 22 ? nowHour - 1 : 7.5) - START_HOUR) * SLOT_HEIGHT);
            initialScrollDone = true;
        }
    }

    function renderDayView() {
        var headerEl = document.getElementById('dayHeaderRow');
        var grid = document.getElementById('dayGrid');
        var d = new Date(currentDate.getFullYear(), currentDate.getMonth(), currentDate.getDate());
        var dateStr = formatDate(d);
        var now = new Date();
        var today = isToday(d);
        var dowName = DAY_NAMES[d.getDay() === 0 ? 6 : d.getDay() - 1];
        headerEl.innerHTML = '<span class="' + (today ? 'text-emerald-400' : 'text-zinc-200') + '">' + dowName + ', ' + MONTH_NAMES[d.getMonth()] + ' ' + d.getDate() + ', ' + d.getFullYear() + '</span>' +
            '<span class="inline-flex gap-1 ml-3 align-middle">' + periodMarks(dateStr) + '</span>';

        var allDayEvents = getFilteredEvents().filter(function(e) {
            if (isMultiDayEvent(e)) return dateStr >= e.date && dateStr <= e.end_date;
            return e.date === dateStr && e.all_day;
        });
        var timedEvents = getFilteredEvents().filter(function(e) {
            return e.date === dateStr && !e.all_day && !isMultiDayEvent(e);
        });

        var html = '';
        if (allDayEvents.length > 0) {
            html += '<div class="border-b border-zinc-800 px-4 py-2 flex flex-wrap gap-1.5 bg-zinc-900/40">';
            allDayEvents.forEach(function(evt) {
                var color = COLOR_MAP[getEventColorKey(evt)] || COLOR_MAP.violet;
                html += '<div class="cal-event text-xs px-2.5 py-1 rounded-lg cursor-pointer' + (evt.completed ? ' completed-event' : '') + '" ' +
                    'style="background:' + color.bg + ';color:' + color.text + ';border-left:3px solid ' + color.border + ';" ' +
                    'onclick="window._previewEvent(\'' + evt.id + '\', event)">' +
                    TYPE_ICONS[evt.type] + ' <span class="evt-title">' + escHtml(evt.title) + '</span>' + (evt.completed ? ' ✓' : '') + '</div>';
            });
            html += '</div>';
        }

        html += '<div class="flex">';
        html += '<div class="w-16 border-r border-zinc-800 shrink-0">';
        for (var h = START_HOUR; h < END_HOUR; h++) {
            var secH = userSettings.secondary_timezone ? formatSecondaryHour(h, userSettings.secondary_timezone) : '';
            html += '<div class="text-xs text-zinc-500 text-right pr-2 pt-1" style="height:' + SLOT_HEIGHT + 'px">' +
                (secH ? '<span class="text-[10px] text-zinc-600 mr-1">' + secH + '</span>' : '') +
                (h < 10 ? '0' : '') + h + ':00</div>';
        }
        html += '</div>';

        html += '<div class="flex-1 relative" data-drop-date="' + dateStr + '">';
        for (var h2 = START_HOUR; h2 < END_HOUR; h2++) {
            var isNowLine = today && now.getHours() === h2;
            html += '<div class="border-t border-zinc-800/50 time-slot relative cursor-pointer" style="height:' + SLOT_HEIGHT + 'px" data-date="' + dateStr + '" data-hour="' + h2 + '" onclick="window._addAtSlot(this)">';
            if (isNowLine) {
                var mins = now.getMinutes();
                html += '<div class="absolute left-0 right-0 z-10" style="top:' + (mins/60*SLOT_HEIGHT) + 'px"><div class="h-px bg-red-500 w-full"></div><div class="w-2 h-2 rounded-full bg-red-500 absolute -left-1 -top-1"></div></div>';
            }
            html += '</div>';
        }
        var packed = window.PlannerLayout ? window.PlannerLayout.packOverlappingEvents(timedEvents) : [];
        packed.forEach(function(item) {
            html += renderTimedEventCard(item, SLOT_HEIGHT, dateStr);
        });
        html += '</div></div>';

        grid.innerHTML = html;
        setupDragDrop();
        setupResizeHandles();
        setupDragToCreate(grid, SLOT_HEIGHT);
        if (!initialScrollDone) {
            var nowH = now.getHours();
            grid.scrollTop = Math.max(0, ((nowH >= 6 && nowH <= 22 ? nowH - 1 : 7.5) - START_HOUR) * SLOT_HEIGHT);
            initialScrollDone = true;
        }
    }

    function renderAgendaView() {
        var container = document.getElementById('agendaView');
        var startStr = formatDate(currentDate);
        var endDt = new Date(currentDate.getTime() + 30 * 86400000);
        var endStr = formatDate(endDt);
        var list = getFilteredEvents().filter(function(e) {
            var eEnd = e.end_date || e.date;
            return eEnd >= startStr && e.date <= endStr;
        }).sort(function(a, b) {
            if (a.date !== b.date) return a.date.localeCompare(b.date);
            if (a.all_day && !b.all_day) return -1;
            if (!a.all_day && b.all_day) return 1;
            return (a.start_time || '').localeCompare(b.start_time || '');
        });

        if (list.length === 0) {
            container.innerHTML = '<div class="text-center text-zinc-500 py-16">No events in the next 30 days.</div>';
            return;
        }

        var groups = {};
        list.forEach(function(e) {
            if (!groups[e.date]) groups[e.date] = [];
            groups[e.date].push(e);
        });

        var html = '<div class="max-w-3xl mx-auto space-y-6">';
        Object.keys(groups).sort().forEach(function(dateStr) {
            var parts = dateStr.split('-');
            var dt = new Date(parseInt(parts[0]), parseInt(parts[1]) - 1, parseInt(parts[2]));
            var dow = DAY_NAMES[dt.getDay() === 0 ? 6 : dt.getDay() - 1];
            var todayBadge = isToday(dt) ? ' <span class="ml-2 text-xs px-2 py-0.5 rounded-full bg-emerald-500/20 text-emerald-400">Today</span>' : '';
            html += '<div><div class="text-sm font-semibold text-zinc-300 mb-2 flex items-center">' +
                dow + ', ' + MONTH_NAMES[dt.getMonth()] + ' ' + dt.getDate() + todayBadge + '</div><div class="space-y-1.5">';
            groups[dateStr].forEach(function(evt) {
                var color = COLOR_MAP[getEventColorKey(evt)] || COLOR_MAP.violet;
                var timeLabel = evt.all_day ? 'All day' : (evt.start_time ? formatTime(evt.start_time) + (evt.end_time ? ' \u2013 ' + formatTime(evt.end_time) : '') : '');
                html += '<div class="flex items-center gap-3 p-3 rounded-2xl bg-zinc-900 border border-zinc-800 hover:border-zinc-700 cursor-pointer transition' + (evt.completed ? ' opacity-50 line-through' : '') + '" ' +
                    'style="border-left:4px solid ' + color.border + '" onclick="window._previewEvent(\'' + evt.id + '\', event)">' +
                    '<div class="w-24 shrink-0 text-xs text-zinc-400">' + (timeLabel || 'Anytime') + '</div>' +
                    '<div class="flex-1 min-w-0">' +
                    '<div class="text-sm font-medium truncate" style="color:' + color.text + '">' + TYPE_ICONS[evt.type] + ' ' + escHtml(evt.title) + '</div>' +
                    (evt.location ? '<div class="text-xs text-zinc-500 truncate">\ud83d\udccd ' + escHtml(evt.location) + '</div>' : '') +
                    '</div></div>';
            });
            html += '</div></div>';
        });
        html += '</div>';
        container.innerHTML = html;
    }

    function renderMobileDayView() {
        var grid = document.getElementById('weekGrid');
        var dateStr = formatDate(currentDate);
        var d = new Date(currentDate.getFullYear(), currentDate.getMonth(), currentDate.getDate());
        var now = new Date();
        var dayLabel = DAY_NAMES[d.getDay() === 0 ? 6 : d.getDay() - 1] + ' ' + MONTH_NAMES[d.getMonth()] + ' ' + d.getDate();

        var filtered = getFilteredEvents();
        // A multi-day event shows on every day it covers (it used to show on its first day only)
        var multiDayEvents = filtered.filter(function(e) { return isMultiDayEvent(e) && dateStr >= e.date && dateStr <= e.end_date; });
        var dayEvents = filtered.filter(function(e) { return e.date === dateStr && !isMultiDayEvent(e); });
        var alldayEvents = dayEvents.filter(function(e) { return e.all_day; });
        var timedEvents = dayEvents.filter(function(e) { return !e.all_day && !isMultiDayEvent(e); });

        var SH = MOBILE_SLOT_HEIGHT;
        var html = '';

        html += '<div class="flex items-center justify-between px-3 py-2 bg-zinc-900 border-b border-zinc-800">';
        html += '<button onclick="navPrev()" aria-label="Previous" class="p-1.5 hover:bg-zinc-800 rounded-lg"><svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg></button>';
        html += '<span class="text-sm font-medium">' + dayLabel + '</span>';
        html += '<button onclick="navNext()" aria-label="Next" class="p-1.5 hover:bg-zinc-800 rounded-lg"><svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg></button>';
        html += '</div>';
        var marks = periodMarks(dateStr);
        if (marks) html += '<div class="flex justify-center gap-1 py-1 border-b border-zinc-800">' + marks + '</div>';

        var listEvents = multiDayEvents.concat(alldayEvents);
        if (listEvents.length > 0) {
            // Above the hour grid and sticky: below an 18-hour grid nobody scrolled down to it
            html += '<div class="sticky top-0 z-20 bg-zinc-950 border-b border-zinc-800 px-3 py-2 space-y-1 overflow-y-auto" style="max-height:30vh">';
            listEvents.forEach(function(evt) {
                var color = COLOR_MAP[evt.color || TYPE_COLORS[evt.type]] || COLOR_MAP.violet;
                var completedClass = evt.completed ? ' completed-event' : '';
                var timeLabel = evt.all_day ? 'All day' : (evt.start_time ? formatTime(evt.start_time) : '') + (evt.end_time ? ' \u2013 ' + formatTime(evt.end_time) : '');
                html += '<div class="cal-event text-sm px-3 py-2 rounded-lg cursor-pointer' + completedClass + '" ' +
                    'style="background:' + color.bg + ';color:' + color.text + ';border-left:3px solid ' + color.border + ';" ' +
                    'draggable="' + !evt.readonly + '" data-event-id="' + evt.id + '" ' +
                    'onclick="window._editEvent(\'' + evt.id + '\')">' +
                    TYPE_ICONS[evt.type] + ' <span class="evt-title">' + escHtml(evt.title) + '</span>' +
                    (timeLabel ? ' <span class="text-zinc-400 text-xs">' + timeLabel + '</span>' : '') +
                    (evt.completed ? ' ✓' : '') +
                    '</div>';
            });
            html += '</div>';
        }

        html += '<div class="flex flex-1 overflow-hidden">';
        html += '<div class="border-r border-zinc-800 shrink-0" style="width:40px">';
        for (var h = START_HOUR; h < END_HOUR; h++) {
            html += '<div class="text-xs text-zinc-500 text-right pr-1 pt-0.5" style="height:' + SH + 'px">' + (h < 10 ? '0' : '') + h + '</div>';
        }
        html += '</div>';

        html += '<div class="flex-1 relative" data-drop-date="' + dateStr + '">';
        for (var h2 = START_HOUR; h2 < END_HOUR; h2++) {
            var isNowLine = isToday(d) && now.getHours() === h2;
            html += '<div class="border-t border-zinc-800/50 time-slot relative cursor-pointer" style="height:' + SH + 'px" data-date="' + dateStr + '" data-hour="' + h2 + '" onclick="window._addAtSlot(this)">';
            if (isNowLine) {
                var mins = now.getMinutes();
                html += '<div class="absolute left-0 right-0 z-10" style="top:' + (mins/60*SH) + 'px"><div class="h-px bg-red-500 w-full"></div><div class="w-2 h-2 rounded-full bg-red-500 absolute -left-1 -top-1"></div></div>';
            }
            html += '</div>';
        }

        var packedMobile = window.PlannerLayout ? window.PlannerLayout.packOverlappingEvents(timedEvents) : [];
        packedMobile.forEach(function(item) {
            html += renderTimedEventCard(item, SH, dateStr);
        });

        html += '</div></div>';

        grid.innerHTML = html;
        grid.className = 'flex-1 overflow-y-auto scrollbar-thin';
        setupDragDrop();

        var nowHour = now.getHours();
        var firstSlot = grid.querySelector('.time-slot');
        var sticky = grid.querySelector('.sticky');
        // The grid starts below the day header and the all-day list; keep the sticky list's height clear
        var base = firstSlot ? firstSlot.getBoundingClientRect().top - grid.getBoundingClientRect().top + grid.scrollTop : 0;
        var clear = sticky ? sticky.getBoundingClientRect().height : 0;
        var targetHour = (isToday(d) && nowHour >= START_HOUR && nowHour <= END_HOUR) ? nowHour - 1 : 8;
        grid.scrollTop = Math.max(0, base - clear + (targetHour - START_HOUR) * SH);
    }

    function renderMonthView() {
        var container = document.getElementById('monthView');
        var year = currentDate.getFullYear();
        var month = currentDate.getMonth();
        var firstDay = new Date(year, month, 1);
        var lastDay = new Date(year, month + 1, 0);
        var startDow = (firstDay.getDay() + 6) % 7;
        var daysInMonth = lastDay.getDate();
        var prevMonthLast = new Date(year, month, 0).getDate();
        var mobile = isMobile();

        var dayLabels = mobile ? DAY_NAMES_SHORT : DAY_NAMES;
        var cols = mobile ? 7 : 8;
        var headerHtml = '';
        if (!mobile) {
            headerHtml += '<div class="py-2 text-center text-xs text-zinc-500 font-medium px-0.5">Wk</div>';
        }
        (mobile ? DAY_NAMES_SHORT : DAY_NAMES).forEach(function(d) {
            headerHtml += '<div class="py-2 text-center text-xs text-zinc-500 font-medium">' + d + '</div>';
        });
        var html = '<div class="grid grid-cols-' + cols + ' border-b border-zinc-800 bg-zinc-900">' + headerHtml + '</div>';

        var totalCells = Math.ceil((startDow + daysInMonth) / 7) * 7;
        var cellIdx = 0;
        html += '<div class="grid grid-cols-' + cols + '">';
        for (var i = 0; i < totalCells; i++) {
            if (!mobile && i % 7 === 0) {
                var weekDate = i < startDow ? new Date(year, month - 1, prevMonthLast - startDow + i + 1) : new Date(year, month, i - startDow + 1);
                html += '<div class="p-1 text-xs text-zinc-600 text-center border-t border-r border-zinc-800/50">' + getISOWeek(weekDate) + '</div>';
            }
            var dayNum, dateStr2, isCurrentMonth;
            if (i < startDow) {
                dayNum = prevMonthLast - startDow + i + 1;
                var dd = new Date(year, month - 1, dayNum);
                dateStr2 = formatDate(dd);
                isCurrentMonth = false;
            } else if (i >= startDow + daysInMonth) {
                dayNum = i - startDow - daysInMonth + 1;
                var dd2 = new Date(year, month + 1, dayNum);
                dateStr2 = formatDate(dd2);
                isCurrentMonth = false;
            } else {
                dayNum = i - startDow + 1;
                dateStr2 = formatDate(new Date(year, month, dayNum));
                isCurrentMonth = true;
            }

            var dayEvents = getEventsForDate(dateStr2);
            var todayClass2 = isCurrentMonth && isToday(new Date(dateStr2)) ? ' is-today' : '';
            var opacityClass = isCurrentMonth ? '' : ' opacity-40';
            var maxShow = mobile ? 2 : 3;
            var minH2 = dayEvents.length > maxShow ? (mobile ? 'min-h-[60px]' : 'min-h-[120px]') : (mobile ? 'min-h-[50px]' : 'min-h-[90px]');

            html += '<div class="border-t border-r border-zinc-800 ' + (mobile ? 'p-0.5' : 'p-1.5') + ' month-day cursor-pointer' + todayClass2 + opacityClass + '" onclick="window._addAtDate(\'' + dateStr2 + '\')" data-drop-date="' + dateStr2 + '">';
            html += '<div class="' + (mobile ? 'text-xs' : 'text-sm') + ' font-medium mb-0.5">' + dayNum + '</div>';
            html += periodMarks(dateStr2);
            dayEvents.slice(0, maxShow).forEach(function(evt) {
                var color = COLOR_MAP[evt.color || TYPE_COLORS[evt.type]] || COLOR_MAP.violet;
                var completedClass2 = evt.completed ? ' completed-event' : '';
                var recurrence2 = evt.recurrence && evt.recurrence !== 'none' ? recurrenceLabel(evt) : '';
                var cont = getEventContinuation(evt, dateStr2);
                var evtLabel = escHtml(evt.title);
                if (isMultiDayEvent(evt)) {
                    if (cont === 'start') evtLabel = evtLabel + ' \u2192';
                    else if (cont === 'end') evtLabel = '\u2190 ' + evtLabel;
                    else if (cont === 'middle') evtLabel = '\u2190 ' + evtLabel + ' \u2192';
                }
                html += '<div class="' + (mobile ? 'text-[9px] px-0.5 py-px' : 'text-xs px-1.5 py-0.5') + ' rounded truncate cursor-pointer cal-event' + completedClass2 + '" ' +
                    'style="background:' + color.bg + ';color:' + color.text + ';border-left:2px solid ' + color.border + ';" ' +
                    'draggable="' + !evt.readonly + '" data-event-id="' + evt.id + '" ' +
                    'onclick="event.stopPropagation();window._editEvent(\'' + evt.id + '\')">' +
                    '<span class="evt-title">' + evtLabel + '</span>' + (evt.completed ? ' ✓' : '') + '</div>';
            });
            if (dayEvents.length > maxShow) {
                html += '<div class="text-xs text-zinc-400">+' + (dayEvents.length - maxShow) + '</div>';
            }
            html += '</div>';
            cellIdx++;
        }
        html += '</div>';
        container.innerHTML = html;

        setupDragDrop();
    }

    function renderSidebar() {
        var container = document.getElementById('sidebarEvents');
        var mobileContainer = document.getElementById('mobileSidebarEvents');
        var today = formatDate(new Date());
        var seenIds = {};
        function dedup(list) {
            return list.filter(function(e) {
                var key = e.recurrence_parent || e.id;
                if (seenIds[key]) return false;
                seenIds[key] = true;
                return true;
            });
        }
        var todayEvents = dedup(getFilteredEvents().filter(function(e) {
            if (e.end_date && e.end_date !== e.date) return today >= e.date && today <= e.end_date;
            return e.date === today;
        })).sort(function(a,b) {
            if (a.all_day && !b.all_day) return -1;
            if (!a.all_day && b.all_day) return 1;
            return (a.start_time||'').localeCompare(b.start_time||'');
        });
        var upcoming = dedup(getFilteredEvents().filter(function(e) {
            if (e.end_date && e.end_date !== e.date) return e.date > today;
            return e.date > today;
        })).sort(function(a,b) {
            return a.date.localeCompare(b.date) || (a.start_time||'').localeCompare(b.start_time||'');
        });
        var overdue = dedup(getFilteredEvents().filter(function(e) {
            return e.date < today && e.type === 'deadline' && !e.completed && !(e.end_date && e.end_date >= today);
        })).sort(function(a,b) {
            return b.date.localeCompare(a.date);
        });
        var past = dedup(getFilteredEvents().filter(function(e) {
            if (e.end_date && e.end_date >= today) return false;
            if (e.date >= today) return false;
            if (e.type === 'deadline' && !e.completed && !(e.end_date && e.end_date >= today)) return false;
            return true;
        })).sort(function(a,b) {
            return b.date.localeCompare(a.date);
        });

        var html = '';

        if (overdue.length) {
            html += '<div class="mb-6">';
            html += '<h4 class="text-sm font-semibold text-red-400 mb-2 uppercase tracking-wider">Overdue</h4>';
            overdue.forEach(function(evt) { html += renderSidebarEvent(evt); });
            html += '</div>';
        }

        html += '<div class="mb-6">';
        html += '<h4 class="text-sm font-semibold text-zinc-400 mb-2 uppercase tracking-wider">Today</h4>';
        if (todayEvents.length === 0) {
            html += '<p class="text-sm text-zinc-600">No events today</p>';
        } else {
            todayEvents.forEach(function(evt) { html += renderSidebarEvent(evt); });
        }
        html += '</div>';

        html += '<div class="mb-6">';
        html += '<h4 class="text-sm font-semibold text-zinc-400 mb-2 uppercase tracking-wider">Upcoming</h4>';
        if (upcoming.length === 0) {
            html += '<p class="text-sm text-zinc-600">No upcoming events</p>';
        } else {
            upcoming.slice(0, 15).forEach(function(evt) { html += renderSidebarEvent(evt); });
        }
        html += '</div>';

        if (past.length) {
            html += '<div class="mb-6">';
            html += '<h4 class="text-sm font-semibold text-zinc-500 mb-2 uppercase tracking-wider cursor-pointer select-none" onclick="window._togglePast()">&#9660; Past <span class="text-zinc-600 font-normal">(' + past.length + ')</span></h4>';
            html += '<div id="pastEventsList" style="display:none">';
            past.slice(0, 20).forEach(function(evt) { html += renderSidebarEvent(evt, true); });
            if (past.length > 20) {
                html += '<p class="text-xs text-zinc-500 mt-1">+' + (past.length - 20) + ' more past events</p>';
            }
            html += '</div></div>';
        }

        container.innerHTML = html;
        if (mobileContainer) mobileContainer.innerHTML = html;
    }

function renderSidebarEvent(evt, isPast) {
        var color = COLOR_MAP[evt.color || TYPE_COLORS[evt.type]] || COLOR_MAP.violet;
        var timeLabel;
        if (evt.all_day && isMultiDayEvent(evt)) {
            timeLabel = evt.date + ' \u2013 ' + evt.end_date;
        } else if (isMultiDayEvent(evt)) {
            timeLabel = evt.date + ' \u2013 ' + evt.end_date;
            if (evt.start_time) timeLabel += ' ' + formatTime(evt.start_time);
            if (evt.end_time) timeLabel += ' \u2013 ' + formatTime(evt.end_time);
        } else if (evt.all_day) {
            timeLabel = 'All day';
        } else {
            timeLabel = evt.start_time ? formatTime(evt.start_time) + (evt.end_time ? ' \u2013 ' + formatTime(evt.end_time) : '') : '';
        }
        var recurrenceLabel2 = evt.recurrence && evt.recurrence !== 'none' ? recurrenceLabel(evt) : '';
        var completedStyle = evt.completed ? ' opacity-50 line-through' : '';
        var pastStyle = isPast && !evt.completed ? ' opacity-60' : '';
        var dateLabel = isMultiDayEvent(evt) ? evt.date + ' \u2013 ' + evt.end_date : evt.date;
        return '<div class="p-3 rounded-xl cursor-pointer hover:bg-zinc-800 transition cal-event group' + completedStyle + pastStyle + '" ' +
            'style="border-left:3px solid ' + color.border + ';" ' +
            'onclick="window._editEvent(\'' + evt.id + '\')">' +
            '<div class="flex items-center justify-between">' +
            '<div class="flex items-center gap-2 min-w-0">' +
            (evt.type === 'task' ? '<button onclick="event.stopPropagation();window._toggleComplete(\'' + evt.id + '\')" aria-label="' + (evt.completed ? 'Mark as not done' : 'Mark as done') + '" class="w-4 h-4 rounded border ' + (evt.completed ? 'bg-violet-500 border-violet-500' : 'border-zinc-600 hover:border-violet-500') + ' flex items-center justify-center shrink-0">' +
                (evt.completed ? '<svg class="w-3 h-3 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="3" d="M5 13l4 4L19 7"/></svg>' : '') +
            '</button>' : '') +
            '<div class="font-medium text-sm truncate evt-title" style="color:' + color.text + '">' + TYPE_ICONS[evt.type] + ' ' + escHtml(evt.title) + recurrenceLabel2 + '</div>' +
            '</div>' +
            (evt.readonly ? '' : '<button onclick="event.stopPropagation();window._quickDelete(\'' + evt.id + '\')" class="opacity-0 group-hover:opacity-100 text-zinc-500 hover:text-red-400 transition shrink-0 ml-2" title="Delete">' +
            '<svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>' +
            '</button>') + '</div>' +
            '<div class="text-xs text-zinc-500 mt-0.5">' + dateLabel + (timeLabel && timeLabel !== dateLabel ? ' \u00b7 ' + timeLabel : '') + '</div>' +
            (evt.location ? '<div class="text-xs text-zinc-500 mt-0.5 flex items-center gap-1">' +
                '<span class="truncate">\ud83d\udccd ' + escHtml(evt.location) + '</span>' +
                '<button onclick="event.stopPropagation();window._openMap(\'' + evt.id + '\')" class="shrink-0 text-violet-400 hover:text-violet-300 transition" title="Show on a map">Map</button>' +
                '</div>' : '') +
            (evt.description ? '<div class="text-xs text-zinc-500 mt-0.5 truncate">' + escHtml(evt.description) + '</div>' : '') +
            '</div>';
    }

    function renderSidebarCalendars() {
        var el = document.getElementById('sidebarCalendars');
        if (!el) return;
        var localVis = !hiddenCalendars['local'];
        var html = '<div class="text-[11px] font-semibold text-zinc-500 uppercase tracking-wider mb-1">Calendars</div>';
        html += '<label class="flex items-center gap-2 text-xs text-zinc-300 cursor-pointer py-0.5">' +
            '<input type="checkbox" class="accent-violet-500" ' + (localVis ? 'checked' : '') + ' onchange="window._toggleCalendarVis(\'local\', this.checked)">' +
            '<span class="w-2 h-2 rounded-full bg-violet-500 shrink-0"></span><span class="truncate">My Planner</span></label>';
        linkedCalendars.forEach(function(cal) {
            var vis = !hiddenCalendars[cal.id];
            var dotColor = (COLOR_MAP[cal.color || 'blue'] || COLOR_MAP.blue).border;
            html += '<label class="flex items-center gap-2 text-xs text-zinc-300 cursor-pointer py-0.5">' +
                '<input type="checkbox" class="accent-violet-500" ' + (vis ? 'checked' : '') + ' onchange="window._toggleCalendarVis(\'' + cal.id + '\', this.checked)">' +
                '<span class="w-2 h-2 rounded-full shrink-0" style="background:' + dotColor + '"></span>' +
                '<span class="truncate">' + escHtml(cal.label || 'Linked') + '</span></label>';
        });
        el.innerHTML = html;
    }

    function renderMiniMonth() {
        var el = document.getElementById('miniMonth');
        if (!el) return;
        var y = miniMonthDate.getFullYear();
        var m = miniMonthDate.getMonth();
        var first = new Date(y, m, 1);
        var startDow = (first.getDay() + 6) % 7;
        var daysInM = new Date(y, m + 1, 0).getDate();
        var selectedStr = formatDate(currentDate);
        var eventDates = {};
        getFilteredEvents().forEach(function(e) { eventDates[e.date] = true; });

        var html = '<div class="flex items-center justify-between mb-2">' +
            '<span class="text-xs font-semibold text-zinc-300">' + MONTH_NAMES[m].slice(0, 3) + ' ' + y + '</span>' +
            '<div class="flex gap-1">' +
            '<button onclick="window._miniMonthNav(-1)" class="px-1.5 py-0.5 text-xs text-zinc-400 hover:bg-zinc-800 rounded">\u2039</button>' +
            '<button onclick="window._miniMonthNav(1)" class="px-1.5 py-0.5 text-xs text-zinc-400 hover:bg-zinc-800 rounded">\u203a</button>' +
            '</div></div>';
        html += '<div class="grid grid-cols-7 gap-0.5 text-center text-[10px] text-zinc-500 mb-1">' +
            DAY_NAMES_SHORT.map(function(d) { return '<div>' + d + '</div>'; }).join('') + '</div>';
        html += '<div class="grid grid-cols-7 gap-0.5 text-center text-[11px]">';
        for (var b = 0; b < startDow; b++) html += '<div></div>';
        for (var day = 1; day <= daysInM; day++) {
            var ds = y + '-' + String(m + 1).padStart(2, '0') + '-' + String(day).padStart(2, '0');
            var isSel = ds === selectedStr;
            var isTod = isToday(new Date(y, m, day));
            var hasDot = !!eventDates[ds];
            var cls = isSel ? 'bg-violet-600 text-white font-semibold' : (isTod ? 'text-emerald-400 font-semibold ring-1 ring-emerald-500/50' : 'text-zinc-300 hover:bg-zinc-800');
            var mark = periodMiniMark(ds);
            html += '<button onclick="window._jumpToDate(\'' + ds + '\')" class="h-6 rounded-md relative flex items-center justify-center ' + cls + (mark ? ' pm-mini" style="--pm:' + mark.color + '" title="' + mark.title : '') + '">' +
                day + (hasDot && !isSel ? '<span class="w-1 h-1 rounded-full bg-violet-400 absolute bottom-0.5"></span>' : '') + '</button>';
        }
        html += '</div>';
        el.innerHTML = html;
    }

    function renderAll() {
        updatePeriodPrediction();
        renderNavTitle();
        if (currentView === 'day') renderDayView();
        else if (currentView === 'week') renderWeekView();
        else if (currentView === 'agenda') renderAgendaView();
        else renderMonthView();
        renderSidebarCalendars();
        renderMiniMonth();
        renderSidebar();
        renderPeriodCard();
    }

    function toggleAllDay() {
        var allDay = document.getElementById('eventAllDay').checked;
        var timeFields = document.getElementById('timeFields');
        if (allDay) {
            timeFields.style.display = 'none';
        } else {
            timeFields.style.display = '';
        }
    }

    function openAddModal(date, hour, startMin, endHour, endMin) {
        document.getElementById('modalTitle').textContent = 'Add Event';
        document.getElementById('eventId').value = '';
        document.getElementById('eventTitle').value = '';
        document.getElementById('eventDate').value = date || formatDate(new Date());
        document.getElementById('eventEndDate').value = '';
        document.getElementById('eventType').value = 'task';
        var sh = hour !== undefined ? hour : 9;
        var sm = startMin !== undefined ? startMin : 0;
        var eh = endHour !== undefined ? endHour : Math.min(sh + 1, 23);
        var em = endMin !== undefined ? endMin : sm;
        document.getElementById('eventStart').value = String(sh).padStart(2,'0') + ':' + String(sm).padStart(2,'0');
        document.getElementById('eventEnd').value = String(eh).padStart(2,'0') + ':' + String(em).padStart(2,'0');
        syncHiddenToSelects();
        document.getElementById('eventLocation').value = '';
        document.getElementById('eventDesc').value = '';
        document.getElementById('eventReminder').value = '';
        document.getElementById('eventAttendees').value = '';
        document.getElementById('eventAllDay').checked = false;
        document.getElementById('timeFields').style.display = '';
        document.getElementById('eventRecurrence').value = 'none';
        document.getElementById('eventRecurrenceInterval').value = 1;
        selectedBydays = [];
        document.querySelectorAll('#recurrenceBydayPicker button').forEach(function(btn) {
            btn.className = 'w-8 h-8 text-xs rounded-lg bg-zinc-800 text-zinc-400 hover:bg-zinc-700 transition';
        });
        document.getElementById('recurrenceEndFields').classList.add('hidden');
        document.getElementById('recurrenceIntervalFields').classList.add('hidden');
        document.getElementById('eventRecurrenceEnd').value = '';
        document.getElementById('deleteBtn').classList.add('hidden');
        pickColor('violet');
        document.getElementById('eventModal').classList.remove('hidden');
        setTimeout(function() { document.getElementById('eventTitle').focus(); }, 100);
    }

    function openEditModal(id) {
        var evt = events.find(function(e) { return e.id === id; });
        if (!evt) return;
        // From another app: it is changed there, so show it instead.
        if (evt.readonly) { setTimeout(function() { window._previewEvent(id, null); }, 0); return; }
        document.getElementById('modalTitle').textContent = 'Edit Event';
        document.getElementById('eventId').value = evt.id;
        document.getElementById('eventTitle').value = evt.title;
        document.getElementById('eventDate').value = evt.date;
        document.getElementById('eventEndDate').value = evt.end_date || '';
        document.getElementById('eventType').value = evt.type;
        document.getElementById('eventStart').value = evt.start_time || '';
        document.getElementById('eventEnd').value = evt.end_time || '';
        syncHiddenToSelects();
        document.getElementById('eventLocation').value = evt.location || '';
        document.getElementById('eventDesc').value = evt.description || '';
        document.getElementById('eventReminder').value = (evt.reminder_minutes !== undefined && evt.reminder_minutes !== null) ? String(evt.reminder_minutes) : '';
        var attList = Array.isArray(evt.attendees) ? evt.attendees.map(function(a) { return typeof a === 'string' ? a : (a.email || ''); }).filter(Boolean) : [];
        document.getElementById('eventAttendees').value = attList.join(', ');
        document.getElementById('eventAllDay').checked = !!evt.all_day;
        toggleAllDayDisplay(!!evt.all_day);
        var recVal = evt.recurrence || 'none';
        if (recVal === 'weekly' && evt.recurrence_interval >= 2 && (!evt.recurrence_byday || evt.recurrence_byday.split(',').length <= 1)) {
            // detect biweekly pattern for display
        }
        document.getElementById('eventRecurrence').value = recVal;
        document.getElementById('eventRecurrenceInterval').value = evt.recurrence_interval || 1;
        selectedBydays = evt.recurrence_byday ? evt.recurrence_byday.split(',') : [];
        document.querySelectorAll('#recurrenceBydayPicker button').forEach(function(btn) {
            var isActive = selectedBydays.indexOf(btn.dataset.day) >= 0;
            btn.className = 'w-8 h-8 text-xs rounded-lg transition ' + (isActive ? 'bg-violet-600 text-white' : 'bg-zinc-800 text-zinc-400 hover:bg-zinc-700');
        });
        document.getElementById('eventRecurrenceEnd').value = evt.recurrence_end || '';
        toggleRecurrenceEnd(recVal);
        document.getElementById('deleteBtn').classList.remove('hidden');
        pickColor(evt.color || TYPE_COLORS[evt.type]);
        document.getElementById('eventModal').classList.remove('hidden');
    }

    function toggleAllDayDisplay(isAllDay) {
        var timeFields = document.getElementById('timeFields');
        timeFields.style.display = isAllDay ? 'none' : '';
    }

    function toggleRecurrenceEnd(val) {
        var fields = document.getElementById('recurrenceEndFields');
        var intervalFields = document.getElementById('recurrenceIntervalFields');
        if (val && val !== 'none') {
            fields.classList.remove('hidden');
            intervalFields.classList.remove('hidden');
            if (val === 'biweekly') {
                document.getElementById('eventRecurrenceInterval').value = 2;
                document.getElementById('eventRecurrence').value = 'weekly';
            }
        } else {
            fields.classList.add('hidden');
            intervalFields.classList.add('hidden');
        }
    }

    var selectedBydays = [];
    function toggleByday(day) {
        var idx = selectedBydays.indexOf(day);
        if (idx >= 0) selectedBydays.splice(idx, 1);
        else selectedBydays.push(day);
        document.querySelectorAll('#recurrenceBydayPicker button').forEach(function(btn) {
            var isActive = selectedBydays.indexOf(btn.dataset.day) >= 0;
            btn.className = 'w-8 h-8 text-xs rounded-lg transition ' + (isActive ? 'bg-violet-600 text-white' : 'bg-zinc-800 text-zinc-400 hover:bg-zinc-700');
        });
    }

    function closeModal() {
        document.getElementById('eventModal').classList.add('hidden');
    }

    function pickColor(color) {
        selectedColor = color;
        document.querySelectorAll('#colorPicker button').forEach(function(btn) {
            btn.classList.toggle('ring-2', btn.dataset.color === color);
            btn.classList.toggle('ring-white', btn.dataset.color === color);
            btn.classList.toggle('ring-offset-2', btn.dataset.color === color);
            btn.classList.toggle('ring-offset-zinc-900', btn.dataset.color === color);
        });
    }

    var pendingScopeCallback = null;
    function askRecurrenceScope(title, cb) {
        document.getElementById('scopeModalTitle').textContent = title;
        pendingScopeCallback = cb;
        document.getElementById('recurrenceScopeModal').classList.remove('hidden');
    }
    function closeScopeModal() {
        pendingScopeCallback = null;
        document.getElementById('recurrenceScopeModal').classList.add('hidden');
    }
    ['Single', 'Following', 'All'].forEach(function(kind) {
        var btn = document.getElementById('scope' + kind + 'Btn');
        if (btn) btn.addEventListener('click', function() {
            var cb = pendingScopeCallback;
            closeScopeModal();
            if (cb) cb(kind.toLowerCase());
        });
    });

    async function saveEvent() {
        var id = document.getElementById('eventId').value;
        var titleVal = document.getElementById('eventTitle').value.trim();
        var parsed = parseNaturalDate(titleVal);
        var isAllDay = document.getElementById('eventAllDay').checked;
        var recurrence = document.getElementById('eventRecurrence').value;
        var recurrenceInterval = parseInt(document.getElementById('eventRecurrenceInterval').value) || 1;
        var recurrenceByday = selectedBydays.length > 0 ? selectedBydays.join(',') : null;
        var recurrenceEnd = document.getElementById('eventRecurrenceEnd').value || null;
        var remRaw = document.getElementById('eventReminder').value;
        var attRaw = document.getElementById('eventAttendees').value.trim();
        var attendees = attRaw ? attRaw.split(',').map(function(s) { return s.trim(); }).filter(Boolean).map(function(email) { return { email: email }; }) : [];

        var evt = {
            title: parsed.title || titleVal,
            date: document.getElementById('eventDate').value || parsed.date,
            end_date: document.getElementById('eventEndDate').value || null,
            type: document.getElementById('eventType').value,
            start_time: isAllDay ? '' : (document.getElementById('eventStart').value || parsed.start_time || ''),
            end_time: isAllDay ? '' : (document.getElementById('eventEnd').value || parsed.end_time || ''),
            location: document.getElementById('eventLocation').value.trim(),
            description: document.getElementById('eventDesc').value.trim(),
            reminder_minutes: remRaw === '' ? null : parseInt(remRaw, 10),
            attendees: attendees,
            color: selectedColor,
            all_day: isAllDay,
            completed: false,
            recurrence: recurrence,
            recurrence_interval: recurrenceInterval,
            recurrence_byday: recurrenceByday,
            recurrence_end: recurrenceEnd
        };

        if (!evt.title || !evt.date) {
            showToast('Please fill in the title and date.');
            return;
        }

        if (id) {
            var existing = events.find(function(e) { return e.id === id; });
            if (existing) {
                evt.completed = existing.completed;
                evt.id = existing.id;
                evt.created_at = existing.created_at;
            }
            var isRec = existing && existing.recurrence && existing.recurrence !== 'none';
            if (isRec && existing.occurrence_date) {
                closeModal();
                askRecurrenceScope('Edit recurring event', async function(scope) {
                    var res = await makeApiCall('update', { id: id, event: evt, scope: scope, occurrence_date: existing.occurrence_date });
                    if (res.status === 'success') {
                        await loadEvents();
                        renderAll();
                        showToast('Event updated');
                    }
                });
                return;
            }
            var prevSnapshot = existing ? Object.assign({}, existing) : null;
            var result = await makeApiCall('update', { id: id, event: evt });
            if (result.status === 'success') {
                await loadEvents();
                if (prevSnapshot) {
                    showToast('Event updated', async function() {
                        await makeApiCall('update', { id: id, event: prevSnapshot });
                        await loadEvents();
                        renderAll();
                    });
                }
            }
        } else {
            var result2 = await makeApiCall('add', { event: evt });
            if (result2.status === 'success' && result2.event) {
                await loadEvents();
            }
        }

        closeModal();
        renderAll();
    }

    async function deleteEvent() {
        var id = document.getElementById('eventId').value;
        if (!id) return;
        var evt = events.find(function(e) { return e.id === id; });
        if (!evt) return;

        if (evt.recurrence && evt.recurrence !== 'none' && evt.occurrence_date) {
            closeModal();
            askRecurrenceScope('Delete recurring event', async function(scope) {
                await makeApiCall('delete', { id: id, scope: scope, occurrence_date: evt.occurrence_date });
                await loadEvents();
                renderAll();
                showToast('Event deleted');
            });
            return;
        }

        var deletedEvent = Object.assign({}, evt);
        await makeApiCall('delete', { id: id });
        events = events.filter(function(e) { return e.id !== id; });
        closeModal();
        renderAll();
        showToast('Event deleted', function() {
            events.push(deletedEvent);
            makeApiCall('add', { event: deletedEvent });
            renderAll();
        });
    }

    function toggleFilter(filter) {
        activeFilter = filter;
        document.querySelectorAll('#filterBar button').forEach(function(btn) {
            var isActive = btn.dataset.filter === filter;
            btn.className = 'text-xs px-2.5 py-1 rounded-full transition ' + (isActive ? 'bg-zinc-700 text-white' : 'bg-zinc-800 text-zinc-400');
        });
        renderAll();
    }

    function handleSearch() {
        searchQuery = document.getElementById('searchInput').value;
        renderSidebar();
    }

    function toggleMobileSidebar() {
        var sidebar = document.getElementById('mobileSidebar');
        var overlay = document.getElementById('mobileSidebarOverlay');
        var isOpen = !sidebar.classList.contains('translate-x-full');
        if (isOpen) {
            sidebar.classList.add('translate-x-full');
            overlay.classList.add('hidden');
        } else {
            sidebar.classList.remove('translate-x-full');
            overlay.classList.remove('hidden');
        }
    }

    function setupDragDrop() {
        var draggables = document.querySelectorAll('[data-event-id][draggable="true"]');
        draggables.forEach(function(el) {
            el.addEventListener('dragstart', function(e) {
                dragState = { id: el.dataset.eventId };
                el.classList.add('dragging');
                e.dataTransfer.effectAllowed = 'move';
                e.dataTransfer.setData('text/plain', el.dataset.eventId);
            });
            el.addEventListener('dragend', function() {
                el.classList.remove('dragging');
                dragState = null;
                document.querySelectorAll('.drag-over').forEach(function(d) { d.classList.remove('drag-over'); });
            });
        });

        var dropTargets = document.querySelectorAll('[data-drop-date]');
        dropTargets.forEach(function(target) {
            target.addEventListener('dragover', function(e) {
                e.preventDefault();
                e.dataTransfer.dropEffect = 'move';
                target.classList.add('drag-over');
            });
            target.addEventListener('dragleave', function() {
                target.classList.remove('drag-over');
            });
            target.addEventListener('drop', function(e) {
                e.preventDefault();
                target.classList.remove('drag-over');
                var eventId = e.dataTransfer.getData('text/plain');
                var newDate = target.dataset.dropDate;
                var evt = events.find(function(ev) { return ev.id === eventId; });
                if (evt && evt.date !== newDate) {
                    var oldDate = evt.date;
                    evt.date = newDate;
                    var isRec = evt.recurrence && evt.recurrence !== 'none' && evt.occurrence_date;
                    makeApiCall('update', { id: eventId, event: evt, scope: isRec ? 'single' : 'all', occurrence_date: evt.occurrence_date });
                    showToast('Moved to ' + newDate, function() {
                        evt.date = oldDate;
                        makeApiCall('update', { id: eventId, event: evt, scope: isRec ? 'single' : 'all', occurrence_date: evt.occurrence_date });
                        renderAll();
                    });
                    renderAll();
                }
            });
        });
    }

    function setupResizeHandles() {
        document.querySelectorAll('.resize-handle').forEach(function(handle) {
            handle.addEventListener('mousedown', function(e) {
                e.stopPropagation();
                e.preventDefault();
                var card = handle.closest('[data-event-id]');
                if (!card) return;
                var evtId = handle.dataset.resizeId;
                var evt = events.find(function(ev) { return ev.id === evtId; });
                if (!evt) return;
                var startY = e.clientY;
                var origHeight = card.offsetHeight;
                var slotH = isMobile() ? MOBILE_SLOT_HEIGHT : SLOT_HEIGHT;

                function onMove(ev) {
                    var newH = Math.max(slotH / 4, origHeight + (ev.clientY - startY));
                    card.style.height = newH + 'px';
                }
                async function onUp(ev) {
                    document.removeEventListener('mousemove', onMove);
                    document.removeEventListener('mouseup', onUp);
                    var deltaMins = Math.round(((ev.clientY - startY) / slotH) * 60 / 15) * 15;
                    if (deltaMins === 0) { renderAll(); return; }
                    var startMins = window.PlannerLayout ? window.PlannerLayout.timeToMinutes(evt.start_time || '09:00') : 540;
                    var oldEnd = evt.end_time || (String(Math.min(23, Math.floor(startMins / 60) + 1)).padStart(2, '0') + ':' + String(startMins % 60).padStart(2, '0'));
                    var oldEndMins = window.PlannerLayout ? window.PlannerLayout.timeToMinutes(oldEnd) : startMins + 60;
                    var newEndMins = Math.max(startMins + 15, Math.min(23 * 60 + 55, oldEndMins + deltaMins));
                    var newEnd = String(Math.floor(newEndMins / 60)).padStart(2, '0') + ':' + String(newEndMins % 60).padStart(2, '0');
                    evt.end_time = newEnd;
                    var isRec = evt.recurrence && evt.recurrence !== 'none' && evt.occurrence_date;
                    await makeApiCall('update', { id: evtId, event: evt, scope: isRec ? 'single' : 'all', occurrence_date: evt.occurrence_date });
                    renderAll();
                    showToast('Resized to ' + newEnd, async function() {
                        evt.end_time = oldEnd;
                        await makeApiCall('update', { id: evtId, event: evt, scope: isRec ? 'single' : 'all', occurrence_date: evt.occurrence_date });
                        renderAll();
                    });
                }
                document.addEventListener('mousemove', onMove);
                document.addEventListener('mouseup', onUp);
            });
        });
    }

    function setupDragToCreate(grid, slotH) {
        if (isMobile()) return;
        grid.querySelectorAll('.relative[data-drop-date]').forEach(function(col) {
            col.addEventListener('mousedown', function(e) {
                if (e.button !== 0 || e.target.closest('[data-event-id]')) return;
                var rect = col.getBoundingClientRect();
                var startY = e.clientY - rect.top;
                var startMins = Math.max(0, Math.min(23 * 60 + 45, Math.floor((startY / slotH) * 60 / 15) * 15));
                var moved = false;
                var ghost = document.createElement('div');
                ghost.className = 'absolute left-1 right-1 rounded-lg bg-violet-500/30 border border-violet-400 z-30 pointer-events-none';
                ghost.style.top = (startMins / 60 * slotH) + 'px';
                ghost.style.height = (slotH / 2) + 'px';

                function onMove(ev) {
                    var curY = ev.clientY - rect.top;
                    if (Math.abs(curY - startY) > 8) {
                        moved = true;
                        if (!ghost.parentNode) col.appendChild(ghost);
                        var curMins = Math.max(startMins + 15, Math.min(24 * 60, Math.ceil((curY / slotH) * 60 / 15) * 15));
                        ghost.style.height = ((curMins - startMins) / 60 * slotH) + 'px';
                    }
                }
                function onUp(ev) {
                    document.removeEventListener('mousemove', onMove);
                    document.removeEventListener('mouseup', onUp);
                    if (ghost.parentNode) ghost.parentNode.removeChild(ghost);
                    if (!moved) return;
                    var curY = ev.clientY - rect.top;
                    var endMins = Math.max(startMins + 15, Math.min(23 * 60 + 45, Math.ceil((curY / slotH) * 60 / 15) * 15));
                    openAddModal(col.dataset.dropDate, Math.floor(startMins / 60), startMins % 60, Math.floor(endMins / 60), endMins % 60);
                }
                document.addEventListener('mousemove', onMove);
                document.addEventListener('mouseup', onUp);
            });
        });
    }

    async function exportICS() {
        if (window.isDemo) {
            showToast('Export not available in demo mode');
            return;
        }
        var link = document.createElement('a');
        link.href = 'api.php?action=export_ics';
        link.download = 'planner.ics';
        link.click();
    }

    function openImportModal() {
        document.getElementById('importModal').classList.remove('hidden');
        document.getElementById('icsContent').value = '';
        document.getElementById('icsFile').value = '';
        var urlInput = document.getElementById('icsUrl');
        if (urlInput) urlInput.value = '';
        setImportStatus('', false);
        renderLinkedCalendars();
    }

    function closeImportModal() {
        document.getElementById('importModal').classList.add('hidden');
    }

    async function importICS() {
        var content = document.getElementById('icsContent').value.trim();
        var fileInput = document.getElementById('icsFile');
        var fileName = fileInput.files.length > 0 ? fileInput.files[0].name : '';

        if (!content && fileInput.files.length > 0) {
            var reader = new FileReader();
            reader.onload = async function(e) {
                await doImport(e.target.result, fileName ? 'file' : 'paste', fileName);
            };
            reader.readAsText(fileInput.files[0]);
            return;
        }

        if (!content) {
            showToast('Please paste ICS content or select a file');
            return;
        }

        await doImport(content, 'paste', '');
    }

    function relativeTime(stamp) {
        if (!stamp) return 'never';
        var then = new Date(stamp.replace(' ', 'T'));
        if (isNaN(then)) return stamp;
        var mins = Math.round((Date.now() - then.getTime()) / 60000);
        if (mins < 1) return 'just now';
        if (mins < 60) return mins + ' min ago';
        var hours = Math.round(mins / 60);
        if (hours < 24) return hours + (hours === 1 ? ' hour ago' : ' hours ago');
        var days = Math.round(hours / 24);
        return days + (days === 1 ? ' day ago' : ' days ago');
    }

    function renderLinkedCalendars() {
        var section = document.getElementById('linkedCalendarsSection');
        var list = document.getElementById('linkedCalendarsList');
        var feeds = linkedCalendars.filter(function(c) { return !c.app; });
        if (!section || !list) return;
        if (!feeds.length) {
            section.classList.add('hidden');
            list.innerHTML = '';
            return;
        }
        section.classList.remove('hidden');
        list.innerHTML = '';
        feeds.forEach(function(cal) {
            var row = document.createElement('div');
            row.className = 'bg-zinc-800 rounded-2xl px-4 py-3 flex items-center gap-3';

            var text = document.createElement('div');
            text.className = 'min-w-0 flex-1';
            var name = document.createElement('div');
            name.className = 'text-sm truncate';
            name.textContent = cal.label || 'Calendar';
            var meta = document.createElement('div');
            meta.className = 'text-xs truncate ' + (cal.last_error ? 'text-red-400' : 'text-zinc-500');
            // last_error is a server-authored sentence; display_url has had any
            // secret key stripped out of it before it ever left the server.
            meta.textContent = cal.last_error
                ? cal.last_error
                : (cal.event_count || 0) + ' events · refreshed ' + relativeTime(cal.last_sync);
            meta.title = cal.display_url || '';
            text.appendChild(name);
            text.appendChild(meta);

            var refresh = document.createElement('button');
            refresh.className = 'text-xs bg-zinc-700 hover:bg-zinc-600 px-3 py-2 rounded-full transition shrink-0';
            refresh.textContent = 'Refresh';
            refresh.onclick = function() { syncCalendar(cal.id, refresh); };

            var unlink = document.createElement('button');
            unlink.className = 'text-xs text-zinc-400 hover:text-red-400 px-2 py-2 transition shrink-0';
            unlink.textContent = 'Unlink';
            unlink.onclick = function() { unlinkCalendar(cal.id, cal.label); };

            row.appendChild(text);
            row.appendChild(refresh);
            row.appendChild(unlink);
            list.appendChild(row);
        });
    }

    function setImportStatus(message, isError) {
        var status = document.getElementById('importStatus');
        // URL errors carry instructions (which Google link to copy, that a private
        // calendar needs its secret address) and are too long for a 5-second toast.
        status.className = isError ? 'text-sm text-red-400 leading-relaxed' : 'text-sm text-zinc-400';
        status.textContent = message;
    }

    function syncSummary(result) {
        var bits = [];
        if (result.added) bits.push(result.added + ' new');
        if (result.updated) bits.push(result.updated + ' updated');
        if (result.removed) bits.push(result.removed + ' removed');
        return bits.length ? bits.join(', ') : 'no changes';
    }

    async function linkCalendar() {
        var url = document.getElementById('icsUrl').value.trim();
        if (!url) {
            showToast('Please enter a calendar address');
            return;
        }
        if (window.isDemo) {
            showToast('Linking a calendar is not available in demo mode');
            return;
        }
        setImportStatus('Fetching calendar...', false);
        var result = await makeApiCall('link_calendar', { url: url });
        if (result.status === 'success') {
            document.getElementById('icsUrl').value = '';
            setImportStatus('', false);
            showToast((result.new_link ? 'Linked ' : 'Refreshed ') + (result.calendar.label || 'calendar') + ' — ' + syncSummary(result));
            await loadEvents();
            renderLinkedCalendars();
            renderAll();
        } else {
            setImportStatus(result.message || 'Failed to link that calendar', true);
        }
    }

    async function syncCalendar(id, btn) {
        if (btn) { btn.disabled = true; btn.textContent = '...'; }
        setImportStatus('Refreshing...', false);
        var result = await makeApiCall('sync_calendar', { id: id });
        if (btn) { btn.disabled = false; btn.textContent = 'Refresh'; }
        await loadEvents();
        renderLinkedCalendars();
        renderAll();
        if (result.status === 'success') {
            setImportStatus('', false);
            showToast('Refreshed ' + (result.calendar.label || 'calendar') + ' — ' + syncSummary(result));
        } else {
            setImportStatus(result.message || 'Refresh failed', true);
        }
    }

    async function unlinkCalendar(id, label) {
        // A bulk destructive action with no undo path: the events are a cache of a
        // remote calendar and re-linking would re-fetch them, but nothing here can
        // put them back the way the single-event delete toast does. So it asks, and
        // a cancel aborts completely rather than falling through to a second option.
        var cal = linkedCalendars.filter(function(c) { return c.id === id; })[0] || {};
        var count = cal.event_count || 0;
        if (!confirm('Unlink "' + (label || 'this calendar') + '"?\n\nIts ' + count + ' events will be removed from your planner. Linking it again brings them back.')) {
            return;
        }
        var result = await makeApiCall('unlink_calendar', { id: id });
        if (result.status === 'success') {
            await loadEvents();
            renderLinkedCalendars();
            renderAll();
            showToast('Unlinked — ' + result.removed + ' events removed');
        } else {
            setImportStatus(result.message || 'Could not unlink', true);
        }
    }

    async function doImport(content, source, filename) {
        if (window.isDemo) {
            showToast('Import not available in demo mode');
            return;
        }
        var payload = { ics_content: content, import_source: source || 'paste', import_filename: filename || '' };
        var result = await makeApiCall('import_ics', payload);
        if (result.status === 'success') {
            showToast('Imported ' + result.count + ' events');
            closeImportModal();
            await loadEvents();
            renderAll();
        } else {
            showToast(result.message || 'Import failed');
        }
    }

    function openKeyboardHelp() {
        document.getElementById('keyboardHelpModal').classList.remove('hidden');
    }

    function closeKeyboardHelp() {
        document.getElementById('keyboardHelpModal').classList.add('hidden');
    }

    function setupNotifications() {
        if (!('Notification' in window) || window.isDemo) return;
        if (Notification.permission === 'granted') {
            scheduleReminders();
        } else if (Notification.permission === 'default') {
            Notification.requestPermission().then(function(perm) {
                if (perm === 'granted') scheduleReminders();
            });
        }
    }

    function scheduleReminders() {
        notificationTimers.forEach(function(t) { clearTimeout(t); });
        notificationTimers = [];
        if (!('Notification' in window) || Notification.permission !== 'granted') return;
        var now = new Date();
        var REMINDER_MINUTES = 15;
        var REMINDER_MS = REMINDER_MINUTES * 60 * 1000;
        var LOOKAHEAD_MS = 7 * 24 * 60 * 60 * 1000;
        var upcoming = events.filter(function(e) {
            if (e.all_day || !e.start_time || e.completed) return false;
            var remMins = (e.reminder_minutes !== undefined && e.reminder_minutes !== null) ? parseInt(e.reminder_minutes, 10) : (userSettings.default_reminder_minutes !== undefined ? parseInt(userSettings.default_reminder_minutes, 10) : REMINDER_MINUTES);
            if (remMins < 0) return false;
            var h = parseInt(e.start_time.split(':')[0]);
            var m = parseInt(e.start_time.split(':')[1]);
            var parts = e.date.split('-');
            var evtTime = new Date(parseInt(parts[0]), parseInt(parts[1]) - 1, parseInt(parts[2]), h, m);
            var diff = evtTime.getTime() - now.getTime();
            return diff > 0 && diff < LOOKAHEAD_MS;
        });
        upcoming.forEach(function(evt) {
            var remMins = (evt.reminder_minutes !== undefined && evt.reminder_minutes !== null) ? parseInt(evt.reminder_minutes, 10) : (userSettings.default_reminder_minutes !== undefined ? parseInt(userSettings.default_reminder_minutes, 10) : REMINDER_MINUTES);
            var h = parseInt(evt.start_time.split(':')[0]);
            var m = parseInt(evt.start_time.split(':')[1]);
            var parts = evt.date.split('-');
            var evtTime = new Date(parseInt(parts[0]), parseInt(parts[1]) - 1, parseInt(parts[2]), h, m);
            var reminderTime = evtTime.getTime() - (remMins * 60 * 1000);
            var delay = reminderTime - now.getTime();
            if (delay > 0) {
                var timer = setTimeout(function() {
                    new Notification('Planner: ' + evt.title, {
                        body: 'Starting at ' + formatTime(evt.start_time) + (evt.end_time ? ' - ' + formatTime(evt.end_time) : '') + ' on ' + evt.date,
                        icon: 'favicon.svg'
                    });
                }, delay);
                notificationTimers.push(timer);
            } else {
                new Notification('Planner: ' + evt.title, {
                    body: 'Starting at ' + formatTime(evt.start_time) + (evt.end_time ? ' - ' + formatTime(evt.end_time) : '') + ' on ' + evt.date,
                    icon: 'favicon.svg'
                });
            }
        });
    }

    function initSidebarResizer() {
        var resizer = document.getElementById('sidebarResizer');
        var sidebar = document.getElementById('sidebar');
        if (!resizer || !sidebar) return;
        var isResizing = false;

        resizer.addEventListener('mousedown', function(e) {
            isResizing = true;
            resizer.classList.add('active');
            document.body.style.cursor = 'col-resize';
            document.body.style.userSelect = 'none';
        });

        document.addEventListener('mousemove', function(e) {
            if (!isResizing) return;
            var newWidth = window.innerWidth - e.clientX;
            if (newWidth < 240) newWidth = 240;
            if (newWidth > 600) newWidth = 600;
            sidebar.style.width = newWidth + 'px';
            sidebarWidth = newWidth;
        });

        document.addEventListener('mouseup', function() {
            if (isResizing) {
                isResizing = false;
                resizer.classList.remove('active');
                document.body.style.cursor = '';
                document.body.style.userSelect = '';
            }
        });
    }

    window._addAtSlot = function(el) {
        var date = el.dataset.date;
        var hour = parseInt(el.dataset.hour);
        openAddModal(date, hour);
    };

    window._addAtDate = function(date) {
        openAddModal(date);
    };

    window._editEvent = function(id) {
        openEditModal(id);
    };

    window._togglePast = function() {
        var list = document.getElementById('pastEventsList');
        if (list) {
            list.style.display = list.style.display === 'none' ? '' : 'none';
        }
    };

    window._toggleComplete = async function(id) {
        var evt = events.find(function(e) { return e.id === id; });
        if (!evt) return;
        var baseId = evt.recurrence_parent || id;
        var result = await makeApiCall('toggle_complete', { id: baseId, occurrence_date: evt.occurrence_date || evt.date });
        if (result.status === 'success') {
            evt.completed = result.completed;
            renderAll();
        }
    };

    window._toggleCalendarVis = async function(calKey, visible) {
        if (visible) delete hiddenCalendars[calKey];
        else hiddenCalendars[calKey] = true;
        renderAll();
        if (!window.isDemo) {
            if (calKey === 'local') {
                userSettings.local_calendar_visible = visible;
                await makeApiCall('update_settings', { settings: { local_calendar_visible: visible } });
            } else if (calKey.indexOf('app:') === 0) {
                await makeApiCall('update_settings', { settings: { hidden_app_calendars: linkedCalendars.filter(function(c) { return c.app && hiddenCalendars[c.id]; }).map(function(c) { return c.id; }) } });
            } else {
                await makeApiCall('update_calendar', { id: calKey, visible: visible });
            }
        }
    };

    window._miniMonthNav = function(delta) {
        miniMonthDate = new Date(miniMonthDate.getFullYear(), miniMonthDate.getMonth() + delta, 1);
        renderMiniMonth();
    };

    window._jumpToDate = function(dateStr) {
        var parts = dateStr.split('-');
        currentDate = new Date(parseInt(parts[0]), parseInt(parts[1]) - 1, parseInt(parts[2]));
        miniMonthDate = new Date(currentDate.getFullYear(), currentDate.getMonth(), 1);
        renderAll();
    };

    function closeEventPopover() {
        var pop = document.getElementById('eventPopover');
        if (pop) pop.classList.add('hidden');
    }

    window._previewEvent = function(id, mouseEvt) {
        var evt = events.find(function(e) { return e.id === id; });
        if (!evt) return;
        var pop = document.getElementById('eventPopover');
        var color = COLOR_MAP[getEventColorKey(evt)] || COLOR_MAP.violet;
        var timeLabel = evt.all_day ? 'All day' : ((evt.start_time ? formatTime(evt.start_time) : '') + (evt.end_time ? ' \u2013 ' + formatTime(evt.end_time) : ''));
        var meetUrl = window.PlannerLayout ? window.PlannerLayout.extractMeetingUrl(evt.location, evt.description) : null;
        var attendees = Array.isArray(evt.attendees) ? evt.attendees : [];

        var html = '<div class="flex items-start justify-between gap-2 mb-2">' +
            '<div class="flex items-center gap-2 min-w-0">' +
            '<span class="w-3 h-3 rounded-full shrink-0" style="background:' + color.border + '"></span>' +
            '<h4 class="font-semibold text-base truncate" style="color:' + color.text + '">' + escHtml(evt.title) + '</h4></div>' +
            '<button onclick="closeEventPopover()" class="text-zinc-500 hover:text-zinc-200 text-sm px-1">\u2715</button></div>';
        html += '<div class="text-xs text-zinc-400 mb-2">' + evt.date + (evt.end_date ? ' \u2013 ' + evt.end_date : '') + (timeLabel ? ' \u00b7 ' + timeLabel : '') +
            (evt.recurrence && evt.recurrence !== 'none' ? ' \u00b7 \u21bb ' + escHtml(evt.recurrence) : '') + '</div>';
        if (meetUrl) {
            html += '<a href="' + escHtml(meetUrl) + '" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-1.5 px-3 py-1.5 mb-2 rounded-xl bg-emerald-600 hover:bg-emerald-500 text-white text-xs font-medium transition">Join Meeting \u2197</a>';
        }
        if (evt.location) {
            html += '<div class="text-xs text-zinc-300 mb-2 flex items-center justify-between gap-2"><span class="truncate">\ud83d\udccd ' + escHtml(evt.location) + '</span>' +
                '<button onclick="window._openMap(\'' + evt.id + '\')" class="text-violet-400 hover:text-violet-300 shrink-0">Map</button></div>';
        }
        if (evt.description) {
            html += '<div class="text-xs text-zinc-400 mb-2 max-h-24 overflow-y-auto whitespace-pre-wrap">' + escHtml(evt.description) + '</div>';
        }
        if (attendees.length > 0) {
            html += '<div class="flex flex-wrap gap-1 mb-2">' + attendees.map(function(a) {
                var label = typeof a === 'string' ? a : (a.name || a.email || '');
                return '<span class="text-[11px] px-2 py-0.5 rounded-full bg-zinc-800 text-zinc-300">' + escHtml(label) + '</span>';
            }).join('') + '</div>';
        }
        if (evt.readonly) html += '<div class="pt-2 border-t border-zinc-800">' +
            '<a href="' + escHtml(evt.app_url) + '" class="block text-center py-1.5 rounded-xl bg-violet-600 hover:bg-violet-500 text-xs font-medium transition">' + escHtml(evt.app_label) + ' \u2197</a></div>';
        else html += '<div class="flex items-center gap-2 pt-2 border-t border-zinc-800">' +
            '<button onclick="window._toggleComplete(\'' + evt.id + '\');closeEventPopover()" class="flex-1 py-1.5 rounded-xl bg-zinc-800 hover:bg-zinc-700 text-xs font-medium transition">' + (evt.completed ? 'Reopen' : 'Complete') + '</button>' +
            '<button onclick="closeEventPopover();window._editEvent(\'' + evt.id + '\')" class="flex-1 py-1.5 rounded-xl bg-violet-600 hover:bg-violet-500 text-xs font-medium transition">Edit</button>' +
            '<button onclick="closeEventPopover();window._quickDelete(\'' + evt.id + '\')" class="py-1.5 px-3 rounded-xl border border-red-800 text-red-400 hover:bg-red-900/30 text-xs transition">Delete</button>' +
            '</div>';

        pop.innerHTML = html;
        pop.classList.remove('hidden');

        if (mouseEvt && !isMobile()) {
            var left = Math.min(window.innerWidth - 336, Math.max(12, mouseEvt.clientX + 10));
            var top = Math.min(window.innerHeight - pop.offsetHeight - 12, Math.max(12, mouseEvt.clientY + 10));
            pop.style.left = left + 'px';
            pop.style.top = top + 'px';
            pop.style.transform = '';
        } else {
            pop.style.left = '50%';
            pop.style.top = '50%';
            pop.style.transform = 'translate(-50%, -50%)';
        }
    };

    async function openSettingsModal() {
        document.getElementById('settingSecondaryTz').value = userSettings.secondary_timezone || '';
        document.getElementById('settingDefaultReminder').value = userSettings.default_reminder_minutes !== undefined ? String(userSettings.default_reminder_minutes) : '15';
        document.getElementById('settingGotifyEnabled').checked = !!userSettings.gotify_enabled;
        // Only the server owner's phone can be reached, so nobody else is offered the switch.
        document.getElementById('settingPushRow').classList.toggle('hidden', !userSettings.push_available);
        document.getElementById('settingsModal').classList.remove('hidden');
        if (!window.isDemo) {
            var res = await makeApiCall('get_feed_token', {});
            if (res.status === 'success' && res.token) {
                var baseUrl = window.location.origin + window.location.pathname.replace(/\/[^/]*$/, '/') + 'api.php?action=feed&token=' + res.token;
                document.getElementById('settingFeedUrl').value = baseUrl;
            }
        } else {
            document.getElementById('settingFeedUrl').value = 'Available when logged in';
        }
    }
    function closeSettingsModal() { document.getElementById('settingsModal').classList.add('hidden'); }
    function copyFeedUrl() {
        var inp = document.getElementById('settingFeedUrl');
        inp.select();
        navigator.clipboard && navigator.clipboard.writeText(inp.value);
        showToast('Feed URL copied');
    }
    async function rotateFeedToken() {
        if (window.isDemo) return;
        var res = await makeApiCall('rotate_feed_token', {});
        if (res.status === 'success' && res.token) {
            document.getElementById('settingFeedUrl').value = window.location.origin + window.location.pathname.replace(/\/[^/]*$/, '/') + 'api.php?action=feed&token=' + res.token;
            showToast('Feed token rotated');
        }
    }
    async function saveSettings() {
        var payload = {
            secondary_timezone: document.getElementById('settingSecondaryTz').value,
            default_reminder_minutes: parseInt(document.getElementById('settingDefaultReminder').value, 10),
            gotify_enabled: document.getElementById('settingGotifyEnabled').checked
        };
        if (!window.isDemo) {
            var res = await makeApiCall('update_settings', { settings: payload });
            if (res.status === 'success') userSettings = res.settings || payload;
        } else {
            userSettings = Object.assign({}, userSettings, payload);
        }
        closeSettingsModal();
        renderAll();
        scheduleReminders();
        showToast('Settings saved');
    }

    function openCommandPalette() {
        var modal = document.getElementById('commandPaletteModal');
        modal.classList.remove('hidden');
        var inp = document.getElementById('commandPaletteInput');
        inp.value = '';
        renderCommandPalette();
        setTimeout(function() { inp.focus(); }, 50);
    }
    function closeCommandPalette() { document.getElementById('commandPaletteModal').classList.add('hidden'); }
    function renderCommandPalette() {
        var q = (document.getElementById('commandPaletteInput').value || '').toLowerCase().trim();
        var listEl = document.getElementById('commandPaletteList');
        var actions = [
            { label: '+ New Event', run: function() { closeCommandPalette(); openAddModal(); } },
            { label: 'Go to Today', run: function() { closeCommandPalette(); goToday(); } },
            { label: 'Switch to Day View', run: function() { closeCommandPalette(); setView('day'); } },
            { label: 'Switch to Week View', run: function() { closeCommandPalette(); setView('week'); } },
            { label: 'Switch to Month View', run: function() { closeCommandPalette(); setView('month'); } },
            { label: 'Switch to Agenda View', run: function() { closeCommandPalette(); setView('agenda'); } },
            { label: 'Period & Fertility Tracker', run: function() { closeCommandPalette(); openPeriodModal(); } },
            { label: 'Open Settings & Feeds', run: function() { closeCommandPalette(); openSettingsModal(); } },
            { label: 'Import / Link Calendar', run: function() { closeCommandPalette(); openImportModal(); } }
        ];
        var matchedActions = actions.filter(function(a) { return !q || a.label.toLowerCase().indexOf(q) !== -1; });
        var matchedEvents = q ? events.filter(function(e) {
            return (e.title || '').toLowerCase().indexOf(q) !== -1 || (e.location || '').toLowerCase().indexOf(q) !== -1;
        }).slice(0, 8) : [];

        window._cmdPaletteItems = [];
        var html = '';
        matchedActions.forEach(function(a) {
            var idx = window._cmdPaletteItems.push(a.run) - 1;
            html += '<button onclick="window._cmdPaletteItems[' + idx + ']()" class="w-full text-left px-3 py-2 rounded-xl hover:bg-zinc-800 text-sm text-zinc-200 transition">' + escHtml(a.label) + '</button>';
        });
        matchedEvents.forEach(function(e) {
            var idx = window._cmdPaletteItems.push(function() {
                closeCommandPalette();
                window._jumpToDate(e.date);
                window._editEvent(e.id);
            }) - 1;
            html += '<button onclick="window._cmdPaletteItems[' + idx + ']()" class="w-full text-left px-3 py-2 rounded-xl hover:bg-zinc-800 text-sm text-zinc-300 flex justify-between transition">' +
                '<span class="truncate">' + TYPE_ICONS[e.type] + ' ' + escHtml(e.title) + '</span>' +
                '<span class="text-xs text-zinc-500 ml-2 shrink-0">' + e.date + '</span></button>';
        });
        listEl.innerHTML = html || '<div class="text-xs text-zinc-500 p-4 text-center">No matches</div>';
    }

    // Opening a map from an event card. The id is looked up here rather than
    // interpolating the address into an inline handler, where escaping is not
    // sufficient — the HTML parser decodes entities before the JS is parsed.
    window._openMap = function(id) {
        var evt = events.find(function(e) { return e.id === id; });
        if (evt) openMap(evt.location);
    };

    window._quickDelete = async function(id) {
        var evt = events.find(function(e) { return e.id === id; });
        if (!evt) return;
        var deletedEvent = Object.assign({}, evt);
        await makeApiCall('delete', { id: id });
        events = events.filter(function(e) { return e.id !== id; });
        renderAll();
        showToast('Event deleted', function() {
            events.push(deletedEvent);
            makeApiCall('add', { event: deletedEvent });
            renderAll();
        });
    };

    window.addView = setView;
    window.navPrev = navPrev;
    window.navNext = navNext;
    window.goToday = goToday;
    window.openAddModal = openAddModal;
    window.closeModal = closeModal;
    window.pickColor = pickColor;
    window.saveEvent = saveEvent;
    window.deleteEvent = deleteEvent;
    window.setView = setView;
    window.toggleFilter = toggleFilter;
    window.handleSearch = handleSearch;
    window.exportICS = exportICS;
    window.openImportModal = openImportModal;
    window.closeImportModal = closeImportModal;
    window.importICS = importICS;
    window.linkCalendar = linkCalendar;
    window.openKeyboardHelp = openKeyboardHelp;
    window.closeKeyboardHelp = closeKeyboardHelp;
    window.toggleMobileSidebar = toggleMobileSidebar;
    window.toggleAllDay = toggleAllDay;
    window.openMapForField = openMapForField;
    window.toggleByday = toggleByday;
    window.openManageModal = openManageModal;
    window.closeManageModal = closeManageModal;
    window.manageSelectAll = manageSelectAll;
    window.manageSelectNone = manageSelectNone;
    window.manageFilter = manageFilter;
    window.closeEventPopover = closeEventPopover;
    window.closeScopeModal = closeScopeModal;
    window.openSettingsModal = openSettingsModal;
    window.closeSettingsModal = closeSettingsModal;
    window.saveSettings = saveSettings;
    window.copyFeedUrl = copyFeedUrl;
    window.rotateFeedToken = rotateFeedToken;
    window.openCommandPalette = openCommandPalette;
    window.closeCommandPalette = closeCommandPalette;
    window.renderCommandPalette = renderCommandPalette;
    window.manageDeleteSelected = manageDeleteSelected;
    window.manageToggleCheck = manageToggleCheck;

    document.addEventListener('click', function(e) {
        var pop = document.getElementById('eventPopover');
        if (pop && !pop.classList.contains('hidden') && !pop.contains(e.target) && !e.target.closest('[data-event-id]')) {
            closeEventPopover();
        }
    });

    document.addEventListener('keydown', function(e) {
        if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k') {
            e.preventDefault();
            openCommandPalette();
            return;
        }
        if (e.target.tagName === 'INPUT' || e.target.tagName === 'TEXTAREA' || e.target.tagName === 'SELECT') {
            if (e.key === 'Escape') { closeModal(); closeCommandPalette(); closeSettingsModal(); closePeriodModal(); }
            return;
        }

        var eventModal = document.getElementById('eventModal');
        var importModal = document.getElementById('importModal');
        var kbModal = document.getElementById('keyboardHelpModal');
        var settingsModal = document.getElementById('settingsModal');
        var cmdModal = document.getElementById('commandPaletteModal');
        var periodModal = document.getElementById('periodModal');

        if (e.key === 'Escape') {
            closeEventPopover();
            closeScopeModal();
            if (!cmdModal.classList.contains('hidden')) closeCommandPalette();
            else if (!settingsModal.classList.contains('hidden')) closeSettingsModal();
            else if (!periodModal.classList.contains('hidden')) closePeriodModal();
            else if (!eventModal.classList.contains('hidden')) closeModal();
            else if (!importModal.classList.contains('hidden')) closeImportModal();
            else if (!kbModal.classList.contains('hidden')) closeKeyboardHelp();
            else if (!document.getElementById('manageModal').classList.contains('hidden')) closeManageModal();
            return;
        }

        if (!eventModal.classList.contains('hidden') || !importModal.classList.contains('hidden') || !kbModal.classList.contains('hidden') || !document.getElementById('manageModal').classList.contains('hidden') || !settingsModal.classList.contains('hidden') || !cmdModal.classList.contains('hidden') || !periodModal.classList.contains('hidden')) return;

        switch(e.key) {
            case 'n': case 'N': openAddModal(); e.preventDefault(); break;
            case 't': case 'T': goToday(); e.preventDefault(); break;
            case 'ArrowLeft': navPrev(); e.preventDefault(); break;
            case 'ArrowRight': navNext(); e.preventDefault(); break;
            case 'd': case 'D': setView('day'); e.preventDefault(); break;
            case 'w': case 'W': setView('week'); e.preventDefault(); break;
            case 'm': case 'M': setView('month'); e.preventDefault(); break;
            case 'a': case 'A': setView('agenda'); e.preventDefault(); break;
            case 'p': case 'P':
                if (e.ctrlKey || e.metaKey) break; // leave print alone
                openPeriodModal(); e.preventDefault(); break;
            case '/': document.getElementById('searchInput').focus(); e.preventDefault(); break;
        }
    });

    document.getElementById('eventModal').addEventListener('click', function(e) {
        if (e.target === this) closeModal();
    });
    document.getElementById('importModal').addEventListener('click', function(e) {
        if (e.target === this) closeImportModal();
    });
    document.getElementById('keyboardHelpModal').addEventListener('click', function(e) {
        if (e.target === this) closeKeyboardHelp();
    });
    document.getElementById('manageModal').addEventListener('click', function(e) {
        if (e.target === this) closeManageModal();
    });

    var manageFilterType = 'all';
    var manageSelectedIds = {};
    var manageFilterSource = null;

    function openManageModal() {
        manageFilterType = 'all';
        manageSelectedIds = {};
        renderManageList();
        document.getElementById('manageModal').classList.remove('hidden');
    }

    function closeManageModal() {
        document.getElementById('manageModal').classList.add('hidden');
    }

    function manageFilter(type) {
        manageFilterType = type;
        manageSelectedIds = {};
        document.querySelectorAll('#manageFilterBar button').forEach(function(btn) {
            var isActive = btn.dataset.mfilter === type;
            btn.className = 'text-xs px-2.5 py-1 rounded-full transition ' + (isActive ? 'bg-zinc-700 text-white' : 'bg-zinc-800 text-zinc-400');
        });
        renderManageList();
    }

    function renderManageList() {
        var list = document.getElementById('manageList');
        var filtered = events.slice();
        filtered = filtered.filter(function(e) { return !e.readonly; });
        if (manageFilterType === 'imported') {
            filtered = filtered.filter(function(e) { return !!e.import_source || !!e.import_uid; });
        } else if (manageFilterType !== 'all') {
            filtered = filtered.filter(function(e) { return e.type === manageFilterType; });
        }
        filtered.sort(function(a,b) { return a.date.localeCompare(b.date) || (a.start_time||'').localeCompare(b.start_time||''); });

        if (filtered.length === 0) {
            list.innerHTML = '<div class="text-center text-zinc-500 py-8">No events found</div>';
            updateManageCount();
            return;
        }

        var groups = {};
        filtered.forEach(function(e) {
            var source = e.import_source || 'Manual';
            var srcShort = source.length > 40 ? source.substring(0, 37) + '...' : source;
            if (!groups[srcShort]) groups[srcShort] = [];
            groups[srcShort].push(e);
        });

        var html = '';
        for (var src in groups) {
            if (manageFilterType === 'imported' || Object.keys(groups).length > 1) {
                html += '<div class="text-xs font-semibold text-zinc-500 uppercase tracking-wider mt-3 mb-1">' + escHtml(src) + '</div>';
            }
            groups[src].forEach(function(evt) {
                var color = COLOR_MAP[evt.color || TYPE_COLORS[evt.type]] || COLOR_MAP.violet;
                var checked = manageSelectedIds[evt.id] ? 'checked' : '';
                var dateLabel = evt.end_date ? evt.date + ' \u2013 ' + evt.end_date : evt.date;
                var timeLabel2 = evt.all_day ? 'All day' : (evt.start_time ? formatTime(evt.start_time) : '');
                html += '<label class="flex items-center gap-3 p-2 rounded-lg hover:bg-zinc-800 cursor-pointer' + (manageSelectedIds[evt.id] ? ' bg-zinc-800/50' : '') + '">' +
                    '<input type="checkbox" class="w-4 h-4 accent-violet-500 shrink-0" data-manage-id="' + evt.id + '" ' + checked + ' onchange="window.manageToggleCheck(\'' + evt.id + '\')">' +
                    '<div class="w-2 h-2 rounded-full shrink-0" style="background:' + color.border + '"></div>' +
                    '<div class="min-w-0 flex-1">' +
                    '<div class="text-sm truncate">' + TYPE_ICONS[evt.type] + ' ' + escHtml(evt.title) + (evt.completed ? ' ✓' : '') + (evt.recurrence && evt.recurrence !== 'none' ? ' ↻' : '') + '</div>' +
                    '<div class="text-xs text-zinc-500">' + dateLabel + (timeLabel2 ? ' \u00b7 ' + timeLabel2 : '') + '</div>' +
                    '</div></label>';
            });
        }
        list.innerHTML = html;
        updateManageCount();
    }

    function manageToggleCheck(id) {
        if (manageSelectedIds[id]) {
            delete manageSelectedIds[id];
        } else {
            manageSelectedIds[id] = true;
        }
        updateManageCount();
    }

    function manageSelectAll() {
        var filtered = events.slice();
        if (manageFilterType === 'imported') {
            filtered = filtered.filter(function(e) { return !!e.import_source || !!e.import_uid; });
        } else if (manageFilterType !== 'all') {
            filtered = filtered.filter(function(e) { return e.type === manageFilterType; });
        }
        filtered.forEach(function(e) { manageSelectedIds[e.id] = true; });
        renderManageList();
    }

    function manageSelectNone() {
        manageSelectedIds = {};
        renderManageList();
    }

    function updateManageCount() {
        var count = Object.keys(manageSelectedIds).length;
        document.getElementById('manageSelectedCount').textContent = count + ' selected';
        var btn = document.getElementById('manageDeleteBtn');
        if (count > 0) {
            btn.disabled = false;
            btn.classList.remove('opacity-50', 'cursor-not-allowed');
        } else {
            btn.disabled = true;
            btn.classList.add('opacity-50', 'cursor-not-allowed');
        }
    }

    async function manageDeleteSelected() {
        var ids = Object.keys(manageSelectedIds);
        if (ids.length === 0) return;
        var count = ids.length;
        var deletedEvents = events.filter(function(e) { return manageSelectedIds[e.id]; });

        if (window.isDemo) {
            events = events.filter(function(e) { return !manageSelectedIds[e.id]; });
            manageSelectedIds = {};
            renderManageList();
            renderAll();
            showToast('Deleted ' + count + ' events', function() {
                deletedEvents.forEach(function(e) { events.push(e); });
                renderManageList();
                renderAll();
            });
            return;
        }

        var result = await makeApiCall('delete_selected', { ids: ids });
        if (result.status === 'success') {
            events = events.filter(function(e) { return !manageSelectedIds[e.id]; });
            manageSelectedIds = {};
            renderManageList();
            renderAll();
            showToast('Deleted ' + (result.deleted || count) + ' events', function() {
                deletedEvents.forEach(function(e) { events.push(e); });
                makeApiCall('add', { event: null });
                for (var i = 0; i < deletedEvents.length; i++) {
                    makeApiCall('add', { event: deletedEvents[i] });
                }
                renderManageList();
                renderAll();
            });
        } else {
            showToast(result.message || 'Delete failed');
        }
    }

    document.getElementById('eventRecurrence').addEventListener('change', function() {
        toggleRecurrenceEnd(this.value);
    });

    // ---- Period & fertility tracker. The rules live in js/period.js. ----

    function emptyPeriodState() {
        return { periods: [], settings: { cycle_length: 28, period_length: 5, show_on_calendar: true } };
    }

    function updatePeriodPrediction() {
        periodPrediction = window.PlannerPeriod
            ? window.PlannerPeriod.predict(periodState.periods, periodState.settings, formatDate(new Date()))
            : null;
    }

    function periodInfo(dateStr) {
        return periodPrediction ? window.PlannerPeriod.dayInfo(periodState.periods, periodPrediction, dateStr) : null;
    }

    function periodMarkList(info) {
        var list = [];
        if (!info) return list;
        var p = info.period;
        if (p) {
            list.push({
                cls: p.kind === 'logged' ? 'pm-period' : 'pm-guess',
                color: '#e11d48',
                long: p.kind === 'predicted' ? 'Period expected' : 'Period day ' + p.day,
                short: 'Per'
            });
        }
        var f = info.fertility;
        if (f) {
            var look = {
                ovulation: { cls: 'pm-ovulation', color: '#22d3ee', long: 'Ovulation (est.)', short: 'Ovu' },
                fertile: { cls: 'pm-fertile', color: '#0e7490', long: 'Fertile', short: 'Fert' },
                low: { cls: 'pm-low', color: '#65a30d', long: 'Lower chance', short: 'Low' }
            }[f.kind];
            if (f.predicted) look.cls += ' pm-future';
            list.push(look);
        }
        return list;
    }

    function periodMarks(dateStr) {
        if (!periodState.settings.show_on_calendar) return '';
        return periodMarkList(periodInfo(dateStr)).map(function(m) {
            return '<span class="pm ' + m.cls + '" title="' + m.long + '"><span class="pm-long">' + m.long + '</span><span class="pm-short">' + m.short + '</span></span>';
        }).join('');
    }

    function periodMiniMark(dateStr) {
        if (!periodState.settings.show_on_calendar) return null;
        var list = periodMarkList(periodInfo(dateStr));
        if (!list.length) return null;
        return { color: list[0].color, title: list.map(function(m) { return m.long; }).join(', ') };
    }

    function prettyDate(dateStr) {
        var p = dateStr.split('-');
        var d = new Date(+p[0], +p[1] - 1, +p[2]);
        var year = d.getFullYear() === new Date().getFullYear() ? '' : ' ' + d.getFullYear();
        return DAY_NAMES[(d.getDay() + 6) % 7] + ' ' + d.getDate() + ' ' + MONTH_NAMES[d.getMonth()].slice(0, 3) + year;
    }

    function dayCount(n) { return n + (n === 1 ? ' day' : ' days'); }

    function periodStatusText(pr) {
        var s = pr.status;
        if (s.state === 'period') {
            return 'Period day ' + s.day + (pr.current.estimated ? ', ends about ' : ', last day ') + prettyDate(pr.current.end);
        }
        if (s.state === 'waiting') return 'Next period in ' + dayCount(s.days);
        if (s.state === 'due') return 'Period expected today';
        return 'Period is ' + dayCount(s.days) + ' later than expected';
    }

    function periodTodayFertility() {
        var info = periodInfo(formatDate(new Date()));
        var kind = info && info.fertility ? info.fertility.kind : 'unknown';
        return {
            ovulation: { cls: 'pm-ovulation', text: 'Today: estimated ovulation, high chance of pregnancy' },
            fertile: { cls: 'pm-fertile', text: 'Today: fertile window, high chance of pregnancy' },
            low: { cls: 'pm-low', text: 'Today: lower chance of pregnancy, not zero' },
            unknown: { cls: 'pm-unknown', text: 'Today: chance unknown, do not count on it' }
        }[kind];
    }

    // The next estimated ovulation from today on, with its fertile window.
    function periodNextOvulation(pr) {
        var today = formatDate(new Date());
        return pr.cycles.find(function(c) { return c.kind !== 'past' && c.ovulation >= today; }) || null;
    }

    function periodBlockerText(b) {
        if (!b) return '';
        if (b.reason === 'history') {
            return 'Lower-chance days need ' + b.need + ' complete cycles (' + (b.need + 1) + ' logged first days). You have ' + b.have + '.';
        }
        if (b.reason === 'gap') {
            return 'Lower-chance days are hidden: two logged first days are ' + b.days + ' days apart. Add any period that is missing.';
        }
        if (b.reason === 'range') {
            return 'Lower-chance days are hidden: a recent cycle was ' + b.days + ' days, outside the ' + b.min + '\u2013' + b.max + ' days this method works with.';
        }
        if (b.reason === 'irregular') {
            return 'Lower-chance days are hidden: your cycles differ by ' + b.spread + ' days, too irregular to estimate them.';
        }
        return 'Lower-chance days are hidden because the period is due or late. Log it when it starts; if it stays late, a pregnancy test can tell you why.';
    }

    function periodSummaryHtml(pr, compact) {
        if (!pr) {
            return '<p class="text-sm text-zinc-500">Log the first day of a period to see predictions.</p>';
        }
        var today = periodTodayFertility();
        var ovu = periodNextOvulation(pr);
        var row = function(label, value) {
            return '<div class="flex justify-between gap-3 text-xs py-0.5"><span class="text-zinc-500">' + label + '</span><span class="text-zinc-200 text-right">' + value + '</span></div>';
        };
        var range = function(from, to) { return prettyDate(from) + ' \u2013 ' + prettyDate(to); };
        var html = '<div class="text-sm font-medium text-zinc-100 mb-1">' + periodStatusText(pr) + '</div>' +
            '<span class="pm ' + today.cls + '" style="white-space:normal">' + today.text + '</span>' +
            row('Next period', range(pr.next.start, pr.next.end));
        // The sidebar card stays short so the events under it keep their room.
        if (ovu && !compact) html += row('Ovulation (est.)', prettyDate(ovu.ovulation));
        if (ovu) html += row('Fertile', range(ovu.fertileFrom, ovu.fertileTo));
        if (!compact) {
            html += row('Cycle length', dayCount(pr.cycleLength) + (pr.cyclesUsed ? ' (from your history)' : ' (setting)')) +
                row('Period length', dayCount(pr.periodLength) + (pr.lengthsUsed ? ' (from your history)' : ' (setting)'));
            if (pr.lowBlocker) html += '<p class="text-xs text-zinc-400 mt-2">' + periodBlockerText(pr.lowBlocker) + '</p>';
        }
        return html;
    }

    function renderPeriodCard() {
        var html = '<div class="flex items-center justify-between mb-1.5">' +
            '<span class="text-[11px] font-semibold text-zinc-500 uppercase tracking-wider">Period &amp; fertility</span>' +
            '<button onclick="openPeriodModal()" class="text-xs bg-zinc-800 hover:bg-zinc-700 px-2.5 py-1 rounded-full transition">' + (periodPrediction ? 'Open' : 'Log') + '</button></div>' +
            (periodState.settings.show_on_calendar
                ? periodSummaryHtml(periodPrediction, true)
                : '<p class="text-xs text-zinc-500">Hidden. Press Open to see it.</p>');
        ['periodCard', 'mobilePeriodCard'].forEach(function(id) {
            var el = document.getElementById(id);
            if (el) el.innerHTML = html;
        });
    }

    function renderPeriodModal() {
        var pr = periodPrediction;
        document.getElementById('periodSummary').innerHTML = periodSummaryHtml(pr, false);

        var upcoming = '';
        if (pr) {
            upcoming = '<h4 class="text-sm font-semibold text-zinc-200 mb-1">Coming periods</h4>';
            var today = formatDate(new Date());
            pr.upcoming.filter(function(u) { return u.end >= today; }).slice(0, 4).forEach(function(u) {
                upcoming += '<div class="text-sm text-zinc-400 py-0.5">' + prettyDate(u.start) + ' – ' + prettyDate(u.end) + '</div>';
            });
        }
        document.getElementById('periodUpcoming').innerHTML = upcoming;

        var list = periodState.periods;
        var history = list.length ? '<h4 class="text-sm font-semibold text-zinc-200 mb-1">History</h4>' : '';
        for (var i = list.length - 1; i >= 0; i--) {
            var p = list[i];
            var gap = i > 0 ? window.PlannerPeriod.toDay(p.start) - window.PlannerPeriod.toDay(list[i - 1].start) : null;
            history += '<div class="flex items-center gap-2 py-1.5 border-b border-zinc-800">' +
                '<div class="flex-1 min-w-0"><div class="text-sm text-zinc-200">' + prettyDate(p.start) + (p.end ? ' – ' + prettyDate(p.end) : '') + '</div>' +
                '<div class="text-xs text-zinc-500">' + (p.end ? '' : 'Last day not logged') + (!p.end && gap ? ' · ' : '') + (gap ? dayCount(gap) + ' after the previous one' : '') + '</div></div>' +
                '<button data-period-edit="' + escHtml(p.start) + '" class="text-xs px-2.5 py-1 rounded-full bg-zinc-800 hover:bg-zinc-700">Edit</button>' +
                '<button data-period-delete="' + escHtml(p.start) + '" class="text-xs px-2.5 py-1 rounded-full border border-red-800 text-red-400 hover:bg-red-900/30">Delete</button>' +
                '</div>';
        }
        document.getElementById('periodHistory').innerHTML = history;
    }

    function setPeriodError(message) {
        var el = document.getElementById('periodError');
        el.textContent = message || '';
        el.classList.toggle('hidden', !message);
    }

    function resetPeriodForm() {
        periodEditing = null;
        var today = formatDate(new Date());
        var start = document.getElementById('periodStart');
        var end = document.getElementById('periodEnd');
        start.max = end.max = today;
        start.value = today;
        end.value = '';
        document.getElementById('periodFormTitle').textContent = 'Log a period';
        document.getElementById('periodCancelEdit').classList.add('hidden');
        setPeriodError('');
    }

    function editPeriod(startDate) {
        var p = periodState.periods.find(function(x) { return x.start === startDate; });
        if (!p) return;
        resetPeriodForm();
        periodEditing = p.start;
        document.getElementById('periodStart').value = p.start;
        document.getElementById('periodEnd').value = p.end || '';
        document.getElementById('periodFormTitle').textContent = 'Edit period';
        document.getElementById('periodCancelEdit').classList.remove('hidden');
        document.getElementById('periodStart').scrollIntoView({ block: 'center' });
    }

    function openPeriodModal() {
        if (!document.getElementById('mobileSidebar').classList.contains('translate-x-full')) toggleMobileSidebar();
        closeEventPopover();
        updatePeriodPrediction();
        resetPeriodForm();
        var s = periodState.settings;
        document.getElementById('periodCycleLength').value = s.cycle_length;
        document.getElementById('periodPeriodLength').value = s.period_length;
        document.getElementById('periodShow').checked = !!s.show_on_calendar;
        renderPeriodModal();
        document.getElementById('periodModal').classList.remove('hidden');
    }

    function closePeriodModal() {
        document.getElementById('periodModal').classList.add('hidden');
    }

    // Returns true once the change is stored and drawn.
    async function periodRequest(action, payload) {
        var result;
        if (window.isDemo) {
            // Nothing is stored in demo mode; the server's validation is not repeated here.
            var next = JSON.parse(JSON.stringify(periodState));
            if (action === 'period_settings') {
                Object.assign(next.settings, payload.settings);
            } else {
                var drop = action === 'period_delete' ? payload.start : (payload.original_start || payload.start);
                next.periods = next.periods.filter(function(p) { return p.start !== drop; });
                if (action === 'period_save') next.periods.push({ start: payload.start, end: payload.end || null });
                next.periods = window.PlannerPeriod.sortPeriods(next.periods);
            }
            result = { status: 'success', period: next };
        } else {
            try {
                result = await makeApiCall(action, payload);
            } catch (e) {
                result = { status: 'error', message: 'Could not save. Check the connection and reload.' };
            }
        }
        if (result.status !== 'success') {
            setPeriodError(result.message || 'Could not save.');
            showToast(result.message || 'Could not save.');
            return false;
        }
        periodState = result.period;
        renderAll();
        renderPeriodModal();
        return true;
    }

    async function savePeriod() {
        var start = document.getElementById('periodStart').value;
        if (!start) { setPeriodError('Enter the first day of the period.'); return; }
        var ok = await periodRequest('period_save', {
            start: start,
            end: document.getElementById('periodEnd').value,
            original_start: periodEditing || ''
        });
        if (ok) { resetPeriodForm(); showToast('Period saved'); }
    }

    async function deletePeriod(startDate) {
        if (!confirm('Delete the period starting ' + prettyDate(startDate) + '?')) return;
        if (await periodRequest('period_delete', { start: startDate })) resetPeriodForm();
    }

    async function savePeriodSettings() {
        var ok = await periodRequest('period_settings', { settings: {
            cycle_length: Number(document.getElementById('periodCycleLength').value),
            period_length: Number(document.getElementById('periodPeriodLength').value),
            show_on_calendar: document.getElementById('periodShow').checked
        } });
        if (ok) { setPeriodError(''); showToast('Settings saved'); }
    }

    document.getElementById('periodHistory').addEventListener('click', function(e) {
        var btn = e.target.closest('button');
        if (!btn) return;
        if (btn.dataset.periodEdit) editPeriod(btn.dataset.periodEdit);
        else if (btn.dataset.periodDelete) deletePeriod(btn.dataset.periodDelete);
    });
    document.getElementById('periodModal').addEventListener('click', function(e) {
        if (e.target === this) closePeriodModal();
    });

    // A tab or installed app left open overnight must not keep yesterday's status.
    var drawnDay = formatDate(new Date());
    document.addEventListener('visibilitychange', function() {
        var day = formatDate(new Date());
        if (document.hidden || day === drawnDay) return;
        drawnDay = day;
        renderAll();
    });

    window.openPeriodModal = openPeriodModal;
    window.closePeriodModal = closePeriodModal;
    window.resetPeriodForm = resetPeriodForm;
    window.savePeriod = savePeriod;
    window.savePeriodSettings = savePeriodSettings;

    async function init() {
        initTimeSelects();
        // /planner/?date=YYYY-MM-DD opens on that day's week (links from the search across apps)
        var linked = /^(\d{4})-(\d\d)-(\d\d)$/.exec(new URLSearchParams(location.search).get('date') || '');
        if (linked) {
            currentDate = new Date(+linked[1], +linked[2] - 1, +linked[3]);
            miniMonthDate = new Date(currentDate.getFullYear(), currentDate.getMonth(), 1);
        }
        await loadEvents();
        setView('week');
        setupNotifications();
        initSidebarResizer();
        initMobileGestures();
        window.addEventListener('resize', function() { renderAll(); });
    }

    function initMobileGestures() {
        var grid = document.getElementById('weekGrid');
        var touchStartX = 0;
        var touchStartY = 0;
        grid.addEventListener('touchstart', function(e) {
            touchStartX = e.touches[0].clientX;
            touchStartY = e.touches[0].clientY;
        }, { passive: true });
        grid.addEventListener('touchend', function(e) {
            if (!isMobile() || currentView !== 'week') return;
            var dx = e.changedTouches[0].clientX - touchStartX;
            var dy = e.changedTouches[0].clientY - touchStartY;
            if (Math.abs(dx) > 60 && Math.abs(dx) > Math.abs(dy) * 1.5) {
                if (dx < 0) navNext();
                else navPrev();
            }
        }, { passive: true });
    }

    init();
})();
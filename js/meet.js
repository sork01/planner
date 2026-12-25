// Asking for a time, and reading the answers.
(async function() {
    'use strict';
    const $ = id => document.getElementById(id);
    const el = (tag, cls, ...kids) => { const e = document.createElement(tag); if (cls) e.className = cls; e.append(...kids.filter(k => k !== null)); return e; };
    const button = (text, run, cls) => { const b = el('button', cls, text); b.type = 'button'; b.addEventListener('click', run); return b; };
    let events = [], options = [], polls = [];

    async function call(action, body = {}) {
        const r = await fetch('poll.php?action=' + action, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': document.querySelector('meta[name=csrf-token]').content }, body: JSON.stringify(body) });
        const d = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(d.error || 'No answer from the server. Try again');
        return d;
    }

    let hush;
    function toast(text) { $('toast').textContent = text; clearTimeout(hush); hush = setTimeout(() => { $('toast').textContent = ''; }, 4500); }
    const leaf = s => el('div', 'leaf', el('i', '', s.month), el('b', '', s.day));
    const length = () => Number($('length').value);
    const same = (a, b) => a.day === b.day && a.at === b.at;

    // ---- asking

    function drawTimes() {
        options.sort((a, b) => (a.at || moment(a.day, '00:00')) - (b.at || moment(b.day, '00:00')));
        $('times').replaceChildren(...options.map(o => {
            const s = shown(o), busy = clashes(events, o), timed = busy.filter(c => c.time);
            const said = busy.map(c => (c.time ? `${c.title} ${c.time}` : c.title)).join(', ');
            const drop = button('Remove', () => { options = options.filter(x => x !== o); drawTimes(); });
            drop.setAttribute('aria-label', `Remove ${s.date} ${s.time}`);
            return el('li', '', leaf(s), el('div', '', el('strong', '', `${s.weekday} ${o.day ? '' : s.time}`), el('p', timed.length ? 'busy' : '', timed.length ? `You have ${said}` : busy.length ? `That day: ${said}` : 'You are free')), drop);
        }));
    }

    function add(list) {
        const fresh = list.filter(o => !options.some(x => same(x, o)));
        options = options.concat(fresh).slice(0, 20);
        $('wrong').textContent = '';
        drawTimes();
        return fresh.length;
    }

    $('find').addEventListener('click', e => {
        const when = e.target.dataset.when;
        if (!when) return;
        const taken = options.map(o => shown(o).date), free = freeTimes(events, when, length(), new Date(), 20).filter(o => !taken.includes(shown(o).date)).slice(0, 3);
        if (!add(free)) toast('Nothing more is free in the next three weeks');
    });

    // The length is the same for every time; whole days and hours do not mix
    let whole = false;
    $('length').addEventListener('change', () => {
        const now = length() === 0;
        if (now !== whole) options = [];
        else if (!now) options = options.map(o => ({ at: o.at, min: length() }));
        whole = now;
        $('time').hidden = now;
        $('find').querySelectorAll('button').forEach(b => { b.hidden = now && b.dataset.when !== 'weekend'; });
        drawTimes();
    });

    $('add').addEventListener('click', () => {
        const day = $('day').value;
        if (!day) { $('wrong').textContent = 'Choose a date first'; $('day').focus(); return; }
        const o = length() ? { at: moment(day, $('time').value), min: length() } : { day };
        if ((o.at || moment(day, '23:59')) * 1000 < Date.now()) { $('wrong').textContent = 'That time has passed'; return; }
        add([o]);
    });

    $('ask').addEventListener('submit', async e => {
        e.preventDefault();
        if (!options.length) { $('wrong').textContent = 'Suggest at least one time'; return; }
        $('send').disabled = true;
        $('wrong').textContent = '';
        try {
            polls.unshift(await call('create', { title: $('title').value, place: $('place').value, note: $('note').value, options, zone: Intl.DateTimeFormat().resolvedOptions().timeZone }));
            $('ask').reset();
            $('length').dispatchEvent(new Event('change'));
            options = [];
            drawTimes();
            drawPolls();
            const card = $('polls').firstElementChild;
            card.scrollIntoView({ block: 'center' });
            card.querySelector('.link button').focus({ preventScroll: true });
        } catch (err) { $('wrong').textContent = err.message; } finally { $('send').disabled = false; }
    });

    // ---- answers

    const put = poll => { polls = polls.map(p => (p.id === poll.id ? { ...p, ...poll } : p)); drawPolls(); };
    const attempt = run => async () => { try { await run(); } catch (e) { toast(e.message); } };

    function names(r) {
        const p = el('p', 'names'), part = (list, said) => { if (list.length) p.append(p.childNodes.length ? ' · ' : '', said, el('b', '', list.join(', '))); };
        part(r.yes, 'Yes: ');
        part(r.maybe, 'If they must: ');
        part(r.no, 'No: ');
        if (!p.childNodes.length) p.append('Nobody yet');
        return p;
    }

    function drawPolls() {
        $('polls').replaceChildren(...polls.map(p => {
            const url = `${location.origin}/planner/m/${p.id}`, rows = count(p.options, p.answers), chosen = p.options.find(o => o.id === p.chosen);
            const fresh = chosen ? 0 : p.answers.filter(a => a.at > p.seen).length;
            const card = el('section', 'card poll', el('header', '', el('h2', '', p.title), fresh ? el('span', 'fresh', `${fresh} new`) : null),
                el('p', 'meta', p.answers.length ? `${p.answers.length} ${p.answers.length === 1 ? 'answer' : 'answers'}: ${p.answers.map(a => a.name).join(', ')}` : 'Nobody has answered yet'));
            if (chosen) {
                const s = shown(chosen);
                card.append(el('div', 'chosen', leaf(s), el('div', '', el('strong', '', `${s.date}`), el('strong', '', s.time))), el('p', 'meta', 'It is in your calendar. Everybody with the link sees it too.'));
            } else {
                const input = el('input');
                Object.assign(input, { type: 'text', readOnly: true, value: url });
                input.setAttribute('aria-label', 'Link to send');
                input.addEventListener('focus', () => input.select());
                const copy = button(navigator.share && matchMedia('(pointer: coarse)').matches ? 'Share' : 'Copy', async () => {
                    try {
                        if (copy.textContent === 'Share') await navigator.share({ title: p.title, text: `${p.title}: which time suits you?`, url });
                        else { await navigator.clipboard.writeText(url); toast('Copied. Paste it in a message'); }
                    } catch (e) { if (e.name !== 'AbortError') { input.focus(); toast('Copy the marked link'); } }
                });
                card.append(el('div', 'link', input, copy), el('ul', 'result', ...p.options.map((o, i) => {
                    const s = shown(o), r = rows[i], strong = el('strong', '', `${s.weekday} ${o.day ? '' : s.time}`);
                    strong.dataset.best = r.all ? 'suits everybody' : 'suits most';
                    const choose = button('Choose', attempt(async () => {
                        const d = await call('choose', { p: p.id, option: o.id });
                        if (d.event) events.push(d.event);
                        put(d);
                        toast(d.event ? 'It is in your calendar' : 'Decided, but it could not be put in your calendar');
                    }));
                    choose.setAttribute('aria-label', `Choose ${s.date} ${s.time}`);
                    return el('li', r.best ? 'best' : '', leaf(s), el('div', '', strong, names(r)), choose);
                })));
            }
            const foot = el('div', 'foot');
            if (chosen) foot.append(button('Choose another time', attempt(async () => { put(await call('reopen', { p: p.id })); toast('It is out of your calendar again'); })));
            else for (const a of p.answers) foot.append(button(`Remove ${a.name}`, attempt(async () => { put(await call('drop', { p: p.id, name: a.name })); })));
            foot.append(button('Delete the question', attempt(async () => {
                if (!confirm(`Delete “${p.title}”? The link stops working.`)) return;
                await call('remove', { p: p.id });
                polls = polls.filter(x => x.id !== p.id);
                drawPolls();
            })));
            card.append(foot);
            return card;
        }));
    }

    for (let h = 7; h < 24; h++) for (const m of ['00', '30']) $('time').append(new Option(`${String(h).padStart(2, '0')}:${m}`));
    $('time').value = '18:00';
    $('day').min = iso(new Date());

    const [calendar, mine] = await Promise.allSettled([fetch('api.php').then(r => r.json()), call('mine')]);
    if (calendar.status === 'fulfilled' && calendar.value.events) events = calendar.value.events; else { $('find').hidden = true; toast('Your calendar could not be read'); }
    drawTimes();
    if (mine.status === 'fulfilled') {
        polls = mine.value.polls;
        if (polls.some(p => !p.chosen)) $('ask').before($('polls'));       // answers first for somebody who comes back
        drawPolls();
        for (const p of polls) if (p.answers.some(a => a.at > p.seen)) call('seen', { p: p.id }).catch(() => {});
    } else toast(mine.reason.message);
})();

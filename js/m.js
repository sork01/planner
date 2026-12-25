// The page behind the link: tick what suits you, send, and come back to change it.
(async function() {
    'use strict';
    const $ = id => document.getElementById(id), id = document.body.dataset.id;
    if (!id) return;
    const el = (tag, cls, ...kids) => { const e = document.createElement(tag); if (cls) e.className = cls; e.append(...kids.filter(k => k !== null)); return e; };
    const store = { get(k) { try { return localStorage.getItem(k); } catch { return null; } }, set(k, v) { try { localStorage.setItem(k, v); } catch { /* the answer is sent all the same */ } } };
    const here = Intl.DateTimeFormat().resolvedOptions().timeZone;
    const KINDS = [['yes', 'Yes', '--yes'], ['maybe', 'If I must', '--maybe'], ['no', 'No', '--no']];
    let poll = null, key = store.get('findatime:' + id);

    async function call(action, body) {
        const r = await fetch('/planner/poll.php?action=' + action, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ p: id, key, ...body }) });
        const d = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(d.error || 'No answer from the server. Try again');
        return d;
    }

    const leaf = s => el('div', 'leaf', el('i', '', s.month), el('b', '', s.day));

    function draw() {
        const rows = count(poll.options, poll.answers), mine = poll.answers.find(a => a.mine);
        const chosen = poll.options.find(o => o.id === poll.chosen);
        $('answer').hidden = Boolean(chosen);
        $('decided').hidden = !chosen;
        if (chosen) {
            const s = shown(chosen, here), who = rows.find(r => r.id === chosen.id), add = el('a', 'button', 'Add to my calendar');
            add.href = `/planner/poll.php?action=ics&p=${id}`;
            $('decided').replaceChildren(el('p', 'from', 'It is decided'), el('div', 'chosen', leaf(s), el('div', '', el('strong', '', s.date), el('strong', '', s.time))),
                el('p', 'lead', who.yes.concat(who.maybe).length ? `Coming: ${[poll.from, ...who.yes, ...who.maybe].join(', ')}` : ''), add);
            return;
        }
        if (here !== poll.zone && poll.options.some(o => o.at && shown(o, here).time !== shown(o, poll.zone).time)) {
            $('zone').hidden = false;
            $('zone').textContent = `The times are shown where you are (${here.replace(/_/g, ' ')}). ${poll.from} is in ${poll.zone.replace(/_/g, ' ')}.`;
        }
        $('options').replaceChildren(...poll.options.map((o, i) => {
            const s = shown(o, here), r = rows[i], can = r.yes.concat(r.maybe.map(n => `${n} (if needed)`));
            const choice = el('div', 'choice', ...KINDS.map(([v, text, color]) => {
                const input = el('input');
                Object.assign(input, { type: 'radio', name: o.id, value: v, checked: mine?.votes[o.id] === v });
                const label = el('label', '', input, el('span', '', text));
                label.style.setProperty('--c', `var(${color})`);
                return label;
            }));
            choice.setAttribute('role', 'radiogroup');
            choice.setAttribute('aria-label', `${s.date}, ${s.time}`);
            return el('li', '', leaf(s), el('div', '', el('strong', '', o.day ? s.weekday : `${s.weekday} ${s.time}`), el('p', 'who', can.length ? can.join(', ') : '')), choice);
        }));
        if (!$('name').value) $('name').value = mine?.name || store.get('findatime:name') || '';
        $('send').textContent = mine ? 'Change my answer' : 'Send my answer';
    }

    let hush;
    function toast(text) { $('toast').textContent = text; clearTimeout(hush); hush = setTimeout(() => { $('toast').textContent = ''; }, 4000); }

    $('options').addEventListener('change', () => { $('wrong').textContent = ''; });
    $('answer').addEventListener('submit', async e => {
        e.preventDefault();
        const votes = Object.fromEntries([...$('options').querySelectorAll('input:checked')].map(i => [i.name, i.value]));
        $('wrong').textContent = '';
        $('send').disabled = true;
        try {
            poll = await call('answer', { name: $('name').value, votes });
            key = poll.key;
            store.set('findatime:' + id, key);
            store.set('findatime:name', $('name').value.trim());
            draw();
            toast(`Thank you. ${poll.from} can see your answer now`);
        } catch (err) { $('wrong').textContent = err.message; } finally { $('send').disabled = false; }
    });

    try { poll = await call('see'); draw(); } catch (e) { $('answer').hidden = false; $('answer').replaceChildren(el('p', 'wrong', e.message)); }
})();

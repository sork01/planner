// Asking for a time and answering it, in Stockholm and Manila: node --test tests/meet.browser.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { launch, loggedIn, inContainer, BASE } from './lib/browser.mjs';

const shot = async (page, name) => { if (process.env.SHOT) await page.screenshot({ path: `${process.env.SHOT}-${name}.png`, fullPage: true }); };
const wide = page => page.evaluate(() => document.documentElement.scrollWidth - innerWidth);

test('ask, answer from far away, choose', async () => {
    const browser = await launch();
    const me = await loggedIn(browser, 'meet', ['/var/www/planner/data/{user}_events.*'], { viewport: { width: 1100, height: 900 }, timezoneId: 'Europe/Stockholm' });
    const wrong = [];
    let id = null;
    try {
        const { page } = me, watch = (p, who) => { p.on('pageerror', e => wrong.push(`${who}: ${e}`)); p.on('console', m => { if (m.type() === 'error' && !/40[0-9]|SSL certificate/.test(m.text())) wrong.push(`${who}: ${m.text()}`); }); };
        watch(page, 'owner');
        await page.goto(`${BASE}/planner/meet.php`);
        // Something in the calendar tomorrow evening
        const tomorrow = await page.evaluate(async () => {
            const d = new Date(); d.setDate(d.getDate() + 1);
            await fetch('api.php', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': document.querySelector('meta[name=csrf-token]').content }, body: JSON.stringify({ action: 'add', event: { title: 'Choir <b>', date: iso(d), type: 'meeting', start_time: '18:00', end_time: '19:30' } }) });
            return iso(d);
        });
        await page.reload();
        await page.fill('#title', 'Dinner at ours');
        await page.fill('#place', 'Storgatan 5');
        await page.waitForFunction(() => document.querySelector('#time').value === '18:00');
        await page.click('[data-when=evening]');
        assert.match(await page.locator('#times li').first().innerText(), /20:00–22:00/, 'after the choir');
        await page.fill('#day', tomorrow);
        await page.click('#add');
        assert.equal(await page.locator('#times li').count(), 4);
        assert.match(await page.locator('#times li').first().innerText(), /You have Choir <b> 18:00/);
        await page.locator('#times li').nth(3).getByRole('button').click();
        await shot(page, 'ask');
        await page.click('#send');
        const url = await page.locator('.link input').inputValue();
        id = url.split('/').pop();
        assert.match(url, /\/planner\/m\/[a-z2-9]{12}$/);

        const far = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, timezoneId: 'Asia/Manila' });
        const eva = await far.newPage();
        watch(eva, 'Eva');
        await eva.goto(url);
        await eva.locator('#zone', { hasText: 'Asia/Manila' }).waitFor();
        assert.match(await eva.locator('#options li').first().innerText(), /0[01]:00–0[23]:00/, 'one or two at night over there');
        assert.equal(await eva.title(), 'Dinner at ours');
        await eva.fill('#name', 'Eva');
        await eva.click('#send');
        await eva.locator('#wrong', { hasText: 'Tick at least one' }).waitFor();
        const tick = async (p, i, v) => p.locator('#options li').nth(i).locator('.choice label', { hasText: v }).click();
        await tick(eva, 0, 'If I must'); await tick(eva, 1, 'Yes'); await tick(eva, 2, 'No');
        await shot(eva, 'guest');
        await eva.click('#send');
        await eva.locator('#toast', { hasText: 'Thank you' }).waitFor();
        assert.equal(await wide(eva), 0);
        const small = await eva.locator('button:visible, .choice span').evaluateAll(all => all.filter(e => e.getBoundingClientRect().height < 44).length);
        assert.equal(small, 0, 'big enough for a thumb');

        const other = await (await browser.newContext({ ignoreHTTPSErrors: true, timezoneId: 'Europe/Stockholm' })).newPage();
        await other.goto(url);
        await other.locator('#options .who', { hasText: 'Eva (if needed)' }).waitFor();
        assert.equal(await other.locator('#zone').isVisible(), false);
        await other.fill('#name', 'eva');
        await tick(other, 1, 'Yes');
        await other.click('#send');
        await other.locator('#wrong', { hasText: 'already answered' }).waitFor();
        await other.fill('#name', '<img src=x>');
        await other.click('#send');
        await other.locator('#toast', { hasText: 'Thank you' }).waitFor();
        await eva.reload();
        assert.equal(await eva.locator('#options li').nth(1).locator('input[value=yes]').isChecked(), true, 'remembers');
        assert.equal(await eva.locator('#send').innerText(), 'Change my answer');

        await page.goto(`${BASE}/planner/`);
        await page.getByRole('link', { name: 'Find a time · 2 new' }).click();
        await page.locator('.fresh', { hasText: '2 new' }).waitFor();
        await shot(page, 'answers');
        assert.equal(await page.locator('.result li.best').count(), 1);
        assert.equal(await page.locator('.result img').count(), 0);
        await page.locator('.result li.best').getByRole('button', { name: 'Choose' }).click();
        await page.locator('.poll', { hasText: 'It is in your calendar' }).waitFor();
        const events = JSON.parse(inContainer(`cat /var/www/planner/data/${me.user}_events.json`)).events;
        assert.deepEqual([events.length, events[1].title, events[1].start_time, events[1].location, events[1].description], [2, 'Dinner at ours', '20:00', 'Storgatan 5', 'Coming: Eva, <img src=x>']);

        await eva.reload();
        await eva.locator('#decided', { hasText: 'It is decided' }).waitFor();
        await shot(eva, 'decided');
        const [file] = await Promise.all([eva.waitForEvent('download'), eva.getByRole('link', { name: 'Add to my calendar' }).click()]);
        assert.equal(file.suggestedFilename(), 'event.ics');

        // A stranger who is signed in cannot decide, and the link itself gives no keys away
        const seen = await other.evaluate(async p => (await fetch('/planner/poll.php?action=see', { method: 'POST', body: JSON.stringify({ p }) })).text(), id);
        assert.ok(!/key|owner/.test(seen), seen);
        const status = await other.evaluate(async p => (await fetch('/planner/poll.php?action=remove', { method: 'POST', body: JSON.stringify({ p }) })).status, id);
        assert.equal(status, 401);

        await page.getByRole('button', { name: 'Choose another time' }).click();
        await page.locator('.result').waitFor();
        assert.equal(JSON.parse(inContainer(`cat /var/www/planner/data/${me.user}_events.json`)).events.length, 1);
        await page.setViewportSize({ width: 390, height: 844 });
        assert.equal(await wide(page), 0);
        await shot(page, 'owner-phone');
        page.once('dialog', d => d.accept());
        await page.getByRole('button', { name: 'Delete the question' }).click();
        await page.waitForFunction(() => !document.querySelector('.poll'));
        await eva.reload();
        await eva.getByRole('heading', { name: 'This link no longer works' }).waitFor();
        assert.deepEqual(wrong, []);
    } finally {
        if (/^[a-z2-9]{12}$/.test(id || '')) inContainer(`rm -f /var/www/planner/data/poll_${id}.json /var/www/planner/data/poll_${id}.json.lock`);
        await me.cleanup();
        await browser.close();
    }
});

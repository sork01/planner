import { readFileSync } from 'node:fs';
// Browser-suite helpers: Playwright from dybase2's install, Chrome from chrome.mjs, and a throwaway
// SSO user registered inside the page (so its session cookie lands in the context) and removed after.
import { createRequire } from 'node:module';
import { execFileSync } from 'node:child_process';
import { CHROME_PATH } from './chrome.mjs';

const PLAYWRIGHT = new URL('../../../dybase2/node_modules/playwright', import.meta.url).pathname;
export const BASE = process.env.TEST_BASE_URL || 'https://localhost';

export async function launch() {
    const { chromium } = createRequire(import.meta.url)(PLAYWRIGHT);
    return chromium.launch({ executablePath: CHROME_PATH });
}

export function inContainer(cmd) {
    return execFileSync('docker', ['exec', 'php8site', 'sh', '-c', cmd], { encoding: 'utf8' });
}

/** Registers a test user in a fresh context. Returns { context, page, user, cleanup }. */
export async function loggedIn(browser, prefix, dataGlobs = [], contextOptions = {}) {
    const context = await browser.newContext({ ignoreHTTPSErrors: true, ...contextOptions });
    const page = await context.newPage();
    const user = `inttest_${prefix}_${Math.random().toString(16).slice(2, 10)}`;
    await page.goto(`${BASE}/sso/`);
    const ok = await page.evaluate(async ([username, invite]) => {
        const csrf = document.querySelector('meta[name="csrf-token"]').content;
        const res = await fetch('/sso/api.php?action=register', {
            method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
            body: JSON.stringify({ username, password: 'TestPass123!', email: '', invite }),
        });
        return (await res.json()).success === true;
    }, [user, readFileSync(new URL('../../../sso/data/.test_invite', import.meta.url), 'utf8').trim()]);
    if (!ok) throw new Error('could not register ' + user);
    const cleanup = async () => {
        await context.close();
        const paths = dataGlobs.map((g) => g.replaceAll('{user}', user));
        // Apps the page asks in passing (planner, filedrop, workout) make files for whoever turns up.
        const strays = [`/var/www/*/data/${user}`, `/var/www/*/data/${user}[_.]*`, `/var/www/*/data/backups/${user}`];
        inContainer(`rm -rf ${strays.join(' ')}; rm -f ${paths.join(' ')} /var/www/sso/data/rate_limits/*.json /var/www/sso/data/rate_limits/*.lock`);
    };
    return { context, page, user, cleanup };
}

/** Lets a test user through the app's allowlist for at most ten minutes. Returns the undo. */
export function allowTestUser(app, user) {
    const file = `/var/www/${app}/data/test_allow.json`;
    const json = Buffer.from(JSON.stringify({ [user]: Math.floor(Date.now() / 1000) + 600 })).toString('base64');
    inContainer(`echo ${json} | base64 -d > ${file} && chmod 664 ${file}`);
    return () => inContainer(`rm -f ${file}`);
}

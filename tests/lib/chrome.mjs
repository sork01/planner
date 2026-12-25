// The Chrome that Playwright installed: $CHROME, else the newest chromium-<build> in its cache.
// The build number changes on every Playwright update, and a pinned chromium-1228 path broke (or
// silently skipped) these suites when the old build was removed (2026-12-12).
import { readdirSync } from 'node:fs';
import os from 'node:os';
import path from 'node:path';

function newestChrome() {
  const dir = path.join(os.homedir(), '.cache', 'ms-playwright');
  let builds = [];
  try { builds = readdirSync(dir).filter((n) => /^chromium-\d+$/.test(n)); } catch { /* no cache */ }
  builds.sort((a, b) => Number(b.slice(9)) - Number(a.slice(9)));
  return path.join(dir, builds[0] ?? 'chromium-none', 'chrome-linux64', 'chrome');
}

export const CHROME_PATH = process.env.CHROME || newestChrome();

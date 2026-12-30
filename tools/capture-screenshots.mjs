/**
 * Captures the HarborCache listing screenshots from a real WordPress install.
 *
 * Environment:
 *   HC_BASE_URL    Site URL, for example http://127.0.0.1:8080
 *   HC_ADMIN_USER  Administrator login
 *   HC_ADMIN_PASS  Administrator password
 *   HC_OUT         Output directory, defaults to media-capture
 */
import { chromium } from 'playwright';
import { mkdir, readFile, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { execFileSync } from 'node:child_process';

const base = process.env.HC_BASE_URL;
const user = process.env.HC_ADMIN_USER;
const pass = process.env.HC_ADMIN_PASS;
const out = process.env.HC_OUT || 'media-capture';
const warm = process.env.HC_WARM === '1';
const reseedCommand = process.env.HC_RESEED_CMD || '';

if (!base || !user || !pass) {
  throw new Error('HC_BASE_URL, HC_ADMIN_USER and HC_ADMIN_PASS are required.');
}

await mkdir(out, { recursive: true });

const admin = `${base}/wp-admin`;
const pageUrl = (view) => `${admin}/options-general.php?page=harborcache&view=${view}`;

const browser = await chromium.launch();
const failures = [];
const consoleErrors = [];
const pageErrors = [];
const networkErrors = [];
const networkEvents = [];
const timing = [];
const captures = [];
const navigationIntent = new WeakMap();

const reducedMotion = `
  *, *::before, *::after { animation: none !important; transition: none !important; caret-color: transparent !important; }
`;

async function newContext(viewport, mobile = false, login = user) {
  const context = await browser.newContext({
    viewport,
    deviceScaleFactor: 1,
    isMobile: mobile,
    hasTouch: mobile,
    reducedMotion: 'reduce',
    colorScheme: 'light',
  });
  await context.tracing.start({ screenshots: true, snapshots: true, sources: false });
  const page = await context.newPage();
  const session = await context.newCDPSession(page);
  await session.send('Network.enable');
  const urls = new Map();
  const intent = { navigating: false, closing: false };
  navigationIntent.set(page, intent);
  session.on('Network.requestWillBeSent', ({ requestId, request }) => urls.set(requestId, request.url));
  session.on('Network.responseReceived', ({ response, type }) => {
    if (response.status >= 400) networkErrors.push({ url: response.url, status: response.status, type });
  });
  session.on('Network.loadingFailed', ({ requestId, errorText, canceled, type }) => {
    const failure = { url: urls.get(requestId), error: errorText, type, canceled: Boolean(canceled) };
    const expected = Boolean(canceled && errorText === 'net::ERR_ABORTED' && (intent.navigating || intent.closing));
    networkEvents.push({ ...failure, intentionalNavigationOrClose: expected });
    if (!expected) networkErrors.push(failure);
  });
  page.setDefaultTimeout(30000);
  page.on('console', (message) => {
    if (message.type() !== 'error') return;
    const text = message.text();
    consoleErrors.push(text);
  });
  page.on('pageerror', (error) => pageErrors.push(error.message));
  if (login === null) return { context, page };
  await goto(page, `${base}/wp-login.php`, { waitUntil: 'domcontentloaded' });
  await page.fill('#user_login', login);
  await page.fill('#user_pass', pass);
  await navigating(page, async () => {
    await page.click('#wp-submit');
    await page.waitForURL(/wp-admin/, { timeout: 30000 });
  });
  return { context, page };
}

async function navigating(page, action) {
  const intent = navigationIntent.get(page);
  intent.navigating = true;
  try { return await action(); } finally { intent.navigating = false; }
}

async function goto(page, url, options = {}) {
  return navigating(page, () => page.goto(url, options));
}

async function finish(ctx, filename) {
  for (const page of ctx.pages()) navigationIntent.get(page).closing = true;
  await ctx.tracing.stop({ path: path.join(out, filename) });
  await ctx.close();
}

function reseedMetrics() {
  if (!reseedCommand) return;
  execFileSync('bash', ['-lc', reseedCommand], { stdio: 'inherit' });
}

async function settle(page) {
  await page.waitForLoadState('networkidle', { timeout: 5000 }).catch(() => {});
  await page.addStyleTag({ content: reducedMotion });
  await page.waitForFunction(
    () => Array.from(document.images).every((image) => image.complete && image.naturalWidth > 0),
    null,
    { timeout: 15000 }
  ).catch(() => {});
  await page.evaluate(() => document.fonts && document.fonts.ready);
  await page.waitForTimeout(600);
}

async function pngSize(file) {
  const bytes = await readFile(file);
  if (bytes.length < 24 || bytes.toString('ascii', 1, 4) !== 'PNG') {
    throw new Error(`${file} is not a PNG.`);
  }
  return { width: bytes.readUInt32BE(16), height: bytes.readUInt32BE(20), bytes: bytes.length };
}

async function capture(page, { file, view, url, selector, minWidth }) {
  const target = selector ? page.locator(selector).first() : page;
  await target.waitFor({ state: 'visible' });
  const destination = path.join(out, file);
  await target.screenshot({ path: destination, animations: 'disabled' });
  const size = await pngSize(destination);
  const perf = await page.evaluate(() => {
    const nav = performance.getEntriesByType('navigation')[0];
    return { loadMs: nav?.loadEventEnd, ttfbMs: nav ? nav.responseStart - nav.requestStart : null,
      resourceCount: performance.getEntriesByType('resource').length };
  });
  if (perf.loadMs > 15000) failures.push(`${file} took over 15 seconds on the isolated fixture`);
  timing.push({ file, ...perf });
  const layout = await page.evaluate(() => ({
    viewport: window.innerWidth,
    document: document.documentElement.scrollWidth,
  }));
  if (layout.document > layout.viewport + 1) {
    failures.push(`${file} overflows horizontally at ${layout.viewport}px (${layout.document}px document)`);
  }
  captures.push({ file, view, url, selector: selector || 'page', minWidth, ...size, viewport: page.viewportSize() });
}

try {
const desktop = await newContext({ width: 1440, height: 1000 });
const { page } = desktop;

if (warm) {
  const views = ['overview', 'analytics', 'connection', 'cache', 'diagnostics'];
  for (let pass = 0; pass < 2; pass++) {
    for (const view of views) {
      await goto(page, pageUrl(view), { waitUntil: 'load' });
      await page.waitForLoadState('networkidle', { timeout: 10000 });
    }
    await goto(page, `${admin}/index.php`, { waitUntil: 'load' });
    await page.waitForLoadState('networkidle', { timeout: 10000 });
  }
  await finish(desktop.context, 'warm-trace.zip');
  await browser.close();
  if (pageErrors.length || consoleErrors.length || networkErrors.length) {
    await writeFile(path.join(out, 'warm-errors.json'), JSON.stringify({ pageErrors, consoleErrors, networkErrors, networkEvents }, null, 2));
    console.error(JSON.stringify({ pageErrors, consoleErrors, networkErrors }, null, 2));
    process.exit(1);
  }
  console.log('PASS warm pass complete');
  process.exit(0);
}

for (const [file, view] of [
  ['screenshot-1.png', 'overview'],
  ['screenshot-2.png', 'analytics'],
  ['screenshot-3.png', 'connection'],
  ['screenshot-4.png', 'cache'],
  ['screenshot-5.png', 'diagnostics'],
]) {
  if (view === 'analytics') reseedMetrics();
  await goto(page, pageUrl(view), { waitUntil: 'domcontentloaded' });
  await settle(page);
  if (view === 'connection') {
    await page.locator('#ch-test-form button[type="submit"]').click();
    await page.locator('#ch-probe-result .ch-probe').filter({ hasText: /Connected/i }).waitFor({ state: 'visible' });
    await settle(page);
  }
  await capture(page, { file, view, url: pageUrl(view), selector: '#harborcache', minWidth: 1000 });
}

await goto(page, pageUrl('overview'), { waitUntil: 'domcontentloaded' });
await settle(page);
const readinessRows = await page.locator('#harborcache .ch-health-item').count();
if (4 !== readinessRows) failures.push(`Status readiness expected 4 rows, found ${readinessRows}`);
const statusText = (await page.locator('#harborcache .ch-status').innerText()).trim();
if (!statusText) failures.push('Status chip is empty');

await goto(page, pageUrl('connection'), { waitUntil: 'domcontentloaded' });
await settle(page);
const actionButtons = await page.locator('#harborcache .ch-settings-actions button').count();
if (actionButtons < 3) failures.push(`Settings expected 3 action buttons, found ${actionButtons}`);

// The raw report screenshot shows the expanded Report panel from Diagnostics.
await goto(page, pageUrl('diagnostics'), { waitUntil: 'domcontentloaded' });
await settle(page);
const reportPanel = page.locator('section.ch-panel').filter({ has: page.locator('#ch-diagnostics') }).first();
await reportPanel.locator('summary').click();
await page.locator('#ch-diagnostics').waitFor({ state: 'visible' });
await page.addStyleTag({ content: '#ch-diagnostics { max-height: none !important; }' });
await settle(page);
await capture(page, { file: 'screenshot-6.png', view: 'raw report', url: pageUrl('diagnostics'), selector: 'section.ch-panel:has(#ch-diagnostics)', minWidth: 1000 });

// Dashboard widget.
reseedMetrics();
await goto(page, `${admin}/index.php`, { waitUntil: 'domcontentloaded' });
await settle(page);
await page.locator('#harborcache_status').scrollIntoViewIfNeeded();
await settle(page);
await capture(page, { file: 'screenshot-7.png', view: 'dashboard widget', url: `${admin}/index.php`, selector: '#harborcache_status', minWidth: 500 });

await finish(desktop.context, 'desktop-trace.zip');

const mobile = await newContext({ width: 375, height: 812 }, true);
const mobilePage = mobile.page;

await goto(mobilePage, pageUrl('connection'), { waitUntil: 'domcontentloaded' });
await settle(mobilePage);
await capture(mobilePage, { file: 'screenshot-mobile.png', view: 'settings', url: pageUrl('connection'), selector: '#harborcache', minWidth: 300 });

reseedMetrics();
await goto(mobilePage, `${admin}/index.php`, { waitUntil: 'domcontentloaded' });
await settle(mobilePage);
await mobilePage.locator('#harborcache_status').scrollIntoViewIfNeeded();
await settle(mobilePage);
await capture(mobilePage, { file: 'screenshot-widget-mobile.png', view: 'dashboard widget', url: `${admin}/index.php`, selector: '#harborcache_status', minWidth: 300 });

// Exercise the two connection actions after the captures. These are the
// controls an operator uses when the dashboard reports a problem.
await goto(mobilePage, pageUrl('connection'), { waitUntil: 'domcontentloaded' });
await settle(mobilePage);
await mobilePage.locator('#ch-test-form button[type="submit"]').click();
await mobilePage.locator('#ch-probe-result .ch-probe').waitFor({ state: 'visible' });
const probeText = (await mobilePage.locator('#ch-probe-result .ch-probe').innerText()).trim();
if (!/connected/i.test(probeText) || /not connected|not ready/i.test(probeText)) failures.push('Test saved connection did not render a result');

await navigating(mobilePage, async () => {
  await mobilePage.getByRole('button', { name: 'Run cache self-test' }).click();
  await mobilePage.waitForURL(/view=overview/, { timeout: 15000 });
});
const noticeText = (await mobilePage.locator('#harborcache .notice').first().innerText()).trim();
if (!/self-test/i.test(noticeText)) failures.push('Cache self-test did not report a result');

await goto(mobilePage, pageUrl('overview'), { waitUntil: 'domcontentloaded' });
await settle(mobilePage);
const focusTrail = [];
for (let index = 0; index < 8; index++) {
  await mobilePage.keyboard.press('Tab');
  focusTrail.push(await mobilePage.evaluate(() => ({
    tag: document.activeElement?.tagName || '',
    label: (document.activeElement?.innerText || document.activeElement?.getAttribute('aria-label') || '').trim().slice(0, 40),
  })));
}
if (!focusTrail.some((item) => ['A', 'BUTTON', 'INPUT', 'SELECT'].includes(item.tag))) {
  failures.push('Keyboard focus did not reach an interactive control');
}

await finish(mobile.context, 'mobile-trace.zip');

for (const viewport of [{ width: 1024, height: 800 }, { width: 782, height: 900 }, { width: 375, height: 812 }]) {
  const ctx = await newContext(viewport, viewport.width === 375);
  for (const view of ['overview', 'analytics', 'connection', 'cache', 'diagnostics']) {
    await goto(ctx.page, pageUrl(view), { waitUntil: 'load' });
    await settle(ctx.page);
    await capture(ctx.page, { file: `qa-${viewport.width}-${view}.png`, view, url: pageUrl(view), selector: '#harborcache', minWidth: 250 });
  }
  await goto(ctx.page, `${admin}/index.php`, { waitUntil: 'load' });
  await settle(ctx.page);
  await capture(ctx.page, { file: `qa-${viewport.width}-widget.png`, view: 'dashboard widget', url: `${admin}/index.php`, selector: '#harborcache_status', minWidth: 250 });
  await finish(ctx.context, `qa-${viewport.width}-trace.zip`);
}

const anonymous = await newContext({ width: 375, height: 812 }, true, null);
await goto(anonymous.page, base, { waitUntil: 'load' });
if (await anonymous.page.locator('link[href*="harborcache"],script[src*="harborcache"]').count()) failures.push('HarborCache admin assets load on the public front page');
await finish(anonymous.context, 'anonymous-trace.zip');

// Expected capability denial is checked with an API request, not hidden from the browser log.
const subscriber = await newContext({ width: 1024, height: 800 }, false, 'ci-subscriber');
const denied = await subscriber.context.request.get(pageUrl('connection'));
if (denied.status() !== 403) failures.push(`Subscriber settings access returned HTTP ${denied.status()}, expected 403`);
await finish(subscriber.context, 'subscriber-trace.zip');
await browser.close();

for (const shot of captures) {
  if (shot.width < shot.minWidth || shot.height < 300) {
    failures.push(`${shot.file} is too small: ${shot.width}x${shot.height}`);
  }
}

const summary = {
  base,
  capturedAt: new Date().toISOString(),
  viewportDesktop: { width: 1440, height: 1000 },
  viewportMobile: { width: 375, height: 812 },
  deviceScaleFactor: 1,
  javascriptErrors: pageErrors,
  consoleErrors,
  networkErrors,
  networkEvents,
  timing,
  failures,
  files: captures,
};

await writeFile(path.join(out, 'capture-report.json'), JSON.stringify(summary, null, 2));

for (const shot of captures) {
  console.log(`${shot.file}: ${shot.width}x${shot.height} ${shot.view}`);
}
if (pageErrors.length || consoleErrors.length) {
  console.log(`console errors: ${consoleErrors.length}, page errors: ${pageErrors.length}`);
}
if (failures.length || pageErrors.length || consoleErrors.length || networkErrors.length) {
  console.error(JSON.stringify({ failures, pageErrors, consoleErrors, networkErrors }, null, 2));
  process.exit(1);
}
console.log('PASS listing screenshots captured');
} catch (error) {
  failures.push(String(error.stack || error));
  for (const [index, context] of browser.contexts().entries()) {
    await context.tracing.stop({ path: path.join(out, `failure-${index}.zip`) }).catch(() => {});
  }
  await writeFile(path.join(out, 'failure-report.json'), JSON.stringify({ failures, networkErrors, networkEvents, pageErrors, consoleErrors, timing, captures }, null, 2));
  await browser.close();
  console.error(error);
  process.exitCode = 1;
}

import { chromium } from 'playwright';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';

const { WP_ROOT, HC_BASE_URL, HC_ADMIN_USER, HC_ADMIN_PASS, HC_OUT, SITE_ID } = process.env;
const wp = code => execFileSync('wp', ['eval', code, '--path=' + WP_ROOT], { encoding: 'utf8' }).trim();
const browser = await chromium.launch();
try {
  const page = await browser.newPage();
  const errors = [];
  page.on('pageerror', error => errors.push(error.message));
  page.on('response', response => {
    if (response.status() >= 400 && response.url().includes('/harborcache-object-cache-with-redis/')) errors.push(response.url());
  });
  await page.goto(HC_BASE_URL + '/wp-login.php');
  await page.fill('#user_login', HC_ADMIN_USER);
  await page.fill('#user_pass', HC_ADMIN_PASS);
  await Promise.all([page.waitForURL('**/wp-admin/**'), page.click('#wp-submit')]);
  await page.goto(HC_BASE_URL + '/wp-admin/network/settings.php?page=harborcache&view=cache');
  const input = page.getByLabel('Site ID', { exact: true });
  await input.fill(SITE_ID);
  for (const width of [375, 768, 1440]) {
    await page.setViewportSize({ width, height: 900 });
    const form = page.locator('#ch-clear-site');
    await form.scrollIntoViewIfNeeded();
    assert(await form.evaluate(el => el.scrollWidth <= el.clientWidth + 1));
    await form.locator('..').screenshot({ path: HC_OUT + '/site-' + width + '.png' });
  }
  const read = () => JSON.parse(wp(`
    $values = [wp_cache_get("check", "hc-local", true), wp_cache_get("hc-check", "users", true)];
    switch_to_blog((int) getenv("SITE_ID"));
    $values[] = wp_cache_get("check", "hc-local", true);
    echo wp_json_encode($values);
  `));
  assert.deepEqual(read(), ['first', 'global', 'second']);
  const rows = page.locator('#harborcache tbody tr').filter({ hasText: 'hc-local' });
  const other = rows.filter({ hasText: 'site-' + SITE_ID });
  assert.equal(await other.getByRole('button', { name: 'Inspect group' }).count(), 1);
  assert.equal(await other.getByRole('button', { name: 'Clear this group' }).count(), 0);
  assert.equal(await rows.filter({ hasText: 'site-1' }).getByRole('button', { name: 'Clear this group' }).count(), 1);
  const post = new URL('/wp-admin/admin-post.php', HC_BASE_URL).href;
  const action = { action: 'harborcache_action', operation: 'flush-selected-site' };
  const denied = await page.request.post(post, { form: { ...action, site: SITE_ID }, maxRedirects: 0 });
  assert.equal(denied.status(), 403);
  const nonce = await page.locator('#ch-clear-site [name="_wpnonce"]').inputValue();
  for (const fields of [{}, { site: '-' + SITE_ID }, { 'site[]': SITE_ID }]) {
    const invalid = await page.request.post(post, { form: { ...action, _wpnonce: nonce, ...fields }, maxRedirects: 0 });
    assert.equal(invalid.status(), 302);
    assert.deepEqual(read(), ['first', 'global', 'second']);
  }
  const submit = async (value, accept) => {
    await input.fill(value);
    const dialog = page.waitForEvent('dialog');
    const navigation = accept && page.waitForNavigation();
    const press = input.press('Enter');
    const prompt = await dialog;
    assert(prompt.message().includes(value));
    await (accept ? prompt.accept() : prompt.dismiss());
    await press;
    if (navigation) await navigation;
  };
  await submit(SITE_ID, false);
  await submit('999999', true);
  await page.getByText('Enter the ID of an active site in this network.').first().waitFor();
  assert.deepEqual(read(), ['first', 'global', 'second']);
  await submit(SITE_ID, true);
  await page.getByText('Cleared the local cache for site ' + SITE_ID, { exact: false }).first().waitFor();
  assert.deepEqual(read(), ['first', 'global', false]);
  await page.locator('#harborcache').screenshot({ path: HC_OUT + '/network-cache.png' });
  assert.deepEqual(errors, []);
  console.log('PASS upgrade, reconnect, cancellation, unknown site, scoped flush, sibling and global retention');
} finally {
  await browser.close();
}

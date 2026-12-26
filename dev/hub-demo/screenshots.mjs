// Usage: TOOLS=<dir with node_modules> OUT=<dir>/ COOKIES=<cookies.json> node screenshots.mjs
// cookies.json: {"auth":[AUTH_COOKIE, value], "li":[LOGGED_IN_COOKIE, value]} from wp_generate_auth_cookie().
import fs from 'fs';
const TOOLS = process.env.TOOLS || process.cwd();
const { default: chromiumMod } = await import(TOOLS + '/node_modules/@sparticuz/chromium/build/index.js');
const { default: pwMod } = await import(TOOLS + '/node_modules/playwright-core/index.js');
const chromium = chromiumMod.default || chromiumMod;
const pw = pwMod.chromium;
const OUT = process.env.OUT || './screenshots/';
const BASE = process.env.BASE || 'http://localhost:8890';
const ck = JSON.parse(fs.readFileSync(process.env.COOKIES || './cookies.json', 'utf8'));
(async () => {
  const browser = await pw.launch({ executablePath: await chromium.executablePath(), args: chromium.args, headless: true });
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 } });
  await ctx.addCookies([
    { name: ck.auth[0], value: ck.auth[1], domain: 'localhost', path: '/wp-admin' },
    { name: ck.auth[0], value: ck.auth[1], domain: 'localhost', path: '/wp-content/plugins' },
    { name: ck.li[0], value: ck.li[1], domain: 'localhost', path: '/' },
  ]);
  const page = await ctx.newPage();
  const shot = async (name, opts = {}) => { await page.screenshot(Object.assign({ path: OUT + name, fullPage: true }, opts)); console.log('saved', name); };
  const log = async (q) => {
    await page.goto(BASE + '/wp-admin/tools.php?page=log-http-requests' + (q ? '&s=' + encodeURIComponent(q) : ''));
    await page.waitForSelector('.lhr-listing tbody tr', { timeout: 15000 });
    await page.waitForTimeout(400);
  };
  // trigger an admin-context request first
  await page.goto(BASE + '/wp-admin/?demo_sync=1');
  await log('-action:hub');
  await shot('01-log-rules-and-callers.png');
  await page.click('.field-url a:has-text("cache.local.test")');
  await page.waitForTimeout(300);
  await shot('02-detail-short-circuited.png', { fullPage: false });
  await page.click('.media-modal-close:not(.prev):not(.next)');
  await page.click('.field-url a:has-text("/echo")');
  await page.waitForTimeout(300);
  await shot('03-detail-mutated-request.png', { fullPage: false });
  await page.click('.media-modal-close:not(.prev):not(.next)');
  await log('source:shop-worker');
  await shot('04-ingested-events.png');
  await log('action:hub');
  await shot('05-hub-deliveries.png');
  await page.goto(BASE + '/wp-admin/tools.php?page=log-http-requests');
  await page.waitForSelector('.lhr-listing tbody tr');
  await page.click('summary:has-text("Search tips")');
  await page.waitForTimeout(200);
  await shot('06-search-tips.png', { fullPage: false });
  await page.goto(BASE + '/wp-admin/tools.php?page=log-http-requests&tab=rules');
  await shot('07-rules-tab.png');
  await page.goto(BASE + '/wp-admin/tools.php?page=log-http-requests&tab=hub');
  await shot('08-hub-tab.png');
  // Validation: a block rule with no match condition is refused, nothing saved
  await page.goto(BASE + '/wp-admin/tools.php?page=log-http-requests&tab=rules');
  const current = await page.inputValue('textarea[name=rules]');
  const bad = JSON.parse(current); bad.push({ id: 'block-everything', action: 'block' });
  await page.fill('textarea[name=rules]', JSON.stringify(bad, null, 2));
  await page.click('input[type=submit][value="Save rules"]');
  await page.waitForSelector('.notice');
  await shot('09-rule-validation.png', { fullPage: false });
  await browser.close();
})().catch(e => { console.error(e); process.exit(1); });

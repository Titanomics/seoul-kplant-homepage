// Headless verification of the actual published URL. Evidence stays outside Git.
import { chromium } from '@playwright/test';
import { mkdirSync, writeFileSync } from 'node:fs';
import { resolve } from 'node:path';
import assert from 'node:assert/strict';

const url = process.argv[2];
if (!url) throw new Error('Usage: node tools/public-preview/verify.mjs URL [reports-directory]');
const dir = resolve(process.argv[3] || 'reports/public-preview');
mkdirSync(dir, { recursive: true });
const embedded = !new URL(url).hostname.startsWith('127.');
const browser = await chromium.launch({ headless: true });
const context = await browser.newContext({ viewport: { width: 1440, height: 1000 }, locale: 'ko-KR' });
const page = await context.newPage();
const errors = [];
page.on('pageerror', error => errors.push(String(error)));
page.on('console', message => { if (message.type() === 'error') errors.push(message.text()); });
const results = { url, measuredAt: new Date().toISOString(), embedded, pages: [], errors };
const started = performance.now();
try {
  const firstResponse = await page.goto(url, { waitUntil: 'domcontentloaded', timeout: 120_000 });
  assert.equal(firstResponse.status(), 200);
  if (embedded) {
    await page.waitForFunction(() => window.previewReady || window.previewError, null, { timeout: 300_000 });
    const status = await page.evaluate(() => ({ ready: window.previewReady, error: window.previewError }));
    assert.ok(!status.error, status.error);
    results.playground = status.ready;
  }
  const frame = async () => {
    if (!embedded) return page.mainFrame();
    for (let i = 0; i < 120; i++) {
      for (const f of page.frames()) {
        if (f === page.mainFrame()) continue;
        if (await f.locator('.kplant-header, .kplant-hero, .kplant-footer').count().catch(() => 0)) return f;
      }
      await page.waitForTimeout(250);
    }
    throw new Error('WordPress site frame not found: ' + page.frames().map(f => f.url()).join(', '));
  };
  const checks = [
    { name: 'home', path: '/', expected: '서울케이플란트치과' },
    { name: 'treatment', path: '/implant/guided/', expected: '임플란트' },
    { name: 'doctors', path: '/about/doctors/', expected: '강인식' },
    { name: 'fees', path: '/guide/fees/', expected: '비급여' },
  ];
  for (const [index, check] of checks.entries()) {
    if (index > 0) {
      if (embedded) await page.evaluate(path => window.previewClient.goTo(path), check.path);
      else {
        const r = await page.goto(new URL(check.path, url).href, { waitUntil: 'domcontentloaded' });
        assert.equal(r.status(), 200);
      }
    }
    const f = await frame();
    await f.locator('main').waitFor({ timeout: 60_000 });
    await f.waitForFunction(expected => document.body.innerText.includes(expected), check.expected);
    await f.evaluate(async () => {
      await document.fonts.ready;
      for (const image of document.images) image.loading = 'eager';
      await Promise.all([...document.images].map(image => image.complete ? Promise.resolve() : new Promise(resolve => { image.onload = resolve; image.onerror = resolve; setTimeout(resolve, 15000); })));
    });
    if (index === 0) results.firstVisibleHomeMs = Math.round(performance.now() - started);
    const measured = await f.evaluate(() => ({
      title: document.title, headings: [...document.querySelectorAll('h1')].map(x => x.innerText),
      robots: [...document.querySelectorAll('meta[name="robots"]')].map(x => x.content),
      images: document.images.length,
      brokenImages: [...document.images].filter(i => !i.complete || !i.naturalWidth).map(i => i.src),
      adminBar: !!document.getElementById('wpadminbar'),
      feeRows: document.querySelectorAll('.kplant-fees tbody tr').length,
      text: document.body.innerText,
    }));
    assert.ok(measured.text.includes(check.expected));
    assert.ok(measured.robots.some(r => r.includes('noindex')), 'noindex missing');
    assert.equal(measured.adminBar, false);
    assert.deepEqual(measured.brokenImages, []);
    assert.ok(!/Hello world!|Sample Page|staff1|director1|로컬 시안용 자리 표시|테스트 상담/.test(measured.text));
    if (check.name === 'fees') assert.equal(measured.feeRows, 41);
    delete measured.text;
    await page.screenshot({ path: resolve(dir, `${check.name}.png`), fullPage: true });
    // The host viewport screenshot shows the real public URL; this screenshot also preserves the entire site page.
    if (embedded) await f.locator('body').screenshot({ path: resolve(dir, `${check.name}-full.png`), timeout: 60_000 });
    results.pages.push({ ...check, ...measured, screenshot: resolve(dir, `${check.name}.png`) });
  }
  if (embedded) {
    results.database = await page.evaluate(async () => {
      const response = await window.previewClient.run({ code: `<?php require '/wordpress/wp-load.php'; echo json_encode(array('posts'=>(int)wp_count_posts()->publish,'comments'=>(int)wp_count_comments()->total_comments,'defaultAdminExists'=>(bool)get_user_by('login','admin'),'users'=>count(get_users()),'blogPublic'=>get_option('blog_public'),'loggedIn'=>is_user_logged_in(),'muPlugins'=>array_map('basename',glob(WPMU_PLUGIN_DIR.'/*.php'))));` });
      return JSON.parse(response.text);
    });
    assert.equal(results.database.posts, 0);
    assert.equal(results.database.comments, 0);
    assert.equal(results.database.defaultAdminExists, false);
    assert.equal(results.database.users, 1);
    assert.equal(results.database.blogPublic, '0');
    assert.equal(results.database.loggedIn, false);
    results.login = await page.evaluate(async () => { const response = await window.previewClient.request({ url: '/wp-login.php' }); return { status: response.httpStatusCode, text: response.text }; });
    assert.equal(results.login.status, 403);
  }
  results.completed = true;
} catch (error) {
  results.failure = String(error);
  await page.screenshot({ path: resolve(dir, 'failure.png') }).catch(() => {});
  process.exitCode = 1;
} finally {
  writeFileSync(resolve(dir, 'verification.json'), JSON.stringify(results, null, 2));
  console.log(JSON.stringify(results, null, 2));
  await browser.close();
}

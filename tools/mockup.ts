/**
 * `pnpm mockup [t8]` — 시안 캡처. 대상: WP_URL(기본 http://127.0.0.1:9412). 로컬(127.0.0.1·localhost)만. 서버는 띄우지 않는다(`pnpm dev` 로 먼저 띄운다).
 *  - 기본(Task 7 Step 5): 홈·T2 시험 페이지를 폭 390·1440 으로 전체 화면 → reports/mockup-{home,t2}-{390,1440}.png
 *    + 메뉴 모습 2장: reports/mockup-home-1440-mega.png(1차 메뉴에 마우스 → 메가메뉴), mockup-home-390-menu.png(드로어 열림, 첫 화면).
 *  - t8(Task 8): T3·T4·T5(병원·원장)·T6(공지 상세·공지 목록·칼럼 상세)를 390·1440 → reports/mockup-{t3,t4,t5-clinic,t5-doctor,t6-notice,t6-list,t6-column}-{390,1440}.png.
 *    공지 상세 = 로컬 시드 공지 #37, 칼럼 상세 = 원문 번호(kplant_naver_log_no)가 있는 가장 최근 칼럼(공개 REST 로 찾는다 — 없으면 건너뛰고 알린다).
 *    이 도구는 글을 만들지 않는다(읽기만).
 * 브라우저는 헤드리스(사용자 마우스·창 포커스 보호). 캡처 때 X-Kplant-Now 는 보내지 않는다 — 실제 오늘 기준 오늘 진료 바.
 * 전체 화면 캡처는 창 높이를 페이지 높이로 늘려 찍는다 — 고정 요소(하단 바·퀵바)가 첫 화면 자리에 박혀 본문을 덮어 보이지 않게
 * (하단 바는 페이지 맨 아래, 퀵바는 오른쪽 여백 세로 가운데).
 */
import { mkdirSync } from 'node:fs';
import { join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium, type Page } from '@playwright/test';

const ROOT = resolve(fileURLToPath(new URL('..', import.meta.url)));
const WIDTHS = [390, 1440];

async function settle(page: Page) {
  await page.evaluate(() => document.fonts.ready);
  await page.waitForLoadState('networkidle');
}

async function getJson(url: string): Promise<any> {
  const res = await fetch(url, { signal: AbortSignal.timeout(30_000) });
  if (res.status !== 200) throw new Error(`${url} → HTTP ${res.status}`);
  return res.json();
}

/** Task 8 캡처 대상 — 글 주소는 공개 REST 에서 찾는다. */
async function task8Targets(base: string): Promise<{ name: string; path: string }[]> {
  const pathOf = (link: string) => new URL(link).pathname;
  const targets = [
    { name: 't3', path: '/checkup/vaccination-precautions/' },
    { name: 't4', path: '/guide/tests/' },
    { name: 't5-clinic', path: '/about/' },
    { name: 't5-doctor', path: '/about/doctors/go-sihwan/' },
  ];
  const notice = (await getJson(`${base}/wp-json/wp/v2/posts?slug=hours-change-2026-01-19`)) as { link: string }[];
  if (notice[0]) targets.push({ name: 't6-notice', path: pathOf(notice[0].link) });
  targets.push({ name: 't6-list', path: '/notices/' });
  const cats = (await getJson(`${base}/wp-json/wp/v2/categories?slug=columns`)) as { id: number }[];
  const columns = cats[0] ? ((await getJson(`${base}/wp-json/wp/v2/posts?categories=${cats[0].id}&per_page=50`)) as { link: string; meta?: Record<string, string> }[]) : [];
  const column = columns.find((c) => (c.meta?.kplant_naver_log_no ?? '') !== '');
  if (column) targets.push({ name: 't6-column', path: pathOf(column.link) });
  else console.log('칼럼 상세: 원문 번호가 있는 칼럼이 없어 건너뜀(e2e templates.spec 이 만든다)');
  return targets;
}

async function main() {
  const set = process.argv[2] ?? 'default';
  const base = (process.env.WP_URL ?? 'http://127.0.0.1:9412').replace(/\/$/, '');
  const host = new URL(base).hostname;
  if (host !== '127.0.0.1' && host !== 'localhost') throw new Error(`mockup 은 로컬에서만(대상 ${base})`);
  const targets =
    set === 't8'
      ? await task8Targets(base)
      : [
          { name: 'home', path: '/' },
          { name: 't2', path: '/growth/precocious-puberty-test/' },
        ];
  const out = join(ROOT, 'reports');
  mkdirSync(out, { recursive: true });
  const browser = await chromium.launch({ headless: true });
  const shot = async (page: Page, name: string, fullPage: boolean) => {
    const file = join(out, `${name}.png`);
    await page.screenshot({ path: file, fullPage });
    console.log(file);
  };
  try {
    for (const width of WIDTHS) {
      const height = width < 768 ? 844 : 900;
      const ctx = await browser.newContext({ viewport: { width, height }, deviceScaleFactor: 1 });
      const page = await ctx.newPage();
      for (const t of targets) {
        await page.setViewportSize({ width, height });
        const res = await page.goto(base + t.path, { waitUntil: 'networkidle' });
        if (res?.status() !== 200) throw new Error(`${t.path} → HTTP ${res?.status()}`);
        await settle(page);
        const full = await page.evaluate(() => document.documentElement.scrollHeight);
        await page.setViewportSize({ width, height: full });
        await settle(page);
        await shot(page, `mockup-${t.name}-${width}`, true);
      }
      if (set !== 't8') {
        // 메뉴 모습(첫 화면).
        await page.setViewportSize({ width, height });
        await page.goto(base + '/', { waitUntil: 'networkidle' });
        await settle(page);
        if (width >= 1200) {
          await page.locator('.kplant-gnb__hub').nth(3).hover();
          await page.locator('.kplant-mega').waitFor({ state: 'visible' });
          await page.waitForTimeout(300);
          await shot(page, `mockup-home-${width}-mega`, false);
        } else {
          await page.locator('.kplant-drawer > summary').click();
          await page.locator('.kplant-drawer__chips a').first().waitFor({ state: 'visible' });
          await shot(page, `mockup-home-${width}-menu`, false);
        }
      }
      await ctx.close();
    }
  } finally {
    await browser.close();
  }
}

main().catch((e) => {
  console.error(e instanceof Error ? e.message : e);
  process.exit(1);
});

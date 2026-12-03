/**
 * 서울케이플란트치과 전용 화면 시험(계획 Task 11) — 본보기에서 가져온 시험이 다루지 않는 이 병원의 것만.
 *  - 홈: 사이트 이름·구조화 데이터 Dentist·원장 3명·오늘 진료 바
 *  - 진료 상세 24쪽: 200 · "부작용과 주의사항" 구역이 펼쳐진 채 80자 이상 · 의료광고 금지 표현 0(정본 config/ad-rules.json)
 *  - 비급여 진료비 표 41줄·기준일, 직원 관리 화면
 *  - 옛 주소(/sub/….php) 301
 *  - 게시 검사: 금지 표현·부작용 구역 없는 진료 상세·예약 게시 모두 403
 */
import { readFileSync } from 'node:fs';
import { expect, test } from '@playwright/test';
import { adHits } from '../../tools/ad-rules/rules';
import { login, restDelete, restPost } from './wp';

const RENDERED = JSON.parse(readFileSync('content/rendered.json', 'utf8')) as Record<string, { title: string; kind: string }>;
const CLINIC_PATHS = Object.entries(RENDERED)
  .filter(([, v]) => v.kind === 'clinic')
  .map(([p]) => p);
const RUN = Date.now().toString(36);

/** HTML → 보이는 글자(스크립트·스타일·주석·태그 뺌). */
function visible(html: string): string {
  return html
    .replace(/<!--[\s\S]*?-->/g, ' ')
    .replace(/<(script|style|noscript)\b[\s\S]*?<\/\1>/gi, ' ')
    .replace(/<[^>]+>/g, ' ')
    .replace(/&nbsp;/g, ' ')
    .replace(/&amp;/g, '&')
    .replace(/\s+/g, ' ');
}

test('홈 — 사이트 이름·Dentist 구조화 데이터·원장 3명·오늘 진료 바·금지 표현 0', async ({ request }) => {
  const res = await request.get('/');
  expect(res.status()).toBe(200);
  const html = await res.text();
  expect(html).toMatch(/<title>[^<]*서울케이플란트치과/);
  expect(html).not.toContain('My WordPress Website');
  const ld = [...html.matchAll(/<script type="application\/ld\+json"[^>]*>([\s\S]*?)<\/script>/g)].map((m) => JSON.stringify(JSON.parse(m[1]))).join('\n');
  expect(ld).toContain('"@type":"Dentist"');
  expect(ld).toContain('032-542-2879');
  expect(ld).toContain('계양대로 32');
  expect((html.match(/kplant-doctor__name[" ]/g) ?? []).length, '원장 3명').toBe(3);
  for (const name of ['강인식', '손지현', '김혜린']) expect(html).toContain(name);
  expect(html).not.toContain('김한영');
  expect(html).toMatch(/kplant-today-bar__text">[^<]+/);
  expect(adHits(visible(html)).map((h) => h.match), '홈 금지 표현').toEqual([]);
});

test('진료 상세 24쪽 — 200 · 부작용 구역 펼쳐진 채 80자 이상 · 금지 표현 0', async ({ request }) => {
  test.setTimeout(600_000);
  expect(CLINIC_PATHS.length).toBe(24);
  for (const path of CLINIC_PATHS) {
    const res = await request.get(`/${path}/`);
    expect(res.status(), path).toBe(200);
    const html = await res.text();
    const main = html.slice(html.indexOf('<main'), html.indexOf('</main>'));
    const at = main.search(/<h2\b[^>]*>\s*부작용과 주의사항\s*<\/h2>/);
    expect(at, `${path}: 부작용 구역 제목`).toBeGreaterThan(-1);
    const rest = main.slice(at).replace(/^<h2\b[^>]*>[\s\S]*?<\/h2>/, '');
    const next = rest.search(/<h2\b/);
    const section = next < 0 ? rest : rest.slice(0, next);
    expect(section, `${path}: 접기·숨김 없음`).not.toMatch(/<details\b|\shidden[\s=>]|display\s*:\s*none/i);
    expect(visible(section).replace(/\s/g, '').length, `${path}: 부작용 구역 글자 수`).toBeGreaterThanOrEqual(80);
    expect(main, `${path}: 빈 "이런 분께" 제목 없음`).not.toMatch(/<h2\b[^>]*>[^<]*<\/h2>\s*<h2\b/);
    expect(adHits(visible(main)).map((h) => h.match), `${path}: 금지 표현`).toEqual([]);
  }
});

test('비급여 진료비 — 표 41줄·기준일, 직원은 관리 화면이 열리고 칼럼 봇은 막힌다', async ({ request, baseURL }) => {
  const html = await (await request.get('/guide/fees/')).text();
  expect((html.match(/class="kplant-fees__amount/g) ?? []).length).toBeGreaterThanOrEqual(41);
  expect(visible(html)).toMatch(/기준일 \d{4}\.\d{2}\.\d{2}/);
  const staff = await login(baseURL!, 'staff1');
  const page = await staff.ctx.get('/wp-admin/admin.php?page=kplant-fees');
  expect(page.status(), '직원 · 비급여 관리 화면').toBe(200);
  expect(await page.text()).toContain('kplant_fees_rows');
  const bot = await login(baseURL!, 'columnbot');
  expect((await bot.ctx.get('/wp-admin/admin.php?page=kplant-fees')).status(), '칼럼 봇').toBe(403);
});

test('옛 주소 /sub/….php 30개 → 301 새 주소(같은 사이트) → 200', async ({ request, baseURL }) => {
  test.setTimeout(600_000);
  const rows = readFileSync('wp-content/plugins/kplant-core/config/redirects.csv', 'utf8').trim().split('\n').slice(1).map((l) => l.split(','));
  expect(rows.length).toBe(30);
  // 30줄 모두: 301 이고, 같은 사이트의 Location 을 따라가면 200.
  // Location 은 대상이 공개면 대상 그대로, 아니면 그 허브나 홈(칼럼 글이 0건이면 /columns/ 는 닫혀 있다 — 공개 목적지 규칙).
  const bad: string[] = [];
  for (const [from, , to] of rows) {
    const res = await request.get(from, { maxRedirects: 0 });
    if (res.status() !== 301) {
      bad.push(`${from} → ${res.status()}(301 아님)`);
      continue;
    }
    const loc = new URL(res.headers()['location'], baseURL);
    if (loc.origin !== new URL(baseURL!).origin) bad.push(`${from} → 다른 사이트 ${loc.href}`);
    const follow = await request.get(loc.href, { maxRedirects: 0 });
    if (follow.status() !== 200) bad.push(`${from} → ${loc.pathname} → ${follow.status()}(200 아님)`);
    const target = await request.get(to.trim(), { maxRedirects: 0 });
    if (target.status() === 200 && loc.pathname !== to.trim()) bad.push(`${from} → ${loc.pathname}(대상 ${to.trim()} 이 공개인데 다른 곳)`);
  }
  expect(bad).toEqual([]);
});

test('게시 검사 — 금지 표현·부작용 구역 없는 진료 상세·예약 게시는 403, 초안은 저장된다', async ({ baseURL }) => {
  const director = await login(baseURL!, 'director1');
  const admin = await login(baseURL!, 'admin');
  const p = (text: string) => `<!-- wp:paragraph -->\n<p>${text}</p>\n<!-- /wp:paragraph -->`;

  const bad = await restPost(director, '/wp/v2/pages', { title: `게시 검사 ${RUN}`, content: p('통증 없이 치료합니다.'), status: 'publish' });
  expect(bad.status, JSON.stringify(bad.body).slice(0, 300)).toBe(403);
  expect(bad.body.code).toBe('kplant_publish_blocked');

  const later = await restPost(director, '/wp/v2/pages', { title: `예약 검사 ${RUN}`, content: p('임플란트 전문 병원입니다.'), status: 'future', date: '2099-01-01T00:00:00' });
  expect(later.status, '예약 게시도 같은 검사').toBe(403);

  const faq = `<!-- wp:kplant/faq {"items":[{"q":"아픈가요?","a":"통증 없이 치료합니다."}]} /-->`;
  const attr = await restPost(director, '/wp/v2/pages', { title: `속성 검사 ${RUN}`, content: faq, status: 'publish' });
  expect(attr.status, '블록 속성 안 글자도 검사').toBe(403);

  const t2 = `<!-- wp:group {"className":"kplant-t2"} -->\n<div class="wp-block-group kplant-t2">${p('치료 설명입니다.')}</div>\n<!-- /wp:group -->`;
  const noSide = await restPost(director, '/wp/v2/pages', { title: `부작용 검사 ${RUN}`, content: t2, status: 'publish' });
  expect(noSide.status, '부작용 구역 없는 진료 상세').toBe(403);
  expect(JSON.stringify(noSide.body.data?.problems ?? [])).toContain('부작용 구역');

  const draft = await restPost(director, '/wp/v2/pages', { title: `초안 검사 ${RUN}`, content: p('통증 없이 치료합니다.'), status: 'draft' });
  expect(draft.status, '초안은 저장').toBe(201);
  const publish = await restPost(director, `/wp/v2/pages/${draft.body.id}`, { status: 'publish' });
  expect(publish.status, '그 초안을 게시하려 하면').toBe(403);
  expect((await restDelete(admin, `/wp/v2/pages/${draft.body.id}?force=true`)).status).toBe(200);
});

// 2026-12-03 "404 떴어" — 공지 목록 머리의 RSS 링크(/notices/feed/)가 404 였다. 화면 크기별로 실제로 보이는 메뉴 링크와
// 머리의 <link>(RSS·canonical) 주소가 모두 200 인지 본다(크롤러 눈 검증 pnpm verify 는 HTML 의 모든 <a>·<link> 를 본다 — 여기는 브라우저 눈).
test('PC(1440) 메가메뉴·바닥글, 모바일(390) 드로어·하단 바 — 보이는 내부 링크 전부 200, 머리 RSS 링크 200', async ({ browser, request, baseURL }) => {
  test.setTimeout(600_000);
  const origin = new URL(baseURL!).origin;
  const inner = (hrefs: (string | null)[]) => [...new Set(hrefs.filter((h): h is string => !!h && h.startsWith(origin)).map((h) => h.split('#')[0]))];
  const found = new Map<string, string>();

  const pc = await browser.newPage({ viewport: { width: 1440, height: 900 } });
  try {
    await pc.goto('/');
    await pc.locator('.kplant-gnb__hub').first().hover();
    await expect(pc.locator('.kplant-mega')).toBeVisible();
    const menu = await pc.locator('.kplant-gnb a').evaluateAll((as) => as.map((a) => (a as HTMLAnchorElement).href));
    expect(menu.length, 'PC 메뉴 링크 수').toBeGreaterThan(20);
    for (const h of inner(menu)) found.set(h, 'PC 메뉴');
    for (const h of inner(await pc.locator('footer a').evaluateAll((as) => as.map((a) => (a as HTMLAnchorElement).href)))) found.set(h, '바닥글');
    for (const h of inner(await pc.locator('.kplant-quick-bar a').evaluateAll((as) => as.map((a) => (a as HTMLAnchorElement).href)))) found.set(h, 'PC 퀵바');
  } finally {
    await pc.close();
  }

  const mobile = await browser.newPage({ viewport: { width: 390, height: 844 } });
  try {
    await mobile.goto('/');
    await mobile.locator('.kplant-drawer summary').click();
    const chips = mobile.locator('.kplant-drawer a');
    await expect(chips.first()).toBeVisible();
    const drawer = await chips.evaluateAll((as) => as.map((a) => (a as HTMLAnchorElement).href));
    expect(drawer.length, '모바일 드로어 링크 수').toBeGreaterThan(20);
    for (const h of inner(drawer)) if (!found.has(h)) found.set(h, '모바일 드로어');
    for (const h of inner(await mobile.locator('.kplant-bottom-bar a').evaluateAll((as) => as.map((a) => (a as HTMLAnchorElement).href)))) if (!found.has(h)) found.set(h, '모바일 하단 바');
  } finally {
    await mobile.close();
  }

  // 머리의 <link>: 홈·공지 목록의 RSS·canonical.
  for (const path of ['/', '/notices/']) {
    const html = await (await request.get(path)).text();
    for (const tag of html.match(/<link\b[^>]*>/g) ?? []) {
      const rel = /\brel=["']([^"']*)["']/.exec(tag)?.[1] ?? '';
      const href = /\bhref=["']([^"']*)["']/.exec(tag)?.[1] ?? '';
      const feed = /alternate/.test(rel) && /rss|atom/i.test(tag);
      if ((feed || /canonical/.test(rel)) && href.startsWith(origin)) found.set(href, `${path} 머리 <link>`);
    }
  }
  expect([...found.keys()], '공지 목록 RSS 링크를 찾았다').toContain(`${origin}/notices/feed/`);

  const bad: string[] = [];
  for (const [href, where] of found) {
    const res = await request.get(href, { maxRedirects: 0 });
    if (res.status() !== 200) bad.push(`${res.status()} ${href} (${where})`);
  }
  expect(bad, `200 이 아닌 링크 — 전체 ${found.size}개`).toEqual([]);
});


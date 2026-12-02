/**
 * Task 7 — 공통 틀(머리·메가메뉴·모바일 드로어·하단 4분할 바·PC 퀵바·바닥글)·홈(T1)·진료 상세(T2).
 *
 * 시험이 쓰는 페이지는 시험이 스스로 맞춘다(ensurePage — 경로로 찾고 없으면 content/sitemap.json 제목으로 만든다).
 * 로컬 시드(dev/mu-plugins/kplant-dev-seed.php)가 있으면 그대로 쓰고, 없어도 같은 결과가 나와야 한다.
 */
import { readFileSync } from 'node:fs';
import { expect, request as playwrightRequest, test, type Browser, type Page } from '@playwright/test';
import { login, publicView, restGet, restPost, type Actor } from './wp';

const RUN = `${Date.now().toString(36)}${Math.random().toString(36).slice(2, 6)}`;
const SITEMAP = JSON.parse(readFileSync(new URL('../../content/sitemap.json', import.meta.url), 'utf8')) as {
  pages: { path: string; title: string; parent: string | null; kind: string; menu_order: number }[];
};
const T2 = 'growth/precocious-puberty-test';
const WIDTHS = [390, 768, 1024, 1440];

// Playground 는 요청이 느리다(페이지 하나 만들기·화면 하나 열기에 수 초) → 시험마다 넉넉히.
test.describe.configure({ timeout: 300_000 });

/** 경로의 페이지를 찾고(없으면 만들고) 상태를 맞춘다. 부모도 같은 방법으로. 반환 = { id, link }. */
async function ensurePage(admin: Actor, path: string, status = 'publish', extra: Record<string, unknown> = {}): Promise<{ id: number; link: string }> {
  const found = await restGet(admin, `/kplant/v1/pages/by-path?path=${encodeURIComponent(path)}`);
  if (found.status === 200) {
    const id = found.body.id as number;
    if (found.body.status !== status || Object.keys(extra).length > 0) {
      const r = await restPost(admin, `/wp/v2/pages/${id}`, { status, ...extra });
      expect(r.status, `${path} 상태 맞추기`).toBe(200);
      return { id, link: r.body.link as string };
    }
    const r = await restGet(admin, `/wp/v2/pages/${id}?context=edit`);
    return { id, link: r.body.link as string };
  }
  expect(found.status, `${path} 조회`).toBe(404);
  const slash = path.lastIndexOf('/');
  const parent = slash > 0 ? (await ensurePage(admin, path.slice(0, slash))).id : 0;
  const entry = SITEMAP.pages.find((p) => p.path === path);
  const r = await restPost(admin, '/wp/v2/pages', {
    title: entry?.title ?? path,
    slug: path.slice(slash + 1),
    parent,
    status,
    menu_order: entry?.menu_order ?? 0,
    ...extra,
  });
  expect(r.status, `${path} 만들기`).toBe(201);
  return { id: r.body.id as number, link: r.body.link as string };
}

/** 이 시험들이 기대는 공개 페이지: 허브 7개 전부 + 하단 바 목적지 + T2 시험 페이지와 형제. */
async function ensureBasics(admin: Actor) {
  for (const hub of SITEMAP.pages.filter((p) => p.kind === 'hub')) await ensurePage(admin, hub.path);
  await ensurePage(admin, 'consult', 'publish', { title: '상담·예약 안내' });
  await ensurePage(admin, 'guide/hours');
  await ensurePage(admin, 'growth/precocious-puberty');
  await ensurePage(admin, T2);
  await ensurePage(admin, 'growth/precocious-puberty-treatment');
}

let admin: Actor;
test.beforeAll(async ({ baseURL }, testInfo) => {
  testInfo.setTimeout(600_000);
  admin = await login(baseURL!, 'admin');
  await ensureBasics(admin);
});

const path = (href: string | null) => (href ? new URL(href, 'http://x').pathname + new URL(href, 'http://x').hash : null);

async function open(browser: Browser, baseURL: string, width: number, javaScriptEnabled = true): Promise<Page> {
  const ctx = await browser.newContext({
    baseURL,
    viewport: { width, height: 900 },
    javaScriptEnabled,
    storageState: { cookies: [], origins: [] },
  });
  return ctx.newPage();
}

test('폭 390·768·1024·1440 — 홈·T2 시험 페이지에 가로 넘침 없음(scrollWidth ≤ clientWidth)', async ({ browser, baseURL }) => {
  for (const width of WIDTHS) {
    const page = await open(browser, baseURL!, width);
    try {
      for (const url of ['/', `/${T2}/`]) {
        const res = await page.goto(url);
        expect(res?.status(), `${url} @${width}`).toBe(200);
        const m = await page.evaluate(() => ({
          scroll: document.documentElement.scrollWidth,
          client: document.documentElement.clientWidth,
          body: document.body.scrollWidth,
        }));
        expect(m.scroll, `${url} @${width} documentElement ${JSON.stringify(m)}`).toBeLessThanOrEqual(m.client);
        expect(m.body, `${url} @${width} body ${JSON.stringify(m)}`).toBeLessThanOrEqual(m.client);
      }
    } finally {
      await page.context().close();
    }
  }
});

// 수정 1차(2026-11-19 대표 "상담 예약문의도 네이버나 카카오플친으로"): 상담 칸은 설정한 네이버·카카오 바로가기일 때만 있다.
// 시험 사이트는 바로가기 주소가 비어 있다(병원 주소 확인 전) → 하단 바 = 전화·진료시간·오시는 길 3칸. 값이 있을 때는 consult.spec.
const HAS_SHORTCUT = false;

test('390 — 하단 바: 바로가기 주소가 없으면 전화·진료시간·오시는 길 3링크가 보이고 우측 퀵바는 숨김', async ({ browser, baseURL }) => {
  const page = await open(browser, baseURL!, 390);
  try {
    await page.goto('/');
    const bar = page.locator('.kplant-bottom-bar');
    await expect(bar).toBeVisible();
    const links = bar.locator('a');
    expect(HAS_SHORTCUT).toBe(false);
    await expect(links).toHaveCount(3);
    for (let i = 0; i < 3; i++) await expect(links.nth(i)).toBeVisible();
    const hrefs = (await links.evaluateAll((as) => as.map((a) => a.getAttribute('href')))).map(path);
    expect(await links.nth(0).getAttribute('href')).toBe('tel:0313227799');
    expect(hrefs.slice(1)).toEqual(['/guide/hours/', '/guide/hours/#map']);
    await expect(links.nth(0)).toContainText('전화');
    await expect(links.nth(1)).toContainText('진료시간');
    await expect(links.nth(2)).toContainText('오시는 길');
    await expect(page.locator('.kplant-quick-bar')).toBeHidden();
    // 고정 바가 본문 끝을 가리지 않는다: 바닥글 마지막 줄까지 스크롤하면 바 위에 있다.
    await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
    const footerBottom = await page.locator('footer').last().evaluate((el) => el.getBoundingClientRect().bottom);
    const barTop = await bar.evaluate((el) => el.getBoundingClientRect().top);
    expect(footerBottom, '바닥글 끝이 하단 바 위').toBeLessThanOrEqual(barTop + 1);
  } finally {
    await page.context().close();
  }
});

test('1440 — 하단 바 숨김 · 우측 퀵바(전화·진료시간·유튜브·블로그·맨 위로 — 바로가기 주소가 없을 때) 보임', async ({ browser, baseURL }) => {
  const page = await open(browser, baseURL!, 1440);
  try {
    await page.goto('/');
    await expect(page.locator('.kplant-bottom-bar')).toBeHidden();
    const quick = page.locator('.kplant-quick-bar');
    await expect(quick).toBeVisible();
    const links = quick.locator('a');
    await expect(links).toHaveCount(5);
    for (let i = 0; i < 5; i++) await expect(links.nth(i)).toBeVisible();
    expect(await links.nth(0).getAttribute('href')).toBe('tel:0313227799');
    expect(path(await links.nth(1).getAttribute('href'))).toBe('/guide/hours/');
    // 유튜브·블로그(대표 지시 2026-11-23) — 병원 채널·블로그, 새 창, rel noopener, 공식 로고.
    for (const [i, href, name] of [
      [2, 'https://www.youtube.com/channel/UC6auCu-6FXG7D-ePFRdua1A', /유튜브/],
      [3, 'https://blog.naver.com/seoulkdent', /블로그/],
    ] as const) {
      expect(await links.nth(i).getAttribute('href')).toBe(href);
      expect(await links.nth(i).getAttribute('target')).toBe('_blank');
      expect(await links.nth(i).getAttribute('rel')).toBe('noopener');
      await expect(links.nth(i)).toHaveAccessibleName(name);
    }
    for (const [i, cls] of [
      [2, 'kplant-logo--youtube'],
      [3, 'kplant-logo--naver-blog'],
    ] as const) {
      const logo = links.nth(i).locator(`img.${cls}`);
      await expect(logo).toBeVisible();
      expect(await logo.evaluate((img) => (img as HTMLImageElement).complete && (img as HTMLImageElement).naturalWidth > 0), `${cls} 로고 그림이 실제로 읽힘`).toBe(true);
    }
    await expect(links.nth(4)).toHaveAccessibleName(/맨 위로/);
    // 퀵바는 본문 폭 바깥 여백에 있다(본문을 가리지 않음).
    const box = await quick.boundingBox();
    const content = await page.locator('.kplant-section__inner').first().boundingBox();
    expect(box && content && box.x >= content.x + content.width, `퀵바 ${JSON.stringify(box)} 본문 ${JSON.stringify(content)}`).toBe(true);
  } finally {
    await page.context().close();
  }
});

test('1440 — 1차 메뉴에 마우스를 올리면 전폭 메가메뉴(허브 7개 열 — 병원 의견 2026-11-19)가 열린다', async ({ browser, baseURL }) => {
  const page = await open(browser, baseURL!, 1440);
  try {
    await page.goto('/');
    const gnb = page.locator('.kplant-gnb');
    await expect(gnb).toBeVisible();
    await expect(page.locator('.kplant-drawer')).toBeHidden();
    const top = gnb.locator('.kplant-gnb__hub');
    await expect(top).toHaveCount(SITEMAP.pages.filter((p) => p.kind === 'hub').length);
    expect(await top.allInnerTexts()).toEqual(SITEMAP.pages.filter((p) => p.kind === 'hub').map((p) => p.title));
    const panel = page.locator('.kplant-mega');
    const firstSub = gnb.locator('.kplant-gnb__sub').first();
    await expect(firstSub).toBeHidden();
    await top.nth(3).hover();
    await expect(panel).toBeVisible();
    await expect(firstSub).toBeVisible();
    await expect(gnb.getByRole('link', { name: '성조숙증 검사', exact: true })).toBeVisible();
    const box = await panel.boundingBox();
    const vw = await page.evaluate(() => document.documentElement.clientWidth);
    expect(box && Math.round(box.x) <= 0 && Math.round(box.x + box.width) >= vw, `전폭 ${JSON.stringify(box)} / ${vw}`).toBe(true);
    // 키보드: 메뉴 링크에 초점이 가면 열린다(focus-within).
    await page.mouse.move(700, 800);
    await page.goto('/');
    await top.nth(0).focus();
    await expect(gnb.locator('.kplant-gnb__sub').first()).toBeVisible();
  } finally {
    await page.context().close();
  }
});

test('390 — 메뉴 버튼 한 번으로 드로어가 열리고 2차 메뉴 칩이 추가 탭 없이 보인다', async ({ browser, baseURL }) => {
  const page = await open(browser, baseURL!, 390);
  try {
    await page.goto('/');
    await expect(page.locator('.kplant-gnb')).toBeHidden();
    const drawer = page.locator('.kplant-drawer');
    const chips = drawer.locator('.kplant-drawer__chips a');
    await expect(chips.first()).toBeHidden();
    await drawer.locator('summary').click();
    await expect(drawer.locator('.kplant-drawer__hub')).toHaveCount(SITEMAP.pages.filter((p) => p.kind === 'hub').length);
    // 공지사항·원장 칼럼은 목적지(Task 9 목록 주소)가 열리기 전엔 메뉴에 없다(수정 1 R03) — 열린 고정 항목 상담만.
    for (const name of ['진료시간·오시는 길·주차', '성조숙증 검사', '상담·예약 안내']) {
      await expect(drawer.locator('.kplant-drawer__chips').getByRole('link', { name, exact: true }), name).toBeVisible();
    }
    const n = await chips.count();
    expect(n).toBeGreaterThan(8);
    for (let i = 0; i < n; i++) await expect(chips.nth(i)).toBeVisible();
    const m = await page.evaluate(() => ({ s: document.documentElement.scrollWidth, c: document.documentElement.clientWidth }));
    expect(m.s, '드로어를 열어도 가로 넘침 없음').toBeLessThanOrEqual(m.c);
  } finally {
    await page.context().close();
  }
});

/** 머리 메가메뉴·드로어·바닥글 사이트맵 각각에서 허브 열 안의 (이름, 경로) 목록. 자바스크립트 없이 HTML 그대로. */
async function menus(browser: Browser, baseURL: string) {
  const page = await open(browser, baseURL, 1440, false);
  try {
    await page.goto(`/?kplant_nc=${Date.now()}`);
    const read = (root: string, hubSel: string, itemSel: string) =>
      page.locator(root).evaluate(
        (el, [hubSel, itemSel]) =>
          [...el.querySelectorAll(hubSel)].map((hub) => ({
            hub: (hub.querySelector('a') as HTMLAnchorElement | null)?.textContent?.trim() ?? '',
            hubHref: new URL((hub.querySelector('a') as HTMLAnchorElement).href).pathname,
            items: [...hub.querySelectorAll(itemSel)].map((a) => ({
              name: a.textContent!.trim(),
              href: new URL((a as HTMLAnchorElement).href).pathname,
            })),
          })),
        [hubSel, itemSel],
      );
    // 메가메뉴: 1차 항목(.kplant-gnb__hub)과 하위 열(.kplant-gnb__sub)은 같은 data-hub 로 짝(패널이 1차 줄과 같은 열 비율 격자).
    const gnb = await page.locator('.kplant-gnb').evaluate((el) =>
      [...el.querySelectorAll<HTMLAnchorElement>('.kplant-gnb__hub')].map((a) => ({
        hub: a.textContent!.trim(),
        hubHref: new URL(a.href).pathname,
        items: [...el.querySelectorAll<HTMLAnchorElement>(`.kplant-gnb__sub[data-hub="${a.dataset.hub}"] a`)].map((s) => ({
          name: s.textContent!.trim(),
          href: new URL(s.href).pathname,
        })),
      })),
    );
    return {
      gnb,
      drawer: await read('.kplant-drawer', '.kplant-drawer__group', '.kplant-drawer__chips a'),
      footer: await read('.kplant-footer-nav', '.kplant-footer-nav__col', '.kplant-footer-nav__sub a'),
    };
  } finally {
    await page.context().close();
  }
}

// 수정 1 R03(코디네이터 Ruling): "목적지가 열린 고정 항목만 소속 허브 아래". Task 9 부터 공지사항(/notices/)·원장 칼럼(/columns/)은
// 그 카테고리에 게시 글이 1건 이상이면 열린다(Routes — 코디네이터 2026-11-15 ③). 열렸으면 소속 허브 하위 맨 끝, 닫혔으면 어디에도 없다.
/** 게시판(카테고리 slug)에 게시 글이 있는가 = 목록 주소가 열렸는가(Task 9). */
async function boardOpen(a: Actor, slug: string): Promise<boolean> {
  const cats = (await restGet(a, `/wp/v2/categories?slug=${slug}`)).body as { id: number }[];
  if (!cats.length) return false;
  const r = await a.ctx.get(`/wp-json/wp/v2/posts?categories=${cats[0].id}&per_page=1&status=publish`, { headers: a.headers });
  return Number(r.headers()['x-wp-total'] ?? '0') > 0;
}

test('고정 메뉴 — 목적지가 열린 고정 항목만 소속 허브 아래 맨 끝: 진료안내 ← 상담·예약 안내(/consult/), 병원소개 ← 공지사항(/notices/, 공지 있을 때), 건강정보 ← 원장 칼럼(/columns/, 칼럼 있을 때) — 머리·드로어·바닥글 모두', async ({ browser, baseURL }) => {
  const open = { notices: await boardOpen(admin, 'notices'), columns: await boardOpen(admin, 'columns') };
  expect(open.notices, '시드 공지 #37 이 있어 공지 목록은 열림').toBe(true);
  const all = await menus(browser, baseURL!);
  const fixed = [
    { hub: '진료안내', name: '상담·예약 안내', href: '/consult/', open: true },
    { hub: '병원소개', name: '공지사항', href: '/notices/', open: open.notices },
    { hub: '건강정보', name: '원장 칼럼', href: '/columns/', open: open.columns },
  ];
  for (const [where, cols] of Object.entries(all)) {
    const col = (hub: string) => cols.find((c) => c.hub === hub);
    for (const f of fixed) {
      if (f.open) {
        expect(col(f.hub)?.items, `${where} ${f.hub}`).toContainEqual({ name: f.name, href: f.href });
        expect(col(f.hub)?.items.at(-1)?.href, `${where} ${f.name}는 ${f.hub} 하위 맨 끝`).toBe(f.href);
      }
      for (const c of cols) {
        if (c.hub !== f.hub || !f.open) expect(c.items.map((i) => i.href), `${where} ${c.hub} — ${f.href}${f.open ? '' : '(닫힘)'}`).not.toContain(f.href);
      }
    }
    expect(cols.map((c) => c.hubHref), `${where} 허브 순서`).toEqual(
      SITEMAP.pages.filter((p) => p.kind === 'hub').map((p) => `/${p.path}/`),
    );
  }
});

test('초안 페이지는 메뉴에 없고, 게시하면 다음 요청부터 머리·드로어·바닥글 메뉴에 나온다', async ({ browser, baseURL }) => {
  const health = await ensurePage(admin, 'health');
  const title = `T7 초안 ${RUN}`;
  const created = await restPost(admin, '/wp/v2/pages', { title, slug: `t7-draft-${RUN}`, parent: health.id, status: 'draft', menu_order: 85 });
  expect(created.status).toBe(201);
  const href = `/health/t7-draft-${RUN}/`;
  const has = (cols: { hub: string; items: { name: string; href: string }[] }[]) =>
    cols.find((c) => c.hub === '건강정보')?.items.some((i) => i.name === title && i.href === href) ?? false;
  try {
    const before = await menus(browser, baseURL!);
    expect([has(before.gnb), has(before.drawer), has(before.footer)], '초안은 어디에도 없음').toEqual([false, false, false]);
    expect((await publicView(baseURL!, `${baseURL}/`)).html).not.toContain(title);

    const pub = await restPost(admin, `/wp/v2/pages/${created.body.id}`, { status: 'publish' });
    expect(pub.status).toBe(200);
    const after = await menus(browser, baseURL!);
    expect([has(after.gnb), has(after.drawer), has(after.footer)], '게시 뒤 셋 다 있음').toEqual([true, true, true]);
    // menu_order 85 → 건강정보에서 자주 묻는 질문(80)과 의학 용어 사전(90) 사이(둘이 게시돼 있으면).
    const items = after.gnb.find((c) => c.hub === '건강정보')!.items.map((i) => i.href);
    const at = items.indexOf(href);
    if (items.includes('/health/faq/')) expect(at).toBeGreaterThan(items.indexOf('/health/faq/'));
    if (items.includes('/health/glossary/')) expect(at).toBeLessThan(items.indexOf('/health/glossary/'));
    // 원장 칼럼(고정 항목)은 열렸을 때만(Task 9 — 칼럼 1건 이상), 열렸으면 새 페이지보다 뒤 맨 끝.
    if (items.includes('/columns/')) expect(items.at(-1), '고정 항목 원장 칼럼은 맨 끝').toBe('/columns/');
  } finally {
    await restPost(admin, `/wp/v2/pages/${created.body.id}`, { status: 'draft' });
  }
});

test('T2 시험 페이지 — 자바스크립트 없이 HTML 에 서브 비주얼(1차 메뉴명)·브레드크럼·형제 탭·H1 1개·이전/다음 링크', async ({ browser, baseURL }) => {
  const page = await open(browser, baseURL!, 1440, false);
  try {
    const res = await page.goto(`/${T2}/`);
    expect(res?.status()).toBe(200);
    await expect(page.locator('.kplant-subvisual')).toContainText('성장·성조숙증');
    expect(await page.locator('.kplant-subvisual h1').count(), '서브 비주얼은 H1 아님').toBe(0);
    await expect(page.locator('h1')).toHaveCount(1);

    const crumbs = page.locator('nav.kplant-breadcrumb');
    await expect(crumbs).toBeVisible();
    const crumbLinks = await crumbs.locator('a').evaluateAll((as) => as.map((a) => [a.textContent!.trim(), new URL((a as HTMLAnchorElement).href).pathname]));
    expect(crumbLinks).toEqual([
      ['홈', '/'],
      ['성장·성조숙증', '/growth/'],
    ]);
    await expect(crumbs.locator('[aria-current="page"]')).toHaveText('성조숙증 검사');

    const tabs = page.locator('nav.kplant-tabs');
    const tabHrefs = await tabs.locator('a').evaluateAll((as) => as.map((a) => new URL((a as HTMLAnchorElement).href).pathname));
    expect(tabHrefs).toEqual(expect.arrayContaining(['/growth/precocious-puberty/', `/${T2}/`, '/growth/precocious-puberty-treatment/']));
    await expect(tabs.locator('a[aria-current="page"]')).toHaveText('성조숙증 검사');

    const pn = page.locator('nav.kplant-prevnext');
    expect(path(await pn.locator('a[rel="prev"]').getAttribute('href'))).toBe('/growth/precocious-puberty/');
    expect(path(await pn.locator('a[rel="next"]').getAttribute('href'))).toBe('/growth/precocious-puberty-treatment/');
    await expect(pn.locator('a[rel="prev"]')).toContainText('성조숙증 증상·자가 체크');
    // 다음 = content/sitemap.json 의 지금 제목 "성조숙증 치료"(b65e54b 에서 원고 제목에 맞춤). 링크 글자 = "다음" + 제목.
    await expect(pn.locator('a[rel="next"]')).toHaveText(/^\s*다음\s*성조숙증 치료\s*$/);

    // 관련 페이지(템플릿 — 수정 3): 같은 1차 허브(성장)의 게시된 하위 메뉴 순서 앞 3개, 자기 제외.
    const related = await page.locator('section.kplant-related a').evaluateAll((as) => as.map((a) => new URL((a as HTMLAnchorElement).href).pathname));
    expect(related.length, '관련 페이지 3개').toBe(3);
    expect(related.every((p) => p.startsWith('/growth/') && p !== `/${T2}/`), `관련 = 성장 허브 하위·자기 제외 ${JSON.stringify(related)}`).toBe(true);
    await expect(page.locator('.kplant-cta--band'), '예약·전화 띠 1개(템플릿)').toHaveCount(1);

    // 화면 순서: 서브 비주얼 → 브레드크럼 → 형제 탭 → H1 → … → FAQ(본문 끝) → 관련 → 예약·전화(템플릿) → 이전/다음
    const order = await page.evaluate(() =>
      ['.kplant-subvisual', 'nav.kplant-breadcrumb', 'nav.kplant-tabs', 'h1', '.kplant-sec-faq', 'section.kplant-related', '.kplant-cta--band', 'nav.kplant-prevnext'].map((s) => {
        const el = document.querySelector(s)!;
        return el.getBoundingClientRect().top + window.scrollY;
      }),
    );
    expect([...order].sort((a, b) => a - b)).toEqual(order);
  } finally {
    await page.context().close();
  }
  // 구조화 데이터의 브레드크럼 = 화면 브레드크럼.
  const v = await publicView(baseURL!, `${baseURL}/${T2}/`);
  const graph = (JSON.parse(v.jsonLd.split('\n')[0])['@graph'] ?? []) as any[];
  const list = graph.find((n) => n['@type'] === 'BreadcrumbList');
  expect(list.itemListElement.map((i: any) => [i.item.name, new URL(i.item['@id']).pathname])).toEqual([
    ['홈', '/'],
    ['성장·성조숙증', '/growth/'],
    ['성조숙증 검사', `/${T2}/`],
  ]);
});

test('패턴 kplant/clinic-detail(T2) — 본문 섹션 순서: 핵심 답변 → 원리 → 과정 → 비교 표 → 이런 분께 → 정보표 → FAQ(Rank Math)까지(관련·예약·전화·출처는 템플릿 page.html — 수정 3)', async () => {
  const r = await restGet(admin, '/wp/v2/block-patterns/patterns');
  expect(r.status).toBe(200);
  const pattern = (r.body as { name: string; content: string }[]).find((p) => p.name === 'kplant/clinic-detail');
  expect(pattern, 'kplant/clinic-detail 등록').toBeTruthy();
  const marks = [
    'kplant-answer',
    'kplant-sec-principle',
    'kplant-sec-process',
    'kplant-sec-compare',
    'kplant-sec-audience',
    'kplant-sec-info',
    'wp:rank-math/faq-block',
  ];
  const at = marks.map((m) => pattern!.content.indexOf(m));
  expect(at.every((i) => i >= 0), JSON.stringify(Object.fromEntries(marks.map((m, i) => [m, at[i]])))).toBe(true);
  expect([...at].sort((a, b) => a - b)).toEqual(at);
  for (const tail of ['wp:kplant/related', 'wp:kplant/cta', 'wp:kplant/sources']) {
    expect(pattern!.content, `${tail} 는 본문에 없음(템플릿이 그린다 — 본문이면 원장 검토 지문 허용 목록 밖)`).not.toContain(tail);
  }
  expect(pattern!.content).toContain('wp:kplant/review-badge');
  expect((pattern!.content.match(/"level":1/g) ?? []).length, 'H1 1개(질문형)').toBe(1);
});

test('링크 목적지가 비공개면 공개 목적지 규칙 — 브레드크럼·메뉴의 비공개 허브는 홈, 비공개 상담은 진료안내 허브', async ({ browser, baseURL }) => {
  const adult = await ensurePage(admin, 'adult');
  const child = await restPost(admin, '/wp/v2/pages', { title: `T7 공개 하위 ${RUN}`, slug: `t7-pub-${RUN}`, parent: adult.id, status: 'publish', menu_order: 990 });
  expect(child.status).toBe(201);
  const consult = await ensurePage(admin, 'consult');
  try {
    expect((await restPost(admin, `/wp/v2/pages/${adult.id}`, { status: 'draft' })).status).toBe(200);
    expect((await restPost(admin, `/wp/v2/pages/${consult.id}`, { status: 'draft' })).status).toBe(200);
    const page = await open(browser, baseURL!, 1440, false);
    try {
      await page.goto(new URL(child.body.link).pathname);
      // 비공개 조상(허브)은 화면·JSON-LD 양쪽에서 생략(수정 1 R04) — 홈 링크로 바꾼 허브 이름을 남기지 않는다.
      const crumbHrefs = await page.locator('nav.kplant-breadcrumb a').evaluateAll((as) => as.map((a) => [a.textContent!.trim(), new URL((a as HTMLAnchorElement).href).pathname]));
      expect(crumbHrefs).toEqual([['홈', '/']]);
      await expect(page.locator('nav.kplant-breadcrumb [aria-current="page"]')).toHaveText(`T7 공개 하위 ${RUN}`);
      const sub = page.locator('.kplant-gnb__sub').filter({ has: page.locator(`a[href*="t7-pub-${RUN}"]`) });
      expect(await sub.getAttribute('data-hub'), '게시된 하위는 비공개 허브 열에 그대로').toBe('adult');
      const hubLink = page.locator('.kplant-gnb__hub[data-hub="adult"]');
      await expect(hubLink).toHaveText('성인 진료');
      expect(new URL((await hubLink.getAttribute('href'))!).pathname, '비공개 허브 메뉴 링크 → 홈').toBe('/');
      const consultLink = page.locator('.kplant-gnb__sub a', { hasText: '상담·예약 안내' });
      expect(new URL((await consultLink.getAttribute('href'))!).pathname, '비공개 상담 → 진료안내').toBe('/guide/');
      // 수정 1차: 하단 바·예약 단추는 /consult/ 로 가지 않는다(네이버·카카오 바로가기 또는 전화만).
      const bottomHrefs = await page.locator('.kplant-bottom-bar a').evaluateAll((as) => as.map((a) => (a as HTMLAnchorElement).getAttribute('href') ?? ''));
      expect(bottomHrefs.filter((h) => /\/(consult|guide)\/$/.test(new URL(h, 'http://x').pathname)), '하단 바에 상담 페이지 링크 없음').toEqual([]);
      const html = await page.content();
      expect(html, '비공개 페이지 주소가 링크로 나가지 않음').not.toContain('href="' + new URL('/adult/', baseURL).href + '"');
    } finally {
      await page.context().close();
    }
  } finally {
    await restPost(admin, `/wp/v2/pages/${adult.id}`, { status: 'publish' });
    await restPost(admin, `/wp/v2/pages/${consult.id}`, { status: 'publish' });
    await restPost(admin, `/wp/v2/pages/${child.body.id}`, { status: 'draft' });
  }
});

test('홈(T1) — 구역 순서(히어로 → 보호자 고민 6칸 → 오늘 진료·진료시간 → 의료진 → 클리닉 카드 → 원내 사진 → 소식 → 자주 묻는 질문 → 오시는 길), JS 없이 오늘 진료 바·전화·상담 링크, 글자 이미지·금지 문구 없음', async ({ baseURL }) => {
  // 소식 보드는 글이 0건이면 숨는다 → 시험용 공지 1건(끝나면 지움).
  const notices = (await restGet(admin, '/wp/v2/categories?slug=notices')).body as { id: number }[];
  expect(notices.length, '공지 카테고리').toBe(1);
  const notice = await restPost(admin, '/wp/v2/posts', { title: `T7 공지 ${RUN}`, status: 'publish', categories: [notices[0].id], content: '<!-- wp:paragraph --><p>시험</p><!-- /wp:paragraph -->' });
  expect(notice.status).toBe(201);
  try {
    const v = await publicView(baseURL!, `${baseURL}/`);
    expect(v.status).toBe(200);
    const sections = ['kplant-home-hero', 'kplant-home-concerns', 'kplant-home-hours', 'kplant-home-doctors', 'kplant-home-clinics', 'kplant-home-tour', 'kplant-home-board', 'kplant-home-faq', 'kplant-home-location'];
    const order = sections.map((c) => v.html.search(new RegExp(`class="[^"]*\\b${c}\\b`)));
    expect(order.every((i) => i >= 0), JSON.stringify(Object.fromEntries(sections.map((c, i) => [c, order[i]])))).toBe(true);
    expect([...order].sort((a, b) => a - b)).toEqual(order);
    expect(v.html).toContain(`T7 공지 ${RUN}`);
    expect(v.html).toMatch(/오늘 (진료|휴진)/);
    expect(v.html).toContain('tel:0313227799');
    expect(v.html).toContain('/consult/');
    expect(v.html).toMatch(/wp-content\/themes\/kplant\//);
    expect((v.html.match(/application\/ld\+json/g) ?? []).length, 'ld+json 1개').toBe(1);
    expect((v.html.match(/<h1[\s>]/g) ?? []).length, 'H1 1개').toBe(1);
    expect(v.html, '화면 글자 <br />').not.toMatch(/&lt;br\s*\/?&gt;/);
    // 계획 금지 문자열 + 근거 확인 전 문구(content-inventory C1·C9·C13·C25) + 병원 확인 대상(코디네이터 Ruling ④).
    // 정헌종 원장은 대표 결정(2026-11-25)으로 일요일 진료 원장 설정 값이 되어 홈 진료시간 표에만 나온다 — 금지 목록에서 빼고 자리를 확인한다.
    for (const banned of ['000-0000', 'HS신경외과', '박희승', 'hs-spine', '365일', '5인 의사', '83배', '100% 선착순', '108종', '72대', '오후 2~3시']) {
      expect(v.html, banned).not.toContain(banned);
    }
    const hoursStart = v.html.search(/class="[^"]*\bkplant-home-hours\b/);
    const hoursSection = hoursStart < 0 ? '' : v.html.slice(hoursStart, v.html.search(/class="[^"]*\bkplant-home-doctors\b/));
    expect(hoursSection, '홈 진료시간 표에 일요일 진료 원장(설정 값 — 매주 일요일, 대표 2026-11-26)').toContain('<th scope="row">일요일 진료</th><td>매주 일요일 정헌종 원장 · 매월 마지막주 일요일 휴진</td>');
    // 화면 글자 기준(구조화 데이터 <script> 제외 — 정헌종 원장 Physician 노드는 JSON-LD 에 있다, agy Neon P3 2026-11-26).
    const visible = v.html.replace(/<script(?:\s[^>]*)?>[\s\S]*?<\/script>/gi, ' ');
    expect(visible.split('정헌종').length - 1, '정헌종은 화면에서 진료시간 표 한 곳에만').toBe(hoursSection.split('정헌종').length - 1);
    expect(hoursSection.split('정헌종').length - 1, '진료시간 표에 한 번').toBe(1);
    const imgs = [...v.html.matchAll(/<img\s[^>]*src="([^"]+)"[^>]*>/g)].map((m) => m[1]);
    expect(imgs.length).toBeGreaterThan(0);
    expect(imgs.every((s) => s.includes('/wp-content/themes/kplant/assets/img/')), JSON.stringify(imgs)).toBe(true);
    expect(imgs.filter((s) => /slide|banner|timetable|poster/i.test(s)), '글자 이미지 없음').toEqual([]);
  } finally {
    await admin.ctx.delete(`/wp-json/wp/v2/posts/${notice.body.id}?force=true`, { headers: admin.headers });
  }
});

test('스크롤로 글이 흐려지는 애니메이션·고정폭 없음 — 테마 CSS 점검', async ({ baseURL }) => {
  const ctx = await playwrightRequest.newContext({ baseURL });
  try {
    const css = await (await ctx.get('/wp-content/themes/kplant/assets/css/site.css')).text();
    expect(css.length).toBeGreaterThan(1000);
    // 선언만 본다 — 미디어 쿼리 조건 "(min-width: 1200px)"는 고정 폭이 아니다.
    expect(css, '고정 최소 폭 없음').not.toMatch(/(?<!\()\bmin-width\s*:\s*\d{4}px/);
    expect(css, '고정 폭 없음(max-width 만)').not.toMatch(/(?<![-\w])width\s*:\s*\d{4}px/);
    expect(css).not.toMatch(/animation-timeline|scroll-timeline|view-timeline/);
    expect(css).toMatch(/prefers-reduced-motion/);
  } finally {
    await ctx.dispose();
  }
});

// ─────────────────────────────────────────────────────────────────────────────
// Task 7 수정 1 — Codex 교차 검증 R01~R08(logs/t7-codex/t7-cross-qa.txt §5, 코디네이터 Ruling)
// ─────────────────────────────────────────────────────────────────────────────

/** 이 요소가 [inert] 안에 있나(자기 자신 포함). */
const inertOf = (page: Page, selectors: string[]) =>
  page.evaluate((sels) => sels.map((s) => [s, !!document.querySelector(s)?.closest('[inert]')] as [string, boolean]), selectors);

test('R01 390 드로어 — 열린 동안 뒤쪽(머리 나머지·본문·바닥글·하단 바)은 inert, Tab·Shift+Tab 은 패널 안에서 순환, Escape 로 닫고 여는 버튼으로 초점 복귀 / JS 없으면 기본 details 그대로', async ({ browser, baseURL }) => {
  const behind = ['.kplant-header__logo', '.kplant-topbar', 'main', 'footer.kplant-site-footer', '.kplant-bottom-bar'];
  const page = await open(browser, baseURL!, 390);
  try {
    await page.goto('/');
    const drawer = page.locator('.kplant-drawer');
    const toggle = drawer.locator('summary');
    const inside = () => page.evaluate(() => !!document.activeElement?.closest('.kplant-drawer'));
    expect((await inertOf(page, behind)).filter(([, v]) => v), '닫혀 있을 때 inert 없음').toEqual([]);

    // details 의 toggle 이벤트는 open 이 바뀐 뒤 비동기로 온다 → inert 상태는 poll 로 본다.
    const inertCount = () => page.evaluate(() => document.querySelectorAll('[inert]').length);
    await toggle.focus();
    await page.keyboard.press('Enter');
    await expect(drawer).toHaveJSProperty('open', true);
    await expect(toggle).toBeFocused();
    await expect.poll(() => inertOf(page, behind), { message: '열린 동안 뒤쪽은 포커스 대상 밖' }).toEqual(behind.map((s) => [s, true]));
    expect((await inertOf(page, ['.kplant-drawer__panel']))[0][1], '패널 자신은 inert 아님').toBe(false);

    // Shift+Tab: 여는(닫는) 버튼에서 뒤쪽 로고로 나가지 않고 패널 마지막 링크로.
    await page.keyboard.press('Shift+Tab');
    expect(await inside(), 'Shift+Tab 뒤 초점이 패널 안').toBe(true);
    const last = drawer.locator('a').last();
    await expect(last).toBeFocused();
    // Tab: 마지막 링크에서 뒤쪽 본문 전화로 나가지 않고 처음(닫기 버튼)으로.
    await page.keyboard.press('Tab');
    await expect(toggle).toBeFocused();
    // 한 바퀴 내내 패널 안.
    const n = await drawer.locator('summary, a').count();
    for (let i = 0; i < n + 1; i++) {
      await page.keyboard.press('Tab');
      expect(await inside(), `Tab ${i + 1}번째 — 패널 안`).toBe(true);
    }
    await expect(drawer).toHaveJSProperty('open', true);

    // Escape: 닫고 여는 버튼으로 초점, 뒤쪽 inert 해제.
    await drawer.locator('.kplant-drawer__chips a').first().focus();
    await page.keyboard.press('Escape');
    await expect(drawer).toHaveJSProperty('open', false);
    await expect(toggle).toBeFocused();
    await expect.poll(inertCount, { message: '닫으면 inert 0' }).toBe(0);

    // 마우스로 다시 열고 닫아도(요약 버튼) inert 가 남지 않는다.
    await toggle.click();
    await expect(drawer).toHaveJSProperty('open', true);
    await expect.poll(async () => (await inertOf(page, ['main']))[0][1], { message: '마우스로 열어도 본문 inert' }).toBe(true);
    await toggle.click();
    await expect(drawer).toHaveJSProperty('open', false);
    await expect.poll(inertCount, { message: '마우스로 닫으면 inert 0' }).toBe(0);
  } finally {
    await page.context().close();
  }

  // JS 없음 — 기본 details 로 열리고 링크가 보이며 inert 는 없다(점진 향상).
  const plain = await open(browser, baseURL!, 390, false);
  try {
    await plain.goto('/');
    await plain.locator('.kplant-drawer summary').click();
    await expect(plain.locator('.kplant-drawer__chips a').first()).toBeVisible();
    expect(await plain.evaluate(() => document.querySelectorAll('[inert]').length)).toBe(0);
  } finally {
    await plain.context().close();
  }
});

test('R02 390 T2 — 첫 표시 때 현재 형제 탭(성조숙증 검사)이 탭 줄 안에 보이고, 페이지 세로 위치는 움직이지 않는다', async ({ browser, baseURL }) => {
  const page = await open(browser, baseURL!, 390);
  try {
    await page.goto(`/${T2}/`);
    const tabs = page.locator('nav.kplant-tabs');
    await expect(tabs.locator('a[aria-current="page"]')).toHaveText('성조숙증 검사');
    const where = () =>
      page.evaluate(() => {
        const nav = document.querySelector('nav.kplant-tabs')!.getBoundingClientRect();
        const cur = document.querySelector('nav.kplant-tabs a[aria-current="page"]')!.getBoundingClientRect();
        return { navLeft: nav.left, navRight: nav.right, curLeft: cur.left, curRight: cur.right, scrollY: window.scrollY };
      });
    await expect
      .poll(
        async () => {
          const w = await where();
          return w.curLeft >= w.navLeft - 0.5 && w.curRight <= w.navRight + 0.5;
        },
        { message: `현재 탭 상자가 탭 줄 안 ${JSON.stringify(await where())}` },
      )
      .toBe(true);
    const w = await where();
    expect(w.scrollY, `세로 스크롤 그대로 ${JSON.stringify(w)}`).toBe(0);
    const m = await page.evaluate(() => ({ s: document.documentElement.scrollWidth, c: document.documentElement.clientWidth }));
    expect(m.s, '가로 넘침 없음').toBeLessThanOrEqual(m.c);
  } finally {
    await page.context().close();
  }
});

test('R03 — 목적지가 없는(게시 글 0건) 원장 칼럼(/columns/) 링크는 홈·T2 어디에도 없다(머리·드로어·바닥글·소식 더보기). 글이 있는 공지사항(/notices/)·열린 상담(/consult/)은 있다(Task 9)', async ({ browser, baseURL }) => {
  // 칼럼 게시 글을 잠시 초안으로(끝나면 되돌림) → 칼럼 목록 닫힘. 소식 보드가 보이도록 공지 1건(끝나면 지움).
  const columns = (await restGet(admin, '/wp/v2/categories?slug=columns')).body as { id: number }[];
  const live = ((await restGet(admin, `/wp/v2/posts?categories=${columns[0].id}&status=publish&per_page=100&_fields=id`)).body as { id: number }[]).map((p) => p.id);
  for (const id of live) expect((await restPost(admin, `/wp/v2/posts/${id}`, { status: 'draft' })).status).toBe(200);
  const notices = (await restGet(admin, '/wp/v2/categories?slug=notices')).body as { id: number }[];
  const notice = await restPost(admin, '/wp/v2/posts', { title: `T7 R03 공지 ${RUN}`, status: 'publish', categories: [notices[0].id], content: '<!-- wp:paragraph --><p>시험</p><!-- /wp:paragraph -->' });
  expect(notice.status).toBe(201);
  try {
    for (const url of ['/', `/${T2}/`]) {
      const v = await publicView(baseURL!, `${baseURL}${url}`);
      expect(v.status, url).toBe(200);
      const hrefs = [...v.html.matchAll(/<a\b[^>]*\bhref="([^"]*)"/g)].map((m) => new URL(m[1].replace(/&amp;/g, '&'), baseURL).pathname);
      expect(hrefs.filter((h) => /^\/columns(\/|$)/.test(h)), `${url} 칼럼 목록 링크 0개`).toEqual([]);
      expect(hrefs, `${url} 공지 목록 링크`).toContain('/notices/');
      expect(hrefs, `${url} 상담 링크`).toContain('/consult/');
    }
    const home = (await publicView(baseURL!, `${baseURL}/`)).html;
    expect(home, '보드의 공지 글은 그대로').toContain(`T7 R03 공지 ${RUN}`);
    expect(home.match(/<a\b[^>]*class="[^"]*kplant-board__more[^"]*"[^>]*>/g)?.map((a) => a.match(/href="([^"]*)"/)?.[1]), '소식 더보기 = 공지 목록만').toEqual([`${baseURL}/notices/`]);
    const all = await menus(browser, baseURL!);
    for (const [where, cols] of Object.entries(all)) {
      const names = cols.flatMap((c) => c.items.map((i) => i.name));
      expect(names, `${where} 공지사항 항목 있음`).toContain('공지사항');
      expect(names, `${where} 원장 칼럼 항목 없음`).not.toContain('원장 칼럼');
    }
  } finally {
    await admin.ctx.delete(`/wp-json/wp/v2/posts/${notice.body.id}?force=true`, { headers: admin.headers });
    for (const id of live) await restPost(admin, `/wp/v2/posts/${id}`, { status: 'publish' });
  }
});

test('R04 — 성장 허브가 초안이면 T2 화면 브레드크럼과 JSON-LD BreadcrumbList 가 같은 항목(이름·주소·순서) — 비공개 허브는 양쪽에서 생략', async ({ browser, baseURL }) => {
  const growth = await ensurePage(admin, 'growth');
  const t2 = await ensurePage(admin, T2);
  try {
    expect((await restPost(admin, `/wp/v2/pages/${growth.id}`, { status: 'draft' })).status).toBe(200);
    const page = await open(browser, baseURL!, 1440, false);
    let screen: [string, string][] = [];
    try {
      const res = await page.goto(`/${T2}/`);
      expect(res?.status()).toBe(200);
      screen = await page.locator('nav.kplant-breadcrumb li').evaluateAll((lis) =>
        lis.map((li) => {
          const a = li.querySelector('a');
          return [li.textContent!.trim(), new URL(a ? a.href : location.href).pathname] as [string, string];
        }),
      );
    } finally {
      await page.context().close();
    }
    const v = await publicView(baseURL!, t2.link);
    const graph = (JSON.parse(v.jsonLd.split('\n')[0])['@graph'] ?? []) as any[];
    const list = graph.find((n) => n['@type'] === 'BreadcrumbList');
    const ld = (list?.itemListElement ?? []).map((i: any) => [i.item.name, new URL(i.item['@id']).pathname]);
    expect(screen, '화면 = JSON-LD').toEqual(ld);
    expect(screen).toEqual([
      ['홈', '/'],
      ['성조숙증 검사', `/${T2}/`],
    ]);
  } finally {
    await restPost(admin, `/wp/v2/pages/${growth.id}`, { status: 'publish' });
  }
});

test('R05 T2 FAQ — details/summary 아코디언: 첫 질문만 펼침, 답 본문은 HTML 에 그대로, FAQPage JSON-LD 그대로, JS 없이 키보드로 열고 닫힘', async ({ browser, baseURL }) => {
  const v = await publicView(baseURL!, `${baseURL}/${T2}/`);
  const graph = (JSON.parse(v.jsonLd.split('\n')[0])['@graph'] ?? []) as any[];
  const faqPage = graph.find((n) => ([] as string[]).concat(n['@type']).includes('FAQPage'));
  const questions = (faqPage?.mainEntity ?? []) as { name: string; acceptedAnswer: { text: string } }[];
  expect(questions.length, 'FAQPage 질문 4~6개').toBeGreaterThanOrEqual(4);

  const page = await open(browser, baseURL!, 390, false);
  try {
    await page.goto(`/${T2}/`);
    const items = page.locator('.kplant-sec-faq details');
    await expect(items).toHaveCount(questions.length);
    const state = await items.evaluateAll((ds) =>
      ds.map((d) => ({
        open: (d as HTMLDetailsElement).open,
        q: d.querySelector(':scope > summary')?.textContent?.trim() ?? null,
        a: d.querySelector('.rank-math-answer')?.textContent?.replace(/\s+/g, ' ').trim() ?? '',
        id: d.id,
      })),
    );
    expect(state.map((s) => s.open), '첫 질문만 펼침').toEqual(state.map((_, i) => i === 0));
    expect(state.map((s) => s.q), '요약 = FAQPage 질문').toEqual(questions.map((q) => q.name));
    for (const [i, s] of state.entries()) {
      expect(s.a, `답 ${i + 1} 이 HTML 에(접혀 있어도)`).toContain(questions[i].acceptedAnswer.text.replace(/<[^>]+>/g, '').trim());
      expect(s.id, '질문 주소 앵커(#faq-n) 유지').toBe(`faq-${i + 1}`);
    }
    // 키보드(자바스크립트 없음): 둘째 질문 요약에 초점 → Enter 열림 → Enter 닫힘 → Space 열림.
    const second = items.nth(1);
    await second.locator('summary').focus();
    await page.keyboard.press('Enter');
    await expect(second).toHaveJSProperty('open', true);
    await expect(second.locator('.rank-math-answer')).toBeVisible();
    await page.keyboard.press('Enter');
    await expect(second).toHaveJSProperty('open', false);
    await expect(second.locator('.rank-math-answer')).toBeHidden();
    await page.keyboard.press('Space');
    await expect(second).toHaveJSProperty('open', true);
  } finally {
    await page.context().close();
  }
});

test('R06 T2 비교표 — 원문이 묶음으로 말한 시간·금식은 특정 검사 열에 없고 표 아래 "골연령판독·호르몬 검사 공통 안내(원문)" 한 줄, 가격은 원문 비급여 항목명(병원 확인 전 표시 [미확인]은 공개 화면에 없음 — Task 8 수정 1 F5)', async ({ browser, baseURL }) => {
  const page = await open(browser, baseURL!, 1440, false);
  try {
    await page.goto(`/${T2}/`);
    const sec = page.locator('.kplant-sec-compare');
    const cells = await sec.locator('table tbody tr').evaluateAll((trs) => trs.map((tr) => [...tr.querySelectorAll('td')].map((td) => td.textContent!.trim())));
    expect(cells.length).toBeGreaterThan(0);
    for (const row of cells) {
      for (const cell of row.slice(1)) {
        expect(cell, `검사 열 칸 "${row[0]}"`).not.toMatch(/2시간|8시간|금식|10~40만원/);
      }
    }
    const note = sec.locator('.kplant-table-note');
    await expect(note.first()).toContainText('골연령판독·호르몬 검사 공통 안내(원문)');
    await expect(note.first()).toContainText('검사시간은 2시간 정도 소요됩니다.');
    await expect(note.first()).toContainText('검사 전 8시간 금식하고 오셔야 합니다.');
    const price = note.filter({ hasText: '10~40만원' });
    await expect(price).toHaveCount(1);
    await expect(price).toContainText('"성조숙증"');
    await expect(price).not.toContainText('[미확인]');
    await expect(sec, '비교표 구역 — [미확인] 없음').not.toContainText('[미확인]');
  } finally {
    await page.context().close();
  }
});

test('R08 390 — 드로어 허브·칩, 홈 클리닉 카드 링크의 누르는 높이 44px 이상, 가로 넘침 없음', async ({ browser, baseURL }) => {
  const page = await open(browser, baseURL!, 390);
  const heights = (sel: string) =>
    page.locator(sel).evaluateAll((as) => as.map((a) => [a.textContent!.trim(), Math.round(a.getBoundingClientRect().height * 10) / 10] as [string, number]));
  const short = (rows: [string, number][]) => rows.filter(([, h]) => h < 44);
  try {
    await page.goto('/');
    const m0 = await page.evaluate(() => ({ s: document.documentElement.scrollWidth, c: document.documentElement.clientWidth }));
    expect(m0.s, '홈 가로 넘침 없음').toBeLessThanOrEqual(m0.c);
    const cards = await heights('.kplant-clinic-card__title a, .kplant-clinic-card__links a');
    expect(cards.length).toBeGreaterThan(0);
    expect(short(cards), '홈 클리닉 카드 링크 높이 < 44px').toEqual([]);
    await page.locator('.kplant-drawer summary').click();
    await expect(page.locator('.kplant-drawer__chips a').first()).toBeVisible();
    const drawer = await heights('.kplant-drawer__hub, .kplant-drawer__chips a');
    expect(drawer.length).toBeGreaterThan(8);
    expect(short(drawer), '드로어 허브·칩 높이 < 44px').toEqual([]);
    const m = await page.evaluate(() => ({ s: document.documentElement.scrollWidth, c: document.documentElement.clientWidth }));
    expect(m.s, '드로어를 열어도 가로 넘침 없음').toBeLessThanOrEqual(m.c);
  } finally {
    await page.context().close();
  }
});

// ── 수정 1차(병원 의견·대표 지시 2026-11-19) ───────────────────────────────────────────────

test('수정 1차 — 맨 위 띠·홈 체크 목록에 "매주 월요일 휴진"(JS 없이, 진료시간 설정에서 계산)', async ({ baseURL }) => {
  const v = await publicView(baseURL!, `${baseURL}/`);
  const note = v.html.match(/<p[^>]*class="[^"]*kplant-topbar__note[^"]*"[^>]*>([^<]*)<\/p>/g) ?? [];
  expect(note.length, '띠 + 히어로 체크 목록 2곳').toBe(2);
  for (const n of note) {
    expect(n, '월요일(공휴일 포함) 휴진').toContain('매주 월요일(공휴일 포함) 휴진');
    expect(n).toContain('매월 마지막주 일요일 휴진');
  }
});

test('수정 1차 — 홈 진료 타일: 키·사춘기·성조숙증 맨 앞(첫 줄 전체 폭), 영유아검진·예방접종 → 알레르기 → 온가족 접종·내과, 말 늦음·발열 없음', async ({ browser, baseURL }) => {
  for (const width of [1440, 1024, 390]) {
    const page = await open(browser, baseURL!, width);
    try {
      await page.goto('/');
      const tiles = page.locator('.kplant-concerns > li');
      const labels = await page.locator('.kplant-concern__label').allInnerTexts();
      expect(labels, `@${width}`).toEqual(['키·사춘기·성조숙증', '영유아검진·예방접종', '비염·아토피·알레르기', '온가족 접종·내과']);
      const main = await page.locator('.kplant-home-concerns').innerText();
      expect(main).not.toContain('말 늦음');
      expect(main).not.toContain('발열');
      const first = await tiles.first().boundingBox();
      const list = await page.locator('.kplant-concerns').boundingBox();
      expect(Math.abs(first!.width - list!.width), `@${width} 첫 타일 = 첫 줄 전체 폭`).toBeLessThanOrEqual(1);
      const second = await tiles.nth(1).boundingBox();
      expect(second!.y, `@${width} 둘째 타일은 다음 줄`).toBeGreaterThan(first!.y + first!.height - 1);
      await expect(tiles.first()).toHaveClass(/is-featured/);
    } finally {
      await page.context().close();
    }
  }
});

test('수정 1차 — 메가 메뉴·드로어 항목이 짧은 마디 가운데서 끊기지 않는다(진료시간·오시는 길·주차, 놓친 예방접종(따라잡기 접종)) · 칸을 넘치지 않는다', async ({ browser, baseURL }) => {
  for (const width of [1440, 1280, 1200]) {
    const page = await open(browser, baseURL!, width);
    try {
      await page.goto('/');
      await page.locator('.kplant-gnb__hub').first().hover();
      await expect(page.locator('.kplant-mega')).toBeVisible();
      const r = await page.locator('.kplant-mega').evaluate((mega) => {
        const broken = [...mega.querySelectorAll('.kplant-nw')].filter((s) => s.getClientRects().length > 1).map((s) => s.textContent);
        const over = [...mega.querySelectorAll<HTMLElement>('.kplant-gnb__sub')].filter((ul) => ul.scrollWidth > ul.clientWidth + 1).map((ul) => ul.dataset.hub);
        const text = (name: string) => [...mega.querySelectorAll('a')].find((a) => a.textContent === name)?.innerHTML ?? '';
        return { broken, over, hours: text('진료시간·오시는 길·주차'), catchup: text('놓친 예방접종(따라잡기 접종)') };
      });
      expect(r.broken, `@${width} 두 줄로 갈라진 마디`).toEqual([]);
      expect(r.over, `@${width} 칸 넘침`).toEqual([]);
      expect(r.hours, '오시는 길 묶음').toContain('<span class="kplant-nw">오시는 길·</span>');
      expect(r.catchup, '(따라잡기 접종) 묶음').toContain('<span class="kplant-nw">(따라잡기 접종)</span>');
    } finally {
      await page.context().close();
    }
  }
  const page = await open(browser, baseURL!, 390);
  try {
    await page.goto('/');
    await page.locator('.kplant-drawer summary').click();
    const broken = await page.locator('.kplant-drawer').evaluate((d) => [...d.querySelectorAll('.kplant-nw')].filter((s) => s.getClientRects().length > 1).map((s) => s.textContent));
    expect(broken, '@390 드로어').toEqual([]);
  } finally {
    await page.context().close();
  }
});

test('수정 1차 — 글 줄바꿈: 본문 keep-all·break-word, 제목 balance, 본문 pretty(T2 390)', async ({ browser, baseURL }) => {
  const page = await open(browser, baseURL!, 390);
  try {
    await page.goto(`/${T2}/`);
    const s = await page.evaluate(() => {
      const cs = (sel: string) => {
        const el = document.querySelector(sel);
        if (!el) return null;
        const c = getComputedStyle(el);
        return { wb: c.wordBreak, ow: c.overflowWrap, tw: c.textWrapStyle || (c as any).textWrap };
      };
      return { body: cs('body'), h1: cs('h1'), p: cs('.kplant-article p') };
    });
    expect(s.body).toMatchObject({ wb: 'keep-all', ow: 'break-word' });
    expect(s.h1?.tw).toBe('balance');
    expect(s.p?.tw).toBe('pretty');
  } finally {
    await page.context().close();
  }
});

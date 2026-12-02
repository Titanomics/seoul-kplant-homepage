/**
 * Task 8 — 자식 테마 2: T3 질문형 가이드·T4 정보표·T5 병원/원장·허브 하위 목록·T6 게시판(공지·칼럼)·블록 잠금.
 *
 * 쓰는 페이지 = 로컬 시드(dev/mu-plugins/kplant-dev-seed.php — 병원 자료 원문)의 Task 8 시험 페이지:
 *   T3 checkup/vaccination-precautions · T4 guide/tests · T5 병원 about(허브 본문) · T5 원장 about/doctors/go-sihwan.
 *   h2 2개 T3·칼럼·공지 글은 이 시험이 만든다(이름에 RUN). 공개 화면은 JS 끈 브라우저(크롤러 눈) 또는 비로그인 요청(wp.ts publicView).
 * 대표 승인 GEO 2건(2026-11-13): T3 목차(h2 3개 이상, 같은 페이지 앵커) · 칼럼 두 날짜 + 네이버 블로그 원문 링크.
 * T6 목록 주소: Task 9 재작성 뒤 /notices/·/columns/(옛 /category/notices/ 는 301 — Task 8 판단 ① 을 Task 9 가 새 주소로 옮김).
 */
import { readFileSync } from 'node:fs';
import { expect, request as playwrightRequest, test, type Browser, type Page } from '@playwright/test';
import { categoryId, closeWelcomeGuide, login, publicView, restDelete, restGet, restPost, type Actor } from './wp';
import { AD_BANNED } from './ad-rules';
import { parseSource } from '../../tools/seed-pages/src/source';
import { renderPage } from '../../tools/seed-pages/src/render';

const RUN = `${Date.now().toString(36)}${Math.random().toString(36).slice(2, 6)}`;
const NAVER = 'https://blog.naver.com/seoulkdent/';
// 의료광고 금지 표현 — 한 곳(ad-rules.ts). "아동발달전문지도사" 자격명만 예외(대표 확인 2026-11-25), 단위 시험 tests/unit/ad-rules.test.ts.

test.describe.configure({ timeout: 300_000 });

let admin: Actor;
let director: Actor;
let staff: Actor;

test.beforeAll(async ({ baseURL }) => {
  admin = await login(baseURL!, 'admin');
  director = await login(baseURL!, 'director1');
  staff = await login(baseURL!, 'staff1');
});

test.afterAll(async () => {
  for (const a of [admin, director, staff]) await a?.ctx.dispose();
});

type Node = Record<string, any>;

function graph(jsonLd: string): Node[] {
  return jsonLd
    .split('\n')
    .filter(Boolean)
    .flatMap((s) => {
      const b = JSON.parse(s);
      return Array.isArray(b['@graph']) ? b['@graph'] : [b];
    });
}

/** 시드 페이지(경로) — id·link·raw 본문. */
async function seed(path: string): Promise<{ id: number; link: string; raw: string; parent: number }> {
  const found = await restGet(admin, `/kplant/v1/pages/by-path?path=${encodeURIComponent(path)}`);
  expect(found.status, `시드 ${path}(dev/mu-plugins/kplant-dev-seed.php)`).toBe(200);
  const r = await restGet(admin, `/wp/v2/pages/${found.body.id}?context=edit`);
  expect(r.body.status, `${path} 게시`).toBe('publish');
  return { id: r.body.id, link: r.body.link, raw: r.body.content.raw, parent: r.body.parent };
}

async function open(browser: Browser, baseURL: string, width: number): Promise<Page> {
  const ctx = await browser.newContext({ baseURL, viewport: { width, height: 900 }, javaScriptEnabled: false, storageState: { cookies: [], origins: [] } });
  return ctx.newPage();
}

async function go(page: Page, link: string) {
  const url = new URL(link);
  const res = await page.goto(`${url.pathname}${url.search}`);
  expect(res?.status(), link).toBe(200);
}

/** 선택자마다 문서 순서 위치(첫 요소). 없으면 -1. */
async function positions(page: Page, selectors: string[]): Promise<number[]> {
  return page.evaluate((sels) => {
    const all = Array.from(document.querySelectorAll('*'));
    return sels.map((s) => {
      const el = document.querySelector(s);
      return el ? all.indexOf(el) : -1;
    });
  }, selectors);
}

function expectOrder(at: number[], label: string) {
  expect(at.every((i) => i >= 0), `${label} — 모두 있음 ${JSON.stringify(at)}`).toBe(true);
  expect([...at].sort((a, b) => a - b), `${label} — 순서 ${JSON.stringify(at)}`).toEqual(at);
}

async function articleText(page: Page): Promise<string> {
  return page.evaluate(() => (document.querySelector('.kplant-article') as HTMLElement | null)?.textContent ?? '');
}

// ── T3 ────────────────────────────────────────────────────────────

test('T3(시드 예방접종 전후 주의사항) — JS 끈 HTML: H1 질문 → 첫 문단 직답 → 목차 → 근거 표 → 하위 질문 → 이럴 땐 바로 병원 → 관련(템플릿) / 목차 링크 수 = h2 수, 각 앵커 존재 / 금지 문구 0', async ({ browser, baseURL }) => {
  const t3 = await seed('checkup/vaccination-precautions');
  const page = await open(browser, baseURL!, 1440);
  try {
    await go(page, t3.link);
    await expect(page.locator('h1')).toHaveCount(1);
    expectOrder(
      await positions(page, ['h1', '.kplant-t3__answer', 'nav.kplant-toc', '.kplant-sec-basis', '.kplant-sec-question', '.kplant-sec-urgent', 'section.kplant-related']),
      'T3 순서',
    );
    const firstP = await page.locator('.kplant-t3 p').first().textContent();
    expect(firstP?.trim(), '본문 첫 문단 = 직답').toBe((await page.locator('.kplant-t3__answer p').first().textContent())?.trim());
    expect((firstP ?? '').trim().length, '직답 40자 내외(60자 이하)').toBeLessThanOrEqual(60);
    await expect(page.locator('.kplant-sec-urgent h2')).toHaveText('이럴 땐 바로 병원');

    const h2 = await page.locator('.kplant-t3 h2').evaluateAll((hs) => hs.map((h) => [h.id, h.textContent!.trim()]));
    expect(h2.length, 'h2 3개 이상').toBeGreaterThanOrEqual(3);
    const toc = await page.locator('nav.kplant-toc a').evaluateAll((as) => as.map((a) => [decodeURIComponent(a.getAttribute('href')!.slice(1)), a.textContent!.trim()]));
    expect(toc, '목차 = h2(앵커·글자·순서)').toEqual(h2);
    const missing = await page.evaluate((ids) => ids.filter((id) => !document.getElementById(id)), toc.map((t) => t[0]));
    expect(missing, '앵커 대상 모두 존재').toEqual([]);
    expect(await articleText(page), '금지 문구 0').not.toMatch(AD_BANNED);
  } finally {
    await page.context().close();
  }
});

test('T3 h2 2개 — 목차 없음(같은 구조에서 하위 질문을 뺀 페이지를 원장이 게시)', async ({ browser, baseURL }) => {
  const t3 = await seed('checkup/vaccination-precautions');
  // 하위 질문 구역(그룹 안은 제목·문단뿐 — 중첩 그룹 없음)을 통째로 뺀다.
  const two = t3.raw.replace(/<!-- wp:group \{[^\n]*?"className":"kplant-sec kplant-sec-question"[^\n]*? -->[\s\S]*?<!-- \/wp:group -->\s*/g, '');
  expect(two, '하위 질문 구역을 뺐다').not.toContain('kplant-sec-question');
  const c = await restPost(director, '/wp/v2/pages', { title: `T8 T3 h2 2개 ${RUN}`, slug: `t8-t3-two-${RUN}`, status: 'draft', parent: t3.parent, menu_order: 990, content: two });
  expect(c.status, '원장 초안').toBe(201);
  const p = await restPost(director, `/wp/v2/pages/${c.body.id}`, { status: 'publish' });
  expect(p.status, '원장 게시').toBe(200);
  const page = await open(browser, baseURL!, 1440);
  try {
    await go(page, p.body.link);
    await expect(page.locator('.kplant-t3 h2')).toHaveCount(2);
    await expect(page.locator('nav.kplant-toc')).toHaveCount(0);
  } finally {
    await page.context().close();
    await restPost(director, `/wp/v2/pages/${c.body.id}`, { status: 'draft' });
  }
});

// ── T4 ────────────────────────────────────────────────────────────

test('T4(시드 검사 안내) — H1 → 기준일 → 표 → 주석·문의 / 390: 페이지 가로 넘침 없음, 표 영역만 가로 스크롤', async ({ browser, baseURL }) => {
  const t4 = await seed('guide/tests');
  for (const width of [390, 1440]) {
    const page = await open(browser, baseURL!, width);
    try {
      await go(page, t4.link);
      await expect(page.locator('h1')).toHaveCount(1);
      expectOrder(await positions(page, ['h1', 'p.kplant-asof', '.kplant-t4 figure.wp-block-table', '.kplant-sec-notes h2']), `T4 순서 ${width}`);
      await expect(page.locator('p.kplant-asof')).toContainText(/기준일 \d{4}\.\d{2}\.\d{2}/);
      const m = await page.evaluate(() => {
        const doc = document.documentElement;
        const fig = document.querySelector('.kplant-t4 figure.wp-block-table') as HTMLElement;
        const before = window.scrollX;
        fig.scrollLeft = 120;
        return {
          page: [doc.scrollWidth, doc.clientWidth],
          fig: [fig.scrollWidth, fig.clientWidth],
          overflowX: getComputedStyle(fig).overflowX,
          figScrolled: fig.scrollLeft,
          windowScroll: [before, window.scrollX],
        };
      });
      expect(m.page[0], `${width} 페이지 가로 넘침 없음 ${JSON.stringify(m)}`).toBeLessThanOrEqual(m.page[1]);
      expect(m.overflowX, '표 상자 overflow-x').toBe('auto');
      if (width === 390) {
        expect(m.fig[0], `390 표가 상자보다 넓다(표 안에서 스크롤) ${JSON.stringify(m)}`).toBeGreaterThan(m.fig[1]);
        expect(m.figScrolled, '표 상자만 가로로 움직임').toBeGreaterThan(0);
        expect(m.windowScroll, '페이지는 가로로 움직이지 않음').toEqual([0, 0]);
      }
      expect(await articleText(page), '금지 문구 0').not.toMatch(AD_BANNED);
    } finally {
      await page.context().close();
    }
  }
});

// ── T5 ────────────────────────────────────────────────────────────

test('T5 병원(시드 병원소개 허브) — H1 → 사실 표(상호·대표원장·진료과목·전화·주소·주차) → 게시된 하위 카드(허브 템플릿)', async ({ browser, baseURL }) => {
  const about = await seed('about');
  const page = await open(browser, baseURL!, 1440);
  try {
    await go(page, about.link);
    await expect(page.locator('h1')).toHaveCount(1);
    expectOrder(await positions(page, ['h1', '.kplant-sec-facts table', 'nav.kplant-child-list']), 'T5 병원 순서');
    const labels = await page.locator('.kplant-sec-facts tbody tr > :first-child').allTextContents();
    expect(labels.map((l) => l.trim()), '사실 표 항목').toEqual(['상호', '대표원장', '진료과목', '전화', '주소', '주차']);
    const facts = await page.locator('.kplant-sec-facts tbody tr > :last-child').allTextContents();
    expect(facts.join('|'), '사실 표 = 병원 정보').toContain('031-322-7799');
    const cards = await page.locator('nav.kplant-child-list a').evaluateAll((as) => as.map((a) => new URL((a as HTMLAnchorElement).href).pathname));
    expect(cards, '게시된 하위(의료진 소개·병원 둘러보기)').toEqual(expect.arrayContaining(['/about/doctors/', '/about/tour/']));
    expect(await articleText(page), '금지 문구 0').not.toMatch(AD_BANNED);
  } finally {
    await page.context().close();
  }
});

test('T5 원장 — 시드(고시환 대표원장): H1 → 이력 표 → 진료 철학, 확인된 외부 프로필이 없어 구역 없음 / 메타 sameAs 가 있는 원장 페이지: 진료 철학 뒤 외부 프로필(템플릿) = JSON-LD Physician sameAs', async ({ browser, baseURL }) => {
  const doc = await seed('about/doctors/go-sihwan');
  const page = await open(browser, baseURL!, 1440);
  // 시험 원장 페이지(시드 본문 그대로 + 시험 sameAs) — 원장이 만들고 게시.
  const profiles = [`https://example.org/t8-profile-${RUN}`, `https://example.net/t8-profile-${RUN}`];
  const c = await restPost(director, '/wp/v2/pages', {
    title: `T8 시험 원장 ${RUN}`,
    slug: `t8-doctor-${RUN}`,
    status: 'draft',
    parent: doc.parent,
    menu_order: 990,
    content: doc.raw,
    meta: { kplant_physician: { name: `T8 시험 원장 ${RUN}`, sameAs: profiles } },
  });
  expect(c.status, '원장 — 시험 원장 페이지 초안').toBe(201);
  const p = await restPost(director, `/wp/v2/pages/${c.body.id}`, { status: 'publish' });
  expect(p.status, '원장 게시').toBe(200);
  try {
    await go(page, doc.link);
    await expect(page.locator('h1')).toHaveCount(1);
    expectOrder(await positions(page, ['h1', '.kplant-sec-career table', '.kplant-sec-philosophy h2']), 'T5 원장(시드) 순서');
    await expect(page.locator('section.kplant-profiles'), '시드 — 확인된 외부 프로필 없음').toHaveCount(0);
    expect(await articleText(page), '금지 문구 0').not.toMatch(AD_BANNED);

    await go(page, p.body.link);
    expectOrder(await positions(page, ['h1', '.kplant-sec-career table', '.kplant-sec-philosophy h2', 'section.kplant-profiles']), 'T5 원장 순서(외부 프로필 = 본문 뒤 템플릿)');
    const shown = await page.locator('section.kplant-profiles a').evaluateAll((as) => as.map((a) => (a as HTMLAnchorElement).href));
    expect(shown, '화면 외부 프로필 = 메타 sameAs').toEqual(profiles);
    const v = await publicView(baseURL!, p.body.link);
    const node = graph(v.jsonLd).find((n) => n['@id'] === `${p.body.link}#physician`);
    expect(node?.sameAs, 'JSON-LD Physician sameAs = 화면').toEqual(shown);
  } finally {
    await page.context().close();
    await restPost(director, `/wp/v2/pages/${c.body.id}`, { status: 'draft' });
  }
});

// ── 허브 ──────────────────────────────────────────────────────────

test('허브 하위 목록 — 초안 하위는 카드에 없고, 게시하면 다음 요청부터 카드에 나온다', async ({ browser, baseURL }) => {
  const health = await seed('health');
  const c = await restPost(admin, '/wp/v2/pages', { title: `T8 허브 하위 ${RUN}`, slug: `t8-hub-child-${RUN}`, status: 'draft', parent: health.id, menu_order: 995 });
  expect(c.status).toBe(201);
  const page = await open(browser, baseURL!, 1440);
  const cards = async () => {
    await go(page, health.link);
    return page.locator('nav.kplant-child-list a').evaluateAll((as) => as.map((a) => a.textContent!.trim()));
  };
  try {
    expect((await cards()).some((t) => t.includes(`T8 허브 하위 ${RUN}`)), '초안 — 카드 없음').toBe(false);
    expect((await restPost(admin, `/wp/v2/pages/${c.body.id}`, { status: 'publish' })).status).toBe(200);
    expect((await cards()).some((t) => t.includes(`T8 허브 하위 ${RUN}`)), '게시 — 카드 있음').toBe(true);
  } finally {
    await page.context().close();
    await restPost(admin, `/wp/v2/pages/${c.body.id}`, { status: 'draft' });
  }
});

// ── T6 ────────────────────────────────────────────────────────────

async function column(title: string, date: string, meta: Record<string, string> = {}): Promise<{ id: number; link: string }> {
  const r = await restPost(admin, '/wp/v2/posts', {
    title,
    status: 'publish',
    date,
    categories: [await categoryId(admin, 'columns')],
    content: `<!-- wp:paragraph --><p>${title} 본문</p><!-- /wp:paragraph -->`,
    excerpt: `${title} 요약`,
    meta,
  });
  expect(r.status, `칼럼 ${title} ${JSON.stringify(r.body?.message ?? '')}`).toBe(201);
  return { id: r.body.id, link: r.body.link };
}

test('T6 칼럼 상세 — 원문 번호·정리일: 제목 아래 "원문 게시 {작성일} · 홈페이지 정리 {정리일}" + 네이버 블로그 원문 링크(href 정확·같은 창) · 작성자 원장 / 정리일 없음: 원문 게시만 / 번호 없음: 작성일·수정일 / JSON-LD 두 날짜·원문 주소·reviewedBy 없음', async ({ browser, baseURL }) => {
  const logNo = `22401${Date.now().toString().slice(-7)}`;
  const a = await column(`T8 원문 칼럼 ${RUN}`, '2025-03-04T09:00:00', { kplant_naver_log_no: logNo, kplant_imported_at: '2026-11-14' });
  const b = await column(`T8 정리일 없는 칼럼 ${RUN}`, '2025-03-05T09:00:00', { kplant_naver_log_no: `${logNo}1` });
  const c = await column(`T8 번호 없는 칼럼 ${RUN}`, '2025-03-06T09:00:00');
  expect((await restPost(admin, `/wp/v2/posts/${c.id}`, { content: '<!-- wp:paragraph --><p>고친 본문</p><!-- /wp:paragraph -->' })).status, '번호 없는 칼럼 수정').toBe(200);
  const page = await open(browser, baseURL!, 1440);
  try {
    await go(page, a.link);
    await expect(page.locator('h1')).toHaveCount(1);
    await expect(page.locator('h1')).toHaveText(`T8 원문 칼럼 ${RUN}`);
    expectOrder(await positions(page, ['h1', '.kplant-post-meta__dates', '.kplant-post-meta__author', '.wp-block-post-content', 'nav.kplant-prevnext']), '칼럼 순서(제목 → 날짜 → 작성자 → 본문 → 이전/다음)');
    await expect(page.locator('.kplant-post-meta__dates')).toHaveText(/원문 게시 2025\.03\.04\s*·\s*홈페이지 정리 2026\.11\.14/);
    await expect(page.locator('.kplant-post-meta__author')).toContainText('고시환 대표원장');
    const src = page.locator('.kplant-post-meta a', { hasText: '네이버 블로그 원문' });
    await expect(src).toHaveCount(1);
    expect(await src.getAttribute('href'), '원문 주소').toBe(`${NAVER}${logNo}`);
    expect(await src.getAttribute('target'), '같은 창').toBeNull();

    await go(page, b.link);
    const datesB = (await page.locator('.kplant-post-meta__dates').textContent()) ?? '';
    expect(datesB, '정리일 없음 — 원문 게시만').toMatch(/원문 게시 2025\.03\.05/);
    expect(datesB, '정리일 없음').not.toContain('홈페이지 정리');
    expect(await page.locator('.kplant-post-meta a', { hasText: '네이버 블로그 원문' }).getAttribute('href')).toBe(`${NAVER}${logNo}1`);

    await go(page, c.link);
    const datesC = (await page.locator('.kplant-post-meta__dates').textContent()) ?? '';
    expect(datesC, '번호 없음 — 작성일·수정일').toMatch(/작성일 2025\.03\.06\s*·\s*수정일 \d{4}\.\d{2}\.\d{2}/);
    await expect(page.locator('.kplant-post-meta a', { hasText: '원문' })).toHaveCount(0);
  } finally {
    await page.context().close();
  }

  const v = await publicView(baseURL!, a.link);
  const post = graph(v.jsonLd).find((n) => ['BlogPosting', 'Article', 'NewsArticle'].some((t) => [].concat(n['@type']).includes(t as never)));
  expect(post, `칼럼 Article 노드 ${v.jsonLd.slice(0, 300)}`).toBeTruthy();
  expect(String(post!.datePublished).slice(0, 10), 'datePublished = 원문 게시일').toBe('2025-03-04');
  expect(post!.dateModified, 'dateModified = 정리일').toBe('2026-11-14');
  expect([post!.isBasedOn, post!.sameAs], '원문 주소').toEqual([`${NAVER}${logNo}`, [`${NAVER}${logNo}`]]);
  expect(v.jsonLd, '칼럼 — 원장 검토 표시 없음').not.toMatch(/reviewedBy|lastReviewed/);
  expect(v.jsonLd, '칼럼 — 작성자 = 원장(칼럼 봇·관리자 프로필 없음)').not.toMatch(/\/author\/admin\/|"name":"admin"/);
});

test('T6 공지 상세(시드 공지 #37) — 제목 → 작성일 → 작성자 병원 이름 → 본문 / 같은 카테고리 이전·다음(사이 칼럼 건너뜀)', async ({ browser, baseURL }) => {
  const notices = await categoryId(admin, 'notices');
  const mk = async (title: string, date: string, cat: number) => {
    const r = await restPost(admin, '/wp/v2/posts', { title, status: 'publish', date, categories: [cat], content: `<!-- wp:paragraph --><p>${title}</p><!-- /wp:paragraph -->` });
    expect(r.status).toBe(201);
    return r.body as { id: number; link: string };
  };
  // 같은 날(2019-05-03) 10~19시 사이, 실행마다 다른 초에서 1초 간격 5개 — 앞 실행이 남긴 글이 사이에 끼지 않게(재실행 안전).
  const t0 = 36_000 + (parseInt(RUN.slice(-5), 36) % 32_000);
  const at = (k: number) => {
    const s = t0 + k;
    const p = (n: number) => String(n).padStart(2, '0');
    return `2019-05-03T${p(Math.floor(s / 3600))}:${p(Math.floor((s % 3600) / 60))}:${p(s % 60)}`;
  };
  const n1 = await mk(`T8 공지 1 ${RUN}`, at(0), notices);
  await mk(`T8 사이 칼럼 ${RUN}`, at(1), await categoryId(admin, 'columns'));
  const n2 = await mk(`T8 공지 2 ${RUN}`, at(2), notices);
  await mk(`T8 사이 칼럼 2 ${RUN}`, at(3), await categoryId(admin, 'columns'));
  const n3 = await mk(`T8 공지 3 ${RUN}`, at(4), notices);
  const page = await open(browser, baseURL!, 1440);
  try {
    await go(page, n2.link);
    expectOrder(await positions(page, ['h1', '.kplant-post-meta__dates', '.kplant-post-meta__author', '.wp-block-post-content', 'nav.kplant-prevnext']), '공지 순서');
    await expect(page.locator('.kplant-post-meta__dates')).toHaveText(/작성일 2019\.05\.03/);
    await expect(page.locator('.kplant-post-meta__author')).toContainText('삼성아이웰소아청소년과');
    const pathOf = async (rel: string) => new URL((await page.locator(`nav.kplant-prevnext a[rel="${rel}"]`).getAttribute('href'))!, 'http://x').pathname;
    expect(await pathOf('prev'), '이전 = 같은 카테고리').toBe(new URL(n1.link).pathname);
    expect(await pathOf('next'), '다음 = 같은 카테고리').toBe(new URL(n3.link).pathname);

    const seeded = (await restGet(admin, '/wp/v2/posts?slug=hours-change-2026-01-19')).body as { link: string }[];
    expect(seeded.length, '시드 공지 #37').toBe(1);
    await go(page, seeded[0].link);
    await expect(page.locator('.kplant-post-meta__dates')).toHaveText(/작성일 2025\.12\.12/);
    await expect(page.locator('.kplant-post-meta__author')).toContainText('삼성아이웰소아청소년과');
  } finally {
    await page.context().close();
  }
});

test('T6 공지 목록(/notices/ — 옛 /category/notices/ 는 301) — 제목·작성일·요약 목록, 10개 넘으면 쪽 나눔', async ({ browser, baseURL }) => {
  const notices = await categoryId(admin, 'notices');
  const total = async () => {
    const ctx = await playwrightRequest.newContext({ baseURL });
    const r = await ctx.get(`/wp-json/wp/v2/posts?categories=${notices}&per_page=1`);
    const n = Number(r.headers()['x-wp-total'] ?? '0');
    await ctx.dispose();
    return n;
  };
  for (let i = await total(); i < 11; i++) {
    const r = await restPost(admin, '/wp/v2/posts', { title: `T8 목록 공지 ${i} ${RUN}`, status: 'publish', date: `2018-01-${String(i + 1).padStart(2, '0')}T09:00:00`, categories: [notices], excerpt: `T8 요약 ${i}`, content: '<!-- wp:paragraph --><p>목록 시험</p><!-- /wp:paragraph -->' });
    expect(r.status).toBe(201);
  }
  const page = await open(browser, baseURL!, 390);
  try {
    // Task 9: 옛 카테고리 주소는 새 목록 주소로 301(쪽 번호 유지).
    const anon = await playwrightRequest.newContext({ baseURL, storageState: { cookies: [], origins: [] } });
    for (const [from, to] of [['/category/notices/', '/notices/'], ['/category/notices/page/2/', '/notices/page/2/']]) {
      const r = await anon.get(from, { maxRedirects: 0 });
      expect([r.status(), r.headers()['location']], from).toEqual([301, `${baseURL}${to}`]);
    }
    await anon.dispose();
    const res = await page.goto('/notices/');
    expect(res?.status()).toBe(200);
    await expect(page.locator('h1')).toHaveText('공지사항');
    const items = page.locator('.kplant-board-list li');
    expect(await items.count(), '한 쪽 10개').toBe(10);
    const first = items.first();
    await expect(first.locator('a')).toHaveCount(1);
    await expect(first.locator('time')).toHaveText(/\d{4}\.\d{2}\.\d{2}/);
    await expect(first.locator('.wp-block-post-excerpt')).toHaveCount(1);
    const next = page.locator('.wp-block-query-pagination a.wp-block-query-pagination-next, .wp-block-query-pagination-numbers a');
    expect(await next.count(), '쪽 나눔 링크').toBeGreaterThan(0);
    const m = await page.evaluate(() => [document.documentElement.scrollWidth, document.documentElement.clientWidth]);
    expect(m[0], '390 가로 넘침 없음').toBeLessThanOrEqual(m[1]);
    const p2 = await page.goto('/notices/page/2/');
    expect(p2?.status(), '2쪽').toBe(200);
    expect(await page.locator('.kplant-board-list li').count(), '2쪽 글 있음').toBeGreaterThan(0);
  } finally {
    await page.context().close();
  }
});

// ── 블록 잠금 ─────────────────────────────────────────────────────

async function editor(browser: Browser, baseURL: string, user: string, postId: number): Promise<Page> {
  const ctx = await browser.newContext({ baseURL, viewport: { width: 1440, height: 900 } });
  const page = await ctx.newPage();
  await page.goto('/wp-login.php');
  await page.fill('#user_login', user);
  await page.fill('#user_pass', 'password');
  await page.click('#wp-submit');
  await page.waitForURL(/\/wp-admin\//);
  await page.goto(`/wp-admin/post.php?post=${postId}&action=edit`);
  // 블록이 들어오고, 안쪽 블록 목록 설정(templateLock 이 안쪽 그룹으로 퍼지는 것 — 화면에 그려질 때 정해진다)까지 끝날 때를 기다린다
  // (실측: 블록만 들어온 순간에는 FAQ 의 편집 모드가 아직 default).
  await page.waitForFunction(
    () => {
      const be = (window as any).wp?.data?.select('core/block-editor');
      const outer = be?.getBlocks()[0];
      if (!outer) return false;
      const all: any[] = [];
      const walk = (blocks: any[]) => blocks.forEach((b) => (all.push(b), walk(b.innerBlocks)));
      walk(be.getBlocks());
      const faq = all.find((b) => b.name === 'rank-math/faq-block');
      return Boolean(faq) && be.getTemplateLock(be.getBlockRootClientId(faq.clientId)) === 'contentOnly';
    },
    null,
    { timeout: 120_000 },
  );
  return page;
}

test('블록 잠금 — 직원: canLockBlocks false · T2 바깥 그룹 templateLock contentOnly · FAQ 블록 삭제 시도 후에도 있음(글자는 고칠 수 있음) / 원장: canLockBlocks true', async ({ browser, baseURL }) => {
  const t2 = await seed('growth/precocious-puberty-test');
  const mine = async (a: Actor, label: string) => {
    const r = await restPost(a, '/wp/v2/pages', { title: `T8 잠금 ${label} ${RUN}`, status: 'draft', content: t2.raw });
    expect(r.status, `${label} 초안`).toBe(201);
    return r.body.id as number;
  };
  const staffPage = await editor(browser, baseURL!, 'staff1', await mine(staff, '직원'));
  try {
    const s = await staffPage.evaluate(() => {
      const { select, dispatch } = (window as any).wp.data;
      const be = select('core/block-editor');
      const all: any[] = [];
      const walk = (blocks: any[]) => blocks.forEach((b) => (all.push(b), walk(b.innerBlocks)));
      walk(be.getBlocks());
      const outer = be.getBlocks().find((b: any) => /\bkplant-t2\b/.test(b.attributes.className ?? ''));
      const faq = all.find((b) => b.name === 'rank-math/faq-block');
      const before = { canRemove: be.canRemoveBlock(faq.clientId), mode: be.getBlockEditingMode(faq.clientId), outerCanRemove: be.canRemoveBlock(outer.clientId) };
      dispatch('core/block-editor').removeBlock(faq.clientId);
      dispatch('core/block-editor').removeBlock(outer.clientId);
      return {
        canLockBlocks: be.getSettings().canLockBlocks,
        codeEditingEnabled: be.getSettings().codeEditingEnabled,
        templateLock: outer?.attributes.templateLock,
        faqAfter: Boolean(be.getBlock(faq.clientId)),
        outerAfter: Boolean(be.getBlock(outer.clientId)),
        // 검토 배지가 편집기에 등록돼 "지원하지 않는 블록"(core/missing)으로 보이지 않는다(assets/review-badge-editor.js).
        badgeRegistered: Boolean((window as any).wp.blocks.getBlockType('kplant/review-badge')),
        missing: all.filter((b) => b.name === 'core/missing').length,
        ...before,
      };
    });
    // mode contentOnly = FAQ 글자는 고칠 수 있다(functions.php 가 questions 에 글자 역할을 단다 — 없으면 disabled).
    expect(s, `직원 편집기 ${JSON.stringify(s)}`).toEqual({
      canLockBlocks: false,
      codeEditingEnabled: false,
      templateLock: 'contentOnly',
      faqAfter: true,
      outerAfter: true,
      badgeRegistered: true,
      missing: 0,
      canRemove: false,
      mode: 'contentOnly',
      outerCanRemove: false,
    });
  } finally {
    await staffPage.context().close();
  }
  const directorPage = await editor(browser, baseURL!, 'director1', await mine(director, '원장'));
  try {
    const d = await directorPage.evaluate(() => (window as any).wp.data.select('core/block-editor').getSettings().canLockBlocks);
    expect(d, '원장 canLockBlocks').toBe(true);
  } finally {
    await directorPage.context().close();
  }
});

// ── Task 8 수정 1(Codex 교차 검증 F1·F3·F5·F6 — 코디네이터 Ruling 2026-11-15) ───────────────────────

const T8_SEEDS = [
  { label: 'T3', path: 'checkup/vaccination-precautions' },
  { label: 'T4', path: 'guide/tests' },
  { label: 'T5 병원', path: 'about' },
  { label: 'T5 원장', path: 'about/doctors/go-sihwan' },
] as const;

const badgeCount = (html: string) => (html.match(/<p\b[^>]*\bclass="[^"]*\bkplant-review-badge\b/g) ?? []).length;
const medicalPage = (jsonLd: string) => graph(jsonLd).find((n) => ([] as string[]).concat(n['@type']).includes('MedicalWebPage'));

test('수정 1 F1 — 시드 T3·T4·T5 병원·T5 원장 본문 그대로: 관리자 게시(승인 전) → 공개 응답 검토 3표시 000(배지 0·JSON-LD reviewedBy·lastReviewed 없음) / 직원 초안을 원장이 게시(승인) → 111(배지 1개 = reviewedBy·lastReviewed 있음)', async ({ baseURL }) => {
  const made: number[] = [];
  try {
    for (const [i, s] of T8_SEEDS.entries()) {
      const src = await seed(s.path);
      const parent = src.parent || src.id;
      const meta = { kplant_data_asof: '2026-10-22' };
      const before = await restPost(admin, '/wp/v2/pages', { title: `T8F1 승인 전 ${s.label} ${RUN}`, slug: `t8f1-before-${i}-${RUN}`, status: 'publish', parent, menu_order: 990, content: src.raw, meta });
      expect(before.status, `${s.label} · 관리자 게시`).toBe(201);
      made.push(before.body.id);
      const v0 = await publicView(baseURL!, before.body.link);
      expect(v0.status, `${s.label} · 승인 전 공개`).toBe(200);
      expect(badgeCount(v0.html), `${s.label} · 승인 전 — 화면 배지 0`).toBe(0);
      expect(medicalPage(v0.jsonLd)?.reviewedBy, `${s.label} · 승인 전 — reviewedBy 없음`).toBeUndefined();
      expect(medicalPage(v0.jsonLd)?.lastReviewed, `${s.label} · 승인 전 — lastReviewed 없음(검토 3표시 000)`).toBeUndefined();

      const draft = await restPost(staff, '/wp/v2/pages', { title: `T8F1 승인 ${s.label} ${RUN}`, slug: `t8f1-approved-${i}-${RUN}`, status: 'draft', parent, menu_order: 991, content: src.raw, meta });
      expect(draft.status, `${s.label} · 직원 초안`).toBe(201);
      made.push(draft.body.id);
      const pub = await restPost(director, `/wp/v2/pages/${draft.body.id}`, { status: 'publish' });
      expect(pub.status, `${s.label} · 원장 게시(승인)`).toBe(200);
      const v1 = await publicView(baseURL!, pub.body.link);
      expect(v1.status, `${s.label} · 승인 공개`).toBe(200);
      expect(badgeCount(v1.html), `${s.label} · 원장 승인 — 화면 배지 1개`).toBe(1);
      expect(v1.html, `${s.label} · 배지 글자`).toMatch(/의학적 검토: [^<]+ · 기준일 2026\.10\.22/);
      expect(medicalPage(v1.jsonLd)?.reviewedBy, `${s.label} · 원장 승인 — reviewedBy`).toBeTruthy();
      // 통합 1(Task 6 수정 12·13 — 검토 표시는 실제로 보낸 응답에만): 이 익명 공개 응답의 검토 3표시 111(배지·reviewedBy·lastReviewed) — 로그로 남긴다.
      expect(medicalPage(v1.jsonLd)?.lastReviewed, `${s.label} · 원장 승인 — lastReviewed`).toMatch(/^\d{4}-\d{2}-\d{2}$/);
      console.log(`[integ1 3표시] ${s.label} ${pub.body.link} → ${badgeCount(v1.html) === 1 ? 1 : 0}${medicalPage(v1.jsonLd)?.reviewedBy ? 1 : 0}${medicalPage(v1.jsonLd)?.lastReviewed ? 1 : 0}`);
    }
  } finally {
    for (const id of made) await restDelete(admin, `/wp/v2/pages/${id}?force=true`);
  }
});

test('수정 1 F3 — T5 사실·이력 표 첫 열 = 행 머리글(th scope="row"), 값 = td (JS 끈 HTML)', async ({ browser, baseURL }) => {
  const page = await open(browser, baseURL!, 390);
  try {
    for (const [path, sec, rows] of [['about', 'facts', 6], ['about/doctors/go-sihwan', 'career', 0]] as const) {
      await go(page, (await seed(path)).link);
      const shape = await page.locator(`.kplant-sec-${sec} tbody tr`).evaluateAll((trs) => trs.map((tr) => [...tr.children].map((c) => `${c.tagName.toLowerCase()}${c.getAttribute('scope') ? `[${c.getAttribute('scope')}]` : ''}`).join(' ')));
      expect(shape.length, `${path} 행 수`).toBeGreaterThan(rows > 0 ? rows - 1 : 0);
      expect([...new Set(shape)], `${path} 행 = th[row] + td ${JSON.stringify(shape)}`).toEqual(['th[row] td']);
    }
  } finally {
    await page.context().close();
  }
});

test('수정 1 F5 — 시드 공개 시험 페이지(T2·T3·T4·T5 병원·T5 원장) HTML 에 [미확인]·C## 표시 없음', async ({ baseURL }) => {
  for (const path of ['growth/precocious-puberty-test', ...T8_SEEDS.map((s) => s.path)]) {
    const v = await publicView(baseURL!, (await seed(path)).link);
    expect(v.status, path).toBe(200);
    expect(v.html.match(/\[미확인\]/g) ?? [], `${path} · [미확인]`).toEqual([]);
    expect(v.html.match(/\bC\d{1,2}\b/g) ?? [], `${path} · C##`).toEqual([]);
  }
});

/** 편집기를 열고 블록이 다 들어올 때까지(바깥 그룹 + FAQ 가 있으면 FAQ 의 contentOnly 퍼짐까지) 기다린다. */
async function openEditor(browser: Browser, baseURL: string, user: string, postId: number): Promise<Page> {
  const ctx = await browser.newContext({ baseURL, viewport: { width: 1440, height: 900 } });
  const page = await ctx.newPage();
  await page.goto('/wp-login.php');
  await page.fill('#user_login', user);
  await page.fill('#user_pass', 'password');
  await page.click('#wp-submit');
  await page.waitForURL(/\/wp-admin\//);
  await page.goto(`/wp-admin/post.php?post=${postId}&action=edit`);
  await waitBlocks(page);
  await closeWelcomeGuide(page);
  return page;
}

async function waitBlocks(page: Page) {
  await page.waitForFunction(
    () => {
      const be = (window as any).wp?.data?.select('core/block-editor');
      const outer = be?.getBlocks()[0];
      if (!outer) return false;
      const all: any[] = [];
      const walk = (blocks: any[]) => blocks.forEach((b) => (all.push(b), walk(b.innerBlocks)));
      walk(be.getBlocks());
      const faq = all.find((b) => b.name === 'rank-math/faq-block');
      return !faq || be.getTemplateLock(be.getBlockRootClientId(faq.clientId)) === 'contentOnly';
    },
    null,
    { timeout: 120_000 },
  );
  // 캔버스(블록 편집기 iframe editor-canvas — WP 7.1 글 편집기는 iframe 안에 그린다)에 바깥 그룹이 그려질 때까지.
  await page.locator('iframe[name="editor-canvas"]').waitFor({ state: 'attached', timeout: 120_000 });
  await canvasOf(page).locator('.wp-block-group').first().waitFor({ timeout: 120_000 });
}

function canvasOf(page: Page) {
  return page.frameLocator('iframe[name="editor-canvas"]');
}

/** 편집기 블록 검증 결과 — 잘못된 블록(isValid false) 이름·캔버스 경고 수·core/missing 수. */
async function validity(page: Page): Promise<{ invalid: string[]; warnings: number; missing: number }> {
  const s = await page.evaluate(() => {
    const be = (window as any).wp.data.select('core/block-editor');
    const all: any[] = [];
    const walk = (blocks: any[]) => blocks.forEach((b) => (all.push(b), walk(b.innerBlocks)));
    walk(be.getBlocks());
    return { invalid: all.filter((b) => b.isValid === false).map((b) => b.name), missing: all.filter((b) => b.name === 'core/missing').length };
  });
  const warnings = await canvasOf(page).locator('.block-editor-warning').count();
  return { ...s, warnings };
}

test('수정 1 F3 — T5 병원·원장 본문(행 머리글 표)을 편집기에서 열어도 "잘못된 콘텐츠" 경고 없음(core/table 직렬화 유효) — 직원', async ({ browser, baseURL }) => {
  // 원장 이력 네 칸(대표 2026-11-26 — kplant-history 묶음 그룹·h3·목록)은 원고를 시드 렌더로 바꾼 본문으로도 연다(agy Neon P3: 시드 본문에는 네 칸이 없다).
  const doctorSrc = parseSource(readFileSync('content/pages/about__doctors__go-sihwan.md', 'utf8'), 'about__doctors__go-sihwan.md').src;
  const cases: [label: string, raw: string][] = [
    ['about', (await seed('about')).raw],
    ['about/doctors/go-sihwan', (await seed('about/doctors/go-sihwan')).raw],
    ['about/doctors/go-sihwan 원고(이력 네 칸)', renderPage(doctorSrc, `${baseURL}/wp-content/themes/kplant`)],
  ];
  expect(cases[2][1], '원고 본문에 네 칸').toContain('kplant-history__group');
  for (const [path, raw] of cases) {
    const d = await restPost(staff, '/wp/v2/pages', { title: `T8F3 편집기 ${path} ${RUN}`, status: 'draft', content: raw });
    expect(d.status, `${path} 직원 초안`).toBe(201);
    const page = await openEditor(browser, baseURL!, 'staff1', d.body.id);
    try {
      expect(await validity(page), `${path} 편집기 검증`).toEqual({ invalid: [], warnings: 0, missing: 0 });
      const th = await page.evaluate(() => {
        const be = (window as any).wp.data.select('core/block-editor');
        const all: any[] = [];
        const walk = (blocks: any[]) => blocks.forEach((b) => (all.push(b), walk(b.innerBlocks)));
        walk(be.getBlocks());
        const table = all.find((b) => b.name === 'core/table');
        return table.attributes.body.map((r: any) => `${r.cells[0].tag}:${r.cells[0].scope ?? ''}`);
      });
      expect([...new Set(th)], `${path} 표 블록 첫 칸 = th scope row`).toEqual(['th:row']);
      if (raw.includes('kplant-history__group')) {
        // 직원: 네 칸 묶음은 글자만(contentOnly) — 묶음 그룹을 지우려 해도 남는다.
        const history = await page.evaluate(() => {
          const { select, dispatch } = (window as any).wp.data;
          const be = select('core/block-editor');
          const all: any[] = [];
          const walk = (blocks: any[]) => blocks.forEach((b) => (all.push(b), walk(b.innerBlocks)));
          walk(be.getBlocks());
          const groups = all.filter((b) => b.name === 'core/group' && /\bkplant-history__group\b/.test(b.attributes.className ?? ''));
          const headings = groups.map((g) => g.innerBlocks.find((b: any) => b.name === 'core/heading')?.attributes.content?.toString() ?? '');
          const canLock = be.getSettings().canLockBlocks as boolean;
          dispatch('core/block-editor').removeBlock(groups[0].clientId);
          return { headings, canLock, after: Boolean(be.getBlock(groups[0].clientId)), mode: be.getBlockEditingMode(groups[0].clientId) };
        });
        expect(history.headings, `${path} 네 칸 머리`).toEqual(['주요경력', '학술활동', '대외활동', '출간 저서']);
        expect([history.canLock, history.after], `${path} 직원 · 잠금 해제 불가·묶음 삭제 막힘`).toEqual([false, true]);
        expect(await validity(page), `${path} 삭제 시도 뒤 편집기 검증`).toEqual({ invalid: [], warnings: 0, missing: 0 });
      }
    } finally {
      await page.context().close();
      await restDelete(admin, `/wp/v2/pages/${d.body.id}?force=true`);
    }
  }
});

test('수정 1 F6 — T2 FAQ: 직원(staff1)·원장(director1)이 편집기에서 FAQ 질문 글자를 실제로 입력 → 저장 → 다시 열기: "잘못된 콘텐츠" 경고 없음·입력 글자 저장됨 / 직원은 FAQ 블록·바깥 그룹 삭제가 여전히 막힘', async ({ browser, baseURL }) => {
  test.setTimeout(540_000); // 두 계정 × (편집기 열기 → 입력·저장 → 다시 열기) — 이 PC 부하에서 편집기 한 번 여는 데 약 1분.
  const t2 = await seed('growth/precocious-puberty-test');
  for (const [login, actor] of [['staff1', staff], ['director1', director]] as const) {
    const d = await restPost(actor, '/wp/v2/pages', { title: `T8F6 FAQ ${login} ${RUN}`, status: 'draft', content: t2.raw });
    expect(d.status, `${login} 초안`).toBe(201);
    const typed = ` 입력${login}${RUN}`;
    const page = await openEditor(browser, baseURL!, login, d.body.id);
    try {
      expect(await validity(page), `${login} · 처음 열기 검증`).toEqual({ invalid: [], warnings: 0, missing: 0 });
      const q = canvasOf(page).locator('.rank-math-faq-question').first();
      await expect(q, `${login} · FAQ 질문 입력 칸`).toHaveAttribute('contenteditable', 'true');
      await q.click({ timeout: 30_000 });
      await page.keyboard.press('End');
      await page.keyboard.type(typed);
      await expect(q).toContainText(typed.trim());
      await page.keyboard.press('Control+s');
      await page.waitForFunction(
        () => {
          const ed = (window as any).wp.data.select('core/editor');
          return !ed.isSavingPost() && !ed.isEditedPostDirty() && !ed.isAutosavingPost();
        },
        null,
        { timeout: 120_000 },
      );
      const raw = (await restGet(actor, `/wp/v2/pages/${d.body.id}?context=edit`)).body.content.raw as string;
      expect(raw, `${login} · 저장된 본문에 입력 글자`).toContain(typed.trim());

      await page.reload();
      await waitBlocks(page);
      await closeWelcomeGuide(page);
      expect(await validity(page), `${login} · 다시 열기 검증`).toEqual({ invalid: [], warnings: 0, missing: 0 });
      const after = await page.evaluate(() => {
        const { select, dispatch } = (window as any).wp.data;
        const be = select('core/block-editor');
        const all: any[] = [];
        const walk = (blocks: any[]) => blocks.forEach((b) => (all.push(b), walk(b.innerBlocks)));
        walk(be.getBlocks());
        const outer = be.getBlocks().find((b: any) => /\bkplant-t2\b/.test(b.attributes.className ?? ''));
        const faq = all.find((b) => b.name === 'rank-math/faq-block');
        const title = faq.attributes.questions[0].title as string;
        const canLock = be.getSettings().canLockBlocks as boolean;
        if (!canLock) {
          dispatch('core/block-editor').removeBlock(faq.clientId);
          dispatch('core/block-editor').removeBlock(outer.clientId);
        }
        return { title, canLock, faqAfter: Boolean(be.getBlock(faq.clientId)), outerAfter: Boolean(be.getBlock(outer.clientId)), mode: be.getBlockEditingMode(faq.clientId) };
      });
      expect(after.title, `${login} · 다시 연 FAQ 질문 = 입력 글자 포함`).toContain(typed.trim());
      expect([after.faqAfter, after.outerAfter], `${login} · 삭제 시도 뒤에도 FAQ·바깥 그룹 있음`).toEqual([true, true]);
      if (login === 'staff1') expect([after.canLock, after.mode], '직원 · 잠금 해제 불가·FAQ 글자만').toEqual([false, 'contentOnly']);
    } finally {
      await page.context().close();
      await restDelete(admin, `/wp/v2/pages/${d.body.id}?force=true`);
    }
  }
});

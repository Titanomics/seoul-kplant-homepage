/**
 * Task 9 — 주소 구조·허브 생성·robots·llms·사이트맵·RSS(크롤러 눈: 쿠키 없는 요청, 자바스크립트 없음).
 *
 * 계획 Task 9 Step 1 + 앞 태스크 인수 조건:
 *   ① 빈 허브 비공개(Task 8 Codex F4) — 허브 생성 도구가 만든 허브·편집기에서 만든 허브 모두. 자동 게시는 사용자 0(검토 기록 없음)으로.
 *   ② /notices/·/columns/ 목록·쪽 나눔·옛 /category/… 301(Task 8 판단 ① 이전 — 목록 템플릿 시험은 templates.spec 이 새 주소로 본다).
 *   ③ 빈 게시판(글 0건) = 404·메뉴·llms 없음(코디네이터 2026-11-15 ③).
 *   ④ MedicalClinic @id 하나({home}/#clinic)가 모든 쪽에서 같다. 홈 WebPage @type = FAQPage(바꾸지 않음 — 보고서 근거).
 * 시험이 만든 글·페이지·응용 프로그램 비밀번호는 끝에 지운다(이름에 RUN). 시드(dev/mu-plugins/kplant-dev-seed.php) 허브·하위는 상태만 읽는다.
 */
import { expect, request as playwrightRequest, test } from '@playwright/test';
import { categoryId, login, paragraph, restDelete, restGet, restPost, type Actor } from './wp';
import { AD_BANNED } from './ad-rules';
import { setupSite } from '../../tools/setup-site';
import { foreignPages } from '../../tools/i18n-pages';
import { runFixtures } from '../../tools/fixtures';

const RUN = `${Date.now().toString(36)}${Math.random().toString(36).slice(2, 6)}`;
const BOTS = ['GPTBot', 'OAI-SearchBot', 'ChatGPT-User', 'ClaudeBot', 'Claude-SearchBot', 'anthropic-ai', 'Google-Extended', 'PerplexityBot', 'Applebot-Extended', 'CCBot', 'Yeti'];
// 의료광고 금지 표현 — 한 곳(ad-rules.ts). "아동발달전문지도사" 자격명만 예외(대표 확인 2026-11-25), 단위 시험 tests/unit/ad-rules.test.ts.
// 병원 의견(2026-11-19 수정 1차): 발달·언어 허브 삭제(8 → 7), 성장·성조숙증 앞으로.
const HUBS = ['about', 'guide', 'growth', 'checkup', 'allergy', 'adult', 'health'];

test.describe.configure({ timeout: 300_000 });

let admin: Actor;
let director: Actor;

test.beforeAll(async ({ baseURL }) => {
  admin = await login(baseURL!, 'admin');
  director = await login(baseURL!, 'director1');
  // pnpm fixtures(로컬 전용)와 같은 함수 — 공지 11건·칼럼 1건·허브마다 공개 하위·진료시간·의료진(없을 때만 만든다).
  await runFixtures(baseURL!);
});

test.afterAll(async () => {
  for (const a of [admin, director]) await a?.ctx.dispose();
});

interface Raw {
  status: number;
  type: string;
  location: string;
  text: string;
}

/** 쿠키 없는 요청(리다이렉트 따라가지 않음, 캐시 금지). */
async function raw(baseURL: string, path: string, headers: Record<string, string> = {}): Promise<Raw> {
  const ctx = await playwrightRequest.newContext({ baseURL, storageState: { cookies: [], origins: [] } });
  try {
    const res = await ctx.get(path, { headers: { 'Cache-Control': 'no-cache, no-store', Pragma: 'no-cache', ...headers }, maxRedirects: 0 });
    return { status: res.status(), type: res.headers()['content-type'] ?? '', location: res.headers()['location'] ?? '', text: await res.text() };
  } finally {
    await ctx.dispose();
  }
}

const locs = (xml: string) => [...xml.matchAll(/<loc>([^<]+)<\/loc>/g)].map((m) => m[1].replace(/&amp;/g, '&'));
const llmsUrls = (txt: string) => [...txt.matchAll(/\]\((https?:\/\/[^)\s]+)\)/g)].map((m) => m[1]);

/** 모든 주소가 익명 200(4개씩). */
async function allOk(baseURL: string, urls: string[]) {
  const bad: string[] = [];
  const list = [...new Set(urls)];
  for (let i = 0; i < list.length; i += 4) {
    await Promise.all(
      list.slice(i, i + 4).map(async (u) => {
        const r = await raw(baseURL, new URL(u).pathname + new URL(u).search);
        if (r.status !== 200) bad.push(`${r.status} ${u}`);
      }),
    );
  }
  expect(bad, '익명 200 아님').toEqual([]);
}

function graph(html: string): Record<string, any>[] {
  return [...html.matchAll(/<script[^>]*type="application\/ld\+json"[^>]*>([\s\S]*?)<\/script>/gi)].flatMap((m) => {
    const b = JSON.parse(m[1]);
    return Array.isArray(b['@graph']) ? b['@graph'] : [b];
  });
}

const types = (n: Record<string, any>) => (Array.isArray(n['@type']) ? n['@type'] : [n['@type']]) as string[];

async function post(a: Actor, slug: string, cat: string, extra: Record<string, unknown> = {}) {
  const r = await restPost(a, '/wp/v2/posts', { title: `T9 ${slug}`, slug, status: 'publish', categories: [await categoryId(admin, cat)], content: paragraph('T9 시험 글'), ...extra });
  expect(r.status, `${cat} 글 ${slug}`).toBe(201);
  return r.body as { id: number; link: string; slug: string };
}

async function page(a: Actor, data: Record<string, unknown>) {
  const r = await restPost(a, '/wp/v2/pages', { content: paragraph('T9 시험 페이지'), ...data });
  expect(r.status, `페이지 ${String(data.slug)}`).toBe(201);
  return r.body as { id: number; link: string; status: string };
}

async function pageStatus(id: number): Promise<string> {
  const r = await restGet(admin, `/wp/v2/pages/${id}?context=edit`);
  expect(r.status).toBe(200);
  return r.body.status as string;
}

async function byPath(path: string) {
  return restGet(admin, `/kplant/v1/pages/by-path?path=${encodeURIComponent(path)}`);
}

// ── ② 주소 ────────────────────────────────────────────────────────

test('주소 — 글 /%category%/%postname%/: 공지 /notices/{slug}/·칼럼 /columns/{slug}/ 200, 목록 /notices/·/columns/ 200, /category/… → 301 새 주소, 화면 링크에 /category/ 없음', async ({ baseURL }) => {
  const notice = await post(admin, `t9-notice-${RUN}`, 'notices');
  const column = await post(admin, `t9-column-${RUN}`, 'columns');
  try {
    expect(notice.link).toBe(`${baseURL}/notices/t9-notice-${RUN}/`);
    expect(column.link).toBe(`${baseURL}/columns/t9-column-${RUN}/`);
    for (const p of [`/notices/t9-notice-${RUN}/`, `/columns/t9-column-${RUN}/`]) expect((await raw(baseURL!, p)).status, p).toBe(200);

    const list = await raw(baseURL!, '/notices/');
    expect(list.status, '/notices/').toBe(200);
    expect(list.text).toContain(`T9 t9-notice-${RUN}`);
    const cols = await raw(baseURL!, '/columns/');
    expect(cols.status, '/columns/').toBe(200);
    expect(cols.text).toContain(`T9 t9-column-${RUN}`);

    for (const [from, to] of [
      ['/category/notices/', '/notices/'],
      ['/category/columns/', '/columns/'],
      ['/category/notices/page/2/', '/notices/page/2/'],
      ['/category/notices', '/notices/'],
    ]) {
      const r = await raw(baseURL!, from);
      expect([r.status, r.location], from).toEqual([301, `${baseURL}${to}`]);
    }

    // 카테고리 주소(term_link)도 새 주소 — 브레드크럼·사이트맵·메뉴가 /category/ 를 내지 않는다.
    for (const p of ['/', `/notices/t9-notice-${RUN}/`, '/notices/', `/columns/t9-column-${RUN}/`]) {
      const html = (await raw(baseURL!, p)).text;
      expect(html.match(/\/category\/(notices|columns)/g) ?? [], `${p} 에 /category/ 링크 0`).toEqual([]);
    }
    const crumbs = (await raw(baseURL!, `/notices/t9-notice-${RUN}/`)).text.match(/<nav[^>]*kplant-breadcrumb[\s\S]*?<\/nav>/)?.[0] ?? '';
    expect(crumbs, '공지 글 브레드크럼 → /notices/').toContain(`href="${baseURL}/notices/"`);
  } finally {
    await restDelete(admin, `/wp/v2/posts/${notice.id}?force=true`);
    await restDelete(admin, `/wp/v2/posts/${column.id}?force=true`);
  }
});

test('공지 목록 쪽 나눔 — /notices/page/2/ 200(10개 넘을 때), 없는 쪽 404', async ({ baseURL }) => {
  const notices = await categoryId(admin, 'notices');
  const made: number[] = [];
  const total = async () => Number((await admin.ctx.get(`/wp-json/wp/v2/posts?categories=${notices}&per_page=1`, { headers: admin.headers })).headers()['x-wp-total'] ?? '0');
  try {
    for (let i = await total(); i < 11; i++) {
      const r = await restPost(admin, '/wp/v2/posts', { title: `T9 쪽 ${i} ${RUN}`, slug: `t9-page-${i}-${RUN}`, status: 'publish', date: `2017-01-${String(i + 1).padStart(2, '0')}T09:00:00`, categories: [notices], content: paragraph('쪽 나눔 시험') });
      expect(r.status).toBe(201);
      made.push(r.body.id);
    }
    expect((await raw(baseURL!, '/notices/page/2/')).status, '2쪽').toBe(200);
    expect((await raw(baseURL!, '/notices/page/999/')).status, '없는 쪽').toBe(404);
  } finally {
    for (const id of made) await restDelete(admin, `/wp/v2/posts/${id}?force=true`);
  }
});

// ── ③ 빈 게시판 ───────────────────────────────────────────────────

test('빈 게시판 — 칼럼 0건이면 /columns/ 404·메뉴·더보기·llms 없음, 1건 게시하면 200·메뉴(건강정보 끝)·llms, 다시 0건이면 404', async ({ baseURL }) => {
  const cat = await categoryId(admin, 'columns');
  const live = ((await restGet(admin, `/wp/v2/posts?categories=${cat}&per_page=100&status=publish&_fields=id`)).body as { id: number }[]).map((p) => p.id);
  for (const id of live) expect((await restPost(admin, `/wp/v2/posts/${id}`, { status: 'draft' })).status).toBe(200);
  let made = 0;
  try {
    const closed = async (why: string) => {
      expect((await raw(baseURL!, '/columns/')).status, `${why} /columns/`).toBe(404);
      const home = (await raw(baseURL!, '/')).text;
      expect(home.includes(`${baseURL}/columns/"`), `${why} 홈에 /columns/ 링크 없음`).toBe(false);
      expect((await raw(baseURL!, '/llms.txt')).text, `${why} llms`).not.toContain(`${baseURL}/columns/`);
    };
    await closed('0건');
    made = (await post(admin, `t9-only-column-${RUN}`, 'columns')).id;
    expect((await raw(baseURL!, '/columns/')).status, '1건 /columns/').toBe(200);
    const home = (await raw(baseURL!, '/')).text;
    const gnb = home.match(/<nav[^>]*kplant-gnb[\s\S]*?<\/nav>/)?.[0] ?? '';
    expect(gnb, '머리 메뉴에 원장 칼럼').toContain(`href="${baseURL}/columns/"`);
    expect((await raw(baseURL!, '/llms.txt')).text).toContain(`[원장 칼럼](${baseURL}/columns/)`);
    await restDelete(admin, `/wp/v2/posts/${made}?force=true`);
    made = 0;
    await closed('다시 0건');
  } finally {
    if (made) await restDelete(admin, `/wp/v2/posts/${made}?force=true`);
    for (const id of live) await restPost(admin, `/wp/v2/posts/${id}`, { status: 'publish' });
  }
});

// Task 9 수정 1 — Codex T9-C03: 비밀번호가 걸린 글·페이지는 공개 근거가 아니다(게시판 열림·허브 하위·llms 링크에서 뺀다).
test('비밀번호 글·페이지 — 비밀번호 칼럼만 있으면 /columns/ 404·llms 없음, 비밀번호 하위만 있는 허브 익명 404·llms 없음, 비밀번호 페이지는 llms 제목·주소 없음(본문은 비밀번호 양식)', async ({ baseURL }) => {
  const cat = await categoryId(admin, 'columns');
  const live = ((await restGet(admin, `/wp/v2/posts?categories=${cat}&per_page=100&status=publish&_fields=id`)).body as { id: number }[]).map((p) => p.id);
  for (const id of live) expect((await restPost(admin, `/wp/v2/posts/${id}`, { status: 'draft' })).status).toBe(200);
  const posts: number[] = [];
  const pages: number[] = [];
  try {
    posts.push((await post(admin, `t9-pw-column-${RUN}`, 'columns', { password: 'secret' })).id);
    expect((await raw(baseURL!, '/columns/')).status, '비밀번호 칼럼만 → /columns/ 404').toBe(404);
    expect((await raw(baseURL!, '/llms.txt')).text, 'llms 게시판 없음').not.toContain(`${baseURL}/columns/`);

    const hub = await page(admin, { title: `T9 비번 허브 ${RUN}`, slug: `t9-pwhub-${RUN}`, status: 'publish', template: 'page-hub' });
    pages.push(hub.id);
    pages.push((await page(admin, { title: `T9 비번 하위 ${RUN}`, slug: 'secret-child', parent: hub.id, status: 'publish', password: 'secret' })).id);
    expect(await pageStatus(hub.id), '비밀번호 하위만 → 허브 비공개').toBe('private');
    expect((await raw(baseURL!, `/t9-pwhub-${RUN}/`)).status, '허브 익명 404').toBe(404);

    const growth = (await byPath('growth')).body.id as number;
    const pw = await page(admin, { title: `T9 비밀 페이지 ${RUN}`, slug: `t9-pwpage-${RUN}`, parent: growth, status: 'publish', password: 'secret' });
    pages.unshift(pw.id);
    const t = (await raw(baseURL!, '/llms.txt')).text;
    for (const hidden of [`t9-pwpage-${RUN}`, `T9 비밀 페이지 ${RUN}`, `t9-pwhub-${RUN}`, `T9 비번 허브 ${RUN}`]) expect(t, `llms 숨김 ${hidden}`).not.toContain(hidden);
    await allOk(baseURL!, llmsUrls(t));
    const view = await raw(baseURL!, new URL(pw.link).pathname);
    expect(view.text, '비밀번호 페이지 = 비밀번호 양식').toContain('post-password-form');
    expect(view.text, '본문 비공개').not.toContain('T9 시험 페이지');
  } finally {
    for (const id of posts) await restDelete(admin, `/wp/v2/posts/${id}?force=true`);
    for (const id of pages.reverse()) await restDelete(admin, `/wp/v2/pages/${id}?force=true`);
    for (const id of live) await restPost(admin, `/wp/v2/posts/${id}`, { status: 'publish' });
  }
});

// ── robots·llms·사이트맵·RSS ───────────────────────────────────────

// Task 9 수정 1 — Codex T9-C02: 관리 화면 '검색 엔진 차단'(blog_public 0 — 코어가 필터에 bool false 를 넘김)이면 robots 는 코어 출력 그대로.
test('robots.txt — 읽기 설정에서 검색 엔진 차단을 켜면 봇 허용 그룹·llms 주석·Sitemap 줄 없이 코어 출력 그대로, 끄면 다시 11봇', async ({ baseURL, browser }) => {
  const ctx = await browser.newContext({ baseURL, storageState: await admin.ctx.storageState() });
  const p = await ctx.newPage();
  const reading = async (block: boolean) => {
    await p.goto('/wp-admin/options-reading.php');
    await p.locator('#blog_public').setChecked(block);
    await Promise.all([p.waitForURL(/options-reading\.php\?settings-updated=true/), p.locator('#submit').click()]);
    expect(await p.locator('#blog_public').isChecked(), `검색 엔진 차단 ${block}`).toBe(block);
  };
  try {
    await reading(true);
    const r = await raw(baseURL!, '/robots.txt');
    expect(r.status).toBe(200);
    for (const ours of ['User-agent: GPTBot', 'User-agent: Yeti', '# llms.txt', `Sitemap: ${baseURL}/feed/`, 'Disallow: /*mod=document']) expect(r.text, `우리 줄 없음 ${ours}`).not.toContain(ours);
    expect(r.text, '코어 출력').toMatch(/^User-agent: \*$/m);
  } finally {
    await reading(false);
    await ctx.close();
  }
  expect((await raw(baseURL!, '/robots.txt')).text, '다시 공개 → 11봇').toContain('User-agent: GPTBot\nAllow: /');
});

test('robots.txt — 맨 위 llms 안내 주석, 봇 11개 각각 Allow: / · Disallow: /wp-admin/ · Allow: /wp-admin/admin-ajax.php · 상담 글 보기·쓰기 차단, Sitemap 2줄', async ({ baseURL }) => {
  const r = await raw(baseURL!, '/robots.txt');
  expect(r.status).toBe(200);
  expect(r.type).toMatch(/^text\/plain/);
  const lines = r.text.split(/\r?\n/).map((l) => l.trim());
  expect(lines[0], '맨 위 주석').toBe(`# llms.txt: ${baseURL}/llms.txt`);
  const groups = new Map<string, string[]>();
  let current: string[] | null = null;
  for (const l of lines) {
    const ua = l.match(/^User-agent:\s*(.+)$/i);
    if (ua) {
      current = [];
      groups.set(ua[1].trim(), current);
    } else if (/^(Allow|Disallow):/i.test(l) && current) current.push(l.replace(/\s+/g, ' '));
    else if (l === '') current = null;
  }
  for (const bot of ['*', ...BOTS]) {
    const g = groups.get(bot);
    expect(g, `${bot} 그룹`).toBeTruthy();
    if (bot !== '*') expect(g, `${bot} Allow: /`).toContain('Allow: /');
    for (const must of ['Disallow: /wp-admin/', 'Allow: /wp-admin/admin-ajax.php', 'Disallow: /*mod=document', 'Disallow: /*mod=editor']) expect(g, `${bot} ${must}`).toContain(must);
    expect(g, `${bot} 전체 차단 없음`).not.toContain('Disallow: /');
  }
  expect(lines.filter((l) => /^Sitemap:/i.test(l))).toEqual([`Sitemap: ${baseURL}/sitemap_index.xml`, `Sitemap: ${baseURL}/feed/`]);
});

// 코디네이터 2026-11-26 — 다음 웹마스터도구 인증 줄(설정 → kplant-core 설정 → 다음 웹마스터도구 인증, Kplant\Core\DaumVerify).
// 관리자 칸에 넣은 한 줄만 robots.txt 맨 위에 그대로, 규칙 밖(다른 지시문·줄바꿈)은 저장 거부·옛 값 유지, 비우면 줄 없음.
test('robots.txt — 다음 웹마스터도구 인증 줄: 관리자 저장 → 맨 첫 줄 그대로, 다른 지시문은 거부(옛 값 유지), 비우면 없음', async ({ baseURL, browser }) => {
  const LINE = '#DaumWebMasterTool:0a1116854467722d1ce727016accddcc2845abd3d9f0d95d696f919a9e3a4d3b:2nG8ivfYj6diA57DvzIb3A==';
  const ctx = await browser.newContext({ baseURL, storageState: await admin.ctx.storageState() });
  const p = await ctx.newPage();
  const save = async (value: string) => {
    await p.goto('/wp-admin/options-general.php?page=kplant-core-settings');
    await p.fill('#kplant-daum-webmaster-line', value);
    await Promise.all([p.waitForEvent('load'), p.click('#kplant-daum-webmaster-save')]);
    return { status: (await p.locator('#kplant-daum-webmaster-status').innerText()).trim(), after: await p.inputValue('#kplant-daum-webmaster-line') };
  };
  const first = async () => (await raw(baseURL!, '/robots.txt')).text.split(/\r?\n/)[0];
  try {
    expect((await p.goto('/wp-admin/options-general.php?page=kplant-core-settings'))?.status()).toBe(200);
    await expect(p.locator('#kplant-daum-webmaster')).toHaveText('다음 웹마스터도구 인증');

    const ok = await save(LINE);
    expect(ok.status).toContain('저장했습니다');
    expect(ok.after).toBe(LINE);
    expect(await first(), '맨 첫 줄 = 인증 줄 그대로').toBe(LINE);
    const r = await raw(baseURL!, '/robots.txt');
    expect(r.text.split(/\r?\n/)[1], '그다음 = llms 주석').toBe(`# llms.txt: ${baseURL}/llms.txt`);
    expect(r.text.match(/DaumWebMasterTool/g) ?? []).toHaveLength(1);

    for (const bad of ['Disallow: /', 'Sitemap: https://evil.example/s.xml', '#DaumWebMasterTool:abc def', '#NaverWebMaster:0a1116854467722d1ce727016accddcc']) {
      const no = await save(bad);
      expect(no.status, bad).toContain('저장하지 않았습니다');
      expect(no.after, `${bad} → 옛 값 그대로`).toBe(LINE);
      expect(await first(), `${bad} → robots 그대로`).toBe(LINE);
    }
    expect((await raw(baseURL!, '/robots.txt')).text, '끼워 넣은 지시문 없음').not.toMatch(/^Disallow: \/$|evil\.example|NaverWebMaster/m);

    // 앞의 '#' 를 빼고 붙여 넣어도 붙여서 저장한다(비운 뒤에 넣어 옛 값 유지와 구별 — Neon 3차 P3).
    expect((await save('')).after).toBe('');
    const noHash = await save(LINE.slice(1));
    expect(noHash.status).toContain('저장했습니다');
    expect(noHash.after).toBe(LINE);
    expect(await first(), "'#' 붙여 첫 줄").toBe(LINE);

    const cleared = await save('');
    expect(cleared.status).toContain('저장했습니다');
    expect(cleared.after).toBe('');
    expect(await first(), '비우면 맨 위 = llms 주석').toBe(`# llms.txt: ${baseURL}/llms.txt`);
    expect((await raw(baseURL!, '/robots.txt')).text).not.toContain('DaumWebMasterTool');
  } finally {
    await save('').catch(() => undefined);
    await ctx.close();
  }
});

// 코디네이터 2026-11-26(최종 미리보기): 홈 <title> 이 "삼성아이웰소아청소년과 -"(구분자만 남음), 칼럼이 10편을 넘자 홈에 rel=next /page/2/·"Page 2 of 2 -" 쪽.
// 홈 = 다른 쪽과 같은 형식(쪽 이름 - 사이트 이름, 쪽 이름 = 대표 승인 병원 슬로건), 홈 쪽 나눔 없음(/page/N/·?paged=N → 홈 301, rel=next·prev 없음).
test('홈 — <title> "병원 슬로건 - 사이트 이름"(끝에 구분자만 남지 않음), rel=next·prev 없음, /page/N/·?paged=N 은 홈으로 301, 영어 "Page N of M" 없음', async ({ baseURL }) => {
  // 사이트 이름(blogname)은 설정 값 그대로 — 운영은 "삼성아이웰소아청소년과"(runbook §3-5), 로컬 Playground 는 기본값.
  // 시험에서 사이트 이름을 바꾸지 않는다(%sitename% 을 쓰는 원장 승인 페이지 검토 표시가 내려간다 — fingerprint.spec 수정 8 결정 3).
  const site = (await restGet(admin, '/wp/v2/settings')).body.title as string;
  expect(site, '사이트 이름').toBeTruthy();
  const HOME_TITLE = `부모의 마음으로 미래의 건강과 꿈을 키웁니다 - ${site}`;
  // 홈 기본 질의가 한 쪽(10편)을 넘게 — 칼럼·공지 시험 글을 모자란 만큼 만든다(끝에 지움).
  const made: number[] = [];
  try {
    const total = Number((await admin.ctx.get('/wp-json/wp/v2/posts?per_page=1&status=publish')).headers()['x-wp-total'] ?? '0');
    const notices = await categoryId(admin, 'notices');
    for (let i = total; i < 12; i++) {
      const r = await restPost(admin, '/wp/v2/posts', { title: `홈 쪽 나눔 시험 ${RUN} ${i}`, content: paragraph('홈 쪽 나눔 시험 글'), status: 'publish', categories: [notices] });
      expect(r.status, JSON.stringify(r.body)).toBe(201);
      made.push(r.body.id as number);
    }
    const home = await raw(baseURL!, '/');
    expect(home.status).toBe(200);
    const title = home.text.match(/<title[^>]*>([\s\S]*?)<\/title>/i)?.[1]?.trim() ?? '';
    expect(title, '홈 제목').toBe(HOME_TITLE);
    expect(title, '끝·앞에 구분자만 남지 않음').not.toMatch(/^[\s\-–—|:·]|[\s\-–—|:·]$/);
    expect(home.text, '홈 rel=next·prev 없음').not.toMatch(/<link[^>]+rel=["'](next|prev)["']/i);
    expect(home.text).not.toMatch(/Page \d+ of \d+/);
    for (const p of ['/page/2/', '/page/3/', '/page/99/', '/?paged=2']) {
      const r = await raw(baseURL!, p);
      expect(r.status, `${p} → 301`).toBe(301);
      expect(r.location, `${p} → 홈`).toBe(`${baseURL}/`);
    }
    // 게시판 쪽 나눔은 그대로(공지 11건 이상 — fixtures): 2쪽 200·제목 "공지사항 2쪽".
    const board = await raw(baseURL!, '/notices/page/2/');
    expect(board.status, '/notices/page/2/ 그대로 200').toBe(200);
    expect(board.text).toMatch(/<title[^>]*>공지사항 2쪽 /);
  } finally {
    for (const id of made) await restDelete(admin, `/wp/v2/posts/${id}?force=true`);
  }
});

test('AI 봇 이름(GPTBot·ClaudeBot·Yeti)으로 접속해도 홈·llms.txt·robots.txt 200', async ({ baseURL }) => {
  for (const ua of ['Mozilla/5.0 (compatible; GPTBot/1.2; +https://openai.com/gptbot)', 'Mozilla/5.0 (compatible; ClaudeBot/1.0; +claudebot@anthropic.com)', 'Mozilla/5.0 (compatible; Yeti/1.1; +https://naver.me/spd)']) {
    for (const p of ['/', '/llms.txt', '/robots.txt']) expect((await raw(baseURL!, p, { 'User-Agent': ua })).status, `${ua} ${p}`).toBe(200);
  }
});

test('llms.txt — text/plain·병원 요약·갱신일·인용 안내·Store 진료시간·게시 페이지 제목+주소(전부 익명 200), 초안·비공개·빈 허브·상담 글 주소 0, 금지 문구 0', async ({ baseURL }) => {
  const growth = (await byPath('growth')).body.id as number;
  const draft = await page(admin, { title: `T9 초안 ${RUN}`, slug: `t9-draft-${RUN}`, parent: growth, status: 'draft' });
  const priv = await page(admin, { title: `T9 비공개 ${RUN}`, slug: `t9-private-${RUN}`, parent: growth, status: 'private' });
  const hub = await page(admin, { title: `T9 빈 허브 ${RUN}`, slug: `t9-emptyhub-${RUN}`, status: 'publish', template: 'page-hub' });
  try {
    const r = await raw(baseURL!, '/llms.txt');
    expect(r.status).toBe(200);
    expect(r.type).toBe('text/plain; charset=utf-8');
    const t = r.text;
    const lines = t.split('\n');
    expect(lines[0]).toBe('# 삼성아이웰소아청소년과');
    expect(t).toContain('> 삼성아이웰소아청소년과는 경기도 용인시 처인구 포곡읍에 있는 소아청소년과입니다.');
    // 갱신일 = 이번 시험 사이트에서 만든 페이지의 날짜(KST). 전체 검사는 몇 시간 걸려 자정을 넘길 수 있다 → 오늘 또는 어제(2026-11-29 — 날짜에 따라 깨지지 않게).
    const kstDay = (ms: number) => new Intl.DateTimeFormat('sv-SE', { timeZone: 'Asia/Seoul' }).format(new Date(ms));
    const updated = /^갱신 (\d{4}-\d{2}-\d{2})$/m.exec(t)?.[1];
    expect([kstDay(Date.now()), kstDay(Date.now() - 86_400_000)], '갱신일 = 이번 사이트에서 만든 페이지(KST — 오늘 또는 자정 넘긴 어제)').toContain(updated);
    expect(t).toMatch(/^인용할 때는 해당 페이지 주소를 함께 적어 주세요\.$/m);
    expect(t).toContain('- 주소: 경기도 용인시 처인구 포곡읍 포곡로 113, 2층(우상빌딩)');
    expect(t).toContain('- 전화: 031-322-7799');
    expect(t).toContain('- 화~금: 09:00~18:00 (점심 13:00~14:00)');
    expect(t).toContain('- 토·일·공휴일: 09:00~13:00');
    expect(t).toContain('- 휴진: 매주 월요일(공휴일 포함) · 매월 마지막주 일요일');
    for (const hubSlug of HUBS) expect(t, `허브 ${hubSlug}`).toContain(`(${baseURL}/${hubSlug}/)`);
    expect(t).toContain(`(${baseURL}/growth/precocious-puberty-test/)`);
    expect(t).toContain(`[공지사항](${baseURL}/notices/)`);
    for (const hidden of [draft.link, priv.link, `${baseURL}/t9-emptyhub-${RUN}/`, `t9-draft-${RUN}`, `t9-private-${RUN}`, `t9-emptyhub-${RUN}`]) expect(t, `숨김 ${hidden}`).not.toContain(hidden);
    expect(t).not.toMatch(/mod=document|mod=editor|kboard|uid=|\/category\//);
    expect(t).not.toMatch(/\[미확인\]|\bC\d{1,2}\b/);
    expect(t.match(AD_BANNED)?.[0] ?? null, '의료광고 금지 표현').toBeNull();
    await allOk(baseURL!, llmsUrls(t));
  } finally {
    for (const id of [draft.id, priv.id, hub.id]) await restDelete(admin, `/wp/v2/pages/${id}?force=true`);
  }
});

test('llms.txt — 관리자 진료시간 화면에서 임시 휴진을 저장하면 llms 진료 문구에 그날·사유가 나오고, 지우면 사라진다', async ({ baseURL }) => {
  const reason = `T9 임시 휴진 ${RUN}`;
  const res = await admin.ctx.get('/wp-admin/admin.php?page=kplant-hours');
  const form = [...(await res.text()).matchAll(/<form\b[\s\S]*?<\/form>/g)].map((m) => m[0]).find((f) => f.includes('value="kplant_hours_add"'));
  const nonce = form?.match(/name="_wpnonce" value="([0-9a-f]{10})"/)?.[1];
  expect(nonce, '추가 폼 nonce').toBeTruthy();
  const add = await admin.ctx.post('/wp-admin/admin-post.php', { form: { action: 'kplant_hours_add', _wpnonce: nonce!, date: '2027-02-17', type: 'closed', reason }, maxRedirects: 0 });
  expect(add.status(), '저장').toBe(302);
  try {
    expect((await raw(baseURL!, '/llms.txt')).text).toContain(`- 2월 17일(수): 휴진 · ${reason}`);
  } finally {
    const del = await admin.ctx.post('/wp-admin/admin-post.php', { form: { action: 'kplant_hours_delete', _wpnonce: nonce!, date: '2027-02-17' }, maxRedirects: 0 });
    expect(del.status(), '삭제').toBe(302);
  }
  expect((await raw(baseURL!, '/llms.txt')).text).not.toContain(reason);
});

test('sitemap_index.xml — 페이지·글(공지·칼럼) 사이트맵, 칼럼·공지 새 주소, 초안·비공개 페이지·빈 허브·상담 글 0, 모든 주소 익명 200', async ({ baseURL }) => {
  const column = await post(admin, `t9-sm-column-${RUN}`, 'columns');
  const growth = (await byPath('growth')).body.id as number;
  const draft = await page(admin, { title: `T9 초안 ${RUN}`, slug: `t9-sm-draft-${RUN}`, parent: growth, status: 'draft' });
  const priv = await page(admin, { title: `T9 비공개 ${RUN}`, slug: `t9-sm-private-${RUN}`, parent: growth, status: 'private' });
  const hub = await page(admin, { title: `T9 빈 허브 ${RUN}`, slug: `t9-sm-emptyhub-${RUN}`, status: 'publish', template: 'page-hub' });
  try {
    const index = await raw(baseURL!, '/sitemap_index.xml');
    expect(index.status).toBe(200);
    const maps = locs(index.text);
    expect(maps).toContain(`${baseURL}/page-sitemap.xml`);
    expect(maps).toContain(`${baseURL}/post-sitemap.xml`);
    const all: string[] = [];
    for (const m of maps) {
      const r = await raw(baseURL!, new URL(m).pathname);
      expect(r.status, m).toBe(200);
      all.push(...locs(r.text));
    }
    expect(all).toContain(`${baseURL}/columns/t9-sm-column-${RUN}/`);
    expect(all.some((u) => u.startsWith(`${baseURL}/notices/`)), '공지 글 새 주소').toBe(true);
    expect(all).toContain(`${baseURL}/growth/`);
    expect(all).toContain(`${baseURL}/growth/precocious-puberty-test/`);
    for (const hidden of [`t9-sm-draft-${RUN}`, `t9-sm-private-${RUN}`, `t9-sm-emptyhub-${RUN}`]) expect(all.filter((u) => u.includes(hidden)), hidden).toEqual([]);
    expect(all.filter((u) => /mod=document|mod=editor|kboard|uid=|\/category\/(notices|columns)/.test(u))).toEqual([]);
    await allOk(baseURL!, all.filter((u) => !u.includes('/author/')));
  } finally {
    await restDelete(admin, `/wp/v2/posts/${column.id}?force=true`);
    for (const id of [draft.id, priv.id, hub.id]) await restDelete(admin, `/wp/v2/pages/${id}?force=true`);
  }
});

test('RSS /feed/ — 200 RSS, 공지·칼럼 글이 새 주소로', async ({ baseURL }) => {
  const notice = await post(admin, `t9-feed-${RUN}`, 'notices');
  try {
    const r = await raw(baseURL!, '/feed/');
    expect(r.status).toBe(200);
    expect(r.type).toMatch(/application\/rss\+xml/);
    expect(r.text).toContain(`<link>${baseURL}/notices/t9-feed-${RUN}/</link>`);
  } finally {
    await restDelete(admin, `/wp/v2/posts/${notice.id}?force=true`);
  }
});

// ── ① 빈 허브 비공개 ──────────────────────────────────────────────

test('허브 생성 도구 — 두 번 실행해도 허브·상담 중복 0, 새 허브는 하위 게시 전까지 비공개(익명 404), 하위 게시 → 200, 내리면 다시 비공개', async ({ baseURL }) => {
  const app = await restPost(admin, '/wp/v2/users/me/application-passwords', { name: `t9-setup-${RUN}` });
  expect(app.status, '응용 프로그램 비밀번호').toBe(201);
  const auth = { user: 'admin', appPassword: app.body.password as string };
  const extra = { path: `t9hub-${RUN}`, title: `T9 허브 ${RUN}`, menu_order: 99 };
  const logs: string[] = [];
  const log = (s: string) => logs.push(s);
  let hubId = 0;
  let child = 0;
  try {
    const first = await setupSite({ baseUrl: baseURL!, auth, hubs: 'default', extraHubs: [extra], log });
    const second = await setupSite({ baseUrl: baseURL!, auth, hubs: 'default', extraHubs: [extra], log });
    expect(first.created, '첫 실행: 시드에 없는 시험 허브만 만듦').toEqual([extra.path]);
    expect(second.created, '두 번째 실행: 만든 것 없음').toEqual([]);
    // /privacy/ = 개인정보처리방침(2026-11-25) — 로컬은 fixtures 가 먼저 게시해 두므로 두 번 모두 "있음".
    // 외국어 쪽 30개(2026-11-26 — content/i18n) — 로컬은 시드가 먼저 게시해 두므로 두 번 모두 "있음".
    expect([...second.skipped].sort()).toEqual([...HUBS, 'consult', 'privacy', extra.path, ...foreignPages().map((p) => p.path)].sort());
    expect(logs.join('\n'), '로그에 비밀번호 없음').not.toContain(auth.appPassword);
    for (const slug of [...HUBS, 'consult', 'privacy', extra.path]) {
      const r = await restGet(admin, `/wp/v2/pages?slug=${slug}&parent=0&status=publish,private,draft,pending,future&context=edit&_fields=id`);
      expect(r.body.length, `${slug} 1개`).toBe(1);
    }
    hubId = (await byPath(extra.path)).body.id;
    const made = await restGet(admin, `/wp/v2/pages/${hubId}?context=edit`);
    expect([made.body.status, made.body.template], '하위 없는 허브 = 비공개·허브 템플릿').toEqual(['private', 'page-hub']);
    expect((await raw(baseURL!, `/${extra.path}/`)).status, '하위 없음 → 익명 404').toBe(404);

    child = (await page(director, { title: `T9 하위 ${RUN}`, slug: 'child', parent: hubId, status: 'publish' })).id;
    expect(await pageStatus(hubId), '하위 게시 → 허브 게시').toBe('publish');
    expect((await raw(baseURL!, `/${extra.path}/`)).status, '익명 200').toBe(200);

    expect((await restPost(director, `/wp/v2/pages/${child}`, { status: 'draft' })).status).toBe(200);
    expect(await pageStatus(hubId), '하위 내림 → 다시 비공개').toBe('private');
    expect((await raw(baseURL!, `/${extra.path}/`)).status, '다시 익명 404').toBe(404);
  } finally {
    if (child) await restDelete(admin, `/wp/v2/pages/${child}?force=true`);
    if (hubId) await restDelete(admin, `/wp/v2/pages/${hubId}?force=true`);
    await restDelete(admin, `/wp/v2/users/me/application-passwords/${app.body.uuid}`);
  }
});

test('편집기에서 만든 허브(템플릿 page-hub) — 하위 없이 게시해도 비공개, 원장이 하위를 게시하면 자동 게시(검토 기록·배지·reviewedBy 0, 본문 그대로), 하위 삭제·휴지통 → 비공개, 표식 없는 손 비공개 허브는 그대로', async ({ baseURL }) => {
  const content = `<!-- wp:paragraph -->\n<p onclick="">T9 허브 소개 ${RUN}</p>\n<!-- /wp:paragraph -->`;
  const hub = await page(admin, { title: `T9 편집기 허브 ${RUN}`, slug: `t9-edhub-${RUN}`, status: 'publish', template: 'page-hub', content });
  const manual = await page(admin, { title: `T9 손 비공개 허브 ${RUN}`, slug: `t9-manualhub-${RUN}`, status: 'private', template: 'page-hub' });
  const ids: number[] = [];
  try {
    const hidden = (await restGet(admin, `/wp/v2/pages/${hub.id}?context=edit`)).body;
    expect(hidden.status, '하위 없이 게시 → 비공개').toBe('private');
    expect(hidden.content.raw, '자동 비공개도 본문 그대로(사용자 0 저장이 본문을 다시 거르지 않음)').toBe(content);
    expect((await raw(baseURL!, `/t9-edhub-${RUN}/`)).status).toBe(404);

    ids.push((await page(director, { title: `T9 원장 하위 ${RUN}`, slug: 'a', parent: hub.id, status: 'publish' })).id);
    // 통합 1(Task 6 수정 13): 편집 패널 REST(?context=edit)는 승인 계산 = 해제 지점이라 그 0·'' 만으로는 "자동 게시가 기록을 만들지 않았다"와 "읽기가 지웠다"를
    // 가르지 못한다 → 편집 패널을 읽기 전에 저장값 그대로(통제 확장 /kplant-fx/v1/raw — 승인 계산 없음): 검토 기록 0·'' · 해제 기록 없음.
    const stored = await restGet(admin, `/kplant-fx/v1/raw?id=${hub.id}`);
    expect([stored.status, stored.body.by, stored.body.at, stored.body.lapse], '자동 게시 = 저장된 검토 기록 없음·해제 기록 없음').toEqual([200, 0, '', null]);
    const after = (await restGet(admin, `/wp/v2/pages/${hub.id}?context=edit`)).body;
    expect(after.status, '원장 하위 게시 → 허브 게시').toBe('publish');
    expect(after.content.raw, '자동 게시도 본문 그대로').toBe(content);
    expect([after.meta.kplant_reviewed_by, after.meta.kplant_reviewed_at], '자동 게시 = 검토 기록 없음').toEqual([0, '']);
    const v = await raw(baseURL!, `/t9-edhub-${RUN}/`);
    expect(v.status).toBe(200);
    expect(v.text).not.toContain('kplant-review-badge');
    expect(graph(v.text).some((n) => 'reviewedBy' in n || 'lastReviewed' in n), 'JSON-LD reviewedBy 없음').toBe(false);
    expect(v.text, '하위 카드').toContain(`${baseURL}/t9-edhub-${RUN}/a/`);

    // 둘째 하위 게시 뒤 하나를 휴지통 → 아직 하위 있음 → 게시 유지, 마지막 하나 영구 삭제 → 비공개.
    ids.push((await page(director, { title: `T9 원장 하위2 ${RUN}`, slug: 'b', parent: hub.id, status: 'publish' })).id);
    expect((await restDelete(director, `/wp/v2/pages/${ids[0]}`)).status, '휴지통').toBe(200);
    expect(await pageStatus(hub.id), '하위 1개 남음').toBe('publish');
    expect((await restDelete(admin, `/wp/v2/pages/${ids[1]}?force=true`)).status).toBe(200);
    ids.pop();
    expect(await pageStatus(hub.id), '마지막 하위 삭제 → 비공개').toBe('private');
    expect((await raw(baseURL!, `/t9-edhub-${RUN}/`)).status).toBe(404);

    // 사람이 손으로 비공개로 둔 허브(표식 없음)는 하위가 게시돼도 자동 게시하지 않는다.
    ids.push((await page(director, { title: `T9 손 허브 하위 ${RUN}`, slug: 'c', parent: manual.id, status: 'publish' })).id);
    expect(await pageStatus(manual.id), '손 비공개 허브 그대로').toBe('private');
  } finally {
    for (const id of ids) await restDelete(admin, `/wp/v2/pages/${id}?force=true`);
    for (const id of [hub.id, manual.id]) await restDelete(admin, `/wp/v2/pages/${id}?force=true`);
  }
});

// ── ④ MedicalClinic @id ────────────────────────────────────────────

test('MedicalClinic @id 하나 — 홈·허브·T2·원장·공지 목록·공지 글·칼럼 목록·칼럼 글 모두 {home}/#clinic 노드 1개, 다른 기관 노드 없음, 참조(publisher·worksFor·about)도 같은 @id, 홈 WebPage = FAQPage', async ({ baseURL }) => {
  const notice = await post(admin, `t9-ld-notice-${RUN}`, 'notices');
  const column = await post(admin, `t9-ld-column-${RUN}`, 'columns');
  const clinicId = `${baseURL}/#clinic`;
  try {
    for (const p of ['/', '/growth/', '/growth/precocious-puberty-test/', '/about/doctors/go-sihwan/', '/notices/', `/notices/t9-ld-notice-${RUN}/`, '/columns/', `/columns/t9-ld-column-${RUN}/`]) {
      const r = await raw(baseURL!, p);
      expect(r.status, p).toBe(200);
      const g = graph(r.text);
      const orgs = g.filter((n) => types(n).some((t) => /^(MedicalClinic|Organization|LocalBusiness|Place|MedicalOrganization|Hospital)$/.test(t)));
      expect(orgs.map((n) => [types(n).join('+'), n['@id']]), `${p} 기관 노드`).toEqual([['MedicalClinic', clinicId]]);
      const refs = JSON.stringify(g).match(/"(publisher|worksFor|provider|sourceOrganization)":\{"@id":"[^"]+"\}/g) ?? [];
      expect(refs.length, `${p} 기관 참조 있음`).toBeGreaterThan(0);
      for (const ref of refs) expect(ref, `${p} ${ref}`).toContain(`"@id":"${clinicId}"`);
      if (p === '/') {
        const web = g.find((n) => n['@id'] === `${baseURL}/#webpage`);
        expect(web && types(web), '홈 WebPage @type').toEqual(['FAQPage']);
        expect(web?.about, '홈 WebPage about = 병원').toEqual({ '@id': clinicId });
      }
    }
  } finally {
    await restDelete(admin, `/wp/v2/posts/${notice.id}?force=true`);
    await restDelete(admin, `/wp/v2/posts/${column.id}?force=true`);
  }
});

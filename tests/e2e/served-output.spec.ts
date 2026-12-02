/**
 * Task 6 수정 12 — 공개 판정 = 실제로 보낸 화면(Codex 재확인 8 C8-1 뒤 코디네이터 Ruling).
 * 원칙: 원장 검토 기록(배지·JSON-LD reviewedBy/lastReviewed)은 원장이 승인한 내용에만 붙는다. 직원 변경은 원장 승인 없이 공개되지 않는다.
 *
 * - C8-1 공급 Rank Math HTML 사이트맵(메인 루프 the_content)이 승인 페이지 본문에 직원 공지 목록을 넣는다 → 직원이 자기 공지 제목만 바꾸면 바로 다음 공개
 *   응답(익명·로그인)에서 검토 3표시 000, 기록 0·'', 점검 화면 "해제됨".
 * - Codex §3 문맥 분기(통제 확장 dev/mu-plugins/kplant-served-fixtures.php): 요청 종류(1264)·로그인(1058)·루프(1054)·직접 호출(1064) → 공개 응답 000.
 * - 다른 문맥(REST content.rendered·미리보기·임베드)에는 검토 표시가 없다. 같은 페이지의 공개 화면은 111.
 * - 과잉 차단 없음: 로컬 시드 T2 시험 페이지 본문을 원장이 게시 → 익명·로그인(직원·원장·관리자) 모두 배지·reviewedBy·lastReviewed.
 * - 수정 13(Codex 재확인 9 C9-1 뒤 코디네이터 Ruling): 공개 응답 차이는 그 응답만 닫는다 — 저장된 검토 기록은 승인 계산(고정 문맥 — 편집 패널·점검 등)만
 *   지운다. 공개 차이는 점검 화면 알림 한 줄(페이지당 10분에 한 번). Codex 재현 A(본문 쪽 나눔 /2/)·B(KBoard 링크에 들어가는 ?utm_source)·동시 10요청·
 *   익명 REST ?x=y·원장 편집 패널(?context=edit&_locale=user)이 기록을 지우지 않는다. 저장값은 통제 확장의 /kplant-fx/v1/raw(DB 그대로)로 본다.
 * "3표시" = 배지 요소·JSON-LD reviewedBy·lastReviewed. 공개 화면은 캐시 금지 요청. 원장 게시 요청에 X-Kplant-Now 를 주면 검토일이 고정된다.
 */
import { expect, request as playwrightRequest, test } from '@playwright/test';
import { categoryId, login, paragraph, publicView, restDelete, restGet, restPost, type Actor } from './wp';

const RUN = Date.now().toString(36);
const NOW = '2026-11-17T10:00:00+09:00';
type Node = Record<string, any>;

let admin: Actor;
let director: Actor;
let staff: Actor;
let directorName: string;

const at = (a: Actor, now: string): Actor => ({ ...a, headers: { ...a.headers, 'X-Kplant-Now': now } });

interface Seen {
  html: string;
  badge: string | null;
  page: Node | null;
}

function graphOf(html: string): Node[] {
  return [...html.matchAll(/<script[^>]*type="application\/ld\+json"[^>]*>([\s\S]*?)<\/script>/gi)].flatMap((m) => {
    const b = JSON.parse(m[1]);
    return Array.isArray(b['@graph']) ? b['@graph'] : [b];
  });
}

function seen(html: string): Seen {
  const m = html.match(/<p\b[^>]*class="[^"]*\bkplant-review-badge\b[^"]*"[^>]*>([\s\S]*?)<\/p>/);
  const pages = graphOf(html).filter((n) => ([] as string[]).concat(n['@type'] ?? []).includes('MedicalWebPage'));
  return { html, badge: m ? m[1].replace(/<[^>]+>/g, '').trim() : null, page: pages[0] ?? null };
}

/** 공개 응답 — $actor 없으면 익명(쿠키 없음), 있으면 그 계정의 로그인 요청. */
async function view(link: string, baseURL: string, actor?: Actor): Promise<Seen> {
  if (!actor) {
    const v = await publicView(baseURL, link);
    expect(v.status, `공개 ${link}`).toBe(200);
    return seen(v.html);
  }
  const url = new URL(link);
  url.searchParams.set('kplant_nc', `${Date.now()}${Math.random().toString(36).slice(2)}`);
  const r = await actor.ctx.get(url.toString(), { headers: { 'Cache-Control': 'no-cache' } });
  expect(r.status(), `${actor.login} 공개 ${link}`).toBe(200);
  return seen(await r.text());
}

/** 검토 3표시 111 — 배지 글자·reviewedBy·lastReviewed 값까지, 응답에 표식 없음. */
function shown(s: Seen, label: string) {
  expect(s.badge, `${label} · 배지`).toBe(`의학적 검토: ${directorName} · 기준일 2026.11.01`);
  expect([s.page?.reviewedBy, s.page?.lastReviewed], `${label} · JSON-LD reviewedBy·lastReviewed`).toEqual([{ '@type': 'Person', name: directorName }, '2026-11-17']);
  expect(/<!--\/?kplant:/.test(s.html), `${label} · 표식 남지 않음`).toBe(false);
}

/** 검토 3표시 000 — JSON-LD MedicalWebPage 는 있고 검토 필드만 없다. */
function hidden(s: Seen, label: string) {
  expect(s.badge, `${label} · 배지 없음`).toBeNull();
  expect(s.html.includes('의학적 검토:'), `${label} · 배지 글자 없음`).toBe(false);
  expect(s.page, `${label} · MedicalWebPage 있음`).not.toBeNull();
  expect([s.page?.reviewedBy, s.page?.lastReviewed], `${label} · reviewedBy·lastReviewed 없음`).toEqual([undefined, undefined]);
}

/** 편집 패널 REST(?context=edit)의 검토 값 — 승인 계산(고정 문맥)을 돌려 다르면 그 자리에서 해제한다(수정 13 Ruling 2). */
async function rawReview(id: number): Promise<[unknown, unknown]> {
  const meta = (await restGet(admin, `/wp/v2/pages/${id}?context=edit`)).body.meta;
  return [meta.kplant_reviewed_by, meta.kplant_reviewed_at];
}

interface Stored {
  by: number;
  at: string;
  lapse: { at: string; parts: string[] } | null;
  notes: ({ t: number; at?: string; parts?: string[]; url?: string; n: number } | string)[];
}

/** 저장된 값 그대로(통제 확장 /kplant-fx/v1/raw — DB 직접, 승인 계산을 돌리지 않는다): 검토 기록·해제 기록·공개 차이 알림 행 전부. */
async function stored(id: number): Promise<Stored> {
  const r = await restGet(admin, `/kplant-fx/v1/raw?id=${id}`);
  expect(r.status, `저장값 ${id}`).toBe(200);
  return r.body as Stored;
}

/** 쓴 공개 차이 알림(빈 자리 {t: 0} 은 뺀다). */
function notes(s: Stored): { t: number; at: string; parts: string[]; url: string; n: number }[] {
  return s.notes.filter((n): n is { t: number; at: string; parts: string[]; url: string; n: number } => typeof n === 'object' && n !== null && n.t > 0);
}

/** 쿼리를 덧붙이지 않은 그대로의 주소로 익명 GET(캐시 금지 헤더만) — KBoard 처럼 쿼리가 출력에 들어가는 페이지의 "깨끗한 주소". */
async function exact(url: string, baseURL: string): Promise<Seen> {
  const ctx = await playwrightRequest.newContext({ baseURL, storageState: { cookies: [], origins: [] } });
  try {
    const r = await ctx.get(url, { headers: { 'Cache-Control': 'no-cache, no-store', Pragma: 'no-cache' }, maxRedirects: 0 });
    expect(r.status(), `익명 ${url}`).toBe(200);
    return seen(await r.text());
  } finally {
    await ctx.dispose();
  }
}

/** 다른 글을 저장해 전역 콘텐츠 세대를 올린다(지문 캐시 빗나감 — 승인 계산이 다시 렌더한다). */
async function bumpGeneration(label: string) {
  const r = await restPost(admin, '/wp/v2/pages', { title: `T13 세대 ${label} ${RUN}`, status: 'draft', content: paragraph('T13 세대') });
  expect(r.status, `세대 올리기 ${label}`).toBe(201);
}

async function publish(id: number): Promise<string> {
  const r = await restPost(at(director, NOW), `/wp/v2/pages/${id}`, { status: 'publish' });
  expect(r.status, `원장 · 게시 ${id}`).toBe(200);
  return r.body.link as string;
}

async function directorDraft(label: string, content: string, meta: Record<string, unknown> = {}, extra: Record<string, unknown> = {}): Promise<number> {
  const r = await restPost(director, '/wp/v2/pages', { title: `T12 ${label} ${RUN}`, status: 'draft', content: `<!-- wp:kplant/review-badge /-->\n\n${content}`, meta: { kplant_data_asof: '2026-11-01', ...meta }, ...extra });
  expect(r.status, `원장 · 초안 ${label} ${JSON.stringify(r.body?.message ?? '')}`).toBe(201);
  return r.body.id as number;
}

async function auditRow(id: number): Promise<string | null> {
  const r = await admin.ctx.get('/wp-admin/tools.php?page=kplant-review-check');
  expect(r.status(), '점검 화면').toBe(200);
  const m = (await r.text()).match(new RegExp(`<tr><td>${id}</td>[\\s\\S]*?</tr>`));
  return m ? m[0].replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim() : null;
}

test.beforeAll(async ({ baseURL }) => {
  admin = await login(baseURL!, 'admin');
  director = await login(baseURL!, 'director1');
  staff = await login(baseURL!, 'staff1');
  const r = await restGet(director, '/wp/v2/users/me?context=edit');
  expect(r.status).toBe(200);
  directorName = r.body.name as string;
});

test.afterAll(async () => {
  for (const a of [admin, director, staff]) await a?.ctx.dispose();
});

test('수정 12 C8-1 · 수정 13 — Codex native-sitemap3: 공급 Rank Math HTML 사이트맵(메인 루프 the_content)이 승인 페이지 본문에 직원 공지 목록 → 승인 직후 익명·로그인 111 → 직원이 자기 공지 제목만 바꿈 → 바로 다음 공개 응답 익명·로그인 000 · (수정 13) 저장 기록 그대로·알림 out:body → 직원이 되돌리면 111 → 다시 바꿈 000 → 편집 패널 REST(승인 계산)가 기록 0·"" · 점검 화면 "해제됨"(out:body)', async ({ baseURL }) => {
  test.setTimeout(300_000);
  const notices = await categoryId(admin, 'notices');
  const n = await restPost(staff, '/wp/v2/posts', { title: `T12_SITEMAP_ORIGINAL_${RUN}`, content: paragraph('T12 공지'), status: 'publish', categories: [notices] });
  expect(n.status, '직원 · 공지 게시').toBe(201);
  const id = await directorDraft('sitemap', paragraph(`T12 사이트맵 페이지 ${RUN}`), { rank_math_title: `T12 사이트맵 ${RUN}`, rank_math_description: 'T12 고정 설명' });
  expect((await restPost(admin, '/kplant-fx/v1/sitemap', { action: 'configure', page: id })).status, 'Rank Math HTML 사이트맵 = 이 페이지(승인 전)').toBe(200);
  const title = async (t: string) => {
    expect((await restPost(staff, `/wp/v2/posts/${n.body.id}`, { title: t })).status, `직원 · 자기 공지 제목만 ${t}`).toBe(200);
    expect((await restPost(admin, '/kplant-fx/v1/sitemap', { action: 'clear' })).status, '공급 사이트맵 캐시 비움(바뀐 목록 공개 시점)').toBe(200);
  };
  try {
    const link = await publish(id);
    const before = await view(link, baseURL!);
    expect(before.html, '재현 조건 — 공급 사이트맵 목록·직원 공지 제목').toContain(`T12_SITEMAP_ORIGINAL_${RUN}`);
    expect(before.html).toContain('rank-math-html-sitemap');
    shown(before, '승인 직후 익명');
    shown(await view(link, baseURL!, staff), '승인 직후 로그인(직원)');
    const s0 = await stored(id);
    expect([s0.by > 0, s0.at], '원장 승인 — 저장 기록').toEqual([true, '2026-11-17']);

    await title(`T12_SITEMAP_CHANGED_${RUN}`);
    const after = await view(link, baseURL!);
    expect(after.html, '재현 조건 — 바뀐 공지 제목이 승인 페이지 본문에').toContain(`T12_SITEMAP_CHANGED_${RUN}`);
    hidden(after, '변경 뒤 바로 다음 익명 응답');
    hidden(await view(link, baseURL!, staff), '변경 뒤 로그인(직원)');
    const s1 = await stored(id);
    expect([s1.by, s1.at, s1.lapse], '수정 13 — 공개 응답은 저장 기록·해제 기록을 바꾸지 않는다').toEqual([s0.by, s0.at, null]);
    expect(notes(s1).map((x) => x.parts), '수정 13 — 공개 차이 알림 out:body').toEqual([['out:body']]);

    await title(`T12_SITEMAP_ORIGINAL_${RUN}`);
    shown(await view(link, baseURL!), '수정 13 — 직원이 되돌리면(기록이 아직 3) 공개 111');
    await title(`T12_SITEMAP_CHANGED_${RUN}`);
    hidden(await view(link, baseURL!), '다시 바꾼 뒤 공개');
    expect((await stored(id)).by, '편집 패널을 열기 전 — 기록 그대로').toBe(s0.by);
    expect(await rawReview(id), "Ruling 2 ② — 편집 패널 REST(승인 계산)가 기록 0·''").toEqual([0, '']);
    expect((await stored(id)).lapse?.parts, '해제 기록 out:body').toContain('out:body');
    expect(await auditRow(id), '점검 화면 — 해제됨·out:body').toMatch(/해제됨 .*out:body/);
  } finally {
    await restPost(admin, '/kplant-fx/v1/sitemap', { action: 'restore' });
  }
});

test('수정 13 C9-1 A — Codex 쪽 나눔: 원장 승인 페이지(<!--nextpage-->)의 /{slug}/2/ 를 익명 동시 10요청 → 모두 000(승인 계산은 1쪽만 — 닫힌 쪽) · 저장 기록 3·날짜 그대로·해제 기록 없음 · 공개 차이 알림 1행·쓰기 1회(n=1, 주소 /2/) → 깨끗한 1쪽 익명·로그인 111 → 점검 화면 "공개 응답이 승인과 다름(주소 …/2/)" · 점검 뒤도 기록 그대로', async ({ baseURL }) => {
  test.setTimeout(300_000);
  const id = await directorDraft('paged', `${paragraph(`T13 1쪽 ${RUN}`)}\n<!--nextpage-->\n${paragraph(`T13 2쪽 ${RUN}`)}`);
  const link = await publish(id);
  const one = await exact(link, baseURL!);
  expect([one.html.includes(`T13 1쪽 ${RUN}`), one.html.includes(`T13 2쪽 ${RUN}`)], '재현 조건 — 1쪽 본문').toEqual([true, false]);
  shown(one, '1쪽 익명');
  const s0 = await stored(id);
  expect([s0.by > 0, s0.at, notes(s0).length], '원장 승인 — 기록·알림 없음').toEqual([true, '2026-11-17', 0]);
  const two = new URL('2/', link.endsWith('/') ? link : `${link}/`).toString();
  const burst = await Promise.all(Array.from({ length: 10 }, () => exact(two, baseURL!)));
  burst.forEach((b, i) => {
    expect(b.html, `재현 조건 — 2쪽 본문 ${i}`).toContain(`T13 2쪽 ${RUN}`);
    hidden(b, `2쪽 익명 동시 ${i}`);
  });
  const s1 = await stored(id);
  expect([s1.by, s1.at, s1.lapse], '2쪽 응답 뒤 — 저장 기록 3·날짜 그대로·해제 기록 없음').toEqual([s0.by, '2026-11-17', null]);
  expect(s1.notes.length, '알림 행 하나').toBe(1);
  expect(notes(s1).map((x) => [x.n, x.parts, x.url]), '동시 10요청 — 알림 쓰기 1회(n=1·out:body·/2/)').toEqual([[1, ['out:body'], new URL(two).pathname]]);
  shown(await exact(link, baseURL!), '그 뒤 깨끗한 1쪽 익명');
  shown(await view(link, baseURL!, staff), '그 뒤 1쪽 로그인(직원)');
  expect(await auditRow(id), '점검 화면 — 공개 차이 알림').toContain(`공개 응답이 승인과 다름(주소 ${new URL(two).pathname})`);
  const s2 = await stored(id);
  expect([s2.by, s2.at, s2.lapse], '점검 뒤도 기록 그대로(승인 계산은 같다)').toEqual([s0.by, '2026-11-17', null]);
});

test('수정 12 Ruling 2 — 다른 문맥: 원장 승인 페이지의 REST content.rendered(익명·로그인)·미리보기·임베드에는 검토 표시가 없다 / 같은 때 공개 응답은 111(다른 문맥이 기록을 내리지 않는다)', async ({ baseURL }) => {
  const id = await directorDraft('contexts', paragraph(`T12 다른 문맥 ${RUN}`));
  const link = await publish(id);
  shown(await view(link, baseURL!), '공개 응답(대조)');
  const anonRest = await playwrightRequest.newContext({ baseURL, storageState: { cookies: [], origins: [] } });
  try {
    const r = await anonRest.get(`/wp-json/wp/v2/pages/${id}`);
    expect(r.status(), 'REST 익명').toBe(200);
    const rendered = (await r.json()).content.rendered as string;
    expect(rendered, 'REST 익명 content.rendered — 본문').toContain(`T12 다른 문맥 ${RUN}`);
    expect(/kplant-review-badge|의학적 검토/.test(rendered), 'REST 익명 content.rendered — 검토 배지 없음').toBe(false);
    const e = await anonRest.get(new URL('embed/', link.endsWith('/') ? link : `${link}/`).toString());
    expect(e.status(), '임베드').toBe(200);
    expect(/kplant-review-badge|의학적 검토/.test(await e.text()), '임베드 — 검토 배지 없음').toBe(false);
  } finally {
    await anonRest.dispose();
  }
  const logged = await restGet(director, `/wp/v2/pages/${id}`);
  expect(/kplant-review-badge|의학적 검토/.test(logged.body.content.rendered as string), 'REST 로그인(원장) content.rendered — 검토 배지 없음').toBe(false);
  const preview = await view(`${link}${link.includes('?') ? '&' : '?'}preview=true`, baseURL!, director);
  expect(preview.html, '미리보기 — 본문').toContain(`T12 다른 문맥 ${RUN}`);
  hidden(preview, '미리보기');
  shown(await view(link, baseURL!), '그 뒤 공개 응답 그대로');
  expect((await rawReview(id))[1], '기록 그대로').toBe('2026-11-17');
});

test('수정 12 과잉 차단 없음 — 로컬 시드 T2 시험 페이지 본문 + 출처를 원장이 성장 허브 아래 게시: 익명·로그인(직원·원장·관리자) 공개 응답 모두 배지·reviewedBy·lastReviewed, 기록 그대로', async ({ baseURL }) => {
  test.setTimeout(300_000);
  const r = await restGet(admin, '/wp/v2/pages?slug=wisdom-tooth&context=edit&status=publish');
  expect(r.body.length, 'T2 시험 페이지(dev 시드)').toBe(1);
  const created = await restPost(director, '/wp/v2/pages', {
    title: `T12 T2 ${RUN}`,
    status: 'draft',
    parent: r.body[0].parent,
    menu_order: 992,
    content: r.body[0].content.raw,
    meta: { kplant_data_asof: '2026-11-01', kplant_sources: [{ title: `질병관리청 '성조숙증' ${RUN}`, url: 'https://www.kdca.go.kr/', accessed: '2026-11-01' }] },
  });
  expect(created.status, '원장 · T2 초안').toBe(201);
  const link = await publish(created.body.id);
  const anon = await view(link, baseURL!);
  expect(anon.html, 'T2 · 출처(템플릿)').toContain(`질병관리청`);
  shown(anon, 'T2 익명');
  for (const a of [staff, director, admin]) shown(await view(link, baseURL!, a), `T2 로그인(${a.login})`);
  expect(await rawReview(created.body.id), 'T2 · 기록 그대로').toEqual([expect.any(Number), '2026-11-17']);
});

// ── 수정 14(Codex 재확인 10 C10-1~3 + 통합 1 허브 제목 — 코디네이터 Ruling) ─────────────────────────────────

/** 휴대폰 브라우저 요청 머리(Codex env10 — 모바일 UA·Sec-CH-UA-Mobile ?1). */
const MOBILE = {
  'User-Agent': 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1',
  'Sec-CH-UA-Mobile': '?1',
};

/** 쿠키 없는 익명 요청 묶음(같은 묶음 안에서는 쿠키 — KBoard 세션 — 를 이어 쓴다). */
async function anonymous(baseURL: string, headers: Record<string, string> = {}) {
  return playwrightRequest.newContext({ baseURL, storageState: { cookies: [], origins: [] }, extraHTTPHeaders: headers });
}

/** 경로로 고정 페이지 상태(편집 패널 REST 를 거치지 않는다 — 승인 계산 없음). */
async function statusOf(path: string): Promise<string> {
  const r = await restGet(admin, `/kplant/v1/pages/by-path?path=${encodeURIComponent(path)}`);
  expect(r.status, `상태 ${path}`).toBe(200);
  return r.body.status as string;
}

test('수정 14 C10-1 — Codex link-collision(HTTP): 승인 페이지 본문 링크(통제 확장 query-link — 직원 원천 흉내, 쓰기 훅 없이 바뀜)를 원장 승인(/choice?a=1&%61=2&b=1&c=2 — PHP 해석 a=2) 111 → b·c 순서만 바꿈(같은 뜻) 111 → /choice?%61=2&a=1&…(a=1 — 목적지가 다름) → 바로 다음 공개 000 · 저장 기록 그대로', async ({ baseURL }) => {
  test.setTimeout(240_000);
  const fx = await restPost(admin, '/kplant-fx/v1/page', { kind: 'query-link', href: '/choice?a=1&%61=2&b=1&c=2' });
  expect(fx.status, '통제 확장 페이지(원장 초안)').toBe(200);
  const id = fx.body.page as number;
  const link = await publish(id);
  const s0 = await stored(id);
  expect([s0.by > 0, s0.at], '원장 승인').toEqual([true, '2026-11-17']);
  const v0 = await view(link, baseURL!);
  expect(v0.html, '재현 조건 — 본문에 링크').toContain('FX 선택 링크');
  shown(v0, '승인 직후 익명');
  const relink = async (href: string) => expect((await restPost(admin, '/kplant-fx/v1/link', { page: id, href })).body.rows, `링크 ${href}`).toBe(1);
  await relink('/choice?a=1&%61=2&c=2&b=1');
  shown(await view(link, baseURL!), '같은 뜻(b·c 순서만) — 111');
  await relink('/choice?%61=2&a=1&c=2&b=1');
  const after = await view(link, baseURL!);
  expect(after.html, '재현 조건 — 바뀐 링크(a=1)').toMatch(/\/choice\?%61=2&(amp;|#038;)a=1/);
  hidden(after, '목적지가 다른 링크(a=2 → a=1) — 바로 다음 공개');
  const s1 = await stored(id);
  expect([s1.by, s1.at, s1.lapse], '공개 응답은 저장 기록을 바꾸지 않는다(수정 13)').toEqual([s0.by, s0.at, null]);
});

test('수정 14 C10-2 (b) — 고정 문맥 밖 상태(통제 확장 init-mobile — init 때 wp_is_mobile() 을 기억하는 플러그인 정적 상태)로 승인 계산이 다를 때(HTTP): 세대를 올린 뒤 익명 휴대폰 REST 단건 → 그 응답 검토 값 0·"" · 저장 기록 3·검토일 그대로·해제 기록 없음 · 공개 차이 알림 한 줄(주소 = 그 REST 요청) → 그 뒤(세대 그대로) 원장 데스크톱 편집 패널 → 검토 값 = 원장·기록 그대로(권한 없는 계산이 지문 캐시를 쓰지 않아 해제로 이어지지 않음 — 캐시 오염 없음) → 데스크톱 공개 111', async ({ baseURL }) => {
  test.setTimeout(240_000);
  const fx = await restPost(admin, '/kplant-fx/v1/page', { kind: 'init-mobile' });
  expect(fx.status, '통제 확장 페이지(원장 초안)').toBe(200);
  const id = fx.body.page as number;
  const link = await publish(id);
  const s0 = await stored(id);
  expect([s0.by > 0, s0.at, notes(s0).length], '원장 승인(데스크톱)').toEqual([true, '2026-11-17', 0]);
  shown(await exact(link, baseURL!), '데스크톱 공개 111');
  await bumpGeneration('init-mobile');
  const mobile = await anonymous(baseURL!, MOBILE);
  try {
    const r = await mobile.get(`/wp-json/wp/v2/pages/${id}`);
    expect(r.status(), '익명 휴대폰 REST 단건').toBe(200);
    const b = await r.json();
    expect(b.content?.rendered, '재현 조건 — 정적 상태가 바꾼 화면').toContain('FX 모바일 정적 상태가 바꾼 화면');
    expect([b.meta?.kplant_reviewed_by, b.meta?.kplant_reviewed_at], '익명 휴대폰 REST — 그 응답 검토 값 0·""(계산이 다르다)').toEqual([0, '']);
  } finally {
    await mobile.dispose();
  }
  const s1 = await stored(id);
  expect([s1.by, s1.at, s1.lapse], '익명 휴대폰 REST 뒤 — 저장 기록 3·검토일 그대로·해제 기록 없음').toEqual([s0.by, s0.at, null]);
  expect(notes(s1).map((n) => [n.parts, n.url]), '공개 차이 알림 한 줄 — out:body · 주소 = 그 REST 요청').toEqual([[['out:body'], `/wp-json/wp/v2/pages/${id}`]]);
  const e = await restGet(director, `/wp/v2/pages/${id}?context=edit`);
  expect(e.status, '원장 데스크톱 편집 패널').toBe(200);
  expect(e.body.kplant_review?.by, '원장 데스크톱 편집 패널 — 검토 값 = 원장(캐시 오염 없음)').toBe(s0.by);
  const s2 = await stored(id);
  expect([s2.by, s2.at, s2.lapse], '원장 편집 패널 뒤 — 기록 그대로').toEqual([s0.by, s0.at, null]);
  shown(await exact(link, baseURL!), '끝 — 데스크톱 공개 111');
});

test('수정 14 C10-2 shutdown 복구 — Codex fixed-exit·fixed-fatal(HTTP): 휴대폰 머리·쿠키·요청 인자가 있는 관리자 요청에서 승인 계산(고정 문맥) 렌더 중 exit · 치명 오류(E_USER_ERROR — finally 를 거치지 않는다) → shutdown 맨 앞(PHP_INT_MIN)에서 되돌려, 그 뒤 shutdown 상태 = 들어오기 전(요청 값·주소·UA·Sec-CH-UA*·세션·사용자 같은 객체·kses·비공개 제목 필터)', async () => {
  test.setTimeout(180_000);
  const id = await directorDraft('abort', paragraph(`T14 중단 ${RUN}`));
  await publish(id);
  for (const mode of ['exit', 'fatal']) {
    await admin.ctx.get(`/wp-json/kplant-fx/v1/fixed-abort?id=${id}&mode=${mode}&t14=${RUN}`, { headers: { ...admin.headers, ...MOBILE } });
    const r = await restGet(admin, `/kplant-fx/v1/fixed-abort-result?mode=${mode}`);
    expect(r.status, `${mode} · 결과`).toBe(200);
    const { before, after, error } = r.body ?? {};
    expect([before?.user > 0, String(before?.ua?.[1] ?? '').includes('iPhone'), before?.hints?.HTTP_SEC_CH_UA_MOBILE, before?.get?.t14], `${mode} · 재현 조건 — 관리자·휴대폰 머리·요청 인자`).toEqual([true, true, '?1', RUN]);
    if (mode === 'fatal') expect(error, 'fatal · 재현 조건 — 치명 오류로 끝남').toContain('kplant-fx 승인 계산 중 치명 오류');
    expect(after, `${mode} · shutdown 뒤 상태 = 들어오기 전`).toEqual(before);
  }
});

test('수정 14 C10-3 — Codex qa10-extra C(HTTP): 알림 빈 자리 행이 없는 옛 승인(수정 13 이전 — 통제 확장 /drop-note)의 /{slug}/2/ 를 익명 동시 6요청 → 모두 000 · 알림 행을 새로 만들지 않는다(0행 — 동시 INSERT 경쟁 없음) · 저장 기록 그대로 → 원장이 다시 승인하면 빈 자리 {t:0,n:0} → 그 뒤 첫 2쪽 응답이 알림 1행(n=1)', async ({ baseURL }) => {
  test.setTimeout(240_000);
  const id = await directorDraft('old-note', `${paragraph(`T14 1쪽 ${RUN}`)}\n<!--nextpage-->\n${paragraph(`T14 2쪽 ${RUN}`)}`);
  const link = await publish(id);
  const s0 = await stored(id);
  expect([s0.by > 0, s0.notes], '원장 승인 — 빈 자리 행').toEqual([true, [{ t: 0, n: 0 }]]);
  expect((await restPost(admin, '/kplant-fx/v1/drop-note', { id })).body.rows, '수정 13 이전 승인(빈 자리 없음)').toBe(1);
  const two = new URL('2/', link.endsWith('/') ? link : `${link}/`).toString();
  const burst = await Promise.all(Array.from({ length: 6 }, () => exact(two, baseURL!)));
  burst.forEach((b, i) => hidden(b, `옛 승인 2쪽 익명 동시 ${i}`));
  const s1 = await stored(id);
  expect([s1.by, s1.at, s1.lapse, s1.notes], '옛 승인 — 알림 행 0·저장 기록 그대로').toEqual([s0.by, s0.at, null, []]);
  await publish(id);
  expect((await stored(id)).notes, '다시 승인 — 빈 자리 행').toEqual([{ t: 0, n: 0 }]);
  hidden(await exact(two, baseURL!), '다시 승인 뒤 2쪽');
  const s2 = await stored(id);
  expect([s2.notes.length, notes(s2).map((n) => n.n)], '다시 승인 뒤 첫 2쪽 응답 — 알림 1행·n=1').toEqual([1, [1]]);
});

test('수정 14 Ruling 4 — 통합 1 알려진 한계 A(HTTP): 원장이 하위 없는 허브(page-hub)를 게시 → 자동 비공개 → 저장 기록 3 · 비공개 대기 중 원장 편집 패널(REST ?context=edit — 승인 계산)·점검 화면 → 검토 값 = 원장·기록 3·해제 기록 없음(고정 문맥 동안 private_title_format = %s) → 원장 하위 게시 → 허브 자동 게시 → 다시 저장하지 않고 익명 공개 111', async ({ baseURL }) => {
  test.setTimeout(240_000);
  const slug = `t14-hub-${RUN}`;
  const ids: number[] = [];
  try {
    const hub = await restPost(at(director, NOW), '/wp/v2/pages', { title: `T14 허브 ${RUN}`, slug, status: 'publish', template: 'page-hub', content: `<!-- wp:kplant/review-badge /-->\n\n${paragraph(`T14 허브 소개 ${RUN}`)}`, meta: { kplant_data_asof: '2026-11-01' } });
    expect(hub.status, `원장 · 허브 게시 ${JSON.stringify(hub.body?.message ?? '')}`).toBe(201);
    const hid = hub.body.id as number;
    ids.push(hid);
    expect(await statusOf(slug), '하위 없는 허브 → 자동 비공개').toBe('private');
    const s0 = await stored(hid);
    expect([s0.by > 0, s0.at, s0.lapse], '비공개 대기 — 원장 승인 기록 3').toEqual([true, '2026-11-17', null]);
    const e = await restGet(director, `/wp/v2/pages/${hid}?context=edit`);
    expect(e.status, '원장 편집 패널').toBe(200);
    expect([e.body.kplant_review?.by, e.body.kplant_review?.at], '비공개 대기 중 원장 편집 패널 — 검토 값 = 원장').toEqual([s0.by, '2026-11-17']);
    const s1 = await stored(hid);
    expect([s1.by, s1.at, s1.lapse], '편집 패널 뒤 — 기록 3·해제 기록 없음').toEqual([s0.by, s0.at, null]);
    expect(await auditRow(hid) ?? '', '비공개 대기 중 점검 화면 — 해제됨 없음').not.toContain('해제됨');
    const s2 = await stored(hid);
    expect([s2.by, s2.at, s2.lapse], '점검 뒤 — 기록 3·해제 기록 없음').toEqual([s0.by, s0.at, null]);
    const kid = await restPost(at(director, NOW), '/wp/v2/pages', { title: `T14 허브 하위 ${RUN}`, slug: 'k', parent: hid, status: 'publish', content: paragraph('T14 원장 하위') });
    expect(kid.status, '원장 · 하위 게시').toBe(201);
    ids.unshift(kid.body.id as number);
    expect(await statusOf(slug), '하위 게시 → 허브 자동 게시').toBe('publish');
    const v = await exact(`${baseURL}/${slug}/`, baseURL!);
    expect(v.html, '재현 조건 — 허브 소개').toContain(`T14 허브 소개 ${RUN}`);
    shown(v, '자동 게시된 허브 — 다시 저장하지 않고 익명 공개');
  } finally {
    for (const one of ids) await restDelete(admin, `/wp/v2/pages/${one}?force=true`);
  }
});

// ── 수정 15(Codex 재확인 11 C11-1·C11-2 — 코디네이터 Ruling 1·2) ─────────────────────────────────

/** 통제 확장 페이지(원장 초안) → 원장 게시 → 저장 기록 확인. @returns [id, 공개 주소, 게시 직후 저장값] */
async function fxPublished(kind: string, href: string): Promise<[number, string, Stored]> {
  const fx = await restPost(admin, '/kplant-fx/v1/page', { kind, href });
  expect(fx.status, `통제 확장 페이지(${kind} — 원장 초안)`).toBe(200);
  const id = fx.body.page as number;
  const link = await publish(id);
  const s0 = await stored(id);
  expect([s0.by > 0, s0.at], `원장 승인(${kind} ${href})`).toEqual([true, '2026-11-17']);
  return [id, link, s0];
}

/** 통제 확장 원천 값(_kplant_fx_link — 링크·srcset)을 쓰기 훅 없이 바꾼다. */
async function relinkFx(id: number, href: string) {
  expect((await restPost(admin, '/kplant-fx/v1/link', { page: id, href })).body.rows, `원천 ${href}`).toBe(1);
}

test('수정 15 C11-1 — Codex collision11-public(HTTP): 승인 페이지 본문 링크(통제 확장 query-link — 직원 원천 흉내)를 Codex 4쌍(a[↔a_ · a[b↔a_b · a[ b↔a__b · a [↔a__)마다 원장 승인 111 → 짝 없는 [ 별칭의 순서만 바꿈(PHP 값 2↔1 — 목적지가 다름) → 바로 다음 공개 000 · 저장 기록 그대로', async ({ baseURL }) => {
  test.setTimeout(420_000);
  const four: [string, string, string][] = [
    ['a[ ↔ a_', '/x?a[=1&a_=2', '/x?a_=2&a[=1'],
    ['a[b ↔ a_b', '/x?a[b=1&a_b=2', '/x?a_b=2&a[b=1'],
    ['a[ b ↔ a__b', '/x?a[ b=1&a__b=2', '/x?a__b=2&a[ b=1'],
    ['a [ ↔ a__', '/x?a [=1&a__=2', '/x?a__=2&a [=1'],
  ];
  const ids: number[] = [];
  try {
    for (const [label, x, y] of four) {
      const [id, link, s0] = await fxPublished('query-link', x);
      ids.push(id);
      const v0 = await view(link, baseURL!);
      expect(v0.html, `재현 조건(${label}) — 본문에 링크`).toContain('FX 선택 링크');
      shown(v0, `승인 직후 익명(${label})`);
      await relinkFx(id, y);
      const after = await view(link, baseURL!);
      expect(after.html.includes(y.replace(/&/g, '&amp;')) || after.html.includes(y.replace(/&/g, '&#038;')), `재현 조건(${label}) — 바뀐 링크`).toBe(true);
      hidden(after, `순서만 바꾼 별칭(${label} — PHP 값 2↔1) — 바로 다음 공개`);
      const s1 = await stored(id);
      expect([s1.by, s1.at, s1.lapse], `공개 응답은 저장 기록을 바꾸지 않는다(${label} — 수정 13)`).toEqual([s0.by, s0.at, null]);
    }
  } finally {
    for (const one of ids) await restDelete(admin, `/wp/v2/pages/${one}?force=true`);
  }
});

test('수정 15 C11-2 — Codex srcset-render11(HTTP): 승인 페이지 본문 img srcset(통제 확장 srcset-img — 직원 원천 흉내)을 원장 승인(A 1x, B 1x) 111 → 공백만 다름 111 → http↔https 111 → B 1x, A 1x(브라우저가 고르는 그림이 다름) → 바로 다음 공개 000 · 저장 기록 그대로 → 되돌리면 111 / 두 번째 페이지: 원장 승인(A, B 1x — 후보 2개) → A,B 1x(주소 1개) 로 바뀜 → 000', async ({ baseURL }) => {
  test.setTimeout(420_000);
  const home = new URL(baseURL!).origin;
  const a = `${home}/qa15/srcset-a.svg`;
  const b = `${home}/qa15/srcset-b.svg`;
  const ids: number[] = [];
  try {
    const [id, link, s0] = await fxPublished('srcset-img', `${a} 1x, ${b} 1x`);
    ids.push(id);
    const v0 = await view(link, baseURL!);
    expect(v0.html, '재현 조건 — 본문 img srcset 에 원천').toContain(`srcset="${a} 1x, ${b} 1x"`);
    shown(v0, '승인 직후 익명');
    await relinkFx(id, `  ${a}\t 1x ,\n${b}   1x `);
    shown(await view(link, baseURL!), '공백만 다름 — 111');
    await relinkFx(id, `${a.replace(/^http:/, 'https:')} 1x, ${b.replace(/^http:/, 'https:')} 1x`);
    shown(await view(link, baseURL!), 'http ↔ https — 111');
    await relinkFx(id, `${b} 1x, ${a} 1x`);
    const after = await view(link, baseURL!);
    expect(after.html, '재현 조건 — 바뀐 후보 순서(B 먼저)').toContain(`srcset="${b} 1x, ${a} 1x"`);
    hidden(after, '같은 1x 후보 순서 바뀜(브라우저가 B 를 고름) — 바로 다음 공개');
    const s1 = await stored(id);
    expect([s1.by, s1.at, s1.lapse], '공개 응답은 저장 기록을 바꾸지 않는다(수정 13)').toEqual([s0.by, s0.at, null]);
    await relinkFx(id, `${a} 1x, ${b} 1x`);
    shown(await view(link, baseURL!), '되돌림 — 111');

    const [id2, link2, s2] = await fxPublished('srcset-img', `${a}, ${b} 1x`);
    ids.push(id2);
    shown(await view(link2, baseURL!), '두 번째 승인 직후(A, B 1x — 후보 2개)');
    await relinkFx(id2, `${a},${b} 1x`);
    const one = await view(link2, baseURL!);
    expect(one.html, '재현 조건 — 쉼표 뒤 공백 없음(주소 1개)').toContain(`srcset="${a},${b} 1x"`);
    hidden(one, 'A,B 1x(주소 1개) — 바로 다음 공개');
    const s3 = await stored(id2);
    expect([s3.by, s3.at, s3.lapse], '공개 응답은 저장 기록을 바꾸지 않는다(두 번째)').toEqual([s2.by, s2.at, null]);
  } finally {
    for (const one of ids) await restDelete(admin, `/wp/v2/pages/${one}?force=true`);
  }
});

// ── 수정 16(수정 15 관찰 O-1~O-5 — 코디네이터 Ruling 1~7) ─────────────────────────────────────────────
// 원칙: 태그·속성을 추출물에서 빼는 것도 그 값들을 모두 하나로 합치는 정규화다 → 링크·그림·불러오기 목적지와 글의 뜻을 바꾸는 표시는 넣는다.
// HTTP 대표 쌍 3개: area href(통제 확장 area-href) · <del>(kses-html — 직원 KSES 본문 흉내) · style url()(kses-html).

test('수정 16 Ruling 1 — area href(HTTP): 승인 페이지 본문 이미지 지도(통제 확장 area-href — 직원 원천 흉내) 원장 승인 111 → 공백만 111 → http↔https 111 → 다른 지도 링크 → 바로 다음 공개 000 · 저장 기록 그대로 → 되돌리면 111', async ({ baseURL }) => {
  test.setTimeout(300_000);
  const home = new URL(baseURL!).origin;
  const a = `${home}/qa16/area-a/`;
  const ids: number[] = [];
  try {
    const [id, link, s0] = await fxPublished('area-href', a);
    ids.push(id);
    const v0 = await view(link, baseURL!);
    expect(v0.html, '재현 조건 — 본문 이미지 지도 area href 에 원천').toContain(`href="${a}"`);
    expect(v0.html, '재현 조건 — 그림이 그 지도를 씀').toContain('usemap="#fx16"');
    shown(v0, '승인 직후 익명');
    await relinkFx(id, `  ${a} `);
    shown(await view(link, baseURL!), '공백만 다름 — 111');
    await relinkFx(id, a.replace(/^http:/, 'https:'));
    shown(await view(link, baseURL!), 'http ↔ https — 111');
    await relinkFx(id, `${home}/qa16/area-b/`);
    const after = await view(link, baseURL!);
    expect(after.html, '재현 조건 — 바뀐 지도 링크').toContain(`href="${home}/qa16/area-b/"`);
    hidden(after, '지도 링크 목적지가 바뀜 — 바로 다음 공개');
    const s1 = await stored(id);
    expect([s1.by, s1.at, s1.lapse], '공개 응답은 저장 기록을 바꾸지 않는다(수정 13)').toEqual([s0.by, s0.at, null]);
    await relinkFx(id, a);
    shown(await view(link, baseURL!), '되돌림 — 111');
  } finally {
    for (const one of ids) await restDelete(admin, `/wp/v2/pages/${one}?force=true`);
  }
});

test('수정 16 Ruling 4 — <del>(HTTP): 승인 페이지 본문(통제 확장 kses-html — 직원 KSES 본문 흉내) "하루 10mg 20mg" 원장 승인 111 → "하루 <del>10mg</del> 20mg"(지워진 값 — 뜻이 바뀜) → 바로 다음 공개 000 · 저장 기록 그대로 → 되돌리면 111', async ({ baseURL }) => {
  test.setTimeout(300_000);
  const ids: number[] = [];
  try {
    const [id, link, s0] = await fxPublished('kses-html', '<p>FX16 하루 10mg 20mg</p>');
    ids.push(id);
    const v0 = await view(link, baseURL!);
    expect(v0.html, '재현 조건 — 본문에 원천 글자').toContain('<p>FX16 하루 10mg 20mg</p>');
    shown(v0, '승인 직후 익명');
    await relinkFx(id, '<p>FX16 하루 <del>10mg</del> 20mg</p>');
    const after = await view(link, baseURL!);
    expect(after.html, '재현 조건 — 직원 KSES 를 거친 <del>').toContain('<del>10mg</del>');
    hidden(after, '<del>10mg</del> 20mg — 바로 다음 공개');
    const s1 = await stored(id);
    expect([s1.by, s1.at, s1.lapse], '공개 응답은 저장 기록을 바꾸지 않는다(수정 13)').toEqual([s0.by, s0.at, null]);
    await relinkFx(id, '<p>FX16 하루 10mg 20mg</p>');
    shown(await view(link, baseURL!), '되돌림 — 111');
  } finally {
    for (const one of ids) await restDelete(admin, `/wp/v2/pages/${one}?force=true`);
  }
});

test('수정 16 Ruling 1 — style url()(HTTP): 승인 페이지 본문(통제 확장 kses-html — 직원 KSES 본문 흉내) 배경 그림 background-image:url(A) 원장 승인 111 → 따옴표·공백만 다름 111 → http↔https 111 → url(B) → 바로 다음 공개 000 · 저장 기록 그대로', async ({ baseURL }) => {
  test.setTimeout(300_000);
  const home = new URL(baseURL!).origin;
  const a = `${home}/qa16/bg-a.png`;
  const ids: number[] = [];
  try {
    const [id, link, s0] = await fxPublished('kses-html', `<p style="background-image:url(${a})">FX16 배경 그림</p>`);
    ids.push(id);
    const v0 = await view(link, baseURL!);
    expect(v0.html, '재현 조건 — 본문 style 에 원천 주소').toContain(`url(${a})`);
    shown(v0, '승인 직후 익명');
    await relinkFx(id, `<p style="background-image: url( '${a}' )">FX16 배경 그림</p>`);
    const quoted = await view(link, baseURL!);
    expect(quoted.html, '재현 조건 — 따옴표·공백만 다른 style(KSES 는 작은따옴표를 &apos; 로 쓴다)').toContain(`url( &apos;${a}&apos; )`);
    shown(quoted, '따옴표·공백만 다름 — 111');
    await relinkFx(id, `<p style="background-image:url(${a.replace(/^http:/, 'https:')})">FX16 배경 그림</p>`);
    shown(await view(link, baseURL!), 'http ↔ https — 111');
    await relinkFx(id, `<p style="background-image:url(${home}/qa16/bg-b.png)">FX16 배경 그림</p>`);
    const after = await view(link, baseURL!);
    expect(after.html, '재현 조건 — 바뀐 배경 그림').toContain('/qa16/bg-b.png');
    hidden(after, '배경 그림 주소가 바뀜 — 바로 다음 공개');
    const s1 = await stored(id);
    expect([s1.by, s1.at, s1.lapse], '공개 응답은 저장 기록을 바꾸지 않는다(수정 13)').toEqual([s0.by, s0.at, null]);
  } finally {
    for (const one of ids) await restDelete(admin, `/wp/v2/pages/${one}?force=true`);
  }
});

// ── 수정 17(Codex 재확인 12 C12-1~6 + O-6·O-7·NBSP — 코디네이터 Ruling 1~10) ─────────────────────────────────────────────
// HTTP 대표 쌍 4개: C12-1 쿼리 1001개(통제 확장 query-link) · C12-2 WP lazy → eager(kses-html + 첨부 그림 — WP 가 srcset·sizes·auto) · C12-5 ol → ul(kses-html) · O-7 링크 끝(kses-html).

/** 우리 사이트 링크 — 쿼리 인자 n 개(dose=10mg + z0..), dose 맨 앞 또는 맨 뒤. */
function doseLink(home: string, n: number, doseLast: boolean): string {
  const z = Array.from({ length: n - 1 }, (_, i) => `z${i}=x`);
  return `${home}/qa17/dose/?${(doseLast ? [...z, 'dose=10mg'] : ['dose=10mg', ...z]).join('&')}`;
}

test('수정 17 Ruling 1 — C12-1 쿼리 1001개(HTTP): 승인 페이지 본문 링크(통제 확장 query-link — 직원 원천 흉내)의 우리 사이트 쿼리 1001개(max_input_vars 1000 넘음) 원장 승인 111 → dose 를 맨 앞에서 맨 뒤로(PHP 가 받는 dose 10mg → 잘려서 기본값) → 바로 다음 공개 000 · 저장 기록 그대로 → 되돌리면 111', async ({ baseURL }) => {
  test.setTimeout(300_000);
  const home = new URL(baseURL!).origin;
  const ids: number[] = [];
  try {
    const [id, link, s0] = await fxPublished('query-link', doseLink(home, 1001, false));
    ids.push(id);
    const v0 = await view(link, baseURL!);
    expect(v0.html, '재현 조건 — 본문 링크에 쿼리 1001개(dose 맨 앞)').toContain('/qa17/dose/?dose=10mg&amp;z0=x');
    shown(v0, '승인 직후 익명');
    await relinkFx(id, doseLink(home, 1001, true));
    const after = await view(link, baseURL!);
    expect(after.html, '재현 조건 — dose 가 맨 뒤').toContain('z999=x&amp;dose=10mg');
    hidden(after, '쿼리 1001개 dose 순서 — 바로 다음 공개');
    const s1 = await stored(id);
    expect([s1.by, s1.at, s1.lapse], '공개 응답은 저장 기록을 바꾸지 않는다(수정 13)').toEqual([s0.by, s0.at, null]);
    await relinkFx(id, doseLink(home, 1001, false));
    shown(await view(link, baseURL!), '되돌림 — 111');
  } finally {
    for (const one of ids) await restDelete(admin, `/wp/v2/pages/${one}?force=true`);
  }
});

test('수정 17 Ruling 2 — C12-2 WP lazy → eager(HTTP): 승인 페이지 본문(통제 확장 kses-html — 직원 KSES 본문 흉내)의 첨부 그림(원본 1000×500 + 파생, 원문에는 srcset·sizes 없음 — WP 가 붙인다) loading=lazy(sizes "auto, …") 원장 승인 111 → loading=eager 만 바꿈(sizes 에서 auto 가 빠져 고르는 그림이 달라진다) → 바로 다음 공개 000 · 저장 기록 그대로 → 되돌리면 111', async ({ baseURL }) => {
  test.setTimeout(300_000);
  const ids: number[] = [];
  let att = 0;
  try {
    const im = await restPost(admin, '/kplant-fx/v1/image', {});
    expect(im.status, `첨부 그림 ${JSON.stringify(im.body)}`).toBe(200);
    att = im.body.id as number;
    expect((im.body.sizes as string[]).length, '재현 조건 — 파생 크기(srcset 후보)').toBeGreaterThan(0);
    const img = (loading: string) => `<p><img class="wp-image-${att}" src="${im.body.url}" width="1000" height="500" style="width:240px;height:120px" loading="${loading}" alt="FX17 auto"></p>`;
    const [id, link, s0] = await fxPublished('kses-html', img('lazy'));
    ids.push(id);
    const v0 = await view(link, baseURL!);
    expect(v0.html, '재현 조건 — WP 가 lazy 그림에 sizes "auto, …" 를 붙였다').toMatch(new RegExp(`class="wp-image-${att}"[^>]*sizes="auto, `));
    shown(v0, '승인 직후 익명');
    await relinkFx(id, img('eager'));
    const after = await view(link, baseURL!);
    expect(after.html, '재현 조건 — eager 그림(sizes 에 auto 없음)').toMatch(/loading="eager"[^>]*sizes="\(max-width/);
    hidden(after, 'lazy → eager(그림 선택이 바뀜) — 바로 다음 공개');
    const s1 = await stored(id);
    expect([s1.by, s1.at, s1.lapse], '공개 응답은 저장 기록을 바꾸지 않는다(수정 13)').toEqual([s0.by, s0.at, null]);
    await relinkFx(id, img('lazy'));
    shown(await view(link, baseURL!), '되돌림 — 111');
  } finally {
    for (const one of ids) await restDelete(admin, `/wp/v2/pages/${one}?force=true`);
    if (att) await restDelete(admin, `/wp/v2/media/${att}?force=true`);
  }
});

test('수정 17 Ruling 5 — C12-5 ol → ul(HTTP): 승인 페이지 본문(통제 확장 kses-html)의 순서 목록 원장 승인 111 → 같은 두 항목을 비순서 목록으로(번호 → 글머리) → 바로 다음 공개 000 · 저장 기록 그대로 → 되돌리면 111', async ({ baseURL }) => {
  test.setTimeout(300_000);
  const ids: number[] = [];
  const ol = '<ol><li>FX17 첫째 단계</li><li>FX17 둘째 단계</li></ol>';
  try {
    const [id, link, s0] = await fxPublished('kses-html', ol);
    ids.push(id);
    const v0 = await view(link, baseURL!);
    expect(v0.html, '재현 조건 — 본문 순서 목록').toContain(ol);
    shown(v0, '승인 직후 익명');
    await relinkFx(id, ol.replace(/<(\/?)ol>/g, '<$1ul>'));
    const after = await view(link, baseURL!);
    expect(after.html, '재현 조건 — 비순서 목록').toContain('<ul><li>FX17 첫째 단계</li>');
    hidden(after, 'ol → ul — 바로 다음 공개');
    const s1 = await stored(id);
    expect([s1.by, s1.at, s1.lapse], '공개 응답은 저장 기록을 바꾸지 않는다(수정 13)').toEqual([s0.by, s0.at, null]);
    await relinkFx(id, ol);
    shown(await view(link, baseURL!), '되돌림 — 111');
  } finally {
    for (const one of ids) await restDelete(admin, `/wp/v2/pages/${one}?force=true`);
  }
});

test('수정 17 Ruling 8 — O-7 링크 끝(HTTP): 승인 페이지 본문(통제 확장 kses-html)의 "<a>FX17 one</a>two" 원장 승인 111 → 같은 글자인데 링크가 "two" 까지(누르는 글자 범위) → 바로 다음 공개 000 · 저장 기록 그대로 → 되돌리면 111', async ({ baseURL }) => {
  test.setTimeout(300_000);
  const home = new URL(baseURL!).origin;
  const ids: number[] = [];
  const a = `<p><a href="${home}/qa17/a/">FX17 one</a>two</p>`;
  try {
    const [id, link, s0] = await fxPublished('kses-html', a);
    ids.push(id);
    const v0 = await view(link, baseURL!);
    expect(v0.html, '재현 조건 — 링크 끝 뒤 글자').toContain('FX17 one</a>two');
    shown(v0, '승인 직후 익명');
    await relinkFx(id, `<p><a href="${home}/qa17/a/">FX17 onetwo</a></p>`);
    const after = await view(link, baseURL!);
    expect(after.html, '재현 조건 — 링크가 two 까지').toContain('FX17 onetwo</a>');
    hidden(after, '링크 끝이 옮겨감 — 바로 다음 공개');
    const s1 = await stored(id);
    expect([s1.by, s1.at, s1.lapse], '공개 응답은 저장 기록을 바꾸지 않는다(수정 13)').toEqual([s0.by, s0.at, null]);
    await relinkFx(id, a);
    shown(await view(link, baseURL!), '되돌림 — 111');
  } finally {
    for (const one of ids) await restDelete(admin, `/wp/v2/pages/${one}?force=true`);
  }
});

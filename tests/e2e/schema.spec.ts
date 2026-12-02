/**
 * Task 6 — 페이지 메타·편집 패널 "의학 정보"·검토 자동 기록·구조화 데이터(한 @graph)·검토 배지·경로 조회.
 * 계획 Task 6 Step 1 + 코디네이터 브리프(Rank Math 패널 수정안·임시 휴진 반영·by-path).
 *
 * 공개 화면은 비로그인·쿠키 없음·캐시 금지 요청. "지금"은 요청 헤더 X-Kplant-Now — 필터 kplant_now 에 잇는 것은 로컬 전용 시험 도우미
 * (dev/mu-plugins/kplant-hours-test.php)뿐이다. 검토일 자동 기록도 같은 Rules::today()(kplant_now)를 쓰므로 게시·승인 요청에 이 헤더를 주면 날짜가 고정된다.
 * 수정안 만들기·제출·승인은 PublishPress Revisions 4.3.2 실제 처리기 주소(approval.spec.ts 와 같은 방식).
 * 편집기 시험은 헤드리스 브라우저로 실제 블록 편집기(수정안 편집 화면)를 연다.
 */
import { expect, request as playwrightRequest, test, type Browser, type Page } from '@playwright/test';
import { adminNonce, categoryId, closeWelcomeGuide, login, paragraph, restDelete, restGet, restPost, type Actor } from './wp';

// 시험끼리 서로의 결과에 기대지 않는다(각자 페이지를 만든다) — 하나가 실패해도 나머지를 돌린다. workers 1 이라 순서대로.
const RUN = Date.now().toString(36);
const kst = (ymd: string, hm = '10:00') => `${ymd}T${hm}:00+09:00`;
const NOW = kst('2026-11-17');

type Node = Record<string, any>;

interface LdView {
  status: number;
  html: string;
  scripts: number;
  graph: Node[];
  title: string | null;
  description: string | null;
  bar: string | null;
  badge: string | null;
}

function decodeEntities(s: string): string {
  return s
    .replace(/&quot;/g, '"')
    .replace(/&#0?39;/g, "'")
    .replace(/&#8217;/g, '’')
    .replace(/&lt;/g, '<')
    .replace(/&gt;/g, '>')
    .replace(/&amp;/g, '&');
}

function textOf(html: string): string {
  return decodeEntities(html.replace(/<[^>]+>/g, ' ')).replace(/\s+/g, ' ').trim();
}

function blockText(html: string, cls: string): string | null {
  const m = html.match(new RegExp(`<(div|p)\\b[^>]*class="[^"]*\\b${cls}\\b[^"]*"[^>]*>[\\s\\S]*?</\\1>`));
  return m ? textOf(m[0]) : null;
}

/** 비로그인 공개 화면 + JSON-LD(@graph 펼침). `now` = X-Kplant-Now. */
async function ldView(baseURL: string, link: string, now = NOW): Promise<LdView> {
  const ctx = await playwrightRequest.newContext({
    baseURL,
    storageState: { cookies: [], origins: [] },
    extraHTTPHeaders: { 'X-Kplant-Now': now, 'Cache-Control': 'no-cache, no-store', Pragma: 'no-cache' },
  });
  try {
    const url = new URL(link);
    url.searchParams.set('kplant_nc', `${Date.now()}${Math.random().toString(36).slice(2)}`);
    const res = await ctx.get(url.toString(), { maxRedirects: 0 });
    const html = await res.text();
    const blocks = [...html.matchAll(/<script\b[^>]*type=["']application\/ld\+json["'][^>]*>([\s\S]*?)<\/script>/gi)].map((m) => JSON.parse(m[1]));
    const graph = blocks.flatMap((b) => (Array.isArray(b['@graph']) ? b['@graph'] : [b])) as Node[];
    const title = html.match(/<title[^>]*>([\s\S]*?)<\/title>/i);
    const desc = html.match(/<meta\s+name="description"\s+content="([^"]*)"/i);
    return {
      status: res.status(),
      html,
      scripts: blocks.length,
      graph,
      title: title ? decodeEntities(title[1].trim()) : null,
      description: desc ? decodeEntities(desc[1]) : null,
      bar: blockText(html, 'wp-block-kplant-today-bar'),
      badge: blockText(html, 'wp-block-kplant-review-badge'),
    };
  } finally {
    await ctx.dispose();
  }
}

const types = (n: Node): string[] => [].concat(n['@type'] ?? []);
const byType = (graph: Node[], type: string) => graph.filter((n) => types(n).includes(type));
const one = (graph: Node[], type: string): Node => {
  const found = byType(graph, type);
  expect(found.length, `@graph 의 ${type} 개수(${JSON.stringify(graph.map(types))})`).toBe(1);
  return found[0];
};
const ORG_TYPES = ['Organization', 'LocalBusiness', 'MedicalBusiness', 'Dentist', 'MedicalOrganization', 'Dentist'];

/** 같은 계정의 요청에 X-Kplant-Now 를 붙인다(검토일 고정). */
const at = (a: Actor, now: string): Actor => ({ ...a, headers: { ...a.headers, 'X-Kplant-Now': now } });

async function me(a: Actor): Promise<{ id: number; name: string }> {
  const r = await restGet(a, '/wp/v2/users/me?context=edit');
  expect(r.status).toBe(200);
  return { id: r.body.id as number, name: r.body.name as string };
}

async function browserLogin(browser: Browser, baseURL: string, user: string): Promise<Page> {
  const ctx = await browser.newContext({ baseURL });
  const page = await ctx.newPage();
  await page.goto('/wp-login.php');
  await page.fill('#user_login', user);
  await page.fill('#user_pass', 'password');
  await page.click('#wp-submit');
  await page.waitForURL(/\/wp-admin\//);
  return page;
}

/** 블록 편집기를 열고(환영 안내 끔) 문서 사이드바의 "의학 정보" 패널을 펼친다. */
async function openEditor(page: Page, postId: number) {
  await page.goto(`/wp-admin/post.php?post=${postId}&action=edit`);
  await page.waitForFunction((id) => (window as any).wp?.data?.select('core/editor')?.getCurrentPostId?.() === id, postId, { timeout: 120_000 });
  await closeWelcomeGuide(page); // 늦게 뜬 안내 창이 패널을 가림 — 2026-11-26 CI 45732383333
  await page.evaluate(() => (window as any).wp.data.dispatch('core/edit-post').openGeneralSidebar('edit-post/document'));
}

async function openPanel(page: Page) {
  await page.waitForFunction(() => (window as any).wp?.plugins?.getPlugin('kplant-medical-info'), undefined, { timeout: 60_000 });
  await page.evaluate(() => {
    const wp = (window as any).wp;
    const name = 'kplant-medical-info/kplant-medical-info';
    if (!wp.data.select('core/editor').isEditorPanelOpened(name)) wp.data.dispatch('core/editor').toggleEditorPanelOpened(name);
  });
  await expect(page.locator('.kplant-medical-info')).toBeVisible();
}

async function savePost(page: Page) {
  await page.evaluate(async () => {
    const wp = (window as any).wp;
    await wp.data.dispatch('core/editor').savePost();
  });
  await page.waitForFunction(() => {
    const ed = (window as any).wp.data.select('core/editor');
    return !ed.isSavingPost() && !ed.isAutosavingPost();
  });
}

async function revise(staff: Actor, id: number): Promise<number> {
  const res = await staff.ctx.get(`/wp-admin/admin.php?page=rvy-revisions&post=${id}&action=revise&_wpnonce=${await adminNonce(staff, `rvy-revise-${id}`)}`, { maxRedirects: 0 });
  const location = res.headers()['location'] ?? '';
  const rev = Number(location.match(/[?&]post=(\d+)/)?.[1] ?? 0);
  expect(rev, `수정안 생성(응답 ${res.status()} ${location})`).toBeGreaterThan(0);
  return rev;
}

async function submitAndApprove(staff: Actor, director: Actor, id: number, rev: number, approveNow: string) {
  const submitNonce = await adminNonce(staff, `submit-post_${id}|${rev}`);
  const submit = await staff.ctx.get(`/wp-admin/admin.php?page=rvy-revisions&revision=${rev}&action=submit&_wpnonce=${submitNonce}`, { maxRedirects: 0 });
  expect(submit.status(), '직원 · 승인 요청').toBe(302);
  const approveNonce = await adminNonce(director, `approve-post_${id}|${rev}`);
  const approve = await director.ctx.get(`/wp-admin/admin.php?page=rvy-revisions&revision=${rev}&action=approve&_wpnonce=${approveNonce}`, {
    maxRedirects: 0,
    headers: { 'X-Kplant-Now': approveNow },
  });
  expect(approve.status(), '원장 · 승인').toBe(302);
}

/** 실제 시각 + sec 초(REST date_gmt 형식). 워드프레스 예약 시각은 실제 시계를 따른다(X-Kplant-Now 와 무관). */
const gmtIn = (sec: number) => new Date(Date.now() + sec * 1000).toISOString().slice(0, 19);

/**
 * 로그인 없는(쿠키 없는) GET /wp-cron.php 를 done() 이 참이 될 때까지 되풀이한다 — 서버 cron·spawn_cron 과 같은 조건(사용자 0).
 * `now` = X-Kplant-Now(공개하는 날 — 검토일이 이 날로 찍히면 안 된다). 예약 시각 전 요청은 아무것도 하지 않는다.
 * cron 잠금(doing_cron, 60초)이 걸려 있으면 풀릴 때까지 기다리게 되므로 넉넉히 기다린다.
 */
async function cronUntil(baseURL: string, now: string, done: () => Promise<boolean>, timeoutMs = 240_000) {
  const ctx = await playwrightRequest.newContext({
    baseURL,
    storageState: { cookies: [], origins: [] },
    extraHTTPHeaders: { 'X-Kplant-Now': now, 'Cache-Control': 'no-cache, no-store' },
  });
  try {
    const deadline = Date.now() + timeoutMs;
    let runs = 0;
    while (Date.now() < deadline) {
      const r = await ctx.get(`/wp-cron.php?kplant_nc=${Date.now()}`, { maxRedirects: 0 });
      expect(r.status(), 'wp-cron.php').toBe(200);
      runs++;
      if (await done()) return;
      await new Promise((resolve) => setTimeout(resolve, 3000));
    }
    throw new Error(`${timeoutMs / 1000}초 안에 cron 으로 반영되지 않음(wp-cron.php ${runs}회)`);
  } finally {
    await ctx.dispose();
  }
}

async function pageMeta(a: Actor, id: number): Promise<Record<string, any>> {
  const r = await restGet(a, `/wp/v2/pages/${id}?context=edit`);
  expect(r.status, `페이지 ${id} 조회`).toBe(200);
  return r.body.meta;
}

const sources = (tag: string) => [
  { title: `질병관리청 ${tag} ${RUN}`, url: `https://www.kdca.go.kr/${tag}-${RUN}`, accessed: '2026-11-01' },
];

let admin: Actor;
let director: Actor;
let staff: Actor;
let directorUser: { id: number; name: string };
let staffUser: { id: number; name: string };

/** 원장이 의학 정보가 든 페이지를 만들어 게시(now 고정). `extra` = 본문 끝에 덧붙일 블록. `author` = 작성자(직원·seedbot 이 쓴 초안을 원장이 게시한 경우). */
async function medicalPage(label: string, meta: Record<string, unknown>, now = NOW, extra = '', author?: number) {
  const created = await restPost(director, '/wp/v2/pages', {
    title: `T6 ${label} ${RUN}`,
    slug: `t6-${label}-${RUN}`.toLowerCase(),
    status: 'draft',
    content: `<!-- wp:kplant/review-badge /-->\n\n<!-- wp:kplant/today-bar /-->\n\n${paragraph(`T6 본문 ${label} ${RUN}`)}${extra}`,
    meta,
    ...(author ? { author } : {}),
  });
  expect(created.status, `원장 · 초안 ${JSON.stringify(created.body?.message ?? '')}`).toBe(201);
  const id = created.body.id as number;
  const published = await restPost(at(director, now), `/wp/v2/pages/${id}`, { status: 'publish' });
  expect(published.status, '원장 · 게시').toBe(200);
  return { id, link: published.body.link as string };
}

test.beforeAll(async ({ baseURL }) => {
  admin = await login(baseURL!, 'admin');
  director = await login(baseURL!, 'director1');
  staff = await login(baseURL!, 'staff1');
  directorUser = await me(director);
  staffUser = await me(staff);
  expect((await restDelete(admin, '/kplant-hours-test/v1/option')).status, '진료시간 옵션 초기화').toBe(200);
});

test.afterAll(async () => {
  await restDelete(admin, '/kplant-hours-test/v1/option');
});

// ─────────────────────────────────────────────────────────────────────────────
// 한 @graph
// ─────────────────────────────────────────────────────────────────────────────

test('메타 있는 페이지 — application/ld+json 1개, @graph 에 Dentist·MedicalWebPage·BreadcrumbList, 병원 노드 1개, 배지 = 스키마 값', async ({ baseURL }) => {
  const { link } = await medicalPage('graph', { kplant_data_asof: '2026-11-01', kplant_sources: sources('그래프') });
  const v = await ldView(baseURL!, link);
  expect(v.status).toBe(200);
  expect(v.scripts, 'application/ld+json 개수').toBe(1);

  const clinic = one(v.graph, 'Dentist');
  const page = one(v.graph, 'MedicalWebPage');
  const crumbs = one(v.graph, 'BreadcrumbList');
  expect(crumbs.itemListElement.length, '브레드크럼 항목').toBeGreaterThan(0);

  // 병원(조직) 노드는 우리 Dentist 하나 — Rank Math 의 publisher(Person/Organization)를 대신한다.
  const orgs = v.graph.filter((n) => types(n).some((t) => ORG_TYPES.includes(t)));
  expect(orgs.map((n) => n['@id'])).toEqual([clinic['@id']]);
  expect(one(v.graph, 'WebSite').publisher).toEqual({ '@id': clinic['@id'] });

  expect(clinic).toMatchObject({
    name: '서울케이플란트치과',
    telephone: '032-542-2879',

    medicalSpecialty: 'Dentistry',
    address: { '@type': 'PostalAddress', streetAddress: '계양대로 32, 2~3층', addressLocality: '계양구', addressRegion: '인천광역시', addressCountry: 'KR' },
  });
  // kplant_now 2026-11-17: 11-29(마지막주 일요일) 휴진 = opens·closes 00:00, 주간 명세에 월요일 없음.
  const nov29 = (clinic.specialOpeningHoursSpecification as Node[]).filter((s) => s.validFrom === '2026-11-29');
  expect(nov29).toEqual([
    { '@type': 'OpeningHoursSpecification', validFrom: '2026-11-29', validThrough: '2026-11-29', opens: '00:00', closes: '00:00', description: '정기 휴진(마지막주 일요일)' },
  ]);
  expect((clinic.openingHoursSpecification as Node[]).flatMap((s) => s.dayOfWeek)).not.toContain('Monday');

  expect(page.reviewedBy).toEqual({ '@type': 'Person', name: directorUser.name });
  expect(page.lastReviewed).toBe('2026-11-17');
  expect(page.citation).toEqual([{ '@type': 'CreativeWork', name: sources('그래프')[0].title, url: sources('그래프')[0].url }]);
  expect(page['@id']).toBe(`${link}#webpage`);

  // 화면 배지 = 스키마와 같은 값(검토자 이름·기준일).
  expect(v.badge).toBe(`의학적 검토: ${directorUser.name} · 기준일 2026.11.01`);
});

// ─────────────────────────────────────────────────────────────────────────────
// 검토 자동 기록
// ─────────────────────────────────────────────────────────────────────────────

test('director1 이 게시하면 kplant_reviewed_by = director1 ID · kplant_reviewed_at = 오늘(KST, 헤더 없이 실제 시각)', async () => {
  const kstToday = () => new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Seoul' }).format(new Date());
  const created = await restPost(director, '/wp/v2/pages', { title: `T6 실제 오늘 ${RUN}`, status: 'draft', meta: { kplant_data_asof: '2026-11-01' } });
  expect(created.status).toBe(201);
  expect(created.body.meta.kplant_reviewed_by, '초안 — 아직 기록 없음').toBe(0);
  const before = kstToday();
  const published = await restPost(director, `/wp/v2/pages/${created.body.id}`, { status: 'publish' });
  const after = kstToday();
  expect(published.status).toBe(200);
  expect(published.body.meta.kplant_reviewed_by).toBe(directorUser.id);
  expect([before, after]).toContain(published.body.meta.kplant_reviewed_at);
  expect(published.body.kplant_review, '편집기용 읽기 전용 필드').toEqual({ by: directorUser.id, name: directorUser.name, at: published.body.meta.kplant_reviewed_at });
});

test('staff1 — REST 로 검토자·검토일을 보내도 무시(초안 만들기·고치기·수정안), 기준일·출처·Rank Math 제목은 저장', async () => {
  const draft = await restPost(staff, '/wp/v2/pages', {
    title: `T6 직원 초안 ${RUN}`,
    status: 'draft',
    meta: { kplant_reviewed_by: staffUser.id, kplant_reviewed_at: '2001-01-01', kplant_data_asof: '2026-11-02', kplant_sources: sources('직원'), rank_math_title: `직원 SEO ${RUN}` },
  });
  expect(draft.status, `직원 · 초안 ${JSON.stringify(draft.body?.message ?? '')}`).toBe(201);
  expect(draft.body.meta).toMatchObject({ kplant_reviewed_by: 0, kplant_reviewed_at: '', kplant_data_asof: '2026-11-02', kplant_sources: sources('직원'), rank_math_title: `직원 SEO ${RUN}` });

  const edit = await restPost(staff, `/wp/v2/pages/${draft.body.id}`, { meta: { kplant_reviewed_by: staffUser.id, kplant_reviewed_at: '2002-02-02' } });
  expect(edit.status, '직원 · 초안 수정(검토 값만)').toBe(200);
  expect(edit.body.meta).toMatchObject({ kplant_reviewed_by: 0, kplant_reviewed_at: '' });

  // 게시된 페이지의 수정안: 원장 검토 값이 복사돼 있고, 직원이 바꿔 보내도 그대로.
  const { id } = await medicalPage('staff-ignore', { kplant_data_asof: '2026-11-01' });
  const rev = await revise(staff, id);
  const revEdit = await restPost(staff, `/wp/v2/pages/${rev}`, { meta: { kplant_reviewed_by: staffUser.id, kplant_reviewed_at: '2003-03-03', kplant_data_asof: '2026-11-03' } });
  expect(revEdit.status, '직원 · 수정안 메타').toBe(200);
  expect(revEdit.body.meta).toMatchObject({ kplant_reviewed_by: directorUser.id, kplant_reviewed_at: '2026-11-17', kplant_data_asof: '2026-11-03' });

  // 게시된 페이지 자체는 직원이 REST 로 메타를 못 바꾼다(Rank Math 메타 포함 — edit_post).
  const direct = await restPost(staff, `/wp/v2/pages/${id}`, { meta: { rank_math_title: `우회 ${RUN}`, kplant_data_asof: '2026-11-09' } });
  expect(direct.status, '직원 · 게시 페이지 메타 직접 수정').toBe(403);
  expect(await pageMeta(admin, id)).toMatchObject({ kplant_data_asof: '2026-11-01', kplant_reviewed_by: directorUser.id });
});

test('편집기 "의학 정보" 패널(수정안) — 기준일·출처 입력 칸, 검토자·검토일은 읽기 전용 글자 · 저장 요청에 검토 값·Rank Math 메타 사본 없음', async ({ baseURL, browser }) => {
  test.setTimeout(300_000);
  const { id } = await medicalPage('panel', { kplant_data_asof: '2026-11-01', kplant_sources: sources('패널이전') });
  const rev = await revise(staff, id);
  const page = await browserLogin(browser, baseURL!, 'staff1');
  try {
    const saves: string[] = [];
    page.on('request', (r) => {
      if (r.method() === 'POST' && new RegExp(`/wp/v2/pages/${rev}(?:[/?&]|$)`).test(decodeURIComponent(r.url()))) saves.push(r.postData() ?? '');
    });
    await openEditor(page, rev);
    await openPanel(page);
    const panel = page.locator('.kplant-medical-info');
    await expect(panel.getByText(`검토자: ${directorUser.name}`)).toBeVisible();
    await expect(panel.getByText('검토일: 2026-11-17')).toBeVisible();
    // 검토자·검토일은 입력 칸이 없다.
    await expect(panel.getByLabel('검토자')).toHaveCount(0);
    await expect(panel.getByLabel('검토일')).toHaveCount(0);
    await expect(panel.getByLabel('기준일', { exact: true })).toHaveValue('2026-11-01');
    await expect(panel.getByLabel('출처 1 제목')).toHaveValue(sources('패널이전')[0].title);

    await panel.getByLabel('기준일', { exact: true }).fill('2026-11-05');
    await panel.getByRole('button', { name: '출처 추가' }).click();
    await panel.getByLabel('출처 2 제목').fill(`패널 출처 ${RUN}`);
    await panel.getByLabel('출처 2 주소').fill(`https://example.test/panel-${RUN}`);
    await panel.getByLabel('출처 2 확인일').fill('2026-11-05');
    await savePost(page);

    const meta = await pageMeta(admin, rev);
    expect(meta.kplant_data_asof).toBe('2026-11-05');
    expect(meta.kplant_sources).toEqual([...sources('패널이전'), { title: `패널 출처 ${RUN}`, url: `https://example.test/panel-${RUN}`, accessed: '2026-11-05' }]);
    expect(meta).toMatchObject({ kplant_reviewed_by: directorUser.id, kplant_reviewed_at: '2026-11-17' });
    expect(saves.length, '수정안 저장 요청').toBeGreaterThan(0);
    for (const body of saves) {
      for (const key of ['kplant_reviewed_by', 'kplant_reviewed_at', 'rank_math_title', 'rank_math_description']) {
        expect(body.includes(`"${key}"`), `저장 요청 본문에 ${key} 없음`).toBe(false);
      }
    }
    // 공개 페이지는 그대로.
    expect(await pageMeta(admin, id)).toMatchObject({ kplant_data_asof: '2026-11-01', kplant_sources: sources('패널이전') });
  } finally {
    await page.context().close();
  }
});

// ─────────────────────────────────────────────────────────────────────────────
// 승인 우회(Review Focus 5) — 출처 수정안·Rank Math 패널 수정안
// ─────────────────────────────────────────────────────────────────────────────

test('staff1 수정안으로 kplant_sources 변경 → 승인 전 공개 JSON-LD·메타는 이전 값 → director1 승인 후 새 값(검토자·검토일 = 승인자·승인일)', async ({ baseURL }) => {
  test.setTimeout(240_000);
  const OLD = sources('이전');
  const NEW = sources('새값');
  const { id, link } = await medicalPage('sources', { kplant_data_asof: '2026-11-01', kplant_sources: OLD });
  const citation = async () => one((await ldView(baseURL!, link)).graph, 'MedicalWebPage');

  expect((await citation()).citation[0].name).toBe(OLD[0].title);
  const rev = await revise(staff, id);
  const edit = await restPost(staff, `/wp/v2/pages/${rev}`, { meta: { kplant_sources: NEW } });
  expect(edit.status, '직원 · 수정안 출처').toBe(200);
  expect((await pageMeta(admin, rev)).kplant_sources).toEqual(NEW);

  const anon = await playwrightRequest.newContext({ baseURL, storageState: { cookies: [], origins: [] } });
  try {
    const anonMeta = async () => (await (await anon.get(`/wp-json/wp/v2/pages/${id}`)).json()).meta;
    const before = await citation();
    expect(before.citation.map((c: Node) => c.name), '승인 전 JSON-LD').toEqual([OLD[0].title]);
    expect(JSON.stringify(before).includes(NEW[0].title)).toBe(false);
    expect((await anonMeta()).kplant_sources, '승인 전 공개 메타(REST)').toEqual(OLD);

    await submitAndApprove(staff, director, id, rev, kst('2026-11-20'));

    const after = await citation();
    expect(after.citation.map((c: Node) => c.name), '승인 후 JSON-LD').toEqual([NEW[0].title]);
    expect(after.lastReviewed, '검토일 = 승인일').toBe('2026-11-20');
    expect(after.reviewedBy).toEqual({ '@type': 'Person', name: directorUser.name });
    expect((await anonMeta()).kplant_sources, '승인 후 공개 메타').toEqual(NEW);
    expect(await pageMeta(admin, id)).toMatchObject({ kplant_reviewed_by: directorUser.id, kplant_reviewed_at: '2026-11-20' });
  } finally {
    await anon.dispose();
  }
});

test('Rank Math 패널(수정안 편집기, rvy_revision_edit_disable_rank_math=0) — 직원이 저장한 SEO 제목·설명은 수정안에만, 승인 전 공개값 불변, 원장 승인 후 반영', async ({ baseURL, browser }) => {
  test.setTimeout(300_000);
  const OLD = { title: `T6 RM 이전 제목 ${RUN}`, description: `T6 RM 이전 설명 ${RUN} 수정안 편집기 Rank Math 패널 시험` };
  const NEW = { title: `T6 RM 새 제목 ${RUN}`, description: `T6 RM 새 설명 ${RUN} 수정안 편집기 Rank Math 패널 시험` };
  const { id, link } = await medicalPage('rankmath', { kplant_data_asof: '2026-11-01', rank_math_title: OLD.title, rank_math_description: OLD.description });
  expect((await ldView(baseURL!, link)).title).toBe(OLD.title);

  const rev = await revise(staff, id);
  const page = await browserLogin(browser, baseURL!, 'staff1');
  try {
    await openEditor(page, rev);
    // Rank Math 편집기 패널이 수정안 화면에 켜져 있다(옵션 1이면 rank_math/excluded_post_types 로 꺼져 window.rankMath 가 없다).
    await page.waitForFunction(() => !!(window as any).rankMath && !!(window as any).wp.data.select('rank-math'), undefined, { timeout: 60_000 });
    const rm = await page.evaluate(() => ({
      objectID: (window as any).rankMath.objectID,
      plugins: (window as any).wp.plugins.getPlugins().map((p: any) => p.name),
    }));
    expect(Number(rm.objectID), 'Rank Math 이 편집하는 대상 = 수정안').toBe(rev);
    expect(rm.plugins.some((n: string) => /rank-math/i.test(n)), `Rank Math 사이드바 플러그인(${rm.plugins.join(',')})`).toBe(true);

    // Rank Math 패널의 제목·설명 입력과 같은 동작(스니펫 편집기 → rank-math 저장소) + 우리 패널 기준일도 같은 저장에서 바꾼다.
    await openPanel(page);
    await page.locator('.kplant-medical-info').getByLabel('기준일', { exact: true }).fill('2026-11-06');
    const metaSaved = page.waitForResponse((r) => decodeURIComponent(r.url()).includes('rankmath/v1/updateMeta') && r.request().method() === 'POST');
    await page.evaluate(
      ({ title, description }) => {
        const wp = (window as any).wp;
        wp.data.dispatch('rank-math').updateTitle(title);
        wp.data.dispatch('rank-math').updateDescription(description);
      },
      NEW,
    );
    await savePost(page);
    const res = await metaSaved;
    expect(res.status(), 'Rank Math updateMeta(수정안)').toBe(200);
  } finally {
    await page.context().close();
  }

  const revMeta = await pageMeta(admin, rev);
  expect(revMeta).toMatchObject({ rank_math_title: NEW.title, rank_math_description: NEW.description, kplant_data_asof: '2026-11-06' });
  expect(await pageMeta(admin, id), '게시본 메타 그대로').toMatchObject({ rank_math_title: OLD.title, rank_math_description: OLD.description, kplant_data_asof: '2026-11-01' });
  const before = await ldView(baseURL!, link);
  expect(before.title, '승인 전 <title>').toBe(OLD.title);
  expect(before.description, '승인 전 description').toBe(OLD.description);
  expect(before.html.includes(NEW.title) || before.html.includes(NEW.description)).toBe(false);

  await submitAndApprove(staff, director, id, rev, kst('2026-11-21'));
  const after = await ldView(baseURL!, link);
  expect(after.title, '승인 후 <title>').toBe(NEW.title);
  expect(after.description, '승인 후 description').toBe(NEW.description);
  expect(one(after.graph, 'MedicalWebPage').lastReviewed).toBe('2026-11-21');
  expect(after.badge).toBe(`의학적 검토: ${directorUser.name} · 기준일 2026.11.06`);
});

// ─────────────────────────────────────────────────────────────────────────────
// 예약 발행(Task 6 수정 M1) — 원장이 예약하는 순간 = 승인, 로그인 없는 cron 공개 때 그 승인으로 기록(검토일 = 승인일)
// ─────────────────────────────────────────────────────────────────────────────

test('M1 재현 — director1 이 REST 로 예약(status=future, 75초 뒤) → 쿠키 없는 wp-cron 공개 → 공개 200, 검토자 = 원장 · 검토일 = 예약한 날, 공개 JSON-LD reviewedBy·lastReviewed', async ({ baseURL }) => {
  test.setTimeout(400_000);
  const created = await restPost(at(director, kst('2026-11-18')), '/wp/v2/pages', {
    title: `T6 예약 ${RUN}`,
    slug: `t6-future-${RUN}`,
    status: 'future',
    date_gmt: gmtIn(75),
    content: `<!-- wp:kplant/review-badge /-->\n\n${paragraph(`T6 예약 본문 ${RUN}`)}`,
    meta: { kplant_data_asof: '2026-11-01', kplant_sources: sources('예약') },
  });
  expect(created.status, `원장 · 예약 ${JSON.stringify(created.body?.message ?? '')}`).toBe(201);
  expect(created.body.status).toBe('future');
  expect(created.body.meta, '공개 전 — 검토 값 아직 없음').toMatchObject({ kplant_reviewed_by: 0, kplant_reviewed_at: '' });
  const id = created.body.id as number;

  const anon = await playwrightRequest.newContext({ baseURL, storageState: { cookies: [], origins: [] } });
  try {
    expect((await anon.get(`/wp-json/wp/v2/pages/${id}`)).status(), '예약 중 — 비로그인에게 안 보임').not.toBe(200);
    let link = '';
    await cronUntil(baseURL!, kst('2026-11-25'), async () => {
      const r = await anon.get(`/wp-json/wp/v2/pages/${id}`);
      if (r.status() !== 200) return false;
      link = (await r.json()).link as string;
      return true;
    });
    expect(await pageMeta(admin, id), '검토자 = 예약한 원장 · 검토일 = 예약한 날(공개한 날 11-25 아님)').toMatchObject({
      kplant_reviewed_by: directorUser.id,
      kplant_reviewed_at: '2026-11-18',
    });
    const v = await ldView(baseURL!, link, kst('2026-11-25'));
    expect(v.status, '공개').toBe(200);
    const page = one(v.graph, 'MedicalWebPage');
    expect(page.reviewedBy).toEqual({ '@type': 'Person', name: directorUser.name });
    expect(page.lastReviewed).toBe('2026-11-18');
    expect(v.badge).toBe(`의학적 검토: ${directorUser.name} · 기준일 2026.11.01`);
  } finally {
    await anon.dispose();
  }
});

test('관리자가 예약 페이지를 지금 게시(future → publish) — 원장이 예약한 페이지는 원장 승인으로 기록, 관리자가 예약하고 REST 로 내부 승인 메타를 심은 페이지는 기록 없음 · 직원은 예약 페이지 수정 403 · 직원 초안에 보내도 무시', async () => {
  const planted = { by: directorUser.id, at: '2001-01-01' };
  const draft = await restPost(staff, '/wp/v2/pages', {
    title: `T6 심기 초안 ${RUN}`,
    status: 'draft',
    meta: { _kplant_pending_review: planted, kplant_data_asof: '2026-11-02' },
  });
  expect(draft.status, `직원 · 초안 ${JSON.stringify(draft.body?.message ?? '')}`).toBe(201);
  expect(Object.keys(draft.body.meta), '응답 meta 에 내부 메타 없음').not.toContain('_kplant_pending_review');
  expect(draft.body.meta.kplant_data_asof).toBe('2026-11-02');

  // 원장이 예약 → 관리자가 지금 게시: 검토자 = 원장, 검토일 = 예약한 날.
  const byDirector = await restPost(at(director, kst('2026-11-18')), '/wp/v2/pages', { title: `T6 원장 예약 ${RUN}`, status: 'future', date_gmt: gmtIn(3600), meta: { kplant_data_asof: '2026-11-01' } });
  expect(byDirector.status).toBe(201);
  expect(byDirector.body.status).toBe('future');
  expect((await restPost(staff, `/wp/v2/pages/${byDirector.body.id}`, { meta: { kplant_data_asof: '2026-11-09' } })).status, '직원 · 예약 페이지 직접 수정').toBe(403);
  const nowDirector = await restPost(at(admin, kst('2026-11-22')), `/wp/v2/pages/${byDirector.body.id}`, { status: 'publish', date_gmt: gmtIn(0) });
  expect(nowDirector.status).toBe(200);
  expect(nowDirector.body.status).toBe('publish');
  expect(nowDirector.body.meta, '원장 승인으로 기록').toMatchObject({ kplant_reviewed_by: directorUser.id, kplant_reviewed_at: '2026-11-18' });

  // 관리자가 예약 + REST 로 내부 승인 메타를 심음 → 지금 게시해도 기록 없음.
  const byAdmin = await restPost(admin, '/wp/v2/pages', { title: `T6 관리자 예약 ${RUN}`, status: 'future', date_gmt: gmtIn(3600), meta: { kplant_data_asof: '2026-11-01' } });
  expect(byAdmin.status).toBe(201);
  const plant = await restPost(admin, `/wp/v2/pages/${byAdmin.body.id}`, { meta: { _kplant_pending_review: planted } });
  expect(plant.status, '관리자 · 내부 메타 보내기(오류 없이 무시)').toBe(200);
  expect(plant.body.status).toBe('future');
  const nowAdmin = await restPost(at(admin, kst('2026-11-22')), `/wp/v2/pages/${byAdmin.body.id}`, { status: 'publish', date_gmt: gmtIn(0) });
  expect(nowAdmin.status).toBe(200);
  expect(nowAdmin.body.status).toBe('publish');
  expect(nowAdmin.body.meta, '심은 값으로 기록되지 않음').toMatchObject({ kplant_reviewed_by: 0, kplant_reviewed_at: '' });
});

test('예약 수정안(PublishPress) — 직원이 미래 날짜 수정안 → director1 승인(예약) → 쿠키 없는 wp-cron 반영 → 새 출처, 검토자 = 승인한 원장 · 검토일 = 승인일', async ({ baseURL }) => {
  test.setTimeout(400_000);
  const OLD = sources('예약수정안이전');
  const NEW = sources('예약수정안새값');
  const { id, link } = await medicalPage('sched-rev', { kplant_data_asof: '2026-11-01', kplant_sources: OLD });
  const rev = await revise(staff, id);
  const edit = await restPost(staff, `/wp/v2/pages/${rev}`, { meta: { kplant_sources: NEW }, date_gmt: gmtIn(60) });
  expect(edit.status, '직원 · 수정안 출처·날짜').toBe(200);
  await submitAndApprove(staff, director, id, rev, kst('2026-11-19'));

  const current = async (now: string) => one((await ldView(baseURL!, link, now)).graph, 'MedicalWebPage');
  const before = await current(kst('2026-11-19'));
  expect(before.citation.map((c: Node) => c.name), '예약됨 — 아직 이전 출처').toEqual([OLD[0].title]);
  expect(before.lastReviewed).toBe('2026-11-17');

  await cronUntil(baseURL!, kst('2026-11-26'), async () => (await current(kst('2026-11-26'))).citation?.[0]?.name === NEW[0].title);
  const after = await current(kst('2026-11-26'));
  expect(after.citation.map((c: Node) => c.name), '반영 후 새 출처').toEqual([NEW[0].title]);
  expect(after.lastReviewed, '검토일 = 승인일(반영일 11-26 아님)').toBe('2026-11-19');
  expect(after.reviewedBy).toEqual({ '@type': 'Person', name: directorUser.name });
  expect(await pageMeta(admin, id)).toMatchObject({ kplant_reviewed_by: directorUser.id, kplant_reviewed_at: '2026-11-19', kplant_sources: NEW });
});

// ─────────────────────────────────────────────────────────────────────────────
// 예약 페이지를 승인 뒤 고치면 승인 무효(Task 6 수정 2)
// ① 직원·봇은 예약 고정 페이지 편집·수정안 만들기 불가 ② 원장 아닌 계정이 검토 대상을 바꾸면 승인 삭제 + 검토 대기 → cron 이 공개 안 함
// ③ 원장이 다시 예약(재승인)하면 승인자·승인일 = 그 원장·그날
// ─────────────────────────────────────────────────────────────────────────────

/** 원장이 예약(승인)한 페이지. 예약하는 날 = X-Kplant-Now 11-18. */
async function directorSchedules(label: string, inSec: number, extra: Record<string, unknown> = {}) {
  const created = await restPost(at(director, kst('2026-11-18')), '/wp/v2/pages', {
    title: `T6 수정2 ${label} ${RUN}`,
    slug: `t6-fix2-${label}-${RUN}`.toLowerCase(),
    status: 'future',
    date_gmt: gmtIn(inSec),
    content: `<!-- wp:kplant/review-badge /-->\n\n${paragraph(`원장이 확인한 본문 ${label} ${RUN}`)}`,
    meta: { kplant_data_asof: '2026-11-01', kplant_sources: sources(`수정2${label}`), rank_math_title: `원장 확인 제목 ${label} ${RUN}` },
    ...extra,
  });
  expect(created.status, `원장 · 예약 ${JSON.stringify(created.body?.message ?? '')}`).toBe(201);
  expect(created.body.status).toBe('future');
  return created.body.id as number;
}

test('수정 2 ① — 예약 고정 페이지: staff1·seedbot 은 REST 수정 403·편집기 403·수정안 안 만들어짐 — 원장이 쓴 페이지·직원 초안을 원장이 예약한 페이지(작성자 = 직원) 모두, 본문 그대로', async ({ baseURL }) => {
  const seed = await login(baseURL!, 'seedbot');
  const byDirector = await directorSchedules('perm-director', 3600);
  const draft = await restPost(staff, '/wp/v2/pages', { title: `T6 수정2 직원 초안 ${RUN}`, status: 'draft', content: paragraph(`직원 초안 ${RUN}`) });
  expect(draft.status, '직원 · 초안').toBe(201);
  const scheduled = await restPost(at(director, kst('2026-11-18')), `/wp/v2/pages/${draft.body.id}`, { status: 'future', date_gmt: gmtIn(3600) });
  expect(scheduled.status, '원장 · 직원 초안 예약').toBe(200);
  expect(scheduled.body.status).toBe('future');
  expect(scheduled.body.author, '작성자 = 직원').toBe(staffUser.id);
  const byStaff = draft.body.id as number;

  const before = new Map<number, string>();
  for (const id of [byDirector, byStaff]) before.set(id, (await restGet(admin, `/wp/v2/pages/${id}?context=edit`)).body.content.raw);

  for (const [who, actor] of [['staff1', staff], ['seedbot', seed]] as const) {
    for (const [label, id] of [['원장 작성', byDirector], ['직원 작성', byStaff]] as const) {
      const tag = `${who} · ${label} 예약 페이지`;
      expect((await restPost(actor, `/wp/v2/pages/${id}`, { content: paragraph(`${who} 고침`) })).status, `${tag} · REST 본문`).toBe(403);
      expect((await restPost(actor, `/wp/v2/pages/${id}`, { meta: { kplant_data_asof: '2026-11-09' } })).status, `${tag} · REST 메타`).toBe(403);
      expect((await actor.ctx.get(`/wp-admin/post.php?post=${id}&action=edit`, { maxRedirects: 0 })).status(), `${tag} · 편집기`).toBe(403);
      const revise = await actor.ctx.get(`/wp-admin/admin.php?page=rvy-revisions&post=${id}&action=revise&_wpnonce=${await adminNonce(actor, `rvy-revise-${id}`)}`, { maxRedirects: 0 });
      expect(revise.headers()['location'] ?? '', `${tag} · 수정안 만들기(응답 ${revise.status()})`).not.toMatch(/rvy_new=1/);
    }
  }
  for (const id of [byDirector, byStaff]) {
    const after = await restGet(admin, `/wp/v2/pages/${id}?context=edit`);
    expect(after.body.status, `페이지 ${id} 예약 그대로`).toBe('future');
    expect(after.body.content.raw, `페이지 ${id} 본문 그대로`).toBe(before.get(id));
  }
});

test('수정 2 ② ③ — 원장 예약(승인) → 관리자가 본문 수정 → 검토 대기(pending), 예약 시각이 지나 쿠키 없는 wp-cron 이 돌아도 비공개·검토 기록 없음 → 원장이 다시 예약 → cron 공개, 검토자 = 원장 · 검토일 = 다시 승인한 날', async ({ baseURL }) => {
  test.setTimeout(600_000);
  const id = await directorSchedules('recheck', 75);
  const due = Date.now() + 75_000;
  const edited = await restPost(at(admin, kst('2026-11-20')), `/wp/v2/pages/${id}`, {
    content: `<!-- wp:kplant/review-badge /-->\n\n${paragraph(`관리자가 고친 본문 ${RUN}`)}`,
  });
  expect(edited.status, `관리자 · 예약 페이지 본문 수정 ${JSON.stringify(edited.body?.message ?? '')}`).toBe(200);
  expect(edited.body.status, '관리자 수정 → 검토 대기').toBe('pending');

  const anon = await playwrightRequest.newContext({ baseURL, storageState: { cookies: [], origins: [] } });
  try {
    // 예약 시각(75초 뒤 — 워드프레스는 1분 안쪽 예약을 바로 게시한다)을 넘기고 10초 더 cron 을 돌린다 — 그래도 공개되면 안 된다.
    await cronUntil(baseURL!, kst('2026-11-25'), async () => Date.now() > due + 10_000);
    expect((await anon.get(`/wp-json/wp/v2/pages/${id}`)).status(), '예약 시각 지남 — 비로그인에게 안 보임').not.toBe(200);
    const held = await restGet(admin, `/wp/v2/pages/${id}?context=edit`);
    expect(held.body.status, 'cron 뒤에도 검토 대기').toBe('pending');
    expect(held.body.meta, '검토 기록 없음').toMatchObject({ kplant_reviewed_by: 0, kplant_reviewed_at: '' });

    const again = await restPost(at(director, kst('2026-11-21')), `/wp/v2/pages/${id}`, { status: 'future', date_gmt: gmtIn(75) });
    expect(again.status, '원장 · 다시 예약').toBe(200);
    expect(again.body.status).toBe('future');
    let link = '';
    await cronUntil(baseURL!, kst('2026-11-26'), async () => {
      const r = await anon.get(`/wp-json/wp/v2/pages/${id}`);
      if (r.status() !== 200) return false;
      link = (await r.json()).link as string;
      return true;
    });
    expect(await pageMeta(admin, id), '검토자 = 다시 승인한 원장 · 검토일 = 다시 승인한 날(공개한 날 11-26 아님)').toMatchObject({
      kplant_reviewed_by: directorUser.id,
      kplant_reviewed_at: '2026-11-21',
    });
    const v = await ldView(baseURL!, link, kst('2026-11-26'));
    expect(v.status).toBe(200);
    expect(textOf(v.html)).toContain(`관리자가 고친 본문 ${RUN}`);
    const page = one(v.graph, 'MedicalWebPage');
    expect(page.reviewedBy).toEqual({ '@type': 'Person', name: directorUser.name });
    expect(page.lastReviewed).toBe('2026-11-21');
  } finally {
    await anon.dispose();
  }
});

test('수정 2 ② — 관리자 수정 경로별 승인 무효: REST 메타만 · Rank Math updateMeta · 본문 + 지금 게시 → 검토 대기·비공개 / 날짜만 바꾸면 승인 유지 → 지금 게시 때 원장 승인으로 기록', async ({ baseURL }) => {
  const anon = await playwrightRequest.newContext({ baseURL, storageState: { cookies: [], origins: [] } });
  try {
    const restMeta = await directorSchedules('rest-meta', 3600);
    const r1 = await restPost(at(admin, kst('2026-11-20')), `/wp/v2/pages/${restMeta}`, { meta: { kplant_sources: sources('관리자출처') } });
    expect(r1.status).toBe(200);
    expect(r1.body.status, 'REST 메타만 → 검토 대기').toBe('pending');

    const rankMath = await directorSchedules('rank-math', 3600);
    const r2 = await restPost(at(admin, kst('2026-11-20')), '/rankmath/v1/updateMeta', { objectType: 'post', objectID: rankMath, meta: { rank_math_title: `관리자 SEO 제목 ${RUN}` } });
    expect(r2.status, `관리자 · Rank Math updateMeta ${JSON.stringify(r2.body)}`).toBe(200);
    expect((await restGet(admin, `/wp/v2/pages/${rankMath}?context=edit`)).body.status, 'Rank Math 메타만 → 검토 대기').toBe('pending');

    const publishNow = await directorSchedules('publish-now', 3600);
    const r3 = await restPost(at(admin, kst('2026-11-22')), `/wp/v2/pages/${publishNow}`, { content: paragraph(`관리자 본문 ${RUN}`), status: 'publish', date_gmt: gmtIn(0) });
    expect(r3.status).toBe(200);
    expect(r3.body.status, '본문 + 지금 게시 → 검토 대기').toBe('pending');
    expect(r3.body.meta).toMatchObject({ kplant_reviewed_by: 0, kplant_reviewed_at: '' });
    expect((await anon.get(`/wp-json/wp/v2/pages/${publishNow}`)).status(), '비공개').not.toBe(200);

    const dateOnly = await directorSchedules('date-only', 3600);
    const r4 = await restPost(at(admin, kst('2026-11-20')), `/wp/v2/pages/${dateOnly}`, { date_gmt: gmtIn(7200), meta: { kplant_data_asof: '2026-11-01' } });
    expect(r4.status).toBe(200);
    expect(r4.body.status, '날짜만(메타는 같은 값) → 예약 유지').toBe('future');
    const r5 = await restPost(at(admin, kst('2026-11-22')), `/wp/v2/pages/${dateOnly}`, { status: 'publish', date_gmt: gmtIn(0) });
    expect(r5.body.status).toBe('publish');
    expect(r5.body.meta, '원장 승인으로 기록(검토일 = 예약한 날)').toMatchObject({ kplant_reviewed_by: directorUser.id, kplant_reviewed_at: '2026-11-18' });
  } finally {
    await anon.dispose();
  }
});

// ─────────────────────────────────────────────────────────────────────────────
// 승인된 예약 수정안(PublishPress future-revision)을 승인 뒤 고치면 승인 무효(Task 6 수정 3)
// ① 직원·봇은 승인된 예약 수정안 편집 불가 ② 원장 아닌 계정이 검토 대상을 바꾸면 PublishPress 예약 승인 취소 → 예약 시각이 지나
//    쿠키 없는 페이지 로드(→ wp-cron → Action Scheduler)·wp-cron 이 돌아도 게시본·검토 기록 그대로 ③ 원장이 다시 승인(예약)하면 새 승인일
// ④ 날짜만 바꾸면 승인 유지. 수정안 내부 상태(post_mime_type)는 로컬 시험 도우미 /kplant-compat/v1/meta/{id}(관리자 전용)로 본다.
// ─────────────────────────────────────────────────────────────────────────────

const isoAt = (ms: number) => new Date(ms).toISOString().slice(0, 19);

async function internal(id: number): Promise<{ post_status: string; post_mime_type: string; post_content: string; meta: Record<string, any> }> {
  const r = await restGet(admin, `/kplant-compat/v1/meta/${id}`);
  expect(r.status, `내부 상태 ${id}`).toBe(200);
  return r.body;
}

/** 원장 게시본(검토 11-17) → 직원 수정안(본문·예약 시각 dateGmt) → 제출 → 원장 승인(11-19, 미래 날짜라 예약 = future-revision). */
async function approvedScheduledRevision(label: string, dateGmt: string) {
  const { id, link } = await medicalPage(`fix3-${label}`, { kplant_data_asof: '2026-11-01', rank_math_title: `원장 게시 제목 ${label} ${RUN}` });
  const rev = await revise(staff, id);
  const edit = await restPost(staff, `/wp/v2/pages/${rev}`, { content: paragraph(`직원 제출본 ${label} ${RUN}`), date_gmt: dateGmt });
  expect(edit.status, `직원 · 수정안 본문·예약 시각 ${label}`).toBe(200);
  await submitAndApprove(staff, director, id, rev, kst('2026-11-19'));
  const state = await internal(rev);
  expect(state.post_mime_type, `${label} · 원장 승인 → 예약 수정안`).toBe('future-revision');
  return { id, link, rev };
}

test('수정 3 ① — 승인된 예약 수정안: staff1·seedbot 은 REST 본문·메타 403·편집기 403·Rank Math updateMeta 403, 수정안 본문·SEO 제목·예약 그대로', async ({ baseURL }) => {
  const seed = await login(baseURL!, 'seedbot');
  const S = await approvedScheduledRevision('perm', gmtIn(3600));
  const before = await internal(S.rev);
  for (const [who, actor] of [['staff1', staff], ['seedbot', seed]] as const) {
    const tag = `${who} · 승인된 예약 수정안`;
    expect((await restPost(actor, `/wp/v2/pages/${S.rev}`, { content: paragraph(`UNAPPROVED-${who} ${RUN}`) })).status, `${tag} · REST 본문`).toBe(403);
    expect((await restPost(actor, `/wp/v2/pages/${S.rev}`, { meta: { rank_math_title: `UNAPPROVED ${who} 제목 ${RUN}` } })).status, `${tag} · REST 메타`).toBe(403);
    expect((await actor.ctx.get(`/wp-admin/post.php?post=${S.rev}&action=edit`, { maxRedirects: 0 })).status(), `${tag} · 편집기`).toBe(403);
    const rank = await restPost(actor, '/rankmath/v1/updateMeta', { objectType: 'post', objectID: S.rev, meta: { rank_math_description: `UNAPPROVED ${who} 설명 ${RUN}` } });
    expect(rank.status, `${tag} · Rank Math updateMeta`).toBe(403);
  }
  const after = await internal(S.rev);
  expect(after.post_mime_type, '예약 승인 그대로').toBe('future-revision');
  expect(after.post_content, '수정안 본문 그대로').toBe(before.post_content);
  expect(after.meta, 'SEO 제목·설명 그대로').toEqual(before.meta);
});

test('수정 3 ② ③ ④ — 관리자가 승인된 예약 수정안의 본문·Rank Math 메타·REST 메타를 고치면 예약 승인 취소 → 예약 시각이 지나 쿠키 없는 페이지 로드·wp-cron 뒤에도 게시본·검토 기록(11-17) 그대로 / 날짜만 바꾼 수정안은 반영(검토일 = 승인일 11-19) / 원장이 다시 예약 승인 → 새 승인일(11-21)로 공개', async ({ baseURL }) => {
  test.setTimeout(720_000);
  // 네 수정안의 예약 시각을 같게(만드는 데 걸리는 시간보다 넉넉히 — 시각이 지나기 전에 관리자가 고쳐야 한다).
  const due = Date.now() + 200_000;
  const body = await approvedScheduledRevision('admin-body', isoAt(due));
  const rank = await approvedScheduledRevision('admin-rank', isoAt(due));
  const restMeta = await approvedScheduledRevision('admin-meta', isoAt(due));
  const dateOnly = await approvedScheduledRevision('date-only', isoAt(due));
  expect(Date.now(), '예약 시각 전에 준비 끝').toBeLessThan(due - 60_000);

  const r1 = await restPost(at(admin, kst('2026-11-20')), `/wp/v2/pages/${body.rev}`, { content: `<!-- wp:kplant/review-badge /-->\n\n${paragraph(`UNAPPROVED-admin ${RUN}`)}` });
  expect(r1.status, `관리자 · 수정안 본문 ${JSON.stringify(r1.body?.message ?? '')}`).toBe(200);
  const r2 = await restPost(at(admin, kst('2026-11-20')), '/rankmath/v1/updateMeta', { objectType: 'post', objectID: rank.rev, meta: { rank_math_title: `UNAPPROVED admin 제목 ${RUN}` } });
  expect(r2.status, `관리자 · Rank Math updateMeta ${JSON.stringify(r2.body)}`).toBe(200);
  const r3 = await restPost(at(admin, kst('2026-11-20')), `/wp/v2/pages/${restMeta.rev}`, { meta: { rank_math_description: `UNAPPROVED admin 설명 ${RUN}` } });
  expect(r3.status).toBe(200);
  const r4 = await restPost(at(admin, kst('2026-11-20')), `/wp/v2/pages/${dateOnly.rev}`, { date_gmt: isoAt(due + 5_000), meta: { rank_math_title: `원장 게시 제목 date-only ${RUN}` } });
  expect(r4.status).toBe(200);
  for (const [label, x] of [['본문', body], ['Rank Math', rank], ['REST 메타', restMeta]] as const) {
    expect((await internal(x.rev)).post_mime_type, `관리자 ${label} 수정 → 예약 승인 취소(제출 상태)`).toBe('pending-revision');
    expect((await pageMeta(admin, x.rev)), `${label} · 수정안 검토 정보 지움`).toMatchObject({ kplant_reviewed_by: 0, kplant_reviewed_at: '' });
  }
  expect((await internal(dateOnly.rev)).post_mime_type, '날짜만 → 예약 유지').toBe('future-revision');

  // 예약 시각을 넘긴 뒤: 쿠키 없는 공개 페이지 로드(워드프레스가 wp-cron 을 띄운다 — 실측 경로) → 쿠키 없는 wp-cron 반복.
  while (Date.now() < due + 10_000) await new Promise((resolve) => setTimeout(resolve, 2000));
  const anon = await playwrightRequest.newContext({ baseURL, storageState: { cookies: [], origins: [] } });
  try {
    for (let i = 0; i < 3; i++) {
      for (const x of [body, rank, restMeta, dateOnly]) expect((await anon.get(`${x.link}?kplant_nc=${Date.now()}`)).status()).toBe(200);
      await new Promise((resolve) => setTimeout(resolve, 2000));
    }
    const live = async (x: { link: string }, now = kst('2026-11-26')) => ldView(baseURL!, x.link, now);
    await cronUntil(baseURL!, kst('2026-11-26'), async () => textOf((await live(dateOnly)).html).includes(`직원 제출본 date-only ${RUN}`));
    await cronUntil(baseURL!, kst('2026-11-26'), async () => Date.now() > due + 30_000);

    for (const [label, x] of [['본문', body], ['Rank Math', rank], ['REST 메타', restMeta]] as const) {
      const v = await live(x);
      expect(v.status).toBe(200);
      expect(v.html.includes('UNAPPROVED'), `${label} · 공개 화면에 원장이 승인하지 않은 내용 없음`).toBe(false);
      expect(textOf(v.html), `${label} · 게시본 본문 그대로`).toContain(`T6 본문 fix3-`);
      expect(v.title, `${label} · <title> 그대로`).toContain('원장 게시 제목');
      const page = one(v.graph, 'MedicalWebPage');
      expect(page.lastReviewed, `${label} · 검토일 = 이전 게시본 것(11-17)`).toBe('2026-11-17');
      expect(page.reviewedBy).toEqual({ '@type': 'Person', name: directorUser.name });
      expect(await pageMeta(admin, x.id), `${label} · 게시본 검토 메타 그대로`).toMatchObject({ kplant_reviewed_by: directorUser.id, kplant_reviewed_at: '2026-11-17' });
      expect((await internal(x.rev)).post_mime_type, `${label} · 수정안은 제출 상태로 남음(반영 안 됨)`).toBe('pending-revision');
    }
    const d = await live(dateOnly);
    expect(textOf(d.html), '날짜만 바꾼 수정안 — 반영').toContain(`직원 제출본 date-only ${RUN}`);
    expect(one(d.graph, 'MedicalWebPage').lastReviewed, '검토일 = 승인일(반영일 아님)').toBe('2026-11-19');
    expect(await pageMeta(admin, dateOnly.id)).toMatchObject({ kplant_reviewed_by: directorUser.id, kplant_reviewed_at: '2026-11-19' });

    // ③ 원장이 관리자 수정을 확인하고 다시 예약 승인(11-21) → 반영 → 검토일 11-21.
    const resched = await restPost(director, `/wp/v2/pages/${body.rev}`, { date_gmt: gmtIn(75) });
    expect(resched.status, '원장 · 수정안 예약 시각 다시 정함').toBe(200);
    const approveNonce = await adminNonce(director, `approve-post_${body.id}|${body.rev}`);
    const approve = await director.ctx.get(`/wp-admin/admin.php?page=rvy-revisions&revision=${body.rev}&action=approve&_wpnonce=${approveNonce}`, {
      maxRedirects: 0,
      headers: { 'X-Kplant-Now': kst('2026-11-21') },
    });
    expect(approve.status(), '원장 · 다시 승인').toBe(302);
    expect((await internal(body.rev)).post_mime_type, '다시 예약 승인').toBe('future-revision');
    await cronUntil(baseURL!, kst('2026-11-27'), async () => textOf((await live(body, kst('2026-11-27'))).html).includes(`UNAPPROVED-admin ${RUN}`));
    const v = await live(body, kst('2026-11-27'));
    expect(one(v.graph, 'MedicalWebPage').lastReviewed, '검토일 = 다시 승인한 날(반영일 11-27 아님)').toBe('2026-11-21');
    expect(v.badge).toBe(`의학적 검토: ${directorUser.name} · 기준일 2026.11.01`);
    expect(await pageMeta(admin, body.id)).toMatchObject({ kplant_reviewed_by: directorUser.id, kplant_reviewed_at: '2026-11-21' });

    // 관리자가 승인 취소된 수정안(Rank Math 제목)을 원장 없이 바로 승인 → 반영되지만 원장 검토 표시는 붙지 않는다
    // (취소 때 수정안 검토 정보를 0·'' 으로 덮어 PublishPress 메타 복사로 게시본도 비워짐 — M1 과 같은 "관리자 게시 = 검토 기록 없음").
    const adminApprove = await adminNonce(admin, `approve-post_${rank.id}|${rank.rev}`);
    const approvedByAdmin = await admin.ctx.get(`/wp-admin/admin.php?page=rvy-revisions&revision=${rank.rev}&action=approve&_wpnonce=${adminApprove}`, {
      maxRedirects: 0,
      headers: { 'X-Kplant-Now': kst('2026-11-28') },
    });
    expect(approvedByAdmin.status(), '관리자 · 바로 승인').toBe(302);
    const byAdmin = await live(rank, kst('2026-11-28'));
    expect(byAdmin.title, '관리자 승인 — 반영').toContain(`UNAPPROVED admin 제목 ${RUN}`);
    expect(one(byAdmin.graph, 'MedicalWebPage').reviewedBy, '원장 검토 표시 없음').toBeUndefined();
    expect(byAdmin.badge, '검토 배지 없음').toBeNull();
    expect(await pageMeta(admin, rank.id)).toMatchObject({ kplant_reviewed_by: 0, kplant_reviewed_at: '' });
  } finally {
    await anon.dispose();
  }
});

test('수정 3 M2 — 관리자가 GET 으로 받은 미저장 기본값(kplant_sources·kplant_physician·kplant_terms·rank_math_description)을 그대로 POST → 예약 유지 · 지금 게시 때 원장 승인으로 기록', async () => {
  for (const key of ['kplant_sources', 'kplant_physician', 'kplant_terms', 'rank_math_description']) {
    const created = await restPost(at(director, kst('2026-11-18')), '/wp/v2/pages', { title: `T6 수정3 M2 ${key} ${RUN}`, status: 'future', date_gmt: gmtIn(3600), meta: { kplant_data_asof: '2026-11-01' } });
    expect(created.status).toBe(201);
    const id = created.body.id as number;
    const shown = (await pageMeta(admin, id))[key];
    expect(shown, `${key} · 미저장 기본값`).toEqual(key === 'rank_math_description' ? '' : []);
    const resent = await restPost(at(admin, kst('2026-11-20')), `/wp/v2/pages/${id}`, { meta: { [key]: shown } });
    expect(resent.status).toBe(200);
    expect(resent.body.status, `${key} · 빈 기본값 재전송 → 예약 유지`).toBe('future');
    const now = await restPost(at(admin, kst('2026-11-22')), `/wp/v2/pages/${id}`, { status: 'publish', date_gmt: gmtIn(0) });
    expect(now.body.status).toBe('publish');
    expect(now.body.meta, `${key} · 원장 승인 유지(검토일 = 예약한 날)`).toMatchObject({ kplant_reviewed_by: directorUser.id, kplant_reviewed_at: '2026-11-18' });
  }
});

// ─────────────────────────────────────────────────────────────────────────────
// 원장 검토 기록은 원장이 승인한 내용에만(Task 6 수정 4)
// ① PublishPress 수정안을 원장 아닌 계정이 승인·반영 → 게시본 검토 0·''(배지·reviewedBy·lastReviewed 없음), 원장 승인 = 원장·오늘
//    예약 수정안의 쿠키 없는 cron 반영은 수정 1·3 승인 기록 경로(원장 예약 승인 = 원장·승인일, 관리자 예약 승인 = 0·'')
// ② 원장 아닌 계정이 게시된 페이지의 검토 대상을 직접 바꾸면 게시 그대로 · 검토 0·'' / 검토 대상 밖·빈 기본값 재전송은 유지
// ③ 원장이 다시 저장하면 원장·오늘
// ─────────────────────────────────────────────────────────────────────────────

const BADGE = '<!-- wp:kplant/review-badge /-->';

/** 승인자(원장·관리자)가 PublishPress 실제 승인 처리기로 수정안을 승인한다 — X-Kplant-Now = 승인하는 날. */
async function approveAs(approver: Actor, id: number, rev: number, approveNow: string, label: string) {
  const nonce = await adminNonce(approver, `approve-post_${id}|${rev}`);
  const r = await approver.ctx.get(`/wp-admin/admin.php?page=rvy-revisions&revision=${rev}&action=approve&_wpnonce=${nonce}`, {
    maxRedirects: 0,
    headers: { 'X-Kplant-Now': approveNow },
  });
  expect(r.status(), `${label} · PublishPress 승인`).toBe(302);
}

async function submitRevision(id: number, rev: number, label: string) {
  const nonce = await adminNonce(staff, `submit-post_${id}|${rev}`);
  const r = await staff.ctx.get(`/wp-admin/admin.php?page=rvy-revisions&revision=${rev}&action=submit&_wpnonce=${nonce}`, { maxRedirects: 0 });
  expect(r.status(), `${label} · 직원 승인 요청`).toBe(302);
}

/** 공개 화면에 원장 검토 표시(배지·MedicalWebPage reviewedBy·lastReviewed)가 없고 메타도 0·''. */
async function expectNoReview(baseURL: string, x: { id: number; link: string }, now: string, label: string): Promise<LdView> {
  const v = await ldView(baseURL, x.link, now);
  expect(v.status, `${label} · 공개`).toBe(200);
  expect(v.badge, `${label} · 검토 배지 없음`).toBeNull();
  const page = one(v.graph, 'MedicalWebPage');
  expect(page.reviewedBy, `${label} · JSON-LD reviewedBy 없음`).toBeUndefined();
  expect(page.lastReviewed, `${label} · JSON-LD lastReviewed 없음`).toBeUndefined();
  expect(await pageMeta(admin, x.id), `${label} · 검토 메타 0·''`).toMatchObject({ kplant_reviewed_by: 0, kplant_reviewed_at: '' });
  return v;
}

test("수정 4 ① ② — 직원 제출 수정안을 관리자가 원장 없이 바로 승인 → 공개 HTML 새 내용, 검토 배지·JSON-LD reviewedBy·lastReviewed 없음, 메타 0·'' / 원장이 같은 흐름으로 승인 → 원장·오늘", async ({ baseURL }) => {
  test.setTimeout(300_000);
  for (const [who, approver] of [['admin', admin], ['director1', director]] as const) {
    const OLD = sources(`수정4승인이전${who}`);
    const NEW = sources(`수정4승인새값${who}`);
    const x = await medicalPage(`fix4-approve-${who}`, { kplant_data_asof: '2026-11-01', kplant_sources: OLD });
    const v0 = await ldView(baseURL!, x.link);
    expect(one(v0.graph, 'MedicalWebPage').lastReviewed, `${who} · 시작 — 원장 검토 11-17`).toBe('2026-11-17');
    expect(v0.badge, `${who} · 시작 — 배지`).toBe(`의학적 검토: ${directorUser.name} · 기준일 2026.11.01`);

    const rev = await revise(staff, x.id);
    const edit = await restPost(staff, `/wp/v2/pages/${rev}`, { content: `${BADGE}\n\n${paragraph(`수정4 ${who} 승인 본문 ${RUN}`)}`, meta: { kplant_sources: NEW } });
    expect(edit.status, `${who} · 직원 수정안 본문·출처`).toBe(200);
    expect((await pageMeta(admin, rev)), `${who} · 수정안은 게시본 검토 값을 복사해 가진다`).toMatchObject({ kplant_reviewed_by: directorUser.id, kplant_reviewed_at: '2026-11-17' });
    await submitRevision(x.id, rev, who);
    await approveAs(approver, x.id, rev, kst('2026-11-20'), who);

    expect((await restGet(admin, `/wp/v2/pages/${x.id}?context=edit`)).body.status, `${who} · 게시 그대로`).toBe('publish');
    if (who === 'admin') {
      const v = await expectNoReview(baseURL!, x, kst('2026-11-20'), '관리자 바로 승인');
      expect(textOf(v.html), '관리자 승인 — 새 본문 공개').toContain(`수정4 admin 승인 본문 ${RUN}`);
      expect(one(v.graph, 'MedicalWebPage').citation.map((c: Node) => c.name), '관리자 승인 — 새 출처').toEqual([NEW[0].title]);
    } else {
      const v = await ldView(baseURL!, x.link, kst('2026-11-20'));
      expect(textOf(v.html)).toContain(`수정4 director1 승인 본문 ${RUN}`);
      const page = one(v.graph, 'MedicalWebPage');
      expect(page.reviewedBy, '원장 승인 — reviewedBy').toEqual({ '@type': 'Person', name: directorUser.name });
      expect(page.lastReviewed, '원장 승인 — 검토일 = 승인일').toBe('2026-11-20');
      expect(v.badge).toBe(`의학적 검토: ${directorUser.name} · 기준일 2026.11.01`);
      expect(await pageMeta(admin, x.id)).toMatchObject({ kplant_reviewed_by: directorUser.id, kplant_reviewed_at: '2026-11-20' });
    }
  }
});

test("수정 4 ② — 관리자가 게시된 페이지의 본문(REST)·REST 메타·Rank Math updateMeta 를 직접 고침 → 게시 그대로, 검토 기록 0·'', 공개 화면 배지·reviewedBy·lastReviewed 없음", async ({ baseURL }) => {
  const body = await medicalPage('fix4-direct-body', { kplant_data_asof: '2026-11-01' });
  const meta = await medicalPage('fix4-direct-meta', { kplant_data_asof: '2026-11-01', kplant_sources: sources('수정4직접이전') });
  const rank = await medicalPage('fix4-direct-rank', { kplant_data_asof: '2026-11-01', rank_math_title: `수정4 원장 제목 ${RUN}` });
  for (const x of [body, meta, rank]) expect(await pageMeta(admin, x.id), '시작 — 원장 검토 11-17').toMatchObject({ kplant_reviewed_by: directorUser.id, kplant_reviewed_at: '2026-11-17' });

  const r1 = await restPost(at(admin, kst('2026-11-20')), `/wp/v2/pages/${body.id}`, { content: `${BADGE}\n\n${paragraph(`수정4 관리자 직접 본문 ${RUN}`)}` });
  expect(r1.status, `관리자 · REST 본문 ${JSON.stringify(r1.body?.message ?? '')}`).toBe(200);
  expect(r1.body.status, 'REST 본문 — 게시 그대로').toBe('publish');
  expect(r1.body.meta, 'REST 응답(편집기)도 0·\'\'').toMatchObject({ kplant_reviewed_by: 0, kplant_reviewed_at: '' });
  const r2 = await restPost(at(admin, kst('2026-11-20')), `/wp/v2/pages/${meta.id}`, { meta: { kplant_sources: sources('수정4직접새값') } });
  expect(r2.status).toBe(200);
  expect(r2.body.status, 'REST 메타 — 게시 그대로').toBe('publish');
  const r3 = await restPost(at(admin, kst('2026-11-20')), '/rankmath/v1/updateMeta', { objectType: 'post', objectID: rank.id, meta: { rank_math_title: `수정4 관리자 제목 ${RUN}` } });
  expect(r3.status, `관리자 · Rank Math updateMeta ${JSON.stringify(r3.body)}`).toBe(200);
  expect((await restGet(admin, `/wp/v2/pages/${rank.id}?context=edit`)).body.status, 'Rank Math — 게시 그대로').toBe('publish');

  const v1 = await expectNoReview(baseURL!, body, kst('2026-11-20'), 'REST 본문');
  expect(textOf(v1.html)).toContain(`수정4 관리자 직접 본문 ${RUN}`);
  const v2 = await expectNoReview(baseURL!, meta, kst('2026-11-20'), 'REST 메타');
  expect(one(v2.graph, 'MedicalWebPage').citation.map((c: Node) => c.name)).toEqual([sources('수정4직접새값')[0].title]);
  const v3 = await expectNoReview(baseURL!, rank, kst('2026-11-20'), 'Rank Math updateMeta');
  expect(v3.title).toBe(`수정4 관리자 제목 ${RUN}`);
});

test("수정 4 ② ③ — 관리자가 슬러그·메뉴 순서만 바꾸거나 GET 으로 받은 미저장 빈 기본값을 그대로 다시 보내면 검토 기록·배지 유지 / 그 뒤 원장이 다시 저장 → 원장·오늘", async ({ baseURL }) => {
  const x = await medicalPage('fix4-keep', { kplant_data_asof: '2026-11-01', kplant_sources: sources('수정4유지') });
  const kept = { kplant_reviewed_by: directorUser.id, kplant_reviewed_at: '2026-11-17' };
  const r1 = await restPost(at(admin, kst('2026-11-20')), `/wp/v2/pages/${x.id}`, { slug: `t6-fix4-keep-moved-${RUN}`.toLowerCase(), menu_order: 5 });
  expect(r1.status).toBe(200);
  expect(r1.body.meta, '슬러그·메뉴 순서 — 유지').toMatchObject(kept);
  const shown = await pageMeta(admin, x.id);
  for (const key of ['kplant_physician', 'kplant_terms', 'rank_math_description']) {
    expect(shown[key], `${key} · 미저장 기본값`).toEqual(key === 'rank_math_description' ? '' : []);
    const r = await restPost(at(admin, kst('2026-11-20')), `/wp/v2/pages/${x.id}`, { meta: { [key]: shown[key] } });
    expect(r.status).toBe(200);
    expect(r.body.status).toBe('publish');
    expect(r.body.meta, `${key} · 빈 기본값 재전송 — 유지`).toMatchObject(kept);
  }
  const link = r1.body.link as string;
  const v = await ldView(baseURL!, link, kst('2026-11-20'));
  expect(one(v.graph, 'MedicalWebPage').lastReviewed, '공개 — 검토일 그대로').toBe('2026-11-17');
  expect(v.badge).toBe(`의학적 검토: ${directorUser.name} · 기준일 2026.11.01`);

  const r2 = await restPost(at(admin, kst('2026-11-20')), `/wp/v2/pages/${x.id}`, { meta: { kplant_terms: [{ term: `용어 ${RUN}`, description: '관리자 설명' }] } });
  expect(r2.body.meta, '대조 — 실제 값이면 0·\'\'').toMatchObject({ kplant_reviewed_by: 0, kplant_reviewed_at: '' });
  const r3 = await restPost(at(director, kst('2026-11-21')), `/wp/v2/pages/${x.id}`, { content: `${BADGE}\n\n${paragraph(`수정4 원장 확인 본문 ${RUN}`)}` });
  expect(r3.status).toBe(200);
  expect(r3.body.meta, '원장이 다시 저장 — 원장·오늘').toMatchObject({ kplant_reviewed_by: directorUser.id, kplant_reviewed_at: '2026-11-21' });
  const after = await ldView(baseURL!, link, kst('2026-11-21'));
  expect(one(after.graph, 'MedicalWebPage').lastReviewed).toBe('2026-11-21');
});

test("수정 4 ① ⑤ — 예약 수정안(직원이 게시본에 없던 용어를 더함): 원장 예약 승인 → 쿠키 없는 wp-cron 반영 → 원장·승인일(수정 3 회귀) / 관리자 예약 승인 → 반영 → 검토 배지·reviewedBy·lastReviewed 없음, 메타 0·''", async ({ baseURL }) => {
  test.setTimeout(600_000);
  const due = Date.now() + 150_000;
  const made: Record<string, { id: number; link: string; rev: number }> = {};
  for (const [who, approver] of [['director1', director], ['admin', admin]] as const) {
    const x = await medicalPage(`fix4-sched-${who}`, { kplant_data_asof: '2026-11-01', kplant_sources: sources(`수정4예약${who}`) });
    const rev = await revise(staff, x.id);
    const edit = await restPost(staff, `/wp/v2/pages/${rev}`, {
      content: `${BADGE}\n\n${paragraph(`수정4 예약 본문 ${who} ${RUN}`)}`,
      meta: { kplant_terms: [{ term: `수정4 용어 ${who} ${RUN}`, description: '직원이 수정안에 더한 용어' }] },
      date_gmt: isoAt(due),
    });
    expect(edit.status, `${who} · 직원 수정안 본문·용어·예약 시각`).toBe(200);
    await submitRevision(x.id, rev, who);
    await approveAs(approver, x.id, rev, kst('2026-11-19'), who);
    expect((await internal(rev)).post_mime_type, `${who} · 예약 승인`).toBe('future-revision');
    made[who] = { ...x, rev };
  }
  expect(await pageMeta(admin, made.admin.rev), '관리자 예약 승인 — 수정안 검토 정보 0·\'\'').toMatchObject({ kplant_reviewed_by: 0, kplant_reviewed_at: '' });
  expect(await pageMeta(admin, made.director1.rev), '원장 예약 승인 — 원장·승인일').toMatchObject({ kplant_reviewed_by: directorUser.id, kplant_reviewed_at: '2026-11-19' });
  expect(Date.now(), '예약 시각 전에 준비 끝').toBeLessThan(due - 20_000);

  const applied = async (who: string) => textOf((await ldView(baseURL!, made[who].link, kst('2026-11-26'))).html).includes(`수정4 예약 본문 ${who} ${RUN}`);
  await cronUntil(baseURL!, kst('2026-11-26'), async () => (await applied('director1')) && (await applied('admin')), 360_000);

  const d = await ldView(baseURL!, made.director1.link, kst('2026-11-26'));
  const dp = one(d.graph, 'MedicalWebPage');
  expect(dp.reviewedBy, '원장 예약 승인 → 반영 — reviewedBy').toEqual({ '@type': 'Person', name: directorUser.name });
  expect(dp.lastReviewed, '원장 예약 승인 → 반영 — 검토일 = 승인일(반영일 11-26 아님)').toBe('2026-11-19');
  expect(d.badge).toBe(`의학적 검토: ${directorUser.name} · 기준일 2026.11.01`);
  expect(await pageMeta(admin, made.director1.id)).toMatchObject({ kplant_reviewed_by: directorUser.id, kplant_reviewed_at: '2026-11-19' });
  expect((await pageMeta(admin, made.director1.id)).kplant_terms, '수정안 용어 반영').toEqual([{ term: `수정4 용어 director1 ${RUN}`, description: '직원이 수정안에 더한 용어' }]);

  await expectNoReview(baseURL!, made.admin, kst('2026-11-26'), '관리자 예약 승인 → 반영');
});

// ─────────────────────────────────────────────────────────────────────────────
// 반영 내용 = 승인 내용 · 동기화 패턴·첨부 · 사용자 정의 스키마(Task 6 수정 5)
// F1 반영(즉시·예약) 때 게시본 검토 메타 = 수정안 값(수정안에 없는 키 삭제), 공개 내용 = 승인 내용일 때만 원장 기록
// F2 ① 직원·봇 동기화 패턴 만들기·고치기·지우기 403 ② 관리자가 패턴을 고치면 그 패턴을 쓰는 페이지 검토 0·'' ③ 같은 종류(첨부·테마 원천)
// F3 고정 페이지 JSON-LD 는 우리 Graph 만 — Rank Math 사용자 정의 스키마는 출력에서 뺀다
// ─────────────────────────────────────────────────────────────────────────────

const PNG = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', 'base64');

async function upload(a: Actor, name: string): Promise<{ id: number; url: string }> {
  const r = await a.ctx.post('/wp-json/wp/v2/media', {
    headers: { ...a.headers, 'Content-Disposition': `attachment; filename=${name}.png`, 'Content-Type': 'image/png' },
    data: PNG,
  });
  const text = await r.text();
  expect(r.status(), `${a.login} · 첨부 올리기 ${text.slice(0, 200)}`).toBe(201);
  const body = JSON.parse(text);
  return { id: body.id as number, url: body.source_url as string };
}

/**
 * 그 첨부의 ImageObject caption(서로 다른 값만) — url/contentUrl 에 그 첨부 파일 이름이 들어 있는 노드만 본다(아무 ImageObject 가 아니라 해당 첨부를
 * 식별 — Task 7 수정 1 R07). 노드가 없으면 실패.
 */
function captionsOf(graph: Node[], img: { url: string }): unknown[] {
  const file = decodeURIComponent(new URL(img.url).pathname.split('/').pop()!);
  const nodes = byType(graph, 'ImageObject').filter((n) => [n.url, n.contentUrl].some((u) => typeof u === 'string' && decodeURIComponent(u).includes(file)));
  expect(nodes.length, `첨부 ${file} 의 ImageObject ${JSON.stringify(byType(graph, 'ImageObject'))}`).toBeGreaterThan(0);
  return [...new Set(nodes.map((n) => n.caption))];
}

test("수정 5 F1 — Codex 재현: 원장 게시본에 kplant_sources·rank_math_description 없음 → 직원 본문 수정안 → 원장 11-19 예약 승인 → 관리자가 게시본에 두 키(미검토 값) 추가 → 쿠키 없는 wp-cron 반영 → 공개 HTML·JSON-LD·메타 설명에 미검토 값 없음, 두 키 = 수정안대로 빈 값, 원장·승인일 배지 / 원장 바로 승인(즉시 반영)도 같음 — 원장·승인일", async ({ baseURL }) => {
  test.setTimeout(600_000);
  const due = Date.now() + 150_000;
  const UNREVIEWED = [{ title: `UNREVIEWED 출처 ${RUN}`, url: `https://example.org/unreviewed-${RUN}`, accessed: '' }];
  const sched = await medicalPage('fix5-f1-sched', { kplant_data_asof: '2026-11-01' });
  const now = await medicalPage('fix5-f1-now', { kplant_data_asof: '2026-11-01' });
  for (const x of [sched, now]) {
    const m = await pageMeta(admin, x.id);
    expect([m.kplant_sources, m.rank_math_description], '원장 게시본 — 두 키 없음(빈 기본값)').toEqual([[], '']);
  }

  const revS = await revise(staff, sched.id);
  const editS = await restPost(staff, `/wp/v2/pages/${revS}`, { content: `${BADGE}\n\n${paragraph(`수정5 예약 본문 ${RUN}`)}`, date_gmt: isoAt(due) });
  expect(editS.status, '직원 · 예약 수정안 본문').toBe(200);
  await submitRevision(sched.id, revS, '예약');
  await approveAs(director, sched.id, revS, kst('2026-11-19'), '원장 예약 승인');
  expect((await internal(revS)).post_mime_type, '원장 예약 승인').toBe('future-revision');

  const revN = await revise(staff, now.id);
  const editN = await restPost(staff, `/wp/v2/pages/${revN}`, { content: `${BADGE}\n\n${paragraph(`수정5 즉시 본문 ${RUN}`)}` });
  expect(editN.status, '직원 · 즉시 수정안 본문').toBe(200);
  await submitRevision(now.id, revN, '즉시');

  for (const x of [sched, now]) {
    const r = await restPost(at(admin, kst('2026-11-20')), `/wp/v2/pages/${x.id}`, { meta: { kplant_sources: UNREVIEWED, rank_math_description: `UNREVIEWED 설명 ${RUN}` } });
    expect(r.status, '관리자 · 게시본에 미검토 두 키').toBe(200);
    const v = await ldView(baseURL!, x.link, kst('2026-11-20'));
    // JSON-LD 는 한글을 \uXXXX 로 내보내므로 펼친 그래프로 본다.
    expect(one(v.graph, 'MedicalWebPage').citation?.map((c: Node) => c.name), '관리자 추가 직후 — 미검토 출처 공개(수정 4 ②: 검토 표시 없음)').toEqual([UNREVIEWED[0].title]);
    expect(v.badge, '관리자 추가 직후 — 배지 없음').toBeNull();
  }
  await approveAs(director, now.id, revN, kst('2026-11-21'), '원장 바로 승인');
  expect(Date.now(), '예약 시각 전에 준비 끝').toBeLessThan(due - 20_000);

  const applied = async () => textOf((await ldView(baseURL!, sched.link, kst('2026-11-25'))).html).includes(`수정5 예약 본문 ${RUN}`);
  await cronUntil(baseURL!, kst('2026-11-25'), applied, 360_000);

  for (const [x, label, day, body] of [
    [sched, '예약 반영', '2026-11-19', `수정5 예약 본문 ${RUN}`],
    [now, '즉시 반영', '2026-11-21', `수정5 즉시 본문 ${RUN}`],
  ] as const) {
    const v = await ldView(baseURL!, x.link, kst('2026-11-25'));
    expect(textOf(v.html), `${label} · 새 본문`).toContain(body);
    expect(v.html.includes('UNREVIEWED'), `${label} · 공개 HTML(JSON-LD·메타 설명 포함)에 미검토 값 없음`).toBe(false);
    const page = one(v.graph, 'MedicalWebPage');
    expect(page.citation, `${label} · JSON-LD citation 없음`).toBeUndefined();
    expect(page.reviewedBy, `${label} · reviewedBy`).toEqual({ '@type': 'Person', name: directorUser.name });
    expect(page.lastReviewed, `${label} · 검토일 = 승인일`).toBe(day);
    expect(v.badge, `${label} · 배지`).toBe(`의학적 검토: ${directorUser.name} · 기준일 2026.11.01`);
    const m = await pageMeta(admin, x.id);
    expect([m.kplant_sources, m.rank_math_description], `${label} · 두 키 = 수정안대로 빈 값`).toEqual([[], '']);
    expect(m, `${label} · 검토 메타`).toMatchObject({ kplant_reviewed_by: directorUser.id, kplant_reviewed_at: day });
  }
});

test("수정 5 F2 ① ② — 동기화 패턴: staff1·seedbot·columnbot 은 만들기·고치기·지우기 403(공개 HTML·배지 그대로) / 관리자가 원장 승인 페이지가 쓰는 패턴을 고치면 공개 HTML 새 패턴 · 검토 배지·reviewedBy·lastReviewed 없음, 메타 0·'', 게시 그대로", async ({ baseURL }) => {
  test.setTimeout(180_000);
  const seed = await login(baseURL!, 'seedbot');
  const bot = await login(baseURL!, 'columnbot');
  const created = await restPost(admin, '/wp/v2/blocks', { title: `수정5 패턴 ${RUN}`, content: paragraph(`수정5 원장 확인 패턴 ${RUN}`), status: 'publish' });
  expect(created.status, `관리자 · 패턴 만들기 ${JSON.stringify(created.body?.message ?? '')}`).toBe(201);
  const block = created.body.id as number;
  const x = await medicalPage('fix5-pattern', { kplant_data_asof: '2026-11-01' }, NOW, `\n\n<!-- wp:block {"ref":${block}} /-->`);
  const v0 = await ldView(baseURL!, x.link);
  expect(textOf(v0.html), '시작 — 패턴이 공개 화면에').toContain(`수정5 원장 확인 패턴 ${RUN}`);
  expect(v0.badge).toBe(`의학적 검토: ${directorUser.name} · 기준일 2026.11.01`);

  for (const [who, a] of [['staff1', staff], ['seedbot', seed], ['columnbot', bot]] as const) {
    const c = await restPost(a, '/wp/v2/blocks', { title: `직원 패턴 ${who} ${RUN}`, content: paragraph(`UNREVIEWED 새 패턴 ${who}`), status: 'publish' });
    expect(c.status, `${who} · 패턴 만들기`).toBe(403);
    const u = await restPost(a, `/wp/v2/blocks/${block}`, { content: paragraph(`UNREVIEWED ${who} 패턴 ${RUN}`) });
    expect(u.status, `${who} · 패턴 고치기`).toBe(403);
    const d = await restDelete(a, `/wp/v2/blocks/${block}?force=true`);
    expect(d.status, `${who} · 패턴 지우기`).toBe(403);
  }
  const v1 = await ldView(baseURL!, x.link);
  expect(v1.html.includes('UNREVIEWED'), '직원·봇 시도 뒤 — 공개 HTML 그대로').toBe(false);
  expect(textOf(v1.html)).toContain(`수정5 원장 확인 패턴 ${RUN}`);
  expect(v1.badge, '배지 그대로').toBe(`의학적 검토: ${directorUser.name} · 기준일 2026.11.01`);
  expect(one(v1.graph, 'MedicalWebPage').lastReviewed).toBe('2026-11-17');

  const r = await restPost(at(admin, kst('2026-11-20')), `/wp/v2/blocks/${block}`, { content: paragraph(`수정5 관리자 패턴 ${RUN}`) });
  expect(r.status, '관리자 · 패턴 고치기').toBe(200);
  const v2 = await expectNoReview(baseURL!, x, kst('2026-11-20'), '관리자 패턴 수정');
  expect(textOf(v2.html), '새 패턴 공개').toContain(`수정5 관리자 패턴 ${RUN}`);
  expect((await restGet(admin, `/wp/v2/pages/${x.id}?context=edit`)).body.status, '게시 그대로').toBe('publish');
});

test('수정 5 F3 — 관리자가 rankmath/v1/updateSchemas 로 사용자 정의 스키마(Article headline·FAQPage·VideoObject)를 넣어도 공개 ld+json 1개, 미검토 headline·질문·영상 없음(og:video 없음), Dentist·MedicalWebPage(검토 표시)·BreadcrumbList 그대로', async ({ baseURL }) => {
  const x = await medicalPage('fix5-schema', { kplant_data_asof: '2026-11-01', kplant_sources: sources('수정5스키마') });
  const r = await restPost(admin, '/rankmath/v1/updateSchemas', {
    objectType: 'post',
    objectID: x.id,
    schemas: {
      'new-1': { '@type': 'Article', headline: `UNREVIEWED headline ${RUN}`, description: `UNREVIEWED description ${RUN}` },
      'new-2': { '@type': 'FAQPage', mainEntity: [{ '@type': 'Question', name: `UNREVIEWED 질문 ${RUN}`, acceptedAnswer: { '@type': 'Answer', text: 'UNREVIEWED 답' } }] },
      'new-3': { '@type': 'VideoObject', name: `UNREVIEWED 영상 ${RUN}`, description: 'UNREVIEWED', contentUrl: `https://example.org/unreviewed-${RUN}.mp4`, uploadDate: '2026-11-01' },
    },
  });
  expect(r.status, `관리자 · updateSchemas ${JSON.stringify(r.body).slice(0, 300)}`).toBe(200);
  expect(Object.keys(r.body).sort(), '사용자 정의 스키마 3개 저장(새 메타 ID)').toEqual(['new-1', 'new-2', 'new-3']);
  expect(Object.values(r.body).every((id) => Number(id) > 0), `메타 ID ${JSON.stringify(r.body)}`).toBe(true);

  const v = await ldView(baseURL!, x.link);
  expect(v.status).toBe(200);
  expect(v.scripts, 'application/ld+json 1개').toBe(1);
  expect(v.html.includes('UNREVIEWED'), '공개 HTML(JSON-LD·Open Graph)에 미검토 값 없음').toBe(false);
  expect(v.html, 'og:video 없음').not.toMatch(/property="og:video"/);
  expect(byType(v.graph, 'VideoObject'), 'VideoObject 노드 없음').toHaveLength(0);
  one(v.graph, 'Dentist');
  one(v.graph, 'BreadcrumbList');
  const page = one(v.graph, 'MedicalWebPage');
  expect(types(page), 'FAQPage 합침 없음').not.toContain('FAQPage');
  expect(page.mainEntity, '미검토 FAQ mainEntity 없음').toBeUndefined();
  expect(page.reviewedBy, '검토 표시 그대로(공개 내용 = 원장 검토 내용)').toEqual({ '@type': 'Person', name: directorUser.name });
  expect(page.lastReviewed).toBe('2026-11-17');
  expect(page.citation.map((c: Node) => c.name)).toEqual([sources('수정5스키마')[0].title]);
  expect(v.graph.filter((n) => ORG_TYPES.some((t) => types(n).includes(t))), '병원 노드 1개').toHaveLength(1);
});

test('수정 5 F2 ③ — 같은 종류 조사: staff1·seedbot 은 원장 승인 페이지의 대표 이미지 첨부 대체 글을 못 고치고 못 지움(403 — 공개 alt·JSON-LD ImageObject 그대로, 파일 그대로) / 탐색·템플릿 파트·템플릿·메뉴·사이트 설정·원장 프로필은 원래 403', async ({ baseURL }) => {
  test.setTimeout(180_000);
  const seed = await login(baseURL!, 'seedbot');
  const img = await upload(staff, `t6-fix5-${RUN}`);
  const alt = `원장 확인 대체 글 ${RUN}`;
  expect((await restPost(staff, `/wp/v2/media/${img.id}`, { alt_text: alt })).status, '쓰이기 전 — 올린 직원이 대체 글').toBe(200);
  const x = await medicalPage('fix5-media', { kplant_data_asof: '2026-11-01' });
  const set = await restPost(at(director, NOW), `/wp/v2/pages/${x.id}`, { featured_media: img.id });
  expect(set.status, '원장 · 대표 이미지').toBe(200);
  const v0 = await ldView(baseURL!, x.link);
  // Task 7: kplant 고정 페이지 템플릿은 대표 이미지를 그리지 않는다(설계서 §5 T2 순서에 없음) → 공개 alt 는 테마와 무관한 JSON-LD ImageObject.caption(Rank Math = 첨부 대체 글)으로 본다.
  expect(captionsOf(v0.graph, img), '시작 — 대표 이미지 alt(그 첨부의 ImageObject)').toEqual([alt]);

  for (const [who, a] of [['staff1', staff], ['seedbot', seed]] as const) {
    const u = await restPost(a, `/wp/v2/media/${img.id}`, { alt_text: `UNREVIEWED alt ${who}`, caption: `UNREVIEWED caption ${who}`, title: `UNREVIEWED title ${who}` });
    expect(u.status, `${who} · 쓰이는 첨부 고치기`).toBe(403);
    const d = await restDelete(a, `/wp/v2/media/${img.id}?force=true`);
    expect(d.status, `${who} · 쓰이는 첨부 지우기`).toBe(403);
  }
  const v1 = await ldView(baseURL!, x.link);
  expect(v1.html.includes('UNREVIEWED'), '공개 HTML 그대로').toBe(false);
  expect(captionsOf(v1.graph, img), '그 첨부의 ImageObject caption 그대로').toEqual([alt]);
  expect(v1.badge).toBe(`의학적 검토: ${directorUser.name} · 기준일 2026.11.01`);
  const file = await (await playwrightRequest.newContext({ baseURL })).get(img.url);
  expect(file.status(), '파일 그대로').toBe(200);

  const director1 = (await restGet(director, '/wp/v2/users/me')).body.id as number;
  const sourcesTried: [string, string, unknown][] = [
    ['탐색(wp_navigation) 만들기', '/wp/v2/navigation', { title: `탐색 ${RUN}`, content: '<!-- wp:navigation-link {"label":"x","url":"https://example.org"} /-->', status: 'publish' }],
    ['템플릿 파트 만들기', '/wp/v2/template-parts', { slug: `t6-fix5-${RUN}`, title: 'x', content: paragraph('UNREVIEWED'), area: 'header' }],
    ['머리글 템플릿 파트 고치기', '/wp/v2/template-parts/twentytwentyfive//header', { content: paragraph('UNREVIEWED 머리글') }],
    ['템플릿 만들기', '/wp/v2/templates', { slug: `t6-fix5-${RUN}`, title: 'x', content: paragraph('UNREVIEWED') }],
    ['메뉴 만들기', '/wp/v2/menus', { name: `메뉴 ${RUN}` }],
    ['사이트 제목', '/wp/v2/settings', { title: 'UNREVIEWED 사이트' }],
    ['원장 프로필(배지 이름)', `/wp/v2/users/${director1}`, { name: 'UNREVIEWED 원장' }],
  ];
  for (const [label, path, data] of sourcesTried) {
    for (const [who, a] of [['staff1', staff], ['seedbot', seed]] as const) {
      expect((await restPost(a, path, data)).status, `${who} · ${label}`).toBe(403);
    }
  }
});

// ─────────────────────────────────────────────────────────────────────────────
// 작성자 = 병원 · 관리자 첨부 변경 · 각주 · 스키마 짧은 코드(Task 6 수정 6 — 수정 5 보고 §8 코디네이터 결정)
// ① 고정 페이지 JSON-LD 작성자 = 병원(#clinic), 작성자 Person 없음 → 직원·seedbot 이 프로필을 바꿔도 공개 HTML·JSON-LD 그대로
// ② 관리자가 승인 페이지가 쓰는 첨부의 대체 글을 바꾸면 그 페이지 검토 0·'' ④ ① 각주도 검토 대상 ② 스키마 짧은 코드 출력 없음
// ─────────────────────────────────────────────────────────────────────────────

/** 공개 HTML 비교용 — 요청마다 다른 값만 지운다: 캐시 우회 쿼리, KBoard 스크립트 설정 media_group(요청마다 새 uniqid). */
const stable = (html: string) => html.replace(/kplant_nc=[^"'&\s]*/g, '').replace(/"media_group":"[^"]*"/g, '"media_group":""');

/** 작성자 프로필(Person)이 아닌 노드만 남았는가 — Person 은 의료진(Physician)뿐. */
const authorPersons = (graph: Node[]) => byType(graph, 'Person').filter((n) => !types(n).includes('Physician'));

/**
 * 프로필 화면(profile.php) 저장 — 화면의 폼이 보내는 것과 같은 POST(본인 세션 nonce update-user_{id}). 워드프레스 edit_user()와
 * Rank Math profile_update(연락처 twitter·facebook·추가 프로필 — includes/admin/class-admin.php:66-88)가 처리한다.
 * (헤드리스 브라우저로 버튼을 누르면 Rank Math 사용자 SEO 패널이 붙은 폼 제출이 끝나지 않아 HTTP 로 같은 폼을 보낸다.)
 */
async function saveProfile(a: Actor, fields: Record<string, string>) {
  const form = await (await a.ctx.get('/wp-admin/profile.php')).text();
  const value = (name: string) => {
    const m = form.match(new RegExp(`name="${name}"[^>]*?value="([^"]*)"`));
    expect(m, `${a.login} · 프로필 폼 ${name}`).not.toBeNull();
    return decodeEntities(m![1]);
  };
  const res = await a.ctx.post('/wp-admin/profile.php', {
    form: {
      action: 'update',
      _wpnonce: value('_wpnonce'),
      _wp_http_referer: '/wp-admin/profile.php',
      user_id: value('user_id'),
      email: value('email'),
      nickname: value('nickname'),
      admin_bar_front: '1',
      ...fields,
    },
    maxRedirects: 0,
  });
  expect(res.status(), `${a.login} · 프로필 저장(${(await res.text()).slice(0, 200)})`).toBe(302);
  expect(res.headers()['location'] ?? '', `${a.login} · 프로필 저장 완료`).toContain('updated=1');
}

test('수정 6 ① — staff1·seedbot 이 자기 프로필(이름·소개·웹사이트·twitter·facebook·추가 프로필)을 바꿔도 그들이 작성자인 원장 게시 고정 페이지의 공개 HTML·JSON-LD 그대로: ld+json 1개, Article.author = 병원(#clinic), 작성자 Person 없음, 작성자 Open Graph 태그 없음 / 같은 계정이 작성자인 게시판 밖 글(Rank Math 그대로)에는 바뀐 프로필이 보인다(대조) · 공지 JSON-LD 작성자 = 병원(Task 8 판단 ⑤) · 공지·칼럼 Open Graph·Twitter 작성자 계열에 바뀐 프로필 없음(공지 = 병원, 칼럼 = 원장 — Task 8 수정 1 F2)', async ({ baseURL }) => {
  test.setTimeout(300_000);
  const seed = await login(baseURL!, 'seedbot');
  const seedUser = await me(seed);
  const notices = await categoryId(admin, 'notices');
  const NEW = { staff1: `UNREVIEWED 직원 ${RUN}`, seedbot: `UNREVIEWED 봇 ${RUN}` } as const;
  const made = [] as { who: 'staff1' | 'seedbot'; id: number; link: string }[];
  for (const [who, user] of [['staff1', staffUser], ['seedbot', seedUser]] as const) {
    const x = await medicalPage(`fix6-author-${who}`, { kplant_data_asof: '2026-11-01', kplant_sources: sources(`수정6작성자${who}`) }, NOW, '', user.id);
    expect((await restGet(admin, `/wp/v2/pages/${x.id}?context=edit`)).body.author, `${who} · 작성자`).toBe(user.id);
    made.push({ who, ...x });
  }
  const notice = await restPost(staff, '/wp/v2/posts', { title: `T6 수정6 공지 ${RUN}`, status: 'publish', categories: [notices], content: paragraph(`공지 ${RUN}`) });
  expect(notice.status, `staff1 · 공지 즉시 게시 ${JSON.stringify(notice.body?.message ?? '')}`).toBe(201);
  // 대조 글(Task 8 — 코디네이터 판단 ⑤ 공지 JSON-LD 작성자 = 병원 뒤): 게시판 카테고리(공지·칼럼) 밖의 글은 Rank Math 그대로(Graph::post) → 관리자가
  // staff1 을 작성자로 게시한 미분류 글(직원은 미분류 글 게시 불가 — approval.spec)로 "프로필 변경이 실제로 반영됐다"를 확인한다.
  const plain = await restPost(admin, '/wp/v2/posts', { title: `T6 수정6 대조 글 ${RUN}`, status: 'publish', author: staffUser.id, content: paragraph(`대조 글 ${RUN}`) });
  expect(plain.status, `관리자 · staff1 작성자 미분류 글 게시 ${JSON.stringify(plain.body?.message ?? '')}`).toBe(201);
  // Task 8 수정 1 F2: 작성 계정이 staff1 인 칼럼(관리자가 게시) — 칼럼 작성자 = 원장.
  const column = await restPost(admin, '/wp/v2/posts', { title: `T6 수정6 칼럼 ${RUN}`, status: 'publish', author: staffUser.id, categories: [await categoryId(admin, 'columns')], content: paragraph(`칼럼 ${RUN}`) });
  expect(column.status, `관리자 · staff1 작성자 칼럼 게시 ${JSON.stringify(column.body?.message ?? '')}`).toBe(201);
  // 비교 기준(변경 전)은 준비가 다 끝난 뒤에 잡는다 — 머리글 페이지 목록(테마 탐색 기본값)은 게시된 고정 페이지가 늘면 바뀐다.
  const pages = [] as { who: 'staff1' | 'seedbot'; id: number; link: string; v0: LdView }[];
  for (const x of made) {
    const v0 = await ldView(baseURL!, x.link);
    expect(v0.scripts, `${x.who} · 시작 — ld+json 1개`).toBe(1);
    expect(v0.badge, `${x.who} · 시작 — 원장 검토 배지`).toBe(`의학적 검토: ${directorUser.name} · 기준일 2026.11.01`);
    pages.push({ ...x, v0 });
  }

  try {
    await saveProfile(staff, {
      description: `UNREVIEWED 소개 ${RUN}`,
      url: `https://example.org/unreviewed-staff-${RUN}`,
      twitter: `unreviewed_tw_${RUN}`,
      facebook: `https://facebook.com/unreviewed-${RUN}`,
      additional_profile_urls: `https://example.org/unreviewed-more-${RUN}`,
    });
    expect((await restPost(staff, '/wp/v2/users/me', { name: NEW.staff1 })).status, 'staff1 · 표시 이름').toBe(200);
    const s = await restPost(seed, '/wp/v2/users/me', { name: NEW.seedbot, description: `UNREVIEWED 봇 소개 ${RUN}`, url: `https://example.org/unreviewed-bot-${RUN}` });
    expect(s.status, 'seedbot · 이름·소개·웹사이트').toBe(200);

    // 대조: 같은 계정이 작성자인 게시판 밖 글은 Rank Math 그대로 — 바뀐 프로필이 공개 화면에 나온다(프로필 변경이 실제로 반영됐다).
    const c = await ldView(baseURL!, plain.body.link as string);
    expect(authorPersons(c.graph).map((p) => p.name), '대조 — 게시판 밖 글 작성자 Person = 새 이름').toEqual([NEW.staff1]);
    expect(c.html, '대조 — 게시판 밖 글 twitter:creator = 새 twitter').toContain(`content="@unreviewed_tw_${RUN}"`);
    // 공지(Task 8 판단 ⑤): JSON-LD 작성자 = 병원 — 바뀐 프로필 이름·작성자 Person 없음.
    const n = await ldView(baseURL!, notice.body.link as string);
    const authored = n.graph.filter((x) => x.author !== undefined);
    expect(authored.length, '공지 · 작성자가 있는 노드(글)').toBeGreaterThan(0);
    expect(authored.map((x) => x.author), '공지 · 작성자 = 병원').toEqual(authored.map(() => ({ '@id': one(n.graph, 'Dentist')['@id'] })));
    expect(authorPersons(n.graph), '공지 · 작성자 Person 없음').toEqual([]);
    expect(JSON.stringify(n.graph).includes('UNREVIEWED'), '공지 · JSON-LD 에 바뀐 프로필 값 없음').toBe(false);
    // Task 8 수정 1 F2: 공지 Open Graph·Twitter 작성자 계열도 병원(사이트 설정 병원 값 — 이 사이트는 비어 있어 출력 안 함) · Written by = 병원 이름.
    expect(n.html.includes('UNREVIEWED'), '공지 · 공개 HTML 에 바뀐 프로필 값(이름·twitter·facebook) 없음').toBe(false);
    expect(n.html, '공지 · 작성 계정 Open Graph 작성자 태그 없음').not.toMatch(/name="twitter:creator"|property="article:author"/);
    expect(n.html, '공지 · Written by = 병원 이름').toMatch(new RegExp(`name="twitter:label1" content="Written by" />\\s*<meta name="twitter:data1" content="${one(n.graph, 'Dentist').name}"`));
    // 칼럼(원장 글 — 작성 계정이 staff1 이어도): 작성자 = 원장 이름(config columnAuthor), 작성 계정 프로필 없음.
    const k = await ldView(baseURL!, column.body.link as string);
    expect(k.html.includes('UNREVIEWED'), '칼럼 · 공개 HTML 에 바뀐 프로필 값 없음').toBe(false);
    expect(k.html, '칼럼 · 작성 계정 Open Graph 작성자 태그 없음').not.toMatch(/name="twitter:creator"|property="article:author"/);
    expect(k.html, '칼럼 · Written by = 원장 이름').toMatch(/name="twitter:label1" content="Written by" \/>\s*<meta name="twitter:data1" content="강인식"/);

    for (const x of pages) {
      const v1 = await ldView(baseURL!, x.link);
      expect(v1.scripts, `${x.who} · ld+json 1개`).toBe(1);
      expect(v1.html.includes('UNREVIEWED'), `${x.who} · 공개 HTML 에 바뀐 프로필 값 없음`).toBe(false);
      expect(v1.html, `${x.who} · 작성자 Open Graph 태그 없음`).not.toMatch(/name="twitter:creator"|property="article:author"/);
      const clinic = one(v1.graph, 'Dentist');
      expect(one(v1.graph, 'Article').author, `${x.who} · Article.author = 병원`).toEqual({ '@id': clinic['@id'] });
      expect(authorPersons(v1.graph), `${x.who} · 작성자 Person 없음`).toEqual([]);
      expect(JSON.stringify(v1.graph), `${x.who} · 작성자 보관함 주소 없음`).not.toContain('/author/');
      expect(one(v1.graph, 'MedicalWebPage').reviewedBy, `${x.who} · 검토 표시 그대로`).toEqual({ '@type': 'Person', name: directorUser.name });
      expect(stable(v1.html), `${x.who} · 공개 HTML 전체가 프로필 변경 전과 같다`).toBe(stable(x.v0.html));
    }
  } finally {
    await saveProfile(staff, { description: '', url: '', twitter: '', facebook: '', additional_profile_urls: '' });
    await restPost(staff, '/wp/v2/users/me', { name: staffUser.name });
    await restPost(seed, '/wp/v2/users/me', { name: seedUser.name, description: '', url: '' });
    await restDelete(admin, `/wp/v2/posts/${plain.body.id}?force=true`);
    await restDelete(admin, `/wp/v2/posts/${column.body.id}?force=true`);
  }
});

test("수정 6 ② — 관리자가 원장 승인 페이지가 쓰는 첨부(대표 이미지)의 대체 글을 바꾸면 그 페이지 검토 배지·reviewedBy·lastReviewed 없음, 메타 0·'', 게시 그대로(공개 alt 는 새 값) / 그 첨부를 안 쓰는 원장 페이지는 그대로", async ({ baseURL }) => {
  const img = await upload(admin, `t6-fix6-${RUN}`);
  const alt = `원장 확인 대체 글 6 ${RUN}`;
  expect((await restPost(admin, `/wp/v2/media/${img.id}`, { alt_text: alt })).status, '쓰이기 전 — 대체 글').toBe(200);
  const x = await medicalPage('fix6-media', { kplant_data_asof: '2026-11-01' });
  expect((await restPost(at(director, NOW), `/wp/v2/pages/${x.id}`, { featured_media: img.id })).status, '원장 · 대표 이미지').toBe(200);
  const other = await medicalPage('fix6-media-other', { kplant_data_asof: '2026-11-01' });
  const v0 = await ldView(baseURL!, x.link);
  // Task 7: 공개 alt = JSON-LD ImageObject.caption(테마가 대표 이미지를 그리지 않아도 같은 값 — 위 수정 5 F2 ③과 같은 이유).
  expect(captionsOf(v0.graph, img), '시작 — 대표 이미지 alt(그 첨부의 ImageObject)').toEqual([alt]);
  expect(v0.badge, '시작 — 배지').toBe(`의학적 검토: ${directorUser.name} · 기준일 2026.11.01`);

  const r = await restPost(at(admin, kst('2026-11-20')), `/wp/v2/media/${img.id}`, { alt_text: `관리자 대체 글 ${RUN}` });
  expect(r.status, '관리자 · 쓰이는 첨부 대체 글').toBe(200);
  const v1 = await expectNoReview(baseURL!, x, kst('2026-11-20'), '관리자 첨부 대체 글');
  expect(captionsOf(v1.graph, img), '공개 alt 는 새 값(그 첨부의 ImageObject)').toEqual([`관리자 대체 글 ${RUN}`]);
  expect((await restGet(admin, `/wp/v2/pages/${x.id}?context=edit`)).body.status, '게시 그대로').toBe('publish');
  const o = await ldView(baseURL!, other.link, kst('2026-11-20'));
  expect(o.badge, '그 첨부를 안 쓰는 페이지 — 배지 그대로').toBe(`의학적 검토: ${directorUser.name} · 기준일 2026.11.01`);
  expect(one(o.graph, 'MedicalWebPage').lastReviewed).toBe('2026-11-17');
});

test("수정 6 ④ ① — 관리자가 원장 승인 페이지의 각주(footnotes 메타)를 바꾸면 공개 각주는 새 값, 검토 배지·reviewedBy·lastReviewed 없음, 메타 0·'', 게시 그대로", async ({ baseURL }) => {
  const note = (text: string) => JSON.stringify([{ id: `t6n-${RUN}`, content: text }]);
  const x = await medicalPage('fix6-footnotes', { kplant_data_asof: '2026-11-01', footnotes: note(`원장 확인 각주 ${RUN}`) }, NOW, '\n\n<!-- wp:footnotes /-->');
  const v0 = await ldView(baseURL!, x.link);
  expect(textOf(v0.html), '시작 — 각주').toContain(`원장 확인 각주 ${RUN}`);
  expect(v0.badge, '시작 — 배지').toBe(`의학적 검토: ${directorUser.name} · 기준일 2026.11.01`);

  const r = await restPost(at(admin, kst('2026-11-20')), `/wp/v2/pages/${x.id}`, { meta: { footnotes: note(`관리자 각주 ${RUN}`) } });
  expect(r.status, '관리자 · 각주').toBe(200);
  const v1 = await expectNoReview(baseURL!, x, kst('2026-11-20'), '관리자 각주');
  expect(textOf(v1.html), '공개 각주는 새 값').toContain(`관리자 각주 ${RUN}`);
  expect((await restGet(admin, `/wp/v2/pages/${x.id}?context=edit`)).body.status, '게시 그대로').toBe('publish');
});

test('수정 6 ④ ② — 원장 페이지 본문의 Rank Math 스키마 짧은 코드·블록(rank_math_rich_snippet·rank_math_review_snippet·id 지정·rank-math/rich-snippet)과 본문 자동 삽입(reviewLocation)은 관리자가 넣은 사용자 정의 스키마를 공개 HTML 에 그리지 않는다 · ld+json 1개 / 검토 표시: 블록만 있는 페이지는 그대로, 짧은 코드가 든 페이지는 검토 불가(수정 9 결정 1 — 짧은 코드 허용 목록 비움)', async ({ baseURL }) => {
  const shortcode = (s: string) => `\n\n<!-- wp:shortcode -->\n${s}\n<!-- /wp:shortcode -->`;
  const cases = [
    { label: 'fix6-block', extra: '\n\n<!-- wp:rank-math/rich-snippet /-->', reviewed: true },
    { label: 'fix6-shortcode', extra: shortcode('[rank_math_rich_snippet]') + shortcode('[rank_math_review_snippet]') + shortcode(`[rank_math_rich_snippet id="s-${RUN}"]`) + '\n\n<!-- wp:rank-math/rich-snippet /-->', reviewed: false },
  ];
  for (const c of cases) {
    const x = await medicalPage(c.label, { kplant_data_asof: '2026-11-01' }, NOW, c.extra);
    const r = await restPost(admin, '/rankmath/v1/updateSchemas', {
      objectType: 'post',
      objectID: x.id,
      schemas: {
        'new-1': {
          '@type': 'Service',
          name: `UNREVIEWED 서비스 ${RUN}`,
          description: `UNREVIEWED 설명 ${RUN}`,
          serviceType: 'UNREVIEWED 종류',
          metadata: { title: 'Service', type: 'template', shortcode: `s-${RUN}`, reviewLocation: 'bottom' },
        },
      },
    });
    expect(r.status, `${c.label} · 관리자 · updateSchemas ${JSON.stringify(r.body).slice(0, 300)}`).toBe(200);

    const v = await ldView(baseURL!, x.link);
    expect(v.status).toBe(200);
    expect(textOf(v.html), `${c.label} · 본문 그대로`).toContain(`T6 본문 ${c.label} ${RUN}`);
    expect(v.html.includes('UNREVIEWED'), `${c.label} · 공개 HTML 에 미검토 사용자 정의 스키마 없음`).toBe(false);
    expect(v.html, `${c.label} · Rank Math 스키마 상자 없음`).not.toContain('rank-math-rich-snippet-wrapper');
    expect(textOf(v.html), `${c.label} · "No schema found." 없음`).not.toContain('No schema found');
    expect(v.scripts, `${c.label} · ld+json 1개`).toBe(1);
    if (c.reviewed) {
      expect(v.badge, `${c.label} · 검토 배지 그대로`).toBe(`의학적 검토: ${directorUser.name} · 기준일 2026.11.01`);
      expect(one(v.graph, 'MedicalWebPage').lastReviewed).toBe('2026-11-17');
    } else {
      await expectNoReview(baseURL!, x, NOW, `${c.label} · 짧은 코드가 든 페이지는 원장이 게시해도 검토 불가`);
    }
  }
});

// ─────────────────────────────────────────────────────────────────────────────
// 진료시간 = 스키마(화면 바와 같은 값)
// ─────────────────────────────────────────────────────────────────────────────

test('관리자 화면(staff1)에서 임시 휴진 저장 → specialOpeningHoursSpecification 그날 00:00·사유 = 그날 바 문구', async ({ baseURL, browser }) => {
  const reason = `학회 참석 ${RUN}`;
  const { link } = await medicalPage('hours', { kplant_data_asof: '2026-11-01' });
  const page = await browserLogin(browser, baseURL!, 'staff1');
  try {
    await page.goto('/wp-admin/admin.php?page=kplant-hours');
    await page.getByLabel('날짜', { exact: true }).fill('2026-12-30');
    await page.getByLabel('임시 휴진', { exact: true }).check();
    await page.getByLabel('휴진 사유', { exact: true }).fill(reason);
    await page.getByRole('button', { name: '예외 추가' }).click();
    await expect(page.locator('.notice-success')).toContainText('저장했습니다');
  } finally {
    await page.context().close();
  }

  const special = (v: LdView) => (one(v.graph, 'Dentist').specialOpeningHoursSpecification as Node[]).filter((s) => s.validFrom === '2026-12-30');
  const ahead = await ldView(baseURL!, link, NOW);
  expect(special(ahead)).toEqual([{ '@type': 'OpeningHoursSpecification', validFrom: '2026-12-30', validThrough: '2026-12-30', opens: '00:00', closes: '00:00', description: reason }]);

  const day = await ldView(baseURL!, link, kst('2026-12-30'));
  expect(day.bar).toBe(`오늘 휴진 · ${reason}`);
  expect(special(day)[0].description, '바와 같은 사유').toBe(day.bar!.replace('오늘 휴진 · ', ''));
  // 지난 뒤(2027-01-02)에는 목록에서 빠진다.
  expect(special(await ldView(baseURL!, link, kst('2027-01-02')))).toEqual([]);
});

// ─────────────────────────────────────────────────────────────────────────────
// GET /wp-json/kplant/v1/pages/by-path
// ─────────────────────────────────────────────────────────────────────────────

test('by-path — 로그인한 직원(seedbot)은 초안까지 { id, status, parent }, 비로그인 401·칼럼 봇 403·없는 경로 404, 수정안은 안 잡힘', async ({ baseURL }) => {
  const seed = await login(baseURL!, 'seedbot');
  const hub = await restPost(seed, '/wp/v2/pages', { title: `T6 허브 ${RUN}`, slug: `t6-hub-${RUN}`, status: 'draft' });
  expect(hub.status).toBe(201);
  // 직원 계정은 초안으로 만든다 — 워드프레스는 게시 권한 없는 사용자의 '검토 대기' 글 slug 를 비운다(wp_insert_post, 기여자 slug 예약 방지)
  // → 직원이 검토 대기로 만든 페이지는 경로로 찾을 수 없다(Task 13 시드는 초안으로 만든다).
  const child = await restPost(seed, '/wp/v2/pages', { title: `T6 자식 ${RUN}`, slug: `t6-child-${RUN}`, status: 'draft', parent: hub.body.id });
  expect(child.status).toBe(201);
  expect(child.body.slug).toBe(`t6-child-${RUN}`);
  const path = `t6-hub-${RUN}/t6-child-${RUN}`;

  const found = await restGet(seed, `/kplant/v1/pages/by-path?path=${encodeURIComponent(path)}`);
  expect(found.status).toBe(200);
  expect(found.body).toEqual({ id: child.body.id, status: 'draft', parent: hub.body.id });
  // 다른 상태도 그대로 돌려준다: 원장이 검토 대기로 바꾼 경우(원장은 게시 권한이 있어 slug 유지).
  expect((await restPost(director, `/wp/v2/pages/${child.body.id}`, { status: 'pending' })).status).toBe(200);
  expect((await restGet(seed, `/kplant/v1/pages/by-path?path=${encodeURIComponent(path)}`)).body).toEqual({ id: child.body.id, status: 'pending', parent: hub.body.id });
  expect((await restGet(seed, `/kplant/v1/pages/by-path?path=${encodeURIComponent(`t6-hub-${RUN}`)}`)).body).toEqual({ id: hub.body.id, status: 'draft', parent: 0 });
  expect((await restGet(seed, `/kplant/v1/pages/by-path?path=${encodeURIComponent(`t6-hub-${RUN}/없음`)}`)).status, '없는 경로').toBe(404);

  // 게시된 페이지에 수정안이 있어도 원본을 돌려준다.
  const { id } = await medicalPage('bypath', {});
  await revise(staff, id);
  expect((await restGet(seed, `/kplant/v1/pages/by-path?path=${encodeURIComponent(`t6-bypath-${RUN}`)}`)).body).toEqual({ id, status: 'publish', parent: 0 });

  const anon = await playwrightRequest.newContext({ baseURL, storageState: { cookies: [], origins: [] } });
  try {
    const r = await anon.get(`/wp-json/kplant/v1/pages/by-path?path=${encodeURIComponent(path)}`);
    expect(r.status(), '비로그인').toBe(401);
  } finally {
    await anon.dispose();
  }
  const bot = await login(baseURL!, 'columnbot');
  expect((await restGet(bot, `/kplant/v1/pages/by-path?path=${encodeURIComponent(path)}`)).status, '칼럼 봇(고정 페이지 권한 없음)').toBe(403);
});

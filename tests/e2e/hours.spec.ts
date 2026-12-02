/**
 * Task 5 — 진료시간 관리자 화면·진료시간 표·오늘 진료 바. 계획 Task 5 Step 1 + 코디네이터 브리프(문구 규칙·추가 시험).
 *
 * 블록 kplant/today-bar · kplant/hours-table(서버 렌더, wp-content/plugins/kplant-core/src/Hours/Render.php)을 넣은 공개 페이지를
 * 비로그인·쿠키 없는 요청으로 본다. "지금"은 요청 헤더 X-Kplant-Now 로 정한다 — 이 헤더를 필터 kplant_now 에 잇는 것은
 * 로컬 전용 시험 도우미(dev/mu-plugins/kplant-hours-test.php)뿐이고, 배포 코드(kplant-core)는 요청 값으로 시각을 바꾸지 않는다.
 * 관리자 화면(src/Hours/Admin.php): 메뉴 `진료시간`(권한 kplant_manage_hours), 날짜별 예외(임시 휴진+사유 / 임시 진료시간) 추가·삭제.
 *
 * 기본 진료시간(config/hours.php, 공지 #37): 화~금 09:00~18:00(점심 13:00~14:00) / 토·일·공휴일 09:00~13:00 / 휴진 매주 월요일·매월 마지막주 일요일.
 */
import { expect, request as playwrightRequest, test, type Browser, type Page } from '@playwright/test';
import { login, restDelete, restGet, restPost, type Actor } from './wp';

test.describe.configure({ mode: 'serial' });

const RUN = Date.now().toString(36);
const ADMIN_PAGE = '/wp-admin/admin.php?page=kplant-hours';
const ADMIN_POST = '/wp-admin/admin-post.php';

/** 서울 시각 문자열(헤더 X-Kplant-Now 용). */
const kst = (ymd: string, hm = '10:00') => `${ymd}T${hm}:00+09:00`;

function decodeEntities(s: string): string {
  return s
    .replace(/&quot;/g, '"')
    .replace(/&#0?39;/g, "'")
    .replace(/&#8217;/g, '’')
    .replace(/&lt;/g, '<')
    .replace(/&gt;/g, '>')
    .replace(/&amp;/g, '&');
}

/** HTML 조각 → 화면 글자(스크립트·스타일 제외, 태그 자리는 공백, 공백 하나로). */
function textOf(html: string): string {
  const noCode = html.replace(/<(script|style)\b[^>]*>[\s\S]*?<\/\1>/gi, ' ');
  return decodeEntities(noCode.replace(/<[^>]+>/g, ' ')).replace(/\s+/g, ' ').trim();
}

/** class 에 `cls`가 든 첫 <div>…</div> 조각(블록 감싸개 안에 div 가 없다는 전제). 없으면 null. */
function blockHtml(html: string, cls: string): string | null {
  const re = new RegExp(`<div\\b[^>]*class="[^"]*\\b${cls}\\b[^"]*"[^>]*>[\\s\\S]*?</div>`);
  return html.match(re)?.[0] ?? null;
}

interface HoursView {
  status: number;
  html: string;
  barHtml: string | null;
  bar: string | null;
  tableHtml: string | null;
  table: string | null;
}

/** 비로그인 공개 화면(쿠키 없음·캐시 금지·매번 다른 쿼리) — `now`(ISO 8601)를 지금으로. */
async function view(baseURL: string, link: string, now: string): Promise<HoursView> {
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
    const barHtml = blockHtml(html, 'wp-block-kplant-today-bar');
    const tableHtml = blockHtml(html, 'wp-block-kplant-hours-table');
    return {
      status: res.status(),
      html,
      barHtml,
      bar: barHtml === null ? null : textOf(barHtml),
      tableHtml,
      table: tableHtml === null ? null : textOf(tableHtml),
    };
  } finally {
    await ctx.dispose();
  }
}

async function hoursOption(admin: Actor): Promise<{ exists: boolean; value: unknown }> {
  const r = await restGet(admin, '/kplant-hours-test/v1/option');
  expect(r.status, '옵션 조회(시험 도우미)').toBe(200);
  return r.body;
}

/** 관리 화면 HTML 에서 추가 폼의 nonce(직원 본인 세션). */
async function formNonce(a: Actor): Promise<string> {
  const res = await a.ctx.get(ADMIN_PAGE);
  expect(res.status(), `${a.login} 진료시간 화면`).toBe(200);
  const form = [...(await res.text()).matchAll(/<form\b[\s\S]*?<\/form>/g)].map((m) => m[0]).find((f) => f.includes('value="kplant_hours_add"'));
  const m = form?.match(/name="_wpnonce" value="([0-9a-f]{10})"/);
  expect(m, '추가 폼 nonce').toBeTruthy();
  return m![1];
}

type Form = Record<string, string>;

async function adminPost(a: Actor, form: Form, method: 'POST' | 'GET' = 'POST') {
  const res =
    method === 'POST'
      ? await a.ctx.post(ADMIN_POST, { form, maxRedirects: 0 })
      : await a.ctx.get(`${ADMIN_POST}?${new URLSearchParams(form)}`, { maxRedirects: 0 });
  return { status: res.status(), location: res.headers()['location'] ?? '', body: await res.text() };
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

let admin: Actor;
let link = '';

test.beforeAll(async ({ baseURL }) => {
  admin = await login(baseURL!, 'admin');
  // 시작 상태 = 관리자 옵션 없음(config/hours.php 기본값).
  expect((await restDelete(admin, '/kplant-hours-test/v1/option')).status, '옵션 초기화').toBe(200);
  const page = await restPost(admin, '/wp/v2/pages', {
    title: `진료시간 시험 ${RUN}`,
    slug: `kplant-hours-e2e-${RUN}`,
    status: 'publish',
    content: '<!-- wp:kplant/today-bar /-->\n\n<!-- wp:kplant/hours-table /-->',
  });
  expect(page.status, '시험 페이지 만들기').toBe(201);
  link = page.body.link as string;
});

test.afterAll(async () => {
  await restDelete(admin, '/kplant-hours-test/v1/option');
  await admin.ctx.dispose();
});

// ─────────────────────────────────────────────────────────────────────────────
// 오늘 진료 바(서버 렌더)
// ─────────────────────────────────────────────────────────────────────────────

test('11-29(일, 일요일 5번째 = 마지막주) 10:00 KST → 바 "오늘 휴진 · 정기 휴진(마지막주 일요일)"', async ({ baseURL }) => {
  const v = await view(baseURL!, link, kst('2026-11-29'));
  expect(v.status).toBe(200);
  expect(v.bar, '오늘 진료 바').not.toBeNull();
  expect(v.bar).toContain('오늘 휴진');
  expect(v.bar).toContain('마지막주 일요일');
  expect(v.bar).toBe('오늘 휴진 · 정기 휴진(마지막주 일요일)');
});

test('11-17(화) → 바 "오늘 진료 09:00~18:00 (점심 13:00~14:00)"', async ({ baseURL }) => {
  const v = await view(baseURL!, link, kst('2026-11-17'));
  expect(v.bar).toContain('오늘 진료');
  expect(v.bar).toBe('오늘 진료 09:00~18:00 (점심 13:00~14:00)');
});

test('11-22(일, 마지막주 아님) → "오늘 진료 09:00~13:00" · 12-27(일, 일요일 4번째 = 마지막주) → 휴진 · 11-16(월) → 정기 휴진(월요일)', async ({ baseURL }) => {
  expect((await view(baseURL!, link, kst('2026-11-22'))).bar).toBe('오늘 진료 09:00~13:00');
  expect((await view(baseURL!, link, kst('2026-12-27'))).bar).toBe('오늘 휴진 · 정기 휴진(마지막주 일요일)');
  expect((await view(baseURL!, link, kst('2026-11-16'))).bar).toBe('오늘 휴진 · 정기 휴진(월요일)');
});

test('시간대 — UTC 2026-11-16 15:30(= KST 11-17 00:30)의 오늘은 11-17(화) → 진료', async ({ baseURL }) => {
  const v = await view(baseURL!, link, '2026-11-16T15:30:00Z');
  expect(v.bar).toBe('오늘 진료 09:00~18:00 (점심 13:00~14:00)');
});

test('공휴일 진료일 12-25(금, 기독탄신일) → "오늘 진료 09:00~13:00", 바에 공휴일명 없음', async ({ baseURL }) => {
  const v = await view(baseURL!, link, kst('2026-12-25'));
  expect(v.bar).toBe('오늘 진료 09:00~13:00');
  expect(v.barHtml).not.toContain('기독탄신일');
});

// ─────────────────────────────────────────────────────────────────────────────
// 진료시간 표(서버 렌더 — JS 없이 HTML 에 문구)
// ─────────────────────────────────────────────────────────────────────────────

test('JS 끈 화면·HTML 원문에 표 문구 "화~금 09:00~18:00"(점심 13:00~14:00) · "토·일·공휴일 09:00~13:00" · 휴진 "매주 월요일 · 매월 마지막주 일요일"', async ({ baseURL, browser }) => {
  // HTML 원문(스크립트 실행 없음)
  const v = await view(baseURL!, link, kst('2026-11-17'));
  expect(v.table, '진료시간 표').not.toBeNull();
  expect(v.table).toContain('화~금 09:00~18:00 (점심 13:00~14:00)');
  expect(v.table).toContain('토·일·공휴일 09:00~13:00');
  expect(v.table).toContain('휴진 매주 월요일(공휴일 포함) · 매월 마지막주 일요일');
  expect(v.tableHtml).toContain('<table');

  // 자바스크립트를 끈 브라우저
  const ctx = await browser.newContext({
    baseURL,
    javaScriptEnabled: false,
    storageState: { cookies: [], origins: [] },
    extraHTTPHeaders: { 'X-Kplant-Now': kst('2026-11-17') },
  });
  try {
    const page = await ctx.newPage();
    await page.goto(link);
    const table = page.locator('.wp-block-kplant-hours-table');
    await expect(table).toBeVisible();
    const text = (await table.innerText()).replace(/\s+/g, ' ');
    expect(text).toContain('화~금 09:00~18:00');
    expect(text).toContain('토·일·공휴일 09:00~13:00');
    expect(text).toContain('매주 월요일(공휴일 포함) · 매월 마지막주 일요일');
    // Task 7: 머리 슬림 바에도 같은 블록이 있다 → 본문(main) 안의 바를 본다(머리 바 문구도 같은 계산).
    await expect(page.locator('main .wp-block-kplant-today-bar')).toHaveText(/오늘 진료 09:00~18:00 \(점심 13:00~14:00\)/);
    await expect(page.locator('header .wp-block-kplant-today-bar')).toHaveText(/오늘 진료 09:00~18:00 \(점심 13:00~14:00\)/);
  } finally {
    await ctx.close();
  }
});

// ─────────────────────────────────────────────────────────────────────────────
// 관리자 화면(직원 staff1)
// ─────────────────────────────────────────────────────────────────────────────

test('staff1 관리 화면에서 12-31 임시 휴진+사유 저장 → 그날 바 "오늘 휴진 · {사유}", 표에 예정 휴진 줄, 지난 뒤엔 표에서 빠짐', async ({ baseURL, browser }) => {
  const reason = `연말 휴진 ${RUN}`;
  const page = await browserLogin(browser, baseURL!, 'staff1');
  try {
    await page.goto(ADMIN_PAGE);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('진료시간');
    await page.getByLabel('날짜', { exact: true }).fill('2026-12-31');
    await page.getByLabel('임시 휴진', { exact: true }).check();
    await page.getByLabel('휴진 사유', { exact: true }).fill(reason);
    await page.getByRole('button', { name: '예외 추가' }).click();
    await expect(page.locator('.notice-success')).toContainText('저장했습니다');
    await expect(page.locator('#kplant-hours-exceptions')).toContainText('2026-12-31');
    await expect(page.locator('#kplant-hours-exceptions')).toContainText(reason);
  } finally {
    await page.context().close();
  }

  expect((await hoursOption(admin)).value).toEqual({ exceptions: { '2026-12-31': { closed: true, reason } } });

  const day = await view(baseURL!, link, kst('2026-12-31'));
  expect(day.bar).toBe(`오늘 휴진 · ${reason}`);

  const before = await view(baseURL!, link, kst('2026-12-20'));
  expect(before.bar, '다른 날은 그대로').toBe('오늘 진료 09:00~13:00');
  expect(before.table).toContain(`12월 31일(목) 휴진 · ${reason}`);

  const after = await view(baseURL!, link, kst('2027-01-02'));
  expect(after.table).not.toContain('12월 31일');
});

test('staff1 임시 진료시간(12-24 09:00~13:00) 추가 → 바 반영, 삭제 → 기본 시간으로 돌아감', async ({ baseURL, browser }) => {
  const page = await browserLogin(browser, baseURL!, 'staff1');
  try {
    await page.goto(ADMIN_PAGE);
    await page.getByLabel('날짜', { exact: true }).fill('2026-12-24');
    await page.getByLabel('임시 진료시간', { exact: true }).check();
    await page.getByLabel('시작 1', { exact: true }).fill('09:00');
    await page.getByLabel('끝 1', { exact: true }).fill('13:00');
    await page.getByRole('button', { name: '예외 추가' }).click();
    await expect(page.locator('.notice-success')).toContainText('저장했습니다');

    expect((await view(baseURL!, link, kst('2026-12-24'))).bar).toBe('오늘 진료 09:00~13:00');
    expect((await view(baseURL!, link, kst('2026-12-20'))).table).toContain('12월 24일(목) 09:00~13:00');

    await page.locator('#kplant-hours-exceptions tr', { hasText: '2026-12-24' }).getByRole('button', { name: '삭제' }).click();
    await expect(page.locator('.notice-success')).toContainText('삭제했습니다');
    await expect(page.locator('#kplant-hours-exceptions')).not.toContainText('2026-12-24');
  } finally {
    await page.context().close();
  }

  expect((await view(baseURL!, link, kst('2026-12-24'))).bar).toBe('오늘 진료 09:00~18:00 (점심 13:00~14:00)');
  // 12-31 휴진은 그대로 남는다(삭제는 그 날짜만).
  expect(Object.keys(((await hoursOption(admin)).value as { exceptions: object }).exceptions)).toEqual(['2026-12-31']);
});

test('사유의 HTML 은 바·표·관리 화면 모두 글자로 이스케이프된다', async ({ baseURL }) => {
  const reason = `<b>굵게</b><script>alert(1)</script> & "따옴표" ${RUN}`;
  const staff = await login(baseURL!, 'staff1');
  try {
    const r = await adminPost(staff, { action: 'kplant_hours_add', _wpnonce: await formNonce(staff), date: '2027-01-05', type: 'closed', reason });
    expect(r.status).toBe(302);
    expect(r.location).toContain('kplant_hours_notice=added');

    const v = await view(baseURL!, link, kst('2027-01-05'));
    expect(v.bar).toBe(`오늘 휴진 · ${reason}`);
    expect(v.html).not.toContain('<script>alert(1)');
    expect(v.html).not.toContain('<b>굵게');
    expect(v.barHtml).toContain('&lt;script&gt;alert(1)&lt;/script&gt;');
    const t = await view(baseURL!, link, kst('2027-01-01'));
    expect(t.table).toContain(`1월 5일(화) 휴진 · ${reason}`);
    expect(t.tableHtml).not.toContain('<script>alert(1)');

    const adminHtml = await (await staff.ctx.get(ADMIN_PAGE)).text();
    expect(adminHtml).toContain('&lt;script&gt;alert(1)&lt;/script&gt;');
    expect(adminHtml).not.toContain('<script>alert(1)');
  } finally {
    await staff.ctx.dispose();
  }
});

// ─────────────────────────────────────────────────────────────────────────────
// 거부: 권한 없음·nonce 없음·잘못된 입력
// ─────────────────────────────────────────────────────────────────────────────

test('권한 없는 계정(columnbot)은 화면 403, 맞는 nonce 로 저장해도 403 · 비로그인 저장 400 — 옵션 그대로', async ({ baseURL }) => {
  const before = await hoursOption(admin);
  const bot = await login(baseURL!, 'columnbot');
  try {
    expect((await bot.ctx.get(ADMIN_PAGE)).status(), 'columnbot 진료시간 화면').toBe(403);
    const nonce = await restPost(bot, '/kplant-hours-test/v1/nonce', {});
    expect(nonce.status).toBe(200);
    const add = await adminPost(bot, { action: 'kplant_hours_add', _wpnonce: nonce.body.nonce, date: '2027-01-12', type: 'closed', reason: 'bot' });
    expect(add.status, 'columnbot 추가').toBe(403);
    expect(add.body).toContain('진료시간을 바꿀 권한이 없습니다');
    const del = await adminPost(bot, { action: 'kplant_hours_delete', _wpnonce: nonce.body.nonce, date: '2026-12-31' });
    expect(del.status, 'columnbot 삭제').toBe(403);
  } finally {
    await bot.ctx.dispose();
  }

  const anon = await playwrightRequest.newContext({ baseURL, storageState: { cookies: [], origins: [] } });
  try {
    const res = await anon.post(ADMIN_POST, { form: { action: 'kplant_hours_add', date: '2027-01-12', type: 'closed', reason: 'anon' }, maxRedirects: 0 });
    expect(res.status(), '비로그인 추가').toBe(400);
  } finally {
    await anon.dispose();
  }

  expect(await hoursOption(admin)).toEqual(before);
});

test('직원이라도 nonce 없음·틀린 nonce·GET 요청은 거부 — 옵션 그대로', async ({ baseURL }) => {
  const before = await hoursOption(admin);
  const staff = await login(baseURL!, 'staff1');
  try {
    const base = { action: 'kplant_hours_add', date: '2027-01-12', type: 'closed', reason: 'x' };
    expect((await adminPost(staff, base)).status, 'nonce 없음').toBe(403);
    expect((await adminPost(staff, { ...base, _wpnonce: '0123456789' })).status, '틀린 nonce').toBe(403);
    expect((await adminPost(staff, { action: 'kplant_hours_delete', date: '2026-12-31' })).status, '삭제 nonce 없음').toBe(403);
    const nonce = await formNonce(staff);
    expect((await adminPost(staff, { ...base, _wpnonce: nonce }, 'GET')).status, 'GET 저장').toBe(405);
  } finally {
    await staff.ctx.dispose();
  }
  expect(await hoursOption(admin)).toEqual(before);
});

test('잘못된 날짜·시간(형식·범위·순서)·너무 긴 사유는 저장하지 않는다 — 옵션 그대로, 오류 안내', async ({ baseURL }) => {
  const before = await hoursOption(admin);
  const staff = await login(baseURL!, 'staff1');
  try {
    const nonce = await formNonce(staff);
    const closed = (date: string, reason = '사유'): Form => ({ action: 'kplant_hours_add', _wpnonce: nonce, date, type: 'closed', reason });
    const hours = (date: string, ...ranges: [string, string][]): Form => ({
      action: 'kplant_hours_add',
      _wpnonce: nonce,
      date,
      type: 'hours',
      ...Object.fromEntries(ranges.flatMap(([f, t], i) => [[`from[${i}]`, f], [`to[${i}]`, t]])),
    });
    const cases: [string, Form, string][] = [
      ['없는 날짜 2026-13-01', closed('2026-13-01'), 'invalid'],
      ['없는 날짜 2027-02-30', closed('2027-02-30'), 'invalid'],
      ['구분자 2027/01/12', closed('2027/01/12'), 'invalid'],
      ['끝 줄바꿈', closed('2027-01-12\n'), 'invalid'],
      ['빈 날짜', closed(''), 'invalid'],
      ['종류 없음', { action: 'kplant_hours_add', _wpnonce: nonce, date: '2027-01-12', reason: 'x' }, 'invalid'],
      ['시간 9:00', hours('2027-01-12', ['9:00', '13:00']), 'invalid'],
      ['시간 25:00', hours('2027-01-12', ['09:00', '25:00']), 'invalid'],
      ['시작 ≥ 끝', hours('2027-01-12', ['14:00', '13:00']), 'invalid'],
      ['끝 빠짐', hours('2027-01-12', ['09:00', '']), 'invalid'],
      ['두 번째 세션만 틀림', hours('2027-01-12', ['09:00', '13:00'], ['14:00', '18:0']), 'invalid'],
      ['세션 없음', hours('2027-01-12'), 'invalid'],
      ['사유 101자', closed('2027-01-12', '가'.repeat(101)), 'reason_too_long'],
    ];
    for (const [name, form, notice] of cases) {
      const r = await adminPost(staff, form);
      expect(r.status, name).toBe(302);
      expect(r.location, name).toContain(`kplant_hours_notice=${notice}`);
    }
    // 오류 안내 문구(입력값을 되비추지 않는 고정 문구)
    const page = await (await staff.ctx.get(`${ADMIN_PAGE}&kplant_hours_notice=invalid`)).text();
    expect(page).toContain('저장하지 않았습니다');
  } finally {
    await staff.ctx.dispose();
  }
  expect(await hoursOption(admin)).toEqual(before);
});

test('사유·날짜·종류가 문자열이 아니면(reason[]=x 등) 거부하고 기존 사유를 지키며, 사유 칸을 아예 안 보내면 사유 없는 휴진으로 저장', async ({ baseURL }) => {
  const original = `원래 사유 ${RUN}`;
  const staff = await login(baseURL!, 'staff1');
  try {
    const nonce = await formNonce(staff);
    const add = (extra: Form) => adminPost(staff, { action: 'kplant_hours_add', _wpnonce: nonce, ...extra });
    const first = await add({ date: '2027-01-12', type: 'closed', reason: original });
    expect(first.location).toContain('kplant_hours_notice=added');

    const cases: [string, Form][] = [
      ['reason[]=x', { date: '2027-01-12', type: 'closed', 'reason[]': 'x' }],
      ['reason[0]=x', { date: '2027-01-12', type: 'closed', 'reason[0]': 'x' }],
      ['date[]', { 'date[]': '2027-01-12', type: 'closed', reason: '바꿈' }],
      ['type[]', { date: '2027-01-12', 'type[]': 'closed', reason: '바꿈' }],
    ];
    for (const [name, form] of cases) {
      const r = await add(form);
      expect(r.status, name).toBe(302);
      expect(r.location, name).toContain('kplant_hours_notice=invalid');
      const saved = ((await hoursOption(admin)).value as { exceptions: Record<string, unknown> }).exceptions['2027-01-12'];
      expect(saved, `${name} 뒤 기존 사유 보존`).toEqual({ closed: true, reason: original });
    }
    expect((await view(baseURL!, link, kst('2027-01-12'))).bar).toBe(`오늘 휴진 · ${original}`);

    // 사유는 선택 항목: 칸 자체가 없어도 저장(사유 없는 휴진).
    const noReason = await add({ date: '2027-01-19', type: 'closed' });
    expect(noReason.location).toContain('kplant_hours_notice=added');
    const saved = ((await hoursOption(admin)).value as { exceptions: Record<string, unknown> }).exceptions['2027-01-19'];
    expect(saved).toEqual({ closed: true, reason: '' });
    expect((await view(baseURL!, link, kst('2027-01-19'))).bar).toBe('오늘 휴진');
  } finally {
    await staff.ctx.dispose();
  }
});

// ─────────────────────────────────────────────────────────────────────────────
// 일요일 진료 원장(설정 sundayDoctor — 매주 일요일 같은 원장, 대표 2026-11-26 · 설정 값은 대표 결정 2026-11-25)
// ─────────────────────────────────────────────────────────────────────────────

test('일요일 진료 원장 — 기본 "매주 일요일 정헌종 원장 · 매월 마지막주 일요일 휴진"(대표 2026-11-26), staff1 관리 화면에서 바꾸면 표에 바로 반영, 비우면 줄 없음, 30자 초과·배열 값은 저장 안 함', async ({ baseURL, browser }) => {
  expect((await view(baseURL!, link, kst('2026-11-17'))).table, '기본값').toContain('일요일 진료 매주 일요일 정헌종 원장 · 매월 마지막주 일요일 휴진');

  const name = `시험 원장 ${RUN}`;
  const page = await browserLogin(browser, baseURL!, 'staff1');
  try {
    await page.goto(ADMIN_PAGE);
    const field = page.getByLabel('일요일 진료 원장', { exact: true });
    await expect(field).toHaveValue('정헌종 원장');
    await field.fill(name);
    await page.getByRole('button', { name: '일요일 진료 원장 저장' }).click();
    await expect(page.locator('.notice-success')).toContainText('일요일 진료 원장을 저장했습니다');
    await expect(page.getByLabel('일요일 진료 원장', { exact: true })).toHaveValue(name);
    await expect(page.locator('.kplant-hours-table')).toContainText(name);
    expect((await view(baseURL!, link, kst('2026-11-22'))).table).toContain(`일요일 진료 매주 일요일 ${name} · 매월 마지막주 일요일 휴진`);
    expect(((await hoursOption(admin)).value as { sundayDoctor?: string }).sundayDoctor).toBe(name);

    await page.getByLabel('일요일 진료 원장', { exact: true }).fill('');
    await page.getByRole('button', { name: '일요일 진료 원장 저장' }).click();
    await expect(page.locator('.notice-success')).toContainText('일요일 진료 원장을 저장했습니다');
    const cleared = await view(baseURL!, link, kst('2026-11-22'));
    expect(cleared.table).not.toContain('일요일 진료');
    expect(cleared.table, '나머지 표는 그대로').toContain('토·일·공휴일 09:00~13:00');
  } finally {
    await page.context().close();
  }

  const staff = await login(baseURL!, 'staff1');
  try {
    const nonce = await formNonce(staff);
    const before = await hoursOption(admin);
    const long = await adminPost(staff, { action: 'kplant_hours_sunday_doctor', _wpnonce: nonce, sunday_doctor: '가'.repeat(31) });
    expect(long.status).toBe(302);
    expect(long.location).toContain('kplant_hours_notice=doctor_too_long');
    const arr = await adminPost(staff, { action: 'kplant_hours_sunday_doctor', _wpnonce: nonce, 'sunday_doctor[]': 'x' });
    expect(arr.location).toContain('kplant_hours_notice=doctor_invalid');
    const shown = await staff.ctx.get(`${ADMIN_PAGE}&kplant_hours_notice=doctor_invalid`);
    expect(await shown.text(), '전용 문구(날짜·시간 문구 아님)').toContain('일요일 진료 원장 칸의 값을 읽을 수 없습니다');
    expect((await adminPost(staff, { action: 'kplant_hours_sunday_doctor', sunday_doctor: '바꿈' })).status, 'nonce 없음').toBe(403);
    expect(await hoursOption(admin), '옵션 그대로').toEqual(before);
  } finally {
    await staff.ctx.dispose();
  }
});

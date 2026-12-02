/**
 * 2026-11-29 — 워드프레스 안 예약 작업(kplant-core Jobs): GitHub Actions(column-sync.yml 매시 · consult-retention.yml 매일 03:40) 대신 WP-Cron.
 * - 예약 2개가 등록돼 있다(상담 03:40 KST daily · 칼럼 10:10/22:10 KST twicedaily) — 관리 화면 표에 다음 예정·마지막 실행·결과
 * - 칼럼 미리보기(운영 설정 seoulkdent, 게시 꺼짐): [지금 실행] → 올릴 후보 11건(도구 cli.test 의 같은 사본 결과와 같은 수) · 글 페이지 요청 0
 * - 실제 WP-Cron 경로: 예약을 지금으로 당기고 /wp-cron.php → 칼럼 게시(사본 글 1편) · 다시 돌리면 0(중복 0) · 기록 via = 예약
 * - 수집 판정: RSS 빈 응답·500 이면 "실패"(0건으로 치지 않음)
 * - 칼럼 자동 게시 켜기·끄기(관리 화면) · 직원 알림판 위젯 "자동 작업"(보기만, 설정 화면 403)
 * 네이버 요청은 로컬 전용 dev/mu-plugins/kplant-column-fixtures.php 가 사본으로 답한다(실제 네이버 0).
 */
import { expect, test, type Browser, type BrowserContext } from '@playwright/test';
import { login, publicView, restDelete, restGet, restPost, type Actor } from './wp';

test.describe.configure({ mode: 'serial' });

const COLUMNS = 'kplant_column_sync';
const RETENTION = 'kplant_consult_retention';
const BLOG = { blogId: 'seoulkdent', rss: 'https://rss.blog.naver.com/seoulkdent.xml', allowCategories: ['치아건강컬럼'], excludeLogNos: [] };
const kst = (ts: number) => new Intl.DateTimeFormat('en-GB', { timeZone: 'Asia/Seoul', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).format(new Date(ts * 1000));

let admin: Actor;

async function jobs() {
  const r = await restGet(admin, '/kplant-test/v1/jobs');
  expect(r.status, JSON.stringify(r.body)).toBe(200);
  return r.body as { next: Record<string, number | false>; schedule: Record<string, string | false>; status: Record<string, any>; naver: { rss: number; post: number }; cronDisabled: boolean };
}

async function setup(body: Record<string, unknown>) {
  const r = await restPost(admin, '/kplant-test/v1/jobs/setup', body);
  expect(r.status, JSON.stringify(r.body)).toBe(200);
}

async function browserLogin(browser: Browser, user: string): Promise<BrowserContext> {
  const context = await browser.newContext();
  const page = await context.newPage();
  await page.goto('/wp-login.php');
  await page.fill('#user_login', user);
  await page.fill('#user_pass', 'password');
  await Promise.all([page.waitForURL(/wp-admin/, { timeout: 60_000 }), page.click('#wp-submit')]);
  await page.close();
  return context;
}

/** 관리 화면 [지금 실행] → 알림 문구. */
async function runNow(browser: Browser, button: string): Promise<string> {
  const ctx = await browserLogin(browser, 'admin');
  try {
    const page = await ctx.newPage();
    await page.goto('/wp-admin/options-general.php?page=kplant-core-settings');
    await Promise.all([page.waitForEvent('load', { timeout: 200_000 }), page.locator(`#kplant-job-run-${button}`).click()]);
    return (await page.locator('#kplant-jobs-notice').innerText()).trim();
  } finally {
    await ctx.close();
  }
}

/** 예약을 지금으로 당기고 /wp-cron.php 를 불러 그 작업의 기록이 새로 생길 때까지(다른 요청이 띄운 크론 잠금이면 풀고 다시). */
async function runByCron(baseURL: string, hook: string) {
  const before = (await jobs()).status[hook]?.at ?? 0;
  expect((await restPost(admin, '/kplant-test/v1/jobs/due', { hook })).status).toBe(200);
  for (let i = 0; i < 20; i++) {
    await setup({ unlock: true });
    const r = await admin.ctx.get(new URL('/wp-cron.php', baseURL).href, { timeout: 200_000 });
    expect(r.status(), 'wp-cron.php').toBe(200);
    const s = (await jobs()).status[hook];
    if (s?.at && s.at !== before && s.state !== 'running') return s as { state: string; summary: string; via: string };
    await new Promise((done) => setTimeout(done, 1500));
  }
  throw new Error(`${hook} 가 /wp-cron.php 로 돌지 않았다`);
}

test.beforeAll(async ({ baseURL }) => {
  admin = await login(baseURL!, 'admin');
  await setup({ reset: true, config: null, publish: false, fail: null, reschedule: true });
});

test.afterAll(async () => {
  await setup({ reset: true, config: null, publish: false, fail: null, reschedule: true });
});

test('예약 2개 — 상담 daily 03:40 KST · 칼럼 twicedaily 10:10/22:10 KST · 관리 화면 표에 두 줄(다음 예정)', async ({ browser }) => {
  const j = await jobs();
  expect(j.schedule).toEqual({ [RETENTION]: 'daily', [COLUMNS]: 'twicedaily' });
  expect(kst(j.next[RETENTION] as number)).toBe('03:40');
  expect(['10:10', '22:10']).toContain(kst(j.next[COLUMNS] as number));
  expect(j.cronDisabled, '로컬은 WP-Cron 켜짐').toBe(false);
  const ctx = await browserLogin(browser, 'admin');
  const page = await ctx.newPage();
  await page.goto('/wp-admin/options-general.php?page=kplant-core-settings');
  await expect(page.locator('#kplant-jobs-table tbody tr')).toHaveCount(2);
  await expect(page.locator('#kplant-jobs-table tr[data-job="retention"]')).toContainText('03:40');
  await expect(page.locator('#kplant-jobs-table tr[data-job="columns"]')).toContainText('칼럼 자동 등록');
  await expect(page.locator('#kplant-column-publish')).not.toBeChecked();
  await ctx.close();
});

test('칼럼 미리보기(운영 설정 seoulkdent · 게시 꺼짐) — [지금 실행] → 올릴 후보 11건 · RSS 1회 · 글 페이지 요청 0 · 글 0', async ({ browser }) => {
  const notice = await runNow(browser, 'columns');
  expect(notice).toContain('성공');
  expect(notice).toContain('미리보기(게시 안 함): 올릴 후보 11건');
  expect(notice).toContain('칼럼 자동 게시 꺼짐');
  const j = await jobs();
  expect(j.naver).toEqual({ rss: 1, post: 0 });
  expect(j.status[COLUMNS]).toMatchObject({ state: 'ok', via: 'manual' });
});

test('WP-Cron 경로 — 예약을 지금으로 당기고 /wp-cron.php → 사본 글 1편 게시(나머지 2편은 사본 없음 → 실패 기록) · 다시 돌리면 새 글 0 · /columns/ 에 보임', async ({ baseURL }) => {
  test.setTimeout(400_000);
  await setup({ reset: true, config: BLOG, publish: true });
  const first = await runByCron(baseURL!, COLUMNS);
  expect(first.via).toBe('cron');
  expect(first.summary, first.summary).toContain('새로 올림 1');
  expect(first.summary).toContain('실패 2');
  expect(first.state, '실패한 글이 있으면 결과 = 실패(화면에 빨리 보이게)').toBe('fail');
  const posts = await restGet(admin, `/wp/v2/posts?search=${encodeURIComponent('타임셰어링')}&context=edit&status=publish,draft,pending`);
  const made = (posts.body as any[]).filter((p) => p.meta?.kplant_naver_log_no === '224436940716');
  expect(made, '원문 번호 224436940716 글 1개').toHaveLength(1);
  try {
    const list = await publicView(baseURL!, new URL('/columns/', baseURL!).href);
    expect(list.html).toContain(new URL(made[0].link).pathname);
    const detail = await publicView(baseURL!, made[0].link);
    expect(detail.status).toBe(200);
    expect(detail.html).toContain('(뉴스메이커=이영수 기자)');
    expect(detail.html, '네이버 사진 주소 직접 연결 0').not.toMatch(/pstatic\.net/);

    const second = await runByCron(baseURL!, COLUMNS);
    expect(second.summary, second.summary).toContain('새로 올림 0');
    expect(second.state, '실패 글은 24시간 안 다시 묻지 않음 → 이번엔 실패 0').toBe('ok');
    const again = await restGet(admin, `/wp/v2/posts?search=${encodeURIComponent('타임셰어링')}&context=edit&status=publish,draft,pending`);
    expect((again.body as any[]).filter((p) => p.meta?.kplant_naver_log_no === '224436940716')).toHaveLength(1);
    const next = (await jobs()).next[COLUMNS] as number;
    expect(next, '돈 뒤 다음 예약은 미래(12시간 뒤)').toBeGreaterThan(Date.now() / 1000);
  } finally {
    for (const p of made) expect((await restDelete(admin, `/wp/v2/posts/${p.id}?force=true`)).status).toBe(200);
    await setup({ reset: true, config: null, publish: false, reschedule: true });
  }
});

test('수집 판정 — RSS 빈 응답·500 이면 [지금 실행] 결과 "실패"(0건으로 치지 않음) · 화면 표에도 실패', async ({ browser }) => {
  await setup({ fail: 'rss-empty' });
  expect(await runNow(browser, 'columns')).toContain('실패: RSS 항목 0개');
  await setup({ fail: 'rss-500' });
  expect(await runNow(browser, 'columns')).toContain('실패: RSS HTTP 500');
  expect((await jobs()).status[COLUMNS].state).toBe('fail');
  await setup({ fail: null });
});

test('칼럼 자동 게시 켜기·끄기(관리 화면 체크 → 저장) · 상담 [지금 실행]은 결과 줄을 남김', async ({ browser }) => {
  const ctx = await browserLogin(browser, 'admin');
  try {
    const page = await ctx.newPage();
    await page.goto('/wp-admin/options-general.php?page=kplant-core-settings');
    await page.locator('#kplant-column-publish').check();
    await Promise.all([page.waitForEvent('load'), page.locator('#kplant-column-publish-save').click()]);
    await expect(page.locator('#kplant-jobs-notice')).toContainText('칼럼 자동 게시를 켰습니다');
    await expect(page.locator('#kplant-column-publish')).toBeChecked();
    await page.locator('#kplant-column-publish').uncheck();
    await Promise.all([page.waitForEvent('load'), page.locator('#kplant-column-publish-save').click()]);
    await expect(page.locator('#kplant-jobs-notice')).toContainText('칼럼 자동 게시를 껐습니다');
    await expect(page.locator('#kplant-column-publish')).not.toBeChecked();
  } finally {
    await ctx.close();
  }
  const notice = await runNow(browser, 'retention');
  expect(notice).toMatch(/^(성공|실패|건너뜀) — /);
  const s = (await jobs()).status[RETENTION];
  expect(s.via).toBe('manual');
  expect(['ok', 'fail', 'skip']).toContain(s.state);
});

test('직원 알림판 위젯 "자동 작업" — 두 작업의 마지막 실행·다음 예정이 보이고 [지금 실행]은 없음 · 설정 화면은 403', async ({ browser }) => {
  const ctx = await browserLogin(browser, 'staff1');
  try {
    const page = await ctx.newPage();
    await page.goto('/wp-admin/index.php');
    const widget = page.locator('#kplant-jobs-widget');
    await expect(widget.locator('li')).toHaveCount(2);
    await expect(widget).toContainText('상담 글 자동 삭제');
    await expect(widget).toContainText('칼럼 자동 등록');
    await expect(widget).toContainText('다음');
    // 상자 본문(.inside)에 단추·양식 없음(머리의 옮기기·접기 단추는 워드프레스 알림판 기본)
    await expect(page.locator('#kplant_jobs_widget .inside button, #kplant_jobs_widget .inside form')).toHaveCount(0);
    const res = await page.goto('/wp-admin/options-general.php?page=kplant-core-settings');
    expect(res?.status()).toBe(403);
  } finally {
    await ctx.close();
  }
});

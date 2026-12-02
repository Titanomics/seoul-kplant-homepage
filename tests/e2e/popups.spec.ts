/**
 * 홈 팝업(kplant-core Popups — 2026-11-27 대표 질문 "이벤트 팝업뜨는거는 어떻게 수정해? 진료일정이라든가").
 *
 * - 직원(staff1)이 관리 화면 [팝업]에서 그림·대체 글·주소·기간을 넣고 바로 게시 → 비로그인 한국어 홈(1440)에 창이 뜬다.
 *   외부 요청 0 · 쿠키 0 · 배치 밀림(layout-shift)에 팝업 없음 · 비모달 대화상자(제목 = 이름) · 열리면 초점 · Tab 순서 · Esc 닫기.
 * - 닫기 = 이번 화면만 · 오늘 하루 보지 않기 = localStorage 'kplant-popup-hide:{번호}' = 서울 날짜만, 다음 날 다시 뜨고 옛 값 지움.
 * - 휴대폰 390×844: 하단 바 위 카드 하나씩, 화면 30% 이하, 가로 넘침 없음, 닫으면 다음 창.
 * - 기간: 서버(X-Kplant-Now — dev/mu-plugins/kplant-hours-test.php)로 시작 전·끝일 뒤 HTML 없음, 캐시된 HTML 이어도 브라우저 날짜가 끝일 뒤면 숨김.
 * - 금지 표현(AD_BANNED 와 같은 식)이 있으면 임시글로 저장 + 알림, 홈에 안 뜬다. 외국어 언어 홈·다른 쪽에는 없다.
 * 빠른 준비·정리는 dev/mu-plugins/kplant-popup-test.php(관리자 REST, 로컬 전용). 끝나면 팝업을 모두 지운다(뒤 시험의 홈에 남지 않게).
 * 환경 변수 KPLANT_POPUP_SHOTS 에 폴더를 주면 관리자 매뉴얼용 캡처를 그 폴더에 남긴다(CI 는 안 줌).
 */
import { expect, test, type Browser, type BrowserContext, type Locator, type Page } from '@playwright/test';
import { mkdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { analyzePage } from '../../tools/verify/src/checks';
import { AD_BANNED } from './ad-rules';
import { login, restDelete, restPost, type Actor } from './wp';

const SHOTS = process.env.KPLANT_POPUP_SHOTS ?? '';
const TITLE = '12월 진료일정 안내(예시)';
const ALT = '12월 진료일정 안내(예시). 12월 25일(금) 성탄절 휴진. 12월 31일(목) 오전 진료 9시~13시. 매주 월요일 정기 휴진.';

/** 서울 날짜 'YYYY-MM-DD'(오늘 + offset 일). */
function kst(offset = 0): string {
  return new Date(Date.now() + 9 * 3600_000 + offset * 86_400_000).toISOString().slice(0, 10);
}

/** 서울 그날 정오(ISO, +09:00) — X-Kplant-Now·브라우저 시계. */
function noon(day: string): string {
  return `${day}T12:00:00+09:00`;
}

let admin: Actor;

async function clearPopups() {
  const r = await restDelete(admin, '/kplant-popup-test/v1/popups');
  expect(r.status, '팝업 정리').toBe(200);
}

async function makePopup(p: { title: string; text: string; link?: string; start?: string; end: string; order?: number; image?: boolean; image_png?: string; status?: string }) {
  const r = await restPost(admin, '/kplant-popup-test/v1/popups', p);
  expect(r.status, `팝업 만들기 ${p.title}`).toBe(200);
  expect(r.body.status, `${p.title} 상태`).toBe(p.status ?? 'publish');
  return r.body as { id: number; status: string; image: number };
}

async function browserLogin(browser: Browser, baseURL: string, user: string, viewport = { width: 1440, height: 900 }): Promise<Page> {
  const ctx = await browser.newContext({ baseURL, viewport });
  const page = await ctx.newPage();
  await page.goto('/wp-login.php');
  await page.fill('#user_login', user);
  await page.fill('#user_pass', 'password');
  await page.click('#wp-submit');
  await page.waitForURL(/\/wp-admin\//);
  return page;
}

/** 쿠키 없는 비로그인 창 + 요청 주소 모으기. */
async function visitor(browser: Browser, baseURL: string, viewport: { width: number; height: number }) {
  const ctx = await browser.newContext({ baseURL, viewport, storageState: { cookies: [], origins: [] } });
  const page = await ctx.newPage();
  const requests: string[] = [];
  page.on('request', (r) => requests.push(r.url()));
  return { ctx, page, requests };
}

/**
 * 로컬은 consult 시험 때문에 KBoard 가 켜져 있어 모든 쪽에 카카오 우편번호 스크립트(t1.daumcdn.net)·세션 쿠키(PHPSESSID)가 나온다 — 운영은 KBoard
 * 미설치(runbook §3-2, privacy.spec.ts 와 같은 처리). 그것만 빼고 본다: 팝업이 더하는 외부 요청·쿠키는 0 이어야 한다.
 */
const KBOARD_LOCAL_HOST = /(^|\.)daumcdn\.net$/;
const KBOARD_LOCAL_COOKIE = /^(PHPSESSID|kboard_)/;

function external(requests: string[], baseURL: string): string[] {
  const origin = new URL(baseURL).origin;
  return requests.filter((u) => !u.startsWith('data:') && !u.startsWith('blob:') && new URL(u).origin !== origin && !KBOARD_LOCAL_HOST.test(new URL(u).hostname));
}

async function cookies(ctx: BrowserContext): Promise<string[]> {
  return (await ctx.cookies()).map((c) => c.name).filter((n) => !KBOARD_LOCAL_COOKIE.test(n));
}

async function storage(page: Page): Promise<Record<string, string>> {
  return page.evaluate(() => Object.fromEntries(Object.keys(localStorage).map((k) => [k, localStorage.getItem(k) ?? ''])));
}

/** 매뉴얼 캡처 — 빨간 번호(누르는 순서)를 붙여 찍고 뗀다. */
async function shot(page: Page, name: string, marks: Locator[] = [], opts: { fullPage?: boolean; clip?: Locator } = {}) {
  if (!SHOTS) return;
  mkdirSync(SHOTS, { recursive: true });
  // 이 절과 무관한 관리 화면 알림(Rank Math 안내 등)은 그림에서 가린다 — 우리 안내·고칠 점·저장 알림만 남긴다.
  await page.evaluate(() => {
    const st = document.createElement('style');
    st.className = 'kplant-shot-mark';
    st.textContent = '.notice:not(#message):not(.kplant-popup-guide):not(.kplant-popup-problems),.update-nag{display:none!important}';
    document.head.appendChild(st);
  });
  const boxes = [];
  for (const m of marks) boxes.push(await m.boundingBox());
  await page.evaluate(
    (list) =>
      list.forEach((b, i) => {
        if (!b) return;
        const d = document.createElement('div');
        d.className = 'kplant-shot-mark';
        d.textContent = String(i + 1);
        d.setAttribute(
          'style',
          `position:absolute;z-index:2147483647;left:${Math.max(2, b.x + window.scrollX - 14)}px;top:${Math.max(2, b.y + window.scrollY - 14)}px;width:28px;height:28px;border-radius:50%;background:#d1242f;color:#fff;font:700 16px/28px sans-serif;text-align:center;box-shadow:0 0 0 2px #fff`,
        );
        document.body.appendChild(d);
        const r = document.createElement('div');
        r.className = 'kplant-shot-mark';
        r.setAttribute('style', `position:absolute;z-index:2147483646;left:${b.x + window.scrollX - 3}px;top:${b.y + window.scrollY - 3}px;width:${b.width + 6}px;height:${b.height + 6}px;border:3px solid #d1242f;border-radius:6px;pointer-events:none`);
        document.body.appendChild(r);
      }),
    boxes,
  );
  const clip = opts.clip ? await opts.clip.boundingBox() : null;
  await page.evaluate(() => new Promise((r) => requestAnimationFrame(() => requestAnimationFrame(() => r(null)))));
  await page.waitForTimeout(400);
  await page.screenshot({ path: join(SHOTS, name), fullPage: opts.fullPage ?? false, ...(clip ? { clip } : {}) });
  await page.evaluate(() => document.querySelectorAll('.kplant-shot-mark').forEach((n) => n.remove()));
}

/** 진료일정 안내 예시 그림(PNG) — 외부 자원 없이 브라우저로 그린다. */
async function scheduleImage(browser: Browser, file: string): Promise<string> {
  const ctx = await browser.newContext({ viewport: { width: 600, height: 480 }, deviceScaleFactor: 1 });
  const page = await ctx.newPage();
  await page.setContent(`<!doctype html><html lang="ko"><body style="margin:0;font-family:'Malgun Gothic','Apple SD Gothic Neo',sans-serif;background:#f0f9fd;color:#1c1c1b">
    <div style="padding:36px 40px">
      <div style="font-size:18px;font-weight:700;color:#0074a6">삼성아이웰소아청소년과 · 예시 그림</div>
      <div style="margin-top:8px;font-size:40px;font-weight:800;color:#153b7a">12월 진료일정 안내</div>
      <div style="margin-top:28px;background:#fff;border-radius:16px;padding:24px 28px;font-size:24px;line-height:1.8;border:2px solid #153b7a">
        <div><b style="color:#b42318">12월 25일(금)</b> 성탄절 휴진</div>
        <div><b style="color:#153b7a">12월 31일(목)</b> 오전 진료 9시~13시</div>
        <div><b>매주 월요일</b> 정기 휴진</div>
      </div>
      <div style="margin-top:24px;font-size:18px;color:#6d6d6d">자세한 진료시간은 홈페이지 진료시간 표를 봐 주세요.</div>
    </div></body></html>`);
  await page.screenshot({ path: file });
  await ctx.close();
  return file;
}

test.describe.configure({ mode: 'serial' });

test.beforeAll(async ({ baseURL }) => {
  admin = await login(baseURL!, 'admin');
  await clearPopups();
});

test.afterAll(async () => {
  await clearPopups();
  await admin.ctx.dispose();
});

test('팝업 없음 — 홈에 팝업 HTML·CSS·JS 를 싣지 않는다', async ({ browser, baseURL }) => {
  const v = await visitor(browser, baseURL!, { width: 1440, height: 900 });
  try {
    await v.page.goto('/', { waitUntil: 'networkidle' });
    const html = await v.page.content();
    expect(html).not.toContain('data-kplant-popups');
    expect(v.requests.filter((u) => /\/assets\/popup\.(css|js)/.test(u))).toEqual([]);
  } finally {
    await v.ctx.close();
  }
});

test('직원(staff1)이 관리 화면 [팝업]에서 그림·대체 글·주소·기간을 넣고 바로 게시 → 비로그인 홈(1440)에 뜬다 · 외부 요청 0 · 쿠키 0 · 배치 밀림 없음', async ({ browser, baseURL }, testInfo) => {
  const image = await scheduleImage(browser, testInfo.outputPath('schedule-example.png'));
  const start = kst(0);
  const end = kst(7);
  const staff = await browserLogin(browser, baseURL!, 'staff1');
  let id = 0;
  try {
    await staff.goto('/wp-admin/');
    const menu = staff.locator('#adminmenu a.menu-top', { hasText: '팝업' });
    await expect(menu, '왼쪽 메뉴 [팝업]').toHaveCount(1);
    await menu.click();
    await expect(staff.locator('h1.wp-heading-inline')).toHaveText('팝업');
    const add = staff.locator('a.page-title-action', { hasText: '새 팝업' });
    await add.click();
    await expect(staff.locator('h1.wp-heading-inline')).toHaveText('새 팝업 올리기');
    // 편집 화면 스크립트(미디어 창)가 다 붙기 전에 누르면 링크 주소(옛 업로드 화면)로 넘어간다 — 붙을 때까지 기다린다.
    await staff.waitForLoadState('load');
    await staff.waitForFunction(() => !!(window as any).wp?.media?.featuredImage && !!(window as any).jQuery?.isReady);
    await expect(staff.locator('.kplant-popup-guide')).toContainText('진료시간');
    await staff.fill('#title', TITLE);
    await staff.getByLabel('글(필수)').fill(ALT);
    await staff.getByLabel('누르면 갈 주소(선택)').fill('/notices/');
    await expect(staff.getByLabel('게시 시작일'), '시작일 기본 = 오늘').toHaveValue(start);
    await staff.getByLabel('게시 끝일(필수)').fill(end);
    await staff.getByLabel('보이는 순서').fill('1');

    // 그림: 대표 이미지 칸 → 미디어 창에서 올리기 → 팝업 그림으로 쓰기.
    await staff.locator('#set-post-thumbnail').click();
    const modal = staff.locator('.media-modal:visible');
    await expect(modal).toBeVisible({ timeout: 30_000 });
    await modal.locator('#menu-item-upload').click();
    const [chooser] = await Promise.all([staff.waitForEvent('filechooser'), modal.locator('.upload-ui .browser').first().click()]);
    await chooser.setFiles(image);
    const select = modal.locator('button.media-button-select');
    await expect(select).toBeEnabled({ timeout: 60_000 });
    await expect(select).toHaveText('팝업 그림 고르기');
    await select.click();
    await expect(staff.locator('#postimagediv img')).toBeVisible({ timeout: 30_000 });

    const publish = staff.locator('#publish');
    await shot(staff, '11-1-popup-edit.png', [staff.locator('#adminmenu a.menu-top', { hasText: '팝업' }), staff.locator('#title'), staff.locator('#kplant-popup-fields .form-table'), staff.locator('#postimagediv'), publish], { fullPage: true });
    await publish.click();
    await expect(staff.locator('#message')).toContainText('팝업을 게시했습니다');
    id = Number(new URL(staff.url()).searchParams.get('post'));
    expect(id, '글 번호').toBeGreaterThan(0);

    await staff.goto('/wp-admin/edit.php?post_type=kplant_popup');
    const row = staff.locator(`#post-${id}`);
    await expect(row.locator('.column-kplant_popup_state')).toHaveText('홈에 보이는 중');
    await expect(row.locator('.column-kplant_popup_period')).toHaveText(`${start} ~ ${end}`);
    await row.hover();
    await row.locator('.row-actions').evaluate((e) => e.classList.add('visible'));
    await shot(staff, '11-2-popup-list.png', [row.locator('.column-kplant_popup_state'), row.locator('.row-actions .trash a')]);
  } finally {
    await staff.context().close();
  }

  const v = await visitor(browser, baseURL!, { width: 1440, height: 900 });
  try {
    await v.page.addInitScript(() => {
      (window as any).__shifts = [];
      new PerformanceObserver((list) => {
        for (const e of list.getEntries() as any[]) {
          (window as any).__shifts.push({ value: e.value, input: e.hadRecentInput, popup: (e.sources ?? []).some((s: any) => s.node && s.node.closest && s.node.closest('[data-kplant-popups]')) });
        }
      }).observe({ type: 'layout-shift', buffered: true });
    });
    await v.page.goto('/', { waitUntil: 'networkidle' });
    const dialog = v.page.getByRole('dialog', { name: TITLE });
    await expect(dialog).toBeVisible();
    await expect(dialog).toHaveAttribute('aria-modal', 'false');
    await expect(dialog, '열리면 창으로 초점').toBeFocused();
    const img = dialog.locator('img');
    await expect(img).toHaveAttribute('alt', ALT);
    await expect.poll(() => img.evaluate((i: HTMLImageElement) => i.complete && i.naturalWidth > 0)).toBe(true);
    await expect(dialog.locator('a.kplant-popup__media')).toHaveAttribute('href', `${new URL(baseURL!).origin}/notices/`);
    expect((await dialog.innerText()).match(AD_BANNED)?.[0] ?? null, '의료광고 금지 표현').toBeNull();

    const box = (await dialog.boundingBox())!;
    expect(box.width, 'PC 작은 창').toBeLessThanOrEqual(362);
    expect(box.y, '머리 아래').toBeGreaterThanOrEqual(100);
    const shifts = await v.page.evaluate(() => (window as any).__shifts as { value: number; input: boolean; popup: boolean }[]);
    expect(shifts.filter((s) => s.popup), '팝업이 원인인 배치 밀림 0').toEqual([]);
    expect(shifts.filter((s) => !s.input).reduce((a, s) => a + s.value, 0), 'CLS').toBeLessThan(0.1);
    await shot(v.page, '11-4-public-home-1440.png');

    // Tab: 그림 링크 → 오늘 하루 보지 않기 → 닫기 (창 안 순서).
    await v.page.keyboard.press('Tab');
    await expect(dialog.locator('a.kplant-popup__media')).toBeFocused();
    await v.page.keyboard.press('Tab');
    await expect(dialog.getByRole('button', { name: '오늘 하루 보지 않기' })).toBeFocused();
    await v.page.keyboard.press('Tab');
    await expect(dialog.getByRole('button', { name: '닫기' })).toBeFocused();
    // Esc = 닫기(이번 화면만) — 저장 없음, 초점은 문서로.
    await v.page.keyboard.press('Escape');
    await expect(dialog).toHaveCount(0);
    expect(await v.page.evaluate(() => document.activeElement === document.body)).toBe(true);
    expect(await storage(v.page)).toEqual({});

    // 다시 열면 다시 뜬다 → 닫기 단추.
    await v.page.reload({ waitUntil: 'networkidle' });
    await expect(dialog).toBeVisible();
    let sent = v.requests.length;
    await dialog.getByRole('button', { name: '닫기' }).click();
    await expect(dialog).toHaveCount(0);
    expect(await storage(v.page)).toEqual({});
    expect(v.requests.slice(sent), '닫기 — 요청 0').toEqual([]);

    // 오늘 하루 보지 않기 → 이 기기에 날짜만, 새로 열어도 안 뜸.
    await v.page.reload({ waitUntil: 'networkidle' });
    sent = v.requests.length;
    await dialog.getByRole('button', { name: '오늘 하루 보지 않기' }).click();
    await expect(dialog).toHaveCount(0);
    expect(v.requests.slice(sent), '오늘 하루 보지 않기 — 요청 0').toEqual([]);
    expect(await storage(v.page)).toEqual({ [`kplant-popup-hide:${id}`]: kst(0) });
    await v.page.reload({ waitUntil: 'networkidle' });
    await expect(v.page.locator('[data-kplant-popups]')).toBeHidden();
    await expect(dialog).toHaveCount(0);

    expect(external(v.requests, baseURL!), '외부 요청 0').toEqual([]);
    expect(await cookies(v.ctx), '쿠키 0').toEqual([]);

    // 크롤러 눈 검증(verify analyzePage)도 이 홈에서 팝업 때문에 생긴 실패가 없다.
    const html = await (await v.ctx.request.get('/')).text();
    const issues = analyzePage(`${new URL(baseURL!).origin}/`, html, new URL(baseURL!).origin).issues.filter((i) => i.level === 'fail');
    expect(issues.filter((i) => ['popup-alt', 'img-alt', 'h1'].includes(i.check))).toEqual([]);
  } finally {
    await v.ctx.close();
  }

  // 다음 날(서버·브라우저 모두) — 다시 뜨고 어제 값은 지워진다. 같은 기기 저장소를 이어 쓴다.
  const next = await visitor(browser, baseURL!, { width: 1440, height: 900 });
  try {
    await next.page.goto('/', { waitUntil: 'networkidle' });
    await next.page.evaluate(([key, day]) => localStorage.setItem(key, day), [`kplant-popup-hide:${id}`, kst(0)]);
    await next.page.reload({ waitUntil: 'networkidle' });
    await expect(next.page.getByRole('dialog', { name: TITLE }), '오늘은 안 뜸').toHaveCount(0);
    await next.ctx.setExtraHTTPHeaders({ 'X-Kplant-Now': noon(kst(1)) });
    await next.page.clock.install({ time: new Date(noon(kst(1))) });
    await next.page.reload({ waitUntil: 'networkidle' });
    await expect(next.page.getByRole('dialog', { name: TITLE }), '다음 날 다시 뜸').toBeVisible();
    expect(await storage(next.page), '어제 값 지움').toEqual({});
  } finally {
    await next.ctx.close();
  }
});

test('휴대폰 390×844 — 하단 바 위 카드 하나씩, 화면 30% 이하, 가로 넘침 없음, 닫으면 다음 창으로 초점', async ({ browser, baseURL }, testInfo) => {
  await clearPopups();
  const png = readFileSync(await scheduleImage(browser, testInfo.outputPath('schedule-example.png'))).toString('base64');
  await makePopup({ title: TITLE, text: ALT, link: '/notices/', end: kst(7), order: 1, image: true, image_png: png });
  await makePopup({ title: '독감 예방접종 안내(예시)', text: '독감 예방접종은 진료시간에 접수합니다. 자세한 내용은 공지사항을 봐 주세요.', link: '/notices/', end: kst(7), order: 2 });
  const v = await visitor(browser, baseURL!, { width: 390, height: 844 });
  try {
    await v.page.goto('/', { waitUntil: 'networkidle' });
    const dialogs = v.page.getByRole('dialog');
    await expect(dialogs, '한 번에 하나').toHaveCount(1);
    const first = v.page.getByRole('dialog', { name: TITLE });
    await expect(first).toBeVisible();
    await expect(first).toBeFocused();
    await expect.poll(() => first.locator('img').evaluate((i: HTMLImageElement) => i.complete && i.naturalWidth > 0)).toBe(true);
    const vp = v.page.viewportSize()!;
    const box = (await first.boundingBox())!;
    expect(box.height / vp.height, '높이 30% 이하').toBeLessThanOrEqual(0.3);
    expect((box.width * box.height) / (vp.width * vp.height), '넓이 30% 이하').toBeLessThanOrEqual(0.3);
    const bar = await v.page.locator('.kplant-bottom-bar').boundingBox();
    expect(bar, '휴대폰 하단 바').not.toBeNull();
    expect(box.y + box.height, '하단 바(전화·길찾기)를 가리지 않음').toBeLessThanOrEqual(bar!.y + 0.5);
    expect(await v.page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), '가로 넘침 없음').toBe(true);
    await shot(v.page, '11-5-public-home-390.png');

    // 메뉴 드로어가 열린 동안 Esc 는 드로어 몫 — 팝업은 그대로 남는다(Neon P2).
    await v.page.locator('.kplant-drawer > summary').click();
    await expect(v.page.locator('.kplant-drawer')).toHaveAttribute('open', '');
    await v.page.keyboard.press('Escape');
    await expect(v.page.locator('.kplant-drawer[open]'), 'Esc → 드로어 닫힘').toHaveCount(0);
    await expect(first, '팝업은 그대로').toBeVisible();

    await first.getByRole('button', { name: '닫기' }).click();
    const second = v.page.getByRole('dialog', { name: '독감 예방접종 안내(예시)' });
    await expect(second).toBeVisible();
    await expect(second, '다음 창으로 초점').toBeFocused();
    await expect(second.getByRole('link', { name: '자세히 보기' })).toHaveAttribute('href', `${new URL(baseURL!).origin}/notices/`);
    const box2 = (await second.boundingBox())!;
    expect(box2.height / vp.height).toBeLessThanOrEqual(0.3);
    await v.page.keyboard.press('Escape');
    await expect(dialogs).toHaveCount(0);
    expect(external(v.requests, baseURL!), '외부 요청 0').toEqual([]);
    expect(await cookies(v.ctx)).toEqual([]);
  } finally {
    await v.ctx.close();
  }
});

test('넓은 PC(1440) — 여러 개면 나란히, 한 번에 최대 3개(순서 앞쪽) · 좁은 화면(1024)은 하나씩', async ({ browser, baseURL }) => {
  await clearPopups();
  for (const n of [4, 2, 1, 3]) await makePopup({ title: `안내 ${n}(예시)`, text: `안내 글 ${n}`, end: kst(7), order: n });
  const v = await visitor(browser, baseURL!, { width: 1440, height: 900 });
  try {
    await v.page.goto('/', { waitUntil: 'networkidle' });
    const dialogs = v.page.getByRole('dialog');
    await expect(dialogs).toHaveCount(3);
    expect(await dialogs.evaluateAll((els) => els.map((e) => e.getAttribute('aria-labelledby') && document.getElementById(e.getAttribute('aria-labelledby')!)!.textContent))).toEqual(['안내 1(예시)', '안내 2(예시)', '안내 3(예시)']);
    const boxes = await Promise.all((await dialogs.all()).map((d) => d.boundingBox()));
    for (let i = 1; i < boxes.length; i++) {
      expect(boxes[i]!.y, '같은 줄').toBeCloseTo(boxes[0]!.y, 0);
      expect(boxes[i]!.x, '겹치지 않고 오른쪽으로').toBeGreaterThanOrEqual(boxes[i - 1]!.x + boxes[i - 1]!.width);
    }
    await v.page.setViewportSize({ width: 1024, height: 768 });
    await expect(dialogs, '1280px 미만은 하나씩').toHaveCount(1);
    expect(await v.page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), '가로 넘침 없음').toBe(true);
  } finally {
    await v.ctx.close();
  }
});

test('기간 — 시작 전·끝일 뒤 서버 HTML 없음, 캐시된 HTML 이어도 브라우저 날짜가 끝일 뒤면 숨김', async ({ browser, baseURL }) => {
  await clearPopups();
  await makePopup({ title: '다음 주 안내(예시)', text: '다음 주 진료 안내', start: kst(1), end: kst(3) });
  const has = async (day: string) => {
    const ctx = await browser.newContext({ baseURL, storageState: { cookies: [], origins: [] }, extraHTTPHeaders: { 'X-Kplant-Now': noon(day) } });
    try {
      return (await (await ctx.request.get(`/?kplant_nc=${Date.now()}`)).text()).includes('다음 주 진료 안내');
    } finally {
      await ctx.close();
    }
  };
  expect(await has(kst(0)), '시작 전').toBe(false);
  expect(await has(kst(1)), '시작일').toBe(true);
  expect(await has(kst(3)), '끝일').toBe(true);
  expect(await has(kst(4)), '끝일 다음 날').toBe(false);

  await clearPopups();
  await makePopup({ title: '오늘까지 안내(예시)', text: '오늘까지 보이는 안내', end: kst(0) });
  const v = await visitor(browser, baseURL!, { width: 1440, height: 900 });
  try {
    await v.page.clock.install({ time: new Date(noon(kst(1))) }); // 서버는 오늘(HTML 에 창 있음) · 브라우저는 내일 = 캐시된 HTML 흉내
    const res = await v.page.goto('/', { waitUntil: 'networkidle' });
    expect(await res!.text(), '서버 HTML 에는 창이 있다').toContain('오늘까지 보이는 안내');
    await expect(v.page.getByRole('dialog'), '브라우저 날짜가 끝일 뒤 → 숨김').toHaveCount(0);
    await expect(v.page.locator('[data-kplant-popup]'), '창을 문서에서 뺀다').toHaveCount(0);
  } finally {
    await v.ctx.close();
  }
});

test('금지 표현("이벤트")이 있으면 직원이 게시를 눌러도 임시글로 저장 + 알림, 홈에 안 뜬다', async ({ browser, baseURL }) => {
  await clearPopups();
  const staff = await browserLogin(browser, baseURL!, 'staff1');
  try {
    await staff.goto('/wp-admin/post-new.php?post_type=kplant_popup');
    await staff.fill('#title', '연말 이벤트 안내');
    await staff.getByLabel('글(필수)').fill('연말 이벤트 안내');
    await staff.getByLabel('게시 끝일(필수)').fill(kst(3));
    await staff.locator('#publish').click();
    await staff.waitForLoadState('load');
    const draftId = Number(new URL(staff.url()).searchParams.get('post'));
    const notice = staff.locator('.kplant-popup-problems');
    await expect(notice).toContainText('게시하지 않고 임시글로 저장했습니다');
    await expect(notice).toContainText('"이벤트"');
    await expect(staff.locator('#message'), 'WP 기본 "게시됨" 알림 없음').toHaveCount(0);
    await shot(staff, '11-3-popup-banned.png', [notice]);
    await staff.goto('/wp-admin/edit.php?post_type=kplant_popup');
    await expect(staff.locator('td.column-kplant_popup_state').first()).toHaveText('임시글(안 보임)');

    // 알림 주소를 꾸며도 고정 문구만 — 모르는 코드는 버리고, 금지 표현 식에 맞지 않는 "걸린 말"은 보이지 않는다.
    const forged = new URLSearchParams({ post: String(draftId), action: 'edit', kplant_popup_problems: 'banned,zzz', kplant_popup_hit: '<img src=x onerror=alert(1)>' });
    await staff.goto(`/wp-admin/post.php?${forged}`);
    const forgedNotice = staff.locator('.kplant-popup-problems');
    await expect(forgedNotice.locator('li')).toHaveCount(1);
    await expect(forgedNotice).toContainText('의료광고에 쓸 수 없는 표현이 있습니다 — 다른 말로 바꿔 주세요.');
    await expect(forgedNotice.locator('img')).toHaveCount(0);
    expect(await forgedNotice.innerText()).not.toContain('onerror');
  } finally {
    await staff.context().close();
  }
  const ctx = await browser.newContext({ baseURL, storageState: { cookies: [], origins: [] } });
  try {
    expect(await (await ctx.request.get(`/?kplant_nc=${Date.now()}`)).text()).not.toContain('data-kplant-popups');
  } finally {
    await ctx.close();
  }
});

test('보이는 곳 = 한국어 홈만 — 외국어 언어 홈·다른 쪽에는 없다, 칼럼 봇은 [팝업] 메뉴 없음', async ({ browser, baseURL }) => {
  await clearPopups();
  await makePopup({ title: '안내(예시)', text: '한국어 홈 안내 글', end: kst(3) });
  const ctx: BrowserContext = await browser.newContext({ baseURL, storageState: { cookies: [], origins: [] } });
  try {
    expect(await (await ctx.request.get('/')).text()).toContain('한국어 홈 안내 글');
    for (const path of ['/guide/hours/', '/notices/']) {
      const res = await ctx.request.get(path);
      expect(res.status(), path).toBe(200);
      expect(await res.text(), path).not.toContain('data-kplant-popups');
    }
    let foreign = 0;
    for (const path of ['/en/', '/vi/', '/zh/']) {
      const res = await ctx.request.get(path);
      if (res.status() === 404) continue; // 아직 게시되지 않은 언어 홈
      expect(res.status(), path).toBe(200);
      expect(await res.text(), path).not.toContain('data-kplant-popups');
      foreign++;
    }
    expect(foreign, '게시된 외국어 언어 홈 1개 이상 확인').toBeGreaterThan(0);
  } finally {
    await ctx.close();
  }
  const bot = await login(baseURL!, 'columnbot');
  try {
    const res = await bot.ctx.get('/wp-admin/edit.php?post_type=kplant_popup', { maxRedirects: 0 });
    expect(res.status(), '칼럼 봇 팝업 목록 거부').toBe(403);
  } finally {
    await bot.ctx.dispose();
  }
});

/**
 * 편집기에서 kplant 자동 블록이 실제 모양으로 보이는지(대표 2026-11-27 "편집화면에서도 실제 모양이 보이게 고쳐줘") — kplant-core EditorBlocks.
 * 직원(staff1)이 게시된 쪽의 수정안을 만들어 편집기로 연다: 외국어 진료시간(/en/hours/)·외국어 예방접종(/en/vaccinations/)·한국어 진료시간(/guide/hours/).
 * "지원하지 않습니다"(core/missing) 0, 진료시간 표·원천 표·예약 단추가 편집기 안에 그 언어로 보인다. 직원에게는 이 덩어리가 옮기기·지우기 잠금,
 * 관리자는 지금처럼 지울 수 있다. 만든 수정안은 끝나면 지운다.
 */
import { expect, test, type Browser, type Page } from '@playwright/test';
import { closeWelcomeGuide, login, restDelete, restGet, type Actor } from './wp';

const MISSING = /지원하지 않습니다|include support for the/;

async function editorPage(browser: Browser, baseURL: string, user: string): Promise<Page> {
  const ctx = await browser.newContext({ baseURL, viewport: { width: 1440, height: 1000 } });
  const page = await ctx.newPage();
  await page.goto('/wp-login.php');
  await page.fill('#user_login', user);
  await page.fill('#user_pass', 'password'); // 로컬 시험 계정(dev/blueprint.json)
  await Promise.all([page.waitForURL(/wp-admin/), page.click('#wp-submit')]);
  return page;
}

async function idOf(admin: Actor, path: string): Promise<number> {
  const r = await restGet(admin, `/kplant/v1/pages/by-path?path=${encodeURIComponent(path)}`);
  expect(r.status, path).toBe(200);
  return Number(r.body.id);
}

/** 직원 수정안(PublishPress) 만들기 → 수정안 ID. */
async function revise(page: Page, id: number): Promise<number> {
  const res = await page.request.get(`/wp-admin/admin.php?page=rvy-revisions&post=${id}&action=revise`, { maxRedirects: 0 });
  const rev = Number((res.headers()['location'] ?? '').match(/[?&]post=(\d+)/)?.[1] ?? 0);
  expect(rev, `수정안 생성(응답 ${res.status()})`).toBeGreaterThan(0);
  return rev;
}

/** 편집기를 열고 자동 블록 미리보기가 다 그려질 때까지 기다린다 → 편집기 글자·자동 블록 수. */
async function openEditor(page: Page, id: number, ready: string) {
  await page.goto(`/wp-admin/post.php?post=${id}&action=edit`);
  await page.waitForSelector('iframe[name=editor-canvas]', { timeout: 120_000 });
  await closeWelcomeGuide(page);
  const canvas = page.frameLocator('iframe[name=editor-canvas]');
  await expect(canvas.locator(ready).first()).toBeVisible({ timeout: 120_000 });
  await expect(canvas.locator('.kplant-ssr .components-spinner')).toHaveCount(0, { timeout: 120_000 });
  return canvas;
}

/** 편집기 안 kplant 자동 블록의 잠금 판정(core/block-editor canRemoveBlock·canMoveBlock). */
async function locks(page: Page) {
  return page.evaluate(() => {
    const be = (window as any).wp.data.select('core/block-editor');
    const all: any[] = [];
    const walk = (ids: string[]) => ids.forEach((id) => { all.push(be.getBlock(id)); walk(be.getBlockOrder(id)); });
    walk(be.getBlockOrder());
    const kplant = all.filter((b) => b.name.startsWith('kplant/'));
    const text = all.filter((b) => b.name === 'core/paragraph');
    return {
      kplant: kplant.length,
      kplantRemovable: kplant.filter((b) => be.canRemoveBlock(b.clientId)).length,
      kplantMovable: kplant.filter((b) => be.canMoveBlock(b.clientId)).length,
      textRemovable: text.filter((b) => be.canRemoveBlock(b.clientId)).length,
      missing: all.filter((b) => b.name === 'core/missing').length,
    };
  });
}

test('직원 수정안 편집기 — 외국어 진료시간·예방접종·한국어 진료시간: "지원하지 않습니다" 0, 표·단추가 그 언어로, 자동 블록은 옮기기·지우기 잠금', async ({ browser, baseURL }) => {
  test.setTimeout(600_000);
  const admin = await login(baseURL!, 'admin');
  const page = await editorPage(browser, baseURL!, 'staff1');
  const made: number[] = [];
  let adminPage: Page | undefined;
  try {
    const cases = [
      { path: 'en/hours', ready: '.kplant-hours-table', expect: ['Opening hours', 'Tue–Fri', '+82-31-322-7799'] },
      { path: 'en/vaccinations', ready: '.kplant-source-table table', expect: ['Hepatitis B', 'KRW'] },
      { path: 'guide/hours', ready: '.kplant-hours-table', expect: ['진료시간', '화~금'] },
    ];
    const previews: string[] = [];
    page.on('response', (r) => {
      if (r.url().includes('/wp/v2/block-renderer/')) previews.push(`${r.status()} ${decodeURIComponent(r.url().replace(/^.*block-renderer\//, '')).slice(0, 80)}`);
    });
    for (const c of cases) {
      const rev = await revise(page, await idOf(admin, c.path));
      made.push(rev);
      const canvas = await openEditor(page, rev, c.ready);
      const text = (await canvas.locator('body').innerText()).replace(/\s+/g, ' ');
      expect(text, `${c.path} — 지원하지 않습니다 0`).not.toMatch(MISSING);
      for (const want of c.expect) expect(text, `${c.path} — ${want}`).toContain(want);
      if (c.path !== 'guide/hours') expect(await canvas.locator('.kplant-ssr .kplant-btn').count(), `${c.path} — 예약·전화 단추`).toBeGreaterThan(0);
      const l = await locks(page);
      expect(l.missing, `${c.path} — core/missing 0`).toBe(0);
      expect(l.kplant, `${c.path} — 자동 블록`).toBeGreaterThan(0);
      expect([l.kplantRemovable, l.kplantMovable], `${c.path} — 직원: 자동 블록 지우기·옮기기 잠금`).toEqual([0, 0]);
      // 외국어 쪽 문단은 잠기지 않는다(한국어 진료시간은 원래부터 바깥 그룹 contentOnly 잠금 — 직원은 글자만).
      if (c.path.startsWith('en/')) expect(l.textRemovable, `${c.path} — 문단은 잠기지 않음`).toBeGreaterThan(0);
      // 저장 형식 그대로: 편집기가 저장할 본문의 kplant 블록 주석 = 수정안 본문(잠금 기본값이 새어 나가지 않는다 — 원장 승인 지문 불변).
      const raw = (await restGet(admin, `/wp/v2/pages/${rev}?context=edit&_fields=content`)).body.content.raw as string;
      const edited = await page.evaluate(() => (window as any).wp.data.select('core/editor').getEditedPostContent() as string);
      const comments = (t: string) => t.match(/<!-- wp:kplant\/[^>]*-->/g) ?? [];
      expect(comments(edited), `${c.path} — 편집기 저장 본문의 kplant 블록 = 원래 본문`).toEqual(comments(raw));
      expect(edited, `${c.path} — 잠금 기본값이 본문에 없음`).not.toContain('kplantDefault');
    }
    expect(previews.length, '미리보기 요청').toBeGreaterThan(0);
    expect(previews.filter((p) => !p.startsWith('200 ')), '미리보기 요청은 모두 200').toEqual([]);
    // 관리자가 적어 둔 잠금·잠금 없는 블록 — 직원 편집기에서 읽고 다시 써도 글자 그대로(기본값과 겹쳐 지워지지 않는다).
    const roundTrip = await page.evaluate(() => {
      const { parse, serialize } = (window as any).wp.blocks;
      return [
        '<!-- wp:kplant/cta {"variant":"inline"} /-->',
        '<!-- wp:kplant/cta {"variant":"inline","lock":{"move":true,"remove":true}} /-->',
        '<!-- wp:kplant/source-table {"path":"guide/fees","head":"구분","filter":"예방접종"} /-->',
      ].map((t) => [t, serialize(parse(t))]);
    });
    for (const [want, got] of roundTrip) expect(got, '직원 편집기 왕복').toBe(want);
    // 관리자는 지금처럼(잠금 기본값 없음 — 잠금 해제 권한 kplant_unlock_blocks).
    adminPage = await editorPage(browser, baseURL!, 'admin');
    // 직원이 방금 연 수정안은 편집 잠금(다른 사람이 편집 중)이 남아 있으므로 관리자는 게시된 원래 쪽을 연다.
    await openEditor(adminPage, await idOf(admin, 'en/hours'), '.kplant-hours-table');
    const al = await locks(adminPage);
    expect([al.kplantRemovable, al.kplantMovable], '관리자: 자동 블록 지우기·옮기기 가능').toEqual([al.kplant, al.kplant]);
  } finally {
    for (const id of made) await restDelete(admin, `/wp/v2/pages/${id}?force=true`).catch(() => undefined);
    await adminPage?.context().close();
    await page.context().close();
  }
});

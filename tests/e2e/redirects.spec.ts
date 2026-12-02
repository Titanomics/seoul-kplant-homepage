/**
 * Task 10 — 옛 주소 301(크롤러 눈: 쿠키 없는 요청, 리다이렉트 따라가지 않음).
 *
 * 계획 Task 10 Step 2 E2E(`pnpm fixtures` 상태): config/redirects.csv 모든 행이 301 이고 Location 을 따라가면 200(실제 공개 URL).
 *   + Review Focus 3: 쿼리 붙은 옛 주소 /sub/sub01_04.html?ptype=view&idx=5566 도 301.
 *   + 공개 목적지 규칙: Location = 대상이 공개면 대상, 아니면 그 1차 허브(공개일 때), 아니면 홈.
 *   + 실제 있는 페이지·글은 건드리지 않음(새 주소는 200 그대로).
 * 시드 페이지 상태를 바꾼 시험은 끝에 되돌린다.
 */
import { readFileSync } from 'node:fs';
import { expect, request as playwrightRequest, test } from '@playwright/test';
import { login, restGet, restPost, type Actor } from './wp';
import { runFixtures } from '../../tools/fixtures';

test.describe.configure({ timeout: 600_000 });

interface Row {
  from_path: string;
  from_query: string;
  to_path: string;
}

const CSV = readFileSync(new URL('../../wp-content/plugins/kplant-core/config/redirects.csv', import.meta.url), 'utf8');
const ROWS: Row[] = CSV.split(/\r?\n/)
  .filter((l) => l.trim() !== '')
  .slice(1)
  .map((l) => {
    const [from_path, from_query, to_path] = l.split(',');
    return { from_path, from_query, to_path };
  });

let admin: Actor;

test.beforeAll(async ({ baseURL }) => {
  admin = await login(baseURL!, 'admin');
  // pnpm fixtures(로컬 전용)와 같은 함수 — 허브마다 공개 하위·진료시간·의료진·공지 11건·칼럼 1건(없을 때만 만든다).
  await runFixtures(baseURL!);
});

test.afterAll(async () => {
  await admin?.ctx.dispose();
});

interface Raw {
  status: number;
  location: string;
}

/** 쿠키 없는 요청(리다이렉트 따라가지 않음, 캐시 금지). */
async function raw(baseURL: string, pathAndQuery: string): Promise<Raw> {
  const ctx = await playwrightRequest.newContext({ baseURL, storageState: { cookies: [], origins: [] } });
  try {
    const res = await ctx.get(pathAndQuery, { headers: { 'Cache-Control': 'no-cache, no-store', Pragma: 'no-cache' }, maxRedirects: 0 });
    return { status: res.status(), location: res.headers()['location'] ?? '' };
  } finally {
    await ctx.dispose();
  }
}

/** 행 → 요청 주소: 빈칸·* = 쿼리 없이, 그 밖 = 그 쿼리 그대로. */
const requestOf = (r: Row) => r.from_path + (r.from_query === '' || r.from_query === '*' ? '' : `?${r.from_query}`);

/** 1차 허브 = 주소 첫 단계(고정 항목은 소속 허브 — Nav::FIXED). */
const FIXED_HUB: Record<string, string> = { notices: 'about', consult: 'guide', columns: 'health' };
const hubOf = (to: string) => {
  const first = to.split('/').filter(Boolean)[0] ?? '';
  return `/${FIXED_HUB[first] ?? first}/`;
};

test('CSV 모든 행 — 익명 301 · Location 은 같은 사이트 · 따라가면 200 · 공개 목적지 규칙(대상 → 1차 허브 → 홈)', async ({ baseURL }) => {
  const origin = new URL(baseURL!).origin;
  expect(ROWS.length).toBeGreaterThanOrEqual(70);
  const bad: string[] = [];
  const seen: string[] = [];
  const direct = new Map<string, number>();
  const status = async (p: string) => {
    if (!direct.has(p)) direct.set(p, (await raw(baseURL!, p)).status);
    return direct.get(p)!;
  };
  for (let i = 0; i < ROWS.length; i += 4) {
    await Promise.all(
      ROWS.slice(i, i + 4).map(async (r) => {
        const req = requestOf(r);
        const res = await raw(baseURL!, req);
        if (res.status !== 301) return void bad.push(`${req} → ${res.status}(301 아님)`);
        const loc = new URL(res.location, baseURL);
        if (loc.origin !== origin) return void bad.push(`${req} → 다른 사이트 ${res.location}`);
        const got = loc.pathname + loc.search;
        const follow = await raw(baseURL!, got);
        if (follow.status !== 200) return void bad.push(`${req} → ${got} → ${follow.status}(200 아님)`);
        // 공개 목적지 규칙: 대상이 익명 200 이면 대상 그대로, 아니면 1차 허브(익명 200 일 때), 아니면 홈.
        let want = r.to_path;
        if (want !== '/' && (await status(want)) !== 200) {
          const hub = hubOf(want);
          want = hub !== want && hub !== '//' && (await status(hub)) === 200 ? hub : '/';
        }
        if (got !== want) bad.push(`${req} → ${got}(기대 ${want}, 표 ${r.to_path})`);
        seen.push(`${req} → ${got}`);
      }),
    );
  }
  console.log(`redirects: ${seen.length}/${ROWS.length}행 301→200\n${seen.sort().join('\n')}`);
  expect(bad).toEqual([]);
});

test('Review Focus 3 — 쿼리 붙은 옛 주소 /sub/sub01_04.html?ptype=view&idx=5566 도 301 → /notices/ → 200 (모바일·다른 공지·쿼리 순서·추적 쿼리)', async ({ baseURL }) => {
  const cases: [string, string][] = [
    ['/sub/sub01_04.html?ptype=view&idx=5566', '/notices/'],
    ['/sub/sub01_04.html?idx=5566&ptype=view', '/notices/'],
    ['/m/sub/sub01_04.html?ptype=view&idx=5566', '/notices/'],
    ['/m/sub01_04.html?ptype=view&idx=5566', '/notices/'],
    ['/sub/sub01_04.html?ptype=view&idx=1', '/notices/'],
    ['/sub/sub01_04.html?page=2', '/notices/'],
    ['/sub/sub04_00.html?utm_source=naver', '/growth/'],
  ];
  for (const [from, to] of cases) {
    const res = await raw(baseURL!, from);
    expect(res.status, from).toBe(301);
    const loc = new URL(res.location, baseURL);
    expect(loc.pathname + loc.search, from).toBe(to);
    expect((await raw(baseURL!, to)).status, to).toBe(200);
  }
});

test('실제 있는 페이지·글·목록은 건드리지 않음 · 표에 없는 옛 꼴 주소는 404 그대로', async ({ baseURL }) => {
  const posts = await restGet(admin, '/wp/v2/posts?status=publish&per_page=1&_fields=link');
  expect(posts.status).toBe(200);
  const post = new URL(posts.body[0].link).pathname;
  for (const p of ['/', '/growth/', '/checkup/infant-checkup/', '/notices/', '/guide/hours/', post]) {
    expect((await raw(baseURL!, p)).status, p).toBe(200);
  }
  expect((await raw(baseURL!, '/sub/sub99_99.html')).status).toBe(404);
  expect((await raw(baseURL!, '/m/sub/sub99_99.html')).status).toBe(404);
});

test('공개 목적지 규칙(실제 응답) — 대상을 비공개로 바꾸면 301 이 1차 허브로, 되돌리면 대상으로', async ({ baseURL }) => {
  const found = await restGet(admin, `/kplant/v1/pages/by-path?path=${encodeURIComponent('checkup/infant-checkup')}`);
  expect(found.status).toBe(200);
  const id = Number(found.body.id);
  expect(String(found.body.status)).toBe('publish');
  const loc = async (p: string) => {
    const r = await raw(baseURL!, p);
    expect(r.status, p).toBe(301);
    const u = new URL(r.location, baseURL);
    return u.pathname + u.search;
  };
  try {
    expect((await restPost(admin, `/wp/v2/pages/${id}`, { status: 'private' })).status).toBe(200);
    expect(await loc('/sub/sub03_01.html')).toBe('/checkup/');
    expect(await loc('/m/sub/sub03_01.html')).toBe('/checkup/');
    expect((await raw(baseURL!, '/checkup/')).status).toBe(200);
  } finally {
    expect((await restPost(admin, `/wp/v2/pages/${id}`, { status: 'publish' })).status).toBe(200);
  }
  expect(await loc('/sub/sub03_01.html')).toBe('/checkup/infant-checkup/');
});

/**
 * Task 13 — CLI `pnpm seed-pages [--only <path>]`(계정 seedbot). 가짜 fetch 로(실제 실행 확인은 9412 서버에서 관문을 거쳐).
 * - 대상 = .env 의 WP_URL(node:util parseEnv 로만 — 관문 tools/gate-target.mjs 와 같은 파서), http(s):// 절대 주소만(Task 1 한계 — setup-site 와 같은 검사).
 * - 인증 = .env 의 SEED_WP_USER·SEED_WP_APP_PASSWORD(응용 프로그램 비밀번호 — 출력하지 않는다).
 * - 게시 권한(publish_pages)이 있는 계정이면 거부 — seedbot(직원 역할)만.
 * - local_only 원고는 WP_URL 이 127.0.0.1 이 아니면 거부(--only 로 고르면 종료 코드 1, 전체 실행이면 건너뜀 안내).
 */
import { cpSync, mkdirSync, mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { describe, expect, it, vi } from 'vitest';
import { main } from '../src/cli';

const SECRET = 'abcd EFGH ijkl MNOP qrst UVWX';

function workspace(env: string): string {
  const dir = mkdtempSync(join(tmpdir(), 'seed-cli-'));
  mkdirSync(join(dir, 'content', 'pages'), { recursive: true });
  cpSync(new URL('../../../content/pages/_sample.md', import.meta.url), join(dir, 'content', 'pages', '_sample.md'));
  writeFileSync(join(dir, '.env'), env);
  return dir;
}

/** 가짜 워드프레스: implant(비공개 허브)만 있음. 응답은 Response. */
function fakeFetch(opts: { canPublish?: boolean } = {}) {
  const pages: { id: number; slug: string; parent: number; status: string; title: string; content: string; meta: any }[] = [
    { id: 4, slug: 'implant', parent: 0, status: 'private', title: '임플란트', content: '', meta: {} },
  ];
  const calls: { url: string; method: string; auth: string | null }[] = [];
  const json = (status: number, body: unknown) => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
  const impl = vi.fn(async (input: string | URL | Request, init?: RequestInit) => {
    const url = new URL(String(input));
    const method = init?.method ?? 'GET';
    calls.push({ url: url.href, method, auth: new Headers(init?.headers).get('authorization') });
    const p = url.pathname.replace(/^.*\/wp-json/, '');
    if (p === '/wp/v2/users/me') return json(200, { id: 9, slug: 'seedbot', capabilities: { edit_pages: true, publish_pages: !!opts.canPublish } });
    if (p === '/kplant/v1/pages/by-path') {
      let parent = 0;
      let found;
      for (const seg of (url.searchParams.get('path') ?? '').split('/')) {
        found = pages.find((x) => x.parent === parent && x.slug === seg);
        if (!found) return json(404, { code: 'kplant_page_not_found' });
        parent = found.id;
      }
      return json(200, { id: found!.id, status: found!.status, parent: found!.parent });
    }
    if (p === '/wp/v2/pages' && method === 'POST') {
      const d = JSON.parse(String(init?.body));
      const page = { id: 50 + pages.length, slug: d.slug, parent: d.parent, status: 'draft', title: d.title, content: d.content, meta: d.meta };
      pages.push(page);
      return json(201, { id: page.id, status: 'draft', meta: page.meta });
    }
    const m = /^\/wp\/v2\/pages\/(\d+)$/.exec(p);
    if (m) {
      const page = pages.find((x) => x.id === Number(m[1]))!;
      return json(200, { id: page.id, status: page.status, parent: page.parent, title: { raw: page.title }, content: { raw: page.content }, meta: page.meta });
    }
    return json(404, { code: 'rest_no_route' });
  });
  return { impl: impl as unknown as typeof fetch, calls, pages };
}

const LOCAL_ENV = `WP_URL=http://127.0.0.1:9412\nSEED_WP_USER=seedbot\nSEED_WP_APP_PASSWORD="${SECRET}"\n`;

function io(cwd: string, fetchImpl: typeof fetch) {
  const out: string[] = [];
  const err: string[] = [];
  return { io: { cwd, log: (s: string) => out.push(s), error: (s: string) => err.push(s), fetchImpl }, out, err };
}

describe('pnpm seed-pages — 로컬 실행', () => {
  it('--only implant/seed-sample → 초안 1개, 두 번째 실행은 차이만(만들기 0)', async () => {
    const dir = workspace(LOCAL_ENV);
    const wp = fakeFetch();
    const a = io(dir, wp.impl);
    expect(await main(['--only', 'implant/seed-sample'], a.io), a.err.join('\n')).toBe(0);
    expect(a.out.join('\n')).toMatch(/만듦.*implant\/seed-sample.*draft/);
    const b = io(dir, wp.impl);
    expect(await main(['--only', 'implant/seed-sample'], b.io), b.err.join('\n')).toBe(0);
    expect(b.out.join('\n')).toMatch(/있음.*implant\/seed-sample/);
    expect(wp.pages.filter((p) => p.slug === 'seed-sample')).toHaveLength(1);
    expect(wp.calls.filter((c) => c.method === 'POST')).toHaveLength(1);
    // 인증 = Basic seedbot:응용 프로그램 비밀번호. 출력에 비밀번호 없음.
    expect(wp.calls[0].auth).toBe(`Basic ${Buffer.from(`seedbot:${SECRET}`).toString('base64')}`);
    expect([...a.out, ...a.err, ...b.out, ...b.err].join('\n')).not.toContain(SECRET);
  });

  it('게시 권한(publish_pages)이 있는 계정 → 거부(만들기 0)', async () => {
    const dir = workspace(LOCAL_ENV);
    const wp = fakeFetch({ canPublish: true });
    const a = io(dir, wp.impl);
    expect(await main(['--only', 'implant/seed-sample'], a.io)).toBe(1);
    expect(a.err.join('\n')).toMatch(/게시 권한/);
    expect(wp.calls.filter((c) => c.method === 'POST')).toHaveLength(0);
  });

  it('--only 에 맞는 원고가 없으면 오류', async () => {
    const dir = workspace(LOCAL_ENV);
    const wp = fakeFetch();
    const a = io(dir, wp.impl);
    expect(await main(['--only', 'implant/nothing'], a.io)).toBe(1);
    expect(a.err.join('\n')).toMatch(/원고 없음|없다/);
  });
});

describe('local_only — WP_URL 이 127.0.0.1 이 아니면 거부', () => {
  it('운영 주소 + --only 로컬 전용 원고 → 종료 코드 1, 요청 0', async () => {
    const dir = workspace(`WP_URL=https://seoulkplant.kr\nSEED_WP_USER=seedbot\nSEED_WP_APP_PASSWORD="${SECRET}"\n`);
    const wp = fakeFetch();
    const a = io(dir, wp.impl);
    expect(await main(['--only', 'implant/seed-sample'], a.io)).toBe(1);
    expect(a.err.join('\n')).toMatch(/로컬 전용/);
    expect(wp.calls).toHaveLength(0);
  });

  it('운영 주소 + 전체 실행 → 로컬 전용 원고는 건너뜀(만들기 0)', async () => {
    const dir = workspace(`WP_URL=https://seoulkplant.kr\nSEED_WP_USER=seedbot\nSEED_WP_APP_PASSWORD="${SECRET}"\n`);
    const wp = fakeFetch();
    const a = io(dir, wp.impl);
    expect(await main([], a.io)).toBe(0);
    expect(a.out.join('\n')).toMatch(/거부.*implant\/seed-sample.*로컬 전용/);
    expect(wp.calls.filter((c) => c.method === 'POST')).toHaveLength(0);
  });
});

describe('WP_URL — http(s):// 절대 주소만, .env 를 parseEnv 로만', () => {
  it.each(['127.0.0.1:9412', 'localhost', 'kplant-prod', 'deploy@kplant-prod:/var/www', 'ftp://127.0.0.1', 'http://admin:pw@127.0.0.1:9412', 'http://seoulkplant.kr'])(
    'WP_URL=%s → 종료 코드 1, 요청 0',
    async (url) => {
      const dir = workspace(`WP_URL=${url}\nSEED_WP_USER=seedbot\nSEED_WP_APP_PASSWORD="${SECRET}"\n`);
      const wp = fakeFetch();
      const a = io(dir, wp.impl);
      expect(await main(['--only', 'implant/seed-sample'], a.io)).toBe(1);
      expect(wp.calls).toHaveLength(0);
    },
  );

  it('.env 에 WP_URL 이 없으면(프로세스 환경 변수는 보지 않는다) 오류', async () => {
    const dir = workspace(`SEED_WP_USER=seedbot\nSEED_WP_APP_PASSWORD="${SECRET}"\n`);
    const wp = fakeFetch();
    const a = io(dir, wp.impl);
    vi.stubEnv('WP_URL', 'http://127.0.0.1:9412');
    try {
      expect(await main(['--only', 'implant/seed-sample'], a.io)).toBe(1);
    } finally {
      vi.unstubAllEnvs();
    }
    expect(a.err.join('\n')).toMatch(/WP_URL/);
    expect(wp.calls).toHaveLength(0);
  });

  it('인증 값이 없으면 오류(요청 0)', async () => {
    const dir = workspace('WP_URL=http://127.0.0.1:9412\n');
    const wp = fakeFetch();
    const a = io(dir, wp.impl);
    expect(await main(['--only', 'implant/seed-sample'], a.io)).toBe(1);
    expect(a.err.join('\n')).toMatch(/SEED_WP_USER/);
    expect(wp.calls).toHaveLength(0);
  });

  it('인자 형식 — --only <path> 외에는 오류', async () => {
    const dir = workspace(LOCAL_ENV);
    const wp = fakeFetch();
    for (const argv of [['--only'], ['implant/seed-sample'], ['--publish'], ['--only', 'a', 'b']]) {
      const a = io(dir, wp.impl);
      expect(await main(argv, a.io), argv.join(' ')).toBe(1);
    }
    expect(wp.calls).toHaveLength(0);
  });
});

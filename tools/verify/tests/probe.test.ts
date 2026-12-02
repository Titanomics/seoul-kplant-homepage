/**
 * Task 14 — 카페24 실측 도구(pnpm probe-cafe24 <baseUrl>) 시험(가짜 fetch, 네트워크 없음).
 * 계획: GPTBot·ClaudeBot·OAI-SearchBot·Yeti·일반 브라우저 UA별 상태코드, REST 초안 1건 생성 후 삭제, 응답 헤더 기록.
 * 판정: 학습·검색 봇이 403 등으로 막히면 "대표 보고". 인증은 .env(WP_USER·WP_APP_PASSWORD)만, 출력에 비밀번호·인증 머리 없음.
 */
import { mkdtempSync, readdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterEach, describe, expect, it } from 'vitest';
import { main, PROBE_AGENTS, probeCafe24 } from '../probe-cafe24';

const BASE = 'http://127.0.0.1:9412';
const AUTH = { user: 'seedbot', appPassword: 'abcd efgh ijkl mnop qrst uvwx' };
const BASIC = Buffer.from(`${AUTH.user}:${AUTH.appPassword}`).toString('base64');

interface Call {
  url: string;
  method: string;
  ua: string;
  auth: string;
  body: string;
}

/** blockUa: 이 토큰이 UA 에 있으면 403(카페24 방화벽 흉내). */
function fake(opts: { blockUa?: string; createStatus?: number; deleteStatus?: number } = {}) {
  const calls: Call[] = [];
  const fetchImpl = (async (input: string | URL | Request, init?: RequestInit) => {
    const url = new URL(String(input));
    const h = new Headers(init?.headers);
    const call = { url: url.pathname + url.search, method: init?.method ?? 'GET', ua: h.get('user-agent') ?? '', auth: h.get('authorization') ?? '', body: String(init?.body ?? '') };
    calls.push(call);
    if (url.origin !== BASE) throw new Error('바깥 주소');
    if (opts.blockUa && call.ua.includes(opts.blockUa)) return new Response('Forbidden', { status: 403, headers: { server: 'nginx' } });
    if (url.pathname === '/wp-json/wp/v2/pages' && call.method === 'POST') {
      return new Response(JSON.stringify({ id: 77, status: 'draft' }), { status: opts.createStatus ?? 201, headers: { 'content-type': 'application/json' } });
    }
    if (url.pathname === '/wp-json/wp/v2/pages/77' && call.method === 'DELETE') {
      return new Response(JSON.stringify({ deleted: true }), { status: opts.deleteStatus ?? 200, headers: { 'content-type': 'application/json' } });
    }
    return new Response('ok', {
      status: 200,
      headers: { 'content-type': url.pathname.endsWith('.txt') ? 'text/plain; charset=utf-8' : 'text/html; charset=UTF-8', server: 'nginx', 'x-cache': 'MISS', 'set-cookie': 'secret=1' },
    });
  }) as typeof fetch;
  return { calls, fetchImpl };
}

const dirs: string[] = [];
afterEach(() => {
  for (const d of dirs.splice(0)) rmSync(d, { recursive: true, force: true });
});

describe('probeCafe24', () => {
  it('UA 5종(GPTBot·ClaudeBot·OAI-SearchBot·Yeti·일반 브라우저)마다 실제 UA 머리로 요청·상태코드·응답 헤더 기록', async () => {
    const f = fake();
    const r = await probeCafe24({ baseUrl: BASE, auth: AUTH, fetchImpl: f.fetchImpl });
    expect(PROBE_AGENTS.map((a) => a.name)).toEqual(['GPTBot', 'ClaudeBot', 'OAI-SearchBot', 'Yeti', '일반 브라우저']);
    for (const a of PROBE_AGENTS) {
      const mine = f.calls.filter((c) => c.ua === a.ua && c.method === 'GET');
      expect(mine.map((c) => c.url)).toEqual(expect.arrayContaining(['/', '/robots.txt', '/llms.txt']));
      expect(mine.every((c) => c.auth === '')).toBe(true); // 익명
    }
    const home = r.requests.find((q) => q.agent === 'GPTBot' && q.path === '/')!;
    expect(home.status).toBe(200);
    expect(home.headers.server).toBe('nginx');
    expect(home.headers['x-cache']).toBe('MISS');
    expect(home.headers['set-cookie']).toBe('(기록 안 함)');
    expect(r.ok).toBe(true);
  });

  it('REST 초안 1건 생성(draft) 후 영구 삭제, 인증은 Basic(.env 값)', async () => {
    const f = fake();
    const r = await probeCafe24({ baseUrl: BASE, auth: AUTH, fetchImpl: f.fetchImpl });
    const post = f.calls.filter((c) => c.method === 'POST');
    expect(post).toHaveLength(1);
    expect(post[0].url).toBe('/wp-json/wp/v2/pages');
    expect(JSON.parse(post[0].body).status).toBe('draft');
    expect(post[0].auth).toBe(`Basic ${BASIC}`);
    const del = f.calls.filter((c) => c.method === 'DELETE');
    expect(del.map((c) => c.url)).toEqual(['/wp-json/wp/v2/pages/77?force=true']);
    expect(r.rest).toMatchObject({ createStatus: 201, deleteStatus: 200, id: 77 });
  });

  it('학습 봇(GPTBot)이 403 → 판정 "대표 보고", ok=false', async () => {
    const r = await probeCafe24({ baseUrl: BASE, auth: AUTH, fetchImpl: fake({ blockUa: 'GPTBot' }).fetchImpl });
    const v = r.verdicts.find((x) => x.item.includes('GPTBot'))!;
    expect(v.result).toBe('대표 보고');
    expect(r.ok).toBe(false);
    expect(r.verdicts.find((x) => x.item.includes('ClaudeBot'))!.result).toBe('통과');
  });

  it('REST 초안 생성이 401 → 판정 실패(인증 머리 전달 확인), 삭제 요청 없음', async () => {
    const f = fake({ createStatus: 401 });
    const r = await probeCafe24({ baseUrl: BASE, auth: AUTH, fetchImpl: f.fetchImpl });
    expect(f.calls.some((c) => c.method === 'DELETE')).toBe(false);
    const v = r.verdicts.find((x) => x.item.startsWith('REST'))!;
    expect(v.result).not.toBe('통과');
    expect(v.note).toContain('Authorization');
    expect(r.ok).toBe(false);
  });

  it('결과 어디에도 비밀번호·인증 값이 없다', async () => {
    const r = await probeCafe24({ baseUrl: BASE, auth: AUTH, fetchImpl: fake().fetchImpl });
    const text = JSON.stringify(r);
    expect(text).not.toContain(AUTH.appPassword);
    expect(text).not.toContain(BASIC);
    expect(text).not.toContain('secret=1');
  });
});

describe('CLI', () => {
  const io = (cwd: string, fetchImpl: typeof fetch) => {
    const out: string[] = [];
    const err: string[] = [];
    return { out, err, io: { cwd, log: (s: string) => out.push(s), error: (s: string) => err.push(s), fetchImpl, now: () => new Date('2026-11-16T15:30:00Z') } };
  };
  const withEnv = (text: string) => {
    const d = mkdtempSync(join(tmpdir(), 'kplant-probe-'));
    dirs.push(d);
    writeFileSync(join(d, '.env'), text);
    return d;
  };

  it('운영 주소가 http:// 이면 요청 0·종료 1(https 만)', async () => {
    const f = fake();
    const t = io(withEnv('WP_USER=seedbot\nWP_APP_PASSWORD=x\n'), f.fetchImpl);
    expect(await main(['http://example.com'], t.io)).toBe(1);
    expect(f.calls).toEqual([]);
  });

  it('.env 에 인증이 없으면 요청 0·종료 1', async () => {
    const f = fake();
    const t = io(withEnv('WP_URL=http://127.0.0.1:9412\n'), f.fetchImpl);
    expect(await main([BASE], t.io)).toBe(1);
    expect(f.calls).toEqual([]);
    expect(t.err.join('\n')).toContain('WP_APP_PASSWORD');
  });

  it('정상 → 종료 0, reports/probe-cafe24-YYYYMMDD-HHMM.{json,md}, 판정표 출력', async () => {
    const cwd = withEnv(`WP_USER=${AUTH.user}\nWP_APP_PASSWORD="${AUTH.appPassword}"\n`);
    const t = io(cwd, fake().fetchImpl);
    expect(await main([BASE], t.io)).toBe(0);
    expect(readdirSync(join(cwd, 'reports')).sort()).toEqual(['probe-cafe24-20261117-0030.json', 'probe-cafe24-20261117-0030.md']);
    const md = readFileSync(join(cwd, 'reports', 'probe-cafe24-20261117-0030.md'), 'utf8');
    expect(md).toContain('| GPTBot');
    expect(md).toContain('판정');
    expect(t.out.join('\n') + md).not.toContain(AUTH.appPassword);
  });

  it('봇 차단이면 종료 1(대표 보고)', async () => {
    const cwd = withEnv(`WP_USER=${AUTH.user}\nWP_APP_PASSWORD="${AUTH.appPassword}"\n`);
    const t = io(cwd, fake({ blockUa: 'Yeti' }).fetchImpl);
    expect(await main([BASE], t.io)).toBe(1);
    expect(t.out.join('\n')).toContain('대표 보고');
  });
});

// Task 12 — WpClient: kplant-core 칼럼 수신 API 4개(state·attempt·media/import·columns/import)를 응용 프로그램 비밀번호(Basic)로 부른다.
import { describe, expect, it } from 'vitest';
import { createWpClient } from '../src/wp';

const SECRET = 'abcd EFGH ijkl MNOP qrst UVWX';

function recorder(reply: (url: string, init: RequestInit) => Response) {
  const calls: { url: string; method: string; auth: string | null; body: unknown }[] = [];
  const f = (async (input: string | URL, init: RequestInit = {}) => {
    const url = String(input);
    calls.push({
      url,
      method: init.method ?? 'GET',
      auth: new Headers(init.headers).get('authorization'),
      body: init.body ? JSON.parse(String(init.body)) : undefined,
    });
    return reply(url, init);
  }) as unknown as typeof fetch;
  return { f, calls };
}

const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json' } });

describe('createWpClient', () => {
  const basic = `Basic ${Buffer.from(`columnbot:${SECRET}`).toString('base64')}`;

  it('state·attempt·media/import·columns/import — 경로·메서드·본문·Basic 인증', async () => {
    const { f, calls } = recorder((url) => {
      if (url.endsWith('/columns/state')) return json({ imported: ['1'], attempts: { '2': '2026-11-16T00:00:00Z' } });
      if (url.endsWith('/columns/attempt')) return json({ ok: true });
      if (url.endsWith('/media/import')) return json({ id: 7, url: 'http://127.0.0.1:9413/wp-content/uploads/a.jpg', existing: false }, 201);
      return json({ id: 9, link: 'http://127.0.0.1:9413/columns/x/' }, 201);
    });
    const wp = createWpClient({ baseUrl: 'http://127.0.0.1:9413/', user: 'columnbot', appPassword: SECRET, fetch: f });
    expect(await wp.state()).toEqual({ imported: ['1'], attempts: { '2': '2026-11-16T00:00:00Z' } });
    await wp.recordAttempt('2', 'empty-body');
    expect(await wp.importMedia('https://postfiles.pstatic.net/a.jpg', '사진')).toEqual({ id: 7, url: 'http://127.0.0.1:9413/wp-content/uploads/a.jpg', existing: false });
    expect(await wp.importColumn({ logNo: '3', title: 't', contentHtml: '<p>x</p>', date: '2026-11-16T00:00:00.000Z', mediaIds: [7] })).toEqual({
      id: 9,
      link: 'http://127.0.0.1:9413/columns/x/',
      existing: false,
    });
    expect(calls.map((c) => [c.method, c.url])).toEqual([
      ['GET', 'http://127.0.0.1:9413/wp-json/kplant/v1/columns/state'],
      ['POST', 'http://127.0.0.1:9413/wp-json/kplant/v1/columns/attempt'],
      ['POST', 'http://127.0.0.1:9413/wp-json/kplant/v1/media/import'],
      ['POST', 'http://127.0.0.1:9413/wp-json/kplant/v1/columns/import'],
    ]);
    expect(calls.every((c) => c.auth === basic)).toBe(true);
    expect(calls[1].body).toEqual({ logNo: '2', reason: 'empty-body' });
    expect(calls[2].body).toEqual({ sourceUrl: 'https://postfiles.pstatic.net/a.jpg', alt: '사진' });
    expect(calls[3].body).toEqual({ logNo: '3', title: 't', contentHtml: '<p>x</p>', date: '2026-11-16T00:00:00.000Z', mediaIds: [7] });
  });

  it('columns/import 200 existing:true 는 그대로 existing', async () => {
    const { f } = recorder(() => json({ id: 9, link: '/columns/x/', existing: true }));
    const wp = createWpClient({ baseUrl: 'https://example.org', user: 'columnbot', appPassword: SECRET, fetch: f });
    expect(await wp.importColumn({ logNo: '3', title: 't', contentHtml: '', date: '', mediaIds: [] })).toEqual({ id: 9, link: '/columns/x/', existing: true });
  });

  it('비2xx 는 예외 — 경로·상태·오류 코드만, 비밀번호·인증 헤더 없음', async () => {
    const { f } = recorder(() => json({ code: 'rest_forbidden', message: '권한 없음' }, 403));
    const wp = createWpClient({ baseUrl: 'http://localhost:9412', user: 'columnbot', appPassword: SECRET, fetch: f });
    const err = await wp.state().then(
      () => null,
      (e: Error) => e,
    );
    expect(err?.message).toBe('columns/state HTTP 403 rest_forbidden');
    expect(`${err?.message}${err?.stack}`).not.toContain(SECRET);
    expect(`${err?.message}${err?.stack}`).not.toContain(Buffer.from(`columnbot:${SECRET}`).toString('base64'));
  });

  it('주소: http 는 루프백만, 그 밖은 https 만 / 사용자 정보·경로·쿼리 거부(요청 0) — 오류에 받은 값을 찍지 않음', () => {
    const make = (baseUrl: string) => () => createWpClient({ baseUrl, user: 'u', appPassword: SECRET, fetch: (async () => json({})) as unknown as typeof fetch });
    for (const ok of ['http://127.0.0.1:9412', 'http://localhost:9412/', 'http://[::1]:9412', 'https://www.example.org', 'https://www.example.org/wp/']) expect(make(ok)).not.toThrow();
    for (const bad of ['http://example.org', 'ftp://127.0.0.1', 'http://u:pw@127.0.0.1:9412', 'https://example.org/?x=1', 'https://example.org/#a', '127.0.0.1:9412', '']) {
      expect(make(bad)).toThrow();
      try {
        make(bad)();
      } catch (e) {
        if (bad.includes('pw@')) expect(String((e as Error).message)).not.toContain('pw@');
      }
    }
    expect(() => createWpClient({ baseUrl: 'http://127.0.0.1:9412', user: '', appPassword: SECRET })).toThrow(/WP_USER/);
    expect(() => createWpClient({ baseUrl: 'http://127.0.0.1:9412', user: 'u', appPassword: '' })).toThrow(/WP_APP_PASSWORD/);
  });
});

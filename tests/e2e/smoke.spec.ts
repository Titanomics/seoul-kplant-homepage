import { request as httpRequest } from 'node:http';
import { networkInterfaces } from 'node:os';
import { expect, test } from '@playwright/test';

/** 이 PC의 루프백이 아닌 주소(LAN·Tailscale 등). IPv6 링크 로컬(fe80::)은 범위 ID가 필요해 뺀다. */
function nonLoopbackAddresses(): string[] {
  return Object.values(networkInterfaces())
    .flat()
    .filter((a) => a && !a.internal && !a.address.toLowerCase().startsWith('fe80:'))
    .map((a) => a!.address);
}

/** POST 결과: HTTP 상태 코드, 또는 연결이 안 되면 오류 코드(ECONNREFUSED 등). */
function post(host: string, port: number, path: string): Promise<number | string> {
  return new Promise((done) => {
    const req = httpRequest({ host, port, path, method: 'POST', timeout: 10_000 }, (res) => {
      res.resume();
      done(res.statusCode ?? 0);
    });
    req.on('timeout', () => req.destroy(Object.assign(new Error('timeout'), { code: 'ETIMEDOUT' })));
    req.on('error', (e: NodeJS.ErrnoException) => done(e.code ?? e.message));
    req.end();
  });
}

test('로컬 전용 — 루프백이 아닌 이 PC 주소(LAN·Tailscale)로는 시험 러너에 닿지 않는다', async ({ baseURL }) => {
  const port = Number(new URL(baseURL!).port);
  const addresses = nonLoopbackAddresses();
  test.skip(addresses.length === 0, '루프백이 아닌 네트워크 주소가 없어 확인할 수 없다');
  const results = Object.fromEntries(
    await Promise.all(addresses.map(async (a) => [a, await post(a, port, '/wp-json/kplant-test/v1/run')] as const)),
  );
  // 연결 거부·끊김(문자열 오류 코드) 또는 403만 허용 — 200 등 응답이 오면 노출이다.
  const exposed = Object.entries(results).filter(([, r]) => typeof r === 'number' && r !== 403);
  expect(exposed, JSON.stringify(results)).toEqual([]);
});

test('홈 GET / → 200', async ({ request }) => {
  const res = await request.get('/');
  expect(res.status()).toBe(200);
});

test('GET /wp-json/ 의 timezone_string = Asia/Seoul', async ({ request }) => {
  const res = await request.get('/wp-json/');
  expect(res.status()).toBe(200);
  expect((await res.json()).timezone_string).toBe('Asia/Seoul');
});

test('없는 주소 GET /no-such-page-404-check → 404', async ({ request }) => {
  const res = await request.get('/no-such-page-404-check');
  expect(res.status()).toBe(404);
});

test('blueprint가 끝까지 실행됨 — 플러그인 5개 활성·테마 kplant(부모 twentytwentyfive)', async ({ request }) => {
  await request.get('/wp-login.php'); // 시험 쿠키
  const login = await request.post('/wp-login.php', {
    form: { log: 'admin', pwd: 'password', testcookie: '1' },
    maxRedirects: 0,
  });
  expect(login.status()).toBe(302);
  const nonce = await (await request.get('/wp-admin/admin-ajax.php?action=rest-nonce')).text();
  const headers = { 'X-WP-Nonce': nonce };

  const plugins = (await (await request.get('/wp-json/wp/v2/plugins', { headers })).json()) as {
    plugin: string;
    status: string;
  }[];
  const active = plugins.filter((p) => p.status === 'active').map((p) => p.plugin).sort();
  expect(active).toEqual(
    [
      'kplant-core/kplant-core',
      'kboard-comments/index',
      'kboard/index',
      'revisionary/revisionary',
      'seo-by-rank-math/rank-math',
    ].sort(),
  );

  const themes = (await (await request.get('/wp-json/wp/v2/themes?status=active', { headers })).json()) as {
    stylesheet: string;
    template: string;
  }[];
  expect(themes.map((t) => [t.stylesheet, t.template])).toEqual([['kplant', 'twentytwentyfive']]);
});

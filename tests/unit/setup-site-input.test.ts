/**
 * Task 9 — 허브 생성 도구(tools/setup-site.ts) 입력 안전(Task 1 남은 한계 — 스킴 없는 대상·ssh 별칭).
 * - 대상은 http(s):// 절대 주소만. 스킴 없는 값·~/.ssh/config 식 별칭·user@host:경로·사용자 정보 붙은 주소·쿼리·조각은 거부.
 * - 인증은 .env(git 밖)만, Task 1 과 같은 내장 파서(node:util parseEnv)로 읽는다. 프로세스 환경 변수는 보지 않는다. 비밀번호는 오류·로그에 안 나온다.
 * - CLI 는 잘못된 대상이면 네트워크 요청 없이 종료 코드 1.
 */
import { mkdtempSync, readFileSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { describe, expect, it, vi } from 'vitest';
import { main, parseBaseUrl, readCredentials, setupSite, sitemapHubs } from '../../tools/setup-site';

const SECRET = 'abcd EFGH ijkl MNOP qrst UVWX';

describe('parseBaseUrl — http(s) 절대 주소만', () => {
  it.each([
    ['http://127.0.0.1:9414', 'http://127.0.0.1:9414'],
    ['http://127.0.0.1:9414/', 'http://127.0.0.1:9414'],
    ['https://seoulkplant.kr', 'https://seoulkplant.kr'],
    ['HTTPS://Samsungkplant.com/', 'https://seoulkplant.kr'],
    ['https://example.com/wp/', 'https://example.com/wp'],
  ])('%s → %s', (input, out) => {
    expect(parseBaseUrl(input)).toBe(out);
  });

  it.each([
    [undefined, '없다'],
    ['', '없다'],
    ['seoulkplant.kr', 'http(s)://'],
    ['localhost', 'http(s)://'],
    ['127.0.0.1:9414', 'http(s)://'],
    ['kplant-prod', 'http(s)://'], // ~/.ssh/config Host 별칭 모양
    ['deploy@kplant-prod:/var/www', 'http(s)://'],
    ['//seoulkplant.kr', 'http(s)://'],
    ['ftp://seoulkplant.kr', 'http(s)://'],
    ['file:///etc/passwd', 'http(s)://'],
    ['http://admin:pw@seoulkplant.kr', '사용자 정보'],
    ['https://seoulkplant.kr/?x=1', '쿼리'],
    ['https://seoulkplant.kr/#a', '쿼리'],
    [' https://seoulkplant.kr', '공백'],
    ['https://samsung kplant.com', '공백'],
    ['http://', '주소 형식'],
  ])('%j 거부', (input, why) => {
    expect(() => parseBaseUrl(input as string | undefined)).toThrow(why);
  });
});

/**
 * Task 9 수정 1 — Codex T9-C01(P1): 평문 http:// 로 응용 프로그램 비밀번호(Basic 인증)를 보내지 않는다.
 * http:// 는 루프백 호스트(127.0.0.1·localhost·[::1])만, 그 밖은 https:// 만 — 요청 0 으로 거부(오류에 비밀번호·인증 머리 없음).
 */
describe('T9-C01 — http:// 는 루프백만, 그 밖의 호스트는 https:// 만(평문 인증 전송 0)', () => {
  it.each([
    ['http://127.0.0.1:9414', 'http://127.0.0.1:9414'],
    ['http://localhost:9414/', 'http://localhost:9414'],
    ['http://[::1]:9414', 'http://[::1]:9414'],
    ['HTTP://LOCALHOST:9414', 'http://localhost:9414'],
    ['https://example.test', 'https://example.test'],
    ['https://seoulkplant.kr/wp', 'https://seoulkplant.kr/wp'],
  ])('%s 통과 → %s', (input, out) => {
    expect(parseBaseUrl(input)).toBe(out);
  });

  it.each([
    'http://example.test',
    'http://seoulkplant.kr',
    'HTTP://Samsungkplant.com/',
    'http://example.test/wp',
    'http://127.0.0.1.evil.test',
    'http://localhost.evil.test:9414',
    'http://10.0.0.5:9414',
    'http://192.168.0.10',
    'http://[::2]:9414',
  ])('%s 거부 — "운영 주소는 https 만"', (input) => {
    expect(() => parseBaseUrl(input)).toThrow('운영 주소는 https 만');
  });

  it('setupSite 에 외부 http 주소를 바로 넘겨도 요청 0, 오류에 비밀번호·Basic 값 없음', async () => {
    const fetchImpl = vi.fn(async () => new Response('{}', { status: 200 }));
    const basic = Buffer.from(`admin:${SECRET}`).toString('base64');
    let err: unknown;
    try {
      await setupSite({ baseUrl: 'http://example.test', auth: { user: 'admin', appPassword: SECRET }, hubs: [], log: () => {}, fetchImpl: fetchImpl as unknown as typeof fetch });
    } catch (e) {
      err = e;
    }
    expect(err).toBeInstanceOf(Error);
    const text = `${(err as Error).message}\n${(err as Error).stack ?? ''}`;
    expect(text).toContain('운영 주소는 https 만');
    expect(fetchImpl).not.toHaveBeenCalled();
    for (const s of [SECRET, basic, 'Basic ']) expect(text).not.toContain(s);
  });

  it('루프백 http·외부 https 는 요청이 나간다(첫 요청 주소의 스킴 그대로)', async () => {
    for (const [baseUrl, first] of [
      ['http://127.0.0.1:9414', 'http://127.0.0.1:9414/wp-json/'],
      ['https://example.test', 'https://example.test/wp-json/'],
    ]) {
      const urls: string[] = [];
      const fetchImpl = vi.fn(async (url: string) => {
        urls.push(url);
        return new Response(JSON.stringify({ code: 'kplant_page_not_found' }), { status: 404 });
      });
      await setupSite({ baseUrl, auth: { user: 'admin', appPassword: SECRET }, hubs: [], log: () => {}, fetchImpl: fetchImpl as unknown as typeof fetch }).catch(() => {});
      expect(urls[0]?.startsWith(first), `${baseUrl} 첫 요청 ${urls[0]}`).toBe(true);
    }
  });

  it('CLI: 외부 http 주소 → 1, 요청 0, 출력에 비밀번호 없음', async () => {
    const cwd = mkdtempSync(join(tmpdir(), 'kplant-setup-'));
    writeFileSync(join(cwd, '.env'), `WP_USER=admin\nWP_APP_PASSWORD="${SECRET}"\n`);
    const out: string[] = [];
    const fetchImpl = vi.fn();
    const code = await main(['http://seoulkplant.kr'], { cwd, log: (s) => out.push(s), error: (s) => out.push(s), fetchImpl: fetchImpl as unknown as typeof fetch });
    expect(code).toBe(1);
    expect(fetchImpl).not.toHaveBeenCalled();
    expect(out.join('\n')).toContain('운영 주소는 https 만');
    expect(out.join('\n')).not.toContain(SECRET);
  });
});

/**
 * Task 9 수정 1 — Codex T9-C05(P2): 거부 오류에 받은 주소를 그대로 찍지 않는다(user:pass@ 가림, 스킴·호스트·포트만).
 * fixtures 와 같은 규칙인지 setup-site 도 시험으로 고정한다.
 */
describe('T9-C05 — setup-site 거부 오류·스택에 주소 속 비밀번호 0', () => {
  const SENTINEL = 'T9SENTINELpw7731';
  it.each([
    `http://admin:${SENTINEL}@seoulkplant.kr`,
    `https://admin:${SENTINEL}@seoulkplant.kr/?x=1`,
    `https://admin:${SENTINEL}@seoulkplant.kr:99999`,
    `http://admin:${SENTINEL}@`,
    `ftp://admin:${SENTINEL}@seoulkplant.kr`,
    `admin:${SENTINEL}@seoulkplant.kr`,
    `deploy:${SENTINEL}@kplant-prod:/var/www`,
    `//admin:${SENTINEL}@seoulkplant.kr`,
    `https://admin:${SENTINEL}@samsung kplant.com`,
  ])('%s 거부 — 오류·스택에 감시 문자열 없음', (input) => {
    let err: unknown;
    try {
      parseBaseUrl(input);
    } catch (e) {
      err = e;
    }
    expect(err, '거부').toBeInstanceOf(Error);
    expect(`${(err as Error).message}\n${(err as Error).stack ?? ''}`).not.toContain(SENTINEL);
  });

  it('주소로 읽히면 스킴·호스트·포트만 보이고 사용자 정보는 ***@', () => {
    expect(() => parseBaseUrl(`http://admin:${SENTINEL}@seoulkplant.kr:8080/wp`)).toThrow(/http:\/\/\*\*\*@seoulkdent\.com:8080(?!\/wp)/);
  });

  it('CLI 출력에도 없음', async () => {
    const cwd = mkdtempSync(join(tmpdir(), 'kplant-setup-'));
    writeFileSync(join(cwd, '.env'), `WP_USER=admin\nWP_APP_PASSWORD="${SECRET}"\n`);
    for (const input of [`https://admin:${SENTINEL}@seoulkplant.kr:99999`, `admin:${SENTINEL}@seoulkplant.kr`]) {
      const out: string[] = [];
      const fetchImpl = vi.fn();
      const code = await main([input], { cwd, log: (s) => out.push(s), error: (s) => out.push(s), fetchImpl: fetchImpl as unknown as typeof fetch });
      expect(code).toBe(1);
      expect(fetchImpl).not.toHaveBeenCalled();
      expect(out.join('\n')).not.toContain(SENTINEL);
    }
  });
});

describe('readCredentials — .env 원문을 node:util parseEnv 로만', () => {
  it('WP_USER·WP_APP_PASSWORD', () => {
    expect(readCredentials(`WP_URL=http://127.0.0.1:9412\nWP_USER=admin\nWP_APP_PASSWORD="${SECRET}"\n`)).toEqual({ user: 'admin', appPassword: SECRET });
  });

  it('둘 중 하나라도 없으면 오류 — 메시지에 비밀번호 없음', () => {
    expect(() => readCredentials('WP_USER=admin\n')).toThrow('WP_APP_PASSWORD');
    let msg = '';
    try {
      readCredentials(`WP_APP_PASSWORD=${SECRET}\n`);
    } catch (e) {
      msg = String(e);
    }
    expect(msg).toContain('WP_USER');
    expect(msg).not.toContain(SECRET);
  });

  it('프로세스 환경 변수는 보지 않는다', () => {
    vi.stubEnv('WP_USER', 'admin');
    vi.stubEnv('WP_APP_PASSWORD', SECRET);
    try {
      expect(() => readCredentials('')).toThrow('WP_USER');
    } finally {
      vi.unstubAllEnvs();
    }
  });
});

describe('sitemapHubs — content/sitemap.json 의 kind hub(최상위) 7개, 메뉴 순서', () => {
  it('1차 허브 7개(병원 의견 2026-11-19 — 발달·언어 삭제, 성장·성조숙증 앞으로)', () => {
    const json = JSON.parse(readFileSync(new URL('../../content/sitemap.json', import.meta.url), 'utf8'));
    expect(sitemapHubs(json).map((h) => h.path)).toEqual(['about', 'guide', 'growth', 'checkup', 'allergy', 'adult', 'health']);
    expect(sitemapHubs(json)[0]).toEqual({ path: 'about', title: '병원소개', menu_order: 1 });
  });
});

describe('CLI main — 잘못된 대상·인증이면 요청 없이 1', () => {
  const run = async (argv: string[], env: string | null) => {
    const cwd = mkdtempSync(join(tmpdir(), 'kplant-setup-'));
    if (env !== null) writeFileSync(join(cwd, '.env'), env);
    const out: string[] = [];
    const fetchImpl = vi.fn();
    const code = await main(argv, { cwd, log: (s) => out.push(s), error: (s) => out.push(s), fetchImpl: fetchImpl as unknown as typeof fetch });
    return { code, out: out.join('\n'), fetchImpl };
  };

  it('대상 없음·스킴 없음·별칭 → 1, 요청 0', async () => {
    for (const argv of [[], ['seoulkplant.kr'], ['kplant-prod'], ['http://127.0.0.1:9414', 'extra']]) {
      const r = await run(argv, `WP_USER=admin\nWP_APP_PASSWORD=${SECRET}\n`);
      expect(r.code, argv.join(' ')).toBe(1);
      expect(r.fetchImpl).not.toHaveBeenCalled();
      expect(r.out).not.toContain(SECRET);
    }
  });

  it('.env 없음·인증 빠짐 → 1, 요청 0, 비밀번호 출력 없음', async () => {
    for (const env of [null, 'WP_USER=admin\n', `WP_APP_PASSWORD=${SECRET}\n`]) {
      const r = await run(['http://127.0.0.1:9414'], env);
      expect(r.code).toBe(1);
      expect(r.fetchImpl).not.toHaveBeenCalled();
      expect(r.out).not.toContain(SECRET);
    }
  });
});

describe('package.json 스크립트', () => {
  it('setup-site·fixtures', () => {
    const pkg = JSON.parse(readFileSync(new URL('../../package.json', import.meta.url), 'utf8'));
    expect(pkg.scripts['setup-site']).toBe('tsx tools/setup-site.ts');
    expect(pkg.scripts.fixtures).toBe('tsx tools/fixtures.ts');
  });
});

// Task 12 — CLI `pnpm column-sync [--publish] [--backfill]`: 기본 미리보기, 게시 전환 조건(allowCategories 비어 있지 않음 + --publish),
// .env 는 관문(tools/gate-target.mjs)과 같은 파서(node:util parseEnv), 사본(fixture)·로컬 설정 덮어쓰기는 루프백 WP_URL 에서만, 비밀번호 출력 0.
import { mkdtempSync, readFileSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { describe, expect, it } from 'vitest';
import { CONFIG_PATH, fixtureFetch, loadConfig, main, parseArgs, readEnv } from '../src/cli';

const FIXTURES = fileURLToPath(new URL('./fixtures', import.meta.url));
const SECRET = 'Zx9q Wv7m Ab3c Kd5e Lf1g Hp2r';

/** 옛 gfph 사본(fixtures/gfph-rss.xml·post-*.html)으로 도는 시험용 설정 파일 — 허용 분류·제외는 비움(운영 config.json 은 samsungkplant, 2026-11-25). */
function gfphConfigFile(over: Record<string, unknown> = {}): string {
  const dir = mkdtempSync(join(tmpdir(), 'column-sync-gfph-'));
  const file = join(dir, 'gfph.json');
  writeFileSync(file, JSON.stringify({ ...loadConfig(), blogId: 'gfph', rss: 'https://rss.blog.naver.com/gfph.xml', allowCategories: [], excludeLogNos: [], ...over }));
  return file;
}

const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status, headers: { 'content-type': 'application/json' } });

/** WP 쪽 가짜 서버(요청 기록). 네이버 주소가 오면 시험 실패(네트워크 0 확인용). */
function fakeWp() {
  const calls: { method: string; url: string; body?: any; auth: string | null }[] = [];
  let seq = 0;
  const f = (async (input: string | URL, init: RequestInit = {}) => {
    const url = String(input);
    if (/naver\.com|pstatic\.net/.test(url)) throw new Error(`네트워크 요청 금지: ${url}`);
    const body = init.body ? JSON.parse(String(init.body)) : undefined;
    calls.push({ method: init.method ?? 'GET', url, body, auth: new Headers(init.headers).get('authorization') });
    if (url.endsWith('/columns/state')) return json({ imported: [], attempts: {} });
    if (url.endsWith('/columns/attempt')) return json({ ok: true });
    if (url.endsWith('/media/import')) return json({ id: ++seq, url: `http://127.0.0.1:9412/wp-content/uploads/m${seq}.jpg`, existing: false }, 201);
    if (url.endsWith('/columns/import')) return json({ id: ++seq, link: `http://127.0.0.1:9412/columns/c${seq}/` }, 201);
    return json({ code: 'not_found' }, 404);
  }) as unknown as typeof fetch;
  return { f, calls };
}

function run(argv: string[], env: Record<string, string>, files: Record<string, string> = {}, fetchImpl?: typeof fetch) {
  const cwd = mkdtempSync(join(tmpdir(), 'column-sync-cli-'));
  for (const [name, text] of Object.entries(files)) writeFileSync(join(cwd, name), text);
  const out: string[] = [];
  return main(argv, { cwd, env, fetch: fetchImpl, log: (s) => out.push(s), sleep: async () => {}, now: () => new Date('2026-11-17T00:00:00Z') }).then((code) => ({
    code,
    text: out.join('\n'),
  }));
}

describe('parseArgs', () => {
  it('기본 미리보기, --publish·--backfill, 그 밖의 인자는 거부', () => {
    expect(parseArgs([])).toEqual({ publish: false, backfill: false });
    expect(parseArgs(['--publish'])).toEqual({ publish: true, backfill: false });
    expect(parseArgs(['--publish', '--backfill'])).toEqual({ publish: true, backfill: true });
    expect(parseArgs(['--backfill'])).toEqual({ publish: false, backfill: true });
    expect(() => parseArgs(['--publish=true'])).toThrow(/사용법/);
    expect(() => parseArgs(['http://example.org'])).toThrow(/사용법/);
  });
});

describe('config.json — 원본 블로그 samsungkplant·허용 4분류·제외 7편(대표 결정 2026-11-25)', () => {
  it('값', () => {
    expect(loadConfig()).toEqual({
      blogId: 'samsungkplant',
      rss: 'https://rss.blog.naver.com/samsungkplant.xml',
      minChars: 300,
      runLimit: 10,
      runPauseMs: 1000,
      backfillLimit: 50,
      backfillPauseMs: 3000,
      retryAfterHours: 24,
      // RSS <category> 글자 그대로 — 하위 분류 글은 하위 이름, 상위 분류 자체 글은 "성장 발달 클리닉"(병원확인 03 칼럼 조사 3절).
      allowCategories: ['성장 발달 클리닉', '성장클리닉', '성조숙증 클리닉', '알러지 클리닉'],
      // 원장 검토 제외 — 치료 결과 사례 6편 + 비방 소지 1편(03 조사 4·5절 B·C).
      excludeLogNos: ['224383290780', '224455755633', '224466295050', '224455756165', '224383287887', '224383287044', '224383288811'],
    });
  });
  it('excludeLogNos 가 없으면 빈 목록, 숫자 문자열이 아니면 오류', () => {
    const dir = mkdtempSync(join(tmpdir(), 'column-sync-cfg-'));
    const base = JSON.parse(readFileSync(CONFIG_PATH, 'utf8'));
    delete base.excludeLogNos;
    writeFileSync(join(dir, 'a.json'), JSON.stringify(base));
    expect(loadConfig(join(dir, 'a.json')).excludeLogNos).toEqual([]);
    writeFileSync(join(dir, 'b.json'), JSON.stringify({ ...base, excludeLogNos: [224383290780] }));
    expect(() => loadConfig(join(dir, 'b.json'))).toThrow(/excludeLogNos/);
    writeFileSync(join(dir, 'c.json'), JSON.stringify({ ...base, excludeLogNos: ['12a'] }));
    expect(() => loadConfig(join(dir, 'c.json'))).toThrow(/excludeLogNos/);
  });
  it('형식이 틀리면 오류', () => {
    const dir = mkdtempSync(join(tmpdir(), 'column-sync-cfg-'));
    writeFileSync(join(dir, 'c.json'), JSON.stringify({ ...JSON.parse(readFileSync(CONFIG_PATH, 'utf8')), allowCategories: 'A' }));
    expect(() => loadConfig(join(dir, 'c.json'))).toThrow(/allowCategories/);
  });
});

describe('readEnv — 프로세스 환경 > .env.local > .env, parseEnv(관문과 같은 파서)', () => {
  it('우선순위·따옴표 값', () => {
    const cwd = mkdtempSync(join(tmpdir(), 'column-sync-env-'));
    writeFileSync(join(cwd, '.env'), 'WP_URL=http://127.0.0.1:9412\nWP_USER="columnbot"\nWP_APP_PASSWORD=from-env\n');
    writeFileSync(join(cwd, '.env.local'), 'WP_APP_PASSWORD=from-local\n');
    expect(readEnv(cwd, {})).toMatchObject({ WP_URL: 'http://127.0.0.1:9412', WP_USER: 'columnbot', WP_APP_PASSWORD: 'from-local' });
    expect(readEnv(cwd, { WP_APP_PASSWORD: 'from-process' }).WP_APP_PASSWORD).toBe('from-process');
  });
});

describe('fixtureFetch — 사본 폴더에서만 읽는다(네트워크 0)', () => {
  it('RSS·글 사본, 없는 글은 404, 그 밖의 주소는 404', async () => {
    const f = fixtureFetch(FIXTURES, loadConfig(gfphConfigFile()));
    expect((await f('https://rss.blog.naver.com/gfph.xml')).status).toBe(200);
    expect(await (await f('https://m.blog.naver.com/PostView.naver?blogId=gfph&logNo=224369864613')).text()).toContain('se-main-container');
    expect((await f('https://m.blog.naver.com/PostView.naver?blogId=gfph&logNo=1')).status).toBe(404);
    expect((await f('https://m.blog.naver.com/PostView.naver?blogId=gfph&logNo=../gfph-rss')).status).toBe(404);
    expect((await f('https://example.org/')).status).toBe(404);
  });
});

describe('main', () => {
  it('인증 없이 미리보기 — 사본 RSS 50건 제목, 쓰기 0, 종료 0', async () => {
    const r = await run([], { COLUMN_SYNC_FIXTURE_DIR: FIXTURES, COLUMN_SYNC_LOCAL_CONFIG: gfphConfigFile() });
    expect(r.code).toBe(0);
    expect(r.text).toContain('미리보기');
    expect(r.text).toContain('seen 50 · created 0 · skipped 0 · failed 0');
    expect(r.text).toContain('- 이제 다시 시작하고 싶다');
  });

  it('--publish 여도 allowCategories 가 비어 있으면 미리보기 — 상태 읽기(GET)만, 쓰기 요청 0, 비밀번호 출력 0', async () => {
    const wp = fakeWp();
    const r = await run(['--publish'], { COLUMN_SYNC_FIXTURE_DIR: FIXTURES, COLUMN_SYNC_LOCAL_CONFIG: gfphConfigFile() }, { '.env': `WP_URL=http://127.0.0.1:9412\nWP_USER=columnbot\nWP_APP_PASSWORD="${SECRET}"\n` }, wp.f);
    expect(r.code).toBe(0);
    expect(r.text).toContain('allowCategories');
    expect(r.text).toContain('created 0');
    expect(wp.calls.map((c) => c.method)).toEqual(['GET']);
    expect(r.text).not.toContain(SECRET);
  });

  it('로컬(루프백) 설정 덮어쓰기 + 사본 → --publish 게시 1건(사본이 없는 같은 분류 2건은 실패 기록)', async () => {
    const local = gfphConfigFile({ allowCategories: ['의사로서의작은주장'] });
    const wp = fakeWp();
    const r = await run(
      ['--publish'],
      { COLUMN_SYNC_FIXTURE_DIR: FIXTURES, COLUMN_SYNC_LOCAL_CONFIG: local },
      { '.env': `WP_URL=http://127.0.0.1:9412\nWP_USER=columnbot\nWP_APP_PASSWORD="${SECRET}"\n` },
      wp.f,
    );
    expect(r.code).toBe(0);
    expect(r.text).toContain('seen 50 · created 1 · skipped 47 · failed 2');
    const imports = wp.calls.filter((c) => c.url.endsWith('/columns/import'));
    expect(imports.map((c) => c.body.logNo)).toEqual(['224369864613']);
    expect(wp.calls.filter((c) => c.url.endsWith('/columns/attempt')).map((c) => c.body)).toEqual([
      { logNo: '223831376119', reason: 'fetch-post' },
      { logNo: '224143875118', reason: 'fetch-post' },
    ]);
    expect(r.text).not.toContain(SECRET);
  });

  it('사본·로컬 설정 덮어쓰기는 WP_URL 이 루프백이 아니면 거부(요청 0, 종료 1)', async () => {
    for (const env of [{ COLUMN_SYNC_FIXTURE_DIR: FIXTURES }, { COLUMN_SYNC_LOCAL_CONFIG: join(FIXTURES, 'none.json') }]) {
      const wp = fakeWp();
      const r = await run(['--publish'], { ...env, WP_URL: 'https://www.example.org', WP_USER: 'columnbot', WP_APP_PASSWORD: SECRET }, {}, wp.f);
      expect(r.code).toBe(1);
      expect(r.text).toMatch(/루프백/);
      expect(wp.calls).toEqual([]);
    }
  });

  it('게시 조건을 채웠는데 인증이 없으면 종료 1(요청 0)', async () => {
    const local = gfphConfigFile({ allowCategories: ['A'] });
    const wp = fakeWp();
    const r = await run(['--publish'], { COLUMN_SYNC_FIXTURE_DIR: FIXTURES, COLUMN_SYNC_LOCAL_CONFIG: local, WP_URL: 'http://127.0.0.1:9412' }, {}, wp.f);
    expect(r.code).toBe(1);
    expect(r.text).toMatch(/WP_USER/);
    expect(wp.calls).toEqual([]);
  });

  it('운영 설정(samsungkplant) 미리보기 — 사본 RSS(2026-11-25 21:42) 50건 중 허용 4분류 18건 − 원장 검토 제외 7건 = 11건, 제외 글 제목 0', async () => {
    // 03 조사(같은 날 오전) 때는 12건 — 가장 오래된 224359635743 "여주성장검사, 키 크는 시기는 기다려주지 않습니다"가 새 필독사항 글에 밀려 RSS 50건 밖으로 나갔다.
    const r = await run([], { COLUMN_SYNC_FIXTURE_DIR: FIXTURES });
    expect(r.code).toBe(0);
    expect(r.text).toContain('seen 50 · created 0 · skipped 39 · failed 0');
    expect(r.text).toContain('미리보기 11건');
    for (const t of ['용인성장판검사, 키 크는 주사 알아보기 전에 먼저 하세요', "용인성장검사, 키보다 먼저 봐야 할 것은 '속도'입니다", "성조숙증, 남자아이는 '갑자기 큰다'가 신호일 수 있습니다"]) expect(r.text).toContain(`- ${t}`);
    for (const gone of ['여주성조숙증, 아들도 예외가 아닙니다', '여주성조숙증, 주사부터 맞히자는 곳이라면 다시 보세요', '용인소아내분비내과 언제 가야 하는지 2가지로 알려드립니다', '용인성장검사? 사춘기 시작 전과 후는 다릅니다']) {
      expect(r.text, gone).not.toContain(gone);
    }
  });

  it('RSS 실패 → 종료 1', async () => {
    const empty = mkdtempSync(join(tmpdir(), 'column-sync-empty-'));
    const r = await run([], { COLUMN_SYNC_FIXTURE_DIR: empty });
    expect(r.code).toBe(1);
    expect(r.text).toMatch(/RSS/);
  });
});

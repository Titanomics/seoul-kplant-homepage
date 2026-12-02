/**
 * `pnpm seed-pages [--only <path>]` — content/pages/*.md 원고를 워드프레스 고정 페이지 **초안**으로(없을 때만, 있으면 차이만 — Task 13).
 *
 * - 대상: `.env`(git 밖)의 WP_URL — node:util parseEnv 로만 읽는다(관문 tools/gate-target.mjs 와 같은 파서 → 관문 판정과 실제 대상이 같다).
 *   프로세스 환경 변수는 보지 않는다. http(s):// 절대 주소만(Task 1 한계 — setup-site 와 같은 검사 parseBaseUrl: 스킴 없는 값·ssh 별칭·
 *   사용자 정보·쿼리 거부, http:// 는 루프백만). 운영 실행은 대표가 직접(관문 .claude/gates.json A안) — 클로드는 127.0.0.1:9412 에서만.
 * - 계정: seedbot(직원 역할 — 게시 불가). `.env` 의 SEED_WP_USER·SEED_WP_APP_PASSWORD(응용 프로그램 비밀번호, 출력하지 않음).
 *   시작 때 GET /wp/v2/users/me 로 게시 권한(publish_pages)이 있으면 거부한다(초안 전용 도구 — 게시는 원장 승인).
 * - 원고는 요청 전에 전부 읽고 렌더한다(형식 오류면 요청 0으로 종료 1).
 * - local_only 원고: WP_URL 호스트가 127.0.0.1 이 아니면 거부 — --only 로 고르면 종료 1, 전체 실행이면 "거부" 안내 뒤 건너뜀.
 * 종료 코드 0 = 모두 만들었거나 이미 있음, 1 = 오류 하나 이상.
 */
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { parseEnv } from 'node:util';
import { parseBaseUrl, safeTarget } from '../../setup-site';
import { assertTargetAllowed, createDraft, LocalOnlyError, type SeedClient, type SeedResponse } from './create';
import { renderPage } from './render';
import { loadSources } from './source';

const USAGE = '사용법: pnpm seed-pages [--only <path>]  (대상·인증은 .env 의 WP_URL·SEED_WP_USER·SEED_WP_APP_PASSWORD)';

export interface SeedEnv {
  baseUrl: string;
  user: string;
  appPassword: string;
}

/** `.env` 원문 → 대상·인증(parseEnv). 오류 메시지에 값(비밀번호)은 넣지 않는다. */
export function readSeedEnv(envText: string): SeedEnv {
  let parsed: Record<string, string>;
  try {
    parsed = parseEnv(envText) as Record<string, string>;
  } catch {
    throw new Error('.env 를 읽지 못했다(형식 오류).');
  }
  const url = parsed.WP_URL;
  if (url === undefined || url.trim() === '') throw new Error(`.env 에 WP_URL 이 없다(로컬: WP_URL=http://127.0.0.1:9412). ${USAGE}`);
  const baseUrl = parseBaseUrl(url);
  const missing = ['SEED_WP_USER', 'SEED_WP_APP_PASSWORD'].filter((k) => !(parsed[k] ?? '').trim());
  if (missing.length) throw new Error(`.env 에 ${missing.join('·')} 가 없다(seedbot 응용 프로그램 비밀번호 — .env 에만, git 밖).`);
  return { baseUrl, user: parsed.SEED_WP_USER.trim(), appPassword: parsed.SEED_WP_APP_PASSWORD };
}

export function parseArgs(argv: string[]): { only?: string } {
  if (argv.length === 0) return {};
  if (argv.length === 2 && argv[0] === '--only' && /^[a-z0-9][a-z0-9/_-]*$/.test(argv[1])) return { only: argv[1].replace(/\/+$/, '') };
  throw new Error(`인자 형식 오류. ${USAGE}`);
}

/** 응용 프로그램 비밀번호(Basic) REST 클라이언트. 다른 주소로 돌려지면 따라가지 않는다(인증 머리 보호). */
export function restClient(env: SeedEnv, fetchImpl: typeof fetch = fetch): SeedClient {
  const authorization = `Basic ${Buffer.from(`${env.user}:${env.appPassword}`).toString('base64')}`;
  const call = async (method: string, path: string, data?: unknown): Promise<SeedResponse> => {
    const res = await fetchImpl(`${env.baseUrl}/wp-json${path}`, {
      method,
      redirect: 'manual',
      headers: { Authorization: authorization, Accept: 'application/json', ...(data === undefined ? {} : { 'Content-Type': 'application/json' }) },
      body: data === undefined ? undefined : JSON.stringify(data),
    });
    if (res.status >= 300 && res.status < 400) {
      const location = res.headers.get('location');
      let shown = '?';
      try {
        shown = location ? safeTarget(new URL(location, env.baseUrl).href) : '?';
      } catch {
        shown = safeTarget(location);
      }
      throw new Error(`${method} ${path.split('?')[0]} → ${res.status} 다른 주소로 돌려짐(${shown}) — 그 주소로 WP_URL 을 고친다.`);
    }
    const text = await res.text();
    let body: any = text;
    try {
      body = JSON.parse(text);
    } catch {
      // HTML 오류 화면 등
    }
    return { status: res.status, body };
  };
  return { baseUrl: env.baseUrl, get: (p) => call('GET', p), post: (p, d) => call('POST', p, d) };
}

/** 게시 권한이 있으면 거부(seedbot 만). */
async function assertCannotPublish(client: SeedClient): Promise<string> {
  const r = await client.get('/wp/v2/users/me?context=edit&_fields=id,slug,capabilities');
  if (r.status === 401 || r.status === 403) throw new Error(`인증 실패(${r.status}) — .env 의 SEED_WP_USER·SEED_WP_APP_PASSWORD 를 확인한다.`);
  if (r.status !== 200 || typeof r.body?.capabilities !== 'object') throw new Error(`계정 확인 실패: HTTP ${r.status}`);
  if (r.body.capabilities.publish_pages === true) {
    throw new Error(`이 계정(${String(r.body.slug ?? '?')})은 고정 페이지 게시 권한이 있다 — 원고 시드는 초안 전용이라 seedbot(직원 역할) 응용 프로그램 비밀번호로만 실행한다.`);
  }
  return String(r.body.slug ?? '');
}

export async function main(
  argv: string[],
  io: { cwd: string; log: (s: string) => void; error: (s: string) => void; fetchImpl?: typeof fetch } = {
    cwd: process.cwd(),
    log: (s) => console.log(s),
    error: (s) => console.error(s),
  },
): Promise<number> {
  let failed = 0;
  try {
    const { only } = parseArgs(argv);
    let envText: string;
    try {
      envText = readFileSync(join(io.cwd, '.env'), 'utf8');
    } catch {
      throw new Error('.env 가 없다 — WP_URL·SEED_WP_USER·SEED_WP_APP_PASSWORD 를 .env 에 둔다(git 밖).');
    }
    const env = readSeedEnv(envText);
    const all = loadSources(join(io.cwd, 'content', 'pages'), only);
    if (only !== undefined && all.length === 0) throw new Error(`--only ${only}: 그 path 의 원고 없음(content/pages/*.md frontmatter path).`);

    // 요청 전에: 렌더(구역 모양 오류) + local_only 판정.
    const todo = [];
    for (const s of all) {
      renderPage(s.src, `${env.baseUrl.replace(/\/$/, '')}/wp-content/themes/kplant`);
      try {
        assertTargetAllowed(s.src, env.baseUrl);
        todo.push(s);
      } catch (e) {
        if (!(e instanceof LocalOnlyError) || only !== undefined) throw e;
        io.log(`거부  ${s.src.path} (${s.file}) — 로컬 전용(local_only) 원고는 127.0.0.1 에서만. 건너뜀.`);
      }
    }
    io.log(`대상 ${env.baseUrl} · 계정 ${env.user} · 원고 ${todo.length}개`);
    if (todo.length === 0) return 0;

    const client = restClient(env, io.fetchImpl ?? fetch);
    await assertCannotPublish(client);
    let created = 0;
    let existing = 0;
    for (const s of todo) {
      for (const w of s.warnings) io.log(`경고  ${s.src.path}: ${w}`);
      try {
        const r = await createDraft(s.src, client);
        if (r.action === 'created') {
          created++;
          io.log(`만듦  ${r.path} (ID ${r.id}, ${r.status})`);
        } else {
          existing++;
          io.log(`있음  ${r.path} (ID ${r.id}, ${r.status}) — 만들지 않음(워드프레스가 원본). 차이 ${r.diff.length}건`);
          for (const d of r.diff) io.log(`  차이 ${d}`);
          for (const n of r.notes) io.log(`  안내 ${n}`);
        }
      } catch (e) {
        failed++;
        io.error(`실패  ${s.src.path}: ${e instanceof Error ? e.message : String(e)}`);
      }
    }
    io.log(`끝: 만듦 ${created} · 있음 ${existing} · 실패 ${failed}`);
    return failed ? 1 : 0;
  } catch (e) {
    io.error(e instanceof Error ? e.message : String(e));
    return 1;
  }
}

if (process.argv[1] && fileURLToPath(import.meta.url) === process.argv[1]) {
  main(process.argv.slice(2)).then((c) => process.exit(c));
}

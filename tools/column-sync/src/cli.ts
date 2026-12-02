/**
 * `pnpm column-sync [--publish] [--backfill]` — 네이버 블로그(samsungkplant — 2026-11-25 대표 결정, 예전 seoulkdent) 칼럼을 워드프레스에 원문 그대로 등록(Task 12). 기본은 미리보기.
 * - 올리는 글 = allowCategories(블로그 분류 이름) 안 + excludeLogNos(글 번호) 밖. 제외 목록은 원장 검토로 뺀 글(치료 결과 사례·비방 소지 —
 *   대표 결정 2026-11-25, 근거 병원확인 최소화 03 칼럼 조사 5절 B·C).
 *
 * - 운영의 정기 실행은 이 도구가 아니라 워드프레스 안 예약 작업이다(kplant-core Jobs + Columns\Sync — 2026-11-29, GitHub Actions 결제 없이 운영).
 *   이 도구는 로컬 미리보기·시험과, 사이트 안 예약이 막혔을 때 이 PC 에서 돌리는 대안(runbook §6)으로 남긴다. 설정은 같은 파일 한 벌:
 *   wp-content/plugins/kplant-core/config/column-sync.json(PHP 도 이 파일을 읽는다).
 * - 게시는 두 조건 모두일 때만: --publish + 설정 allowCategories 가 비어 있지 않음(2026-11-25 대표 결정으로 4분류가 들어가 있다).
 * - 대상·인증: WP_URL · WP_USER(columnbot) · WP_APP_PASSWORD(응용 프로그램 비밀번호). 프로세스 환경 > .env.local > .env 순.
 *   .env 는 관문(tools/gate-target.mjs)과 같은 파서 node:util parseEnv 로 읽는다(관문 판정과 실제 대상이 같게). 비밀번호는 어디에도 찍지 않는다.
 *   운영 주소 --publish 는 관문(.claude/gates.json)이 막는다 — 운영 실행은 대표가 직접.
 * - 미리보기는 인증이 없어도 된다(그때는 서버 상태 없이 RSS 제목만).
 * - 로컬 시험 전용(WP_URL 이 루프백이거나 없을 때만 — 그 밖은 거부):
 *     COLUMN_SYNC_FIXTURE_DIR = 네이버 요청 대신 사본 폴더({blogId}-rss.xml · post-{logNo}.html)를 읽는다(네트워크 0).
 *     COLUMN_SYNC_LOCAL_CONFIG = 설정 파일 대신 읽을 파일(로컬 통합 시험에서 허용 분류를 넣어 게시 1건 확인).
 * - 종료 코드: RSS 실패·빈 응답(항목 0개)·서버 상태 읽기 실패·설정 오류 = 1. 글 하나의 실패는 서버에 기록하고 0(24시간 뒤 다시 시도).
 */
import { readFileSync } from 'node:fs';
import { join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { parseEnv } from 'node:util';
import { POST_URL } from './naver';
import { publishMode, syncColumns, type ColumnConfig } from './sync';
import { createWpClient, isLoopbackUrl, type WpClient } from './wp';

const USAGE = '사용법: pnpm column-sync [--publish] [--backfill]  (기본 미리보기 · 대상·인증은 WP_URL·WP_USER·WP_APP_PASSWORD)';
/** 설정 한 벌 — 워드프레스 안 예약 작업(Columns\Sync::configPath)과 같은 파일. */
export const CONFIG_PATH = fileURLToPath(new URL('../../../wp-content/plugins/kplant-core/config/column-sync.json', import.meta.url));

export function parseArgs(argv: string[]): { publish: boolean; backfill: boolean } {
  const out = { publish: false, backfill: false };
  for (const a of argv) {
    if (a === '--publish') out.publish = true;
    else if (a === '--backfill') out.backfill = true;
    else throw new Error(USAGE);
  }
  return out;
}

export function loadConfig(path: string = CONFIG_PATH): ColumnConfig {
  const raw = JSON.parse(readFileSync(path, 'utf8')) as Record<string, unknown>;
  const str = (k: string) => {
    if (typeof raw[k] !== 'string' || raw[k] === '') throw new Error(`설정 ${k} 는 문자열이어야 한다.`);
    return raw[k] as string;
  };
  const num = (k: string) => {
    if (typeof raw[k] !== 'number' || !Number.isInteger(raw[k]) || (raw[k] as number) < 0) throw new Error(`설정 ${k} 는 0 이상의 정수여야 한다.`);
    return raw[k] as number;
  };
  const allow = raw.allowCategories;
  if (!Array.isArray(allow) || !allow.every((c) => typeof c === 'string' && c.trim() !== '')) {
    throw new Error('설정 allowCategories 는 블로그 분류 이름(문자열) 목록이어야 한다.');
  }
  const exclude = raw.excludeLogNos ?? [];
  if (!Array.isArray(exclude) || !exclude.every((n) => typeof n === 'string' && /^\d+$/.test(n))) {
    throw new Error('설정 excludeLogNos 는 네이버 글 번호(숫자 문자열) 목록이어야 한다.');
  }
  return {
    blogId: str('blogId'),
    rss: str('rss'),
    minChars: num('minChars'),
    runLimit: num('runLimit'),
    runPauseMs: num('runPauseMs'),
    backfillLimit: num('backfillLimit'),
    backfillPauseMs: num('backfillPauseMs'),
    retryAfterHours: num('retryAfterHours'),
    allowCategories: allow as string[],
    excludeLogNos: exclude as string[],
  };
}

/** 프로세스 환경 > .env.local > .env (파일은 parseEnv — 관문과 같은 파서). 없는 파일은 건너뛴다. */
export function readEnv(cwd: string, processEnv: Record<string, string | undefined>): Record<string, string | undefined> {
  const merged: Record<string, string | undefined> = {};
  for (const f of ['.env', '.env.local']) {
    let text: string;
    try {
      text = readFileSync(join(cwd, f), 'utf8');
    } catch {
      continue;
    }
    let parsed: Record<string, string>;
    try {
      parsed = parseEnv(text) as Record<string, string>;
    } catch {
      throw new Error(`${f} 를 읽지 못했다(형식 오류).`);
    }
    Object.assign(merged, parsed);
  }
  for (const [k, v] of Object.entries(processEnv)) if (v !== undefined) merged[k] = v;
  return merged;
}

/** 사본 폴더에서 네이버 RSS·글을 돌려주는 fetch(네트워크 0). 모르는 주소·없는 사본은 404. */
export function fixtureFetch(dir: string, config: ColumnConfig): typeof fetch {
  const read = (name: string): Response => {
    try {
      return new Response(readFileSync(join(dir, name), 'utf8'), { status: 200 });
    } catch {
      return new Response('', { status: 404 });
    }
  };
  return (async (input: string | URL | Request) => {
    const url = typeof input === 'string' ? input : input instanceof URL ? input.href : input.url;
    if (url === config.rss) return read(`${config.blogId}-rss.xml`);
    const m = /^https:\/\/m\.blog\.naver\.com\/PostView\.naver\?blogId=([A-Za-z0-9_-]+)&logNo=(\d+)$/.exec(url);
    if (m && m[1] === config.blogId && url === POST_URL(m[1], m[2])) return read(`post-${m[2]}.html`);
    return new Response('', { status: 404 });
  }) as typeof fetch;
}

/** 인증이 없을 때(미리보기 전용) — 서버 상태 없음, 쓰기는 오류. */
const NO_SERVER: WpClient = {
  state: async () => ({ imported: [], attempts: {} }),
  recordAttempt: async () => {
    throw new Error('인증 없음 — 쓰기 불가');
  },
  importMedia: async () => {
    throw new Error('인증 없음 — 쓰기 불가');
  },
  importColumn: async () => {
    throw new Error('인증 없음 — 쓰기 불가');
  },
};

export interface CliIo {
  cwd: string;
  env: Record<string, string | undefined>;
  fetch?: typeof fetch;
  log: (line: string) => void;
  now?: () => Date;
  sleep?: (ms: number) => Promise<void>;
}

export async function main(argv: string[], io: CliIo): Promise<number> {
  try {
    const args = parseArgs(argv);
    const env = readEnv(io.cwd, io.env);
    const wpUrl = env.WP_URL?.trim() || undefined;
    const localOnly = ['COLUMN_SYNC_FIXTURE_DIR', 'COLUMN_SYNC_LOCAL_CONFIG'].filter((k) => env[k]);
    if (localOnly.length > 0 && wpUrl !== undefined && !isLoopbackUrl(wpUrl)) {
      throw new Error(`${localOnly.join('·')} 는 로컬 시험 전용이다 — WP_URL 이 루프백(127.0.0.1·localhost)일 때만 쓴다.`);
    }
    const config = loadConfig(env.COLUMN_SYNC_LOCAL_CONFIG ? resolve(io.cwd, env.COLUMN_SYNC_LOCAL_CONFIG) : CONFIG_PATH);
    const mode = publishMode(args.publish, config);
    io.log(`column-sync: ${mode.publish ? '게시' : '미리보기(게시 안 함)'}${mode.reason ? ` — ${mode.reason}` : ''}${args.backfill ? ' · 소급' : ''}`);

    const hasAuth = Boolean(wpUrl && env.WP_USER && env.WP_APP_PASSWORD);
    if (mode.publish && !hasAuth) throw new Error('게시에는 WP_URL·WP_USER·WP_APP_PASSWORD 가 모두 필요하다(.env).');
    const wp = hasAuth
      ? createWpClient({ baseUrl: wpUrl!, user: env.WP_USER!, appPassword: env.WP_APP_PASSWORD!, fetch: io.fetch })
      : NO_SERVER;
    if (!hasAuth) io.log('서버 인증 없음 — 서버 상태(가져온 글·실패 기록) 없이 RSS 제목만 보여 준다.');
    const source = env.COLUMN_SYNC_FIXTURE_DIR ? fixtureFetch(resolve(io.cwd, env.COLUMN_SYNC_FIXTURE_DIR), config) : (io.fetch ?? fetch);

    const r = await syncColumns(args, {
      fetch: source,
      wp,
      config,
      now: io.now ?? (() => new Date()),
      sleep: io.sleep ?? ((ms) => new Promise((done) => setTimeout(done, ms))),
      log: io.log,
    });
    io.log(`seen ${r.seen} · created ${r.created} · skipped ${r.skipped} · failed ${r.failed}`);
    if (!mode.publish) {
      io.log(`미리보기 ${r.preview.length}건(오래된 글부터):`);
      for (const t of r.preview) io.log(`- ${t}`);
    }
    return 0;
  } catch (e) {
    io.log(`column-sync 실패: ${e instanceof Error ? e.message : String(e)}`);
    return 1;
  }
}

if (process.argv[1] && fileURLToPath(import.meta.url) === resolve(process.argv[1])) {
  main(process.argv.slice(2), { cwd: process.cwd(), env: process.env, log: (s) => console.log(s) }).then((code) => {
    process.exitCode = code;
  });
}

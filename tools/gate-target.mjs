#!/usr/bin/env node
/**
 * 내보내기 관문 검사(.claude/gates.json 이 부른다) — A안(2026-11-12 대표 확인 "유지"), 허용 목록 판정(3차, 코디네이터 결정).
 * 운영 실행은 대표가 터미널에서 직접 한다. 이 관문은 클로드가 치는 명령만 본다(팀 플러그인 gate_bash.py).
 *
 *   node tools/gate-target.mjs zip  # dist/kplant-*.zip 업로드 → 항상 차단
 *   node tools/gate-target.mjs wp   # setup-site·seed-pages·column-sync --publish·probe-cafe24 → 허용 형태만 통과
 * 원래 명령은 환경 변수 GATE_COMMAND. 의존성 없는 순수 Node(어느 PC에서나 바로 돈다).
 *
 * 왜 허용 목록인가: 명령 안의 URL을 찾아 로컬인지 가리는 방식은 Codex 교차 검증에서 3회 연속 새 우회가 나왔다
 * (주석·치환, curl -X POST·-K, userinfo·따옴표 결합 URL, --connect-to, 스킴 없는 호스트, $1·$global: 변수, -F·-J·@파일).
 * 그래서 URL 해석·조각 해석·도구별 옵션 해석을 하지 않고, 정확한 문자열 형태만 통과시킨다.
 * - zip: 걸리면 항상 차단. 로컬 Playground는 테마·플러그인 폴더를 직접 마운트하므로(dev/start.ts) zip 업로드가 필요 없다.
 * - wp : 명령 전체(앞뒤 공백 제거)가 ALLOWED 중 하나와 완전히 같아야 통과. 그 밖의 형태·구분자·대입 접두어는 전부 차단.
 *        WP_URL이 있으면(프로세스 환경·.env·.env.local) 있는 값이 모두 LOCAL_WP_URL 중 하나와 정확히 같아야 한다.
 *        seed-pages·column-sync 는 대상이 WP_URL뿐이므로 WP_URL이 적어도 한 곳에 있어야 한다.
 *        .env 는 node:util.parseEnv(process.loadEnvFile 과 같은 파서)로 읽는다(4차, Codex M1). 이 저장소의 도구는
 *        .env 를 반드시 같은 파서로 읽어야 관문 판정과 실제 대상이 같아진다.
 * 새 로컬 명령 형태가 필요하면 ALLOWED 에 한 줄을 더하고 tests/unit/gate-target.test.ts 에 시험을 더한다.
 */
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { parseEnv } from 'node:util';

/** WP_URL로 허용하는 값(문자 그대로 비교). */
const LOCAL_WP_URL = new Set(['http://127.0.0.1:9412', 'http://127.0.0.1:9412/', 'http://localhost:9412', 'http://localhost:9412/']);

/** 허용 형태. needsWpUrl = 명령에 대상 URL이 없어 WP_URL이 반드시 있어야 하는 형태. */
const ALLOWED = [
  {
    form: 'pnpm(.cmd)? (setup-site|probe-cafe24) http://(127.0.0.1|localhost):9412/?',
    re: /^pnpm(?:\.cmd)? (?:setup-site|probe-cafe24) http:\/\/(?:127\.0\.0\.1|localhost):9412\/?$/,
    needsWpUrl: false,
  },
  { form: 'pnpm(.cmd)? seed-pages( --only [a-z0-9/_-]+)?', re: /^pnpm(?:\.cmd)? seed-pages(?: --only [a-z0-9/_-]+)?$/, needsWpUrl: true },
  { form: 'pnpm(.cmd)? column-sync --publish( --backfill)?', re: /^pnpm(?:\.cmd)? column-sync --publish(?: --backfill)?$/, needsWpUrl: true },
];

/** 명령에 있으면 허용 목록 불일치로 보는 문자(구분자·치환·따옴표·주석·리디렉션·줄바꿈). */
const FORBIDDEN = /[;&|$`"'#<>\r\n]/;

/** 파싱 결과에서 WP_URL 키(대소문자 무시 — Windows 환경 변수는 대소문자를 가리지 않는다)의 값들. */
const wpUrlValues = (parsed) => Object.entries(parsed).filter(([k]) => k.toUpperCase() === 'WP_URL').map(([, v]) => v);

const parseOrNull = (text) => {
  try {
    return parseEnv(text);
  } catch {
    return null;
  }
};

/**
 * .env 파일 하나의 WP_URL 값들 — node:util.parseEnv(= process.loadEnvFile 과 같은 파서) 결과로 읽는다.
 * 원문에 WP_URL 글자가 있는 줄은 그 줄만 따로 파싱해 파일 전체 결과와 같은 값의 정의여야 한다. 아니면(여러 줄 값 속의
 * 가짜 정의, parseEnv가 안 읽는 WP_URL:값, 값이 다른 중복 정의, 주석 속 언급) 대상 불명 = { unknown: true }.
 * @returns {{ values: string[], unknown: boolean }}
 */
function wpUrlsFromEnvFile(text) {
  const parsed = parseOrNull(text);
  if (parsed === null) return { values: [], unknown: true };
  const values = wpUrlValues(parsed);
  const lines = text.split(/\r?\n/).filter((l) => /wp_url/i.test(l));
  if (values.length > 0 && lines.length === 0) return { values, unknown: true };
  for (const line of lines) {
    const alone = wpUrlValues(parseOrNull(line) ?? {});
    if (alone.length !== 1 || !values.includes(alone[0])) return { values, unknown: true };
  }
  return { values, unknown: false };
}

const block = (reason) => ({ ok: false, reason });

/**
 * @param {{ mode: 'wp' | 'zip', command: string, env: Record<string, string | undefined>, envFile: string | string[] }} input
 *   envFile = .env 원문(파일 여러 개면 배열 — 파일마다 따로 파싱)
 * @returns {{ ok: boolean, reason: string }}
 */
export function decide({ mode, command, env, envFile }) {
  if (mode === 'zip') {
    return block(
      'zip 업로드 관문은 항상 차단한다(A안 허용 목록): 로컬 Playground는 폴더를 직접 마운트하므로 zip 업로드가 필요 없고, 운영 업로드는 대표가 직접 한다.',
    );
  }

  const cmd = command.trim();
  const allowedForms = ALLOWED.map((a) => a.form).join(' / ');
  if (FORBIDDEN.test(cmd)) {
    return block(`허용 목록 불일치: 명령에 ; & | $ \` " ' # < > 줄바꿈 중 하나가 있다. 허용 형태(그대로 한 줄): ${allowedForms}`);
  }
  const match = ALLOWED.find((a) => a.re.test(cmd));
  if (!match) {
    return block(`허용 목록 불일치(대입 접두어·다른 실행 방법·다른 인자 포함): ${allowedForms}`);
  }

  /** @type {[source: string, value: string][]} */
  const wpUrls = [];
  if (env.WP_URL !== undefined) wpUrls.push(['환경 변수 WP_URL', env.WP_URL]);
  for (const text of Array.isArray(envFile) ? envFile : [envFile]) {
    const file = wpUrlsFromEnvFile(text);
    if (file.unknown) {
      return block(
        '대상을 알 수 없다: .env 원문의 WP_URL 줄이 파서(node:util.parseEnv) 결과와 맞지 않는다(여러 줄 값 속·WP_URL:값·중복·주석). .env 에 WP_URL=http://127.0.0.1:9412 한 줄만 둔다.',
      );
    }
    for (const v of file.values) wpUrls.push(['.env 의 WP_URL', v]);
  }

  if (match.needsWpUrl && wpUrls.length === 0) {
    return block('대상을 알 수 없다: WP_URL이 환경 변수·.env 어디에도 없다(.env 에 WP_URL=http://127.0.0.1:9412).');
  }
  const bad = wpUrls.filter(([, v]) => !LOCAL_WP_URL.has(v));
  if (bad.length > 0) {
    const list = bad.map(([s, v]) => `${s}=${JSON.stringify(v)}`).join(', ');
    return block(`WP_URL이 정확한 로컬 값(http://127.0.0.1:9412 · http://localhost:9412)이 아니라 차단한다: ${list}. 운영 실행은 대표가 직접 한다(A안).`);
  }
  return { ok: true, reason: `허용 형태 일치 — ${match.form}${wpUrls.length ? ` (WP_URL ${wpUrls.map(([s]) => s).join('·')} 로컬)` : ''}` };
}

/** .env·.env.local 원문(파일마다 따로 — 한 파일의 따옴표가 다른 파일로 이어지지 않게). 없는 파일은 빈 문자열. */
function readEnvFiles() {
  return ['.env', '.env.local'].map((f) => {
    try {
      return readFileSync(f, 'utf8');
    } catch {
      return '';
    }
  });
}

if (process.argv[1] && fileURLToPath(import.meta.url) === process.argv[1]) {
  const mode = process.argv[2] === 'zip' ? 'zip' : 'wp';
  const { ok, reason } = decide({ mode, command: process.env.GATE_COMMAND ?? '', env: process.env, envFile: readEnvFiles() });
  console.log(reason);
  process.exit(ok ? 0 : 1);
}

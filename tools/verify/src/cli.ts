/**
 * `pnpm verify <baseUrl>` — 크롤러 눈 검증(Task 14). 결과 = reports/verify-YYYYMMDD-HHMM.{json,md}(KST).
 * 종료 코드: 0 = 실패 0(경고는 있어도 됨) · 1 = 실패 있음 · 2 = 잘못된 인자(요청 0).
 * 읽기(GET)만 하므로 인증·관문이 없다. 대상: http(s) 절대 주소(사용자 정보·쿼리·조각 없음). 운영 주소 실행은 대표가 한다(runbook).
 */
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { runVerify } from './crawl';
import { toMarkdown, writeReport } from './report';

/** 옛 주소 목록 — kplant-core/config/redirects.csv 의 from_path(쿼리 조건이 있는 줄은 그 쿼리를 붙인다). */
export function oldUrls(): string[] {
  const csv = readFileSync(fileURLToPath(new URL('../../../wp-content/plugins/kplant-core/config/redirects.csv', import.meta.url)), 'utf8');
  return csv
    .split(/\r?\n/)
    .slice(1)
    .filter((l) => l.trim() !== '')
    .map((l) => {
      const [from, query] = l.split(',');
      return from + (query === '' || query === '*' ? '' : `?${query}`);
    });
}

const USAGE = '사용법: pnpm verify http://127.0.0.1:9412  (운영: pnpm verify https://사이트주소)';

/** 대상 주소 → 정규화(끝 / 없음). 오류에 받은 값을 그대로 넣지 않는다. */
export function parseTarget(input: string | undefined): string {
  if (!input) throw new Error(`대상 주소가 없다. ${USAGE}`);
  if (!/^https?:\/\//i.test(input) || /[\s\u0000-\u001f]/.test(input)) throw new Error(`대상은 http(s):// 절대 주소만 받는다. ${USAGE}`);
  let u: URL;
  try {
    u = new URL(input);
  } catch {
    throw new Error(`주소 형식이 아니다. ${USAGE}`);
  }
  if (u.username || u.password) throw new Error('주소에 사용자 정보(user:pass@)를 넣지 않는다.');
  if (u.search || u.hash || input.includes('?') || input.includes('#')) throw new Error('주소에 쿼리(?)·조각(#)을 넣지 않는다.');
  return `${u.protocol}//${u.host}${u.pathname.replace(/\/+$/, '')}`;
}

export async function main(
  argv: string[],
  io: { cwd: string; log: (s: string) => void; error: (s: string) => void; fetchImpl?: typeof fetch; now?: () => Date; redirects?: string[] } = {
    cwd: process.cwd(),
    log: (s) => console.log(s),
    error: (s) => console.error(s),
  },
): Promise<number> {
  let base: string;
  try {
    if (argv.length !== 1) throw new Error(`인자는 대상 주소 하나. ${USAGE}`);
    base = parseTarget(argv[0]);
  } catch (e) {
    io.error(e instanceof Error ? e.message : String(e));
    return 2;
  }
  const now = io.now ?? (() => new Date());
  io.log(`검증 시작: ${base}`);
  // 시험(fetchImpl 주입)은 옛 주소를 따로 넘길 때만 본다. 실제 실행은 CSV 전부.
  const redirects = io.redirects ?? (io.fetchImpl ? [] : oldUrls());
  const r = await runVerify(base, { fetchImpl: io.fetchImpl, log: io.log, now, redirects });
  const files = writeReport(r, join(io.cwd, 'reports'), now());
  const md = toMarkdown(r, 50);
  io.log(md.split('\n## 쪽')[0]);
  io.log(`보고서: ${files.md} · ${files.json}`);
  io.log(r.summary.fail === 0 ? `통과 — 실패 0 · 경고 ${r.summary.warn}` : `불통과 — 실패 ${r.summary.fail} · 경고 ${r.summary.warn}`);
  return r.summary.fail === 0 ? 0 : 1;
}

if (process.argv[1] && fileURLToPath(import.meta.url) === process.argv[1]) {
  main(process.argv.slice(2)).then((c) => process.exit(c));
}

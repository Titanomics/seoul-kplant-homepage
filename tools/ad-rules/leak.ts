/**
 * 다른 병원 이름·값 유출 검사(설계서 §2 실패 조건 — 본보기 저장소에서 가져온 코드에 남은 이름이 한 글자도 없어야 한다).
 * 소스 파일·배포 zip·공개 화면(verify)에 같은 목록을 쓴다. 금지 문자열을 일부러 쓰는 시험 자료는 tests/fixtures/leak/ 에만 둔다.
 */
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join, relative } from 'node:path';

/** 금지 문자열(대소문자 구분 없이 찾는다 — 한글은 그대로). 이 파일과 tests/fixtures/leak/ 만 예외. */
export const LEAK_TERMS = [
  '삼성아이웰',
  '아이웰',
  'iwell',
  'samsungiwell',
  '고시환',
  '정헌종',
  '소아청소년과',
  '용인시',
  '처인구',
  '포곡',
  '031-322',
  'gfph',
  '진심스마트',
  'HS신경외과',
  '박희승',
  'hs-spine',
  'hsns',
  'centralbone',
];

/** 시험에서 쓰는 금지 문자열 하나(다른 파일에 글자를 적지 않으려고 여기서 내보낸다). */
export const LEAK_SAMPLE = '박희승';
/** 다른 병원 이름은 아니지만 화면에 나오면 안 되는 자리표시 문자열. */
export const PLACEHOLDER_TERMS = ['000-0000', 'Heal without Scalpel'];

const lower = LEAK_TERMS.map((t) => t.toLowerCase());

export function leakHits(text: string): string[] {
  const hay = text.toLowerCase();
  return LEAK_TERMS.filter((_, i) => hay.includes(lower[i]));
}

const TEXT = /\.(php|ts|mts|mjs|js|json|html|css|md|txt|csv|xml|yaml|yml|svg|example)$/i;

export function scanLeaks(root: string, opts: { exclude: string[] }): { file: string; line: number; match: string }[] {
  const out: { file: string; line: number; match: string }[] = [];
  const skip = (rel: string) => opts.exclude.some((e) => rel === e || rel.startsWith(e));
  const walk = (dir: string) => {
    for (const name of readdirSync(dir)) {
      const full = join(dir, name);
      const rel = relative(root, full).replace(/\\/g, '/');
      const st = statSync(full);
      if (st.isDirectory()) {
        if (name === '.git' || name === 'node_modules' || skip(`${rel}/`)) continue;
        walk(full);
        continue;
      }
      if (skip(rel)) continue;
      // 파일 이름 자체도 본다.
      for (const m of leakHits(name)) out.push({ file: rel, line: 0, match: m });
      if (!TEXT.test(name) || st.size > 3_000_000) continue;
      const lines = readFileSync(full, 'utf8').split('\n');
      lines.forEach((l, i) => {
        for (const m of leakHits(l)) out.push({ file: rel, line: i + 1, match: m });
      });
    }
  };
  walk(root);
  return out;
}

/** 저장소 전체 검사에서 빼는 곳: 출처로 본보기 저장소를 적는 문서·분석 자료, 이 목록 파일, 시험 자료, 산출물. */
export const REPO_EXCLUDE = ['docs/', 'analysis/', 'materials/', 'tools/ad-rules/leak.ts', 'tests/fixtures/leak/', 'dist/', 'reports/', 'test-results/', 'playwright-report/', 'pnpm-lock.yaml', '.claude/'];

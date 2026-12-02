import { spawnSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { describe, expect, it } from 'vitest';

/**
 * .claude/gates.json 의 match 정규식 회귀 시험.
 * 실제로 정규식을 돌리는 쪽은 팀 플러그인 gate_bash.py(Python `re.search`)다. 그래서 같은 명령 묶음을
 * JavaScript RegExp 와 Python re 두 엔진에서 모두 돌려, 둘 다 기대값과 같아야 통과한다.
 */
const ROOT = fileURLToPath(new URL('../..', import.meta.url));
const gates = JSON.parse(readFileSync(join(ROOT, '.claude/gates.json'), 'utf8')).gates as { name: string; match: string }[];

const ZIP = '배포 zip 운영 업로드';
const PUBLISH = '칼럼 운영 게시(column-sync --publish)';
const WRITE = '운영 사이트 쓰기(setup-site·seed-pages·probe-cafe24)';
const PROD = 'https://kplant.example.com';
const LOCAL = 'http://127.0.0.1:9412';

/** Python 의 맨 앞 전역 플래그 (?ai) 를 JavaScript 플래그로 옮긴다(a = ASCII 전용 → JS 기본 동작). */
function toJsRegExp(pattern: string): RegExp {
  const m = /^\(\?([a-zA-Z]+)\)/.exec(pattern);
  const flags = m ? m[1] : '';
  const body = m ? pattern.slice(m[0].length) : pattern;
  const unsupported = flags.replace(/[ais]/g, '');
  if (unsupported) throw new Error(`JS로 옮길 수 없는 플래그: ${unsupported}`);
  return new RegExp(body, flags.replace(/a/g, ''));
}

function pythonMatches(patterns: string[], commands: string[]): boolean[][] {
  const script = [
    'import json, re, sys',
    'd = json.loads(sys.stdin.read())',
    'print(json.dumps([[bool(re.search(p, c)) for c in d["c"]] for p in d["p"]]))',
  ].join('\n');
  const r = spawnSync('python', ['-I', '-c', script], { input: JSON.stringify({ p: patterns, c: commands }), encoding: 'utf8' });
  if (r.status !== 0) throw new Error(`python 실행 실패(팀 관문 훅도 python 으로 돈다): ${r.error ?? ''} ${r.stderr}`);
  return JSON.parse(r.stdout);
}

/** [명령, 걸려야 하는 관문 이름들] */
const CASES: [string, string[]][] = [
  // 2) Windows 실행 파일 형태 — 확장자(.exe·.cmd·.bat·.ps1)·경로가 붙어도 잡는다
  [`curl.exe -F file=@dist/kplant-core.zip ${PROD}/wp-admin/update.php`, [ZIP]],
  [`curl.exe -T dist/kplant-core.zip ${PROD}/`, [ZIP]],
  [`C:\\Windows\\System32\\curl.exe -T dist\\kplant-theme.zip ${PROD}/`, [ZIP]],
  [`"C:\\Program Files\\Git\\mingw64\\bin\\curl.exe" -T dist/kplant-core.zip ${PROD}/`, [ZIP]],
  [`& "C:\\Program Files\\Git\\usr\\bin\\scp.exe" dist/kplant-theme.zip deploy@kplant.example.com:/tmp/`, [ZIP]],
  [`wp.bat plugin install dist/kplant-core.zip --url=${PROD}`, [ZIP]],
  [`php wp-cli.phar plugin install dist/kplant-core.zip --url=${PROD}`, [ZIP]],
  [`Invoke-WebRequest.ps1 -InFile dist/kplant-core.zip -Uri ${PROD}/`, [ZIP]],
  ['pnpm.cmd column-sync --publish', [PUBLISH]],
  ['C:\\Users\\me\\AppData\\Roaming\\npm\\pnpm.cmd column-sync --publish', [PUBLISH]],
  ['"C:\\Program Files\\nodejs\\npm.cmd" run column-sync -- --publish', [PUBLISH]],
  ['npx.cmd tsx tools/column-sync.ts --publish', [PUBLISH]],
  ['node.exe tools\\column-sync.mjs --publish', [PUBLISH]],
  ['pnpm.cmd seed-pages', [WRITE]],
  [`C:\\Users\\me\\AppData\\Roaming\\npm\\pnpm.cmd setup-site ${PROD}`, [WRITE]],
  ['npm.cmd run probe-cafe24', [WRITE]],
  ['& "C:\\Program Files\\nodejs\\node.exe" tools/seed-pages.mjs', [WRITE]],
  // 기존 형태도 그대로 잡는다
  [`curl -F file=@dist/kplant-core.zip ${PROD}/wp-admin/update.php`, [ZIP]],
  ['scp dist/kplant-theme.zip deploy@kplant.example.com:/tmp/', [ZIP]],
  [`Invoke-WebRequest -InFile dist/kplant-core.zip -Uri ${PROD}/`, [ZIP]],
  [`WP_URL=${PROD} pnpm column-sync --publish`, [PUBLISH]],
  [`$env:WP_URL = '${PROD}'; pnpm column-sync --publish`, [PUBLISH]],
  [`pnpm setup-site ${PROD}`, [WRITE]],
  ['npx tsx tools/seed-pages.ts', [WRITE]],
  ['pnpm run probe-cafe24', [WRITE]],
  [`echo ${LOCAL}; pnpm seed-pages`, [WRITE]], // 걸린 뒤 대상 판정은 gate-target.mjs
  ['echo $(pnpm seed-pages)', [WRITE]], // echo 안의 명령 치환은 실제로 실행된다
  ['bash -c "cd web && pnpm seed-pages"', [WRITE]],
  // 다운로드도 정규식에는 걸린다(통과 여부는 gate-target.mjs 가 다운로드로 판정)
  [`curl -o dist/kplant-core.zip ${PROD}/kplant-core.zip`, [ZIP]],
  // 5) 오탐 — 문자열·다른 스크립트 이름은 걸지 않는다
  ['echo "pnpm seed-pages"', []],
  ["Write-Host 'pnpm setup-site'", []],
  ['echo "pnpm column-sync --publish"', []],
  ['pnpm seed-pages-report', []],
  ['pnpm run seed-pages-report', []],
  ['pnpm column-sync-report --publish', []],
  ['pnpm column-sync --publish-preview', []],
  ['pnpm column-sync; echo --publish', []],
  ['pnpm test tests/unit/seed-pages.test.ts', []],
  ['cat dist/kplant-core.zip', []],
  ['mycurl.exe -T dist/kplant-core.zip https://x.example', []],
  ['pnpm build', []],
];

describe('.claude/gates.json match 정규식', () => {
  it('관문 3개가 있고 이름이 시험과 같다', () => {
    expect(gates.map((g) => g.name)).toEqual([ZIP, PUBLISH, WRITE]);
  });

  const commands = CASES.map(([c]) => c);
  const expected = CASES.map(([, names]) => gates.map((g) => names.includes(g.name)));

  it('JavaScript RegExp 결과가 기대값과 같다', () => {
    const got = commands.map((c) => gates.map((g) => toJsRegExp(g.match).test(c)));
    const diff = commands.filter((_, i) => JSON.stringify(got[i]) !== JSON.stringify(expected[i]));
    expect(diff).toEqual([]);
  });

  it('Python re 결과가 기대값과 같다(gate_bash.py 와 같은 엔진)', () => {
    const byGate = pythonMatches(gates.map((g) => g.match), commands);
    const got = commands.map((_, ci) => byGate.map((row) => row[ci]));
    const diff = commands.filter((_, i) => JSON.stringify(got[i]) !== JSON.stringify(expected[i]));
    expect(diff).toEqual([]);
  });
});

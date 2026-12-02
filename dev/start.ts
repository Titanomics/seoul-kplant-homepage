/**
 * 로컬 워드프레스(WordPress Playground CLI) 기동. `pnpm dev` → http://127.0.0.1:9412 (관리자 admin / password)
 * - 사이트는 매번 새로 만든다(server 명령은 임시 폴더 사용) → 시험이 늘 같은 상태에서 시작.
 * - 마운트는 Windows 경로의 `C:` 콜론과 충돌하지 않도록 CLI 문서의 `--mount-dir "<host>" "<vfs>"` 형식을 쓴다.
 * - Node 23+에서는 JSPI 플래그를 직접 넘겨 CLI가 자기 자신을 다시 띄우지 않게 한다(종료할 프로세스 1개).
 * - 이 PC 안(127.0.0.1)에서만 열린다: dev/loopback-only.mjs 프리로드(LAN·Tailscale 노출 차단, Task 1 수정 1번).
 *   pnpm dev·pnpm test:php·Playwright webServer(pnpm dev) 모두 이 startPlayground()를 거친다.
 * - 임시 폴더(사이트 DB·업로드가 생기는 곳)는 Windows 디스크 정리 대상 %TEMP% 밖: KPLANT_PG_TMP → 따로 준 TEMP·TMP → 홈 아래 kplant-pg-tmp
 *   (playgroundTempDir — 사고 2026-11-13 19:24·2026-11-15 16:26, Task 6 수정 11).
 */
import { spawn, type ChildProcess } from 'node:child_process';
import { existsSync, mkdirSync } from 'node:fs';
import { createRequire } from 'node:module';
import { connect } from 'node:net';
import { homedir } from 'node:os';
import { dirname, join, resolve, win32 } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

export const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..');
export const DEFAULT_PORT = 9412;

const MOUNTS: [host: string, vfs: string][] = [
  ['wp-content/themes/kplant', '/wordpress/wp-content/themes/kplant'],
  ['wp-content/plugins/kplant-core', '/wordpress/wp-content/plugins/kplant-core'],
  ['dev/mu-plugins', '/wordpress/wp-content/mu-plugins'],
  // 로컬 홈 예시 시드(dev/mu-plugins/kplant-dev-seed.php)가 읽는 사이트맵 원천(Task 7). 읽기만 한다.
  ['content', '/wordpress/wp-content/kplant-content'],
  // 칼럼 사본(네이버 RSS·글 HTML·golden.json) — 로컬 전용 kplant-column-fixtures.php 가 네이버 요청 대신 답하고, PHP 시험이 TS 결과와 대조한다(2026-11-29). 읽기만 한다.
  ['tools/column-sync/tests/fixtures', '/wordpress/wp-content/kplant-column-fixtures'],
];

/**
 * 요청 처리 스레드 수(Playground CLI `--workers=<n>`, 기본 min(6, cpus-1)) — 환경 변수 KPLANT_PG_WORKERS(양의 정수)로 줄인다(서버당 메모리 절약).
 * 값이 없으면(빈 값 포함) 인자를 붙이지 않는다(기본 동작 그대로). 양의 정수가 아니면 오류.
 */
export function workerArgs(env: NodeJS.ProcessEnv = process.env): string[] {
  const raw = env.KPLANT_PG_WORKERS;
  if (raw === undefined || raw.trim() === '') return [];
  if (!/^[1-9][0-9]*$/.test(raw.trim())) {
    throw new Error(`KPLANT_PG_WORKERS는 양의 정수여야 한다(받은 값 "${raw}").`);
  }
  return [`--workers=${raw.trim()}`];
}

/** 로컬 시험 PHP 판(기본 8.3). */
export const DEFAULT_PHP = '8.3';

/**
 * Playground PHP 판(`--php=X.Y`) — 환경 변수 KPLANT_PG_PHP(예: 8.4)로 바꾼다. 카페24 뉴매니지드는 신청 때 PHP 판을 정해야 하고
 * (나중에 바꾸면 서버 자료 전부 삭제 — runbook §3-1, 2026-11-25) 8.4 로 신청하므로, 같은 시험을 8.4 로도 돌려 보려고 둔다.
 * 값이 없으면(빈 값 포함) 기본 8.3. "숫자.숫자"가 아니면 오류.
 */
export function phpArg(env: NodeJS.ProcessEnv = process.env): string {
  const raw = env.KPLANT_PG_PHP;
  if (raw === undefined || raw.trim() === '') return `--php=${DEFAULT_PHP}`;
  if (!/^[0-9]\.[0-9]$/.test(raw.trim())) throw new Error(`KPLANT_PG_PHP는 "8.4" 같은 PHP 판이어야 한다(받은 값 "${raw}").`);
  return `--php=${raw.trim()}`;
}

/**
 * Playground 자식 프로세스의 임시 폴더(TEMP·TMP) — Playground CLI 는 사이트(DB·업로드)를 os.tmpdir() 아래에 만든다. Windows 디스크 정리가
 * %TEMP%(…\AppData\Local\Temp)를 지워 떠 있는 사이트가 깨졌다(사고 2026-11-13 19:24, 2026-11-15 16:26). 정하는 순서:
 *   1) KPLANT_PG_TMP(저장소 설정 — 어느 OS 든) → 그 폴더
 *   2) TEMP·TMP 를 시스템 기본(%LOCALAPPDATA%\Temp — 그 안의 하위 폴더 포함) 밖으로 따로 줬으면 → 그 값(둘 다 같은 폴더로)
 *   3) Windows 에서 따로 주지 않았으면(없음·기본) → 홈 아래 고정 폴더 ~/kplant-pg-tmp
 *   4) 그 밖(Windows 밖) → null(바꾸지 않음)
 */
export function playgroundTempDir(
  env: NodeJS.ProcessEnv = process.env,
  platform: NodeJS.Platform = process.platform,
  home: string = homedir(),
): string | null {
  const own = env.KPLANT_PG_TMP?.trim();
  if (own) return own;
  if (platform !== 'win32') return null;
  const systemTemp = win32.join(env.LOCALAPPDATA?.trim() || win32.join(home, 'AppData', 'Local'), 'Temp');
  const inSystemTemp = (dir: string) => {
    const rel = win32.relative(systemTemp.toLowerCase(), win32.resolve(dir).toLowerCase());
    return rel === '' || (!rel.startsWith('..') && !win32.isAbsolute(rel));
  };
  const given = [env.TEMP, env.TMP].map((v) => v?.trim() ?? '').find((v) => v !== '' && !inSystemTemp(v));
  return given ?? win32.join(home, 'kplant-pg-tmp');
}

/**
 * 자식 프로세스 환경: playgroundTempDir() 이 정한 폴더가 있으면 만들고(없으면) TEMP·TMP 를 그 폴더로, 없으면 받은 환경 그대로.
 * makeDir 는 시험용 — 리눅스 CI 에서 'win32' 판정을 시험할 때 Windows 경로(C:\…)를 실제 디스크에 만들지 않게 바꿔 끼운다.
 */
export function preparePlaygroundTemp(
  env: NodeJS.ProcessEnv = process.env,
  platform: NodeJS.Platform = process.platform,
  home: string = homedir(),
  makeDir: (dir: string) => void = (dir) => mkdirSync(dir, { recursive: true }),
): NodeJS.ProcessEnv {
  const dir = playgroundTempDir(env, platform, home);
  if (dir === null) return env;
  makeDir(dir);
  return { ...env, TEMP: dir, TMP: dir };
}

function portInUse(port: number): Promise<boolean> {
  return new Promise((done) => {
    const sock = connect({ host: '127.0.0.1', port });
    sock.once('connect', () => (sock.destroy(), done(true)));
    sock.once('error', () => done(false));
  });
}

// CLI는 blueprint를 끝까지 실행한 뒤에만 이 줄을 찍는다(문구는 CLI CI가 검사하는 고정 문구).
// /wp-json/ 200만 보면 blueprint 도중에 "준비됨"으로 잘못 판정한다(2026-11-12 실측).
const CLI_READY = 'WordPress is running on';

async function waitReady(
  url: string,
  child: ChildProcess,
  cliReady: () => boolean,
  output: () => string,
  timeoutMs: number,
) {
  const deadline = Date.now() + timeoutMs;
  let exited: number | null | undefined;
  child.once('exit', (code) => (exited = code));
  while (Date.now() < deadline) {
    if (exited !== undefined) throw new Error(`Playground가 기동 중 종료됨(code ${exited})\n${output()}`);
    if (!cliReady()) {
      await new Promise((r) => setTimeout(r, 1000));
      continue;
    }
    try {
      const res = await fetch(`${url}/wp-json/`, { signal: AbortSignal.timeout(5000) });
      if (res.status === 200) return;
    } catch {
      // 아직 기동 중
    }
    await new Promise((r) => setTimeout(r, 1000));
  }
  throw new Error(`Playground가 ${timeoutMs / 1000}초 안에 준비되지 않음\n${output()}`);
}

export async function startPlayground(
  opts: { port?: number; echo?: boolean; timeoutMs?: number; onUnexpectedExit?: (code: number | null) => void } = {},
): Promise<{ url: string; stop(): Promise<void> }> {
  const { port = DEFAULT_PORT, echo = false, timeoutMs = 600_000, onUnexpectedExit } = opts;
  const url = `http://127.0.0.1:${port}`;
  if (await portInUse(port)) {
    throw new Error(`포트 ${port}이 이미 사용 중이다. 떠 있는 Playground(또는 다른 프로그램)를 먼저 끈다.`);
  }

  const require = createRequire(import.meta.url);
  const cli = join(dirname(require.resolve('@wp-playground/cli/package.json')), 'wp-playground.js');
  const nodeFlags = Number(process.versions.node.split('.')[0]) >= 23 ? ['--experimental-wasm-jspi'] : [];
  const args = [
    ...nodeFlags,
    // CLI에 host 옵션이 없어 '::'(모든 주소)로 열린다 → 이 프로세스에만 루프백 전용 프리로드를 넣는다(전역 NODE_OPTIONS 아님).
    '--import',
    pathToFileURL(join(ROOT, 'dev/loopback-only.mjs')).href,
    cli,
    'server',
    `--port=${port}`,
    phpArg(),
    '--wp=latest',
    `--blueprint=${join(ROOT, 'dev/blueprint.json')}`,
    '--blueprint-may-read-adjacent-files',
    ...workerArgs(),
  ];
  for (const [host, vfs] of MOUNTS) {
    const abs = join(ROOT, host);
    if (!existsSync(abs)) throw new Error(`마운트할 폴더가 없다: ${host}`);
    args.push('--mount-dir', abs, vfs);
  }

  // 임시 폴더(TEMP·TMP)는 Windows 디스크 정리 대상(%TEMP%) 밖으로 — playgroundTempDir().
  const env = preparePlaygroundTemp();
  const child = spawn(process.execPath, args, { cwd: ROOT, stdio: ['ignore', 'pipe', 'pipe'], windowsHide: true, env });
  if (echo && env.TEMP !== process.env.TEMP) process.stdout.write(`Playground 임시 폴더: ${env.TEMP}\n`);
  let log = '';
  let sawReady = false;
  const keep = (chunk: Buffer) => {
    const s = chunk.toString('utf8');
    log = (log + s).slice(-20_000);
    sawReady ||= log.includes(CLI_READY);
    if (echo) process.stdout.write(s);
  };
  child.stdout?.on('data', keep);
  child.stderr?.on('data', keep);

  let stopping = false;
  const stop = () =>
    new Promise<void>((done) => {
      stopping = true;
      if (child.exitCode !== null || child.signalCode !== null) return done();
      child.once('exit', () => done());
      child.kill();
    });

  try {
    await waitReady(url, child, () => sawReady, () => log.slice(-4000), timeoutMs);
  } catch (e) {
    await stop();
    throw e;
  }
  child.once('exit', (code) => {
    if (!stopping) onUnexpectedExit?.(code);
  });
  return { url, stop };
}

if (process.argv[1] && fileURLToPath(import.meta.url) === process.argv[1]) {
  startPlayground({
    echo: true,
    onUnexpectedExit: (code) => {
      console.error(`Playground가 예기치 않게 종료됨(code ${code})`);
      process.exit(1);
    },
  })
    .then(({ url, stop }) => {
      console.log(`\n로컬 워드프레스 준비됨: ${url} (관리자 admin / password) — 끄려면 Ctrl+C`);
      const quit = () => stop().then(() => process.exit(0));
      process.on('SIGINT', quit);
      process.on('SIGTERM', quit);
    })
    .catch((e) => {
      console.error(e instanceof Error ? e.message : e);
      process.exit(1);
    });
}

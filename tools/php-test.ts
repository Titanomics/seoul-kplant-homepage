/**
 * `pnpm test:php` — 로컬 워드프레스 안에서 kplant-core/tests/*.test.php 를 돌린다.
 * 러너는 dev/mu-plugins/kplant-test-runner.php(로컬 전용, 배포 zip 제외): POST /wp-json/kplant-test/v1/run
 * 대상: WP_URL(기본 http://127.0.0.1:9412). 서버가 떠 있지 않으면 Playground를 띄우고 끝나면 끈다.
 * 로컬(127.0.0.1·localhost)이 아니면 거부한다.
 * 러너 요청은 node:http 로 보낸다(RUN_TIMEOUT_MS) — Node fetch(undici)의 응답 헤더 시한 300초를 이 PC 부하에서 전체 시험(383~520초)이 넘어
 * `fetch failed` 로 집계를 못 받았다(Task 6 수정 10·Codex 재확인 7). 러너는 시험이 다 끝나야 응답한다.
 */
import { request as httpRequest } from 'node:http';
import { request as httpsRequest } from 'node:https';
import { fileURLToPath } from 'node:url';
import { startPlayground } from '../dev/start';

/** 러너 응답을 기다리는 상한(밀리초) — 응답이 이만큼 오지 않으면 실패. Node fetch 의 헤더 시한(300초)보다 넉넉하게 1시간. */
export const RUN_TIMEOUT_MS = 60 * 60 * 1000;

export interface PhpTestResult {
  passed: number;
  failed: { file: string; name: string; message: string }[];
}

export function summarize(r: PhpTestResult): { text: string; exitCode: number } {
  const lines = [`passed: ${r.passed}`, `failed: ${r.failed.length}`];
  for (const f of r.failed) lines.push(`✗ ${f.file} › ${f.name}: ${f.message}`);
  const none = r.passed + r.failed.length === 0;
  if (none) lines.push('✗ 돈 시험이 하나도 없다 — kplant-core/tests/*.test.php 를 확인한다');
  return { text: lines.join('\n'), exitCode: r.failed.length > 0 || none ? 1 : 0 };
}

export function isLocalUrl(url: string): boolean {
  const host = new URL(url).hostname;
  return host === '127.0.0.1' || host === 'localhost';
}

async function reachable(url: string): Promise<boolean> {
  try {
    return (await fetch(`${url}/wp-json/`, { signal: AbortSignal.timeout(5000) })).status === 200;
  } catch {
    return false;
  }
}

/** POST /wp-json/kplant-test/v1/run — fetch 가 아니라 node:http(헤더 시한 없음) + 상한 timeoutMs(소켓이 그만큼 조용하면 끊는다). */
export function runPhpTests(baseUrl: string, timeoutMs: number = RUN_TIMEOUT_MS): Promise<PhpTestResult> {
  const url = new URL(`${baseUrl.replace(/\/$/, '')}/wp-json/kplant-test/v1/run`);
  const send = url.protocol === 'https:' ? httpsRequest : httpRequest;
  return new Promise((resolve, reject) => {
    const req = send(url, { method: 'POST' }, (res) => {
      const chunks: Buffer[] = [];
      res.on('data', (chunk: Buffer) => chunks.push(chunk));
      res.on('error', reject);
      res.on('end', () => {
        const body = Buffer.concat(chunks).toString('utf8');
        if (res.statusCode !== 200) {
          reject(new Error(`러너 응답 HTTP ${res.statusCode}: ${body.slice(0, 500)}`));
          return;
        }
        try {
          resolve(JSON.parse(body) as PhpTestResult);
        } catch {
          reject(new Error(`러너 응답이 JSON 이 아니다: ${body.slice(0, 500)}`));
        }
      });
    });
    req.setTimeout(timeoutMs, () => req.destroy(new Error(`러너 응답이 ${Math.round(timeoutMs / 1000)}초 안에 오지 않았다`)));
    req.on('error', reject);
    req.end();
  });
}

async function main() {
  const url = (process.env.WP_URL ?? 'http://127.0.0.1:9412').replace(/\/$/, '');
  if (!isLocalUrl(url)) throw new Error(`test:php는 로컬에서만 돈다(대상 ${url}).`);
  const server = (await reachable(url)) ? null : await startPlayground({ port: Number(new URL(url).port) || 80 });
  try {
    const { text, exitCode } = summarize(await runPhpTests(url));
    console.log(text);
    process.exitCode = exitCode;
  } finally {
    await server?.stop();
  }
}

if (process.argv[1] && fileURLToPath(import.meta.url) === process.argv[1]) {
  main().catch((e) => {
    console.error(e instanceof Error ? e.message : e);
    process.exit(1);
  });
}

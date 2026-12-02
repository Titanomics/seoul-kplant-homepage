import { createServer, type Server } from 'node:http';
import type { AddressInfo } from 'node:net';
import { afterEach, describe, expect, it } from 'vitest';
import { isLocalUrl, RUN_TIMEOUT_MS, runPhpTests, summarize } from '../../tools/php-test';

// 러너 요청 시간 제한(Task 6 수정 11 chore — Codex 재확인 7·수정 10 의 `fetch failed`): 전체 시험이 300초를 넘으면 Node fetch(undici) 헤더 시한에 끊겼다.
describe('runPhpTests — 러너 요청은 fetch 가 아니라 node:http, 상한 RUN_TIMEOUT_MS', () => {
  let server: Server | undefined;
  const realFetch = globalThis.fetch;
  afterEach(async () => {
    globalThis.fetch = realFetch;
    await new Promise<void>((done) => (server ? server.close(() => done()) : done()));
    server = undefined;
  });
  /** POST /wp-json/kplant-test/v1/run 에 delayMs 뒤 status·body 로 답하는 로컬 서버. */
  async function runner(delayMs: number, status = 200, body = '{"passed":3,"failed":[]}'): Promise<string> {
    server = createServer((req, res) => {
      const ok = req.method === 'POST' && req.url === '/wp-json/kplant-test/v1/run';
      setTimeout(() => res.writeHead(ok ? status : 404, { 'Content-Type': 'application/json' }).end(ok ? body : '{}'), delayMs);
    });
    await new Promise<void>((done) => server!.listen(0, '127.0.0.1', () => done()));
    return `http://127.0.0.1:${(server!.address() as AddressInfo).port}/`;
  }

  it('기본 상한은 Node fetch 헤더 시한(300초)보다 넉넉하다(1시간)', () => {
    expect(RUN_TIMEOUT_MS).toBe(60 * 60 * 1000);
    expect(RUN_TIMEOUT_MS).toBeGreaterThan(300_000);
  });

  it('fetch 를 쓰지 않는다(전역 fetch 가 실패해도 결과를 받는다) — 늦게 오는 응답도 기다려 결과를 돌려준다', async () => {
    const url = await runner(300);
    globalThis.fetch = (() => Promise.reject(new Error('fetch 를 쓰면 안 된다'))) as typeof fetch;
    await expect(runPhpTests(url)).resolves.toEqual({ passed: 3, failed: [] });
  });

  it('상한 안에 응답이 없으면 실패(조용히 기다리지 않는다)', async () => {
    const url = await runner(1000);
    await expect(runPhpTests(url, 100)).rejects.toThrow(/초 안에 오지 않았다/);
  });

  it('HTTP 200 이 아니면 상태와 본문으로 실패', async () => {
    const url = await runner(0, 500, '{"code":"kplant_test_name_clash"}');
    await expect(runPhpTests(url)).rejects.toThrow(/러너 응답 HTTP 500: \{"code":"kplant_test_name_clash"\}/);
  });
});

describe('summarize', () => {
  it('실패가 없으면 passed 줄을 내고 종료 코드 0', () => {
    expect(summarize({ passed: 1, failed: [] })).toEqual({ text: 'passed: 1\nfailed: 0', exitCode: 0 });
  });

  it('실패가 있으면 파일·이름·메시지를 한 줄씩 내고 종료 코드 1', () => {
    const r = summarize({ passed: 2, failed: [{ file: 'a.test.php', name: '합', message: '기대 2, 실제 3' }] });
    expect(r.exitCode).toBe(1);
    expect(r.text).toBe('passed: 2\nfailed: 1\n✗ a.test.php › 합: 기대 2, 실제 3');
  });

  it('시험이 하나도 안 돌았으면 실패로 본다(경로·러너 설정 오류를 조용히 넘기지 않음)', () => {
    expect(summarize({ passed: 0, failed: [] })).toEqual({
      text: 'passed: 0\nfailed: 0\n✗ 돈 시험이 하나도 없다 — kplant-core/tests/*.test.php 를 확인한다',
      exitCode: 1,
    });
  });
});

describe('isLocalUrl', () => {
  it('127.0.0.1·localhost만 로컬로 본다', () => {
    expect(isLocalUrl('http://127.0.0.1:9412')).toBe(true);
    expect(isLocalUrl('http://localhost:9412/')).toBe(true);
    expect(isLocalUrl('https://kplant.example.com')).toBe(false);
    expect(isLocalUrl('http://127.0.0.1.example.com')).toBe(false);
  });
});

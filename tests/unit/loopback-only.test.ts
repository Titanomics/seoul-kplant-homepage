import { spawnSync } from 'node:child_process';
import { describe, expect, it } from 'vitest';

/**
 * dev/loopback-only.mjs — Playground 프로세스에만 `node --import` 로 넣는 프리로드.
 * Playground CLI(3.1.64)는 host 옵션 없이 app.listen(port)만 해서 '::'(모든 주소)로 열린다(Task 1 수정 1번).
 * 시험은 별도 Node 프로세스에서 돌린다(이 시험 프로세스의 net 을 바꾸지 않게).
 */
const PRELOAD = new URL('../../dev/loopback-only.mjs', import.meta.url).href;

function runWithPreload(script: string): unknown {
  const r = spawnSync(process.execPath, ['--import', PRELOAD, '--input-type=module', '-e', script], {
    encoding: 'utf8',
    timeout: 20_000,
  });
  if (r.status !== 0) throw new Error(`자식 프로세스 실패(${r.status}): ${r.stderr}`);
  return JSON.parse(r.stdout.trim().split('\n').at(-1)!);
}

describe('dev/loopback-only.mjs', () => {
  it('주소 없이(또는 ::·0.0.0.0으로) listen 해도 127.0.0.1에만 묶인다', () => {
    const got = runWithPreload(`
      import net from 'node:net';
      import http from 'node:http';
      const forms = [[0], [0, '::'], [0, '0.0.0.0', 511], [{ port: 0 }], [{ port: 0, host: '::' }], []];
      const out = [];
      for (const args of forms) {
        const s = args.length === 1 && typeof args[0] === 'object' ? http.createServer() : net.createServer();
        await new Promise((ok) => s.listen(...args, ok));
        out.push(s.address().address);
        await new Promise((ok) => s.close(ok));
      }
      console.log(JSON.stringify(out));
    `);
    expect(got).toEqual(['127.0.0.1', '127.0.0.1', '127.0.0.1', '127.0.0.1', '127.0.0.1', '127.0.0.1']);
  });

  it('루프백이 아닌 곳에서 온 연결은 처리기에 닿기 전에 끊는다(이중 방어)', () => {
    const got = runWithPreload(`
      import net from 'node:net';
      const handled = [];
      const s = net.createServer((sock) => handled.push(sock.remoteAddress));
      await new Promise((ok) => s.listen(0, ok));
      const fake = (remoteAddress) => ({ remoteAddress, destroyed: false, destroy() { this.destroyed = true; } });
      const socks = ['192.168.0.17', '100.103.181.62', 'fd7a:115c:a1e0::fd2b:b53f', undefined, '127.0.0.1', '::1', '::ffff:127.0.0.1'].map(fake);
      for (const sock of socks) s.emit('connection', sock);
      await new Promise((ok) => s.close(ok));
      console.log(JSON.stringify({ destroyed: socks.map((x) => x.destroyed), handled }));
    `);
    expect(got).toEqual({
      destroyed: [true, true, true, true, false, false, false],
      handled: ['127.0.0.1', '::1', '::ffff:127.0.0.1'],
    });
  });

  it('실제 TCP — 127.0.0.1로는 응답한다', () => {
    const got = runWithPreload(`
      import http from 'node:http';
      const s = http.createServer((q, r) => r.end('ok'));
      await new Promise((ok) => s.listen(0, ok));
      const res = await fetch('http://127.0.0.1:' + s.address().port + '/');
      const body = await res.text();
      await new Promise((ok) => s.close(ok));
      console.log(JSON.stringify([res.status, body]));
    `);
    expect(got).toEqual([200, 'ok']);
  });
});

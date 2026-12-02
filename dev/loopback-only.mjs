/**
 * 로컬 Playground 를 이 PC 안(루프백)에서만 열리게 하는 Node 프리로드. dev/start.ts 가 Playground 자식 프로세스에만
 * `node --import <이 파일>` 로 넣는다(전역 NODE_OPTIONS 아님 — 다른 Node 프로세스에는 영향 없음).
 *
 * 왜: @wp-playground/cli 3.1.64 `server` 에는 host 옵션이 없고 app.listen(port) 만 해서 '::'(모든 주소)로 열린다.
 *   → 같은 망(LAN 192.168.x·Tailscale 100.x)에서 관리자 admin/password 사이트와 시험 러너가 열려 있었다(2026-11-12 실측).
 *   php-wasm 은 $_SERVER['REMOTE_ADDR'] 를 늘 '127.0.0.1' 로 고정하므로 PHP 쪽에서는 요청이 어디서 왔는지 알 수 없다.
 *   그래서 막는 자리는 여기(Node) 하나다.
 *
 * 1) 묶기: 포트로 여는 listen 은 주소를 127.0.0.1 로 바꾼다(루프백 주소를 직접 준 경우는 그대로).
 * 2) 이중 방어: 그래도 루프백이 아닌 곳에서 연결이 오면 처리기(HTTP)에 넘기기 전에 끊는다.
 * Playground CLI 가 JSPI 플래그로 자신을 다시 띄울 때도 process.execArgv 를 넘기므로 이 프리로드가 따라간다.
 */
import net from 'node:net';

const LOOPBACK_HOST = '127.0.0.1';

/** 127.0.0.0/8 · ::1 · IPv4 대응 IPv6(::ffff:127.x) */
export const isLoopback = (address) =>
  typeof address === 'string' && /^(?:127(?:\.\d{1,3}){3}|::1|::ffff:127(?:\.\d{1,3}){3})$/i.test(address);

const isLoopbackHost = (host) => host === 'localhost' || isLoopback(host);

/** listen 인자에서 포트로 여는 경우만 주소를 루프백으로 고친다(파이프 경로·핸들은 그대로). */
function forceLoopback(args) {
  const first = args[0];
  if (args.length === 0 || typeof first === 'function') return [0, LOOPBACK_HOST, ...args];
  if (typeof first === 'number' || (typeof first === 'string' && /^\d+$/.test(first))) {
    if (typeof args[1] === 'string') return isLoopbackHost(args[1]) ? args : [first, LOOPBACK_HOST, ...args.slice(2)];
    return [first, LOOPBACK_HOST, ...args.slice(1)];
  }
  if (first && typeof first === 'object' && !('path' in first) && !('fd' in first) && !('_handle' in first) && !('handle' in first)) {
    return isLoopbackHost(first.host) ? args : [{ ...first, host: LOOPBACK_HOST }, ...args.slice(1)];
  }
  return args;
}

const DROP = Symbol('kplant.loopbackOnly');
const originalListen = net.Server.prototype.listen;

net.Server.prototype.listen = function listenLoopbackOnly(...args) {
  if (!this[DROP]) {
    this[DROP] = true;
    const originalEmit = this.emit;
    this.emit = function emitLoopbackOnly(event, socket, ...rest) {
      if (event === 'connection' && !isLoopback(socket?.remoteAddress)) {
        socket?.destroy?.();
        return false;
      }
      return originalEmit.call(this, event, socket, ...rest);
    };
  }
  return originalListen.apply(this, forceLoopback(args));
};

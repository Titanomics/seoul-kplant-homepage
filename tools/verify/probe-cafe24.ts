/**
 * `pnpm probe-cafe24 <baseUrl>` — 카페24(운영 호스팅) 실측(Task 14, 설계서 §10 0단계).
 *
 * 1) UA 5종(GPTBot·ClaudeBot·OAI-SearchBot·Yeti·일반 브라우저)으로 /, /robots.txt, /llms.txt, /sitemap_index.xml 을 익명 GET
 *    → 상태코드·응답 시간·응답 헤더(전부, set-cookie 값은 기록 안 함) 기록. 호스팅 방화벽이 학습·검색 봇을 막으면 "대표 보고".
 * 2) REST 쓰기: 응용 프로그램 비밀번호(.env 의 WP_USER·WP_APP_PASSWORD — setup-site 와 같은 파서)로 고정 페이지 초안 1건을 만들고
 *    바로 영구 삭제(force=true). 401 이면 호스팅이 Authorization 머리를 PHP 에 넘기지 않는지 확인(카페24 문의).
 * 결과 = reports/probe-cafe24-YYYYMMDD-HHMM.{json,md}(KST), 판정이 모두 "통과"면 종료 0, 아니면 1.
 *
 * 대상: setup-site 와 같은 규칙(http:// 는 이 PC 루프백만, 운영은 https:// 만 — 비밀번호 평문 전송 0). 운영 실행은 대표가 한다
 * (.claude/gates.json A안 — 클로드 실행은 http://127.0.0.1:9412 만 통과). 요청은 하나씩 차례로(방화벽 속도 제한을 건드리지 않게).
 */
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { parseBaseUrl, readCredentials, type Credentials } from '../setup-site';
import { kstStamp } from './src/report';

/** 봇이 실제로 보내는 UA(공개 문서의 형식). 방화벽은 보통 토큰(GPTBot 등) 글자로 고른다. */
export const PROBE_AGENTS = [
  { name: 'GPTBot', kind: '학습 봇(OpenAI)', ua: 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; GPTBot/1.1; +https://openai.com/gptbot)' },
  { name: 'ClaudeBot', kind: '학습 봇(Anthropic)', ua: 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; ClaudeBot/1.0; +claudebot@anthropic.com)' },
  { name: 'OAI-SearchBot', kind: '검색 봇(OpenAI)', ua: 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; OAI-SearchBot/1.0; +https://openai.com/searchbot)' },
  { name: 'Yeti', kind: '검색 봇(네이버)', ua: 'Mozilla/5.0 (compatible; Yeti/1.1; +https://naver.me/spd)' },
  { name: '일반 브라우저', kind: '사람', ua: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36' },
] as const;

export const PROBE_PATHS = ['/', '/robots.txt', '/llms.txt', '/sitemap_index.xml'] as const;

/** 막힘으로 보는 상태(0 = 연결 오류). */
const BLOCKED = new Set([0, 401, 403, 406, 429, 451, 503]);
const HIDDEN_HEADERS = new Set(['set-cookie']);

export interface ProbeRequest {
  agent: string;
  path: string;
  status: number;
  ms: number;
  location: string;
  headers: Record<string, string>;
  error?: string;
}

export interface Verdict {
  item: string;
  result: '통과' | '대표 보고' | '확인 필요' | '실패';
  note: string;
}

export interface ProbeResult {
  base: string;
  at: string;
  account: string;
  requests: ProbeRequest[];
  rest: { createStatus: number; id: number | null; deleteStatus: number | null; createMs: number; deleteMs: number | null; error?: string };
  verdicts: Verdict[];
  ok: boolean;
}

function headerRecord(h: Headers): Record<string, string> {
  const out: Record<string, string> = {};
  h.forEach((v, k) => {
    out[k] = HIDDEN_HEADERS.has(k.toLowerCase()) ? '(기록 안 함)' : v;
  });
  return out;
}

const code = (body: unknown) => (body && typeof body === 'object' ? String((body as { code?: unknown }).code ?? '') : '');

export async function probeCafe24(opts: { baseUrl: string; auth: Credentials; fetchImpl?: typeof fetch; now?: () => Date; log?: (s: string) => void }): Promise<ProbeResult> {
  const base = parseBaseUrl(opts.baseUrl);
  const f = opts.fetchImpl ?? fetch;
  const log = opts.log ?? (() => {});
  const at = (opts.now ?? (() => new Date()))().toISOString();
  const requests: ProbeRequest[] = [];

  for (const a of PROBE_AGENTS) {
    for (const path of PROBE_PATHS) {
      const t0 = Date.now();
      try {
        const res = await f(base + path, {
          redirect: 'manual',
          headers: { 'User-Agent': a.ua, Accept: 'text/html,application/xhtml+xml,*/*;q=0.8', 'Cache-Control': 'no-cache' },
          signal: AbortSignal.timeout(60_000),
        });
        await res.arrayBuffer();
        requests.push({ agent: a.name, path, status: res.status, ms: Date.now() - t0, location: res.headers.get('location') ?? '', headers: headerRecord(res.headers) });
      } catch (e) {
        requests.push({ agent: a.name, path, status: 0, ms: Date.now() - t0, location: '', headers: {}, error: e instanceof Error ? e.message : String(e) });
      }
      log(`${a.name} ${path} → ${requests.at(-1)!.status}`);
    }
  }

  // REST 초안 1건 만들고 지우기(응용 프로그램 비밀번호).
  const authorization = `Basic ${Buffer.from(`${opts.auth.user}:${opts.auth.appPassword}`).toString('base64')}`;
  const rest: ProbeResult['rest'] = { createStatus: 0, id: null, deleteStatus: null, createMs: 0, deleteMs: null };
  let t0 = Date.now();
  try {
    const res = await f(`${base}/wp-json/wp/v2/pages`, {
      method: 'POST',
      redirect: 'manual',
      headers: { Authorization: authorization, 'Content-Type': 'application/json', Accept: 'application/json' },
      body: JSON.stringify({ title: 'probe-cafe24 실측 — 곧 지움', status: 'draft', content: '' }),
      signal: AbortSignal.timeout(60_000),
    });
    const text = await res.text();
    let body: unknown = null;
    try {
      body = JSON.parse(text);
    } catch {
      // HTML 오류 화면
    }
    rest.createStatus = res.status;
    rest.createMs = Date.now() - t0;
    if (res.status === 201) rest.id = Number((body as { id?: unknown })?.id) || null;
    else rest.error = code(body) || `HTTP ${res.status}`;
  } catch (e) {
    rest.createMs = Date.now() - t0;
    rest.error = e instanceof Error ? e.message : String(e);
  }
  if (rest.id !== null) {
    t0 = Date.now();
    try {
      const res = await f(`${base}/wp-json/wp/v2/pages/${rest.id}?force=true`, {
        method: 'DELETE',
        redirect: 'manual',
        headers: { Authorization: authorization, Accept: 'application/json' },
        signal: AbortSignal.timeout(60_000),
      });
      await res.arrayBuffer();
      rest.deleteStatus = res.status;
    } catch (e) {
      rest.deleteStatus = 0;
      rest.error = e instanceof Error ? e.message : String(e);
    }
    rest.deleteMs = Date.now() - t0;
  }
  log(`REST 초안 만들기 ${rest.createStatus} · 지우기 ${rest.deleteStatus ?? '-'}`);

  const verdicts: Verdict[] = PROBE_AGENTS.map((a) => {
    const mine = requests.filter((r) => r.agent === a.name);
    const list = mine.map((r) => `${r.path} ${r.status || '연결 오류'}`).join(' · ');
    const item = `${a.name}(${a.kind})`;
    if (mine.some((r) => BLOCKED.has(r.status))) return { item, result: '대표 보고', note: `막힘 — ${list}. 카페24 방화벽·보안 설정에서 이 UA 허용 여부를 확인한다.` };
    if (mine.every((r) => r.status === 200)) return { item, result: '통과', note: list };
    return { item, result: '확인 필요', note: `${list}${mine.find((r) => r.location) ? ` (리다이렉트 → ${mine.find((r) => r.location)!.location})` : ''}` };
  });
  const restVerdict: Verdict = (() => {
    const item = 'REST 초안 만들기·지우기(응용 프로그램 비밀번호)';
    if (rest.createStatus === 201 && rest.deleteStatus === 200) return { item, result: '통과', note: `초안 #${rest.id} 만듦 201 → 영구 삭제 200` };
    if (rest.createStatus === 401)
      return { item, result: '실패', note: '401 — Authorization 머리가 PHP(워드프레스)까지 전달되는지 카페24에 문의하고, .env 의 계정·응용 프로그램 비밀번호를 확인한다.' };
    if (rest.createStatus === 403) return { item, result: '실패', note: `403(${rest.error ?? ''}) — 계정 역할(고정 페이지 초안 권한) 또는 호스팅 보안 장비 차단을 확인한다.` };
    if (rest.id !== null) return { item, result: '실패', note: `초안 #${rest.id} 는 만들었지만 지우기 ${rest.deleteStatus} — 관리 화면 고정 페이지 > 휴지통에서 직접 지운다.` };
    return { item, result: '실패', note: `만들기 HTTP ${rest.createStatus || '연결 오류'} ${rest.error ?? ''}`.trim() };
  })();
  verdicts.push(restVerdict);
  return { base, at, account: opts.auth.user, requests, rest, verdicts, ok: verdicts.every((v) => v.result === '통과') };
}

const SHOWN_HEADERS = ['server', 'content-type', 'cache-control', 'x-cache', 'age', 'x-powered-by', 'x-litespeed-cache', 'cf-cache-status', 'x-robots-tag'];

export function probeMarkdown(r: ProbeResult): string {
  const cell = (s: string) => s.replace(/\|/g, '\\|').replace(/\r?\n/g, ' ');
  return [
    `# 카페24 실측 — ${r.base}`,
    '',
    `- 실측 ${r.at} · REST 계정 ${r.account} · 종합 **${r.ok ? '모두 통과' : '확인할 항목 있음'}**`,
    '',
    '## 판정',
    '',
    '| 항목 | 판정 | 내용 |',
    '|---|---|---|',
    ...r.verdicts.map((v) => `| ${cell(v.item)} | ${v.result} | ${cell(v.note)} |`),
    '',
    '## 요청(UA별 상태코드·응답 헤더 일부 — 전체는 JSON)',
    '',
    `| UA | 경로 | 상태 | ms | ${SHOWN_HEADERS.join(' | ')} |`,
    `|---|---|---|---|${SHOWN_HEADERS.map(() => '---').join('|')}|`,
    ...r.requests.map((q) => `| ${q.agent} | ${q.path} | ${q.status || `연결 오류 ${q.error ?? ''}`} | ${q.ms} | ${SHOWN_HEADERS.map((h) => cell(q.headers[h] ?? '')).join(' | ')} |`),
    '',
    `REST: 만들기 ${r.rest.createStatus} (${r.rest.createMs}ms) · 지우기 ${r.rest.deleteStatus ?? '-'}${r.rest.deleteMs !== null ? ` (${r.rest.deleteMs}ms)` : ''}`,
    '',
  ].join('\n');
}

export async function main(
  argv: string[],
  io: { cwd: string; log: (s: string) => void; error: (s: string) => void; fetchImpl?: typeof fetch; now?: () => Date } = {
    cwd: process.cwd(),
    log: (s) => console.log(s),
    error: (s) => console.error(s),
  },
): Promise<number> {
  try {
    if (argv.length !== 1) throw new Error('인자는 대상 주소 하나. 사용법: pnpm probe-cafe24 https://사이트주소  (인증은 .env 의 WP_USER·WP_APP_PASSWORD)');
    const baseUrl = parseBaseUrl(argv[0]);
    let envText: string;
    try {
      envText = readFileSync(join(io.cwd, '.env'), 'utf8');
    } catch {
      throw new Error('.env 가 없다 — WP_USER·WP_APP_PASSWORD(응용 프로그램 비밀번호)를 .env 에 둔다(git 밖).');
    }
    const auth = readCredentials(envText);
    const now = io.now ?? (() => new Date());
    io.log(`대상 ${baseUrl} · 계정 ${auth.user}`);
    const r = await probeCafe24({ baseUrl, auth, fetchImpl: io.fetchImpl, now });
    const dir = join(io.cwd, 'reports');
    mkdirSync(dir, { recursive: true });
    const name = `probe-cafe24-${kstStamp(now())}`;
    writeFileSync(join(dir, `${name}.json`), JSON.stringify(r, null, 1) + '\n');
    const md = probeMarkdown(r);
    writeFileSync(join(dir, `${name}.md`), md);
    io.log(md.split('\n## 요청')[0]);
    io.log(`보고서: ${join(dir, `${name}.md`)}`);
    return r.ok ? 0 : 1;
  } catch (e) {
    io.error(e instanceof Error ? e.message : String(e));
    return 1;
  }
}

if (process.argv[1] && fileURLToPath(import.meta.url) === process.argv[1]) {
  main(process.argv.slice(2)).then((c) => process.exit(c));
}

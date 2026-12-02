/**
 * `pnpm setup-site <baseUrl>` — 허브 7개(content/sitemap.json 의 kind "hub" — 병원 의견 2026-11-19 로 발달·언어 삭제)와 /consult/·/privacy/(초안) 페이지,
 *   외국어 쪽 30개(content/i18n — 영어·베트남어·중국어 × 10쪽, 게시 — 대표 결정 2026-11-26)를 **없을 때만** 만든다(Task 9).
 *
 * - 대상: 인자 하나, http(s):// 절대 주소만(스킴 없는 값·~/.ssh/config 식 별칭·user@host:경로·사용자 정보·쿼리 거부 — Task 1 남은 한계).
 *   http:// 는 루프백(127.0.0.1·localhost·[::1])만, 운영 등 그 밖의 호스트는 https:// 만(요청 0 거부 — Task 9 수정 1 C01). 오류에 받은 주소를
 *   그대로 찍지 않는다(스킴·호스트·포트만, 사용자 정보 ***@ — C05).
 *   운영 주소 실행은 운영 쓰기 = 대표가 직접(.claude/gates.json A안). 클로드는 로컬(127.0.0.1)에서만 실행·시험한다.
 * - 인증: 워드프레스 응용 프로그램 비밀번호(HTTPS Basic). `.env`(git 밖)의 WP_USER·WP_APP_PASSWORD 만, Task 1 과 같은 내장 파서
 *   node:util parseEnv 로 읽는다(관문 tools/gate-target.mjs 와 같은 파서). 프로세스 환경 변수는 보지 않는다. 비밀번호는 출력하지 않는다.
 * - 허브: 템플릿 page-hub · 게시로 요청한다 → kplant-core(Routes)가 하위 게시 페이지가 없으면 바로 비공개(대기 표식)로 돌리고, 첫 하위가
 *   게시되면 자동 게시한다(계획 L194 "허브는 하위가 게시될 때까지 비공개"). 만든 뒤 상태를 다시 읽어 비공개가 아니면 실패(규칙이 없는 사이트).
 * - /consult/: "상담·예약 안내" 초안으로 만든다. 수정 1차(대표 결정 2026-11-19): 비밀 상담 게시판은 만들지 않고 이 페이지는 네이버·카카오·전화
 *   바로가기 안내(테마 템플릿 page-consult) — 관리자가 바로가기 주소를 넣고 게시한다(runbook §3-6).
 * - /privacy/: 개인정보처리방침 **초안**(저장소 원문 content/legal/privacy.md — tools/legal-page.ts). 게시는 runbook §7 게시 전 조건 뒤 사람이(대표 승인 2026-11-25).
 * - 있는지는 GET /wp-json/kplant/v1/pages/by-path(모든 상태 — Task 6)로 본다 → 두 번 실행해도 중복 0. 이미 있는 페이지는 상태·본문을 건드리지 않는다.
 */
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { parseEnv } from 'node:util';
import { foreignPages, type ForeignPage } from './i18n-pages';
import { PRIVACY_PAGE, privacyMarkup } from './legal-page';

export interface HubSpec {
  path: string;
  title: string;
  menu_order: number;
}

export interface Credentials {
  user: string;
  appPassword: string;
}

export interface SetupResult {
  created: string[];
  skipped: string[];
}

const USAGE = '사용법: pnpm setup-site https://사이트주소  (인증은 .env 의 WP_USER·WP_APP_PASSWORD)';

/** 평문 http:// 를 받는 호스트 = 루프백만(Task 9 수정 1 — Codex T9-C01: 그 밖은 https:// 만, Basic 인증 평문 전송 0). URL 정규화 뒤 hostname 기준. */
const LOOPBACK_HOSTS = new Set(['127.0.0.1', 'localhost', '[::1]']);

/**
 * 오류에 찍을 주소 — 받은 값을 그대로 찍지 않는다(Task 9 수정 1 — Codex T9-C05). `스킴://` 로 시작해 주소로 읽히면 스킴·호스트·포트만
 * (사용자 정보는 `***@`, 경로·쿼리·조각 없음), 그 밖(스킴 없음·주소로 안 읽힘)은 값 없이 안내 문구만.
 */
export function safeTarget(input: unknown): string {
  if (typeof input !== 'string' || input === '') return '(없음)';
  const hidden = '(값은 보안상 찍지 않음)';
  if (!/^[a-z][a-z0-9+.-]*:\/\//i.test(input.trim())) return hidden;
  try {
    const u = new URL(input);
    return `${u.protocol}//${u.username || u.password ? '***@' : ''}${u.host}`;
  } catch {
    return hidden;
  }
}

/** 대상 주소 → 정규화(끝 / 없음). http(s) 절대 주소가 아니면 오류. http:// 는 루프백 호스트만. 오류에 받은 값을 그대로 넣지 않는다. */
export function parseBaseUrl(input: string | undefined): string {
  if (input === undefined || input === '') throw new Error(`대상 주소가 없다. ${USAGE}`);
  if (/[\s\u0000-\u001f]/.test(input)) throw new Error('대상 주소에 공백·제어 문자가 있다.');
  const shown = safeTarget(input);
  if (!/^https?:\/\//i.test(input)) {
    throw new Error(`대상은 http(s):// 로 시작하는 절대 주소만 받는다(받은 값 ${shown} — 스킴 없는 주소·ssh 별칭·user@host:경로는 거부).`);
  }
  let url: URL;
  try {
    url = new URL(input);
  } catch {
    throw new Error(`주소 형식이 아니다(받은 값 ${shown}).`);
  }
  if (!url.hostname) throw new Error(`주소 형식이 아니다(호스트 없음, 받은 값 ${shown}).`);
  if (url.username || url.password) throw new Error(`주소에 사용자 정보(user:pass@)를 넣지 않는다 — 인증은 .env 에서만 읽는다(받은 값 ${shown}).`);
  if (url.search || url.hash || input.includes('?') || input.includes('#')) throw new Error(`주소에 쿼리(?)·조각(#)을 넣지 않는다(받은 값 ${shown}).`);
  if (url.protocol === 'http:' && !LOOPBACK_HOSTS.has(url.hostname)) {
    throw new Error(`운영 주소는 https 만 받는다(받은 값 ${shown}) — 응용 프로그램 비밀번호를 평문 http 로 보내지 않는다. http:// 는 이 PC(127.0.0.1·localhost·[::1])만.`);
  }
  return `${url.protocol}//${url.host}${url.pathname.replace(/\/+$/, '')}`;
}

/** `.env` 원문 → 인증(node:util parseEnv — Task 1 내장 파서). 오류 메시지에 값은 넣지 않는다. */
export function readCredentials(envText: string): Credentials {
  let parsed: Record<string, string>;
  try {
    parsed = parseEnv(envText) as Record<string, string>;
  } catch {
    throw new Error('.env 를 읽지 못했다(형식 오류).');
  }
  const missing = ['WP_USER', 'WP_APP_PASSWORD'].filter((k) => !(parsed[k] ?? '').trim());
  if (missing.length) throw new Error(`.env 에 ${missing.join('·')} 가 없다(응용 프로그램 비밀번호는 .env 에만 — git 밖).`);
  return { user: parsed.WP_USER.trim(), appPassword: parsed.WP_APP_PASSWORD };
}

/** content/sitemap.json → 1차 허브(kind hub, 최상위), 메뉴 순서. */
export function sitemapHubs(json: unknown): HubSpec[] {
  const pages = (json as { pages?: { path: string; title: string; parent: string | null; kind: string; menu_order: number }[] })?.pages;
  if (!Array.isArray(pages)) throw new Error('content/sitemap.json 형식이 아니다({ pages: [...] }).');
  return pages
    .filter((p) => p.kind === 'hub' && !p.parent)
    .map((p) => ({ path: p.path.replace(/^\/|\/$/g, ''), title: p.title, menu_order: p.menu_order }))
    .sort((a, b) => a.menu_order - b.menu_order);
}

function defaultHubs(): HubSpec[] {
  return sitemapHubs(JSON.parse(readFileSync(new URL('../content/sitemap.json', import.meta.url), 'utf8')));
}

interface Http {
  get(path: string): Promise<{ status: number; body: any }>;
  post(path: string, data: unknown): Promise<{ status: number; body: any }>;
}

function http(baseUrl: string, auth: Credentials, fetchImpl: typeof fetch): Http {
  const authorization = `Basic ${Buffer.from(`${auth.user}:${auth.appPassword}`).toString('base64')}`;
  const call = async (method: string, path: string, data?: unknown) => {
    const res = await fetchImpl(`${baseUrl}/wp-json${path}`, {
      method,
      redirect: 'manual', // 다른 주소로 돌려지면 인증 머리를 따라 보내지 않는다.
      headers: { Authorization: authorization, Accept: 'application/json', ...(data === undefined ? {} : { 'Content-Type': 'application/json' }) },
      body: data === undefined ? undefined : JSON.stringify(data),
    });
    if (res.status >= 300 && res.status < 400) {
      const location = res.headers.get('location');
      let shown = '?';
      try {
        shown = location ? safeTarget(new URL(location, baseUrl).href) : '?';
      } catch {
        shown = safeTarget(location);
      }
      throw new Error(`${method} ${path} → ${res.status} 다른 주소로 돌려짐(${shown}) — 그 주소(https 등)로 다시 실행한다.`);
    }
    const text = await res.text();
    let body: any = text;
    try {
      body = JSON.parse(text);
    } catch {
      // HTML 오류 화면 등
    }
    return { status: res.status, body };
  };
  return { get: (p) => call('GET', p), post: (p, d) => call('POST', p, d) };
}

const code = (body: any) => (body && typeof body === 'object' ? String(body.code ?? '') : '');

/** 경로의 페이지(모든 상태) — 있으면 {id, status}, 없으면 null. */
async function findPage(api: Http, path: string): Promise<{ id: number; status: string } | null> {
  const r = await api.get(`/kplant/v1/pages/by-path?path=${encodeURIComponent(path)}`);
  if (r.status === 200) return { id: Number(r.body.id), status: String(r.body.status) };
  if (r.status === 404 && code(r.body) === 'kplant_page_not_found') return null;
  if (r.status === 404) throw new Error('kplant-core 가 켜져 있지 않다(kplant/v1/pages/by-path 경로 없음) — 플러그인을 먼저 활성화한다.');
  if (r.status === 401 || r.status === 403) throw new Error(`인증 실패(${r.status} ${code(r.body)}) — .env 의 WP_USER·WP_APP_PASSWORD(응용 프로그램 비밀번호)와 권한(고정 페이지 게시)을 확인한다.`);
  throw new Error(`by-path ${path} → HTTP ${r.status} ${code(r.body)}`);
}

/**
 * 허브·상담 페이지를 없을 때만 만든다. hubs 'default' = content/sitemap.json 의 허브 7개(병원 의견 2026-11-19). extraHubs 는 시험용(최상위 허브 경로).
 */
export async function setupSite(opts: {
  baseUrl: string;
  auth: Credentials;
  hubs?: 'default' | HubSpec[];
  extraHubs?: HubSpec[];
  /** 외국어 쪽 목록(기본 = content/i18n — foreignPages()). 시험은 빈 목록·작은 목록을 준다. */
  foreign?: ForeignPage[];
  log?: (s: string) => void;
  fetchImpl?: typeof fetch;
}): Promise<SetupResult> {
  const base = parseBaseUrl(opts.baseUrl);
  const log = opts.log ?? ((s: string) => console.log(s));
  const api = http(base, opts.auth, opts.fetchImpl ?? fetch);
  const hubs = [...(opts.hubs === undefined || opts.hubs === 'default' ? defaultHubs() : opts.hubs), ...(opts.extraHubs ?? [])];
  const result: SetupResult = { created: [], skipped: [] };

  for (const hub of hubs) {
    if (!/^[a-z0-9][a-z0-9-]*$/.test(hub.path)) throw new Error(`허브 경로는 최상위 slug 하나(영문 소문자·숫자·-): ${JSON.stringify(hub.path)}`);
    const found = await findPage(api, hub.path);
    if (found) {
      result.skipped.push(hub.path);
      log(`있음  /${hub.path}/ (${found.status}) — 그대로 둠`);
      continue;
    }
    const made = await api.post('/wp/v2/pages', { title: hub.title, slug: hub.path, parent: 0, menu_order: hub.menu_order, status: 'publish', template: 'page-hub', content: '' });
    if (made.status !== 201) throw new Error(`허브 /${hub.path}/ 만들기 실패: HTTP ${made.status} ${code(made.body)}`);
    const now = await api.get(`/wp/v2/pages/${made.body.id}?context=edit&_fields=id,status,template`);
    if (now.status !== 200) throw new Error(`허브 /${hub.path}/ 상태 확인 실패: HTTP ${now.status}`);
    if (now.body.status !== 'private') {
      throw new Error(`허브 /${hub.path}/ 가 하위 없이 '${now.body.status}' 상태다 — kplant-core 빈 허브 규칙(Task 9)이 없는 사이트. 관리 화면에서 비공개로 돌리고 플러그인을 확인한다.`);
    }
    result.created.push(hub.path);
    log(`만듦  /${hub.path}/ (비공개 — 하위 페이지가 게시되면 자동 공개)`);
  }

  const consult = await findPage(api, 'consult');
  if (consult) {
    result.skipped.push('consult');
    log(`있음  /consult/ (${consult.status}) — 그대로 둠`);
  } else {
    const made = await api.post('/wp/v2/pages', { title: '상담·예약 안내', slug: 'consult', parent: 0, status: 'draft', content: '' });
    if (made.status !== 201) throw new Error(`/consult/ 만들기 실패: HTTP ${made.status} ${code(made.body)}`);
    result.created.push('consult');
    log('만듦  /consult/ (초안 — 상담·예약 안내: 바로가기 주소를 넣고 게시, runbook §3-6)');
  }

  // 개인정보처리방침(대표 승인 2026-11-25 — 병원 명의·책임자 강인식 대표원장): 저장소 원문(content/legal/privacy.md)으로 **초안**만 만든다.
  // 게시는 runbook §7 게시 전 조건(Codex 재확인·카페24 접속기록 보관기간·02 초안 조건 5개)이 끝난 뒤 사람이 — 게시되면 바닥글 법적 링크가 생긴다.
  const privacy = await findPage(api, PRIVACY_PAGE.slug);
  if (privacy) {
    result.skipped.push(PRIVACY_PAGE.slug);
    log(`있음  /${PRIVACY_PAGE.slug}/ (${privacy.status}) — 그대로 둠`);
  } else {
    const made = await api.post('/wp/v2/pages', { title: PRIVACY_PAGE.title, slug: PRIVACY_PAGE.slug, parent: 0, status: 'draft', content: privacyMarkup() });
    if (made.status !== 201) throw new Error(`/${PRIVACY_PAGE.slug}/ 만들기 실패: HTTP ${made.status} ${code(made.body)}`);
    result.created.push(PRIVACY_PAGE.slug);
    log(`만듦  /${PRIVACY_PAGE.slug}/ (초안 — 개인정보처리방침: 게시 전 조건을 채운 뒤 게시, runbook §7)`);
  }

  // 외국어 쪽(대표 결정 2026-11-26 — 영어·베트남어·중국어 × 10쪽 = 30): content/i18n 원고로 **게시**한다(외국어 쪽은 원장 검토 배지 없음 — 한국어 쪽의 번역).
  // 진료시간·금액 같은 값은 원고에 없고 블록이 한국어 원천에서 그린다 → 한국어 쪽(비급여·제증명·예방접종·영유아검진)이 게시되기 전에는 그 표가 비어 보인다.
  // 언어 홈(/en/ 등)이 먼저, 그 아래 쪽은 언어 홈을 부모로. 이미 있으면 그대로 둔다(두 번 실행해도 중복 0).
  const theme = `${base}/wp-content/themes/kplant`;
  const roots = new Map<string, number>();
  for (const page of opts.foreign ?? foreignPages()) {
    const found = await findPage(api, page.path);
    if (found) {
      if (page.slug === '') roots.set(page.lang, found.id);
      result.skipped.push(page.path);
      log(`있음  /${page.path}/ (${found.status}) — 그대로 둠`);
      continue;
    }
    const parent = page.slug === '' ? 0 : roots.get(page.lang);
    if (parent === undefined) throw new Error(`/${page.path}/ — 언어 홈 /${page.lang}/ 이 없다(목록 순서 오류).`);
    const made = await api.post('/wp/v2/pages', {
      title: page.title,
      slug: page.slug === '' ? page.lang : page.slug,
      parent,
      menu_order: page.menu_order,
      status: 'publish',
      content: page.content.replaceAll('{{THEME}}', theme),
      meta: { rank_math_title: page.seoTitle, rank_math_description: page.seoDescription },
    });
    if (made.status !== 201) throw new Error(`/${page.path}/ 만들기 실패: HTTP ${made.status} ${code(made.body)}`);
    if (page.slug === '') roots.set(page.lang, Number(made.body.id));
    result.created.push(page.path);
    log(`만듦  /${page.path}/ (외국어 쪽 — 게시)`);
  }
  return result;
}

/** CLI. 반환 = 종료 코드. 잘못된 대상·인증이면 요청 없이 1. */
export async function main(
  argv: string[],
  io: { cwd: string; log: (s: string) => void; error: (s: string) => void; fetchImpl?: typeof fetch } = {
    cwd: process.cwd(),
    log: (s) => console.log(s),
    error: (s) => console.error(s),
  },
): Promise<number> {
  try {
    if (argv.length !== 1) throw new Error(`인자는 대상 주소 하나. ${USAGE}`);
    const baseUrl = parseBaseUrl(argv[0]);
    let envText: string;
    try {
      envText = readFileSync(join(io.cwd, '.env'), 'utf8');
    } catch {
      throw new Error('.env 가 없다 — WP_USER·WP_APP_PASSWORD(응용 프로그램 비밀번호)를 .env 에 둔다(git 밖).');
    }
    const auth = readCredentials(envText);
    io.log(`대상 ${baseUrl} · 계정 ${auth.user}`);
    const r = await setupSite({ baseUrl, auth, log: io.log, fetchImpl: io.fetchImpl });
    io.log(`끝: 만듦 ${r.created.length} · 있음 ${r.skipped.length}`);
    return 0;
  } catch (e) {
    io.error(e instanceof Error ? e.message : String(e));
    return 1;
  }
}

if (process.argv[1] && fileURLToPath(import.meta.url) === process.argv[1]) {
  main(process.argv.slice(2)).then((c) => process.exit(c));
}

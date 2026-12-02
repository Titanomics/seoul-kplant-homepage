/**
 * `pnpm fixtures [baseUrl]` — **로컬 전용**(계획 Task 9: http://127.0.0.1 이 아니면 거부) e2e·verify 공개 콘텐츠 맞추기.
 *
 * 로컬 시험 계정 admin/password(dev/blueprint.json)로 로그인해 REST 로 **없을 때만** 만든다(여러 번 돌려도 같은 결과):
 *   - 허브 7개(content/sitemap.json kind hub — 병원 의견 2026-11-19 로 발달·언어 삭제 — 없으면 setup-site 와 같은 방식: 템플릿 page-hub·게시 요청 → 하위 전까지 비공개)
 *   - 허브마다 공개 하위 1개 이상(없으면 `{허브}/fixture` 를 그 허브 하위 kind 이름으로 게시 → 허브 자동 공개)
 *   - /guide/hours/(진료시간 바·표 블록) 게시 · 의료진 페이지(kplant_physician) 1개 · 공지 11건 · 칼럼 1건(게시)
 *   - /privacy/ 개인정보처리방침 게시(저장소 원문 content/legal/privacy.md — 바닥글 법적 링크·화면 시험. 운영은 setup-site 가 초안으로만 만든다)
 *     공지 11건 = 목록 한 쪽(10건)을 넘겨 /notices/page/2/ 까지 verify 가 보게(2쪽 제목 고유 — 2026-11-24 CI verify)
 * 대상: 인자 → 환경 변수 WP_URL → .env 의 WP_URL(node:util parseEnv) → http://127.0.0.1:9412. localhost·https·다른 호스트·경로 붙은 주소는 거부.
 * 글은 시험 표시 문장뿐 — 의료 문장·병원 확인 대상 문구를 쓰지 않는다. 로컬 시드(dev/mu-plugins/kplant-dev-seed.php)가 이미 있으면 대부분 건너뛴다.
 */
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { parseEnv } from 'node:util';
import { PRIVACY_PAGE, privacyMarkup } from './legal-page';
import { safeTarget, sitemapHubs } from './setup-site';

const DEFAULT_TARGET = 'http://127.0.0.1:9412';
const FIXTURE_TEXT = '로컬 시험 페이지(pnpm fixtures) — 운영 사이트에는 만들지 않습니다.';
const KIND_NAMES: Record<string, string> = { clinic: '진료 상세', guide: '질문형 안내', info: '정보표', entity: '소개' };

/** http://127.0.0.1(:포트) 만 통과 → 끝 / 없는 주소. 거부 오류에는 받은 값을 그대로 넣지 않는다(스킴·호스트·포트만 — Task 9 수정 1 C05). */
export function assertLocalTarget(url: string): string {
  const m = /^http:\/\/127\.0\.0\.1(:[0-9]{1,5})?\/?$/.exec(url);
  if (!m) throw new Error(`pnpm fixtures 는 로컬 전용 — 대상은 http://127.0.0.1(:포트) 만 받는다(받은 값 ${safeTarget(url)}).`);
  return `http://127.0.0.1${m[1] ?? ''}`;
}

const paragraph = (t: string) => `<!-- wp:paragraph -->\n<p>${t}</p>\n<!-- /wp:paragraph -->`;

interface Api {
  get(path: string): Promise<{ status: number; body: any; total: number }>;
  post(path: string, data: unknown): Promise<{ status: number; body: any; total: number }>;
}

async function login(base: string, fetchImpl: typeof fetch): Promise<Api> {
  const res = await fetchImpl(`${base}/wp-login.php`, {
    method: 'POST',
    redirect: 'manual',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded', Cookie: 'wordpress_test_cookie=WP%20Cookie%20check' },
    body: new URLSearchParams({ log: 'admin', pwd: 'password', testcookie: '1' }).toString(),
  });
  if (res.status !== 302) throw new Error(`로컬 admin 로그인 실패(HTTP ${res.status}) — 로컬 Playground(dev/blueprint.json 시험 계정)인지 확인한다.`);
  const cookie = res.headers
    .getSetCookie()
    .map((c) => c.split(';')[0])
    .join('; ');
  const n = await fetchImpl(`${base}/wp-admin/admin-ajax.php?action=rest-nonce`, { headers: { Cookie: cookie }, redirect: 'manual' });
  const nonce = (await n.text()).trim();
  if (!/^[0-9a-f]{10}$/.test(nonce)) throw new Error('REST nonce 를 받지 못했다.');
  const call = async (method: string, path: string, data?: unknown) => {
    const r = await fetchImpl(`${base}/wp-json${path}`, {
      method,
      redirect: 'manual',
      headers: { Cookie: cookie, 'X-WP-Nonce': nonce, ...(data === undefined ? {} : { 'Content-Type': 'application/json' }) },
      body: data === undefined ? undefined : JSON.stringify(data),
    });
    const text = await r.text();
    let body: any = text;
    try {
      body = JSON.parse(text);
    } catch {
      // 그대로
    }
    return { status: r.status, body, total: Number(r.headers.get('x-wp-total') ?? '0') };
  };
  return { get: (p) => call('GET', p), post: (p, d) => call('POST', p, d) };
}

const must = (r: { status: number; body: any }, ok: number[], what: string) => {
  if (!ok.includes(r.status)) throw new Error(`${what}: HTTP ${r.status} ${typeof r.body === 'object' ? r.body?.code ?? '' : ''}`);
  return r;
};

/** 공개 콘텐츠를 없을 때만 만든다. */
export async function runFixtures(baseUrl: string, opts: { log?: (s: string) => void; fetchImpl?: typeof fetch } = {}): Promise<{ created: string[]; skipped: string[] }> {
  const base = assertLocalTarget(baseUrl);
  const log = opts.log ?? (() => {});
  const api = await login(base, opts.fetchImpl ?? fetch);
  const out = { created: [] as string[], skipped: [] as string[] };
  const sitemap = JSON.parse(readFileSync(new URL('../content/sitemap.json', import.meta.url), 'utf8')) as {
    pages: { path: string; title: string; parent: string | null; kind: string }[];
  };

  const byPath = async (path: string): Promise<{ id: number; status: string } | null> => {
    const r = await api.get(`/kplant/v1/pages/by-path?path=${encodeURIComponent(path)}`);
    if (r.status === 404) return null;
    must(r, [200], `by-path ${path}`);
    return { id: Number(r.body.id), status: String(r.body.status) };
  };
  /** 경로의 페이지를 게시 상태로(없으면 만듦). */
  const ensurePage = async (path: string, data: Record<string, unknown>): Promise<number> => {
    const found = await byPath(path);
    if (found) {
      if (found.status !== 'publish' && !data.template) {
        must(await api.post(`/wp/v2/pages/${found.id}`, { status: 'publish' }), [200], `게시 ${path}`);
        out.created.push(`${path}(게시)`);
      } else out.skipped.push(path);
      return found.id;
    }
    const slash = path.lastIndexOf('/');
    const up = path.slice(0, slash);
    const parent = slash > 0 ? await ensurePage(up, { title: sitemap.pages.find((p) => p.path === up)?.title ?? up }) : 0;
    const r = must(await api.post('/wp/v2/pages', { slug: path.slice(slash + 1), parent, status: 'publish', content: paragraph(FIXTURE_TEXT), ...data }), [201], `만들기 ${path}`);
    out.created.push(path);
    return Number(r.body.id);
  };

  for (const hub of sitemapHubs(sitemap)) {
    const id = await ensurePage(hub.path, { title: hub.title, menu_order: hub.menu_order, template: 'page-hub', content: '' });
    const kids = must(await api.get(`/wp/v2/pages?parent=${id}&status=publish&per_page=1&_fields=id`), [200], `${hub.path} 하위`);
    if (kids.total > 0) continue;
    const kind = sitemap.pages.find((p) => p.parent === hub.path)?.kind ?? 'info';
    await ensurePage(`${hub.path}/fixture`, { title: `시험 페이지 — ${hub.title} ${KIND_NAMES[kind] ?? ''}`.trim(), menu_order: 999 });
  }

  await ensurePage('guide/hours', { title: '진료시간·오시는 길·주차', content: '<!-- wp:kplant/today-bar /-->\n\n<!-- wp:kplant/hours-table /-->' });
  // 개인정보처리방침: 로컬 시드(kplant-dev-seed — sitemap.json 의 privacy 자리 표시 본문)가 이미 만들었으면 본문·제목을 저장소 원문으로 맞춘다(로컬 전용).
  const privacyId = await ensurePage(PRIVACY_PAGE.slug, { title: PRIVACY_PAGE.title, content: privacyMarkup() });
  const privacyNow = must(await api.get(`/wp/v2/pages/${privacyId}?context=edit&_fields=content,title`), [200], `${PRIVACY_PAGE.slug} 본문`);
  const privacyBody = privacyNow.body as { content?: { raw?: string }; title?: { raw?: string } };
  if (privacyBody.content?.raw !== privacyMarkup() || privacyBody.title?.raw !== PRIVACY_PAGE.title) {
    must(await api.post(`/wp/v2/pages/${privacyId}`, { title: PRIVACY_PAGE.title, content: privacyMarkup() }), [200], `${PRIVACY_PAGE.slug} 원문 맞춤`);
    out.created.push(`${PRIVACY_PAGE.slug}(원문)`);
  }

  const pages = must(await api.get('/wp/v2/pages?status=publish&per_page=100&context=edit&_fields=id,meta'), [200], '의료진 찾기');
  if ((pages.body as { meta?: { kplant_physician?: { name?: string } } }[]).some((p) => (p.meta?.kplant_physician?.name ?? '') !== '')) out.skipped.push('의료진');
  else
    await ensurePage('about/doctors/fixture-doctor', {
      title: '시험 의료진',
      meta: { kplant_physician: { name: '시험 의료진', jobTitle: '', medicalSpecialty: '', alumniOf: [], sameAs: [] } },
    });

  for (const [slug, want] of [
    ['notices', 11],
    ['columns', 1],
  ] as const) {
    const cat = must(await api.get(`/wp/v2/categories?slug=${slug}`), [200], `카테고리 ${slug}`).body as { id: number }[];
    if (!cat.length) throw new Error(`카테고리 ${slug} 없음 — kplant-core 활성화(Roles::install)를 확인한다.`);
    let have = must(await api.get(`/wp/v2/posts?categories=${cat[0].id}&status=publish&per_page=1&_fields=id`), [200], `${slug} 글 수`).total;
    for (let i = 1; have < want; i++) {
      const fslug = `fixture-${slug === 'notices' ? 'notice' : 'column'}-${i}`;
      const existing = must(await api.get(`/wp/v2/posts?slug=${fslug}&status=publish,draft,pending,private,future&context=edit&_fields=id,status`), [200], fslug).body as { id: number; status: string }[];
      if (existing.length && existing[0].status === 'publish') continue;
      if (existing.length) must(await api.post(`/wp/v2/posts/${existing[0].id}`, { status: 'publish' }), [200], `게시 ${fslug}`);
      else must(await api.post('/wp/v2/posts', { title: `시험 ${slug === 'notices' ? '공지' : '칼럼'} ${i}`, slug: fslug, status: 'publish', categories: [cat[0].id], content: paragraph(FIXTURE_TEXT) }), [201], `만들기 ${fslug}`);
      out.created.push(`${slug}/${fslug}`);
      have++;
    }
  }
  log(`fixtures: 만듦 ${out.created.length}(${out.created.join(', ') || '-'}) · 있음 ${out.skipped.length}`);
  return out;
}

export async function main(
  argv: string[],
  io: { cwd: string; log: (s: string) => void; error: (s: string) => void; fetchImpl?: typeof fetch } = {
    cwd: process.cwd(),
    log: (s) => console.log(s),
    error: (s) => console.error(s),
  },
): Promise<number> {
  try {
    let dotenv: string | undefined;
    try {
      dotenv = (parseEnv(readFileSync(join(io.cwd, '.env'), 'utf8')) as Record<string, string>).WP_URL;
    } catch {
      dotenv = undefined;
    }
    const target = argv[0] ?? process.env.WP_URL ?? dotenv ?? DEFAULT_TARGET;
    const base = assertLocalTarget(target);
    await runFixtures(base, { log: io.log, fetchImpl: io.fetchImpl });
    return 0;
  } catch (e) {
    io.error(e instanceof Error ? e.message : String(e));
    return 1;
  }
}

if (process.argv[1] && fileURLToPath(import.meta.url) === process.argv[1]) {
  main(process.argv.slice(2)).then((c) => process.exit(c));
}

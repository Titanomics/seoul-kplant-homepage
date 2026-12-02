/**
 * 초안 만들기(Task 13) — 원고 하나 → 워드프레스 고정 페이지 초안 하나(없을 때만).
 *
 * 1) local_only 원고는 대상 주소의 호스트가 127.0.0.1 이 아니면 요청 없이 거부(계획 Task 13 Step 1).
 * 2) GET /kplant/v1/pages/by-path?path=…(Task 6 — 모든 상태, edit_pages 필요)로 찾는다.
 *    - 있으면 만들지 않는다. 지금 워드프레스 값(제목·본문·메타 4개)과 원고를 비교해 차이만 돌려준다(게시 뒤에는 워드프레스가 원본).
 *    - 없으면 부모(path 앞부분)를 같은 경로 조회로 찾고(없으면 오류 — 만들지 않음),
 *      POST /wp/v2/pages {title, slug, parent, status: 'draft', content, meta} 한 번. 메타 = rank_math_title·rank_math_description·
 *      kplant_data_asof·kplant_sources(같은 요청의 meta 필드 — Task 6 등록 이름). 검토자·검토일(kplant_reviewed_*)은 넣지 않는다(원장 승인 때 자동).
 * 3) 만든 결과 상태가 draft 가 아니면 오류(seedbot = 직원 역할은 게시 불가 — 그런데 게시됐다면 계정이 잘못된 것).
 */
import { renderPage } from './render';
import type { PageSource } from './source';

export interface SeedResponse {
  status: number;
  body: any;
}

/** 워드프레스 REST(…/wp-json 아래 경로). baseUrl = 대상 사이트(local_only 판정에 쓴다). */
export interface SeedClient {
  baseUrl: string;
  get(path: string): Promise<SeedResponse>;
  post(path: string, data: unknown): Promise<SeedResponse>;
}

export interface SeedResult {
  path: string;
  action: 'created' | 'exists';
  id: number;
  status: string;
  /** 이미 있을 때 워드프레스 값과 원고의 차이(없으면 빈 배열). */
  diff: string[];
  /** 비교를 못 한 부분 안내(게시본이라 원문을 못 읽음 등). */
  notes: string[];
}

export class LocalOnlyError extends Error {}

const code = (body: any) => (body && typeof body === 'object' ? String(body.code ?? '') : '');

/** local_only 원고를 받는 대상인가 — 호스트가 정확히 127.0.0.1 일 때만(localhost·[::1]·다른 이름 거부). */
export function isLocalTarget(baseUrl: string): boolean {
  try {
    return new URL(baseUrl).hostname === '127.0.0.1';
  } catch {
    return false;
  }
}

export function assertTargetAllowed(src: PageSource, baseUrl: string): void {
  if (src.local_only && !isLocalTarget(baseUrl)) {
    throw new LocalOnlyError(`${src.path}: local_only 원고 — 로컬 전용이라 WP_URL 이 http://127.0.0.1 일 때만 만든다`);
  }
}

/** 원고 → 요청 본문의 메타(검토자·검토일 없음). */
export function seedMeta(src: PageSource): Record<string, unknown> {
  return {
    rank_math_title: src.seo_title,
    rank_math_description: src.seo_description,
    kplant_data_asof: src.data_asof,
    kplant_sources: src.sources.map((s) => ({ title: s.title, url: s.url, accessed: s.accessed })),
    ...(physician(src) ? { kplant_physician: physician(src) } : {}),
    ...(src.kind === 'clinic' ? { kplant_kind: 'clinic' } : {}),
  };
}

/**
 * 원장 원고(about/doctors/{slug} — "## 이력" 의 직함·학력 줄) → 메타 kplant_physician(구조화 데이터 Person 의 원천).
 * 이름 = 제목의 첫 낱말, 학교 = 학력 줄에서 "…대학"·"…대학원"으로 끝나는 낱말까지. 화면 이력 표와 같은 값만 쓴다.
 */
export function physician(src: PageSource): { name: string; jobTitle: string; medicalSpecialty: string; alumniOf: string[] } | null {
  if (src.kind !== 'entity' || !/^about\/doctors\/[^/]+$/.test(src.path) || !('이력' in src.sections)) return null;
  const list = src.sections['이력'].find((b) => b.type === 'list');
  if (!list || list.type !== 'list') return null;
  const row = (label: string) => (list.items.find((i) => i.startsWith(`${label}:`)) ?? '').slice(label.length + 1).trim();
  const words = row('학력').split(/\s+/);
  const end = words.findIndex((w) => /(대학|대학원)$/.test(w));
  return {
    name: src.title.split(/\s+/)[0],
    jobTitle: row('직함'),
    medicalSpecialty: 'Dentistry',
    alumniOf: end >= 0 ? [words.slice(0, end + 1).join(' ')] : [],
  };
}

async function findByPath(client: SeedClient, path: string): Promise<{ id: number; status: string; parent: number } | null> {
  const r = await client.get(`/kplant/v1/pages/by-path?path=${encodeURIComponent(path)}`);
  if (r.status === 200) return { id: Number(r.body.id), status: String(r.body.status), parent: Number(r.body.parent ?? 0) };
  if (r.status === 404 && code(r.body) === 'kplant_page_not_found') return null;
  if (r.status === 404) throw new Error('kplant-core 가 켜져 있지 않다(kplant/v1/pages/by-path 경로 없음) — 플러그인을 먼저 활성화한다.');
  if (r.status === 401 || r.status === 403) throw new Error(`인증 실패(${r.status} ${code(r.body)}) — .env 의 SEED_WP_USER·SEED_WP_APP_PASSWORD(seedbot 응용 프로그램 비밀번호)를 확인한다.`);
  throw new Error(`by-path ${path} → HTTP ${r.status} ${code(r.body)}`);
}

const short = (s: string) => (s.length > 60 ? `${JSON.stringify(s.slice(0, 60))}…` : JSON.stringify(s));

/** 첫 다른 줄 위치(본문 차이 안내용). */
function firstDiff(a: string, b: string): string {
  const al = a.split('\n');
  const bl = b.split('\n');
  for (let i = 0; i < Math.max(al.length, bl.length); i++) {
    if (al[i] !== bl[i]) return `${i + 1}번째 줄 — 워드프레스 ${short(al[i] ?? '(없음)')} · 원고 ${short(bl[i] ?? '(없음)')}`;
  }
  return '';
}

const canon = (v: unknown) => JSON.stringify(v ?? null);

/**
 * 있는 페이지와 원고의 차이. 편집 맥락(원문)으로 읽고, seedbot 이 못 고치는 페이지(게시본 — 직원 역할은 게시된 페이지 edit_post 없음)라
 * 401·403 이면 공개 맥락으로 메타만 비교하고 제목·본문 비교는 생략 안내(notes)로 남긴다. 그것도 못 읽으면(비공개 등) 비교 생략 안내만.
 */
async function diffExisting(client: SeedClient, id: number, src: PageSource, content: string): Promise<{ diff: string[]; notes: string[] }> {
  const diff: string[] = [];
  const notes: string[] = [];
  let r = await client.get(`/wp/v2/pages/${id}?context=edit&_fields=id,status,title,content,meta`);
  const edit = r.status === 200;
  if (!edit && (r.status === 401 || r.status === 403)) {
    r = await client.get(`/wp/v2/pages/${id}?context=view&_fields=id,status,meta`);
    if (r.status !== 200) {
      notes.push(`이 계정으로는 읽을 수 없는 페이지(HTTP ${r.status} ${code(r.body)}) — 비교 생략(워드프레스가 원본)`);
      return { diff, notes };
    }
    notes.push('이 계정은 이 페이지를 고칠 수 없어(게시본 등) 원문을 못 읽는다 — 제목·본문 비교 생략, 메타만 비교(워드프레스가 원본)');
  } else if (!edit) {
    throw new Error(`있는 페이지 ${src.path}(ID ${id}) 읽기 실패: HTTP ${r.status} ${code(r.body)}`);
  }
  if (edit) {
    const title = String(r.body?.title?.raw ?? '');
    if (title !== src.title) diff.push(`title: 워드프레스 ${short(title)} · 원고 ${short(src.title)}`);
    const raw = String(r.body?.content?.raw ?? '');
    if (raw !== content) diff.push(`본문: 다름(워드프레스 ${raw.length}자 · 원고 ${content.length}자) ${firstDiff(raw, content)}`);
  }
  const meta = (r.body?.meta ?? {}) as Record<string, unknown>;
  for (const [key, want] of Object.entries(seedMeta(src))) {
    if (canon(meta[key]) !== canon(want)) diff.push(`${key}: 워드프레스 ${short(canon(meta[key]))} · 원고 ${short(canon(want))}`);
  }
  return { diff, notes };
}

/** 원고 하나 → 초안(없을 때만). 있으면 차이만. */
export async function createDraft(src: PageSource, client: SeedClient): Promise<SeedResult> {
  assertTargetAllowed(src, client.baseUrl);
  const content = renderPage(src, `${client.baseUrl.replace(/\/$/, '')}/wp-content/themes/kplant`); // 구역 모양 오류는 요청 전에

  const found = await findByPath(client, src.path);
  if (found) {
    return { path: src.path, action: 'exists', id: found.id, status: found.status, ...(await diffExisting(client, found.id, src, content)) };
  }

  const slash = src.path.lastIndexOf('/');
  let parent = 0;
  if (slash > 0) {
    const up = src.path.slice(0, slash);
    const p = await findByPath(client, up);
    if (!p) throw new Error(`${src.path}: 부모 페이지 /${up}/ 가 없다 — 부모(허브·상위 페이지)를 먼저 만든다(setup-site 또는 그 원고). 만들지 않음.`);
    parent = p.id;
  }

  const made = await client.post('/wp/v2/pages', {
    title: src.title,
    slug: src.path.slice(slash + 1),
    parent,
    status: 'draft',
    content,
    meta: seedMeta(src),
  });
  if (made.status !== 201) throw new Error(`${src.path}: 초안 만들기 실패 HTTP ${made.status} ${code(made.body)}`);
  const status = String(made.body?.status ?? '');
  if (status !== 'draft') {
    throw new Error(`${src.path}: 결과 상태가 draft 가 아니다('${status}', ID ${made.body?.id}) — 게시 권한 있는 계정으로 실행했다. 관리 화면에서 확인하고 seedbot 으로만 실행한다.`);
  }
  return { path: src.path, action: 'created', id: Number(made.body.id), status, diff: [], notes: [] };
}

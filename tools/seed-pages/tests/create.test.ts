/**
 * Task 13 — 초안 만들기(tools/seed-pages/src/create.ts) — 가짜 워드프레스 클라이언트로(실제 서버 확인은 e2e seed.spec.ts·9412 CLI).
 * 계획 Step 1: 같은 원고 두 번 → 페이지 1개, 두 번째는 차이 출력만 / 결과 페이지 상태 draft(seedbot 은 게시 불가) /
 * local_only: true 원고는 WP_URL 이 127.0.0.1 이 아니면 거부.
 * 앞에서 넘어온 사실: 경로 조회 GET /kplant/v1/pages/by-path → {id,status,parent} | 404, 메타 = rank_math_title·rank_math_description·
 * kplant_data_asof·kplant_sources(같은 요청의 meta), 검토자·검토일은 넣지 않는다(원장 승인 때 자동 — Task 6).
 */
import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import { createDraft, type SeedClient } from '../src/create';
import { renderPage } from '../src/render';
import { parseSource, type PageSource } from '../src/source';

const SAMPLE = readFileSync(new URL('../../../content/pages/_sample.md', import.meta.url), 'utf8');
const sample = (): PageSource => parseSource(SAMPLE, '_sample.md').src;

interface FakePage {
  id: number;
  slug: string;
  parent: number;
  status: string;
  title: string;
  content: string;
  meta: Record<string, unknown>;
}

/** 워드프레스 REST 흉내 — seedbot(직원 역할)처럼 게시(publish) 요청은 403. by-path 는 모든 상태. */
function fakeWp(baseUrl = 'http://127.0.0.1:9412', seed: { path: string; status?: string }[] = [{ path: 'implant', status: 'private' }]) {
  const pages: FakePage[] = [];
  const calls: { method: string; path: string; body?: any }[] = [];
  let next = 100;
  const byPath = (path: string): FakePage | undefined => {
    let parent = 0;
    let found: FakePage | undefined;
    for (const seg of path.split('/')) {
      found = pages.find((p) => p.parent === parent && p.slug === seg);
      if (!found) return undefined;
      parent = found.id;
    }
    return found;
  };
  for (const s of seed) {
    const slash = s.path.lastIndexOf('/');
    const parent = slash < 0 ? 0 : byPath(s.path.slice(0, slash))!.id;
    pages.push({ id: next++, slug: s.path.slice(slash + 1), parent, status: s.status ?? 'publish', title: s.path, content: '', meta: {} });
  }
  const client: SeedClient = {
    baseUrl,
    async get(path) {
      calls.push({ method: 'GET', path });
      const u = new URL(path, 'http://x');
      if (u.pathname === '/kplant/v1/pages/by-path') {
        const p = byPath(u.searchParams.get('path') ?? '');
        return p ? { status: 200, body: { id: p.id, status: p.status, parent: p.parent } } : { status: 404, body: { code: 'kplant_page_not_found' } };
      }
      const m = /^\/wp\/v2\/pages\/(\d+)$/.exec(u.pathname);
      if (m) {
        const p = pages.find((x) => x.id === Number(m[1]));
        if (!p) return { status: 404, body: { code: 'rest_post_invalid_id' } };
        // 직원 역할(seedbot): 게시된 페이지는 edit_post 없음 → 편집 맥락 403, 공개 맥락은 원문(raw) 없음.
        if (u.searchParams.get('context') === 'edit' && p.status === 'publish') return { status: 403, body: { code: 'rest_forbidden_context' } };
        if (u.searchParams.get('context') !== 'edit') return { status: 200, body: { id: p.id, status: p.status, meta: p.meta } };
        return { status: 200, body: { id: p.id, status: p.status, parent: p.parent, title: { raw: p.title }, content: { raw: p.content }, meta: p.meta } };
      }
      return { status: 404, body: { code: 'rest_no_route' } };
    },
    async post(path, data: any) {
      calls.push({ method: 'POST', path, body: data });
      if (path !== '/wp/v2/pages') return { status: 404, body: { code: 'rest_no_route' } };
      if (data.status !== 'draft') return { status: 403, body: { code: 'rest_cannot_publish' } };
      const p: FakePage = { id: next++, slug: data.slug, parent: data.parent, status: 'draft', title: data.title, content: data.content, meta: { ...data.meta } };
      pages.push(p);
      return { status: 201, body: { id: p.id, status: p.status, meta: p.meta } };
    },
  };
  return { client, pages, calls };
}

describe('두 번 실행해도 1페이지 — 이미 있으면 만들지 않고 차이만', () => {
  it('원장 사진 변경도 기존 본문 차이에 포함하고 기존 쪽은 쓰지 않는다', async () => {
    const wp = fakeWp('http://127.0.0.1:9413', [{ path: 'about' }, { path: 'about/doctors' }]);
    const text = readFileSync(new URL('./fixtures/entity-doctor.md', import.meta.url), 'utf8');
    const src = parseSource(text, '_doctor.md').src;
    await createDraft(src, wp.client);
    src.photo = { src: 'assets/img/doctors/kang-insik.webp', alt: '강인식 대표원장' };
    const result = await createDraft(src, wp.client);
    expect(result.diff.join('\n')).toMatch(/본문: 다름/);
    expect(wp.calls.filter((c) => c.method === 'POST')).toHaveLength(1);
    const fresh = fakeWp('https://preview.example.test', [{ path: 'about' }, { path: 'about/doctors' }]);
    await createDraft({ ...src, local_only: false }, fresh.client);
    expect(fresh.calls.find((c) => c.method === 'POST')!.body.content).toContain('https://preview.example.test/wp-content/themes/kplant/assets/img/doctors/kang-insik.webp');
  });
  it('첫 실행 = 초안 1개, 두 번째 = 만들기 요청 0·차이 없음', async () => {
    const wp = fakeWp();
    const first = await createDraft(sample(), wp.client);
    expect(first.action).toBe('created');
    const second = await createDraft(sample(), wp.client);
    expect(second.action).toBe('exists');
    expect(second.id).toBe(first.id);
    expect(second.diff).toEqual([]);
    expect(wp.pages.filter((p) => p.slug === 'seed-sample')).toHaveLength(1);
    expect(wp.calls.filter((c) => c.method === 'POST')).toHaveLength(1);
  });

  it('워드프레스에서 고친 초안을 다시 실행 → 쓰지 않고 차이만 출력(제목·본문·메타)', async () => {
    const wp = fakeWp();
    const first = await createDraft(sample(), wp.client);
    const page = wp.pages.find((p) => p.id === first.id)!;
    page.title = '직원이 고친 제목';
    page.content = page.content.replace('형식 시험 원리 문단 1입니다.', '직원이 고친 문단');
    page.meta.rank_math_title = '고친 SEO 제목';
    const posts = wp.calls.filter((c) => c.method === 'POST').length;
    const again = await createDraft(sample(), wp.client);
    expect([again.action, again.status]).toEqual(['exists', 'draft']);
    expect(wp.calls.filter((c) => c.method === 'POST')).toHaveLength(posts);
    const diff = again.diff.join('\n');
    expect(diff).toMatch(/^title: /m);
    expect(diff).toMatch(/^본문: 다름/m);
    expect(diff).toMatch(/^rank_math_title: /m);
    expect(diff).not.toMatch(/kplant_sources/);
    expect(again.notes).toEqual([]);
  });

  it('게시된 페이지(게시 후 원본 = 워드프레스) — seedbot 은 원문을 못 읽어도 오류 없이 메타 차이만 + 생략 안내, 쓰기 0', async () => {
    const wp = fakeWp();
    const first = await createDraft(sample(), wp.client);
    const page = wp.pages.find((p) => p.id === first.id)!;
    page.status = 'publish';
    page.meta.kplant_data_asof = '2026-12-01';
    const posts = wp.calls.filter((c) => c.method === 'POST').length;
    const again = await createDraft(sample(), wp.client);
    expect([again.action, again.status]).toEqual(['exists', 'publish']);
    expect(wp.calls.filter((c) => c.method === 'POST')).toHaveLength(posts);
    expect(again.diff).toEqual([expect.stringMatching(/^kplant_data_asof: /)]);
    expect(again.notes.join('\n')).toMatch(/비교 생략/);
  });
});

describe('초안(draft)만 — seedbot 은 게시할 수 없다', () => {
  it('요청 = POST /wp/v2/pages status draft·slug·부모 ID·본문 = renderPage·메타 4개(검토자·검토일 없음)', async () => {
    const wp = fakeWp();
    const r = await createDraft(sample(), wp.client);
    expect(r.status).toBe('draft');
    const post = wp.calls.find((c) => c.method === 'POST')!;
    const implant = wp.pages.find((p) => p.slug === 'implant')!;
    expect(post.body.status).toBe('draft');
    expect(post.body.slug).toBe('seed-sample');
    expect(post.body.parent).toBe(implant.id);
    expect(post.body.title).toBe('원고 시드 형식 시험 페이지');
    expect(post.body.content).toBe(renderPage(sample()));
    expect(Object.keys(post.body.meta).sort()).toEqual(['kplant_data_asof', 'kplant_kind', 'kplant_sources', 'rank_math_description', 'rank_math_title']);
    expect(post.body.meta.kplant_data_asof).toBe('2026-11-16');
    expect(post.body.meta.kplant_sources).toEqual(sample().sources);
    expect(JSON.stringify(post.body)).not.toMatch(/reviewed/);
  });

  it('서버가 초안이 아닌 상태로 만들면 오류(게시 권한 있는 계정 등)', async () => {
    const wp = fakeWp();
    const orig = wp.client.post;
    wp.client.post = async (p, d) => {
      const r = await orig(p, d);
      return { ...r, body: { ...r.body, status: 'publish' } };
    };
    await expect(createDraft(sample(), wp.client)).rejects.toThrow(/draft/);
  });
});

describe('부모', () => {
  it('부모 경로가 없으면 오류(만들지 않음)', async () => {
    const wp = fakeWp('http://127.0.0.1:9412', []);
    await expect(createDraft(sample(), wp.client)).rejects.toThrow(/부모.*implant/);
    expect(wp.calls.filter((c) => c.method === 'POST')).toHaveLength(0);
  });
});

describe('local_only — WP_URL 이 127.0.0.1 이 아니면 거부(요청 0)', () => {
  it.each(['https://seoulkplant.kr', 'http://localhost:9412', 'http://[::1]:9412', 'https://127.0.0.1.example.com'])('%s → 거부', async (base) => {
    const wp = fakeWp(base);
    await expect(createDraft(sample(), wp.client)).rejects.toThrow(/로컬 전용/);
    expect(wp.calls).toHaveLength(0);
  });

  it('http://127.0.0.1:9412 → 만든다', async () => {
    const wp = fakeWp('http://127.0.0.1:9412');
    expect((await createDraft(sample(), wp.client)).action).toBe('created');
  });

  it('local_only 아닌 원고는 운영 주소에도 만든다(운영 실행은 대표가 직접 — 관문)', async () => {
    const src = { ...sample(), local_only: false };
    const wp = fakeWp('https://seoulkplant.kr');
    expect((await createDraft(src, wp.client)).action).toBe('created');
  });
});

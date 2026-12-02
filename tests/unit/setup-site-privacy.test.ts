/**
 * setup-site — 개인정보처리방침 /privacy/ 는 **없을 때만 초안**으로 만든다(대표 승인 2026-11-25, 게시는 runbook §7 게시 전 조건 뒤 사람이).
 * 로컬 e2e(crawl.spec)는 시드·fixtures 가 /privacy/ 를 먼저 게시해 "있음" 분기만 지나가므로, 만드는 분기는 여기서 가짜 fetch 로 고정한다
 * (agy 교차 확인 P2 2026-11-25).
 */
import { describe, expect, it, vi } from 'vitest';
import { privacyMarkup } from '../../tools/legal-page';
import { setupSite } from '../../tools/setup-site';

type Call = { method: string; url: string; body?: any };

/** 가짜 사이트: pages 에 있는 경로만 by-path 200, 없으면 404. POST /wp/v2/pages 는 201 로 저장. */
function fakeSite(pages: Record<string, { id: number; status: string }>) {
  const calls: Call[] = [];
  let next = 100;
  const fetchImpl = vi.fn(async (url: string, init: RequestInit) => {
    const method = String(init.method ?? 'GET');
    const body = typeof init.body === 'string' ? JSON.parse(init.body) : undefined;
    calls.push({ method, url, body });
    const u = new URL(url);
    if (method === 'GET' && u.pathname.endsWith('/kplant/v1/pages/by-path')) {
      const found = pages[u.searchParams.get('path') ?? ''];
      return found ? new Response(JSON.stringify(found), { status: 200 }) : new Response(JSON.stringify({ code: 'kplant_page_not_found' }), { status: 404 });
    }
    if (method === 'POST' && u.pathname.endsWith('/wp/v2/pages')) {
      const id = next++;
      pages[String(body.slug)] = { id, status: String(body.status) };
      return new Response(JSON.stringify({ id, status: body.status }), { status: 201 });
    }
    return new Response(JSON.stringify({ code: 'unexpected' }), { status: 500 });
  });
  return { calls, fetchImpl: fetchImpl as unknown as typeof fetch };
}

describe('setup-site — /privacy/ 개인정보처리방침', () => {
  it('없으면 초안(draft)·최상위·제목 "개인정보처리방침"·본문 = 저장소 원문 변환으로 만들고, 두 번째 실행은 그대로 둔다(중복 0)', async () => {
    const site = fakeSite({ consult: { id: 1, status: 'publish' } });
    const opts = { baseUrl: 'https://example.test', auth: { user: 'admin', appPassword: 'x' }, hubs: [], foreign: [], log: () => {}, fetchImpl: site.fetchImpl };

    const first = await setupSite(opts);
    expect(first.created).toEqual(['privacy']);
    const posts = site.calls.filter((c) => c.method === 'POST');
    expect(posts).toHaveLength(1);
    expect(posts[0].url).toBe('https://example.test/wp-json/wp/v2/pages');
    expect(posts[0].body).toEqual({ title: '개인정보처리방침', slug: 'privacy', parent: 0, status: 'draft', content: privacyMarkup() });

    const second = await setupSite(opts);
    expect(second.created).toEqual([]);
    expect(second.skipped).toEqual(['consult', 'privacy']);
    expect(site.calls.filter((c) => c.method === 'POST')).toHaveLength(1);
  });

  it('이미 게시돼 있어도 상태·본문을 건드리지 않는다', async () => {
    const site = fakeSite({ consult: { id: 1, status: 'publish' }, privacy: { id: 7, status: 'publish' } });
    const r = await setupSite({ baseUrl: 'https://example.test', auth: { user: 'admin', appPassword: 'x' }, hubs: [], foreign: [], log: () => {}, fetchImpl: site.fetchImpl });
    expect(r).toEqual({ created: [], skipped: ['consult', 'privacy'] });
    expect(site.calls.every((c) => c.method === 'GET')).toBe(true);
  });
});

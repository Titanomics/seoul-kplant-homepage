/**
 * Task 7 수정 3 결정 3 — T2 진료 상세 구조와 원장 검토 기록의 통합.
 * Task 6 수정 8 은 허용 목록(Sources::SEALABLE_BLOCKS) 밖 서버 렌더 블록이 있는 페이지를 검토 불가로 만든다. 병합 직후 T2 본문의
 * kplant/related·cta·sources 때문에 원장이 승인해도 검토 기록이 없었다(RED) → 코디네이터 결정: T2 본문은 FAQ 까지(kplant_t2_markup), 관련(같은 허브의
 * 게시된 하위 자동)·예약·전화·출처(페이지 메타)는 템플릿 page.html 이 본문 바로 뒤에 그린다(허용 목록은 그대로).
 *
 * - 로컬 시드의 T2 시험 페이지(growth/precocious-puberty-test)와 같은 본문 + 직원이 올린 첨부(이미지 블록)를 원장이 성장 허브 아래에 만들고 게시 →
 *   공개 화면에 검토 배지·JSON-LD reviewedBy·lastReviewed 가 붙고, FAQ → 관련 → 예약·전화 → 출처 → 이전/다음 순서로 그려진다.
 * - 직원이 그 페이지가 쓰는 첨부의 대체 글을 바꾸려 하면 403 → 공개 화면·검토 그대로.
 * - 같은 본문에 core/query(다른 글 목록)를 더하면 원장이 게시해도 검토 표시가 없다(수정 8 결정 2 그대로).
 * 공개 화면은 비로그인·쿠키 없음·캐시 금지 요청(wp.ts publicView). 원장 게시 요청에 X-Kplant-Now 를 주면 검토일이 고정된다.
 */
import { expect, test } from '@playwright/test';
import { login, publicView, restGet, restPost, type Actor } from './wp';

const RUN = Date.now().toString(36);
const NOW = '2026-11-17T10:00:00+09:00';
/** 4×2 PNG. */
const PNG = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAQAAAACCAIAAADwyuo0AAAAE0lEQVR4nGMQta6CIwaG+Y/hCABfugkxG8xSQgAAAABJRU5ErkJggg==', 'base64');
const QUERY = '<!-- wp:query {"queryId":7,"query":{"perPage":3,"postType":"post","order":"desc","orderBy":"date","inherit":false}} --><div class="wp-block-query"><!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template --></div><!-- /wp:query -->';

type Node = Record<string, any>;

let admin: Actor;
let director: Actor;
let staff: Actor;
let directorName: string;

const at = (a: Actor, now: string): Actor => ({ ...a, headers: { ...a.headers, 'X-Kplant-Now': now } });

function medicalPage(jsonLd: string): Node {
  const graph = jsonLd
    .split('\n')
    .filter(Boolean)
    .flatMap((s) => {
      const b = JSON.parse(s);
      return Array.isArray(b['@graph']) ? b['@graph'] : [b];
    });
  const found = graph.filter((n) => ([] as string[]).concat(n['@type'] ?? []).includes('MedicalWebPage'));
  expect(found.length, 'MedicalWebPage 1개').toBe(1);
  return found[0];
}

function badge(html: string): string | null {
  const m = html.match(/<p\b[^>]*class="[^"]*\bkplant-review-badge\b[^"]*"[^>]*>([\s\S]*?)<\/p>/);
  return m ? m[1].replace(/<[^>]+>/g, '').trim() : null;
}

/** 로컬 시드 T2 시험 페이지 본문(원문 블록 마크업)과 그 부모(성장 허브) ID. 본문은 FAQ 까지 — 관련·예약·전화·출처 블록은 본문에 없다. */
async function t2Markup(): Promise<{ raw: string; parent: number }> {
  const r = await restGet(admin, '/wp/v2/pages?slug=precocious-puberty-test&context=edit&status=publish');
  expect(r.status, 'T2 시험 페이지 조회').toBe(200);
  expect(r.body.length, 'T2 시험 페이지(dev 시드 growth/precocious-puberty-test)').toBe(1);
  const raw = r.body[0].content.raw as string;
  for (const block of ['wp:kplant/review-badge', 'wp:rank-math/faq-block']) {
    expect(raw, `T2 구조 — ${block}`).toContain(block);
  }
  for (const block of ['wp:kplant/related', 'wp:kplant/cta', 'wp:kplant/sources']) {
    expect(raw, `T2 본문에 ${block} 없음(템플릿이 그린다)`).not.toContain(block);
  }
  return { raw, parent: r.body[0].parent as number };
}

async function upload(a: Actor, name: string): Promise<{ id: number; url: string }> {
  const r = await a.ctx.post('/wp-json/wp/v2/media', {
    headers: { ...a.headers, 'Content-Disposition': `attachment; filename=${name}.png`, 'Content-Type': 'image/png' },
    data: PNG,
  });
  const text = await r.text();
  expect(r.status(), `${a.login} · 첨부 올리기 ${text.slice(0, 200)}`).toBe(201);
  const body = JSON.parse(text);
  return { id: body.id as number, url: body.source_url as string };
}

/** 원장이 T2 구조 초안을 만들고 게시(검토일 = NOW). */
async function directorT2(label: string, content: string, parent: number): Promise<{ id: number; link: string; reviewed: unknown }> {
  const created = await restPost(director, '/wp/v2/pages', {
    title: `T7F3 ${label} ${RUN}`,
    slug: `t7f3-${label}-${RUN}`.toLowerCase(),
    status: 'draft',
    parent,
    menu_order: 990,
    content,
    meta: { kplant_data_asof: '2026-11-01', kplant_sources: [{ title: `질병관리청 ${RUN}`, url: 'https://www.kdca.go.kr/', accessed: '2026-11-01' }] },
  });
  expect(created.status, `원장 · 초안 ${JSON.stringify(created.body?.message ?? '')}`).toBe(201);
  const published = await restPost(at(director, NOW), `/wp/v2/pages/${created.body.id}`, { status: 'publish' });
  expect(published.status, '원장 · 게시').toBe(200);
  return { id: published.body.id as number, link: published.body.link as string, reviewed: published.body.kplant_review };
}

test.beforeAll(async ({ baseURL }) => {
  admin = await login(baseURL!, 'admin');
  director = await login(baseURL!, 'director1');
  staff = await login(baseURL!, 'staff1');
  const r = await restGet(director, '/wp/v2/users/me?context=edit');
  expect(r.status).toBe(200);
  directorName = r.body.name as string;
});

test.afterAll(async () => {
  for (const a of [admin, director, staff]) await a?.ctx.dispose();
});

test('수정 3 결정 3 — T2 구조(시드 T2 시험 페이지 본문 + 직원이 올린 첨부) 원장 승인: 공개 화면에 검토 배지·reviewedBy·lastReviewed, FAQ → 관련 → 예약·전화 → 출처(템플릿) / 직원 첨부 변경 403·그대로 / 같은 본문 + core/query 는 원장이 게시해도 검토 표시 없음', async ({ baseURL }) => {
  test.setTimeout(300_000);
  const { raw: markup, parent } = await t2Markup();
  const img = await upload(staff, `t7f3-t2-${RUN}`);
  const image = `<!-- wp:image {"id":${img.id}} -->\n<figure class="wp-block-image"><img src="${img.url}" alt="원장 확인 대체 글 ${RUN}" class="wp-image-${img.id}"/></figure>\n<!-- /wp:image -->`;

  const x = await directorT2('t2', `${image}\n\n${markup}`, parent);
  expect(x.reviewed, '원장 게시 — 편집 패널 검토 값').toMatchObject({ name: directorName, at: '2026-11-17' });
  const v = await publicView(baseURL!, x.link);
  expect(v.status, 'T2 · 공개').toBe(200);
  expect(badge(v.html), 'T2 · 검토 배지').toBe(`의학적 검토: ${directorName} · 기준일 2026.11.01`);
  const node = medicalPage(v.jsonLd);
  expect([node.reviewedBy, node.lastReviewed], 'T2 · JSON-LD reviewedBy·lastReviewed').toEqual([{ '@type': 'Person', name: directorName }, '2026-11-17']);
  expect([].concat(node['@type']), 'T2 · FAQ 가 같은 노드(MedicalWebPage + FAQPage)').toEqual(['MedicalWebPage', 'FAQPage']);
  const at = ['kplant-sec-faq', 'kplant-related', 'kplant-cta--band', 'kplant-sources', 'kplant-prevnext'].map((cls) => v.html.search(new RegExp(`class="[^"]*\\b${cls}(?=[\\s"])`)));
  expect(at.every((i) => i >= 0), `T2 · FAQ·관련·예약·전화·출처·이전/다음 구역 ${JSON.stringify(at)}`).toBe(true);
  expect([...at].sort((a, b) => a - b), 'T2 · 순서 FAQ → 관련 → 예약·전화 → 출처 → 이전/다음').toEqual(at);
  expect(v.html, 'T2 · 출처 = 페이지 메타').toContain(`질병관리청 ${RUN}`);

  const tried = await restPost(staff, `/wp/v2/media/${img.id}`, { alt_text: `UNREVIEWED alt ${RUN}`, caption: `UNREVIEWED caption ${RUN}` });
  expect(tried.status, '직원 · T2 가 쓰는 첨부 대체 글·캡션').toBe(403);
  const after = await publicView(baseURL!, x.link);
  expect(badge(after.html), '직원 시도 뒤 · 검토 배지 그대로').toBe(`의학적 검토: ${directorName} · 기준일 2026.11.01`);
  expect([medicalPage(after.jsonLd).reviewedBy, medicalPage(after.jsonLd).lastReviewed], '직원 시도 뒤 · JSON-LD 그대로').toEqual([{ '@type': 'Person', name: directorName }, '2026-11-17']);
  expect(after.html.includes('UNREVIEWED'), '직원 시도 뒤 · 공개 HTML 그대로').toBe(false);

  const q = await directorT2('t2q', `${markup}\n\n${QUERY}`, parent);
  const vq = await publicView(baseURL!, q.link);
  expect(vq.status, 'T2 + core/query · 공개').toBe(200);
  expect(badge(vq.html), 'T2 + core/query · 검토 배지 없음').toBeNull();
  const nq = medicalPage(vq.jsonLd);
  expect([nq.reviewedBy, nq.lastReviewed], 'T2 + core/query · reviewedBy·lastReviewed 없음').toEqual([undefined, undefined]);
  const meta = (await restGet(admin, `/wp/v2/pages/${q.id}?context=edit`)).body.meta;
  expect([meta.kplant_reviewed_by, meta.kplant_reviewed_at], 'T2 + core/query · 검토 메타 0·빈 값').toEqual([0, '']);
});

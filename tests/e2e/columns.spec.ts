/**
 * Task 12 — 칼럼 수신 API(kplant-core src/Columns/Rest.php) e2e. 계획 Step 1 E2E + Review Focus 4(동시 실행 중복 0).
 * - 같은 sourceUrl 로 media/import 를 동시에 2번(Promise.all) → 첨부 1개·서버 내려받기 1번·같은 id
 * - 같은 logNo 로 columns/import 를 동시에 2번 → 글 1개·같은 id
 * - 등록한 칼럼: /columns/ 목록·상세 200, JS 없는 HTML(요청 API — 브라우저 아님)에 본문 첫 문단 · 네이버 사진 주소 0
 *   · kplant_imported_at = 가져온 날(KST) · existing 재호출에 그대로 · JSON-LD BlogPosting datePublished = 원문 pubDate(KST)·dateModified = 정리일
 * 사진 내려받기는 로컬 전용 dev/mu-plugins/kplant-column-fixtures.php 가 네트워크 없이 답한다(쿼리 kplant_slow 로 늦춰 두 요청을 겹친다).
 * 본문은 도구(tools/column-sync)의 parsePost·renderBlocks 로 실제 블로그 글 사본(post-224369864613.html)에서 만든다.
 */
import { readFileSync } from 'node:fs';
import { expect, test } from '@playwright/test';
import { parsePost } from '../../tools/column-sync/src/naver';
import { renderBlocks } from '../../tools/column-sync/src/render';
import { login, publicView, restDelete, restGet, restPost, type Actor } from './wp';

const RUN = `${Date.now()}`.slice(-8);
const kstToday = () => new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Seoul', year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date());

async function probe(admin: Actor, q: { url?: string; logNo?: string }) {
  const params = new URLSearchParams(Object.entries(q).filter(([, v]) => v) as [string, string][]);
  const r = await restGet(admin, `/kplant-test/v1/columns-probe?${params}`);
  expect(r.status, 'probe').toBe(200);
  return r.body as { downloads: number; attachments: number; posts: number };
}

/**
 * 같은 계정(columnbot) 로그인 둘은 차례로 — 워드프레스 로그인 세션 목록(사용자 메타 session_tokens)은 읽고-고쳐-쓰기라 동시 로그인 둘이 겹치면
 * 한쪽 세션이 덮여 그 쿠키가 무효(admin-ajax rest-nonce 400)가 된다(통합 2 — 기본 workers 6 서버 실측 `logs/integ2/columns-login-race.txt`).
 * 시험하려는 것은 로그인이 아니라 import 요청 두 개의 동시 실행이다(아래 Promise.all 그대로).
 */
async function twoBotsAndAdmin(baseURL: string): Promise<[Actor, Actor, Actor]> {
  const a = await login(baseURL, 'columnbot');
  const b = await login(baseURL, 'columnbot');
  return [a, b, await login(baseURL, 'admin')];
}

test('media/import 같은 sourceUrl 동시 2번(Promise.all) → 첨부 1개·서버 내려받기 1번·같은 id(201 하나·200 existing 하나)', async ({ baseURL }) => {
  const [a, b, admin] = await twoBotsAndAdmin(baseURL!);
  const src = `https://postfiles.pstatic.net/kplant-e2e/${RUN}/photo.jpg?type=w966&kplant_slow=1500`;
  const [r1, r2] = await Promise.all([restPost(a, '/kplant/v1/media/import', { sourceUrl: src, alt: '사진 A' }), restPost(b, '/kplant/v1/media/import', { sourceUrl: src, alt: '사진 B' })]);
  expect([r1.status, r2.status].sort(), JSON.stringify([r1.body, r2.body])).toEqual([200, 201]);
  expect(r1.body.id, '같은 id').toBe(r2.body.id);
  expect([r1.body.existing, r2.body.existing].sort(), 'existing 하나만').toEqual([false, true]);
  expect(r1.body.url, '워드프레스 미디어 주소').toContain('/wp-content/uploads/');
  expect(await probe(admin, { url: src }), '첨부 1개·내려받기 1번').toMatchObject({ attachments: 1, downloads: 1 });
  // 재실행(부분 실패 뒤 같은 사진) → 같은 첨부, 내려받기 그대로
  const r3 = await restPost(a, '/kplant/v1/media/import', { sourceUrl: src, alt: '사진 C' });
  expect([r3.status, r3.body.id, r3.body.existing]).toEqual([200, r1.body.id, true]);
  expect(await probe(admin, { url: src })).toMatchObject({ attachments: 1, downloads: 1 });
  expect((await restDelete(admin, `/wp/v2/media/${r1.body.id}?force=true`)).status, '정리').toBe(200);
});

test('columns/import 같은 logNo 동시 2번(Promise.all) → 글 1개·같은 id(201 하나·200 existing 하나)', async ({ baseURL }) => {
  const [a, b, admin] = await twoBotsAndAdmin(baseURL!);
  const logNo = `8${RUN}01`;
  const payload = {
    logNo,
    title: `동시 실행 시험 kplant_slow ${RUN}`,
    contentHtml: `<!-- wp:paragraph -->\n<p>동시 실행 본문 ${RUN}</p>\n<!-- /wp:paragraph -->`,
    date: '2026-08-06T03:07:07.000Z',
    mediaIds: [],
  };
  const [r1, r2] = await Promise.all([restPost(a, '/kplant/v1/columns/import', payload), restPost(b, '/kplant/v1/columns/import', payload)]);
  expect([r1.status, r2.status].sort(), JSON.stringify([r1.body, r2.body])).toEqual([200, 201]);
  expect(r1.body.id).toBe(r2.body.id);
  expect([r1.body.existing, r2.body.existing].sort()).toEqual([false, true]);
  expect(await probe(admin, { logNo }), '글 1개').toMatchObject({ posts: 1 });
  const state = await restGet(a, '/kplant/v1/columns/state');
  expect(state.body.imported.filter((x: string) => x === logNo)).toEqual([logNo]);
  expect((await restDelete(admin, `/wp/v2/posts/${r1.body.id}?force=true`)).status, '정리').toBe(200);
});

test('실제 블로그 글 사본 → 등록 → /columns/ 목록·상세 200, JS 없는 HTML 에 본문 첫 문단 · 정리일(KST)·existing 재호출 그대로 · JSON-LD 날짜', async ({ baseURL }) => {
  const [bot, admin] = await Promise.all([login(baseURL!, 'columnbot'), login(baseURL!, 'admin')]);
  const html = readFileSync('tools/column-sync/tests/fixtures/post-224369864613.html', 'utf8');
  const parsed = parsePost(html)!;
  const title = `"퇴근한 의사 대신 다른 의사가 진료"… 소아과 원장이 제안한 '의원 타임셰어링'`;
  const contentHtml = renderBlocks(title, parsed.blocks, new Map());
  const logNo = `7${RUN}02`;
  const payload = { logNo, title: `${title} ${RUN}`, contentHtml, date: '2026-08-06T03:07:07.000Z', mediaIds: [] };
  const created = await restPost(bot, '/kplant/v1/columns/import', payload);
  expect(created.status, JSON.stringify(created.body)).toBe(201);
  const { id, link } = created.body as { id: number; link: string };
  expect(link).toMatch(/\/columns\/[^/]+\/$/);

  const today = kstToday();
  const meta = async () => (await restGet(admin, `/wp/v2/posts/${id}?context=edit`)).body.meta as Record<string, string>;
  expect(await meta(), '메타 — 원문 번호·정리일 = 오늘(KST)').toMatchObject({ kplant_naver_log_no: logNo, kplant_imported_at: today });

  const again = await restPost(bot, '/kplant/v1/columns/import', { ...payload, title: '바뀐 제목' });
  expect([again.status, again.body.id, again.body.existing]).toEqual([200, id, true]);
  expect((await meta()).kplant_imported_at, 'existing 재호출 — 정리일 그대로').toBe(today);

  const list = await publicView(baseURL!, new URL('/columns/', baseURL!).href);
  expect(list.status, '/columns/ 목록').toBe(200);
  expect(list.html, '목록에 그 글 주소').toContain(new URL(link).pathname);

  const detail = await publicView(baseURL!, link);
  expect(detail.status, '상세').toBe(200);
  const first = parsed.blocks[1] as { text: string };
  expect(first.text.startsWith('(뉴스메이커=이영수 기자)')).toBe(true);
  const firstLine = first.text.split('\n')[0];
  expect(detail.html, 'JS 없는 HTML 에 본문 첫 문단').toContain(firstLine.slice(0, 60));
  expect(detail.html, '네이버 사진 주소 직접 연결 0').not.toMatch(/pstatic\.net/);

  const graph = detail.jsonLd.split('\n').flatMap((s) => (JSON.parse(s)['@graph'] ?? []) as Record<string, any>[]);
  const posting = graph.find((n) => [n['@type']].flat().includes('BlogPosting'));
  expect(posting, 'BlogPosting').toBeTruthy();
  expect(posting!.datePublished, 'datePublished = 원문 pubDate(KST)').toBe('2026-08-06T12:07:07+09:00');
  expect(posting!.dateModified, 'dateModified = 정리일(kplant_imported_at)').toBe(today);
  expect(posting!.isBasedOn ?? posting!.sameAs, '원문 주소').toBeTruthy();
  expect((await restDelete(admin, `/wp/v2/posts/${id}?force=true`)).status, '정리').toBe(200);
});

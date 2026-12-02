/**
 * Task 13 — 원고 시드(tools/seed-pages) 실제 워드프레스 확인. 계정 seedbot(직원 역할 — dev/blueprint.json, 로컬 전용 시험 계정).
 * 단위 시험(가짜 클라이언트)이 못 보는 것: 서버가 seedbot 의 게시를 실제로 막는가 · 저장된 본문이 렌더 그대로인가(직원 계정 kses 통과) ·
 * 메타 4개가 Task 6 등록 이름으로 저장되는가 · 검토자·검토일이 비어 있는가 · 경로 조회(by-path)로 두 번째 실행이 1페이지로 끝나는가 ·
 * 미리보기에 FAQ 3개가 Rank Math FAQ 블록으로 그려지는가.
 * CLI(`pnpm seed-pages`) 자체 실행은 관문을 거쳐 9412 에서 따로 확인한다(이 파일은 라이브러리 createDraft 를 쓴다 — Task 9 setup-site e2e 와 같은 방식).
 */
import { readFileSync } from 'node:fs';
import { expect, test } from '@playwright/test';
import { createDraft, type SeedClient } from '../../tools/seed-pages/src/create';
import { renderPage } from '../../tools/seed-pages/src/render';
import { parseSource } from '../../tools/seed-pages/src/source';
import { login, restDelete, restGet, restPost, type Actor } from './wp';

const SAMPLE = readFileSync(new URL('../../content/pages/_sample.md', import.meta.url), 'utf8');
const RUN = Date.now().toString(36);

const clientOf = (a: Actor, baseUrl: string): SeedClient => ({ baseUrl, get: (p) => restGet(a, p), post: (p, d) => restPost(a, p, d) });

test('seedbot 초안 — 두 번 실행해도 1페이지 · 상태 draft(게시 불가) · 본문 = 렌더 · 메타 4개 · 검토자·검토일 없음 · FAQ 3', async ({ baseURL }) => {
  const seedbot = await login(baseURL!, 'seedbot');
  const admin = await login(baseURL!, 'admin');
  const src = { ...parseSource(SAMPLE, '_sample.md').src, path: `implant/seed-sample-${RUN}` };
  const client = clientOf(seedbot, baseURL!);
  let id = 0;
  try {
    const first = await createDraft(src, client);
    id = first.id;
    expect([first.action, first.status]).toEqual(['created', 'draft']);

    const page = await restGet(admin, `/wp/v2/pages/${id}?context=edit`);
    expect(page.status).toBe(200);
    expect(page.body.status).toBe('draft');
    expect(page.body.title.raw).toBe(src.title);
    expect(page.body.content.raw, '직원 계정 저장(kses)을 거쳐도 렌더 그대로 — 잠금 속성 포함').toBe(renderPage(src));
    expect(page.body.content.raw).toContain('"templateLock":"contentOnly","lock":{"move":true,"remove":true},"className":"kplant-t2"');
    expect(page.body.meta.rank_math_title).toBe(src.seo_title);
    expect(page.body.meta.rank_math_description).toBe(src.seo_description);
    expect(page.body.meta.kplant_data_asof).toBe('2026-11-16');
    expect(page.body.meta.kplant_sources).toEqual(src.sources);
    expect([page.body.meta.kplant_reviewed_by, page.body.meta.kplant_reviewed_at], '검토자·검토일 = 원장 승인 때만').toEqual([0, '']);
    const parent = await restGet(admin, '/kplant/v1/pages/by-path?path=implant');
    expect(page.body.parent).toBe(parent.body.id);

    // 두 번째 실행 — 만들지 않고 차이만(차이 0).
    const second = await createDraft(src, client);
    expect([second.action, second.id, second.diff]).toEqual(['exists', id, []]);
    const same = await restGet(admin, `/wp/v2/pages?slug=seed-sample-${RUN}&status=draft,pending,publish,private,future&per_page=10&_fields=id`);
    expect(same.body, '같은 slug 페이지 1개').toHaveLength(1);

    // seedbot 은 게시할 수 없다(서버가 막는다).
    const publish = await restPost(seedbot, `/wp/v2/pages/${id}`, { status: 'publish' });
    expect(publish.status, JSON.stringify(publish.body).slice(0, 200)).toBe(403);
    expect((await restGet(admin, `/wp/v2/pages/${id}?context=edit&_fields=status`)).body.status).toBe('draft');

    // 워드프레스에서 고친 뒤 다시 실행 → 쓰지 않고 차이만(게시 뒤에는 워드프레스가 원본).
    expect((await restPost(admin, `/wp/v2/pages/${id}`, { title: '관리자가 고친 제목' })).status).toBe(200);
    const third = await createDraft(src, client);
    expect(third.action).toBe('exists');
    expect(third.diff.join('\n')).toMatch(/^title: /m);
    expect((await restGet(admin, `/wp/v2/pages/${id}?context=edit&_fields=title`)).body.title.raw).toBe('관리자가 고친 제목');

    // 게시된 뒤(워드프레스가 원본) — seedbot 은 원문을 못 읽어도 오류 없이 "있음", 쓰기 없음.
    expect((await restPost(admin, `/wp/v2/pages/${id}`, { status: 'publish' })).status).toBe(200);
    const fourth = await createDraft(src, client);
    expect([fourth.action, fourth.id, fourth.status]).toEqual(['exists', id, 'publish']);
    expect(fourth.notes.join('\n')).toMatch(/비교 생략/);
    expect((await restGet(admin, `/wp/v2/pages/${id}?context=edit&_fields=title,status`)).body).toMatchObject({ status: 'publish', title: { raw: '관리자가 고친 제목' } });

    // 미리보기(관리자) — FAQ 3개가 Rank Math FAQ 블록으로.
    const preview = await admin.ctx.get(`/?page_id=${id}&preview=true`);
    expect(preview.status()).toBe(200);
    const html = await preview.text();
    expect(html.match(/class="rank-math-question[ "]/g) ?? [], 'FAQ 질문 3').toHaveLength(3);
  } finally {
    if (id) await restDelete(admin, `/wp/v2/pages/${id}?force=true`);
  }
});

test('부모 경로가 없는 원고 → 만들지 않고 오류', async ({ baseURL }) => {
  const seedbot = await login(baseURL!, 'seedbot');
  const src = { ...parseSource(SAMPLE, '_sample.md').src, path: `no-such-hub-${RUN}/seed-sample` };
  await expect(createDraft(src, clientOf(seedbot, baseURL!))).rejects.toThrow(/부모/);
});

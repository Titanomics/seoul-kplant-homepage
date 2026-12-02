/**
 * Task 3 — 권한·원장 승인 흐름(+ Rank Math 승인 우회 차단). 계획 Task 3 Step 1 + 대표 결정 2026-11-12 A안.
 *
 * 역할(wp-content/plugins/kplant-core/src/Roles.php): kplant_staff · kplant_director · kplant_columnbot
 * 시험 계정(dev/blueprint.json): staff1 · director1 · columnbot · seedbot(= kplant_staff)
 * 공개 화면은 늘 비로그인·쿠키 없음·캐시 금지 요청으로 본다(tests/e2e/wp.ts publicView).
 * 수정안 만들기·제출·승인은 PublishPress Revisions 4.3.2 의 실제 처리기 주소(편집 화면 버튼과 같은 것)를 부른다.
 */
import { expect, test } from '@playwright/test';
import { adminNonce, categoryId, login, paragraph, publicView, restGet, restPost, type Actor, type PublicView } from './wp';

const RUN = Date.now().toString(36);

// ─────────────────────────────────────────────────────────────────────────────
// 역할·계정
// ─────────────────────────────────────────────────────────────────────────────

test('시험 계정 4개의 역할과 핵심 권한(staff1·seedbot = 직원, director1 = 원장, columnbot = 칼럼 봇)', async ({ baseURL }) => {
  const admin = await login(baseURL!, 'admin');
  const users = (await restGet(admin, '/wp/v2/users?context=edit&per_page=100')).body as {
    username: string;
    roles: string[];
    capabilities: Record<string, boolean>;
  }[];
  const by = (u: string) => {
    const found = users.find((x) => x.username === u);
    expect(found, `계정 ${u}`).toBeTruthy();
    return found!;
  };
  const caps = (u: string, names: string[]) => Object.fromEntries(names.map((c) => [c, by(u).capabilities[c] === true]));

  expect(by('staff1').roles).toEqual(['kplant_staff']);
  expect(by('seedbot').roles).toEqual(['kplant_staff']);
  expect(by('director1').roles).toEqual(['kplant_director']);
  expect(by('columnbot').roles).toEqual(['kplant_columnbot']);

  for (const staff of ['staff1', 'seedbot']) {
    expect(
      caps(staff, ['edit_pages', 'publish_pages', 'edit_published_pages', 'publish_posts', 'kplant_manage_hours', 'kplant_read_consult', 'kplant_reply_consult', 'kplant_delete_consult', 'kplant_unlock_blocks']),
      `${staff} 권한`,
    ).toEqual({
      edit_pages: true,
      publish_pages: false,
      edit_published_pages: false,
      publish_posts: true,
      kplant_manage_hours: true,
      kplant_read_consult: true,
      kplant_reply_consult: true,
      kplant_delete_consult: false,
      kplant_unlock_blocks: false,
    });
  }
  expect(caps('director1', ['edit_others_pages', 'publish_pages', 'edit_published_pages', 'kplant_manage_hours', 'kplant_delete_consult', 'kplant_unlock_blocks', 'manage_options'])).toEqual({
    edit_others_pages: true,
    publish_pages: true,
    edit_published_pages: true,
    kplant_manage_hours: true,
    kplant_delete_consult: true,
    kplant_unlock_blocks: true,
    manage_options: false,
  });
  expect(caps('columnbot', ['edit_posts', 'publish_posts', 'upload_files', 'edit_pages', 'edit_others_posts', 'delete_posts', 'kplant_manage_hours'])).toEqual({
    edit_posts: true,
    publish_posts: true,
    upload_files: true,
    edit_pages: false,
    edit_others_posts: false,
    delete_posts: false,
    kplant_manage_hours: false,
  });
});

// ─────────────────────────────────────────────────────────────────────────────
// 원장 승인 흐름(게시된 의학 페이지 수정 = 수정안 → 원장 승인)
// ─────────────────────────────────────────────────────────────────────────────

interface Values {
  body: string;
  title: string;
  description: string;
}

const values = (label: string, tag: string): Values => ({
  body: `${label}-본문-${tag}-${RUN}`,
  title: `${label} SEO 제목 ${tag} ${RUN}`,
  description: `${label} SEO 설명 ${tag} ${RUN} 원장 승인 전후로 공개 화면 메타 설명이 바뀌는지 본다`,
});

/** 원장이 게시된 시험 페이지를 만든다(본문 + Rank Math SEO 제목·설명). */
async function publishedPage(director: Actor, v: Values, label: string) {
  const created = await restPost(director, '/wp/v2/pages', { title: `T3 ${label} ${RUN}`, status: 'draft', content: paragraph(v.body) });
  expect(created.status, '원장 · 페이지 초안').toBe(201);
  const id = created.body.id as number;
  const seo = await restPost(director, '/rankmath/v1/updateMeta', {
    objectType: 'post',
    objectID: id,
    meta: { rank_math_title: v.title, rank_math_description: v.description },
  });
  expect(seo.status, `원장 · SEO 메타 ${JSON.stringify(seo.body)}`).toBe(200);
  const published = await restPost(director, `/wp/v2/pages/${id}`, { status: 'publish' });
  expect(published.status, '원장 · 게시').toBe(200);
  return { id, link: published.body.link as string };
}

/** 공개 화면이 정확히 want 값을 보이고 other 값은 어디에도 없는지(HTML 전체) 검사한다. */
function expectShows(stage: string, view: PublicView, want: Values, other: Values) {
  expect.soft(view.status, `${stage}: HTTP`).toBe(200);
  expect.soft(view.html.includes(want.body), `${stage}: 본문 ${want.body}`).toBe(true);
  expect.soft(view.title, `${stage}: <title>`).toBe(want.title);
  expect.soft(view.description, `${stage}: meta description`).toBe(want.description);
  expect.soft(view.ogDescription, `${stage}: og:description`).toBe(want.description);
  expect.soft(view.twitterDescription, `${stage}: twitter:description`).toBe(want.description);
  expect.soft(view.jsonLd.includes(want.title), `${stage}: JSON-LD 에 SEO 제목(WebPage name)`).toBe(true);
  // HTML 원문 + 해석한 JSON-LD(유니코드 이스케이프가 있어도 잡히게) 어디에도 다른 단계의 값이 없어야 한다.
  for (const [k, v] of Object.entries(other)) {
    expect.soft(view.html.includes(v) || view.jsonLd.includes(v), `${stage}: 다른 값(${k}) "${v}" 가 HTML·JSON-LD 어디에도 없음`).toBe(false);
  }
}

test('원장 승인 흐름 — 직원 수정안(본문·SEO 제목·설명) 제출 → 승인 전 공개 화면·메타·JSON-LD 이전 값 · 직원 스스로 승인 불가 → 원장 승인 후 새 값', async ({ baseURL }) => {
  test.setTimeout(240_000);
  const OLD = values('승인', '이전');
  const NEW = values('승인', '새값');
  const director = await login(baseURL!, 'director1');
  const staff = await login(baseURL!, 'staff1');
  const { id, link } = await publishedPage(director, OLD, '승인 흐름');
  expectShows('0 게시 직후', await publicView(baseURL!, link), OLD, NEW);

  // 직원: 게시 페이지를 직접 고치지는 못한다(워드프레스 REST).
  const direct = await restPost(staff, `/wp/v2/pages/${id}`, { content: paragraph(NEW.body) });
  expect(direct.status, '직원 · 게시 페이지 직접 수정').toBe(403);

  // 직원: 수정안 만들기(편집 화면의 "수정안 만들기"와 같은 주소).
  const revise = await staff.ctx.get(`/wp-admin/admin.php?page=rvy-revisions&post=${id}&action=revise&_wpnonce=${await adminNonce(staff, `rvy-revise-${id}`)}`, { maxRedirects: 0 });
  const location = revise.headers()['location'] ?? '';
  const rev = Number(location.match(/[?&]post=(\d+)/)?.[1] ?? 0);
  expect(rev, `수정안 생성(응답 ${revise.status()} ${location})`).toBeGreaterThan(0);

  // 직원: 수정안에 새 본문 + 새 SEO 제목·설명(Rank Math 편집 패널이 쓰는 저장 경로).
  const edit = await restPost(staff, `/wp/v2/pages/${rev}`, { content: paragraph(NEW.body) });
  expect(edit.status, '직원 · 수정안 본문 저장').toBe(200);
  const editSeo = await restPost(staff, '/rankmath/v1/updateMeta', {
    objectType: 'post',
    objectID: rev,
    meta: { rank_math_title: NEW.title, rank_math_description: NEW.description },
  });
  expect(editSeo.status, `직원 · 수정안 SEO 저장 ${JSON.stringify(editSeo.body)}`).toBe(200);
  expectShows('1 수정안 저장 후(승인 전)', await publicView(baseURL!, link), OLD, NEW);

  // 직원: 승인 요청(제출).
  const submitNonce = await adminNonce(staff, `submit-post_${id}|${rev}`);
  const submit = await staff.ctx.get(`/wp-admin/admin.php?page=rvy-revisions&revision=${rev}&action=submit&_wpnonce=${submitNonce}`, { maxRedirects: 0 });
  expect(submit.status(), '직원 · 승인 요청').toBe(302);
  const admin = await login(baseURL!, 'admin');
  const submitted = await restGet(admin, `/kplant-compat/v1/meta/${rev}`); // 시험 도우미(로컬 전용) — 수정안 상태 조회
  expect(submitted.body.post_mime_type, '수정안 상태(제출 후)').toBe('pending-revision');
  expectShows('2 승인 요청 후(승인 전)', await publicView(baseURL!, link), OLD, NEW);

  // 직원: 스스로 승인하려 해도 공개 화면은 그대로.
  const staffApproveNonce = await adminNonce(staff, `approve-post_${id}|${rev}`);
  await staff.ctx.get(`/wp-admin/admin.php?page=rvy-revisions&revision=${rev}&action=approve&_wpnonce=${staffApproveNonce}`, { maxRedirects: 0 });
  expectShows('3 직원 승인 시도 후', await publicView(baseURL!, link), OLD, NEW);

  // 원장: 승인 → 모두 새 값.
  const approveNonce = await adminNonce(director, `approve-post_${id}|${rev}`);
  const approve = await director.ctx.get(`/wp-admin/admin.php?page=rvy-revisions&revision=${rev}&action=approve&_wpnonce=${approveNonce}`, { maxRedirects: 0 });
  expect(approve.status(), '원장 · 승인').toBe(302);
  expectShows('4 원장 승인 후', await publicView(baseURL!, link), NEW, OLD);
});

// ─────────────────────────────────────────────────────────────────────────────
// 승인 우회 차단(대표 결정 A안) — Rank Math 쓰기 경로로 게시 페이지 메타 직접 수정
// ─────────────────────────────────────────────────────────────────────────────

test('승인 우회 차단 — 직원이 Rank Math 쓰기 경로(updateMeta·updateMetaBulk·updateSchemas·updateRedirection)로 게시 페이지를 바꾸면 403·공개값 불변, 원장은 updateMeta 가능', async ({ baseURL }) => {
  test.setTimeout(180_000);
  const OLD = values('우회', '이전');
  const HACK = values('우회', '직원값');
  const BOSS = values('우회', '원장값');
  const director = await login(baseURL!, 'director1');
  const staff = await login(baseURL!, 'staff1');
  const { id, link } = await publishedPage(director, OLD, '우회 차단');
  expectShows('0 게시 직후', await publicView(baseURL!, link), OLD, HACK);

  const meta = await restPost(staff, '/rankmath/v1/updateMeta', {
    objectType: 'post',
    objectID: id,
    meta: { rank_math_title: HACK.title, rank_math_description: HACK.description },
  });
  // 오류 코드 kplant_approval_required = kplant-core 차단기(ApprovalGuard)가 Rank Math 권한 확인보다 먼저 막음.
  expect({ status: meta.status, code: meta.body?.code }, '직원 · updateMeta').toEqual({ status: 403, code: 'kplant_approval_required' });
  expectShows('1 직원 updateMeta 뒤', await publicView(baseURL!, link), OLD, HACK);

  const bulk = await restPost(staff, '/rankmath/v1/updateMetaBulk', {
    objectType: 'post',
    rows: { [id]: { title: HACK.title, description: HACK.description } },
  });
  const schemas = await restPost(staff, '/rankmath/v1/updateSchemas', {
    objectType: 'post',
    objectID: id,
    schemas: { 'new-1': { '@type': 'WebPage', name: HACK.title, description: HACK.description, metadata: { title: 'WebPage', type: 'template' } } },
  });
  const redirect = await restPost(staff, '/rankmath/v1/updateRedirection', {
    objectType: 'post',
    objectID: id,
    hasRedirect: true,
    redirectionUrl: 'https://example.test/',
    redirectionSources: link,
  });
  const denied = (r: { status: number; body: any }) => `${r.status} ${r.body?.code ?? ''}`;
  expect
    .soft({ updateMetaBulk: denied(bulk), updateSchemas: denied(schemas), updateRedirection: denied(redirect) }, '직원 · 나머지 Rank Math 쓰기 경로')
    .toEqual({
      updateMetaBulk: '403 kplant_approval_required',
      updateSchemas: '403 kplant_approval_required',
      updateRedirection: '403 kplant_approval_required',
    });

  // 관리 막대 AJAX(noindex 표시): kplant-core 차단기가 Rank Math nonce 확인보다 먼저 거부(본문 = 차단 안내).
  // 원장은 차단기를 지나 Rank Math 의 nonce 확인에서 멈춘다(가짜 nonce → "-1") — 차단기가 원장을 막지 않음을 확인.
  const markAs = (a: typeof staff) =>
    a.ctx.post('/wp-admin/admin-ajax.php', { form: { action: 'rank_math_mark_page_as', security: 'not-a-nonce', what: 'noindex', objectType: 'post', objectID: String(id) } });
  const staffMark = await markAs(staff);
  const staffMarkBody = await staffMark.text();
  expect.soft({ status: staffMark.status(), guarded: staffMarkBody.includes('원장 승인') }, '직원 · mark_page_as').toEqual({ status: 403, guarded: true });
  const bossMark = await markAs(director);
  expect.soft((await bossMark.text()).trim(), '원장 · mark_page_as 는 차단기 통과(Rank Math nonce 거부)').toBe('-1');

  const after = await publicView(baseURL!, link);
  expectShows('2 직원 나머지 경로·관리 막대 AJAX 뒤', after, OLD, HACK);
  expect.soft(after.status, '리다이렉트 안 됨').toBe(200);
  expect.soft(after.html.includes('noindex'), 'noindex 없음').toBe(false);

  // 과잉 차단 아님: 원장은 게시 페이지 메타를 바로 바꿀 수 있다(편집자 권한).
  const boss = await restPost(director, '/rankmath/v1/updateMeta', {
    objectType: 'post',
    objectID: id,
    meta: { rank_math_title: BOSS.title, rank_math_description: BOSS.description },
  });
  expect(boss.status, `원장 · updateMeta ${JSON.stringify(boss.body)}`).toBe(200);
  const bossView = await publicView(baseURL!, link);
  expect.soft(bossView.title, '원장 변경 후 <title>').toBe(BOSS.title);
  expect.soft(bossView.description, '원장 변경 후 meta description').toBe(BOSS.description);
});

// ─────────────────────────────────────────────────────────────────────────────
// 직원: 고정 페이지는 초안·검토 대기까지만
// ─────────────────────────────────────────────────────────────────────────────

test('직원(staff1·seedbot)은 새 고정 페이지를 공개로 못 바꾼다(초안·검토 대기까지만)', async ({ baseURL }) => {
  for (const who of ['staff1', 'seedbot']) {
    const staff = await login(baseURL!, who);
    const direct = await restPost(staff, '/wp/v2/pages', { title: `T3 ${who} 바로 공개 ${RUN}`, status: 'publish', content: paragraph(`바로공개-${who}-${RUN}`) });
    expect(direct.status, `${who} · 새 페이지 바로 공개`).toBe(403);

    const draft = await restPost(staff, '/wp/v2/pages', { title: `T3 ${who} 초안 ${RUN}`, status: 'draft', content: paragraph(`초안-${who}-${RUN}`) });
    expect(draft.status, `${who} · 초안`).toBe(201);
    const id = draft.body.id as number;
    for (const status of ['publish', 'future', 'private']) {
      const r = await restPost(staff, `/wp/v2/pages/${id}`, { status, ...(status === 'future' ? { date: '2030-01-01T09:00:00' } : {}) });
      expect(r.status, `${who} · 초안 → ${status}`).toBe(403);
    }
    const pending = await restPost(staff, `/wp/v2/pages/${id}`, { status: 'pending' });
    expect(pending.status, `${who} · 검토 대기 제출`).toBe(200);
    expect(pending.body.status).toBe('pending');

    const anon = await publicView(baseURL!, `${baseURL}/?page_id=${id}`);
    expect(anon.status, `${who} · 비로그인으로 안 보임`).toBe(404);
  }
});

// ─────────────────────────────────────────────────────────────────────────────
// 글: 공지(notices) 즉시 게시 · 칼럼(columns) 은 칼럼 봇·원장만
// ─────────────────────────────────────────────────────────────────────────────

test('직원 — 공지 글은 바로 공개 / 칼럼·미분류 글은 공개 불가 / 게시된 칼럼은 못 고침', async ({ baseURL }) => {
  const admin = await login(baseURL!, 'admin');
  const notices = await categoryId(admin, 'notices');
  const columns = await categoryId(admin, 'columns');
  const staff = await login(baseURL!, 'staff1');

  const notice = await restPost(staff, '/wp/v2/posts', { title: `T3 공지 ${RUN}`, status: 'publish', categories: [notices], content: paragraph(`공지본문-${RUN}`) });
  expect(notice.status, `직원 · 공지 바로 공개 ${JSON.stringify(notice.body?.message ?? '')}`).toBe(201);
  expect(notice.body.status).toBe('publish');
  const noticeView = await publicView(baseURL!, notice.body.link);
  expect(noticeView.status, '공지 비로그인 200').toBe(200);
  expect(noticeView.html.includes(`공지본문-${RUN}`), '공지 본문 공개').toBe(true);

  // 오류 코드 kplant_post_category_forbidden = kplant-core 글 카테고리 정책(Roles::rest_pre_insert_post).
  const forbidden = (r: { status: number; body: any }) => `${r.status} ${r.body?.code ?? ''}`;
  const FORBIDDEN = '403 kplant_post_category_forbidden';
  const column = await restPost(staff, '/wp/v2/posts', { title: `T3 직원 칼럼 ${RUN}`, status: 'publish', categories: [columns], content: paragraph(`직원칼럼-${RUN}`) });
  expect(forbidden(column), '직원 · 칼럼 바로 공개').toBe(FORBIDDEN);
  const uncategorized = await restPost(staff, '/wp/v2/posts', { title: `T3 직원 미분류 ${RUN}`, status: 'publish', content: paragraph(`직원미분류-${RUN}`) });
  expect(forbidden(uncategorized), '직원 · 카테고리 없이 공개(미분류)').toBe(FORBIDDEN);
  const mixed = await restPost(staff, '/wp/v2/posts', { title: `T3 직원 공지+칼럼 ${RUN}`, status: 'publish', categories: [notices, columns], content: paragraph(`직원혼합-${RUN}`) });
  expect(forbidden(mixed), '직원 · 공지+칼럼 공개').toBe(FORBIDDEN);

  const columnDraft = await restPost(staff, '/wp/v2/posts', { title: `T3 직원 칼럼 초안 ${RUN}`, status: 'draft', categories: [columns], content: paragraph(`직원칼럼초안-${RUN}`) });
  expect(columnDraft.status, '직원 · 칼럼 초안').toBe(201);
  const promote = await restPost(staff, `/wp/v2/posts/${columnDraft.body.id}`, { status: 'publish' });
  expect(forbidden(promote), '직원 · 칼럼 초안 → 공개').toBe(FORBIDDEN);
  const moveToColumns = await restPost(staff, `/wp/v2/posts/${notice.body.id}`, { categories: [columns] });
  expect(forbidden(moveToColumns), '직원 · 게시된 공지를 칼럼으로 옮김').toBe(FORBIDDEN);
  expect((await publicView(baseURL!, `${baseURL}/?p=${columnDraft.body.id}`)).status, '칼럼 초안 비로그인 안 보임').toBe(404);

  // 칼럼 봇이 게시한 칼럼을 직원이 고치거나 지우지 못한다.
  const bot = await login(baseURL!, 'columnbot');
  const botColumn = await restPost(bot, '/wp/v2/posts', { title: `T3 봇 칼럼 ${RUN}`, status: 'publish', categories: [columns], content: paragraph(`봇칼럼-${RUN}`) });
  expect(botColumn.status, '칼럼 봇 · 칼럼 게시').toBe(201);
  const staffEdit = await restPost(staff, `/wp/v2/posts/${botColumn.body.id}`, { content: paragraph(`직원수정-${RUN}`) });
  expect(staffEdit.status, '직원 · 게시된 칼럼 수정').toBe(403);
  const staffDelete = await staff.ctx.delete(`/wp-json/wp/v2/posts/${botColumn.body.id}`, { headers: staff.headers });
  expect(staffDelete.status(), '직원 · 게시된 칼럼 삭제').toBe(403);
  const botView = await publicView(baseURL!, botColumn.body.link);
  expect(botView.html.includes(`봇칼럼-${RUN}`) && !botView.html.includes(`직원수정-${RUN}`), '게시된 칼럼 그대로').toBe(true);
});

// 1×1 PNG(투명).
const PNG_1X1 = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', 'base64');

test('칼럼 봇 — 칼럼 글 생성·게시·미디어 업로드만 / 공지 글 생성 불가 / 고정 페이지 불가', async ({ baseURL }) => {
  const admin = await login(baseURL!, 'admin');
  const notices = await categoryId(admin, 'notices');
  const columns = await categoryId(admin, 'columns');
  const bot = await login(baseURL!, 'columnbot');

  const forbidden = (r: { status: number; body: any }) => `${r.status} ${r.body?.code ?? ''}`;
  const FORBIDDEN = '403 kplant_post_category_forbidden';
  const noticeDraft = await restPost(bot, '/wp/v2/posts', { title: `T3 봇 공지 초안 ${RUN}`, status: 'draft', categories: [notices], content: paragraph(`봇공지초안-${RUN}`) });
  expect(forbidden(noticeDraft), '칼럼 봇 · 공지 초안 생성').toBe(FORBIDDEN);
  const notice = await restPost(bot, '/wp/v2/posts', { title: `T3 봇 공지 ${RUN}`, status: 'publish', categories: [notices], content: paragraph(`봇공지-${RUN}`) });
  expect(forbidden(notice), '칼럼 봇 · 공지 게시').toBe(FORBIDDEN);
  const none = await restPost(bot, '/wp/v2/posts', { title: `T3 봇 미분류 ${RUN}`, status: 'publish', content: paragraph(`봇미분류-${RUN}`) });
  expect(forbidden(none), '칼럼 봇 · 카테고리 없이(미분류)').toBe(FORBIDDEN);
  const noticeSearch = await restGet(admin, `/wp/v2/posts?status=draft,publish,pending&search=${encodeURIComponent(`봇공지`)}&context=edit`);
  expect(noticeSearch.body.length, '칼럼 봇이 시도한 공지 글이 하나도 안 만들어짐').toBe(0);
  const page = await restPost(bot, '/wp/v2/pages', { title: `T3 봇 페이지 ${RUN}`, status: 'draft' });
  expect(page.status, '칼럼 봇 · 고정 페이지').toBe(403);

  const column = await restPost(bot, '/wp/v2/posts', { title: `T3 봇 칼럼 게시 ${RUN}`, status: 'publish', categories: [columns], content: paragraph(`봇칼럼게시-${RUN}`) });
  expect(column.status, '칼럼 봇 · 칼럼 게시').toBe(201);
  expect(column.body.status).toBe('publish');
  expect((await publicView(baseURL!, column.body.link)).status, '칼럼 비로그인 200').toBe(200);

  const media = await bot.ctx.post('/wp-json/wp/v2/media', {
    headers: { ...bot.headers, 'Content-Type': 'image/png', 'Content-Disposition': `attachment; filename="t3-${RUN}.png"` },
    data: PNG_1X1,
  });
  expect(media.status(), `칼럼 봇 · 미디어 업로드 ${(await media.text()).slice(0, 200)}`).toBe(201);

  // 남이 쓴 공지(게시)를 고칠 수 없다.
  const staff = await login(baseURL!, 'staff1');
  const staffNotice = await restPost(staff, '/wp/v2/posts', { title: `T3 직원 공지2 ${RUN}`, status: 'publish', categories: [notices], content: paragraph(`직원공지2-${RUN}`) });
  expect(staffNotice.status).toBe(201);
  const botEdit = await restPost(bot, `/wp/v2/posts/${staffNotice.body.id}`, { content: paragraph(`봇수정-${RUN}`) });
  expect(botEdit.status, '칼럼 봇 · 공지 수정').toBe(403);
});

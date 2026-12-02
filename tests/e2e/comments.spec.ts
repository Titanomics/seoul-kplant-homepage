/**
 * 워드프레스 기본 댓글·핑백 닫기(kplant-core src/Comments.php — 코디네이터 지시 2026-11-25).
 * 화면에 댓글 양식이 없어도 봇이 wp-comments-post.php·REST 로 이름·이메일·IP 를 보낼 수 있어 늘 닫는다.
 * 글마다 comment_status 'open' 으로 저장된 글(예전 기본값으로 만든 글)도 닫혀야 한다.
 */
import { expect, request as playwrightRequest, test } from '@playwright/test';
import { login, restDelete, restGet, restPost, type Actor } from './wp';

const RUN = Date.now().toString(36);
let admin: Actor;
let postId = 0;

test.beforeAll(async ({ baseURL }) => {
  admin = await login(baseURL!, 'admin');
  // 예전 기본값처럼 댓글·핑백을 연 채 저장한 공개 글 — 그래도 닫혀야 한다.
  const r = await restPost(admin, '/wp/v2/posts', { title: `댓글 시험 ${RUN}`, content: '본문', status: 'publish', comment_status: 'open', ping_status: 'open' });
  expect(r.status, '시험 글 만들기').toBe(201);
  postId = r.body.id;
  const edit = await restGet(admin, `/wp/v2/posts/${postId}?context=edit`);
  expect(edit.body.comment_status, '준비: 저장값 open').toBe('open');
});

test.afterAll(async () => {
  if (postId) await restDelete(admin, `/wp/v2/posts/${postId}?force=true`);
  await admin.ctx.dispose();
});

test('비로그인 wp-comments-post.php 로 이름·이메일 댓글을 보내면 403(댓글 닫힘), 저장 0건', async ({ baseURL }) => {
  const anon = await playwrightRequest.newContext({ baseURL, storageState: { cookies: [], origins: [] } });
  try {
    const res = await anon.post('/wp-comments-post.php', {
      form: { comment_post_ID: String(postId), author: '봇', email: 'bot@example.com', url: '', comment: `봇 댓글 ${RUN}`, comment_parent: '0' },
      maxRedirects: 0,
    });
    expect(res.status()).toBe(403);
    const rest = await anon.post('/wp-json/wp/v2/comments', { data: { post: postId, author_name: '봇', author_email: 'bot@example.com', content: `REST 봇 댓글 ${RUN}` } });
    expect([401, 403], `REST 익명 댓글 ${rest.status()}`).toContain(rest.status());
  } finally {
    await anon.dispose();
  }
  const comments = await restGet(admin, `/wp/v2/comments?post=${postId}&status=any&context=edit`);
  expect(comments.status).toBe(200);
  expect(comments.body, '저장된 댓글 없음').toEqual([]);
});

test('새 글은 댓글·핑백 닫힌 채 저장되고, 설정 기본값(default_comment_status·default_ping_status)도 closed', async () => {
  const r = await restPost(admin, '/wp/v2/posts', { title: `댓글 기본값 시험 ${RUN}`, content: '본문', status: 'draft' });
  expect(r.status).toBe(201);
  try {
    expect(r.body.comment_status).toBe('closed');
    expect(r.body.ping_status).toBe('closed');
  } finally {
    await restDelete(admin, `/wp/v2/posts/${r.body.id}?force=true`);
  }
  const settings = await restGet(admin, '/wp/v2/settings');
  expect(settings.status).toBe(200);
  expect(settings.body.default_comment_status).toBe('closed');
  expect(settings.body.default_ping_status).toBe('closed');
});

/**
 * Task 6 수정 7 — 승인 지문·의존성 해석기 하나·고정 페이지 작성자 파생 값 = 병원(Codex 재확인 3 의 8건 중 공개 화면·실제 관리 경로로 확인할 것).
 * 원칙: 원장 검토 기록(배지·JSON-LD reviewedBy/lastReviewed)은 원장이 승인한 내용에만 붙는다. 직원 변경은 원장 승인 없이 공개되지 않는다.
 *
 * - D·C: 직원이 작성자인 원장 승인 고정 페이지의 Rank Math 작성자 변수와 oEmbed 작성자 = 병원(공개 <title>·description·Open Graph·JSON-LD·
 *   /wp-json/oembed/1.0/embed) — 직원 프로필 변경과 무관.
 * - B: 관리자가 실제 관리 화면 이미지 편집기(admin-ajax image-editor 저장)로 같은 첨부의 파일을 바꾸면 그 첨부를 쓰는 페이지 검토 표시 없음.
 * - C1: 직원은 원장 승인 페이지가 동기화 패턴 안에서 쓰는 첨부를 REST 로 못 고친다(403) · 관리자가 고치면 그 페이지 검토 표시 없음.
 * 공개 화면은 비로그인·쿠키 없음·캐시 금지 요청(wp.ts publicView). 원장 게시 요청에 X-Kplant-Now 를 주면 검토일이 고정된다.
 */
import { expect, test } from '@playwright/test';
import { categoryId, login, paragraph, publicView, restDelete, restGet, restPost, type Actor } from './wp';

const RUN = Date.now().toString(36);
const NOW = '2026-11-17T10:00:00+09:00';
const CLINIC = '삼성아이웰소아청소년과';
/** 4×2 PNG(회전하면 2×4). */
const PNG = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAQAAAACCAIAAADwyuo0AAAAE0lEQVR4nGMQta6CIwaG+Y/hCABfugkxG8xSQgAAAABJRU5ErkJggg==', 'base64');

type Node = Record<string, any>;

let admin: Actor;
let director: Actor;
let staff: Actor;
let directorUser: { id: number; name: string };
let staffUser: { id: number; name: string; description: string };

const at = (a: Actor, now: string): Actor => ({ ...a, headers: { ...a.headers, 'X-Kplant-Now': now } });

async function me(a: Actor): Promise<{ id: number; name: string; description: string }> {
  const r = await restGet(a, '/wp/v2/users/me?context=edit');
  expect(r.status).toBe(200);
  return { id: r.body.id as number, name: r.body.name as string, description: (r.body.description ?? '') as string };
}

/** 원장이 초안을 만들고 게시(검토일 = NOW). */
async function directorPage(label: string, content: string, meta: Record<string, unknown> = {}, author?: number) {
  const created = await restPost(director, '/wp/v2/pages', {
    title: `T7 ${label} ${RUN}`,
    slug: `t7-${label}-${RUN}`.toLowerCase(),
    status: 'draft',
    content: `<!-- wp:kplant/review-badge /-->\n\n${content}`,
    meta: { kplant_data_asof: '2026-11-01', ...meta },
    ...(author ? { author } : {}),
  });
  expect(created.status, `원장 · 초안 ${JSON.stringify(created.body?.message ?? '')}`).toBe(201);
  const published = await restPost(at(director, NOW), `/wp/v2/pages/${created.body.id}`, { status: 'publish' });
  expect(published.status, '원장 · 게시').toBe(200);
  expect(published.body.kplant_review, '원장 게시 — 편집 패널 검토 값').toEqual({ by: directorUser.id, name: directorUser.name, at: '2026-11-17' });
  return { id: published.body.id as number, link: published.body.link as string };
}

function graphOf(jsonLd: string): Node[] {
  return jsonLd
    .split('\n')
    .filter(Boolean)
    .flatMap((s) => {
      const b = JSON.parse(s);
      return Array.isArray(b['@graph']) ? b['@graph'] : [b];
    });
}

function medicalPage(jsonLd: string): Node {
  const found = graphOf(jsonLd).filter((n) => [].concat(n['@type'] ?? []).includes('MedicalWebPage' as never));
  expect(found.length, 'MedicalWebPage 1개').toBe(1);
  return found[0];
}

function badge(html: string): string | null {
  const m = html.match(/<p\b[^>]*class="[^"]*\bkplant-review-badge\b[^"]*"[^>]*>([\s\S]*?)<\/p>/);
  return m ? m[1].replace(/<[^>]+>/g, '').trim() : null;
}

async function expectReviewed(baseURL: string, link: string, label: string) {
  const v = await publicView(baseURL, link);
  expect(v.status, `${label} · 공개`).toBe(200);
  expect(badge(v.html), `${label} · 검토 배지`).toBe(`의학적 검토: ${directorUser.name} · 기준일 2026.11.01`);
  const page = medicalPage(v.jsonLd);
  expect([page.reviewedBy, page.lastReviewed], `${label} · JSON-LD 검토`).toEqual([{ '@type': 'Person', name: directorUser.name }, '2026-11-17']);
  return v;
}

async function expectNotReviewed(baseURL: string, x: { id: number; link: string }, label: string) {
  const v = await publicView(baseURL, x.link);
  expect(v.status, `${label} · 공개(게시 그대로)`).toBe(200);
  expect(badge(v.html), `${label} · 검토 배지 없음`).toBeNull();
  const page = medicalPage(v.jsonLd);
  expect([page.reviewedBy, page.lastReviewed], `${label} · JSON-LD reviewedBy·lastReviewed 없음`).toEqual([undefined, undefined]);
  const meta = (await restGet(admin, `/wp/v2/pages/${x.id}?context=edit`)).body.meta;
  expect([meta.kplant_reviewed_by, meta.kplant_reviewed_at], `${label} · 검토 메타 0·''`).toEqual([0, '']);
  return v;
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

test.beforeAll(async ({ baseURL }) => {
  admin = await login(baseURL!, 'admin');
  director = await login(baseURL!, 'director1');
  staff = await login(baseURL!, 'staff1');
  directorUser = await me(director);
  staffUser = await me(staff);
});

test.afterAll(async () => {
  for (const a of [admin, director, staff]) await a?.ctx.dispose();
});

test('수정 7 D·C — 직원이 작성자인 원장 승인 고정 페이지: Rank Math 작성자 변수(%name%·%post_author%·%user_description%)·oEmbed 작성자 = 병원 → 직원이 표시 이름·소개를 바꿔도 <title>·description·og:title·og:description·JSON-LD·oEmbed 그대로, 검토 표시 그대로 / 같은 직원이 작성자인 게시판 밖 글은 바뀐 이름(대조 — Rank Math 그대로) · 같은 직원의 공지는 병원 명의라 병원 이름(Task 8 수정 1 F2)', async ({ baseURL }) => {
  test.setTimeout(300_000);
  const x = await directorPage('d', paragraph(`T7 D 본문 ${RUN}`), { rank_math_title: 'T7 승인 제목 %name%', rank_math_description: 'T7 승인 설명 %post_author% %user_description%' }, staffUser.id);
  const notices = await categoryId(admin, 'notices');
  const notice = await restPost(staff, '/wp/v2/posts', { title: `T7 공지 ${RUN}`, status: 'publish', categories: [notices], content: paragraph('공지 본문') });
  expect(notice.status, '직원 공지 게시').toBe(201);
  expect((await restPost(staff, '/rankmath/v1/updateMeta', { objectType: 'post', objectID: notice.body.id, meta: { rank_math_title: 'T7 공지 %name%' } })).status, '직원 공지 Rank Math 제목').toBe(200);
  // 대조 글(Task 8 수정 1 F2 — 공지 작성자 계열 = 병원 뒤): 게시판 카테고리(공지·칼럼) 밖의 글은 Rank Math 그대로 → 관리자가 staff1 을 작성자로 게시한
  // 미분류 글(직원은 미분류 글 게시 불가 — approval.spec)로 "프로필 변경이 실제로 반영됐다"를 확인한다(schema.spec 수정 6 ① 대조와 같은 방식).
  const plain = await restPost(admin, '/wp/v2/posts', { title: `T7 대조 글 ${RUN}`, status: 'publish', author: staffUser.id, content: paragraph('대조 글 본문') });
  expect(plain.status, `관리자 · staff1 작성자 미분류 글 게시 ${JSON.stringify(plain.body?.message ?? '')}`).toBe(201);
  expect((await restPost(admin, '/rankmath/v1/updateMeta', { objectType: 'post', objectID: plain.body.id, meta: { rank_math_title: 'T7 대조 %name%' } })).status, '대조 글 Rank Math 제목').toBe(200);
  const oembed = async () => {
    const r = await restGet(admin, `/oembed/1.0/embed?url=${encodeURIComponent(x.link)}`);
    expect(r.status, 'oEmbed').toBe(200);
    return [r.body.author_name, r.body.author_url];
  };
  const NEW = `UNREVIEWED7 직원 ${RUN}`;
  try {
    const v0 = await expectReviewed(baseURL!, x.link, '시작');
    expect(v0.title, '시작 — <title> 작성자 변수 = 병원').toContain(`T7 승인 제목 ${CLINIC}`);
    expect(v0.ogTitle, '시작 — og:title').toContain(`T7 승인 제목 ${CLINIC}`);
    expect(v0.description, '시작 — description').toContain(`T7 승인 설명 ${CLINIC}`);
    expect([v0.title, v0.description], '시작 — 직원 표시 이름 없음').not.toContain(`T7 승인 제목 ${staffUser.name}`);
    expect(await oembed(), '시작 — oEmbed 작성자 = 병원').toEqual([CLINIC, `${baseURL}/`]);

    const r = await restPost(staff, '/wp/v2/users/me', { name: NEW, description: `UNREVIEWED7 소개 ${RUN}` });
    expect(r.status, '직원 표시 이름·소개 변경').toBe(200);

    const c = await publicView(baseURL!, plain.body.link as string);
    expect(c.title, '대조 — 게시판 밖 글은 바뀐 이름(Rank Math 그대로)').toContain(`T7 대조 ${NEW}`);
    const n = await publicView(baseURL!, notice.body.link as string);
    expect(n.title, '공지(병원 명의 — Task 8 수정 1 F2) — 작성자 변수 = 병원 이름').toContain(`T7 공지 ${CLINIC}`);
    expect(n.html.includes('UNREVIEWED7'), '공지 — 공개 HTML 에 바뀐 프로필 값 없음').toBe(false);

    const v1 = await expectReviewed(baseURL!, x.link, '직원 프로필 변경 뒤');
    expect([v1.title, v1.description, v1.ogTitle, v1.ogDescription, v1.twitterDescription], '<title>·description·og·twitter 그대로').toEqual([v0.title, v0.description, v0.ogTitle, v0.ogDescription, v0.twitterDescription]);
    expect(v1.jsonLd, 'JSON-LD 그대로').toBe(v0.jsonLd);
    expect(v1.html.includes('UNREVIEWED7'), '공개 HTML 에 바뀐 프로필 값 없음').toBe(false);
    expect(await oembed(), '직원 프로필 변경 뒤 — oEmbed 작성자 = 병원').toEqual([CLINIC, `${baseURL}/`]);
  } finally {
    await restPost(staff, '/wp/v2/users/me', { name: staffUser.name, description: staffUser.description });
    await restDelete(admin, `/wp/v2/posts/${plain.body.id}?force=true`);
  }
});

test('수정 7 B — 관리자가 원장 승인 페이지가 쓰는 첨부를 관리 화면 이미지 편집기로 회전 저장(admin-ajax image-editor)하면 같은 첨부 ID 의 파일이 바뀌고(4×2 → 2×4) 그 페이지 검토 배지·reviewedBy·lastReviewed 없음, 메타 0·빈 값, 게시 그대로 / 그 전에 직원은 그 첨부를 못 고친다(403)', async ({ baseURL }) => {
  test.setTimeout(300_000);
  const img = await upload(admin, `t7-b-${RUN}`);
  const x = await directorPage('b', `<!-- wp:image {"id":${img.id}} -->\n<figure class="wp-block-image"><img src="${img.url}" alt="원장 확인 대체 글" class="wp-image-${img.id}"/></figure>\n<!-- /wp:image -->`);
  await expectReviewed(baseURL!, x.link, '시작');
  expect((await restPost(staff, `/wp/v2/media/${img.id}`, { alt_text: `UNREVIEWED ${RUN}` })).status, '직원 · 쓰이는 첨부 대체 글').toBe(403);

  const editor = await admin.ctx.get(`/wp-admin/post.php?post=${img.id}&action=edit&image-editor`);
  const html = await editor.text();
  const nonce = html.match(new RegExp(`id="imgedit-nonce-${img.id}" value="([^"]+)"`))?.[1] ?? html.match(new RegExp(`imageEdit\\.open\\(\\s*${img.id},\\s*["']([^"']+)`))?.[1];
  expect(nonce, `관리자 · 이미지 편집기 nonce(편집 화면 ${editor.status()})`).toBeTruthy();
  const saved = await admin.ctx.post('/wp-admin/admin-ajax.php', {
    form: { action: 'image-editor', postid: String(img.id), do: 'save', _ajax_nonce: nonce!, history: JSON.stringify([{ r: 90 }]), target: 'all', context: 'edit-attachment' },
  });
  const body = await saved.text();
  expect(saved.status(), `관리자 · 회전 저장 ${body.slice(0, 300)}`).toBe(200);
  expect(body, '회전 저장 성공').toContain('"success":true');
  const media = (await restGet(admin, `/wp/v2/media/${img.id}?context=edit`)).body;
  expect([media.media_details.width, media.media_details.height], '같은 첨부 ID — 2×4').toEqual([2, 4]);
  expect(media.source_url, '파일 주소가 바뀌었다').not.toBe(img.url);

  await expectNotReviewed(baseURL!, x, '관리자 이미지 편집 뒤');
});

test('수정 7 C1 — 직원은 원장 승인 페이지가 동기화 패턴 안(FAQ 질문 이미지 — 수정 9 전 gallery 짧은 코드)에서 쓰는 첨부의 대체 글·캡션을 REST 로 못 고친다(403, 그대로) / 관리자가 고치면 공개 대체 글은 새 값이고 그 페이지 검토 배지·reviewedBy 없음·메타 0·빈 값, 게시 그대로', async ({ baseURL }) => {
  test.setTimeout(300_000);
  const img = await upload(staff, `t7-c1-${RUN}`);
  const pattern = await restPost(director, '/wp/v2/blocks', { title: `T7 패턴 ${RUN}`, status: 'publish', content: faqImage(img.id) });
  expect(pattern.status, '원장 · 패턴').toBe(201);
  const x = await directorPage('c1', `<!-- wp:block {"ref": ${pattern.body.id}} /-->`);
  await expectReviewed(baseURL!, x.link, '시작');

  const r = await restPost(staff, `/wp/v2/media/${img.id}`, { alt_text: `UNREVIEWED alt ${RUN}`, caption: `UNREVIEWED caption ${RUN}` });
  expect(r.status, '직원 · 패턴 안 첨부 대체 글·캡션').toBe(403);
  const v = await expectReviewed(baseURL!, x.link, '직원 시도 뒤');
  expect(v.html.includes('UNREVIEWED'), '공개 HTML 그대로').toBe(false);

  const a = await restPost(at(admin, '2026-11-20T10:00:00+09:00'), `/wp/v2/media/${img.id}`, { alt_text: `관리자 대체 글 ${RUN}`, caption: `관리자 캡션 ${RUN}` });
  expect(a.status, '관리자 · 패턴 안 첨부 대체 글·캡션').toBe(200);
  const after = await expectNotReviewed(baseURL!, x, '관리자 대체 글·캡션 뒤');
  expect(imgAlts(after.html, img.id), 'FAQ 질문 이미지 DOM alt = 새 값(wp_get_attachment_image 가 첨부 대체 글을 그때그때 읽는다 — 수정 9 전 gallery 와 같음)').toEqual([`관리자 대체 글 ${RUN}`]);
});

/** 공개 HTML 에서 그 첨부(wp-image-{id} 클래스, 또는 그 첨부 파일 이름 t7-…/t8-…-{RUN} — FAQ 질문 이미지·옛 gallery 는 wp-image 클래스가 없다)를 그린 img 의 alt 목록. */
function imgAlts(html: string, id: number): (string | null)[] {
  const tags = [...html.matchAll(/<img\b[^>]*>/g)].map((m) => m[0]).filter((t) => new RegExp(`\\bwp-image-${id}\\b|[?&]attachment_id=${id}\\b|/t[78]-[^"]*-${RUN}`).test(t));
  return tags.map((t) => t.match(/\balt="([^"]*)"/)?.[1] ?? null);
}

/**
 * 첨부 id 를 공개 출력 때 그때그때 읽는 블록 — Rank Math FAQ 질문 이미지(questions[].imageID → wp_get_attachment_image: 첨부 대체 글을 다시 읽는다).
 * 수정 9 결정 1(짧은 코드 허용 목록 비움) 전에는 [gallery ids] 짧은 코드였다 — 짧은 코드가 든 본문은 이제 검토 불가라, 같은 뜻(원장 승인 페이지가 쓰는 첨부 →
 * 직원 403 · 관리자 변경은 공개되고 검토 표시가 빠짐)을 지키려고 허용 목록 안 블록으로 바꿨다(수정 9 결정 2 — FAQ imageID 는 첨부 의존성).
 */
function faqImage(id: number): string {
  return `<!-- wp:rank-math/faq-block ${JSON.stringify({ questions: [{ id: `faq-att-${id}`, title: '원장 확인 질문', content: '원장 확인 답', visible: true, imageID: id }] })} /-->`;
}

test('수정 7 — 본문 이미지 블록(wp:image, 그 첨부 id)의 공개 DOM img alt: 직원이 첨부 대체 글을 바꾸려 하면 403 → alt·검토 그대로 / 관리자가 바꾸면 200 → 검토 배지·reviewedBy 없음·메타 0·빈 값, 게시 그대로. 이미지 블록 alt 는 원장이 승인한 본문(블록 HTML)의 값 그대로 그려진다(wp-includes/blocks/image.php:195 — 첨부 대체 글을 다시 읽지 않음)', async ({ baseURL }) => {
  test.setTimeout(300_000);
  const img = await upload(staff, `t7-alt-${RUN}`);
  const approvedAlt = `원장 확인 대체 글 7 ${RUN}`;
  expect((await restPost(staff, `/wp/v2/media/${img.id}`, { alt_text: approvedAlt })).status, '쓰이기 전 — 올린 직원이 대체 글').toBe(200);
  const x = await directorPage('alt', `<!-- wp:image {"id":${img.id},"sizeSlug":"full"} -->\n<figure class="wp-block-image size-full"><img src="${img.url}" alt="${approvedAlt}" class="wp-image-${img.id}"/></figure>\n<!-- /wp:image -->`);
  const v0 = await expectReviewed(baseURL!, x.link, '시작');
  expect(imgAlts(v0.html, img.id), '시작 — 본문 이미지 DOM alt').toEqual([approvedAlt]);

  expect((await restPost(staff, `/wp/v2/media/${img.id}`, { alt_text: `UNREVIEWED 직원 대체 글 ${RUN}` })).status, '직원 · 쓰이는 첨부 대체 글').toBe(403);
  const v1 = await expectReviewed(baseURL!, x.link, '직원 시도 뒤');
  expect(imgAlts(v1.html, img.id), '직원 시도 뒤 — DOM alt 그대로').toEqual([approvedAlt]);
  expect((await restGet(admin, `/wp/v2/media/${img.id}?context=edit`)).body.alt_text, '첨부 대체 글 그대로').toBe(approvedAlt);

  const a = await restPost(at(admin, '2026-11-20T10:00:00+09:00'), `/wp/v2/media/${img.id}`, { alt_text: `관리자 대체 글 7 ${RUN}` });
  expect(a.status, '관리자 · 쓰이는 첨부 대체 글').toBe(200);
  const v2 = await expectNotReviewed(baseURL!, x, '관리자 대체 글 뒤');
  expect(imgAlts(v2.html, img.id), '관리자 변경 뒤 — 이미지 블록 DOM alt 는 승인된 본문 값(블록 HTML) 그대로').toEqual([approvedAlt]);
});

/** 원장이 만든 $n 단계 중첩 동기화 패턴(가장 안쪽 $inner) — 가장 바깥 패턴 ID. */
async function chain(n: number, inner: string): Promise<number> {
  let content = inner;
  let id = 0;
  for (let i = 0; i < n; i++) {
    const b = await restPost(director, '/wp/v2/blocks', { title: `T8 deep ${i} ${RUN}`, status: 'publish', content });
    expect(b.status, `원장 · 패턴 ${i}`).toBe(201);
    id = b.body.id as number;
    content = `<!-- wp:block {"ref": ${id}} /-->`;
  }
  return id;
}

test('수정 8 F1 — Codex deep-http 재현: 직원이 올린 첨부를 12단계 중첩 동기화 패턴 안 FAQ 질문 이미지(수정 9 전 [gallery])로 쓰는 페이지를 원장이 게시 → 직원 REST 대체 글 변경 403(공개 대체 글·검토 그대로) / 관리자가 바꾸면 공개 대체 글은 새 값이고 검토 배지·reviewedBy·lastReviewed 없음·메타 0·빈 값', async ({ baseURL }) => {
  test.setTimeout(300_000);
  const img = await upload(staff, `t8-deep-${RUN}`);
  expect((await restPost(staff, `/wp/v2/media/${img.id}`, { alt_text: `QA4_DEEP_HTTP_OLD ${RUN}` })).status, '쓰이기 전 — 올린 직원이 대체 글').toBe(200);
  const outer = await chain(12, faqImage(img.id));
  const x = await directorPage('deep', `<!-- wp:block {"ref": ${outer}} /-->`);
  const v0 = await expectReviewed(baseURL!, x.link, '시작');
  expect(imgAlts(v0.html, img.id), '시작 — 12단계 안 FAQ 질문 이미지 대체 글이 공개 화면에 그려진다').toEqual([`QA4_DEEP_HTTP_OLD ${RUN}`]);

  const s = await restPost(staff, `/wp/v2/media/${img.id}`, { alt_text: `QA4_DEEP_HTTP_STAFF_CHANGED ${RUN}`, caption: `QA4_DEEP_HTTP_STAFF_CHANGED ${RUN}` });
  expect(s.status, '직원 · 12단계 패턴 안 첨부 대체 글·캡션').toBe(403);
  const v1 = await expectReviewed(baseURL!, x.link, '직원 시도 뒤');
  expect(v1.html.includes('QA4_DEEP_HTTP_STAFF_CHANGED'), '공개 대체 글 그대로').toBe(false);

  const a = await restPost(at(admin, '2026-11-20T10:00:00+09:00'), `/wp/v2/media/${img.id}`, { alt_text: `관리자 대체 글 8 ${RUN}` });
  expect(a.status, '관리자 · 12단계 패턴 안 첨부 대체 글').toBe(200);
  const v2 = await expectNotReviewed(baseURL!, x, '관리자 대체 글 뒤');
  expect(imgAlts(v2.html, img.id), '공개 대체 글은 새 값').toEqual([`관리자 대체 글 8 ${RUN}`]);
});

test('수정 8 결정 3 — 페이지 전용 SEO 제목이 빈 원장 승인 페이지: 관리자가 사이트 이름(blogname)을 바꾸면 공개 <title> 이 바뀌고(전역 템플릿 %title% %sep% %sitename%) 검토 배지·reviewedBy 없음·메타 0·빈 값 / 전용 제목·설명이 있는 페이지는 <title> 도 검토도 그대로', async ({ baseURL }) => {
  test.setTimeout(300_000);
  const before = (await restGet(admin, '/wp/v2/settings')).body.title as string;
  const empty = await directorPage('seo-global', paragraph(`T8 전역 제목 ${RUN}`));
  const own = await directorPage('seo-own', paragraph(`T8 전용 제목 ${RUN}`), { rank_math_title: `원장 확인 SEO 제목 ${RUN}`, rank_math_description: `원장 확인 SEO 설명 ${RUN}` });
  const v0 = await expectReviewed(baseURL!, empty.link, '시작 · 전용 제목 없음');
  expect(v0.title, '시작 — <title> 에 사이트 이름').toContain(before);
  const changed = `T8 관리자 사이트 이름 ${RUN}`;
  try {
    const s = await restPost(admin, '/wp/v2/settings', { title: changed });
    expect(s.status, '관리자 · 사이트 이름').toBe(200);
    const v1 = await expectNotReviewed(baseURL!, empty, '사이트 이름 변경 뒤 · 전용 제목 없음');
    expect(v1.title, '공개 <title> 에 새 사이트 이름').toContain(changed);
    const v2 = await expectReviewed(baseURL!, own.link, '사이트 이름 변경 뒤 · 전용 제목·설명 있음');
    expect(v2.title, '전용 제목 <title> 그대로').toBe(`원장 확인 SEO 제목 ${RUN}`);
  } finally {
    expect((await restPost(admin, '/wp/v2/settings', { title: before })).status, '사이트 이름 되돌림').toBe(200);
  }
});

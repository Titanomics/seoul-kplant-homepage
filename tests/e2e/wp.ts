/**
 * e2e 공용 도우미(워드프레스 로그인·REST·비로그인 공개 화면). 시험 파일이 아니다(.spec 아님).
 * 시험 계정(dev/blueprint.json, 로컬 전용): admin · staff1 · director1 · columnbot · seedbot — 비밀번호 모두 'password'.
 */
import { expect, request as playwrightRequest, type APIRequestContext, type Page } from '@playwright/test';

export const LOCAL_PASSWORD = 'password';

export interface Actor {
  login: string;
  ctx: APIRequestContext;
  headers: Record<string, string>;
}

export interface Res {
  status: number;
  body: any;
}

export async function login(baseURL: string, user: string, pass = LOCAL_PASSWORD): Promise<Actor> {
  const ctx = await playwrightRequest.newContext({ baseURL });
  await ctx.get('/wp-login.php'); // 시험 쿠키
  const res = await ctx.post('/wp-login.php', { form: { log: user, pwd: pass, testcookie: '1' }, maxRedirects: 0 });
  expect(res.status(), `${user} 로그인`).toBe(302);
  // 관리 요청이 다른 화면으로 돌려지는 경우(플러그인 활성화 직후 안내 등)에도 nonce 를 다시 받는다.
  let nonce = '';
  for (let attempt = 0; attempt < 3 && !/^[0-9a-f]{10}$/.test(nonce); attempt++) {
    const r = await ctx.get('/wp-admin/admin-ajax.php?action=rest-nonce', { maxRedirects: 0 });
    nonce = r.status() === 200 ? (await r.text()).trim() : '';
  }
  expect(nonce, `${user} REST nonce`).toMatch(/^[0-9a-f]{10}$/);
  return { login: user, ctx, headers: { 'X-WP-Nonce': nonce } };
}

async function toRes(res: { status(): number; text(): Promise<string> }): Promise<Res> {
  const text = await res.text();
  try {
    return { status: res.status(), body: JSON.parse(text) };
  } catch {
    return { status: res.status(), body: text.slice(0, 500) };
  }
}

export async function restGet(a: Actor, path: string): Promise<Res> {
  return toRes(await a.ctx.get(`/wp-json${path}`, { headers: a.headers }));
}

export async function restPost(a: Actor, path: string, data: unknown): Promise<Res> {
  return toRes(await a.ctx.post(`/wp-json${path}`, { headers: a.headers, data }));
}

export async function restDelete(a: Actor, path: string): Promise<Res> {
  return toRes(await a.ctx.delete(`/wp-json${path}`, { headers: a.headers }));
}

/** 관리 화면 링크에 들어가는 nonce(시험 도우미 dev/mu-plugins/kplant-compat-gate.php 가 로그인한 본인 세션으로 발급). */
export async function adminNonce(a: Actor, action: string): Promise<string> {
  const r = await restPost(a, '/kplant-compat/v1/nonce', { action });
  expect(r.status, `nonce ${action}`).toBe(200);
  return r.body.nonce as string;
}

export function paragraph(text: string): string {
  return `<!-- wp:paragraph -->\n<p>${text}</p>\n<!-- /wp:paragraph -->`;
}

function decodeEntities(s: string): string {
  return s
    .replace(/&quot;/g, '"')
    .replace(/&#0?39;/g, "'")
    .replace(/&lt;/g, '<')
    .replace(/&gt;/g, '>')
    .replace(/&amp;/g, '&');
}

function metaTags(html: string): Record<string, string>[] {
  return [...html.matchAll(/<meta\b[^>]*>/gi)].map((m) =>
    Object.fromEntries([...m[0].matchAll(/([\w:-]+)\s*=\s*"([^"]*)"/g)].map((a) => [a[1].toLowerCase(), decodeEntities(a[2])])),
  );
}

export interface PublicView {
  status: number;
  html: string;
  title: string | null;
  description: string | null;
  ogTitle: string | null;
  ogDescription: string | null;
  twitterDescription: string | null;
  jsonLd: string;
}

/**
 * 비로그인 공개 화면 — 쿠키 없는 새 요청 + 캐시 금지 헤더 + 매번 다른 쿼리(중간 캐시를 거치지 않게).
 * 반환: 상태·<title>·메타 태그(description·og·twitter)·JSON-LD 전체(문자열로 이어 붙임)·HTML 원문.
 */
export async function publicView(baseURL: string, link: string): Promise<PublicView> {
  const ctx = await playwrightRequest.newContext({ baseURL, storageState: { cookies: [], origins: [] } });
  try {
    const url = new URL(link);
    url.searchParams.set('kplant_nc', `${Date.now()}${Math.random().toString(36).slice(2)}`);
    const res = await ctx.get(url.toString(), {
      headers: { 'Cache-Control': 'no-cache, no-store', Pragma: 'no-cache' },
      maxRedirects: 0,
    });
    const html = await res.text();
    const metas = metaTags(html);
    const meta = (attr: string, value: string) => metas.find((m) => m[attr] === value)?.content ?? null;
    const titleMatch = html.match(/<title[^>]*>([\s\S]*?)<\/title>/i);
    const jsonLd = [...html.matchAll(/<script[^>]*type="application\/ld\+json"[^>]*>([\s\S]*?)<\/script>/gi)]
      .map((m) => JSON.stringify(JSON.parse(m[1])))
      .join('\n');
    return {
      status: res.status(),
      html,
      title: titleMatch ? decodeEntities(titleMatch[1].trim()) : null,
      description: meta('name', 'description'),
      ogTitle: meta('property', 'og:title'),
      ogDescription: meta('property', 'og:description'),
      twitterDescription: meta('name', 'twitter:description'),
      jsonLd,
    };
  } finally {
    await ctx.dispose();
  }
}

/** 카테고리 slug → id(관리자 REST). */
export async function categoryId(a: Actor, slug: string): Promise<number> {
  const r = await restGet(a, `/wp/v2/categories?slug=${slug}`);
  expect(r.status, `카테고리 ${slug} 조회`).toBe(200);
  expect(r.body.length, `카테고리 ${slug} 존재`).toBe(1);
  return r.body[0].id as number;
}

/**
 * 처음 연 계정의 "Welcome to the editor" 안내 창(모달)이 캔버스·사이드바를 가린다 — 계정 설정에서 끄고, 떠 있으면 닫는다(templates·schema 공용).
 * 안내 창은 블록이 다 들어온 뒤 늦게 뜰 수 있다 — 2026-11-25 CI 45575057818(templates F6: 모달 바탕이 FAQ 클릭을 30초 가림),
 * 2026-11-26 CI 45732383333(schema "의학 정보" 패널: 안내 창이 떠 패널 글자가 보이지 않음). 잠깐 기다려 보고, 떠 있으면 Escape 로 닫는다(모달 바탕까지 사라질 때까지).
 * 그 3초보다 더 늦게 뜨는 경우(2026-11-26 CI 45772293741 — schema "의학 정보" 패널: 기다림이 끝난 뒤 안내 창이 떠 timeout 없는 fill 이 300초 막힘)를 위해
 * 페이지마다 한 번 locator handler 를 건다 — 동작·자동 대기 검사 직전에 안내 창이 보이면 그때 닫는다(Playwright addLocatorHandler).
 */
const guideHandled = new WeakSet<Page>();

export async function closeWelcomeGuide(page: Page) {
  if (!guideHandled.has(page)) {
    guideHandled.add(page);
    // Escape 만 쓴다 — 닫히는 중(애니메이션)인 창의 Close 단추를 누르면 "not stable → detached" 로 동작이 꼬인다(로컬 실측 2026-11-26).
    await page.addLocatorHandler(page.locator('.edit-post-welcome-guide, .components-guide').first(), async (guide) => {
      for (let i = 0; i < 3 && (await guide.isVisible()); i++) {
        await page.keyboard.press('Escape');
        await guide.waitFor({ state: 'hidden', timeout: 5_000 }).catch(() => undefined);
      }
    });
  }
  await page.evaluate(() => (window as any).wp.data.dispatch('core/preferences').set('core/edit-post', 'welcomeGuide', false));
  const modal = page.locator('.edit-post-welcome-guide, .components-guide, .components-modal__screen-overlay');
  await modal.first().waitFor({ state: 'attached', timeout: 3_000 }).catch(() => undefined);
  for (let i = 0; i < 3 && (await modal.count()) > 0; i++) {
    await page.keyboard.press('Escape');
    await modal.first().waitFor({ state: 'detached', timeout: 5_000 }).catch(() => undefined);
  }
  await expect(modal).toHaveCount(0, { timeout: 10_000 });
}

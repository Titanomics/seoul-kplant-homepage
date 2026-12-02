/**
 * Task 7 수정 2 — 홈 첫 문장 병원 정의 + 홈 FAQ(대표 결정 2026-11-13, 코디네이터 Ruling A·B).
 *
 * A. 히어로 H1 바로 다음(자바스크립트 없이 HTML 글자) = "{병원 이름}는 {시·도} {시·군·구} {읍·면·동}에 있는 치과입니다."
 *    이름·주소는 config/clinic.php 값(시험도 그 파일을 읽어 기대 문장을 만든다 — 하드코딩 확인). 홈 meta description 첫머리도 같은 문장(≤ 160자).
 * B. 홈 FAQ 4~6개(Rank Math FAQ 블록 + 수정 1 아코디언) — 오시는 길 바로 앞. 홈 ld+json 은 1개 그대로, 그 @graph 에 FAQPage.
 *    화면 문답 = FAQPage 문답(글자 동일 — compat-gate.spec.ts 와 같은 비교). 답 끝 링크는 목적지가 공개일 때만(공개 목적지 규칙과 같은 판정).
 *
 * 시험이 기대는 페이지는 시험이 스스로 맞춘다(ensurePage). 상태를 바꾼 페이지는 끝에 되돌린다.
 */
import { readFileSync } from 'node:fs';
import { expect, test, type Browser, type Page } from '@playwright/test';
import { login, publicView, restGet, restPost, type Actor } from './wp';

const SITEMAP = JSON.parse(readFileSync(new URL('../../content/sitemap.json', import.meta.url), 'utf8')) as {
  pages: { path: string; title: string; parent: string | null; kind: string; menu_order: number }[];
};

/** FAQ 답 링크 목적지(코디네이터 Ruling B — 원문 주제와 맞는 공개 페이지). */
// 수정 1차(2026-11-19): 호흡기 신속검사 페이지 삭제(병원 의견) → 독감·코로나 FAQ 는 검사 안내로.
const FAQ_TARGETS = ['guide/hours', 'kids/dental-trauma', 'ortho/catch-up-vaccination', 'ortho/infant-checkup', 'guide/tests'];

test.describe.configure({ timeout: 300_000 });

/** config/clinic.php 의 문자열 값(키 => '값'). */
function clinicConfig(): Record<string, string> {
  const php = readFileSync(new URL('../../wp-content/plugins/kplant-core/config/clinic.php', import.meta.url), 'utf8');
  return Object.fromEntries([...php.matchAll(/'(\w+)'\s*=>\s*'([^']*)'/g)].map((m) => [m[1], m[2]]));
}

/** 기대 정의 문장 — 이름의 끝 글자 받침으로 은/는, 읍·면·동 = 도로명 주소 첫 낱말(읍·면·동으로 끝날 때). */
function expectedDefinition(): string {
  const c = clinicConfig();
  const code = c.name.charCodeAt(c.name.length - 1) - 0xac00;
  const topic = code >= 0 && code <= 11171 && code % 28 !== 0 ? '은' : '는';
  const town = /^\S+[읍면동]$/.test(c.street.split(' ')[0]) ? ` ${c.street.split(' ')[0]}` : '';
  return `${c.name}${topic} ${c.region} ${c.locality}${town}에 있는 치과입니다.`;
}

async function ensurePage(admin: Actor, path: string, status = 'publish'): Promise<{ id: number; status: string }> {
  const found = await restGet(admin, `/kplant/v1/pages/by-path?path=${encodeURIComponent(path)}`);
  if (found.status === 200) {
    const before = found.body.status as string;
    if (before !== status) expect((await restPost(admin, `/wp/v2/pages/${found.body.id}`, { status })).status, `${path} 상태`).toBe(200);
    return { id: found.body.id as number, status: before };
  }
  expect(found.status, `${path} 조회`).toBe(404);
  const slash = path.lastIndexOf('/');
  const parent = slash > 0 ? (await ensurePage(admin, path.slice(0, slash))).id : 0;
  const entry = SITEMAP.pages.find((p) => p.path === path);
  const r = await restPost(admin, '/wp/v2/pages', { title: entry?.title ?? path, slug: path.slice(slash + 1), parent, status, menu_order: entry?.menu_order ?? 0 });
  expect(r.status, `${path} 만들기`).toBe(201);
  return { id: r.body.id as number, status };
}

let admin: Actor;
test.beforeAll(async ({ baseURL }, testInfo) => {
  testInfo.setTimeout(600_000);
  admin = await login(baseURL!, 'admin');
  for (const p of FAQ_TARGETS) await ensurePage(admin, p);
});

async function open(browser: Browser, baseURL: string, width: number, javaScriptEnabled = true): Promise<Page> {
  const ctx = await browser.newContext({ baseURL, viewport: { width, height: 900 }, javaScriptEnabled, storageState: { cookies: [], origins: [] } });
  return ctx.newPage();
}

/** JSON-LD 의 HTML 을 글자로(compat-gate.spec.ts 와 같은 환산): 줄바꿈·문단 태그 → 공백, 나머지 태그 제거, 공백 정리. */
function htmlToText(html: string): string {
  return html
    .replace(/<br\s*\/?>/gi, ' ')
    .replace(/<\/?(?:p|li|ul|ol|h[1-6])[^>]*>/gi, ' ')
    .replace(/<[^>]+>/g, '')
    .replace(/&nbsp;/g, ' ')
    .replace(/&amp;/g, '&')
    .replace(/&lt;/g, '<')
    .replace(/&gt;/g, '>')
    .replace(/&quot;/g, '"')
    .replace(/&#0?39;/g, "'")
    .replace(/\s+/g, ' ')
    .trim();
}
const squash = (s: string) => s.replace(/\s+/g, ' ').trim();

type Faq = { id: string; open: boolean; question: string; answer: string; links: string[] };

/** 홈 FAQ — 화면(모두 펼친 뒤 innerText)·처음 열림 상태·답 안 링크. */
async function screenFaq(page: Page): Promise<Faq[]> {
  const items = page.locator('.kplant-home-faq details');
  const opened = await items.evaluateAll((ds) => ds.map((d) => (d as HTMLDetailsElement).open));
  await items.evaluateAll((ds) => ds.forEach((d) => ((d as HTMLDetailsElement).open = true)));
  const rest = await items.evaluateAll((ds) =>
    ds.map((d) => ({
      id: d.id,
      question: (d.querySelector('.rank-math-question') as HTMLElement | null)?.innerText ?? '',
      answer: (d.querySelector('.rank-math-answer') as HTMLElement | null)?.innerText ?? '',
      links: [...d.querySelectorAll('.rank-math-answer a')].map((a) => (a as HTMLAnchorElement).href),
    })),
  );
  return rest.map((r, i) => ({ ...r, open: opened[i] }));
}

/** 홈 ld+json 의 FAQPage 노드(들). */
function faqNodes(jsonLd: string): any[] {
  const graph = (JSON.parse(jsonLd.split('\n')[0])['@graph'] ?? []) as any[];
  return graph.filter((n) => ([] as string[]).concat(n['@type']).includes('FAQPage'));
}

test('A 홈 첫 문장 — JS 없는 HTML 에서 H1 바로 다음이 병원 정의 문장(config/clinic.php 이름·주소), 캐치프레이즈는 그 아래 그대로, meta description 첫머리도 같은 문장(≤160자)', async ({ browser, baseURL }) => {
  const sentence = expectedDefinition();
  expect(sentence).toContain('계양구');
  expect(sentence).toMatch(/치과입니다\.$/);

  const page = await open(browser, baseURL!, 390, false);
  try {
    const res = await page.goto('/');
    expect(res?.status()).toBe(200);
    await expect(page.locator('h1')).toHaveCount(1);
    const after = await page.locator('h1').evaluate((h) => {
      const next = h.nextElementSibling;
      return { tag: next?.tagName ?? null, text: next?.textContent?.replace(/\s+/g, ' ').trim() ?? null, then: next?.nextElementSibling?.textContent?.trim() ?? null };
    });
    expect(after.tag, 'H1 다음 요소는 문단').toBe('P');
    expect(after.text, 'H1 바로 다음 문장 = 병원 정의').toBe(sentence);
    expect(after.then, '캐치프레이즈(보조 문구)는 그 아래').toBe('내 가족의 치료를 믿고 맡길 수 있는 치과가 되겠습니다');
    expect(after.text, '효능·순위·전문 같은 말 없음').not.toMatch(/전문|최고|1위|최초|유일/);
    // 수정 3(대표 결정 2026-11-14): 히어로 위 작은 글씨 줄("인천광역시 계양구 · 치과")은 정의 문장과 겹쳐 뺀다.
    const hero = await page.locator('.kplant-hero__text').evaluate((t) => ({
      first: t.firstElementChild?.tagName ?? null,
      before: t.querySelector('h1')?.previousElementSibling?.textContent?.trim() ?? null,
      eyebrow: t.querySelectorAll('.kplant-eyebrow').length,
    }));
    expect(hero, '히어로 글 첫 요소 = H1(위 작은 글씨 줄 없음)').toEqual({ first: 'H1', before: null, eyebrow: 0 });
  } finally {
    await page.context().close();
  }

  const v = await publicView(baseURL!, `${baseURL}/`);
  expect(v.html, '정의 문장이 처음 HTML 에 글자로').toContain(sentence);
  expect(v.html, '히어로 위 작은 글씨 줄 없음(처음 HTML)').not.toContain('계양구 · 치과');
  expect(v.description, 'meta description').not.toBeNull();
  expect(v.description!.startsWith(sentence), `meta description 첫머리 = 정의 문장 (${v.description})`).toBe(true);
  expect([...v.description!].length, 'meta description ≤ 160자').toBeLessThanOrEqual(160);
  expect(v.ogDescription?.startsWith(sentence), `og:description 첫머리 (${v.ogDescription})`).toBe(true);
});

test('B 홈 FAQ — details 4~6개, 첫 질문만 펼침, 오시는 길 구역 바로 앞 / ld+json 1개의 @graph 에 FAQPage, 화면 문답 = JSON-LD 글자 동일', async ({ browser, baseURL }) => {
  const page = await open(browser, baseURL!, 1440, false);
  let faq: Faq[];
  let order: { prev: string | null; faqBeforeLocation: boolean };
  try {
    await page.goto('/');
    order = await page.evaluate(() => {
      const loc = document.querySelector('.kplant-home-location');
      const faqSec = document.querySelector('.kplant-home-faq');
      return {
        prev: loc?.previousElementSibling?.className ?? null,
        faqBeforeLocation: Boolean(faqSec && loc && faqSec.compareDocumentPosition(loc) & Node.DOCUMENT_POSITION_FOLLOWING),
      };
    });
    faq = await screenFaq(page);
  } finally {
    await page.context().close();
  }
  expect(order.faqBeforeLocation, 'FAQ 가 오시는 길 앞').toBe(true);
  expect(order.prev ?? '', '오시는 길 바로 앞 구역 = FAQ').toMatch(/\bkplant-home-faq\b/);
  expect(faq.length, 'FAQ 4~6개').toBeGreaterThanOrEqual(4);
  expect(faq.length, 'FAQ 4~6개').toBeLessThanOrEqual(6);
  expect(faq.map((f) => f.open), '첫 질문만 펼침').toEqual(faq.map((_, i) => i === 0));

  const v = await publicView(baseURL!, `${baseURL}/`);
  expect((v.html.match(/application\/ld\+json/g) ?? []).length, 'ld+json 1개').toBe(1);
  const nodes = faqNodes(v.jsonLd);
  expect(nodes.length, '@graph 안 FAQPage 노드 1개').toBe(1);
  const entities = (nodes[0].mainEntity ?? []) as { name: string; url?: string; acceptedAnswer: { text: string } }[];
  expect(entities.length, '화면 문답 수 = JSON-LD 문답 수').toBe(faq.length);
  for (const [i, f] of faq.entries()) {
    expect(squash(f.question), `질문 ${i + 1} 글자 동일`).toBe(entities[i].name);
    expect(squash(f.answer), `답 ${i + 1} 글자 동일(JSON-LD HTML 태그는 글자로 환산)`).toBe(htmlToText(entities[i].acceptedAnswer.text));
    expect(entities[i].url, `질문 ${i + 1} 주소 = 홈#${f.id}`).toBe(`${baseURL}/#${f.id}`);
  }
});

test('B 홈 본문 — §4 쓰지 않는 문구·C## 근거 확인 문구 0건, FAQ 에 병원 확인 대상(예약 방식·오후 2~3시·임시공휴일) 없음', async ({ browser, baseURL }) => {
  const page = await open(browser, baseURL!, 1440, false);
  try {
    await page.goto('/');
    const main = await page.locator('main').innerText();
    await expect(page.locator('.kplant-home-faq'), 'FAQ 구역 1개').toHaveCount(1);
    const faqText = await page.locator('.kplant-home-faq').evaluate((s) => s.textContent ?? '');
    expect(faqText.length, 'FAQ 구역 있음').toBeGreaterThan(0);
    // copy-sources.md §4(쓰지 않는 문구) + content-inventory §5 C##(근거 확인 전) — 원문 표기 그대로의 핵심 낱말.
    for (const banned of [
      '365일', '5인 의사', '오전 8:00', '83배', '100% 선착순', '만6세부터', '1년에 한 번은 성장판', '식약청 인증', 'CRESCOM',
      '108종', '19종', '대학병원 수준', '암 발병 위험', '가장 적극적인 면역치료', '3명중 1명', '3명 중 1명', '6명 중 1명', '37권', '72대',
    ]) {
      expect(main, `홈 본문 "${banned}"`).not.toContain(banned);
    }
    // 손지현 원장은 대표 지시(2026-11-26)로 확정(매주 일요일 진료) — 병원 확인 대상에서 빠졌다. 홈에서는 진료시간 표 한 곳(layout.spec).
    for (const banned of ['오후 2~3시', '임시공휴일', '임시 공휴일']) {
      expect(faqText, `홈 FAQ "${banned}"`).not.toContain(banned);
    }
  } finally {
    await page.context().close();
  }
});

test('B 홈 FAQ 답 링크 — 모두 200 공개 페이지(홈 대체 아님), 목적지가 비공개가 되면 그 답의 링크만 화면·JSON-LD 양쪽에서 빠진다', async ({ browser, baseURL }) => {
  const read = async () => {
    const page = await open(browser, baseURL!, 390, false);
    try {
      await page.goto('/');
      return await screenFaq(page);
    } finally {
      await page.context().close();
    }
  };
  const faq = await read();
  const links = faq.flatMap((f) => f.links);
  expect(faq.every((f) => f.links.length <= 1), '답마다 링크 0~1개').toBe(true);
  expect(links.length, '목적지가 모두 공개 → 답마다 링크 1개').toBe(faq.length);
  for (const href of links) {
    const u = new URL(href);
    expect(u.origin, `${href} 사이트 안`).toBe(new URL(baseURL!).origin);
    expect(u.pathname, `${href} 홈 대체 아님`).not.toBe('/');
    expect((await publicView(baseURL!, href)).status, `${href} 비로그인 200`).toBe(200);
  }

  // 목적지 하나를 초안으로 → 그 답의 링크만 사라진다(답 글자는 그대로). 끝나면 되돌린다.
  // 답 하나만 가리키는 목적지를 고른다(여러 답이 같은 쪽을 가리키면 함께 빠진다).
  const paths = links.map((h) => new URL(h).pathname);
  const only = paths.find((x) => paths.filter((y) => y === x).length === 1);
  expect(only, `답 하나만 가리키는 목적지 ${JSON.stringify(paths)}`).toBeTruthy();
  const target = only!.replace(/^\/|\/$/g, '');
  const hidden = await ensurePage(admin, target, 'draft');
  try {
    const after = await read();
    expect(after.length).toBe(faq.length);
    const idx = faq.findIndex((f) => f.links.some((h) => new URL(h).pathname === `/${target}/`));
    expect(idx, `${target} 를 가리키는 답`).toBeGreaterThanOrEqual(0);
    expect(after[idx].links, '비공개 목적지 링크 없음').toEqual([]);
    expect(after.filter((_, i) => i !== idx).map((f) => f.links), '다른 답 링크 그대로').toEqual(faq.filter((_, i) => i !== idx).map((f) => f.links));
    const v = await publicView(baseURL!, `${baseURL}/`);
    const ld = faqNodes(v.jsonLd)[0]?.mainEntity ?? [];
    expect(String(ld[idx]?.acceptedAnswer?.text ?? ''), 'JSON-LD 답에도 링크 없음').not.toContain(`/${target}/`);
    expect(squash(after[idx].answer)).toBe(htmlToText(ld[idx].acceptedAnswer.text));
  } finally {
    await restPost(admin, `/wp/v2/pages/${hidden.id}`, { status: 'publish' });
  }
});

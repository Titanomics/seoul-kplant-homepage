/**
 * 크롤러 눈 검증의 판정(순수 함수 — 네트워크 없음). Task 14 Interfaces + Global Constraints.
 *
 * 쪽 하나(analyzePage): title 50~60자 경고 · description 150~160자 경고 · canonical = 자기 주소 · h1 1개 · JSON-LD 파싱 ·
 *   화면 FAQ 문답 = FAQPage 문답 · 금지 문자열 0 · img alt 속성 · 내부 링크 모으기.
 * 사이트(나머지 함수): title 고유 · robots 봇 11 · llms 200 · 없는 주소 404 · RSS 200 · 홈 /page/2/ = 홈 301 또는 404.
 * 2026-11-26: title 앞·끝 구분자만(빈 변수)·영어 쪽 번호 "Page N of M" = 실패, 홈에 rel=next·prev = 실패.
 * 판정 수준: fail(오픈 전 고쳐야 함) / warn(설계서 §8 "범위 밖은 경고" — 길이 항목).
 */

import { LEAK_TERMS, PLACEHOLDER_TERMS } from '../../ad-rules/leak';
import { adHits, SIDE_EFFECT_MIN } from '../../ad-rules/rules';
export type Level = 'fail' | 'warn';

export interface Issue {
  level: Level;
  check: string;
  url: string;
  detail: string;
}

/** robots.txt 명시 허용 봇(Global Constraints — homho 01 §5.1 + 설계서 §8). */
export const BOTS = ['GPTBot', 'OAI-SearchBot', 'ChatGPT-User', 'ClaudeBot', 'Claude-SearchBot', 'anthropic-ai', 'Google-Extended', 'PerplexityBot', 'Applebot-Extended', 'CCBot', 'Yeti'] as const;

/** 금지 문자열(Global Constraints, 검증 0건). 문서 전체(속성·스크립트·JSON-LD 포함)에서 찾는다. */
export const FORBIDDEN: readonly string[] = [...PLACEHOLDER_TERMS, ...LEAK_TERMS];

/** 화면 텍스트에 문자 그대로 나오면 안 되는 줄바꿈 태그(이스케이프되어 글자로 보이는 경우). */
const BR_TEXT = /<br\s*\/?>/i;

export const TITLE_RANGE = [50, 60] as const;
/** title 앞·끝이 구분자(빈 변수가 남긴 "- "·" |" 등). */
const TITLE_DANGLING_SEP = /^[-–—|:·•»«>]|[-–—|:·•»«>]$/;
/** Rank Math %page% 의 영어 쪽 번호. */
const TITLE_PAGE_EN = /\bPage \d+ of \d+\b/i;
export const DESCRIPTION_RANGE = [150, 160] as const;

const NAMED: Record<string, string> = {
  amp: '&', lt: '<', gt: '>', quot: '"', apos: "'", nbsp: ' ', hellip: '…', middot: '·', ndash: '–', mdash: '—',
  laquo: '«', raquo: '»', lsquo: '‘', rsquo: '’', ldquo: '“', rdquo: '”', copy: '©', reg: '®', times: '×', rarr: '→', larr: '←',
};

/** HTML 문자 참조 풀기(이름 일부·10진·16진). */
export function decodeEntities(s: string): string {
  return s.replace(/&(#x[0-9a-f]+|#[0-9]+|[a-z]+);/gi, (m, e: string) => {
    if (e[0] === '#') {
      const n = e[1] === 'x' || e[1] === 'X' ? parseInt(e.slice(2), 16) : parseInt(e.slice(1), 10);
      return Number.isFinite(n) && n >= 0 && n <= 0x10ffff ? String.fromCodePoint(n) : m;
    }
    return NAMED[e.toLowerCase()] ?? m;
  });
}

/** 공백 정리. */
export const squash = (s: string) => s.replace(/\s+/g, ' ').trim();

/** 태그를 지운 글자(문자 참조 풀고 공백 정리). */
export const textOf = (html: string) => squash(decodeEntities(html.replace(/<[^>]*>/g, ' ')));

/** 글자 수 = 코드 포인트 수(한글 1자 = 1). */
export const charCount = (s: string) => [...s].length;

/** 스크립트·스타일·템플릿·주석을 뺀 문서 — 화면 텍스트·태그 분석용. */
export function stripNonVisible(html: string): string {
  return html
    .replace(/<!--[\s\S]*?-->/g, ' ')
    .replace(/<(script|style|template)\b[^>]*>[\s\S]*?<\/\1\s*>/gi, ' ');
}

/** 태그 하나의 속성(이름 소문자). 값은 문자 참조를 푼다. */
export function attrs(tag: string): Record<string, string> {
  const out: Record<string, string> = {};
  const body = tag.replace(/^<\s*[a-z0-9-]+/i, '').replace(/\/?>$/, '');
  for (const m of body.matchAll(/([^\s"'=<>`/]+)(?:\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s"'=<>`]+)))?/g)) {
    out[m[1].toLowerCase()] = decodeEntities(m[2] ?? m[3] ?? m[4] ?? '');
  }
  return out;
}

const tags = (html: string, name: string) => [...html.matchAll(new RegExp(`<${name}\\b[^>]*>`, 'gi'))].map((m) => m[0]);

/** JSON-LD 블록 원문. */
export function jsonLdBlocks(html: string): string[] {
  return [...html.matchAll(/<script\b([^>]*)>([\s\S]*?)<\/script\s*>/gi)]
    .filter((m) => /application\/ld\+json/i.test(attrs(`<script${m[1]}>`).type ?? ''))
    .map((m) => m[2]);
}

/** @graph 를 펼친 노드 목록. */
function nodes(data: unknown): Record<string, any>[] {
  if (Array.isArray(data)) return data.flatMap(nodes);
  if (!data || typeof data !== 'object') return [];
  const o = data as Record<string, any>;
  return Array.isArray(o['@graph']) ? [o, ...o['@graph'].flatMap(nodes)] : [o];
}

const typesOf = (n: Record<string, any>): string[] => (Array.isArray(n['@type']) ? n['@type'] : [n['@type']]).filter((t): t is string => typeof t === 'string');

export interface QA {
  q: string;
  a: string;
}

/**
 * 화면 FAQ(Rank Math FAQ 블록 출력 — 아코디언 details 든 기본 div 든): 질문 = h3.rank-math-question 글자,
 * 답 = 이어지는 div.rank-math-answer 안 글자(안쪽 div 깊이를 센다).
 */
export function faqFromScreen(html: string): QA[] {
  const doc = stripNonVisible(html);
  const out: QA[] = [];
  const qre = /<h3\b[^>]*class="[^"]*\brank-math-question\b[^"]*"[^>]*>([\s\S]*?)<\/h3\s*>/gi;
  for (const m of doc.matchAll(qre)) {
    const after = doc.slice(m.index! + m[0].length);
    const open = /<div\b[^>]*class="[^"]*\brank-math-answer\b[^"]*"[^>]*>/i.exec(after);
    const nextQ = after.search(/<h3\b[^>]*class="[^"]*\brank-math-question\b/i);
    if (!open || (nextQ >= 0 && open.index > nextQ)) {
      out.push({ q: textOf(m[1]), a: '' });
      continue;
    }
    let depth = 1;
    let i = open.index + open[0].length;
    const start = i;
    const re = /<(\/?)div\b[^>]*>/gi;
    re.lastIndex = i;
    let end = after.length;
    for (let t = re.exec(after); t; t = re.exec(after)) {
      depth += t[1] ? -1 : 1;
      if (depth === 0) {
        end = t.index;
        break;
      }
    }
    i = end;
    out.push({ q: textOf(m[1]), a: textOf(after.slice(start, i)) });
  }
  return out;
}

/** FAQPage 노드(들)의 문답. FAQPage 가 없으면 null. */
export function faqFromSchema(graphs: unknown[]): QA[] | null {
  const faqNodes = graphs.flatMap(nodes).filter((n) => typesOf(n).includes('FAQPage'));
  if (faqNodes.length === 0) return null;
  return faqNodes.flatMap((n) => {
    const main = n.mainEntity;
    const list = Array.isArray(main) ? main : main ? [main] : [];
    return list.map((qn: any) => ({
      q: textOf(String(qn?.name ?? '')),
      a: textOf(String((Array.isArray(qn?.acceptedAnswer) ? qn.acceptedAnswer[0] : qn?.acceptedAnswer)?.text ?? '')),
    }));
  });
}

/** 주소 정규화(조각 제거). */
export function normalizeUrl(href: string, base: string): string | null {
  try {
    const u = new URL(href, base);
    if (u.protocol !== 'http:' && u.protocol !== 'https:') return null;
    u.hash = '';
    return u.href;
  } catch {
    return null;
  }
}

/**
 * 문서의 모든 <a href> 와 머리의 <link>(RSS·Atom alternate, canonical, next·prev) 중 같은 호스트(스킴 무관)의 주소.
 * tel:·mailto:·#조각만·바깥 주소는 뺀다. <link> 는 2026-12-03 에 넣었다 — 공지 목록 머리의 RSS 링크 /notices/feed/ 가 404 였는데
 * <a> 만 따라가서 못 잡았다. 스타일·API(wp-json)·RSD 같은 다른 <link> 는 화면 링크가 아니라 뺀다.
 */
export function internalLinks(html: string, pageUrl: string, origin: string): string[] {
  const host = new URL(origin).host;
  const out = new Set<string>();
  for (const tag of tags(stripNonVisible(html), 'a')) {
    const href = attrs(tag).href;
    if (href === undefined || href.trim() === '' || href.trim().startsWith('#')) continue;
    const u = normalizeUrl(href.trim(), pageUrl);
    if (u && new URL(u).host === host) out.add(u);
  }
  for (const tag of tags(html, 'link')) {
    const a = attrs(tag);
    const rel = (a.rel ?? '').toLowerCase().split(/\s+/);
    const feed = rel.includes('alternate') && /rss|atom/i.test(a.type ?? '');
    if (!feed && !rel.some((r) => r === 'canonical' || r === 'next' || r === 'prev')) continue;
    const u = a.href ? normalizeUrl(a.href.trim(), pageUrl) : null;
    if (u && new URL(u).host === host) out.add(u);
  }
  return [...out];
}

export interface PageInfo {
  url: string;
  title: string | null;
  titleLength: number;
  description: string | null;
  descriptionLength: number;
  canonical: string | null;
  /** canonical 이 정확히 자기 주소인가(색인 대상) — title 고유·title/description 길이 판정 대상. 쿼리 사본은 거짓. */
  selfCanonical: boolean;
  h1: number;
  faq: number;
  jsonld: number;
}

/** 쪽 하나 판정. */
export function analyzePage(url: string, html: string, origin: string): { info: PageInfo; issues: Issue[]; links: string[] } {
  const issues: Issue[] = [];
  const add = (level: Level, check: string, detail: string) => issues.push({ level, check, url, detail });
  const doc = stripNonVisible(html);

  // canonical — 자기 주소여야 한다. 쿼리 붙은 주소(게시판 쪽 나눔 등)는 쿼리 뺀 주소를 가리켜도 통과(그 주소의 사본).
  const cl = tags(doc, 'link')
    .map(attrs)
    .filter((a) => (a.rel ?? '').toLowerCase().split(/\s+/).includes('canonical'));
  const canonical = cl.length ? normalizeUrl(cl[0].href ?? '', url) : null;
  const self = normalizeUrl(url, url)!;
  const selfNoQuery = (() => {
    const u = new URL(self);
    u.search = '';
    return u.href;
  })();
  /** 대표 주소 = 자기 자신(색인 대상) — title 고유·길이 판정은 이 쪽만(사본은 대표 주소에서 한 번). */
  const selfCanonical = canonical !== null && canonical === self;
  if (cl.length === 0) add('fail', 'canonical', 'canonical 없음');
  else if (cl.length > 1) add('fail', 'canonical', `canonical ${cl.length}개`);
  else if (!selfCanonical && canonical !== selfNoQuery) add('fail', 'canonical', `canonical ${canonical ?? cl[0].href} ≠ 자기 주소`);

  // title
  const tm = /<title\b[^>]*>([\s\S]*?)<\/title\s*>/i.exec(doc);
  const title = tm ? textOf(tm[1]) : null;
  const titleLength = title === null ? 0 : charCount(title);
  if (title === null || title === '') add('fail', 'title', 'title 없음');
  else {
    // 2026-11-26: 홈 "서울케이플란트치과 -"(빈 사이트 설명 변수)·"… Page 2 of 2 -"(Rank Math %page%) — 실패로 잡는다.
    if (TITLE_DANGLING_SEP.test(title)) add('fail', 'title-sep', `title 앞·끝에 구분자만 남음(빈 변수): ${title}`);
    if (TITLE_PAGE_EN.test(title)) add('fail', 'title-page-en', `title 에 영어 쪽 번호: ${title}`);
    if (selfCanonical && (titleLength < TITLE_RANGE[0] || titleLength > TITLE_RANGE[1]))
      add('warn', 'title-length', `title ${titleLength}자(권장 ${TITLE_RANGE[0]}~${TITLE_RANGE[1]}): ${title}`);
  }

  // 홈은 쪽 나눔이 없다(2026-11-26) — 홈에 rel=next·prev 가 있으면 실패.
  const isHome = self === normalizeUrl(origin.replace(/\/?$/, '/'), origin);
  const rels = tags(doc, 'link')
    .map(attrs)
    .filter((a) => (a.rel ?? '').toLowerCase().split(/\s+/).some((r) => r === 'next' || r === 'prev'));
  if (isHome && rels.length) add('fail', 'home-paged', `홈에 rel=${rels.map((a) => `${a.rel} ${a.href ?? ''}`).join(', ')}(홈은 쪽 나눔 없음)`);

  // description
  const metas = tags(doc, 'meta').map(attrs);
  const dm = metas.find((a) => (a.name ?? '').toLowerCase() === 'description');
  const description = dm ? squash(dm.content ?? '') : null;
  const descriptionLength = description === null ? 0 : charCount(description);
  if (selfCanonical && (description === null || description === '')) add('warn', 'description-length', 'meta description 없음');
  else if (selfCanonical && (descriptionLength < DESCRIPTION_RANGE[0] || descriptionLength > DESCRIPTION_RANGE[1]))
    add('warn', 'description-length', `description ${descriptionLength}자(권장 ${DESCRIPTION_RANGE[0]}~${DESCRIPTION_RANGE[1]})`);

  // h1
  const h1 = tags(doc, 'h1').length;
  if (h1 !== 1) add('fail', 'h1', `h1 ${h1}개(1개여야 함)`);

  // JSON-LD
  const blocks = jsonLdBlocks(html);
  const graphs: unknown[] = [];
  blocks.forEach((b, i) => {
    try {
      graphs.push(JSON.parse(b));
    } catch (e) {
      add('fail', 'jsonld', `JSON-LD ${i + 1}번째 파싱 실패: ${(e as Error).message}`);
    }
  });

  // FAQ 화면 = 스키마
  const screen = faqFromScreen(html);
  const schema = faqFromSchema(graphs);
  if (screen.length > 0 || (schema && schema.length > 0)) {
    const s = schema ?? [];
    const diff: string[] = [];
    if (screen.length !== s.length) diff.push(`화면 ${screen.length}개 · 스키마 ${schema === null ? '없음' : `${s.length}개`}`);
    for (let i = 0; i < Math.min(screen.length, s.length); i++) {
      if (screen[i].q !== s[i].q) diff.push(`${i + 1}번 질문 화면 "${screen[i].q}" ≠ 스키마 "${s[i].q}"`);
      else if (screen[i].a !== s[i].a) diff.push(`${i + 1}번 답 화면 "${screen[i].a.slice(0, 40)}" ≠ 스키마 "${s[i].a.slice(0, 40)}"`);
    }
    if (diff.length) add('fail', 'faq', diff.join(' / '));
  }

  // 금지 문자열 — 문서 원문 + 문자 참조 푼 원문 + JSON-LD 다시 쓴 글(유니코드 이스케이프 풀림)
  const hay = `${html}\n${decodeEntities(html)}\n${graphs.map((g) => JSON.stringify(g)).join('\n')}`;
  const hits: string[] = FORBIDDEN.filter((f) => hay.includes(f));
  // 화면 텍스트 = 머리(head)는 title 만, 몸은 스크립트·스타일 뺀 글자.
  const visible = textOf(doc.replace(/<head\b[\s\S]*?<\/head\s*>/i, (h) => (/<title\b[^>]*>([\s\S]*?)<\/title\s*>/i.exec(h)?.[0] ?? '')));
  const br = BR_TEXT.exec(visible);
  if (br) hits.push(br[0]);
  if (hits.length) add('fail', 'forbidden', `금지 문자열: ${hits.map((h) => JSON.stringify(h)).join(', ')}`);

  // 의료광고 금지 표현(설계서 §6A — 정본 config/ad-rules.json) — 본문(main)의 보이는 글자 + title + description.
  const mainHtml = /<main\b[\s\S]*?<\/main\s*>/i.exec(doc)?.[0] ?? '';
  // 서버 검사와 같은 눈: 문단·목록·칸 경계는 줄바꿈(부정문 판정이 문단을 넘지 않게), 글자 안 태그(굵게·링크 등)는 붙여 읽는다("통<b>증</b> 없이").
  const lines = (h: string) =>
    decodeEntities(h.replace(/<br\b[^>]*>|<\/(?:p|div|li|h[1-6]|td|th|tr|dd|dt|blockquote|figcaption|section|summary)\s*>/gi, '\n').replace(/<[^>]*>/g, ''))
      .split('\n')
      .map(squash)
      .filter(Boolean)
      .join('\n');
  const adText = [title ?? '', description ?? '', lines(mainHtml)].join('\n');
  const ad = [...new Set(adHits(adText).map((h) => h.match))];
  if (ad.length) add('fail', 'ad-rules', `의료광고 금지 표현: ${ad.slice(0, 5).join(', ')}`);

  // 진료 상세(T2): "부작용과 주의사항" 구역이 있고(펼쳐진 채) SIDE_EFFECT_MIN 자 이상(의료법 56조 ②7호 — 중요 정보 누락).
  if (/class="[^"]*\bkplant-t2\b(?!_)/.test(mainHtml)) {
    const at = mainHtml.search(/<h2\b[^>]*>(?:\s|<[^>]+>)*부작용과 주의사항(?:\s|<[^>]+>)*<\/h2>/);
    if (at < 0) add('fail', 'side-effects', '진료 상세에 "부작용과 주의사항" 구역 없음');
    else {
      const rest = mainHtml.slice(at).replace(/^<h2\b[\s\S]*?<\/h2>/, '');
      const next = rest.search(/<h2\b/);
      const section = next < 0 ? rest : rest.slice(0, next);
      const n = charCount(textOf(section).replace(/\s/g, ''));
      if (n < SIDE_EFFECT_MIN) add('fail', 'side-effects', `부작용 구역 ${n}자(${SIDE_EFFECT_MIN}자 이상이어야 함)`);
      // 구역을 감싼 조상(아직 닫히지 않은 여는 태그)까지 본다 — 구역을 통째로 숨긴 경우.
      const stack: [string, string][] = [];
      for (const m of mainHtml.slice(0, at).matchAll(/<(\/?)(div|section|details|article|aside|figure|span|main)\b[^>]*>/gi)) {
        const name = m[2].toLowerCase();
        if (m[1] === '') stack.push([name, m[0]]);
        else {
          const i = stack.map((x) => x[0]).lastIndexOf(name);
          if (i >= 0) stack.splice(i, 1);
        }
      }
      const scope = stack.map((x) => x[1]).join('') + section;
      if (/<details\b|\shidden(?:[\s=>]|$)|display\s*:\s*none|visibility\s*:\s*hidden/i.test(scope)) add('fail', 'side-effects', '부작용 구역이 접히거나 숨겨져 있음');
    }
  }

  // img alt
  const noAlt = tags(doc, 'img').filter((t) => !('alt' in attrs(t)));
  if (noAlt.length) add('fail', 'img-alt', `alt 속성 없는 img ${noAlt.length}개: ${noAlt.slice(0, 3).map((t) => attrs(t).src ?? '?').join(', ')}`);

  // 홈 팝업(kplant-core Popups — 2026-11-27): 팝업 그림은 장식이 아니라 내용(진료일정 등) — alt 가 비면 안 된다(그림 속 글자 그대로).
  for (const section of doc.match(/<section\b[^>]*\bdata-kplant-popup="[^"]*"[^>]*>[\s\S]*?<\/section\s*>/gi) ?? []) {
    const empty = tags(section, 'img').filter((t) => (attrs(t).alt ?? '').trim() === '');
    if (empty.length) add('fail', 'popup-alt', `팝업 그림 대체 글(alt) 빈 것 ${empty.length}개`);
  }

  return {
    info: { url, title, titleLength, description, descriptionLength, canonical, selfCanonical, h1, faq: screen.length, jsonld: blocks.length },
    issues,
    links: internalLinks(html, url, origin),
  };
}

/** title 고유 — canonical 이 자기 주소인 쪽끼리(쿼리·쪽 나눔 사본은 대표 주소로 모이므로 뺀다). */
export function checkTitlesUnique(pages: PageInfo[]): Issue[] {
  const by = new Map<string, string[]>();
  for (const p of pages) {
    if (!p.title || !p.selfCanonical) continue;
    by.set(p.title, [...(by.get(p.title) ?? []), p.url]);
  }
  return [...by.entries()]
    .filter(([, urls]) => urls.length > 1)
    .map(([title, urls]) => ({ level: 'fail' as const, check: 'title-unique', url: urls[0], detail: `같은 title ${urls.length}쪽 "${title}": ${urls.join(', ')}` }));
}

export interface RobotsGroup {
  agents: string[];
  rules: { allow: boolean; path: string }[];
}

/** robots.txt → 그룹(연속 User-agent 줄은 한 그룹) + Sitemap 줄. */
export function parseRobots(text: string): { groups: RobotsGroup[]; sitemaps: string[] } {
  const groups: RobotsGroup[] = [];
  const sitemaps: string[] = [];
  let cur: RobotsGroup | null = null;
  let lastWasAgent = false;
  for (const raw of text.split(/\r?\n/)) {
    const line = raw.replace(/#.*$/, '').trim();
    const m = /^([A-Za-z-]+)\s*:\s*(.*)$/.exec(line);
    if (!m) continue;
    const key = m[1].toLowerCase();
    const value = m[2].trim();
    if (key === 'sitemap') {
      sitemaps.push(value);
      continue;
    }
    if (key === 'user-agent') {
      if (!cur || !lastWasAgent) {
        cur = { agents: [], rules: [] };
        groups.push(cur);
      }
      cur.agents.push(value);
      lastWasAgent = true;
      continue;
    }
    lastWasAgent = false;
    if (cur && (key === 'allow' || key === 'disallow')) cur.rules.push({ allow: key === 'allow', path: value });
  }
  return { groups, sitemaps };
}

const ruleRegex = (path: string) =>
  new RegExp(
    '^' +
      path
        .split('*')
        .map((s) => s.replace(/[.+?^${}()|[\]\\]/g, '\\$&'))
        .join('.*')
        .replace(/\\\$$/, '$'),
  );

/** 그 그룹 규칙으로 경로(+쿼리)를 가져가도 되는가 — 가장 긴 일치 규칙, 길이가 같으면 Allow(구글 해석). 빈 Disallow 는 무시. */
export function robotsAllows(group: RobotsGroup | undefined, pathAndQuery: string): boolean {
  if (!group) return true;
  let best: { allow: boolean; len: number } | null = null;
  for (const r of group.rules) {
    if (r.path === '') continue;
    if (!ruleRegex(r.path).test(pathAndQuery)) continue;
    const len = r.path.length;
    if (!best || len > best.len || (len === best.len && r.allow)) best = { allow: r.allow, len };
  }
  return best ? best.allow : true;
}

/** robots — 봇 11개 각각 자기 그룹에 Allow: / · Disallow: /wp-admin/ · Allow: /wp-admin/admin-ajax.php, Sitemap 줄 2개 이상. */
export function checkRobots(url: string, status: number, text: string): Issue[] {
  const issues: Issue[] = [];
  const add = (detail: string) => issues.push({ level: 'fail', check: 'robots', url, detail });
  if (status !== 200) return [{ level: 'fail', check: 'robots', url, detail: `robots.txt HTTP ${status}` }];
  const { groups, sitemaps } = parseRobots(text);
  const need = [
    { allow: true, path: '/' },
    { allow: false, path: '/wp-admin/' },
    { allow: true, path: '/wp-admin/admin-ajax.php' },
  ];
  for (const bot of BOTS) {
    const g = groups.find((x) => x.agents.some((a) => a.toLowerCase() === bot.toLowerCase()));
    if (!g) {
      add(`${bot} 그룹 없음`);
      continue;
    }
    const missing = need.filter((n) => !g.rules.some((r) => r.allow === n.allow && r.path === n.path));
    if (missing.length) add(`${bot}: ${missing.map((n) => `${n.allow ? 'Allow' : 'Disallow'}: ${n.path}`).join(', ')} 없음`);
  }
  if (sitemaps.length < 2) add(`Sitemap 줄 ${sitemaps.length}개(사이트맵·RSS 2개)`);
  return issues;
}

export function checkLlms(url: string, status: number, contentType: string): Issue[] {
  if (status !== 200) return [{ level: 'fail', check: 'llms', url, detail: `llms.txt HTTP ${status}` }];
  if (!/^text\/plain/i.test(contentType)) return [{ level: 'fail', check: 'llms', url, detail: `llms.txt Content-Type ${contentType || '없음'}(text/plain 이어야 함)` }];
  return [];
}

/** llms.txt 안 마크다운 링크 주소. */
export const llmsUrls = (text: string) => [...text.matchAll(/\]\((https?:\/\/[^)\s]+)\)/g)].map((m) => m[1]);

export function checkNotFound(url: string, status: number): Issue[] {
  return status === 404 ? [] : [{ level: 'fail', check: 'not-found', url, detail: `없는 주소가 HTTP ${status}(404 여야 함)` }];
}

/** 홈 2쪽(/page/2/) — 홈은 쪽 나눔이 없다: 홈으로 301·308 이거나 404·410 이면 통과, 200(홈 사본) 등은 실패(2026-11-26). */
export function checkPagedHome(url: string, status: number, location: string, home: string): Issue[] {
  if (status === 404 || status === 410) return [];
  if ((status === 301 || status === 308) && normalizeUrl(location, url) === home) return [];
  const where = status === 301 || status === 302 || status === 307 || status === 308 ? ` → ${location || '(Location 없음)'}` : '';
  return [{ level: 'fail', check: 'home-paged', url, detail: `홈 쪽 나눔 주소가 HTTP ${status}${where}(홈으로 301 또는 404 여야 함)` }];
}

export function checkFeed(url: string, status: number, contentType: string, body: string): Issue[] {
  if (status !== 200) return [{ level: 'fail', check: 'rss', url, detail: `RSS HTTP ${status}` }];
  if (!/xml/i.test(contentType) || !/<rss\b/i.test(body)) return [{ level: 'fail', check: 'rss', url, detail: `RSS 형식 아님(Content-Type ${contentType})` }];
  return [];
}

/** 사이트맵 XML → <loc> 주소(<image:loc> 제외). */
export const sitemapLocs = (xml: string) => [...xml.matchAll(/<loc>\s*([^<\s]+)\s*<\/loc>/g)].map((m) => decodeEntities(m[1]));

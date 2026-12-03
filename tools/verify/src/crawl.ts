/**
 * 크롤러 눈 수집(Task 14) — 쿠키 없는 익명 GET, 자바스크립트 없음, 리다이렉트는 따라가지 않고 그대로 기록.
 *
 * 순서: robots.txt → llms.txt → 사이트맵 색인(하위 사이트맵까지) → RSS(/feed/) → 없는 주소(404 확인) → 홈 /page/2/(홈으로 301 또는 404 — 2026-11-26) →
 *   [사이트맵 전 URL + llms 링크 + 홈]에서 시작해, 받은 HTML 쪽마다 내부 링크(머리 메뉴·본문·CTA·바닥글 <a href> 전부)를 따라간다.
 *   - 같은 호스트만. robots.txt 의 `User-agent: *` 그룹이 막은 주소(상담 글쓰기·관리자 등)는 요청하지 않는다(건너뜀 수만 센다).
 *   - 모든 내부 링크는 200 이어야 한다(301 도 실패 — 최종 주소로 걸어야 함). 200 HTML 쪽은 checks.analyzePage 로 판정.
 * 읽기만 한다(GET). 운영 주소도 받을 수 있지만 운영 실행은 대표가 한다(runbook).
 */
import {
  analyzePage,
  checkFeed,
  checkLlms,
  checkNotFound,
  checkPagedHome,
  checkRobots,
  checkTitlesUnique,
  llmsUrls,
  parseRobots,
  robotsAllows,
  sitemapLocs,
  type Issue,
  type PageInfo,
} from './checks';

export const USER_AGENT = 'Mozilla/5.0 (compatible; kplant-verify/1.0; +https://github.com/Titanomics/samsung-kplant-homepage)';

export interface Fetched {
  url: string;
  status: number;
  contentType: string;
  location: string;
  body: string;
  ms: number;
  error?: string;
}

export interface LinkRow {
  url: string;
  status: number;
  location: string;
  from: string[];
}

export interface VerifyResult {
  base: string;
  startedAt: string;
  finishedAt: string;
  pages: PageInfo[];
  links: LinkRow[];
  issues: Issue[];
  summary: { fail: number; warn: number; pages: number; links: number; sitemapUrls: number; skippedByRobots: number };
}

const BINARY = /\.(?:png|jpe?g|gif|webp|avif|svg|ico|pdf|zip|mp4|webm|mp3|woff2?|ttf|eot)$/i;

/** 익명 GET 한 번(리다이렉트 안 따라감·캐시 금지·쿠키 없음). 연결 오류는 status 0. */
export async function get(url: string, fetchImpl: typeof fetch, timeoutMs = 60_000): Promise<Fetched> {
  const t0 = Date.now();
  try {
    const res = await fetchImpl(url, {
      redirect: 'manual',
      headers: { 'User-Agent': USER_AGENT, Accept: 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8', 'Cache-Control': 'no-cache', Pragma: 'no-cache' },
      signal: AbortSignal.timeout(timeoutMs),
    });
    const contentType = res.headers.get('content-type') ?? '';
    const body = BINARY.test(new URL(url).pathname) || /^(image|video|audio|font)\//i.test(contentType) ? (await res.arrayBuffer(), '') : await res.text();
    return { url, status: res.status, contentType, location: res.headers.get('location') ?? '', body, ms: Date.now() - t0 };
  } catch (e) {
    return { url, status: 0, contentType: '', location: '', body: '', ms: Date.now() - t0, error: e instanceof Error ? e.message : String(e) };
  }
}

/** 동시 n 개로 돌리기. */
async function pool<T>(items: T[], n: number, work: (item: T) => Promise<void>): Promise<void> {
  let i = 0;
  await Promise.all(
    Array.from({ length: Math.max(1, Math.min(n, items.length)) }, async () => {
      while (i < items.length) await work(items[i++]);
    }),
  );
}

const statusText = (f: Fetched) => (f.status === 0 ? `연결 오류(${f.error ?? '?'})` : `${f.status}${f.location ? ` → ${f.location}` : ''}`);

export async function runVerify(
  baseUrl: string,
  deps: { fetchImpl?: typeof fetch; concurrency?: number; maxPages?: number; log?: (s: string) => void; now?: () => Date; redirects?: string[] } = {},
): Promise<VerifyResult> {
  const fetchImpl = deps.fetchImpl ?? fetch;
  const concurrency = deps.concurrency ?? 4;
  const maxPages = deps.maxPages ?? 2000;
  const log = deps.log ?? (() => {});
  const now = deps.now ?? (() => new Date());
  const startedAt = now().toISOString();
  const base = baseUrl.replace(/\/+$/, '');
  const origin = new URL(base + '/').origin;
  const host = new URL(origin).host;
  const abs = (p: string) => base + p;
  const issues: Issue[] = [];

  // robots
  const robots = await get(abs('/robots.txt'), fetchImpl);
  issues.push(...checkRobots(robots.url, robots.status, robots.body));
  const starGroup = robots.status === 200 ? parseRobots(robots.body).groups.find((g) => g.agents.includes('*')) : undefined;

  // llms
  const llms = await get(abs('/llms.txt'), fetchImpl);
  issues.push(...checkLlms(llms.url, llms.status, llms.contentType));
  const fromLlms = llms.status === 200 ? llmsUrls(llms.body) : [];

  // 사이트맵(색인 → 하위)
  const sitemapUrls: string[] = [];
  const index = await get(abs('/sitemap_index.xml'), fetchImpl);
  if (index.status !== 200) issues.push({ level: 'fail', check: 'sitemap', url: index.url, detail: `사이트맵 색인 HTTP ${statusText(index)}` });
  else if (/<sitemapindex\b/i.test(index.body)) {
    for (const child of sitemapLocs(index.body)) {
      const c = await get(child, fetchImpl);
      if (c.status !== 200) issues.push({ level: 'fail', check: 'sitemap', url: child, detail: `하위 사이트맵 HTTP ${statusText(c)}` });
      else sitemapUrls.push(...sitemapLocs(c.body));
    }
  } else sitemapUrls.push(...sitemapLocs(index.body));
  if (index.status === 200 && sitemapUrls.length === 0) issues.push({ level: 'fail', check: 'sitemap', url: index.url, detail: '사이트맵에 URL 0개' });

  // RSS
  const feed = await get(abs('/feed/'), fetchImpl);
  issues.push(...checkFeed(feed.url, feed.status, feed.contentType, feed.body));

  // 없는 주소
  const missing = await get(abs(`/kplant-verify-no-such-page-${Date.now().toString(36)}/`), fetchImpl);
  issues.push(...checkNotFound(missing.url, missing.status));

  // 홈 쪽 나눔 없음(2026-11-26) — /page/2/ = 홈으로 301 또는 404
  const pagedHome = await get(abs('/page/2/'), fetchImpl);
  issues.push(...checkPagedHome(pagedHome.url, pagedHome.status, pagedHome.location, abs('/')));

  // 따라가기
  const fromMap = new Map<string, Set<string>>();
  const sitemapSet = new Set(sitemapUrls);
  const queue: string[] = [];
  const seen = new Set<string>();
  let skippedByRobots = 0;
  const enqueue = (url: string, from: string) => {
    let u: URL;
    try {
      u = new URL(url);
    } catch {
      return;
    }
    if (u.host !== host) return;
    u.hash = '';
    const key = u.href;
    if (!fromMap.has(key)) fromMap.set(key, new Set());
    fromMap.get(key)!.add(from);
    if (seen.has(key)) return;
    seen.add(key);
    if (!robotsAllows(starGroup, u.pathname + u.search)) {
      skippedByRobots++;
      return;
    }
    queue.push(key);
  };
  enqueue(abs('/'), '(홈)');
  for (const u of sitemapUrls) enqueue(u, '(사이트맵)');
  for (const u of fromLlms) enqueue(u, '(llms.txt)');

  const fetched = new Map<string, Fetched>();
  const pages: PageInfo[] = [];
  let pageCount = 0;
  while (queue.length) {
    const batch = queue.splice(0, queue.length);
    await pool(batch, concurrency, async (url) => {
      const f = await get(url, fetchImpl);
      fetched.set(url, f);
      if (f.status === 200 && /text\/html/i.test(f.contentType) && pageCount < maxPages) {
        pageCount++;
        const r = analyzePage(url, f.body, origin);
        pages.push(r.info);
        issues.push(...r.issues);
        for (const l of r.links) enqueue(l, url);
      }
    });
    log(`쪽 ${pages.length} · 주소 ${fetched.size}`);
  }
  if (pageCount >= maxPages) issues.push({ level: 'warn', check: 'max-pages', url: base, detail: `쪽 ${maxPages}개에서 멈춤` });

  // 옛 주소(config/redirects.csv 의 from_path — 2026-12-03): 301 이고, 같은 사이트의 Location 을 따라가면 200.
  await pool(deps.redirects ?? [], concurrency, async (from) => {
    const r = await get(abs(from), fetchImpl);
    if (r.status !== 301) return void issues.push({ level: 'fail', check: 'old-url', url: r.url, detail: `옛 주소 HTTP ${statusText(r)}(301 이어야 함)` });
    let to: URL;
    try {
      to = new URL(r.location, r.url);
    } catch {
      return void issues.push({ level: 'fail', check: 'old-url', url: r.url, detail: `옛 주소 Location 형식 오류: ${r.location}` });
    }
    if (to.host !== host) return void issues.push({ level: 'fail', check: 'old-url', url: r.url, detail: `옛 주소가 다른 사이트로: ${r.location}` });
    const f = fetched.get(to.href) ?? (await get(to.href, fetchImpl));
    if (f.status !== 200) issues.push({ level: 'fail', check: 'old-url', url: r.url, detail: `옛 주소 → ${to.pathname} HTTP ${statusText(f)}(200 이어야 함)` });
  });
  log(`옛 주소 ${(deps.redirects ?? []).length}개`);

  // 링크 상태(사이트맵 주소는 sitemap-url, 그 밖은 link)
  const links: LinkRow[] = [];
  for (const [url, f] of fetched) {
    const from = [...(fromMap.get(url) ?? [])];
    links.push({ url, status: f.status, location: f.location, from });
    if (f.status === 200) continue;
    const pageFrom = from.filter((x) => !x.startsWith('('));
    if (sitemapSet.has(url)) issues.push({ level: 'fail', check: 'sitemap-url', url, detail: `사이트맵 URL HTTP ${statusText(f)}` });
    if (pageFrom.length || (!sitemapSet.has(url) && from.length))
      issues.push({ level: 'fail', check: 'link', url, detail: `내부 링크 ${url} HTTP ${statusText(f)} — 나온 곳: ${from.slice(0, 3).join(', ')}${from.length > 3 ? ` 외 ${from.length - 3}` : ''}` });
  }

  issues.push(...checkTitlesUnique(pages));
  pages.sort((a, b) => a.url.localeCompare(b.url));
  links.sort((a, b) => a.url.localeCompare(b.url));
  const order = (i: Issue) => (i.level === 'fail' ? 0 : 1);
  issues.sort((a, b) => order(a) - order(b) || a.check.localeCompare(b.check) || a.url.localeCompare(b.url));
  return {
    base,
    startedAt,
    finishedAt: now().toISOString(),
    pages,
    links,
    issues,
    summary: {
      fail: issues.filter((i) => i.level === 'fail').length,
      warn: issues.filter((i) => i.level === 'warn').length,
      pages: pages.length,
      links: links.length,
      sitemapUrls: sitemapUrls.length,
      skippedByRobots,
    },
  };
}

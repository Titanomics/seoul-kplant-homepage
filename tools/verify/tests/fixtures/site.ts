/**
 * verify 시험용 가짜 사이트(네트워크 없음) — 정상 사이트 하나를 만들고, 시험마다 한 곳만 망가뜨린다.
 * 정상 사이트는 실패 0·경고 0 이어야 한다(title 55자·description 155자·h1 1개·canonical 자기 주소·FAQ 화면 = 스키마).
 */
export const BASE = 'http://127.0.0.1:9999';

export const BOTS = ['GPTBot', 'OAI-SearchBot', 'ChatGPT-User', 'ClaudeBot', 'Claude-SearchBot', 'anthropic-ai', 'Google-Extended', 'PerplexityBot', 'Applebot-Extended', 'CCBot', 'Yeti'];

/** 글자 수(코드 포인트)를 n 에 맞춘다. */
export const pad = (label: string, n: number) => {
  const len = [...label].length;
  return len >= n ? [...label].slice(0, n).join('') : label + ' ' + '가'.repeat(n - len - 1);
};

export type QA = [q: string, a: string];

export interface PageSpec {
  path: string;
  title?: string;
  description?: string | null;
  canonical?: string | null;
  h1s?: string[];
  body?: string;
  ld?: string[];
  faqScreen?: QA[];
  faqSchema?: QA[];
  imgs?: string[];
}

const esc = (s: string) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

const NAV = ['/', '/growth/', '/growth/height/', '/notices/'];

export function renderPage(p: PageSpec): string {
  const url = BASE + p.path;
  const title = p.title ?? pad(`페이지 ${p.path}`, 55);
  const description = p.description === undefined ? pad(`설명 ${p.path}`, 155) : p.description;
  const canonical = p.canonical === undefined ? url : p.canonical;
  const graph: Record<string, unknown>[] = [{ '@type': 'MedicalClinic', '@id': `${BASE}/#clinic`, name: '시험 병원' }];
  if (p.faqSchema) {
    graph.push({
      '@type': ['MedicalWebPage', 'FAQPage'],
      '@id': `${url}#webpage`,
      mainEntity: p.faqSchema.map(([q, a]) => ({ '@type': 'Question', name: q, acceptedAnswer: { '@type': 'Answer', text: a } })),
    });
  }
  const ld = p.ld ?? [JSON.stringify({ '@context': 'https://schema.org', '@graph': graph })];
  const faq = p.faqScreen
    ? `<div class="wp-block-rank-math-faq-block"><div class="rank-math-list ">${p.faqScreen
        .map(
          ([q, a], i) =>
            `\n<details id="faq-${i + 1}" class="rank-math-list-item kplant-faq"${i === 0 ? ' open' : ''}><summary class="kplant-faq__summary"><h3 class="rank-math-question ">${esc(q)}</h3></summary>\n<div class="rank-math-answer "><p>${esc(a)}</p></div>\n</details>`,
        )
        .join('')}\n</div>\n</div>`
    : '';
  const h1s = p.h1s ?? [`제목 ${p.path}`];
  const imgs = (p.imgs ?? ['<img src="/wp-content/uploads/logo.webp" alt="병원 로고">']).join('\n');
  return `<!DOCTYPE html>
<html lang="ko"><head>
<meta charset="UTF-8">
<title>${esc(title)}</title>
${description === null ? '' : `<meta name="description" content="${esc(description)}"/>`}
${canonical === null ? '' : `<link rel="canonical" href="${canonical}" />`}
${ld.map((s) => `<script type="application/ld+json" class="rank-math-schema">${s}</script>`).join('\n')}
<script>var x = "<br />"; /* 스크립트 안 태그 문자열은 화면 텍스트가 아니다 */</script>
<style>.a::after { content: "<br>"; }</style>
</head><body>
<header><nav>${NAV.map((n) => `<a href="${n}">메뉴 ${n}</a>`).join(' ')} <a href="tel:0313227799">전화</a> <a href="https://map.naver.com/x">지도</a></nav>${imgs}</header>
<main>${h1s.map((h) => `<h1>${esc(h)}</h1>`).join('')}
${p.body ?? '<p>본문 문장입니다.</p>'}
${faq}
<p><a href="/consult/?mod=editor">상담 글쓰기</a> <a href="#top">위로</a></p>
</main>
<footer><a href="/feed/">RSS</a></footer>
</body></html>`;
}

export interface Resp {
  status: number;
  type: string;
  body: string;
  location?: string;
}

const robots = (bots: string[], sitemaps = 2) =>
  [
    'User-agent: *',
    'Disallow: /wp-admin/',
    'Allow: /wp-admin/admin-ajax.php',
    'Disallow: /*mod=editor',
    '',
    ...bots.flatMap((b) => [`User-agent: ${b}`, 'Allow: /', 'Disallow: /wp-admin/', 'Allow: /wp-admin/admin-ajax.php', 'Disallow: /*mod=editor', '']),
    ...[`Sitemap: ${BASE}/sitemap_index.xml`, `Sitemap: ${BASE}/feed/`].slice(0, sitemaps),
  ].join('\n');

export interface SiteOptions {
  pages?: Partial<Record<string, Partial<PageSpec>>>;
  robotsBots?: string[];
  llmsStatus?: number;
  feedStatus?: number;
  unknownStatus?: number;
  extraSitemapUrls?: string[];
  override?: Record<string, Resp>;
}

const FAQ: QA[] = [
  ['진료 예약이 필요한가요?', '예약 없이 오셔도 됩니다.'],
  ['주차할 수 있나요?', '건물 주차장을 쓰실 수 있습니다.'],
  ['일요일에도 진료하나요?', '진료시간 안내 페이지를 확인해 주세요.'],
];

/** 정상 사이트(경로 → 응답). options 로 한 곳만 바꾼다. */
export function buildSite(o: SiteOptions = {}): Map<string, Resp> {
  const site = new Map<string, Resp>();
  const html = (body: string): Resp => ({ status: 200, type: 'text/html; charset=UTF-8', body });
  const specs: PageSpec[] = [
    { path: '/', body: '<p>홈 본문 <a href="/growth/height/">키 성장 안내</a></p>' },
    { path: '/growth/' },
    { path: '/growth/height/', faqScreen: FAQ, faqSchema: FAQ },
    { path: '/notices/' },
  ];
  for (const s of specs) site.set(s.path, html(renderPage({ ...s, ...(o.pages?.[s.path] ?? {}) })));
  site.set('/robots.txt', { status: 200, type: 'text/plain; charset=utf-8', body: robots(o.robotsBots ?? BOTS) });
  site.set('/llms.txt', {
    status: o.llmsStatus ?? 200,
    type: 'text/plain; charset=utf-8',
    body: `# 시험 병원\n\n- [홈](${BASE}/)\n- [성장](${BASE}/growth/)\n`,
  });
  site.set('/sitemap_index.xml', {
    status: 200,
    type: 'application/xml; charset=UTF-8',
    body: `<?xml version="1.0"?><sitemapindex><sitemap><loc>${BASE}/page-sitemap.xml</loc></sitemap></sitemapindex>`,
  });
  site.set('/page-sitemap.xml', {
    status: 200,
    type: 'application/xml; charset=UTF-8',
    body: `<?xml version="1.0"?><urlset>${[...specs.map((s) => BASE + s.path), ...(o.extraSitemapUrls ?? [])]
      .map((u) => `<url><loc>${u}</loc><image:image><image:loc>${BASE}/wp-content/uploads/logo.webp</image:loc></image:image></url>`)
      .join('')}</urlset>`,
  });
  site.set('/feed/', { status: o.feedStatus ?? 200, type: 'application/rss+xml; charset=UTF-8', body: '<?xml version="1.0"?><rss version="2.0"><channel></channel></rss>' });
  site.set('/wp-content/uploads/logo.webp', { status: 200, type: 'image/webp', body: 'RIFF' });
  site.set('__unknown__', { status: o.unknownStatus ?? 404, type: 'text/html; charset=UTF-8', body: '<html><head><title>없음</title></head><body><h1>페이지 없음</h1></body></html>' });
  for (const [k, v] of Object.entries(o.override ?? {})) site.set(k, v);
  return site;
}

export interface Seen {
  url: string;
  method: string;
  headers: Record<string, string>;
}

/** 가짜 fetch — 경로(+쿼리)로 응답을 고른다. 들어온 요청을 seen 에 쌓는다. */
export function fakeFetch(site: Map<string, Resp>, seen: Seen[] = []): typeof fetch {
  return (async (input: string | URL | Request, init?: RequestInit) => {
    const url = new URL(String(input));
    const headers = Object.fromEntries(new Headers(init?.headers).entries());
    seen.push({ url: url.href, method: init?.method ?? 'GET', headers });
    if (url.origin !== BASE) throw new Error(`바깥 주소 요청: ${url.href}`);
    const r = site.get(url.pathname + url.search) ?? site.get(url.pathname) ?? site.get('__unknown__')!;
    return new Response(r.body, { status: r.status, headers: { 'content-type': r.type, ...(r.location ? { location: r.location } : {}) } });
  }) as typeof fetch;
}

// 네이버 블로그 RSS → 글 목록(Task 12 — HS columns 브랜치 lib/blog.ts 의 parseRss 이식). 외부 의존성 없이 네이버 RSS 의 고정된 형식만 읽는다.
// HS 에서 바꾼 점: 요약·썸네일(홈 카드용)은 빼고, 칼럼 게시 전환 조건(config allowCategories)에 쓰는 블로그 분류(category)를 더했다.

export interface RssPost {
  title: string;
  /** 원문 주소(https://blog.naver.com/{blogId}/{logNo}, 추적 쿼리 제거) */
  link: string;
  /** ISO 8601(UTC) — 원문 게시 시각(pubDate) */
  pubDate: string;
  /** 블로그 분류 이름(앞뒤 공백 제거·안쪽 공백 하나로). 없거나 비면 null. */
  category: string | null;
}

const LINK_HOSTS = new Set(['blog.naver.com', 'm.blog.naver.com']);

const NAMED: Record<string, string> = { amp: '&', lt: '<', gt: '>', quot: '"', apos: "'", nbsp: ' ' };

function decodeEntities(s: string): string {
  return s.replace(/&(#x[0-9a-f]+|#\d+|[a-z]+);/gi, (m, e: string) => {
    if (e[0] === '#') {
      const code = e[1].toLowerCase() === 'x' ? parseInt(e.slice(2), 16) : parseInt(e.slice(1), 10);
      return Number.isFinite(code) && code > 0 && code <= 0x10ffff ? String.fromCodePoint(code) : m;
    }
    return NAMED[e.toLowerCase()] ?? m;
  });
}

/** <tag> 안쪽 텍스트. CDATA 면 그대로, 아니면 엔티티를 푼다. */
function tagText(block: string, tag: string): string | undefined {
  const m = new RegExp(String.raw`<${tag}(?:\s[^>]*)?>([\s\S]*?)</${tag}>`, 'i').exec(block);
  if (!m) return undefined;
  const raw = m[1].trim();
  const cdata = /^<!\[CDATA\[([\s\S]*?)\]\]>$/.exec(raw);
  return cdata ? cdata[1] : decodeEntities(raw);
}

function cleanLink(raw: string | undefined): string | null {
  if (!raw) return null;
  try {
    const u = new URL(raw.trim());
    if (u.protocol !== 'https:' || !LINK_HOSTS.has(u.hostname)) return null;
    u.searchParams.delete('fromRss');
    u.searchParams.delete('trackingCode');
    u.hash = '';
    return u.toString();
  } catch {
    return null;
  }
}

export function parseRss(xml: string): RssPost[] {
  const posts: RssPost[] = [];
  for (const m of xml.matchAll(/<item\b[^>]*>([\s\S]*?)<\/item>/gi)) {
    const block = m[1];
    const title = (tagText(block, 'title') ?? '').replace(/\s+/g, ' ').trim();
    const link = cleanLink(tagText(block, 'link'));
    const date = new Date(tagText(block, 'pubDate') ?? '');
    if (!title || !link || Number.isNaN(date.getTime())) continue;
    const category = (tagText(block, 'category') ?? '').replace(/\s+/g, ' ').trim();
    posts.push({ title, link, pubDate: date.toISOString(), category: category || null });
  }
  return posts;
}

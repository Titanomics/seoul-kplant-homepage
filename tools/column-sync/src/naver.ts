// 네이버 블로그 모바일 글 페이지 → 본문 텍스트·이미지(Task 12 — HS columns 브랜치 lib/columns/naver.ts 이식, 동작 그대로). 외부 의존성 없이 SmartEditor 의 고정된 마크업만 읽는다.
// fetchPostBlocks 는 던지지 않고 실패 시 null 을 돌려준다.
const CONTAINER_CLASS = 'se-main-container';
const FETCH_TIMEOUT_MS = 10_000;
const MAX_BYTES = 5 * 1024 * 1024;
/** 지연 로딩 자리표시(흐린 썸네일) 대신 받을 본문 크기. 네이버 모바일 페이지가 data-lazy-src 에 쓰는 값. */
const BLUR_REPLACEMENT = 'w800';
/** 본문 텍스트가 이보다 짧으면(사진만 있는 글·구조 변경으로 빈 추출) 게시하지 않는다(empty-body). */
export const MIN_SOURCE_CHARS = 300;
// 본문 사진: postfiles/blogfiles(원본), mblogthumb-phinf(모바일 지연 로딩본). 프로필·링크 미리보기(dthumb)·지도는 제외한다.
const IMAGE_HOSTS = new Set(['postfiles.pstatic.net', 'blogfiles.pstatic.net', 'mblogthumb-phinf.pstatic.net']);
// 모바일 글 페이지는 UA 에 따라 마크업이 달라질 수 있어 모바일 UA 로 고정한다.
const UA = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X)';

export const POST_URL = (blogId: string, logNo: string) =>
  `https://m.blog.naver.com/PostView.naver?blogId=${blogId}&logNo=${logNo}`;

export interface PostContent {
  text: string;
  images: { src: string; alt: string }[];
}

/** 'https://blog.naver.com/{blogId}/{logNo}?…' 에서 logNo(숫자). 없으면 null. */
export function extractLogNo(link: string): string | null {
  try {
    const u = new URL(link);
    const seg = u.pathname.split('/').filter(Boolean);
    if (seg.length >= 2 && /^\d+$/.test(seg[1])) return seg[1];
    const q = u.searchParams.get('logNo');
    return q && /^\d+$/.test(q) ? q : null;
  } catch {
    return null;
  }
}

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

/** 컨테이너 여는 태그 뒤부터 짝이 맞는 </div> 까지의 안쪽 HTML. 없으면 null. */
function containerInner(html: string): string | null {
  const open = new RegExp(String.raw`<div\b[^>]*\bclass\s*=\s*["'][^"']*\b${CONTAINER_CLASS}\b[^"']*["'][^>]*>`, 'i').exec(html);
  if (!open) return null;
  const start = open.index + open[0].length;
  const tags = /<(\/?)div\b[^>]*>/gi;
  tags.lastIndex = start;
  let depth = 1;
  for (let m = tags.exec(html); m; m = tags.exec(html)) {
    depth += m[1] ? -1 : 1;
    if (depth === 0) return html.slice(start, m.index);
  }
  return html.slice(start);
}

/** class 에 token 이 들어 있는 <div> 블록(짝이 맞는 </div> 까지)을 통째로 지운다. */
function removeDivBlocks(html: string, token: string): string {
  const open = new RegExp(String.raw`<div\b[^>]*\bclass\s*=\s*["'][^"']*\b${token}\b[^"']*["'][^>]*>`, 'i');
  let out = html;
  for (let m = open.exec(out); m; m = open.exec(out)) {
    const tags = /<(\/?)div\b[^>]*>/gi;
    tags.lastIndex = m.index + m[0].length;
    let depth = 1;
    let end = out.length;
    for (let t = tags.exec(out); t; t = tags.exec(out)) {
      depth += t[1] ? -1 : 1;
      if (depth === 0) {
        end = t.index + t[0].length;
        break;
      }
    }
    out = out.slice(0, m.index) + out.slice(end);
  }
  return out;
}

function toText(rawInner: string): string {
  // 링크 미리보기 카드(se-oglink)와 이미지 뷰어 UI(버튼·se-blind 안내문)는 본문이 아니다. se-caption 은 남긴다.
  const inner = removeDivBlocks(rawInner, 'se-oglink')
    .replace(/<button\b[\s\S]*?<\/button>/gi, '')
    .replace(/<span\b[^>]*\bclass\s*=\s*["'][^"']*\bse-blind\b[^"']*["'][^>]*>[\s\S]*?<\/span>/gi, '');
  const withBreaks = inner
    .replace(/<(script|style)\b[\s\S]*?<\/\1>/gi, '')
    .replace(/<br\s*\/?>/gi, '\n')
    .replace(/<\/p\s*>/gi, '\n\n');
  let out = '';
  let i = 0;
  while (i < withBreaks.length) {
    const lt = withBreaks.indexOf('<', i);
    if (lt < 0) {
      out += withBreaks.slice(i);
      break;
    }
    out += withBreaks.slice(i, lt);
    const gt = withBreaks.indexOf('>', lt);
    if (gt < 0) break;
    i = gt + 1;
  }
  return decodeEntities(out)
    .replace(/[\u200b\ufeff]/g, '')
    .split('\n')
    .map((l) => l.replace(/[ \t\u00a0\u3000]+/g, ' ').trim())
    .join('\n')
    .replace(/\n{3,}/g, '\n\n')
    .trim();
}

function attr(tag: string, name: string): string | undefined {
  const m = new RegExp(String.raw`\s${name}\s*=\s*(?:"([^"]*)"|'([^']*)')`, 'i').exec(tag);
  return m ? decodeEntities(m[1] ?? m[2] ?? '').trim() : undefined;
}

/**
 * https 이고 허용 호스트일 때만 주소, 아니면 null.
 * 크기(type)는 페이지가 쓰는 값 그대로 둔다. 네이버 CDN 은 정해진 값만 받는다(2026-10-29 실측: mblogthumb w800·w966 200,
 * w1600 404 / blogfiles w1·w2·없음 200, w800·w1600 404). 페이지 값은 브라우저가 실제로 여는 주소라 항상 열린다.
 * 지연 로딩 자리표시(w80_blur 같은 흐린 썸네일)만 본문 크기로 바꾼다(그 자리표시는 mblogthumb 에만 쓰인다).
 */
function normalizeImage(raw: string | undefined): string | null {
  if (!raw) return null;
  try {
    const u = new URL(raw);
    if (u.protocol !== 'https:' || !IMAGE_HOSTS.has(u.hostname)) return null;
    if (/_blur$/i.test(u.searchParams.get('type') ?? '')) u.searchParams.set('type', BLUR_REPLACEMENT);
    return u.toString();
  } catch {
    return null;
  }
}

/**
 * 본문 사진을 등장 순서대로: <img>(data-lazy-src 우선)와 움직이는 사진(GIF).
 * 네이버는 GIF 를 <img> 없이 <video class="_gifmp4" data-gif-url="…gif?type=w800"> 로 그린다. data-gif-url 이 없는
 * <video>(일반 동영상)는 사진이 아니다.
 */
function imagesIn(html: string): { src: string; alt: string }[] {
  const out: { src: string; alt: string }[] = [];
  for (const m of html.matchAll(/<(img|video)\b[^<>]*>/gi)) {
    const src =
      m[1].toLowerCase() === 'img'
        ? normalizeImage(attr(m[0], 'data-lazy-src') || attr(m[0], 'src'))
        : normalizeImage(attr(m[0], 'data-gif-url'));
    if (src) out.push({ src, alt: attr(m[0], 'alt') ?? '' });
  }
  return out;
}

export function parsePostHtml(html: string): PostContent | null {
  const inner = containerInner(html);
  if (inner === null) return null;
  return { text: toText(inner), images: imagesIn(inner) };
}

export type Block = { type: 'h2' | 'p' | 'quote'; text: string } | { type: 'img'; src: string; alt: string };

// 순서 보존 파서가 읽는 SmartEditor ONE 클래스. 마크업이 바뀌면 여기만 고친다.
const SEL = {
  component: 'se-component',
  heading: 'se-sectionTitle',
  quote: 'se-quotation',
  /** 인용 중 장식 선 모양(quotation_line)은 도입 문장이라 일반 문단으로 본다. */
  quoteAsParagraph: 'se-l-quotation_line',
  /** 사진 컴포넌트. 안의 글(사진 설명 se-caption)은 사진 아래에 붙어 있으므로 사진 뒤에 둔다. */
  image: ['se-image', 'se-imageStrip', 'se-imageGroup'],
  skip: ['se-oglink', 'se-documentTitle', 'se-placesMap'],
} as const;

const hasClass = (classAttr: string, token: string) => new RegExp(String.raw`(?:^|\s)${token}(?:\s|$)`).test(classAttr);

/** from 이후 첫 se-component 여는 div 의 [시작, 끝(짝 맞는 </div> 뒤)] 와 class. 없으면 null. */
function nextComponent(html: string, from: number): { start: number; end: number; cls: string } | null {
  const open = new RegExp(String.raw`<div\b[^>]*\bclass\s*=\s*"([^"]*)"[^>]*>`, 'gi');
  open.lastIndex = from;
  for (let m = open.exec(html); m; m = open.exec(html)) {
    if (!hasClass(m[1], SEL.component)) continue;
    const tags = /<(\/?)div\b[^>]*>/gi;
    tags.lastIndex = m.index + m[0].length;
    let depth = 1;
    let end = html.length;
    for (let t = tags.exec(html); t; t = tags.exec(html)) {
      depth += t[1] ? -1 : 1;
      if (depth === 0) {
        end = t.index + t[0].length;
        break;
      }
    }
    return { start: m.index, end, cls: m[1] };
  }
  return null;
}

/** 본문을 등장 순서 그대로 h2/p/quote/img 블록으로 나눈다. 컨테이너가 없으면 null. */
export function parsePostBlocks(html: string): Block[] | null {
  const inner = containerInner(html);
  if (inner === null) return null;
  const blocks: Block[] = [];
  let pos = 0;
  for (let c = nextComponent(inner, pos); c; c = nextComponent(inner, pos)) {
    pos = c.end;
    if (SEL.skip.some((k) => hasClass(c.cls, k))) continue;
    const part = inner.slice(c.start, c.end);
    const lines = [...part.matchAll(/<p\b[^>]*>[\s\S]*?<\/p\s*>/gi)].map((m) => toText(m[0]));
    const paras = lines.filter(Boolean);
    const text: Block[] = [];
    if (hasClass(c.cls, SEL.heading)) {
      // 작가가 한 소제목을 소제목 컴포넌트 두 개로 나눠 쓰는 경우가 있다(예 "1. 첫 줄" + "둘째 줄").
      // 바로 앞 블록도 소제목이면 h2 하나로 잇는다.
      const prev = blocks[blocks.length - 1];
      if (paras.length && prev?.type === 'h2') prev.text += ` ${paras.join(' ')}`;
      else if (paras.length) text.push({ type: 'h2', text: paras.join(' ') });
    } else if (hasClass(c.cls, SEL.quote)) {
      if (paras.length) text.push({ type: hasClass(c.cls, SEL.quoteAsParagraph) ? 'p' : 'quote', text: paras.join('\n') });
    } else {
      // 네이버는 화면의 한 줄마다 문단(<p>)을 하나씩 만들고, 문단 사이 간격은 빈 문단(Enter 두 번)으로 띄운다.
      // 그래서 이어진 줄은 줄바꿈 하나로 묶고, 빈 문단에서만 새 문단을 시작한다.
      let run: string[] = [];
      for (const t of [...lines, '']) {
        if (t) run.push(t);
        else if (run.length) {
          text.push({ type: 'p', text: run.join('\n') });
          run = [];
        }
      }
    }
    const imgs = imagesIn(part).map((i): Block => ({ type: 'img', ...i }));
    // 사진 컴포넌트의 글은 사진 설명이므로 사진 뒤에, 그 밖의 컴포넌트는 글 → 사진 순서.
    if (SEL.image.some((k) => hasClass(c.cls, k))) blocks.push(...imgs, ...text);
    else blocks.push(...text, ...imgs);
  }
  return blocks;
}

export interface PostBlocks {
  /** 게시할 본문(등장 순서). */
  blocks: Block[];
  /** 원문 평문(source_text 저장·최소 길이 검사용). */
  text: string;
}

/**
 * 한 번 받은 HTML 로 순서 블록과 평문을 함께 만든다. 컨테이너가 없으면 null.
 * 네이버 구조가 바뀌어 글 블록이 하나도 잡히지 않으면 평문 전체를 p 하나로 두고 사진을 그 뒤에 붙인다(빈 본문 게시 방지).
 */
export function parsePost(html: string): PostBlocks | null {
  const flat = parsePostHtml(html);
  if (!flat) return null;
  let blocks = parsePostBlocks(html) ?? [];
  if (flat.text && !blocks.some((b) => b.type !== 'img')) {
    blocks = [{ type: 'p', text: flat.text }, ...flat.images.map((i): Block => ({ type: 'img', src: i.src, alt: i.alt }))];
  }
  return { blocks, text: flat.text };
}

/** 모바일 글 페이지를 한 번 받아 parsePost 한다. 비200·예외·시간 초과·5MB 초과·컨테이너 없음은 null. */
export async function fetchPostBlocks(
  blogId: string,
  logNo: string,
  deps: { fetch?: typeof fetch; timeoutMs?: number } = {},
): Promise<PostBlocks | null> {
  try {
    const res = await (deps.fetch ?? fetch)(POST_URL(blogId, logNo), {
      headers: { 'user-agent': UA, accept: 'text/html' },
      signal: AbortSignal.timeout(deps.timeoutMs ?? FETCH_TIMEOUT_MS),
      cache: 'no-store',
    });
    if (!res.ok) return null;
    const buf = await res.arrayBuffer();
    if (buf.byteLength > MAX_BYTES) return null;
    return parsePost(new TextDecoder('utf-8').decode(buf));
  } catch {
    return null;
  }
}

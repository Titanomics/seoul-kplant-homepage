// 순서 블록(naver.ts) → 워드프레스 블록 마크업(Task 12). 칼럼 = 원문 그대로(AI 재작성 없음) — 글자는 바꾸지 않고 이스케이프만 한다.
// 사진은 서버가 받아 둔 워드프레스 미디어(id·주소)로만 그린다. 미디어 지도에 없는 사진(받지 못한 것)은 넣지 않는다 — 네이버 주소를 직접 연결하지 않는다.
import type { Block } from './naver';

export interface MediaRef {
  id: number;
  url: string;
}

const esc = (s: string) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;');

/** 텍스트 → 이스케이프 + 문단 안 줄바꿈은 <br> 태그. */
const inline = (s: string) => esc(s).replace(/\r?\n/g, '<br>');

const norm = (s: string) => s.replace(/\s+/g, ' ').trim();

const paragraph = (text: string) => `<!-- wp:paragraph -->\n<p>${inline(text)}</p>\n<!-- /wp:paragraph -->`;

function block(b: Block, media: Map<string, MediaRef>): string | null {
  switch (b.type) {
    case 'h2':
      return `<!-- wp:heading -->\n<h2 class="wp-block-heading">${inline(b.text)}</h2>\n<!-- /wp:heading -->`;
    case 'p':
      return paragraph(b.text);
    case 'quote':
      return `<!-- wp:quote -->\n<blockquote class="wp-block-quote">${paragraph(b.text)}</blockquote>\n<!-- /wp:quote -->`;
    case 'img': {
      const m = media.get(b.src);
      if (!m || !Number.isInteger(m.id) || m.id <= 0) return null;
      const alt = esc(b.alt);
      const caption = alt ? `<figcaption class="wp-element-caption">${alt}</figcaption>` : '';
      return `<!-- wp:image {"id":${m.id},"sizeSlug":"full","linkDestination":"none"} -->\n<figure class="wp-block-image size-full"><img src="${esc(m.url)}" alt="${alt}" class="wp-image-${m.id}"/>${caption}</figure>\n<!-- /wp:image -->`;
    }
  }
}

/**
 * 블록 → 마크업(블록 사이 빈 줄). 첫 글 블록(사진이 아닌 첫 블록)이 제목과 같으면(공백 차이 무시) 지운다 — 네이버는 본문 첫머리에 제목을 되풀이한다.
 */
export function renderBlocks(title: string, blocks: Block[], media: Map<string, MediaRef>): string {
  const first = blocks.findIndex((b) => b.type !== 'img');
  const drop = first >= 0 && norm((blocks[first] as { text: string }).text) === norm(title) ? first : -1;
  return blocks
    .filter((_, i) => i !== drop)
    .map((b) => block(b, media))
    .filter((s): s is string => s !== null)
    .join('\n\n');
}

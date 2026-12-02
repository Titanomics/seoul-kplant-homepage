// Task 12 Step 1 — render.test.ts: 블록 → 워드프레스 블록 마크업(원문 그대로 — AI 재작성 없음). h2·p·quote·img 순서 보존 / 첫 글 블록 = 제목이면 제거 / 텍스트 이스케이프.
import { describe, expect, it } from 'vitest';
import type { Block } from '../src/naver';
import { renderBlocks } from '../src/render';

const P = (t: string) => `<!-- wp:paragraph -->\n<p>${t}</p>\n<!-- /wp:paragraph -->`;
const H2 = (t: string) => `<!-- wp:heading -->\n<h2 class="wp-block-heading">${t}</h2>\n<!-- /wp:heading -->`;
const QUOTE = (t: string) => `<!-- wp:quote -->\n<blockquote class="wp-block-quote">${P(t)}</blockquote>\n<!-- /wp:quote -->`;
const IMG = (id: number, url: string, alt: string) =>
  `<!-- wp:image {"id":${id},"sizeSlug":"full","linkDestination":"none"} -->\n<figure class="wp-block-image size-full"><img src="${url}" alt="${alt}" class="wp-image-${id}"/>${
    alt ? `<figcaption class="wp-element-caption">${alt}</figcaption>` : ''
  }</figure>\n<!-- /wp:image -->`;

const SRC_A = 'https://postfiles.pstatic.net/a.jpg?type=w966';
const SRC_B = 'https://mblogthumb-phinf.pstatic.net/b.jpg?type=w800';
const media = new Map([
  [SRC_A, { id: 11, url: 'http://127.0.0.1:9413/wp-content/uploads/2026/11/a.jpg' }],
  [SRC_B, { id: 12, url: 'http://127.0.0.1:9413/wp-content/uploads/2026/11/b.png' }],
]);

describe('renderBlocks', () => {
  it('h2·p·quote·img 순서를 그대로 블록 마크업으로(사진은 워드프레스 미디어 주소·id)', () => {
    const blocks: Block[] = [
      { type: 'h2', text: '소제목' },
      { type: 'p', text: '첫 문단' },
      { type: 'img', src: SRC_A, alt: '진료실' },
      { type: 'quote', text: '인용' },
      { type: 'img', src: SRC_B, alt: '' },
      { type: 'p', text: '끝 문단' },
    ];
    expect(renderBlocks('제목', blocks, media)).toBe(
      [
        H2('소제목'),
        P('첫 문단'),
        IMG(11, 'http://127.0.0.1:9413/wp-content/uploads/2026/11/a.jpg', '진료실'),
        QUOTE('인용'),
        IMG(12, 'http://127.0.0.1:9413/wp-content/uploads/2026/11/b.png', ''),
        P('끝 문단'),
      ].join('\n\n'),
    );
  });

  it('첫 글 블록이 제목과 같으면(공백 차이 무시) 지운다 — 사진이 앞에 있어도 첫 글 블록 기준, 두 번째부터는 그대로', () => {
    expect(renderBlocks('같은  제목', [{ type: 'p', text: '같은 제목' }, { type: 'p', text: '본문' }], media)).toBe(P('본문'));
    expect(
      renderBlocks('같은 제목', [{ type: 'img', src: SRC_A, alt: '' }, { type: 'h2', text: '같은 제목' }, { type: 'p', text: '같은 제목' }], media),
    ).toBe([IMG(11, 'http://127.0.0.1:9413/wp-content/uploads/2026/11/a.jpg', ''), P('같은 제목')].join('\n\n'));
    expect(renderBlocks('제목', [{ type: 'p', text: '다른 첫 문단' }], media)).toBe(P('다른 첫 문단'));
  });

  it('텍스트는 이스케이프한다 — <script> 는 글자로, 블록 주석 닫기(-->)도 깨지지 않음', () => {
    const html = renderBlocks('제목', [{ type: 'p', text: '<script>alert("x")</script> & -->' }], media);
    expect(html).toBe(P('&lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt; &amp; --&gt;'));
    expect(html).not.toMatch(/<script/i);
  });

  it('사진 대체 글·설명도 이스케이프', () => {
    expect(renderBlocks('제목', [{ type: 'img', src: SRC_A, alt: '"a"<b>' }], media)).toBe(
      IMG(11, 'http://127.0.0.1:9413/wp-content/uploads/2026/11/a.jpg', '&quot;a&quot;&lt;b&gt;'),
    );
  });

  it('문단 안 줄바꿈은 <br> 태그(글자 그대로의 <br> 아님), 인용도 같다', () => {
    expect(renderBlocks('제목', [{ type: 'p', text: '한 줄\n두 줄' }, { type: 'quote', text: '가\n나' }], media)).toBe(
      [P('한 줄<br>두 줄'), QUOTE('가<br>나')].join('\n\n'),
    );
  });

  it('워드프레스 미디어로 받지 못한 사진은 넣지 않는다 — 네이버 주소를 직접 연결하지 않음', () => {
    const html = renderBlocks('제목', [{ type: 'p', text: '앞' }, { type: 'img', src: 'https://postfiles.pstatic.net/none.jpg', alt: '' }], media);
    expect(html).toBe(P('앞'));
    expect(renderBlocks('제목', [{ type: 'img', src: SRC_A, alt: '' }], media)).not.toContain('pstatic.net');
  });
});

/**
 * `pnpm column-sync:golden` — 도구(TS) 파서가 사본에서 만든 결과를 tests/fixtures/golden.json 으로 쓴다(2026-11-29).
 * 워드프레스 안 예약 작업은 같은 일을 PHP 로 한다(kplant-core src/Columns/Source.php). 두 구현이 같은 결과를 내는지:
 *   - vitest(tests/golden.test.ts): 지금 TS 결과 == golden.json (TS 를 고치면 이 명령으로 다시 만들어야 통과)
 *   - PHP(kplant-core/tests/columns-sync.test.php): PHP 결과 == golden.json
 * 입력 = 실제 사본(RSS 2개·글 2개) + 까다로운 작은 글(엔티티·전각 공백·흐린 사진·GIF·링크 카드·이어진 소제목·버튼 안내문).
 */
import { readFileSync, writeFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { extractLogNo, parsePost } from './naver';
import { renderBlocks, type MediaRef } from './render';
import { parseRss } from './rss';

const FIXTURES = fileURLToPath(new URL('../tests/fixtures/', import.meta.url));
export const GOLDEN_PATH = resolve(FIXTURES, 'golden.json');

/** 사진 주소마다 가짜 미디어(등장 순서대로 1001, 1002 …). */
function fakeMedia(blocks: { type: string; src?: string }[]): Map<string, MediaRef> {
  const media = new Map<string, MediaRef>();
  for (const b of blocks) if (b.type === 'img' && b.src && !media.has(b.src)) media.set(b.src, { id: 1001 + media.size, url: `https://example.test/wp-content/uploads/m${1001 + media.size}.jpg` });
  return media;
}

/** 실제 사본이 덮지 못하는 모양을 작게 모은 글(네이버 SmartEditor ONE 마크업 모양). */
export const SYNTHETIC_HTML = [
  '<html><body><div class="se-viewer"><div class="se-main-container" id="x">',
  '<div class="se-component se-documentTitle"><div class="se-module"><p class="se-text-paragraph"><span>제목 되풀이</span></p></div></div>',
  '<div class="se-component se-text"><div class="se-module"><p class="se-text-paragraph"><span>합성 글 제목</span></p></div></div>',
  '<div class="se-component se-sectionTitle"><div><p><span>1. 첫 줄</span></p></div></div>',
  '<div class="se-component se-sectionTitle"><div><p><span>둘째 줄</span></p></div></div>',
  '<div class="se-component se-text"><div><p><span>A&amp;B &lt;태그&gt; &#x41;&#66; &quot;따옴표&quot; &apos;홑&apos; &nbsp;공백　전각 줄​바꿈﻿</span></p>',
  '<p><span>   둘째   줄  </span><br>셋째 줄</p><p></p><p>&#8203;</p><p>새 문단 &unknown; &#0; &#x110000;</p></div></div>',
  '<div class="se-component se-quotation se-l-quotation_line"><div><p>선 모양 인용은 문단</p></div></div>',
  '<div class="se-component se-quotation se-l-default"><div><p>진짜 인용 1</p><p>진짜 인용 2</p></div></div>',
  '<div class="se-component se-oglink"><div><p>링크 카드는 빼기</p><img src="https://postfiles.pstatic.net/og/card.jpg?type=w1"></div></div>',
  '<div class="se-component se-image"><div class="se-module"><img src="https://mblogthumb-phinf.pstatic.net/A/B.JPG?type=w80_blur" data-lazy-src="https://mblogthumb-phinf.pstatic.net/A/B.JPG?type=w80_blur" alt="흐린 &amp; 사진">',
  '<button type="button"><span class="se-blind">사진 확대</span></button><span class="se-blind">숨은 안내</span><div class="se-caption"><p>사진 설명</p></div></div></div>',
  '<div class="se-component se-image"><video class="_gifmp4" data-gif-url="https://mblogthumb-phinf.pstatic.net/G/anim.gif?type=w800" src="x.mp4"></video><video src="https://mblogthumb-phinf.pstatic.net/V/movie.mp4"></video></div>',
  '<div class="se-component se-image"><img src="https://mblogthumb-phinf.pstatic.net/D/dup.jpg?x=a+b&amp;type=w80_blur&amp;&amp;type=w966" alt="type 두 번·빈 조각"></div>',
  '<div class="se-component se-imageStrip"><img data-lazy-src="" src="https://blogfiles.pstatic.net/S/strip.png?type=w2" alt=\'홑따옴표 alt\'><img src="http://postfiles.pstatic.net/plain-http.jpg"><img src="https://evil.example/x.jpg"><img src="/relative.jpg"></div>',
  '<div class="se-component se-placesMap"><div><p>지도는 빼기</p></div></div>',
  '<div class="se-component se-text"><script>var x = "<p>스크립트</p>";</script><style>p{}</style><div><p>마지막 <b>굵게</b> 문단</p></div></div>',
  '</div></div></body></html>',
].join('');

export function buildGolden() {
  const rss: Record<string, ReturnType<typeof parseRss>> = {};
  const logNos: Record<string, string | null> = {};
  for (const name of ['samsungkplant-rss.xml', 'gfph-rss.xml']) {
    rss[name] = parseRss(readFileSync(resolve(FIXTURES, name), 'utf8'));
    for (const p of rss[name]) logNos[p.link] = extractLogNo(p.link);
  }
  const titleOf = (logNo: string) => Object.values(rss).flat().find((p) => extractLogNo(p.link) === logNo)?.title ?? '';
  const inputs: { name: string; title: string; html: string }[] = [
    ...['224369864613', '224163680094'].map((n) => ({ name: `post-${n}.html`, title: titleOf(n), html: readFileSync(resolve(FIXTURES, `post-${n}.html`), 'utf8') })),
    { name: 'synthetic', title: '합성 글 제목', html: SYNTHETIC_HTML },
  ];
  const posts = inputs.map(({ name, title, html }) => {
    const parsed = parsePost(html);
    const media = parsed ? fakeMedia(parsed.blocks) : new Map<string, MediaRef>();
    return {
      name,
      title,
      parsed,
      media: Object.fromEntries(media),
      rendered: parsed ? renderBlocks(title, parsed.blocks, media) : null,
      renderedNoMedia: parsed ? renderBlocks(title, parsed.blocks, new Map()) : null,
    };
  });
  const extra = ['https://blog.naver.com/samsungkplant/224383290780?fromRss=true', 'https://m.blog.naver.com/PostView.naver?blogId=x&logNo=123', 'https://blog.naver.com/x/abc', 'not a url'];
  for (const l of extra) logNos[l] = extractLogNo(l);
  return {
    note: 'pnpm column-sync:golden 이 만든다 — 손으로 고치지 않는다. TS(tools/column-sync)와 PHP(kplant-core Columns\\Source)가 같은 결과인지 대조용.',
    syntheticHtml: SYNTHETIC_HTML,
    rss,
    logNos,
    posts,
  };
}

export const goldenText = () => `${JSON.stringify(buildGolden(), null, 2)}\n`;

if (process.argv[1] && fileURLToPath(import.meta.url) === resolve(process.argv[1])) {
  writeFileSync(GOLDEN_PATH, goldenText());
  console.log(`썼다: ${GOLDEN_PATH}`);
}

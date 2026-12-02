// 2026-11-29 — TS 파서 결과 == tests/fixtures/golden.json. PHP(kplant-core Columns\Source)도 같은 파일과 대조한다(tests/columns-sync.test.php).
// 실패하면: TS 파서를 일부러 고쳤다면 `pnpm column-sync:golden` 으로 다시 만들고, PHP 쪽도 같은 결과가 나오게 고친 뒤 pnpm test:php.
import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import { GOLDEN_PATH, buildGolden, goldenText } from '../src/golden';

describe('golden.json — TS 파서 결과 고정(PHP 대조 기준)', () => {
  it('지금 TS 결과와 같다', () => {
    expect(readFileSync(GOLDEN_PATH, 'utf8')).toBe(goldenText());
  });
  it('입력이 실제로 덮는 것 — 사본 RSS 50+50건·글 2편 사진·합성 글(인용·흐린 사진 w800·GIF·소제목 잇기·링크 카드 제외)', () => {
    const g = buildGolden();
    expect(g.rss['samsungkplant-rss.xml']).toHaveLength(50);
    expect(g.rss['gfph-rss.xml']).toHaveLength(50);
    const syn = g.posts.find((p) => p.name === 'synthetic')!;
    const types = syn.parsed!.blocks.map((b) => b.type);
    expect(types).toContain('quote');
    expect(types).toContain('h2');
    const imgs = syn.parsed!.blocks.filter((b) => b.type === 'img') as { src: string }[];
    expect(imgs.map((i) => i.src)).toEqual([
      'https://mblogthumb-phinf.pstatic.net/A/B.JPG?type=w800',
      'https://mblogthumb-phinf.pstatic.net/G/anim.gif?type=w800',
      'https://mblogthumb-phinf.pstatic.net/D/dup.jpg?x=a+b&type=w800',
      'https://blogfiles.pstatic.net/S/strip.png?type=w2',
    ]);
    expect(syn.rendered).not.toContain('링크 카드');
    const real = g.posts.filter((p) => p.name.startsWith('post-'));
    expect(real.map((p) => p.parsed !== null)).toEqual([true, true]);
    expect(real.some((p) => p.parsed!.text.length >= 300)).toBe(true); // 긴 글 1편(게시 대상) + 짧은 사진 글 1편(empty-body)
  });
});

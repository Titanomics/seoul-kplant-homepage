// Task 12 Step 1 — rss.test.ts: 네이버 공개 RSS 사본(gfph, 2026-11-16 GET 한 번) 50건·분류(category), 분류 없는 항목 null.
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { describe, expect, it } from 'vitest';
import { parseRss } from '../src/rss';

const xml = readFileSync(fileURLToPath(new URL('./fixtures/gfph-rss.xml', import.meta.url)), 'utf8');

const item = (inner: string) => `<rss><channel><item>${inner}</item></channel></rss>`;

describe('parseRss — 사본', () => {
  const posts = parseRss(xml);

  it('50건, 모두 제목·원문 주소(추적 쿼리 없음)·ISO 시각', () => {
    expect(posts).toHaveLength(50);
    for (const p of posts) {
      expect(p.title.length).toBeGreaterThan(0);
      expect(p.link).toMatch(/^https:\/\/blog\.naver\.com\/gfph\/\d+$/);
      expect(p.pubDate).toMatch(/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.000Z$/);
    }
  });

  it('첫 글: 제목·주소·시각(+0900 → UTC)·분류', () => {
    expect(posts[0]).toEqual({
      title: '이제 다시 시작하고 싶다',
      link: 'https://blog.naver.com/gfph/224410527296',
      pubDate: '2026-09-13T13:58:28.000Z',
      category: '짐을 풀지 못한 사람',
    });
  });

  it('분류 값: 앞뒤 공백을 지우고 블로그 분류 이름 그대로(9종)', () => {
    const counts = new Map<string | null, number>();
    for (const p of posts) counts.set(p.category, (counts.get(p.category) ?? 0) + 1);
    expect(Object.fromEntries([...counts].sort(([a], [b]) => String(a).localeCompare(String(b))))).toEqual({
      'About 성조숙증': 9,
      'About 아이들의 홈케어': 1,
      'About 우리 아이 건강': 2,
      "닥터고's 영양, 건강, 운동": 2,
      '성장클리닉 10cm 더 키우기': 3,
      '열어 놓은 일기장': 13,
      '의사로서의작은주장': 3,
      '짐을 풀지 못한 사람': 12,
      "푸우's 에세이 ~~~ 길": 5,
    });
  });

  it('제목의 따옴표·말줄임표는 그대로(CDATA)', () => {
    expect(posts.find((p) => p.link.endsWith('/224369864613'))).toEqual({
      title: `"퇴근한 의사 대신 다른 의사가 진료"… 소아과 원장이 제안한 '의원 타임셰어링'`,
      link: 'https://blog.naver.com/gfph/224369864613',
      pubDate: '2026-08-06T03:07:07.000Z',
      category: '의사로서의작은주장',
    });
  });
});

describe('parseRss — 합성', () => {
  const base = '<title>글</title><link>https://blog.naver.com/gfph/1?fromRss=true&amp;trackingCode=rss</link><pubDate>Mon, 16 Nov 2026 09:00:00 +0900</pubDate>';

  it('분류 태그가 없으면 null', () => {
    expect(parseRss(item(base))).toEqual([{ title: '글', link: 'https://blog.naver.com/gfph/1', pubDate: '2026-11-16T00:00:00.000Z', category: null }]);
  });
  it('분류가 비었거나 공백뿐이면 null', () => {
    expect(parseRss(item(`${base}<category><![CDATA[]]></category>`))[0].category).toBeNull();
    expect(parseRss(item(`${base}<category>  </category>`))[0].category).toBeNull();
  });
  it('분류 엔티티는 풀고, 안쪽 공백은 하나로', () => {
    expect(parseRss(item(`${base}<category>A &amp;  B</category>`))[0].category).toBe('A & B');
  });
  it('제목·주소·시각 중 하나라도 없거나 주소가 네이버 블로그가 아니면 건너뛴다', () => {
    expect(parseRss(item('<title>글</title><pubDate>Mon, 16 Nov 2026 09:00:00 +0900</pubDate>'))).toEqual([]);
    expect(parseRss(item('<title>글</title><link>https://blog.naver.com/gfph/1</link><pubDate>아님</pubDate>'))).toEqual([]);
    expect(parseRss(item('<title>글</title><link>https://evil.example.com/gfph/1</link><pubDate>Mon, 16 Nov 2026 09:00:00 +0900</pubDate>'))).toEqual([]);
    expect(parseRss(item('<title>글</title><link>http://blog.naver.com/gfph/1</link><pubDate>Mon, 16 Nov 2026 09:00:00 +0900</pubDate>'))).toEqual([]);
  });
});

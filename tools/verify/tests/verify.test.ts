/**
 * Task 14 Step 1 — 크롤러 눈 검증(pnpm verify) fixture 판정.
 * 계획: 화면 FAQ 3·스키마 2 → 실패 1 / 본문 텍스트에 `<br />` → 실패 / 다른 병원 이름 → 실패 / 본문 안 깨진 내부 링크 1개 → 실패 /
 *       title 70자 → 경고(실패 아님) / 정상 fixture → 실패 0. 그 밖에 Interfaces 의 항목(사이트맵 전 URL 200·title 고유·canonical·h1 1개·
 *       JSON-LD 파싱·img alt·robots 봇 11·llms 200·없는 주소 404·RSS 200)을 하나씩 망가뜨려 그 항목만 실패하는지 본다.
 */
import { LEAK_SAMPLE, LEAK_TERMS, PLACEHOLDER_TERMS } from '../../ad-rules/leak';
import { describe, expect, it } from 'vitest';
import { runVerify, type VerifyResult } from '../src/crawl';
import { BASE, BOTS, buildSite, fakeFetch, pad, renderPage, type Seen, type SiteOptions } from './fixtures/site';

const run = async (o: SiteOptions = {}, seen: Seen[] = []): Promise<VerifyResult> => runVerify(BASE, { fetchImpl: fakeFetch(buildSite(o), seen), concurrency: 2 });
const fails = (r: VerifyResult) => r.issues.filter((i) => i.level === 'fail');
const warns = (r: VerifyResult) => r.issues.filter((i) => i.level === 'warn');
const checksOf = (list: { check: string }[]) => list.map((i) => i.check);

describe('정상 fixture', () => {
  it('실패 0·경고 0, 사이트맵 4쪽·링크 검사', async () => {
    const seen: Seen[] = [];
    const r = await run({}, seen);
    expect(fails(r), JSON.stringify(fails(r), null, 1)).toEqual([]);
    expect(warns(r), JSON.stringify(warns(r), null, 1)).toEqual([]);
    expect(r.summary.sitemapUrls).toBe(4);
    expect(r.pages.map((p) => p.url).sort()).toEqual(['/', '/implant/', '/implant/height/', '/notices/'].map((p) => BASE + p).sort());
    // robots 가 막은 주소(/consult/?mod=editor)·바깥 주소·tel:·#조각은 요청하지 않는다.
    expect(seen.some((s) => s.url.includes('mod=editor'))).toBe(false);
    expect(seen.every((s) => s.url.startsWith(BASE))).toBe(true);
    // 쿠키·자바스크립트 없는 크롤러 눈: 쿠키 머리를 보내지 않는다.
    expect(seen.every((s) => !('cookie' in s.headers))).toBe(true);
    // 그림 링크·RSS 도 내부 링크로 200 확인
    expect(r.links.find((l) => l.url === `${BASE}/feed/`)?.status).toBe(200);
  });
});

describe('계획 Step 1 fixture', () => {
  it('화면 FAQ 3·스키마 2 → 실패 1', async () => {
    const r = await run({
      pages: {
        '/implant/height/': {
          faqSchema: [
            ['진료 예약이 필요한가요?', '예약 없이 오셔도 됩니다.'],
            ['주차할 수 있나요?', '건물 주차장을 쓰실 수 있습니다.'],
          ],
        },
      },
    });
    expect(checksOf(fails(r))).toEqual(['faq']);
    expect(fails(r)[0].url).toBe(`${BASE}/implant/height/`);
  });

  it('FAQ 글자가 다르면(개수 같음) 실패 1', async () => {
    const r = await run({
      pages: {
        '/implant/height/': {
          faqSchema: [
            ['진료 예약이 필요한가요?', '예약 없이 오셔도 됩니다.'],
            ['주차할 수 있나요?', '주차는 안 됩니다.'],
            ['일요일에도 진료하나요?', '진료시간 안내 페이지를 확인해 주세요.'],
          ],
        },
      },
    });
    expect(checksOf(fails(r))).toEqual(['faq']);
  });

  it('스키마 FAQ 만 있고 화면 FAQ 가 없으면 실패', async () => {
    const r = await run({ pages: { '/implant/': { faqSchema: [['질문', '답']] } } });
    expect(checksOf(fails(r))).toEqual(['faq']);
  });

  it('본문 텍스트에 <br /> 문자 그대로 → 실패', async () => {
    const r = await run({ pages: { '/implant/': { body: '<p>첫 줄&lt;br /&gt;둘째 줄</p>' } } });
    expect(checksOf(fails(r))).toEqual(['forbidden']);
    expect(fails(r)[0].detail).toContain('<br />');
  });

  it('본문 텍스트에 <br> 문자 그대로 → 실패', async () => {
    const r = await run({ pages: { '/implant/': { body: '<p>첫 줄&lt;br&gt;둘째 줄</p>' } } });
    expect(checksOf(fails(r))).toEqual(['forbidden']);
  });

  it('진짜 줄바꿈 태그 <br />·스크립트·스타일 안 글자는 실패 아님', async () => {
    const r = await run({ pages: { '/implant/': { body: '<p>첫 줄<br />둘째 줄<br>셋째</p>' } } });
    expect(fails(r)).toEqual([]);
  });

  it('다른 병원 이름 → 실패', async () => {
    const r = await run({ pages: { '/notices/': { body: `<p>${LEAK_SAMPLE} 원장</p>` } } });
    expect(checksOf(fails(r))).toEqual(['forbidden']);
    expect(fails(r)[0].detail).toContain(LEAK_SAMPLE);
  });

  it.each([...PLACEHOLDER_TERMS, ...LEAK_TERMS.filter((t) => t !== LEAK_SAMPLE && !t.endsWith('  '))])('금지 문자열 %s(속성·JSON-LD 포함) → 실패', async (s) => {
    const r = await run({ pages: { '/implant/': { imgs: [`<img src="/wp-content/uploads/logo.webp" alt="로고 ${s}">`] } } });
    expect(checksOf(fails(r))).toEqual(['forbidden']);
  });

  it('JSON-LD 안 유니코드 이스케이프 금지 문자열(\\ubc15\\ud76c\\uc2b9)도 실패', async () => {
    const ld = JSON.stringify({ '@context': 'https://schema.org', '@type': 'Person', name: 'X' }).replace('"X"', '"\\ubc15\\ud76c\\uc2b9"');
    const r = await run({ pages: { '/implant/': { ld: [ld] } } });
    expect(checksOf(fails(r))).toEqual(['forbidden']);
  });

  it('본문 안 깨진 내부 링크 1개 → 실패 1', async () => {
    const r = await run({ pages: { '/implant/': { body: '<p><a href="/implant/missing/">없는 쪽</a></p>' } } });
    expect(checksOf(fails(r))).toEqual(['link']);
    expect(fails(r)[0].detail).toContain('404');
    expect(fails(r)[0].detail).toContain('/implant/missing/');
    expect(fails(r)[0].detail).toContain(`${BASE}/implant/`); // 어느 쪽에서 나왔는지
  });

  it('내부 링크가 301 이면 실패(최종 주소로 고쳐 걸어야 함)', async () => {
    const r = await run({
      pages: { '/implant/': { body: '<p><a href="/old/">옛 주소</a></p>' } },
      override: { '/old/': { status: 301, type: 'text/html', body: '', location: `${BASE}/implant/` } },
    });
    expect(checksOf(fails(r))).toEqual(['link']);
    expect(fails(r)[0].detail).toContain('301');
  });

  it('title 70자 → 경고(실패 아님)', async () => {
    const r = await run({ pages: { '/implant/': { title: pad('긴 제목', 70) } } });
    expect(fails(r)).toEqual([]);
    expect(checksOf(warns(r))).toEqual(['title-length']);
    expect(warns(r)[0].detail).toContain('70');
  });

  it('description 120자 → 경고(실패 아님), 없으면 경고', async () => {
    const short = await run({ pages: { '/implant/': { description: pad('짧은 설명', 120) } } });
    expect(fails(short)).toEqual([]);
    expect(checksOf(warns(short))).toEqual(['description-length']);
    const none = await run({ pages: { '/implant/': { description: null } } });
    expect(fails(none)).toEqual([]);
    expect(checksOf(warns(none))).toEqual(['description-length']);
  });
});

describe('Interfaces 항목 하나씩', () => {
  it('title 이 두 쪽에서 같으면 실패(고유)', async () => {
    const t = pad('같은 제목', 55);
    const r = await run({ pages: { '/implant/': { title: t }, '/notices/': { title: t } } });
    expect(checksOf(fails(r))).toEqual(['title-unique']);
  });

  it('쿼리 사본(/notices/?pageid=2, canonical=/notices/, 같은 title·짧은 description)은 실패·경고 0', async () => {
    const t = pad('페이지 /notices/', 55);
    const r = await run({
      pages: { '/notices/': { title: t, body: '<p><a href="/notices/?pageid=2">2쪽</a></p>' } },
      override: {
        '/notices/?pageid=2': {
          status: 200,
          type: 'text/html; charset=UTF-8',
          body: renderPage({ path: '/notices/?pageid=2', canonical: `${BASE}/notices/`, title: t, description: '짧음' }),
        },
      },
    });
    expect(r.pages.some((p) => p.url === `${BASE}/notices/?pageid=2`)).toBe(true);
    expect(fails(r)).toEqual([]);
    expect(warns(r)).toEqual([]);
  });

  it('쿼리 사본의 canonical 이 엉뚱한 주소면 실패', async () => {
    const r = await run({
      pages: { '/notices/': { body: '<p><a href="/notices/?pageid=2">2쪽</a></p>' } },
      override: { '/notices/?pageid=2': { status: 200, type: 'text/html', body: renderPage({ path: '/notices/?pageid=2', canonical: `${BASE}/implant/` }) } },
    });
    expect(checksOf(fails(r))).toEqual(['canonical']);
  });

  it('canonical 이 다른 주소·없음 → 실패', async () => {
    const other = await run({ pages: { '/implant/': { canonical: `${BASE}/` } } });
    expect(checksOf(fails(other))).toEqual(['canonical']);
    const none = await run({ pages: { '/implant/': { canonical: null } } });
    expect(checksOf(fails(none))).toEqual(['canonical']);
  });

  it('h1 0개·2개 → 실패', async () => {
    expect(checksOf(fails(await run({ pages: { '/implant/': { h1s: [] } } })))).toEqual(['h1']);
    expect(checksOf(fails(await run({ pages: { '/implant/': { h1s: ['하나', '둘'] } } })))).toEqual(['h1']);
  });

  it('JSON-LD 파싱 실패 → 실패', async () => {
    const r = await run({ pages: { '/implant/': { ld: ['{"@type": "WebPage",'] } } });
    expect(checksOf(fails(r))).toEqual(['jsonld']);
  });

  it('홈 팝업 그림 alt 가 비면 실패 popup-alt(팝업 밖 alt="" 장식 그림은 통과)', async () => {
    const popup = (alt: string) =>
      `<div class="kplant-popups" data-kplant-popups hidden><section class="kplant-popup" id="kplant-popup-7" role="dialog" aria-modal="false" aria-labelledby="kplant-popup-7-title" data-kplant-popup="7" data-start="" data-end="2026-12-31"><h2 id="kplant-popup-7-title">12월 진료일정</h2><a class="kplant-popup__media" href="/notices/"><img src="/wp-content/uploads/p.png" alt="${alt}"></a></section></div>`;
    const bad = await run({ pages: { '/': { body: `<p>홈</p>${popup('')}` } } });
    expect(checksOf(fails(bad))).toEqual(['popup-alt']);
    const ok = await run({ pages: { '/': { body: `<p>홈</p>${popup('12월 25일 휴진')}` } } });
    expect(fails(ok)).toEqual([]);
  });

  it('img alt 없음 → 실패, alt="" 는 장식 그림으로 통과', async () => {
    const none = await run({ pages: { '/implant/': { imgs: ['<img src="/wp-content/uploads/logo.webp">'] } } });
    expect(checksOf(fails(none))).toEqual(['img-alt']);
    const empty = await run({ pages: { '/implant/': { imgs: ['<img src="/wp-content/uploads/logo.webp" alt="">'] } } });
    expect(fails(empty)).toEqual([]);
  });

  it('사이트맵 URL 이 200 아님 → 실패', async () => {
    const r = await run({ extraSitemapUrls: [`${BASE}/gone/`] });
    expect(checksOf(fails(r))).toEqual(['sitemap-url']);
  });

  it('robots 에 봇 하나(Yeti) 빠짐 → 실패 1', async () => {
    const r = await run({ robotsBots: BOTS.filter((b) => b !== 'Yeti') });
    expect(checksOf(fails(r))).toEqual(['robots']);
    expect(fails(r)[0].detail).toContain('Yeti');
  });

  it('llms.txt 200 아님 → 실패', async () => {
    const r = await run({ llmsStatus: 404 });
    expect(checksOf(fails(r))).toEqual(['llms']);
  });

  it('없는 주소가 200 → 실패(404 여야 함)', async () => {
    const r = await run({ unknownStatus: 200 });
    expect(checksOf(fails(r))).toContain('not-found');
  });

  it('RSS 200 아님 → 실패', async () => {
    const r = await run({ feedStatus: 500 });
    expect(checksOf(fails(r))).toContain('rss');
  });
});

// 2026-11-26 코디네이터(최종 미리보기): 홈 <title> "서울케이플란트치과 -"·홈 /page/2/ "… Page 2 of 2 -"·홈 rel=next.
describe('홈 제목·홈 쪽 나눔', () => {
  const page2 = (status: number, location = '') => ({ '/page/2/': { status, type: 'text/html; charset=UTF-8', body: '', location } });

  it('title 끝에 구분자만("서울케이플란트치과 -") → 실패 title-sep', async () => {
    const r = await run({ pages: { '/': { title: '서울케이플란트치과 -' } } });
    expect(checksOf(fails(r))).toEqual(['title-sep']);
    expect(fails(r)[0].url).toBe(`${BASE}/`);
  });

  it.each(['- 서울케이플란트치과', '서울케이플란트치과 |', '서울케이플란트치과 —'])('앞·끝 구분자 %s → 실패', async (t) => {
    const r = await run({ pages: { '/implant/': { title: t } } });
    expect(checksOf(fails(r))).toEqual(['title-sep']);
  });

  it('가운데 구분자(쪽 이름 - 사이트 이름)·가운데점 낱말은 통과', async () => {
    const r = await run({ pages: { '/': { title: pad('내 가족의 치료를 믿고 맡길 수 있는 치과가 되겠습니다 - 서울케이플란트치과', 55) }, '/implant/': { title: pad('진료시간·오시는 길·주차 - 시험 병원', 55) } } });
    expect(fails(r)).toEqual([]);
  });

  it('title 에 영어 쪽 번호 "Page 2 of 2" → 실패 title-page-en', async () => {
    const r = await run({ pages: { '/notices/': { title: pad('공지사항 Page 2 of 2 - 시험 병원', 55) } } });
    expect(checksOf(fails(r))).toEqual(['title-page-en']);
  });

  it('홈에 rel=next → 실패 home-paged, 다른 목록의 rel=next 는 통과', async () => {
    const r = await run({ pages: { '/': { body: `<link rel="next" href="${BASE}/page/2/" /><p>홈 본문 <a href="/implant/height/">키 성장 안내</a></p>` } } });
    // 2026-12-03: 머리의 rel=next 주소도 따라간다 — 홈 /page/2/ 는 홈으로 301 이라 link 실패도 함께 난다.
    expect(checksOf(fails(r))).toEqual(['home-paged', 'link']);
    const ok = await run({
      pages: { '/notices/': { body: `<link rel="next" href="${BASE}/notices/page/2/" /><p>목록</p>` } },
      // 다음 쪽 주소도 따라가므로(2026-12-03) 200 으로 답하게 둔다(본문 검사는 하지 않는 형식).
      override: { '/notices/page/2/': { status: 200, type: 'text/plain; charset=UTF-8', body: '목록 2쪽' } },
    });
    expect(fails(ok)).toEqual([]);
  });

  it('홈 /page/2/ = 200(홈 사본) → 실패 home-paged · 다른 곳으로 301 → 실패', async () => {
    const r = await run({ override: page2(200) });
    expect(checksOf(fails(r))).toEqual(['home-paged']);
    expect(fails(r)[0].url).toBe(`${BASE}/page/2/`);
    const elsewhere = await run({ override: page2(301, `${BASE}/notices/`) });
    expect(checksOf(fails(elsewhere))).toEqual(['home-paged']);
    const temp = await run({ override: page2(302, `${BASE}/`) });
    expect(checksOf(fails(temp))).toEqual(['home-paged']);
  });

  it('홈 /page/2/ = 홈으로 301(절대·상대 주소)·404 → 통과', async () => {
    for (const o of [page2(301, `${BASE}/`), page2(301, '/'), page2(404)]) {
      const r = await run({ override: o });
      expect(fails(r), JSON.stringify(o)).toEqual([]);
    }
  });
});

describe('2026-12-03 — 머리의 <link>(RSS·canonical·이전/다음)도 내부 링크', () => {
  it('RSS alternate·canonical·next 는 따라가고, 스타일·API·RSD·바깥 주소는 뺀다', async () => {
    const { internalLinks } = await import('../src/checks');
    const html = `<html><head>
      <link rel="alternate" type="application/rss+xml" title="공지사항 Category Feed" href="https://x.test/notices/feed/" />
      <link rel="canonical" href="https://x.test/notices/" />
      <link rel="next" href="https://x.test/notices/page/2/" />
      <link rel="stylesheet" href="https://x.test/wp-content/themes/kplant/assets/css/site.css" />
      <link rel="alternate" title="JSON" type="application/json" href="https://x.test/wp-json/wp/v2/categories/2" />
      <link rel="EditURI" type="application/rsd+xml" href="https://x.test/xmlrpc.php?rsd" />
      <link rel="alternate" type="application/rss+xml" href="https://other.test/feed/" />
      </head><body><a href="/about/">병원소개</a></body></html>`;
    expect(internalLinks(html, 'https://x.test/notices/', 'https://x.test').sort()).toEqual(
      ['https://x.test/about/', 'https://x.test/notices/', 'https://x.test/notices/feed/', 'https://x.test/notices/page/2/'].sort(),
    );
  });

  it('옛 주소 목록 = redirects.csv 의 30줄, 모두 /sub/….php', async () => {
    const { oldUrls } = await import('../src/cli');
    const urls = oldUrls();
    expect(urls).toHaveLength(30);
    expect(urls.every((u) => /^\/sub\/[\w/]+\.php$/.test(u))).toBe(true);
  });
});


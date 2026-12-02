// Task 12 — HS columns 브랜치 tests/unit/columns-naver.test.ts 이식. 합성 HTML 시험은 그대로, 픽스처 시험은 이 병원 블로그(gfph) 실제 글 사본 2건으로 바꿨다.
// 픽스처(2026-11-16 공개 GET 한 번): post-224369864613.html = 글만(1,337자, 첫 문단 = 제목) · post-224163680094.html = 사진 1장 + 짧은 글(75자).
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { describe, expect, it } from 'vitest';
import { extractLogNo, fetchPostBlocks, MIN_SOURCE_CHARS, parsePost, parsePostBlocks, parsePostHtml, POST_URL } from '../src/naver';

const fixture = (name: string) => readFileSync(fileURLToPath(new URL(`./fixtures/${name}`, import.meta.url)), 'utf8');
const TEXT = fixture('post-224369864613.html');
const PHOTO = fixture('post-224163680094.html');
const TEXT_TITLE = `"퇴근한 의사 대신 다른 의사가 진료"… 소아과 원장이 제안한 '의원 타임셰어링'`;
const PHOTO_SRC =
  'https://mblogthumb-phinf.pstatic.net/MjAyNjAxMjlfNzMg/MDAxNzY5NjQ1OTE0Njk3.HpJK0-FSK02POIe6ze4sMDSYSTX2cj12alUpMdyFYcog.t3Cn1oJosV0BoBCkf23PXsh1DvTUr666Apyp1PKmaHsg.JPEG/L1000430.JPG?type=w800';

describe('columns/naver', () => {
  it('POST_URL 은 모바일 PostView 주소', () => {
    expect(POST_URL('b', '1')).toBe('https://m.blog.naver.com/PostView.naver?blogId=b&logNo=1');
  });
  it('logNo 를 뽑는다', () => {
    expect(extractLogNo('https://blog.naver.com/gfph/224369864613?fromRss=true')).toBe('224369864613');
    expect(extractLogNo('https://blog.naver.com/gfph?fromRss=true')).toBeNull();
  });
  it('최소 본문 길이 = 300자(계획 Global Constraints)', () => {
    expect(MIN_SOURCE_CHARS).toBe(300);
  });
  it('글 픽스처: 본문 1,300자 이상, 태그·폭 없는 공백 없음, 사진 없음', () => {
    const c = parsePostHtml(TEXT)!;
    expect(c.text.length).toBeGreaterThan(1300);
    expect(c.text).not.toMatch(/<\/?[a-z][^>]*>|​/i);
    expect(c.text).not.toMatch(/\n{3,}/);
    expect(c.images).toEqual([]);
  });
  it('사진 픽스처: 사진 1장(지연 로딩 원본 w800, 허용 호스트)과 75자 짧은 글', () => {
    const c = parsePostHtml(PHOTO)!;
    expect(c.images).toEqual([{ src: PHOTO_SRC, alt: '' }]);
    expect(c.text.length).toBeLessThan(MIN_SOURCE_CHARS);
    expect(c.text).toContain('펄펄 나는 저 꾀꼬리');
  });
  it('링크 미리보기 카드와 이미지 뷰어 UI 문구는 본문에서 뺀다', () => {
    expect(parsePostHtml(PHOTO)!.text).not.toMatch(/Previous image|Next image/);
    const cap = parsePostHtml('<div class="se-main-container"><div class="se-component se-oglink"><div class="x">카드</div></div><p>본문</p><div class="se-caption"><p>사진 설명</p></div></div>')!;
    expect(cap.text).toBe('본문\n\n사진 설명');
  });
  it('data-lazy-src 를 우선하고 허용 호스트만 남긴다. 크기(type)는 페이지 값 그대로, 흐린 자리표시(w80_blur)만 w800', () => {
    const html = `<div class="se-main-container"><p class="se-text-paragraph">가&nbsp;나​</p><p class="se-text-paragraph">다</p>
<img src="https://blogfiles.pstatic.net/a.jpg?type=w80_blur" data-lazy-src="https://blogfiles.pstatic.net/a.jpg?type=w800" alt="x">
<img src="https://postfiles.pstatic.net/b.jpg?type=w966">
<img src="https://evil.example.com/c.jpg">
<img src="https://mblogthumb-phinf.pstatic.net/d.jpg?type=w80_blur"></div><div>밖</div>`;
    const c = parsePostHtml(html)!;
    expect(c.text).toBe('가 나\n\n다');
    expect(c.images).toEqual([
      { src: 'https://blogfiles.pstatic.net/a.jpg?type=w800', alt: 'x' },
      { src: 'https://postfiles.pstatic.net/b.jpg?type=w966', alt: '' },
      { src: 'https://mblogthumb-phinf.pstatic.net/d.jpg?type=w800', alt: '' },
    ]);
  });
  it('컨테이너가 없으면 null', () => {
    expect(parsePostHtml('<html><body>x</body></html>')).toBeNull();
  });
  it('fetchPostBlocks 는 비200·예외·본문 컨테이너 없음에 null', async () => {
    expect(await fetchPostBlocks('b', '1', { fetch: async () => new Response('', { status: 500 }) })).toBeNull();
    expect(await fetchPostBlocks('b', '1', { fetch: async () => { throw new Error('x'); } })).toBeNull();
    expect(await fetchPostBlocks('b', '1', { fetch: async () => new Response('<html></html>') })).toBeNull();
  });
  it('fetchPostBlocks 는 모바일 UA 와 PostView 주소로 한 번만 요청한다', async () => {
    const seen: { url: string; ua: string | null }[] = [];
    const f = (async (url: string, init?: RequestInit) => {
      seen.push({ url, ua: new Headers(init?.headers).get('user-agent') });
      return new Response(TEXT);
    }) as unknown as typeof fetch;
    await fetchPostBlocks('gfph', '224369864613', { fetch: f });
    expect(seen).toEqual([
      {
        url: 'https://m.blog.naver.com/PostView.naver?blogId=gfph&logNo=224369864613',
        ua: 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X)',
      },
    ]);
  });
  it('fetchPostBlocks 는 timeoutMs 가 지나면 null', async () => {
    const hang = ((_url: string, init?: RequestInit) =>
      new Promise((_res, rej) => {
        init?.signal?.addEventListener('abort', () => rej(init.signal!.reason));
      })) as unknown as typeof fetch;
    expect(await fetchPostBlocks('b', '1', { fetch: hang, timeoutMs: 10 })).toBeNull();
  });
  it('fetchPostBlocks 는 5MB 를 넘는 본문이면 null', async () => {
    const big = `<div class="se-main-container">${'가'.repeat(2_000_000)}</div>`;
    expect(await fetchPostBlocks('b', '1', { fetch: async () => new Response(big) })).toBeNull();
  });
  it('fetchPostBlocks 성공: 순서 블록과 평문(parsePostHtml 과 같은 값)을 함께 준다', async () => {
    const c = (await fetchPostBlocks('b', '1', { fetch: async () => new Response(TEXT, { status: 200 }) }))!;
    expect(c.text).toBe(parsePostHtml(TEXT)!.text);
    expect(c.blocks).toEqual(parsePostBlocks(TEXT));
  });
});

describe('columns/naver parsePostBlocks', () => {
  const comp = (cls: string, inner: string) => `<div class="se-component ${cls}"><div class="se-component-content">${inner}</div></div>`;
  const para = (t: string) => `<p class="se-text-paragraph"><span>${t}</span></p>`;
  const wrap = (body: string) => `<html><body><div class="se-main-container">${body}</div></body></html>`;

  it('글 픽스처: 첫 블록은 제목과 같은 p(문서 제목 컴포넌트는 건너뜀), 둘째 블록은 기사 첫 문단', () => {
    const b = parsePostBlocks(TEXT)!;
    expect(b[0]).toEqual({ type: 'p', text: TEXT_TITLE });
    expect(b[1].type).toBe('p');
    expect((b[1] as { text: string }).text.startsWith('(뉴스메이커=이영수 기자)')).toBe(true);
    expect(b.every((x) => x.type !== 'img')).toBe(true);
  });
  it('사진 픽스처: 사진 → 글 순서(사진 컴포넌트 다음 글 컴포넌트)', () => {
    expect(parsePostBlocks(PHOTO)).toEqual([
      { type: 'img', src: PHOTO_SRC, alt: '' },
      { type: 'p', text: '翩翩黃鳥 / 펄펄 나는 저 꾀꼬리\n雌雄相依 / 암수 서로 정답구나\n念我之獨 / 외롭구나 이내 몸은\n誰其與歸 / 뉘와 함께 돌아갈꼬' },
    ]);
  });
  it('픽스처: 이미지 순번이 parsePostHtml 의 순번과 같다', () => {
    for (const fx of [TEXT, PHOTO]) {
      const srcs = parsePostBlocks(fx)!.flatMap((x) => (x.type === 'img' ? [x.src] : []));
      expect(srcs).toEqual(parsePostHtml(fx)!.images.map((i) => i.src));
    }
  });
  it('소제목은 h2, 인용은 quote, 문단은 p', () => {
    const b = parsePostBlocks(
      wrap(
        comp('se-sectionTitle', `<div class="se-module se-module-text">${para('제목')}</div>`) +
          comp('se-text', `<div class="se-module se-module-text">${para('첫째')}${para('')}${para('둘째')}</div>`) +
          comp('se-quotation se-l-default', `<blockquote><div class="se-module se-module-text se-quote">${para('인용 1')}${para('인용 2')}</div></blockquote>`),
      ),
    );
    expect(b).toEqual([
      { type: 'h2', text: '제목' },
      { type: 'p', text: '첫째' },
      { type: 'p', text: '둘째' },
      { type: 'quote', text: '인용 1\n인용 2' },
    ]);
  });
  it('사진은 순서대로, 허용되지 않은 호스트·oglink 는 제외', () => {
    const img = (u: string) => `<img src="${u}" alt="설명">`;
    const b = parsePostBlocks(
      wrap(
        comp('se-text', para('앞')) +
          comp('se-image', img('https://postfiles.pstatic.net/a.jpg?type=w966')) +
          comp('se-oglink', `<div class="se-oglink-title">링크제목</div>`) +
          comp('se-image', img('https://evil.example.com/a.jpg')) +
          comp('se-text', para('뒤')),
      ),
    );
    expect(b).toEqual([
      { type: 'p', text: '앞' },
      { type: 'img', src: 'https://postfiles.pstatic.net/a.jpg?type=w966', alt: '설명' },
      { type: 'p', text: '뒤' },
    ]);
  });
  it('사진 설명(캡션)은 사진 뒤에 온다(se-image·se-imageStrip)', () => {
    const img = (u: string, alt = '') => `<img src="${u}" alt="${alt}">`;
    const caption = (t: string) => `<div class="se-module se-module-text se-caption">${para(t)}</div>`;
    const b = parsePostBlocks(
      wrap(
        comp('se-text', para('앞 문단')) +
          comp('se-image se-l-default', `<div class="se-module se-module-image">${img('https://postfiles.pstatic.net/a.jpg?type=w966', '사진')}</div>${caption('진료실 사진')}`) +
          comp(
            'se-imageStrip se-l-default',
            `${img('https://postfiles.pstatic.net/b.jpg?type=w966')}${img('https://postfiles.pstatic.net/c.jpg?type=w966')}${caption('두 장 비교')}`,
          ) +
          comp('se-text', para('뒤 문단')),
      ),
    );
    expect(b).toEqual([
      { type: 'p', text: '앞 문단' },
      { type: 'img', src: 'https://postfiles.pstatic.net/a.jpg?type=w966', alt: '사진' },
      { type: 'p', text: '진료실 사진' },
      { type: 'img', src: 'https://postfiles.pstatic.net/b.jpg?type=w966', alt: '' },
      { type: 'img', src: 'https://postfiles.pstatic.net/c.jpg?type=w966', alt: '' },
      { type: 'p', text: '두 장 비교' },
      { type: 'p', text: '뒤 문단' },
    ]);
  });
  it('사진이 아닌 컴포넌트는 여전히 글 → 사진 순서(se-text 안에 끼운 사진)', () => {
    const b = parsePostBlocks(wrap(comp('se-text', `${para('글')}<img src="https://postfiles.pstatic.net/a.jpg?type=w966" alt="">`)));
    expect(b).toEqual([
      { type: 'p', text: '글' },
      { type: 'img', src: 'https://postfiles.pstatic.net/a.jpg?type=w966', alt: '' },
    ]);
  });
  it('같은 se-text 안의 연속 문단은 줄바꿈 하나로 잇고, 빈 문단(U+200B 만 있는 문단 포함)에서만 나눈다', () => {
    const b = parsePostBlocks(
      wrap(
        comp('se-text', `<div class="se-module se-module-text">${para('첫째')}${para('둘째')}${para('​')}${para('셋째')}${para('')}${para('')}</div>`) +
          comp('se-text', `<div class="se-module se-module-text">${para('넷째')}</div>`),
      ),
    );
    expect(b).toEqual([
      { type: 'p', text: '첫째\n둘째' },
      { type: 'p', text: '셋째' },
      { type: 'p', text: '넷째' },
    ]);
  });
  it('이어진 소제목 두 개(작가가 한 제목을 두 줄로 나눠 씀)는 h2 하나로 잇는다', () => {
    const title = (t: string) => comp('se-sectionTitle', `<div class="se-module se-module-text">${para(t)}</div>`);
    expect(parsePostBlocks(wrap(title('1. 첫 줄') + title('둘째 줄') + comp('se-text', para('본문')) + title('2. 다음')))).toEqual([
      { type: 'h2', text: '1. 첫 줄 둘째 줄' },
      { type: 'p', text: '본문' },
      { type: 'h2', text: '2. 다음' },
    ]);
  });
  it('움직이는 사진(<video data-gif-url>)은 그 주소 그대로 사진으로, 일반 동영상·허용 밖 호스트는 제외', () => {
    const gif = 'https://mblogthumb-phinf.pstatic.net/x/a.gif?type=w800';
    const html = wrap(
      comp('se-text', para('앞')) +
        comp(
          'se-image',
          `<a class="se-module-image-link"><video src="https://mblogvideo-phinf.pstatic.net/x/a.gif?type=mp4w800" class="_gifmp4" data-gif-url="${gif}" poster="https://mblogthumb-phinf.pstatic.net/x/a.gif?type=w80_blur"></video></a>`,
        ) +
        comp('se-video', '<video src="https://example.com/v.mp4"></video>') +
        comp('se-image', '<video class="_gifmp4" data-gif-url="https://evil.example.com/b.gif"></video>') +
        comp('se-text', para('뒤')),
    );
    expect(parsePostBlocks(html)).toEqual([
      { type: 'p', text: '앞' },
      { type: 'img', src: gif, alt: '' },
      { type: 'p', text: '뒤' },
    ]);
    expect(parsePostHtml(html)!.images).toEqual([{ src: gif, alt: '' }]);
  });
  it('컨테이너가 없으면 null, 블록이 없으면 []', () => {
    expect(parsePostBlocks('<html><body>x</body></html>')).toBeNull();
    expect(parsePostBlocks(wrap(''))).toEqual([]);
  });
});

describe('columns/naver parsePost', () => {
  it('블록과 평문을 함께 만든다', () => {
    for (const fx of [TEXT, PHOTO]) {
      const c = parsePost(fx)!;
      expect(c.blocks).toEqual(parsePostBlocks(fx));
      expect(c.text).toBe(parsePostHtml(fx)!.text);
    }
  });
  it('구조가 바뀌어 글 블록이 하나도 없으면 평문 전체를 p 하나로, 사진은 그 뒤에', () => {
    const html = `<div class="se-main-container"><p>첫 문단</p><p>둘째 문단</p><img src="https://postfiles.pstatic.net/a.jpg?type=w966" alt="a"></div>`;
    expect(parsePost(html)).toEqual({
      blocks: [
        { type: 'p', text: '첫 문단\n\n둘째 문단' },
        { type: 'img', src: 'https://postfiles.pstatic.net/a.jpg?type=w966', alt: 'a' },
      ],
      text: '첫 문단\n\n둘째 문단',
    });
  });
  it('컨테이너가 없으면 null, 글도 사진도 없으면 블록 []', () => {
    expect(parsePost('<html></html>')).toBeNull();
    expect(parsePost('<div class="se-main-container"></div>')).toEqual({ blocks: [], text: '' });
  });
});

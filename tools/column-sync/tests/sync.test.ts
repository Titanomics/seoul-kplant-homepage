// Task 12 Step 1 — sync.test.ts: 미리보기 기본·허용 분류·짧은 본문·24시간 재시도·부분 실패 뒤 재실행(사진 중복 0)·이미 가져온 글.
// 가짜 서버(FakeServer)는 kplant-core 수신 API 계약(src/Columns/Rest.php) 그대로 — 사진은 sourceUrl 로, 글은 logNo 로 하나만.
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { describe, expect, it } from 'vitest';
import { POST_URL } from '../src/naver';
import { syncColumns, type ColumnConfig, type SyncDeps } from '../src/sync';
import type { ColumnPayload, ColumnResult, ColumnState, MediaResult, WpClient } from '../src/wp';

const fixture = (name: string) => readFileSync(fileURLToPath(new URL(`./fixtures/${name}`, import.meta.url)), 'utf8');
const RSS = fixture('gfph-rss.xml');
const TEXT_POST = fixture('post-224369864613.html');

const CONFIG: ColumnConfig = {
  blogId: 'gfph',
  rss: 'https://rss.blog.naver.com/gfph.xml',
  minChars: 300,
  runLimit: 10,
  runPauseMs: 1000,
  backfillLimit: 50,
  backfillPauseMs: 3000,
  retryAfterHours: 24,
  allowCategories: [],
  excludeLogNos: [],
};

const NOW = new Date('2026-11-17T00:00:00.000Z');
const HOUR = 3600_000;

/** kplant-core 수신 API 의 동작(중복 방지 포함)을 흉내 낸 가짜 서버 + 호출 기록. */
class FakeServer implements WpClient {
  posts = new Map<string, { id: number; payload: ColumnPayload }>();
  media = new Map<string, { id: number; url: string }>();
  attempts: Record<string, string> = {};
  calls = { state: 0, recordAttempt: [] as [string, string][], importMedia: [] as string[], importColumn: [] as ColumnPayload[] };
  failColumn = 0;
  private seq = 100;
  constructor(private readonly clock: () => Date = () => NOW) {}

  async state(): Promise<ColumnState> {
    this.calls.state++;
    return { imported: [...this.posts.keys()], attempts: { ...this.attempts } };
  }
  async recordAttempt(logNo: string, reason: string): Promise<void> {
    this.calls.recordAttempt.push([logNo, reason]);
    this.attempts[logNo] = this.clock().toISOString();
  }
  async importMedia(sourceUrl: string, _alt: string): Promise<MediaResult> {
    this.calls.importMedia.push(sourceUrl);
    const hit = this.media.get(sourceUrl);
    if (hit) return { ...hit, existing: true };
    const id = ++this.seq;
    const m = { id, url: `http://127.0.0.1:9413/wp-content/uploads/2026/11/m${id}.jpg` };
    this.media.set(sourceUrl, m);
    return { ...m, existing: false };
  }
  async importColumn(payload: ColumnPayload): Promise<ColumnResult> {
    this.calls.importColumn.push(payload);
    if (this.failColumn > 0) {
      this.failColumn--;
      throw new Error('columns/import HTTP 500');
    }
    const hit = this.posts.get(payload.logNo);
    if (hit) return { id: hit.id, link: `/columns/${hit.id}/`, existing: true };
    const id = ++this.seq;
    this.posts.set(payload.logNo, { id, payload });
    delete this.attempts[payload.logNo];
    return { id, link: `/columns/${id}/` };
  }
}

type Routes = Record<string, string | number>;

/** 주소 → 본문(문자열) 또는 상태 코드(숫자). 없는 주소는 404. 요청 주소를 기록한다. */
function fakeFetch(routes: Routes) {
  const seen: string[] = [];
  const f = (async (input: string | URL) => {
    const url = String(input);
    seen.push(url);
    const r = routes[url];
    if (r === undefined) return new Response('', { status: 404 });
    return typeof r === 'number' ? new Response('', { status: r }) : new Response(r, { status: 200 });
  }) as unknown as typeof fetch;
  return { f, seen };
}

const rss = (items: { logNo: string; title: string; category?: string; pubDate?: string }[]) =>
  `<rss><channel>${items
    .map(
      (i) =>
        `<item><title><![CDATA[${i.title}]]></title><link><![CDATA[https://blog.naver.com/gfph/${i.logNo}?fromRss=true&trackingCode=rss]]></link>${
          i.category === undefined ? '' : `<category><![CDATA[${i.category}]]></category>`
        }<pubDate>${i.pubDate ?? 'Mon, 16 Nov 2026 09:00:00 +0900'}</pubDate></item>`,
    )
    .join('')}</channel></rss>`;

/** 글자 수 n(공백 없음)의 본문 + 사진 imgs 장. */
const post = (n: number, imgs: string[] = []) =>
  `<html><body><div class="se-main-container"><div class="se-component se-text"><div class="se-component-content"><p class="se-text-paragraph"><span>${'가'.repeat(
    n,
  )}</span></p></div></div>${imgs
    .map((src) => `<div class="se-component se-image"><div class="se-component-content"><img src="${src}" alt="사진"></div></div>`)
    .join('')}</div></body></html>`;

function deps(over: Partial<SyncDeps> & { routes: Routes; config?: Partial<ColumnConfig> }) {
  const { f, seen } = fakeFetch(over.routes);
  const sleeps: number[] = [];
  const wp = (over.wp as FakeServer | undefined) ?? new FakeServer();
  const d: SyncDeps = {
    fetch: f,
    wp,
    config: { ...CONFIG, ...over.config },
    now: over.now ?? (() => NOW),
    sleep: async (ms: number) => {
      sleeps.push(ms);
    },
    log: () => {},
  };
  return { d, seen, sleeps, wp: wp as FakeServer };
}

describe('syncColumns — 미리보기 기본(게시 전환 조건)', () => {
  it('allowCategories=[] → --publish 여도 created 0·preview 제목 목록, 본문·사진·글 등록 요청 0', async () => {
    const { d, seen, wp } = deps({ routes: { [CONFIG.rss]: RSS } });
    const r = await syncColumns({ publish: true, backfill: false }, d);
    expect(r).toMatchObject({ seen: 50, created: 0, failed: 0 });
    expect(r.preview).toHaveLength(50);
    expect(r.preview).toContain('이제 다시 시작하고 싶다');
    expect(r.preview[0]).toBe('체력, 힘들다 ㅠㅠ'); // 오래된 글부터
    expect(seen).toEqual([CONFIG.rss]);
    expect(wp.calls.importMedia).toEqual([]);
    expect(wp.calls.importColumn).toEqual([]);
    expect(wp.calls.recordAttempt).toEqual([]);
  });

  it('publish:false 이면 허용 분류가 있어도 미리보기만(그 분류 글만, 이미 가져온 글 제외)', async () => {
    const wp = new FakeServer();
    wp.posts.set('224143875118', { id: 1, payload: {} as ColumnPayload });
    const { d, seen } = deps({ wp, routes: { [CONFIG.rss]: RSS }, config: { allowCategories: ['의사로서의작은주장'] } });
    const r = await syncColumns({ publish: false, backfill: false }, d);
    expect(r.preview).toEqual(['숙제를 안한자가 안해도 되는 편안함을 느끼는걸까?', `"퇴근한 의사 대신 다른 의사가 진료"… 소아과 원장이 제안한 '의원 타임셰어링'`]);
    expect(r.created).toBe(0);
    expect(seen).toEqual([CONFIG.rss]);
    expect(wp.calls.importColumn).toEqual([]);
  });
});

describe('syncColumns — 게시', () => {
  const two = rss([
    { logNo: '224369864613', title: `"퇴근한 의사 대신 다른 의사가 진료"… 소아과 원장이 제안한 '의원 타임셰어링'`, category: '의사로서의작은주장 ', pubDate: 'Thu, 06 Aug 2026 12:07:07 +0900' },
    { logNo: '224368933138', title: '왜 의대를 보내려 하시나요', category: '짐을 풀지 못한 사람' },
    { logNo: '9001', title: '분류 없음' },
  ]);

  it('허용 분류 1건 → importColumn 1회, date = 원문 pubDate, 원문 그대로(첫 문단 = 제목은 지움), 다른 분류·분류 없음은 본문 요청 없이 건너뜀', async () => {
    const { d, seen, wp } = deps({
      routes: { [CONFIG.rss]: two, [POST_URL('gfph', '224369864613')]: TEXT_POST },
      config: { allowCategories: ['의사로서의작은주장'] },
    });
    const r = await syncColumns({ publish: true, backfill: false }, d);
    expect(r).toEqual({ seen: 3, created: 1, skipped: 2, failed: 0, preview: [] });
    expect(seen).toEqual([CONFIG.rss, POST_URL('gfph', '224369864613')]);
    expect(wp.calls.importColumn).toHaveLength(1);
    const p = wp.calls.importColumn[0];
    expect(p.logNo).toBe('224369864613');
    expect(p.title).toBe(`"퇴근한 의사 대신 다른 의사가 진료"… 소아과 원장이 제안한 '의원 타임셰어링'`);
    expect(p.date).toBe('2026-08-06T03:07:07.000Z');
    expect(new Date(p.date).getTime()).toBe(Date.parse('Thu, 06 Aug 2026 12:07:07 +0900'));
    expect(p.mediaIds).toEqual([]);
    expect(p.contentHtml.startsWith('<!-- wp:paragraph -->\n<p>(뉴스메이커=이영수 기자) 강남 대치동에서')).toBe(true);
    expect(p.contentHtml).not.toContain('타임셰어링&#039;</p>');
    expect(p.contentHtml).not.toContain('&quot;퇴근한 의사 대신 다른 의사가 진료&quot;… 소아과 원장이 제안한');
  });

  it('본문 299자 → skipped + recordAttempt(empty-body), 글 등록 0 / 300자 → 등록', async () => {
    const feed = rss([
      { logNo: '1', title: '짧은 글', category: 'A' },
      { logNo: '2', title: '딱 300자', category: 'A' },
    ]);
    const { d, wp } = deps({
      routes: { [CONFIG.rss]: feed, [POST_URL('gfph', '1')]: post(299), [POST_URL('gfph', '2')]: post(300) },
      config: { allowCategories: ['A'] },
    });
    const r = await syncColumns({ publish: true, backfill: false }, d);
    expect(r).toEqual({ seen: 2, created: 1, skipped: 1, failed: 0, preview: [] });
    expect(wp.calls.recordAttempt).toEqual([['1', 'empty-body']]);
    expect(wp.calls.importColumn.map((c) => c.logNo)).toEqual(['2']);
  });

  it('실패 기록 23시간 전 → 본문 요청 없이 건너뜀, 25시간 전 → 다시 시도', async () => {
    const feed = rss([{ logNo: '7', title: '재시도', category: 'A' }]);
    const routes = { [CONFIG.rss]: feed, [POST_URL('gfph', '7')]: post(400) };
    const recent = new FakeServer();
    recent.attempts['7'] = new Date(NOW.getTime() - 23 * HOUR).toISOString();
    const a = deps({ wp: recent, routes, config: { allowCategories: ['A'] } });
    expect(await syncColumns({ publish: true, backfill: false }, a.d)).toEqual({ seen: 1, created: 0, skipped: 1, failed: 0, preview: [] });
    expect(a.seen).toEqual([CONFIG.rss]);

    const old = new FakeServer();
    old.attempts['7'] = new Date(NOW.getTime() - 25 * HOUR).toISOString();
    const b = deps({ wp: old, routes, config: { allowCategories: ['A'] } });
    expect(await syncColumns({ publish: true, backfill: false }, b.d)).toEqual({ seen: 1, created: 1, skipped: 0, failed: 0, preview: [] });
    expect(b.seen).toEqual([CONFIG.rss, POST_URL('gfph', '7')]);
  });

  it('importMedia 성공 후 importColumn 예외 → failed·실패 기록 / 다음 실행(25시간 뒤)의 같은 sourceUrl importMedia 는 existing:true·같은 id → 사진 1장·글 1개', async () => {
    const IMG = 'https://postfiles.pstatic.net/x/photo.jpg?type=w966';
    const feed = rss([{ logNo: '8', title: '사진 글', category: 'A' }]);
    const routes = { [CONFIG.rss]: feed, [POST_URL('gfph', '8')]: post(400, [IMG]) };
    let clock = NOW;
    const wp = new FakeServer(() => clock);
    wp.failColumn = 1;
    const run = () => syncColumns({ publish: true, backfill: false }, deps({ wp, routes, now: () => clock, config: { allowCategories: ['A'] } }).d);

    expect(await run()).toEqual({ seen: 1, created: 0, skipped: 0, failed: 1, preview: [] });
    expect(wp.calls.recordAttempt).toEqual([['8', 'error']]);
    expect(wp.media.size).toBe(1);
    const first = wp.media.get(IMG)!;

    const spy: MediaResult[] = [];
    const orig = wp.importMedia.bind(wp);
    wp.importMedia = async (u, a) => {
      const m = await orig(u, a);
      spy.push(m);
      return m;
    };
    clock = new Date(NOW.getTime() + 25 * HOUR);
    expect(await run()).toEqual({ seen: 1, created: 1, skipped: 0, failed: 0, preview: [] });
    expect(spy).toEqual([{ id: first.id, url: first.url, existing: true }]);
    expect(wp.media.size).toBe(1);
    expect(wp.posts.size).toBe(1);
    const payload = wp.posts.get('8')!.payload;
    expect(payload.mediaIds).toEqual([first.id]);
    expect(payload.contentHtml).toContain(`<img src="${first.url}" alt="사진" class="wp-image-${first.id}"/>`);
    expect(payload.contentHtml).not.toContain('pstatic.net');
  });

  it('사진 등록 실패 → 그 글은 failed(media) — 글을 네이버 주소로 올리지 않음', async () => {
    const feed = rss([{ logNo: '9', title: '사진 실패', category: 'A' }]);
    const wp = new FakeServer();
    wp.importMedia = async () => {
      throw new Error('media/import HTTP 502');
    };
    const { d } = deps({ wp, routes: { [CONFIG.rss]: feed, [POST_URL('gfph', '9')]: post(400, ['https://postfiles.pstatic.net/y.jpg']) }, config: { allowCategories: ['A'] } });
    expect(await syncColumns({ publish: true, backfill: false }, d)).toEqual({ seen: 1, created: 0, skipped: 0, failed: 1, preview: [] });
    expect(wp.calls.importColumn).toEqual([]);
    expect(wp.calls.recordAttempt).toEqual([['9', 'media']]);
  });

  it('이미 imported 인 logNo → skipped, 본문 요청 0 / 서버가 existing:true 로 답하면 skipped(created 아님)', async () => {
    const feed = rss([
      { logNo: '10', title: '이미 있음', category: 'A' },
      { logNo: '11', title: '동시에 들어옴', category: 'A' },
    ]);
    const wp = new FakeServer();
    wp.posts.set('10', { id: 5, payload: {} as ColumnPayload });
    const orig = wp.importColumn.bind(wp);
    wp.importColumn = async (p) => {
      // 다른 실행이 그사이 같은 글을 넣었다(서버 잠금 안 중복 확인 → 200 existing).
      wp.posts.set(p.logNo, { id: 6, payload: p });
      return orig(p);
    };
    const { d, seen } = deps({ wp, routes: { [CONFIG.rss]: feed, [POST_URL('gfph', '11')]: post(400) }, config: { allowCategories: ['A'] } });
    expect(await syncColumns({ publish: true, backfill: false }, d)).toEqual({ seen: 2, created: 0, skipped: 2, failed: 0, preview: [] });
    expect(seen).toEqual([CONFIG.rss, POST_URL('gfph', '11')]);
  });

  it('본문 요청 실패(비200) → failed + recordAttempt(fetch-post)', async () => {
    const feed = rss([{ logNo: '12', title: '없는 글', category: 'A' }]);
    const { d, wp } = deps({ routes: { [CONFIG.rss]: feed, [POST_URL('gfph', '12')]: 500 }, config: { allowCategories: ['A'] } });
    expect(await syncColumns({ publish: true, backfill: false }, d)).toEqual({ seen: 1, created: 0, skipped: 0, failed: 1, preview: [] });
    expect(wp.calls.recordAttempt).toEqual([['12', 'fetch-post']]);
  });

  it('1회 10건·글 사이 1초 / 소급(--backfill) 50건·3초 — 오래된 글부터', async () => {
    const items = Array.from({ length: 60 }, (_, i) => ({ logNo: String(1000 + i), title: `글 ${i}`, category: 'A' }));
    const routes: Routes = { [CONFIG.rss]: rss(items) };
    for (const it of items) routes[POST_URL('gfph', it.logNo)] = post(400);

    const a = deps({ routes, config: { allowCategories: ['A'] } });
    const ra = await syncColumns({ publish: true, backfill: false }, a.d);
    expect(ra).toMatchObject({ seen: 60, created: 10, failed: 0 });
    expect(a.wp.calls.importColumn.map((c) => c.logNo)).toEqual(items.slice(50).reverse().map((i) => i.logNo));
    expect(a.sleeps).toEqual(Array(9).fill(1000));

    const b = deps({ routes, config: { allowCategories: ['A'] } });
    const rb = await syncColumns({ publish: true, backfill: true }, b.d);
    expect(rb).toMatchObject({ seen: 60, created: 50 });
    expect(b.sleeps).toEqual(Array(49).fill(3000));
  });

  it('RSS 실패 → 예외(실행 실패로 보고), 서버 쓰기 0', async () => {
    const { d, wp } = deps({ routes: { [CONFIG.rss]: 503 }, config: { allowCategories: ['A'] } });
    await expect(syncColumns({ publish: true, backfill: false }, d)).rejects.toThrow(/RSS/);
    expect(wp.calls.importColumn).toEqual([]);
    expect(wp.calls.recordAttempt).toEqual([]);
  });
});

describe('excludeLogNos — 허용 분류 안이어도 글 번호로 빼기(원장 검토 제외 — 대표 결정 2026-11-25)', () => {
  const feed = rss([
    { logNo: '21', title: '올릴 글', category: 'A' },
    { logNo: '22', title: '뺄 글(치료 사례)', category: 'A' },
    { logNo: '23', title: '분류 밖', category: 'B' },
  ]);

  it('미리보기: 뺀 글은 제목 목록에도 없다(본문 요청 0)', async () => {
    const { d, seen } = deps({ routes: { [CONFIG.rss]: feed }, config: { allowCategories: ['A'], excludeLogNos: ['22'] } });
    const r = await syncColumns({ publish: false, backfill: false }, d);
    expect(r).toEqual({ seen: 3, created: 0, skipped: 2, failed: 0, preview: ['올릴 글'] });
    expect(seen).toEqual([CONFIG.rss]);
  });

  it('게시: 뺀 글은 본문·사진 요청 0·쓰기 0·실패 기록 0, 나머지만 created', async () => {
    const { d, seen, wp } = deps({
      routes: { [CONFIG.rss]: feed, [POST_URL('gfph', '21')]: post(400), [POST_URL('gfph', '22')]: post(400) },
      config: { allowCategories: ['A'], excludeLogNos: ['22'] },
    });
    expect(await syncColumns({ publish: true, backfill: false }, d)).toEqual({ seen: 3, created: 1, skipped: 2, failed: 0, preview: [] });
    expect(seen).toEqual([CONFIG.rss, POST_URL('gfph', '21')]);
    expect(wp.calls.importColumn.map((p) => p.logNo)).toEqual(['21']);
    expect(wp.calls.recordAttempt).toEqual([]);
  });
});

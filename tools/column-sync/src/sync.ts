// 네이버 블로그 RSS → 워드프레스 원장 칼럼 그대로 게시(Task 12 — HS columns 브랜치 lib/columns/sync.ts 의 흐름·값). AI 를 부르지 않는다.
// 글 1건 = 본문 1회 + 사진 N회(서버가 내려받음). 글 하나의 실패는 다른 글을 막지 않는다. 상태(가져온 글·실패 기록)는 워드프레스 DB(서버)에 있다.
// 게시 전환 조건 2개(계획 Global Constraints): config.allowCategories 가 비어 있지 않음 + --publish.
// 하나라도 아니면 미리보기만 — RSS 만 읽고 서버는 상태 읽기(GET)만 한다(본문·사진 요청 0, 쓰기 0).
// 같은 흐름을 워드프레스 안 예약 작업이 PHP 로 돈다(kplant-core src/Columns/Sync.php — 2026-11-29). 한쪽을 고치면 다른 쪽도 고친다.
import { extractLogNo, fetchPostBlocks, type Block } from './naver';
import { renderBlocks, type MediaRef } from './render';
import { parseRss, type RssPost } from './rss';
import type { WpClient } from './wp';

export interface ColumnConfig {
  blogId: string;
  rss: string;
  /** 본문(평문) 최소 글자 수 — 이보다 짧으면 게시하지 않고 실패 기록(empty-body). */
  minChars: number;
  runLimit: number;
  runPauseMs: number;
  backfillLimit: number;
  backfillPauseMs: number;
  /** 실패한 글은 이 시간 동안 다시 시도하지 않는다(처리 칸을 쓰지 않음). */
  retryAfterHours: number;
  /** 게시할 블로그 분류(병원 확인 §12-5). 비어 있으면 게시하지 않는다. */
  allowCategories: string[];
  /**
   * 허용 분류 안이어도 올리지 않는 글 번호(logNo) — 원장 검토로 뺀 글(치료 결과 사례·비방 소지, 대표 결정 2026-11-25).
   * 본문·사진 요청 0, 쓰기 0, 미리보기에도 안 나온다(skipped). 이미 가져온 글을 지우지는 않는다(숨김은 사람이).
   */
  excludeLogNos: string[];
}

export interface SyncDeps {
  fetch: typeof fetch;
  wp: WpClient;
  config: ColumnConfig;
  now: () => Date;
  sleep: (ms: number) => Promise<void>;
  log?: (line: string) => void;
}

export interface SyncResult {
  seen: number;
  created: number;
  skipped: number;
  failed: number;
  /** 미리보기(게시 안 함)일 때 게시 후보 제목(오래된 글부터). */
  preview: string[];
}

const RSS_TIMEOUT_MS = 10_000;
const norm = (s: string) => s.replace(/\s+/g, ' ').trim();

/** 게시 여부 — 두 조건 모두일 때만. */
export function publishMode(publish: boolean, config: ColumnConfig): { publish: boolean; reason: string | null } {
  if (!publish) return { publish: false, reason: '--publish 없음(기본 미리보기)' };
  if (config.allowCategories.length === 0) return { publish: false, reason: 'config.json allowCategories 가 비어 있음(병원 확인 대기) — 미리보기만' };
  return { publish: true, reason: null };
}

async function fetchRss(deps: SyncDeps): Promise<RssPost[]> {
  let res: Response;
  try {
    res = await deps.fetch(deps.config.rss, { signal: AbortSignal.timeout(RSS_TIMEOUT_MS), cache: 'no-store' });
  } catch (e) {
    throw new Error(`RSS 요청 실패(${e instanceof Error ? e.name : 'error'})`);
  }
  if (!res.ok) throw new Error(`RSS HTTP ${res.status}`);
  const posts = parseRss(await res.text());
  // 빈 응답(항목 0개)은 "새 글 0건"이 아니라 실패 — 막혔는지 글이 없는지 가릴 수 없다(team-rules:judging-feed-collection, 2026-11-29).
  if (posts.length === 0) throw new Error('RSS 항목 0개(빈 응답 — 막혔거나 형식이 바뀜, 0건으로 치지 않음)');
  return posts;
}

export async function syncColumns(opts: { publish: boolean; backfill: boolean }, deps: SyncDeps): Promise<SyncResult> {
  const res: SyncResult = { seen: 0, created: 0, skipped: 0, failed: 0, preview: [] };
  const log = deps.log ?? (() => {});
  const cfg = deps.config;
  const mode = publishMode(opts.publish, cfg);
  const allow = new Set(cfg.allowCategories.map(norm));
  const exclude = new Set(cfg.excludeLogNos ?? []);
  const runLimit = opts.backfill ? cfg.backfillLimit : cfg.runLimit;
  const pause = opts.backfill ? cfg.backfillPauseMs : cfg.runPauseMs;
  const retryMs = cfg.retryAfterHours * 3600_000;

  const posts = await fetchRss(deps);
  const state = await deps.wp.state();
  const imported = new Set(state.imported);

  let processed = 0;
  // RSS 는 최신 글이 위다. 오래된 글부터 처리해 상한(10건)에 걸린 최신 글은 다음 실행으로 미룬다(HS 와 같은 순서). 글 날짜는 원문 pubDate.
  for (const post of [...posts].reverse()) {
    const logNo = extractLogNo(post.link);
    if (!logNo) continue;
    res.seen++;
    if (imported.has(logNo)) {
      res.skipped++;
      continue;
    }
    if (allow.size > 0 && (post.category === null || !allow.has(norm(post.category)))) {
      res.skipped++;
      continue;
    }
    if (exclude.has(logNo)) {
      res.skipped++;
      log(`[columns] exclude ${logNo}`);
      continue;
    }
    // 최근 24시간 안에 실패한 글은 네이버에 다시 묻지 않는다(위쪽에 쌓여도 새 글이 밀리지 않게).
    const last = state.attempts[logNo];
    if (last !== undefined && deps.now().getTime() - Date.parse(last) < retryMs) {
      res.skipped++;
      continue;
    }
    if (!mode.publish) {
      res.preview.push(post.title);
      continue;
    }
    if (processed >= runLimit) continue; // 다음 실행에서 처리
    if (processed > 0) await deps.sleep(pause);
    processed++;

    const fail = async (reason: string, counted: 'failed' | 'skipped' = 'failed') => {
      res[counted]++;
      log(`[columns] ${counted === 'failed' ? 'fail' : 'skip'} ${logNo} ${reason}`);
      try {
        await deps.wp.recordAttempt(logNo, reason);
      } catch {
        log(`[columns] attempt-record-failed ${logNo}`);
      }
    };

    const content = await fetchPostBlocks(cfg.blogId, logNo, { fetch: deps.fetch });
    if (!content) {
      await fail('fetch-post');
      continue;
    }
    // 본문이 비었거나 너무 짧으면(사진·동영상만 있는 글, 네이버 구조 변경) 게시하지 않는다.
    if (content.text.trim().length < cfg.minChars) {
      await fail('empty-body', 'skipped');
      continue;
    }

    // 사진: 서버가 내려받아 워드프레스 미디어로(같은 sourceUrl 이면 같은 첨부 — 부분 실패 뒤 재실행에도 1장). 하나라도 실패하면 이 글은 다음 기회로.
    const media = new Map<string, MediaRef>();
    try {
      for (const b of content.blocks.filter((x): x is Extract<Block, { type: 'img' }> => x.type === 'img')) {
        if (media.has(b.src)) continue;
        const m = await deps.wp.importMedia(b.src, b.alt);
        media.set(b.src, { id: m.id, url: m.url });
      }
    } catch (e) {
      log(`[columns] media ${logNo} ${e instanceof Error ? e.message : 'error'}`);
      await fail('media');
      continue;
    }

    try {
      const created = await deps.wp.importColumn({
        logNo,
        title: post.title,
        contentHtml: renderBlocks(post.title, content.blocks, media),
        date: post.pubDate,
        mediaIds: [...media.values()].map((m) => m.id),
      });
      if (created.existing) {
        res.skipped++;
        continue;
      }
      res.created++;
      log(`[columns] created ${logNo} ${created.link}`);
    } catch (e) {
      log(`[columns] import ${logNo} ${e instanceof Error ? e.message : 'error'}`);
      await fail('error');
    }
  }
  return res;
}

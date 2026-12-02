/**
 * Task 14 Step 4 — 로컬 사이트 통합(vitest, e2e spec 대신 — 브리프): 떠 있는 로컬 워드프레스(`pnpm fixtures` 상태)에 verify 를 실제로 돌린다.
 * 실행: KPLANT_VERIFY_URL=http://127.0.0.1:9418 pnpm vitest run --config tools/verify/vitest.live.config.ts
 *
 * 여기서 보는 것 = 도구가 실제 사이트에서 맞게 도는가(사이트 쪽 실패 목록은 보고서로 넘긴다 — 브리프 "사이트 쪽 문제는 표로만"):
 *   ① 사이트맵 → 쪽·링크 수집이 끝까지 돈다 ② 사이트 단위 항목(robots 11봇·llms·RSS·없는 주소 404·사이트맵)은 Task 9 e2e 가 같은 기반에서
 *   통과시킨 것이라 여기서도 실패 0 ③ 도구가 낸 링크 실패는 따로 다시 요청해도 200 이 아님(거짓 실패 0) ④ 도구가 200 으로 본 쪽은 따로 요청해도 200
 *   ⑤ 보고서 두 파일(reports/verify-…{json,md})이 생기고 JSON 요약 = 결과.
 */
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { describe, expect, it } from 'vitest';
import { get, runVerify, type VerifyResult } from '../../src/crawl';
import { writeReport } from '../../src/report';

const URL_ = process.env.KPLANT_VERIFY_URL;
if (!URL_ || !/^http:\/\/127\.0\.0\.1:94[0-9]{2}$/.test(URL_)) throw new Error('KPLANT_VERIFY_URL=http://127.0.0.1:94xx (로컬만)');
const ROOT = fileURLToPath(new URL('../../../../', import.meta.url));

let result: VerifyResult;

describe(`verify 로컬 통합 ${URL_}`, () => {
  it('① 끝까지 수집 — 사이트맵 URL·쪽·링크', { timeout: 1_800_000 }, async () => {
    result = await runVerify(URL_, { concurrency: 3, log: (s) => console.log(s) });
    console.log(JSON.stringify(result.summary));
    expect(result.summary.sitemapUrls).toBeGreaterThan(10);
    expect(result.summary.pages).toBeGreaterThanOrEqual(10);
    const fetched = new Set(result.links.map((l) => l.url));
    expect(result.links.length).toBeGreaterThanOrEqual(result.summary.pages);
    // 사이트맵의 모든 URL 을 실제로 요청했다
    const sm = result.issues.filter((i) => i.check === 'sitemap');
    expect(sm, JSON.stringify(sm)).toEqual([]);
    expect(fetched.has(`${URL_}/`)).toBe(true);
  });

  it('② 사이트 단위 항목(robots 11봇·llms·RSS·404·사이트맵) 실패 0', () => {
    const site = result.issues.filter((i) => ['robots', 'llms', 'rss', 'not-found', 'sitemap'].includes(i.check));
    expect(site, JSON.stringify(site, null, 1)).toEqual([]);
  });

  it('③ 링크 실패는 따로 다시 요청해도 200 아님(거짓 실패 0)', { timeout: 600_000 }, async () => {
    const bad = result.issues.filter((i) => i.check === 'link' || i.check === 'sitemap-url');
    for (const i of bad.slice(0, 40)) {
      const r = await fetch(i.url, { redirect: 'manual', headers: { 'Cache-Control': 'no-cache' } });
      expect(r.status, i.url).not.toBe(200);
    }
  });

  it('④ 200 으로 본 쪽 표본 10개는 따로 요청해도 200·text/html', { timeout: 600_000 }, async () => {
    for (const p of result.pages.slice(0, 10)) {
      const f = await get(p.url, fetch);
      expect(f.status, p.url).toBe(200);
      expect(f.contentType).toMatch(/text\/html/);
    }
  });

  it('⑤ 보고서 두 파일 — JSON 요약 = 결과', () => {
    const files = writeReport(result, join(ROOT, 'reports'), new Date());
    const json = JSON.parse(readFileSync(files.json, 'utf8')) as VerifyResult;
    expect(json.summary).toEqual(result.summary);
    expect(readFileSync(files.md, 'utf8')).toContain(`실패 ${result.summary.fail}`);
    console.log(`보고서 ${files.md}`);
  });
});

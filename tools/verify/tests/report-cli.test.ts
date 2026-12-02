/**
 * Task 14 — verify 보고서 파일 이름(KST)·내용과 CLI 종료 코드.
 * `pnpm verify <baseUrl>` → reports/verify-YYYYMMDD-HHMM.{json,md}, 실패 0 이면 종료 0·있으면 1·잘못된 인자는 2(요청 0).
 */
import { LEAK_SAMPLE, LEAK_TERMS, PLACEHOLDER_TERMS } from '../../ad-rules/leak';
import { mkdtempSync, readdirSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterEach, describe, expect, it } from 'vitest';
import { main } from '../src/cli';
import { runVerify } from '../src/crawl';
import { reportName, toMarkdown } from '../src/report';
import { BASE, buildSite, fakeFetch, type Seen } from './fixtures/site';

const dirs: string[] = [];
const tmp = () => {
  const d = mkdtempSync(join(tmpdir(), 'kplant-verify-'));
  dirs.push(d);
  return d;
};
afterEach(() => {
  for (const d of dirs.splice(0)) rmSync(d, { recursive: true, force: true });
});

describe('보고서', () => {
  it('파일 이름은 KST 시각(UTC 2026-11-16 15:30 = KST 11-17 00:30)', () => {
    expect(reportName(new Date('2026-11-16T15:30:00Z'))).toBe('verify-20261117-0030');
  });

  it('마크다운에 요약·실패 표(검사·주소·내용)', async () => {
    const r = await runVerify(BASE, { fetchImpl: fakeFetch(buildSite({ pages: { '/implant/': { body: `<p>${LEAK_SAMPLE}</p>` } } })) });
    const md = toMarkdown(r);
    expect(md).toContain('실패 1');
    expect(md).toMatch(/\| forbidden \| http:\/\/127\.0\.0\.1:9999\/implant\/ \|[^\n]*/);
  });
});

describe('CLI', () => {
  const io = (cwd: string, seen: Seen[] = [], site = buildSite()) => {
    const out: string[] = [];
    const err: string[] = [];
    return { out, err, io: { cwd, log: (s: string) => out.push(s), error: (s: string) => err.push(s), fetchImpl: fakeFetch(site, seen), now: () => new Date('2026-11-16T15:30:00Z') } };
  };

  it('정상 사이트 → 0, reports/verify-…{json,md} 두 파일', async () => {
    const cwd = tmp();
    const t = io(cwd);
    expect(await main([BASE], t.io)).toBe(0);
    const files = readdirSync(join(cwd, 'reports')).sort();
    expect(files).toEqual(['verify-20261117-0030.json', 'verify-20261117-0030.md']);
    const json = JSON.parse(readFileSync(join(cwd, 'reports', files[0]), 'utf8'));
    expect(json.summary.fail).toBe(0);
    expect(json.base).toBe(BASE);
  });

  it('실패가 있으면 1', async () => {
    const cwd = tmp();
    const t = io(cwd, [], buildSite({ pages: { '/implant/': { body: '<p><a href="/nope/">x</a></p>' } } }));
    expect(await main([BASE], t.io)).toBe(1);
    expect(t.out.join('\n')).toContain('실패 1');
  });

  it.each([[[]], [['ftp://example.com']], [['example.com']], [['https://user:pw@example.com']], [['https://example.com/?a=1']], [[BASE, 'extra']]])(
    '잘못된 인자 %j → 2, 요청 0',
    async (argv) => {
      const seen: Seen[] = [];
      const t = io(tmp(), seen);
      expect(await main(argv as string[], t.io)).toBe(2);
      expect(seen).toEqual([]);
      expect(t.err.join('\n')).not.toContain('pw@');
    },
  );
});

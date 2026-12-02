/**
 * verify 결과 → reports/verify-YYYYMMDD-HHMM.{json,md}(시각 = KST). 마크다운은 사람이 바로 읽는 요약·실패 표·경고 표·쪽 목록.
 */
import { mkdirSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import type { VerifyResult } from './crawl';

/** KST(UTC+9) YYYYMMDD-HHMM. */
export function kstStamp(d: Date): string {
  const k = new Date(d.getTime() + 9 * 3600_000);
  const p = (n: number) => String(n).padStart(2, '0');
  return `${k.getUTCFullYear()}${p(k.getUTCMonth() + 1)}${p(k.getUTCDate())}-${p(k.getUTCHours())}${p(k.getUTCMinutes())}`;
}

export const reportName = (d: Date) => `verify-${kstStamp(d)}`;

const cell = (s: string) => s.replace(/\|/g, '\\|').replace(/\r?\n/g, ' ');

export function toMarkdown(r: VerifyResult, maxWarnRows = 200): string {
  const fails = r.issues.filter((i) => i.level === 'fail');
  const warns = r.issues.filter((i) => i.level === 'warn');
  const byCheck = (list: typeof r.issues) =>
    [...list.reduce((m, i) => m.set(i.check, (m.get(i.check) ?? 0) + 1), new Map<string, number>())].map(([c, n]) => `${c} ${n}`).join(' · ') || '-';
  const lines = [
    `# 크롤러 눈 검증 — ${r.base}`,
    '',
    `- 시작 ${r.startedAt} · 끝 ${r.finishedAt}`,
    `- **실패 ${r.summary.fail}** · 경고 ${r.summary.warn} · 쪽 ${r.summary.pages} · 주소 ${r.summary.links} · 사이트맵 URL ${r.summary.sitemapUrls} · robots 로 건너뜀 ${r.summary.skippedByRobots}`,
    `- 실패 항목별: ${byCheck(fails)}`,
    `- 경고 항목별: ${byCheck(warns)}`,
    '',
    '## 실패',
    '',
    fails.length ? '| 검사 | 주소 | 내용 |\n|---|---|---|\n' + fails.map((i) => `| ${i.check} | ${i.url} | ${cell(i.detail)} |`).join('\n') : '없음',
    '',
    '## 경고(설계서 §8 길이 — 범위 밖은 경고)',
    '',
    warns.length
      ? '| 검사 | 주소 | 내용 |\n|---|---|---|\n' +
        warns
          .slice(0, maxWarnRows)
          .map((i) => `| ${i.check} | ${i.url} | ${cell(i.detail)} |`)
          .join('\n') +
        (warns.length > maxWarnRows ? `\n\n…외 ${warns.length - maxWarnRows}건(JSON 에 전부)` : '')
      : '없음',
    '',
    '## 쪽',
    '',
    '| 주소 | title 자 | description 자 | h1 | FAQ | JSON-LD | canonical 자기 |\n|---|---|---|---|---|---|---|',
    ...r.pages.map((p) => `| ${p.url} | ${p.titleLength} | ${p.descriptionLength} | ${p.h1} | ${p.faq} | ${p.jsonld} | ${p.selfCanonical ? '예' : '아니오'} |`),
    '',
  ];
  return lines.join('\n');
}

export function writeReport(r: VerifyResult, dir: string, now: Date): { json: string; md: string } {
  mkdirSync(dir, { recursive: true });
  const name = reportName(now);
  const json = join(dir, `${name}.json`);
  const md = join(dir, `${name}.md`);
  writeFileSync(json, JSON.stringify(r, null, 1) + '\n');
  writeFileSync(md, toMarkdown(r));
  return { json, md };
}

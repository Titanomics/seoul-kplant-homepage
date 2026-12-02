/**
 * 다른 병원 이름·값 유출 0건(설계서 §2 실패 조건) — 저장소 소스 전체, 외부 주소·ID 는 이 병원 확정값만, 테마 사진은 허용 목록만.
 */
import { createHash } from 'node:crypto';
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import { LEAK_SAMPLE, REPO_EXCLUDE, leakHits, scanLeaks } from '../../tools/ad-rules/leak';

const ROOT = join(__dirname, '../..');

describe('다른 병원 이름·값', () => {
  it('저장소 소스에 0건(문서·분석 자료·시험 자료 폴더 제외)', () => {
    const hits = scanLeaks(ROOT, { exclude: REPO_EXCLUDE });
    expect(hits.slice(0, 20)).toEqual([]);
  });

  it('판정: 걸리는 글자·안 걸리는 글자', () => {
    const sample = readFileSync(join(ROOT, 'tests/fixtures/leak/sample.txt'), 'utf8');
    expect(leakHits(sample).length).toBeGreaterThanOrEqual(3);
    expect(leakHits(`${LEAK_SAMPLE} 원장`)).toEqual([LEAK_SAMPLE]);
    for (const ok of ['well', '아이', '승인 내용인가', '서울케이플란트치과', '허용인 경우']) expect(leakHits(ok), ok).toEqual([]);
  });
});

describe('외부 주소·ID = 이 병원 확정값(tools/ad-rules/identity.json)', () => {
  const id = JSON.parse(readFileSync(join(ROOT, 'tools/ad-rules/identity.json'), 'utf8')) as { allowed: string[] };
  const files: string[] = [];
  const walk = (dir: string) => {
    for (const n of readdirSync(dir)) {
      const full = join(dir, n);
      if (statSync(full).isDirectory()) {
        if (!['node_modules', 'tests', 'fixtures'].includes(n)) walk(full);
      } else if (/\.(php|html|json|ts|mjs|md)$/.test(n)) files.push(full);
    }
  };
  for (const d of ['wp-content/plugins/kplant-core/config', 'wp-content/plugins/kplant-core/src', 'wp-content/themes/kplant', 'content/pages', 'dev/mu-plugins']) walk(join(ROOT, d));
  const RE = /https?:\/\/(?:m\.)?(?:booking\.naver\.com|pf\.kakao\.com|talk\.naver\.com|(?:m\.)?place\.naver\.com|place\.map\.kakao\.com|(?:rss\.)?blog\.naver\.com|www\.instagram\.com|www\.youtube\.com)\/[A-Za-z0-9_\-./]+/g;

  it('예약·채널·플레이스·블로그·인스타그램 주소는 목록 안의 것만', () => {
    const bad: string[] = [];
    for (const f of files) {
      for (const m of readFileSync(f, 'utf8').match(RE) ?? []) {
        const url = m.replace(/[.)]+$/, '');
        if (/\/(?:…|\.\.\.)?$/.test(url) && url.split('/').length <= 4) continue; // 예시 표기(호스트만)
        if (/PostView\.naver$|\/s\/desktop\//.test(url)) continue; // 글 주소 틀(블로그 ID 는 설정에서)·아이콘 출처 주석
        if (!id.allowed.some((a) => url.startsWith(a))) bad.push(`${f.slice(ROOT.length + 1)}: ${url}`);
      }
    }
    expect(bad).toEqual([]);
  });

  it('전화는 대표번호 하나', () => {
    const tels = new Set<string>();
    for (const f of files) for (const m of readFileSync(f, 'utf8').match(/\b0\d{1,2}-\d{3,4}-\d{4}\b/g) ?? []) tels.add(m);
    expect([...tels].filter((t) => t !== '032-542-2879' && !t.startsWith('02-580') && !t.startsWith('02-3480') && !t.startsWith('02-392'))).toEqual([]);
  });
});

describe('테마 사진 = 검수 완료 목록(materials/web/approved.json)', () => {
  it('assets/img 의 사진 파일은 모두 목록에 있고 내용(sha256)이 같다', () => {
    const approved = JSON.parse(readFileSync(join(ROOT, 'materials/web/approved.json'), 'utf8')) as { file: string; sha256: string }[];
    const hashes = new Set(approved.map((a) => a.sha256));
    const bad: string[] = [];
    const walk = (dir: string) => {
      for (const n of readdirSync(dir)) {
        const full = join(dir, n);
        if (statSync(full).isDirectory()) walk(full);
        else if (/\.(jpe?g|png|webp|avif)$/i.test(n) && n !== 'naver-blog.png') {
          if (!hashes.has(createHash('sha256').update(readFileSync(full)).digest('hex'))) bad.push(full.slice(ROOT.length + 1));
        }
      }
    };
    walk(join(ROOT, 'wp-content/themes/kplant/assets/img'));
    expect(bad).toEqual([]);
  });
});

/**
 * 의료광고 금지 표현 판정(tools/ad-rules/rules.ts — 정본 kplant-core/config/ad-rules.json).
 * 시험 문장은 tests/fixtures/ad-rules/cases.json — PHP 시험(kplant-core/tests/ad-rules.test.php)이 같은 파일을 읽는다.
 */
import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import { adHits, checkT2Source } from '../../tools/ad-rules/rules';

const cases = JSON.parse(readFileSync(new URL('../fixtures/ad-rules/cases.json', import.meta.url), 'utf8')) as { text: string; hit: boolean }[];

describe('adHits', () => {
  it('시험 문장이 충분하다(걸림·안 걸림 각각 20개 이상)', () => {
    expect(cases.filter((c) => c.hit).length).toBeGreaterThanOrEqual(20);
    expect(cases.filter((c) => !c.hit).length).toBeGreaterThanOrEqual(20);
  });
  it.each(cases.filter((c) => c.hit).map((c) => c.text))('걸림: %s', (text) => {
    expect(adHits(text).length).toBeGreaterThan(0);
  });
  it.each(cases.filter((c) => !c.hit).map((c) => c.text))('통과: %s', (text) => {
    expect(adHits(text)).toEqual([]);
  });
  it('걸린 자리와 규칙 이름을 돌려준다', () => {
    expect(adHits('우리는 임플란트 전문 병원입니다')[0]).toMatchObject({ match: '전문', index: 9, rule: expect.stringContaining('전문') });
  });
});

describe('checkT2Source', () => {
  it('부작용 구역이 없거나 비면 오류', () => {
    expect(checkT2Source({ sections: {} })).toEqual(['부작용 구역 없음']);
    expect(checkT2Source({ sections: { '부작용과 주의사항': '  ' } })).toEqual(['부작용 구역 없음']);
  });
  it('80자 미만이면 오류, 이상이면 통과', () => {
    expect(checkT2Source({ sections: { '부작용과 주의사항': '붓고 아플 수 있습니다.' } })[0]).toMatch(/너무 짧음/);
    expect(checkT2Source({ sections: { '부작용과 주의사항': '가'.repeat(80) } })).toEqual([]);
  });
});

/**
 * 의료광고 금지 표현 정규식(tests/e2e/ad-rules.ts) — "아동발달전문지도사" 자격명 하나만 예외(대표 확인 2026-11-25), 전문의 사칭 검사는 그대로.
 */
import { describe, expect, it } from 'vitest';
import { AD_BANNED } from '../e2e/ad-rules';

describe('AD_BANNED', () => {
  it.each(['아동발달전문지도사 1급', '소아청소년과 전문의', '아동발달전문지도사 1급 · 언어발달지도사 1급 · 소아청소년과 전문의'])('통과: %s', (text) => {
    expect(text).not.toMatch(AD_BANNED);
  });

  it.each([
    '성장 전문 병원',
    '성조숙증 전문',
    '아동발달전문가',
    '아동발달전문 클리닉',
    '아동발달 전문',
    '소아 전문 클리닉',
    '최초의 배달이유식',
    '치료 후기',
    '아동발달전문지도사 1급 · 성장 전문',
  ])('걸림: %s', (text) => {
    expect(text).toMatch(AD_BANNED);
  });
});

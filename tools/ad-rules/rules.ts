/**
 * 의료광고 금지 표현 판정(설계서 §6A) — 정본은 wp-content/plugins/kplant-core/config/ad-rules.json.
 * PHP(Kplant\Core\AdRules::hits)와 같은 순서로 판정한다 — 두 쪽 시험이 tests/fixtures/ad-rules/cases.json 을 같이 읽는다.
 * 정규식 엔진 차이를 피하려고 문자열 찾기만 쓴다.
 */
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

export interface AdRule {
  term: string;
  rule: string;
  exceptions?: string[];
  next?: string[];
  notNext?: string[];
  gap?: string[];
  skipIfNext?: string[];
}
export interface AdHit {
  match: string;
  index: number;
  rule: string;
}

const FILE = fileURLToPath(new URL('../../wp-content/plugins/kplant-core/config/ad-rules.json', import.meta.url));
const DATA = JSON.parse(readFileSync(FILE, 'utf8')) as { negationTails: string[]; banned: AdRule[] };

/** 규칙 파일 오류(빈 목록·term 없는 항목) — PHP 와 같이 모든 글을 걸리게 한다(검사 없이 통과시키지 않는다). */
export const rulesBroken = (data: unknown): boolean => {
  const banned = (data as { banned?: unknown } | null)?.banned;
  return !Array.isArray(banned) || banned.length === 0 || banned.some((r) => !r || typeof (r as AdRule).term !== 'string' || (r as AdRule).term === '');
};
const BROKEN = rulesBroken(DATA);
export const AD_RULES: AdRule[] = BROKEN ? [] : DATA.banned;
export const NEGATION_TAILS: string[] = DATA.negationTails;
export const ALLOWED_SPECIALIST = ['통합치의학과 전문의', '치과보존과 전문의', '치과교정과 전문의'];

/** term 뒤에서 gap 낱말을 찾는 범위(글자)와 부정 꼬리를 찾는 범위. PHP 와 같은 값. */
const GAP_SPAN = 8;
const TAIL_SPAN = 12;
const SENTENCE_ENDS = ['.', '!', '?', '\n'];
const STOPS = ['.', '!', '?', '\n', ',', '·', '|', '(', ')', '/'];

const chars = (s: string): string[] => Array.from(s);

export function adHits(text: string): AdHit[] {
  if (BROKEN) return text.trim() === '' ? [] : [{ match: '(금지 표현 규칙 파일을 읽지 못했습니다)', index: 0, rule: '규칙 파일 오류' }];
  const t = chars(text);
  const hits: AdHit[] = [];
  const at = (i: number, word: string): boolean => {
    const w = chars(word);
    for (let k = 0; k < w.length; k++) if (t[i + k] !== w[k]) return false;
    return true;
  };
  for (const r of AD_RULES) {
    const term = chars(r.term);
    for (let i = 0; i + term.length <= t.length; i++) {
      if (!at(i, r.term)) continue;
      let end = i + term.length;
      // ② 낱말 안 예외: 예외 낱말이 이 자리를 품고 있으면 넘어간다.
      if (
        (r.exceptions ?? []).some((ex) => {
          const e = chars(ex);
          for (let s = Math.max(0, i - e.length + 1); s <= i; s++) if (at(s, ex) && s + e.length >= end) return true;
          for (let s = i; s <= i; s++) if (at(s, ex)) return true;
          return false;
        })
      )
        continue;
      // ③ 바로 뒤 조건
      const after = t[end] === ' ' ? end + 1 : end;
      if (r.next && !r.next.some((n) => at(after, n))) continue;
      if (r.notNext && r.notNext.some((n) => at(end, n))) continue;
      // ④ 사이 조건
      if (r.gap) {
        let found = -1;
        for (let j = end; j <= end + GAP_SPAN && j < t.length && found < 0; j++) {
          if (STOPS.includes(t[j])) break;
          for (const g of r.gap) if (at(j, g)) found = j + chars(g).length;
        }
        if (found < 0) continue;
        end = found;
      }
      // ⑤ 바로 뒤가 skipIfNext 로 시작하면(증상 설명 문장) 넘어간다
      if (r.skipIfNext && r.skipIfNext.some((n) => at(end, n))) continue;
      // ⑥ 부정 꼬리
      let stop = Math.min(t.length, end + TAIL_SPAN);
      for (let j = end; j < stop; j++) if (SENTENCE_ENDS.includes(t[j])) stop = j;
      const tail = t.slice(end, stop).join('');
      if (NEGATION_TAILS.some((n) => tail.includes(n))) continue;
      hits.push({ match: t.slice(i, end).join(''), index: i, rule: r.rule });
    }
  }
  return hits.sort((a, b) => a.index - b.index);
}

/** 금지 표현이 있으면 true(e2e·verify 의 한 줄 판정용). */
export const adBanned = (text: string): boolean => adHits(text).length > 0;

/** 진료 상세(T2) 원고 검사 — 부작용 구역이 없거나 비었거나 너무 짧으면 오류 문구. */
export const SIDE_EFFECT_HEADING = '부작용과 주의사항';
export const SIDE_EFFECT_MIN = 80;
export function checkT2Source(src: { sections: Record<string, string> }): string[] {
  const body = (src.sections[SIDE_EFFECT_HEADING] ?? '').replace(/\s+/g, '');
  if (body === '') return ['부작용 구역 없음'];
  if (chars(body).length < SIDE_EFFECT_MIN) return [`부작용 구역이 너무 짧음(${chars(body).length}자 < ${SIDE_EFFECT_MIN}자)`];
  return [];
}

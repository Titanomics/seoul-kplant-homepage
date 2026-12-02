/**
 * Task 13 — 시드 렌더 = 테마 PHP 패턴 함수(글자 하나까지). "패턴의 잠금 속성 유지"(계획 Task 13)를 양쪽에서 같은 파일로 확인한다:
 *   1) 여기(vitest): 원고 → toMarkupInput(PHP 함수 이름·입력 배열) → renderPage 결과가 기준 파일 seed-render.json 과 같다.
 *   2) PHP(`pnpm test:php` — wp-content/plugins/kplant-core/tests/seed-render.test.php): 같은 파일의 입력으로 테마 함수
 *      (kplant_t2_markup·kplant_t3_markup·kplant_t4_markup·kplant_t5_clinic_markup·kplant_t5_doctor_markup)를 부르면 같은 마크업.
 * 기준 파일은 SEED_PARITY_WRITE=1 로 다시 쓴다(그다음 PHP 시험이 테마와 같은지 판정 — 기준 파일만 고쳐서는 통과 못 함).
 */
import { readFileSync, writeFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import { renderPage, toMarkupInput } from '../src/render';
import { parseSource } from '../src/source';

const PARITY = new URL('../../../wp-content/plugins/kplant-core/tests/fixtures/seed-render.json', import.meta.url);

const CASES: [name: string, url: URL][] = [
  ['_sample.md', new URL('../../../content/pages/_sample.md', import.meta.url)],
  ['_guide.md', new URL('./fixtures/guide.md', import.meta.url)],
  ['_info.md', new URL('./fixtures/info.md', import.meta.url)],
  ['_info-hours.md', new URL('./fixtures/info-hours.md', import.meta.url)],
  ['_entity-clinic.md', new URL('./fixtures/entity-clinic.md', import.meta.url)],
  ['_entity-doctor.md', new URL('./fixtures/entity-doctor.md', import.meta.url)],
  ['_entity-team.md', new URL('./fixtures/entity-team.md', import.meta.url)],
];

const actual = CASES.map(([name, url]) => {
  const { src } = parseSource(readFileSync(url, 'utf8'), name);
  if (name === '_entity-doctor.md') src.photo = { src: 'assets/img/doctor-01-director.webp', alt: '고시환 대표원장' };
  const themeUrl = 'http://127.0.0.1:9413/wp-content/themes/kplant';
  const { fn, input } = toMarkupInput(src, themeUrl);
  return { name, fn, input, html: renderPage(src, themeUrl) };
});

if (process.env.SEED_PARITY_WRITE === '1') writeFileSync(PARITY, `${JSON.stringify(actual, null, 1)}\n`);

describe('시드 렌더 = 테마 PHP 패턴 함수 기준 파일', () => {
  const expected = JSON.parse(readFileSync(PARITY, 'utf8')) as typeof actual;

  it('kind 마다 하나씩(T2·T3·T4·T4 진료시간 설정 표·T5 병원·T5 원장)', () => {
    expect(expected.map((e) => e.fn)).toEqual(['kplant_t2_markup', 'kplant_t3_markup', 'kplant_t4_markup', 'kplant_t4_markup', 'kplant_t5_clinic_markup', 'kplant_t5_doctor_markup', 'kplant_t5_team_markup']);
  });

  it.each(actual.map((a, i) => [a.name, i] as const))('%s — 입력 배열·마크업이 기준 파일과 같다', (_name, i) => {
    expect(actual[i].fn).toBe(expected[i].fn);
    expect(actual[i].input).toEqual(expected[i].input);
    expect(actual[i].html).toBe(expected[i].html);
  });
});

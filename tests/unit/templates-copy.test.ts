/**
 * Task 8 — 자식 테마 2(T3·T4·T5 패턴·허브·T6 게시판 템플릿)의 파일 규칙. 워드프레스 없이 파일만 읽는다.
 *
 * ① 패턴 4개(계획 Task 8 Files)가 있고 머리말(Slug·Categories·Post Types)이 맞다.
 * ② T2~T5 본문 바깥 그룹은 templateLock "contentOnly"(직원은 글자만 — 잠금 해제는 kplant_unlock_blocks 권한, functions.php).
 * ③ 금지 문구 0건 — 패턴 기본 문구·본문 마크업 함수·로컬 시드·템플릿(설명 주석 줄은 빼고 실제 글자만):
 *    - 의료광고(의료법 제56조 제2항 — 2026-11-13 코디네이터 확인): 치료경험담(후기·체험기·별점·리뷰), 전후 사진·치료 사례, 시술 장면,
 *      결과 보장(보증·A/S), 근거 없는 실적·최상급("최초"·"최고"·"1위"·"100%"·"완치"), "○○ 전문" 명칭(전문의 자격 표기는 허용), 비급여 할인·이벤트.
 *    - 계획 Global Constraints 금지 문자열(000-0000·HS 문자열).
 *    - 시험·시드 글의 병원 확인 대상 표시([미확인]·C##)는 공개 시험 콘텐츠에 넣지 않는다(Task 8 수정 1 F5 — T2 포함 시드 전체. 원천표 copy-sources.md 기록은 그대로).
 * ④ T3·T4·T5(병원·원장) 본문 마크업 함수마다 검토 배지 블록 1개(Task 8 수정 1 F1 — 원장 승인 화면 배지 = JSON-LD reviewedBy 와 같은 조건).
 */
import { LEAK_TERMS, PLACEHOLDER_TERMS } from '../../tools/ad-rules/leak';
import { readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';

const ROOT = join(__dirname, '../..');
const THEME = join(ROOT, 'wp-content/themes/kplant');
const read = (...p: string[]) => readFileSync(join(...p), 'utf8');

/** PHP·HTML 파일에서 설명 주석 줄(/**, *, //, <!-- 설명 -->가 아닌 블록 주석은 남김)을 뺀 실제 글자. */
function textOf(source: string): string {
  return source
    .split('\n')
    .filter((line) => !/^\s*(\/\*\*?|\*|\/\/)/.test(line))
    .join('\n');
}

const PATTERNS = [
  { file: 'guide-question.php', slug: 'kplant/guide-question', wrapper: 'kplant-t3' },
  { file: 'info-table-page.php', slug: 'kplant/info-table-page', wrapper: 'kplant-t4' },
  { file: 'entity-clinic.php', slug: 'kplant/entity-clinic', wrapper: 'kplant-t5' },
  { file: 'entity-doctor.php', slug: 'kplant/entity-doctor', wrapper: 'kplant-t5' },
];

const AD_BANNED: [RegExp, string][] = [
  [/후기|체험기|경험담/, '치료경험담'],
  [/별점|리뷰|★/, '별점·리뷰'],
  [/전\s?[·・]?\s?후\s?사진|비포|애프터|before\s*&?\s*after/i, '전후 사진'],
  [/치료\s?사례|시술\s?사례|시술\s?장면/, '치료 사례·시술 장면'],
  [/보증|A\/S|애프터\s?서비스/, '결과 보장'],
  [/최초|최고|유일|1위|100\s?%|완치|반드시 효과|부작용 없/, '근거 없는 실적·최상급'],
  [/전문(?!의)/, '"○○ 전문" 명칭(전문의 자격 표기는 허용)'],
  [/할인|이벤트|특가/, '할인·이벤트'],
];
const GLOBAL_BANNED = [...PLACEHOLDER_TERMS, ...LEAK_TERMS];

describe('Task 8 패턴 파일', () => {
  for (const p of PATTERNS) {
    it(`${p.file} — 머리말(Slug ${p.slug} · Categories kplant · Post Types page)`, () => {
      const src = read(THEME, 'patterns', p.file);
      expect(src).toMatch(new RegExp(`^ \\* Slug: ${p.slug.replace('/', '\\/')}$`, 'm'));
      expect(src).toMatch(/^ \* Categories: kplant$/m);
      expect(src).toMatch(/^ \* Post Types: page$/m);
    });
  }

  it('T3·T4·T5 병원·T5 원장 본문 마크업 함수마다 검토 배지 블록(wp:kplant/review-badge) 1개 — 원장 승인 화면 배지(수정 1 F1)', () => {
    const src = read(THEME, 'inc/page-markup.php');
    for (const fn of ['kplant_t3_markup', 'kplant_t4_markup', 'kplant_t5_clinic_markup', 'kplant_t5_doctor_markup']) {
      const start = src.indexOf(`function ${fn}(`);
      expect(start, fn).toBeGreaterThan(0);
      const next = src.indexOf('\nfunction ', start + 1);
      const body = textOf(src.slice(start, next < 0 ? undefined : next));
      expect(body.match(/wp:kplant\/review-badge/g) ?? [], `${fn} 검토 배지`).toHaveLength(1);
    }
  });

  it('T2~T5 본문 마크업 함수의 바깥 그룹 = templateLock "contentOnly"(직원은 글자만)', () => {
    const t2 = read(THEME, 'inc/t2-markup.php');
    const t345 = read(THEME, 'inc/page-markup.php');
    // PHP 문자열 안의 JSON 이라 따옴표 앞에 역슬래시가 있다(\"templateLock\":\"contentOnly\").
    expect(t2, 'T2 바깥 그룹').toMatch(/templateLock\\?":\\?"contentOnly[^\n]*kplant-t2/);
    for (const cls of ['kplant-t3', 'kplant-t4', 'kplant-t5']) {
      expect(t345, `${cls} 바깥 그룹`).toContain(cls);
    }
    expect(t345, 'T3~T5 바깥 그룹은 한 함수(contentOnly)로 만든다').toMatch(/templateLock[^\n]*contentOnly/);
  });
});

describe('금지 문구 0건(패턴·본문 마크업·시드·템플릿)', () => {
  const files: [string, string][] = [
    ...readdirSync(join(THEME, 'patterns')).map((f) => [`patterns/${f}`, read(THEME, 'patterns', f)] as [string, string]),
    ...readdirSync(join(THEME, 'templates')).map((f) => [`templates/${f}`, read(THEME, 'templates', f)] as [string, string]),
    ['inc/page-markup.php', read(THEME, 'inc/page-markup.php')],
    ['dev/mu-plugins/kplant-dev-seed.php', read(ROOT, 'dev/mu-plugins/kplant-dev-seed.php')],
  ];

  for (const [re, label] of AD_BANNED) {
    it(`의료광고 금지 — ${label}`, () => {
      const hits = files.flatMap(([name, src]) =>
        textOf(src)
          .split('\n')
          .filter((line) => re.test(line))
          .map((line) => `${name}: ${line.trim().slice(0, 120)}`),
      );
      expect(hits).toEqual([]);
    });
  }

  it('계획 Global Constraints 금지 문자열', () => {
    const hits = files.flatMap(([name, src]) => GLOBAL_BANNED.filter((s) => src.includes(s)).map((s) => `${name}: ${s}`));
    expect(hits).toEqual([]);
  });

  it('로컬 시드 글 전체(T2·T3·T4·T5·공지 — 공개 시험 콘텐츠)·패턴에 [미확인]·C## 표시 없음(Task 8 수정 1 F5 — 원천표 docs/design/copy-sources.md 의 기록은 그대로)', () => {
    const seed = read(ROOT, 'dev/mu-plugins/kplant-dev-seed.php');
    const hits = textOf(seed)
      .split('\n')
      .filter((line) => /\[미확인\]|\[미검증\]|\bC\d{1,2}\b/.test(line))
      .map((line) => line.trim().slice(0, 120));
    expect(hits, '시드 글').toEqual([]);
    for (const p of PATTERNS) {
      expect(textOf(read(THEME, 'patterns', p.file)), p.file).not.toMatch(/\[미확인\]|\bC\d{1,2}\b/);
    }
  });
});

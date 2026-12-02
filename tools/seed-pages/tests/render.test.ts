/**
 * Task 13 — 원고 → 블록 마크업(tools/seed-pages/src/render.ts). 계획 Step 1: `_sample.md` 렌더 블록 순서 = kind 의 패턴 순서 / FAQ 3개 → FAQ 항목 3.
 * 패턴 = 테마 inc/t2-markup.php(T2)·inc/page-markup.php(T3·T4·T5)와 같은 구조·잠금(바깥 그룹 templateLock contentOnly + lock move·remove).
 * PHP 함수와 글자 하나까지 같은지는 parity.test.ts(+ kplant-core/tests/seed-render.test.php)가 본다.
 */
import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import { parseSource } from '../src/source';
import { renderPage } from '../src/render';

const SAMPLE = readFileSync(new URL('../../../content/pages/_sample.md', import.meta.url), 'utf8');
const fixture = (name: string) => readFileSync(new URL(`./fixtures/${name}`, import.meta.url), 'utf8');

/** 마크업에서 표식들이 처음 나오는 위치 순서. 없는 표식은 -1. */
const positions = (html: string, marks: string[]) => marks.map((m) => html.indexOf(m));

const T2_ORDER = [
  'class="wp-block-heading kplant-t2__title"', // H1(질문형)
  'class="wp-block-group kplant-answer"', // 핵심 답변 상자
  'wp:kplant/review-badge', // 검토 배지(원장 승인 때만 그려짐)
  'kplant-sec-principle',
  'kplant-sec-process',
  'kplant-sec-compare',
  'kplant-sec-audience',
  'kplant-sec-info',
  'kplant-sec-faq',
  'wp:rank-math/faq-block',
];

describe('블록 순서 = kind 의 패턴 순서', () => {
  it('_sample.md(clinic → T2 clinic-detail): H1 → 핵심 답변 → 원리 → 과정 → 비교 → 이런 분께 → 정보표 → FAQ', () => {
    const html = renderPage(parseSource(SAMPLE, '_sample.md').src);
    const pos = positions(html, T2_ORDER);
    expect(pos.every((p) => p >= 0), JSON.stringify(pos)).toBe(true);
    expect([...pos].sort((a, b) => a - b)).toEqual(pos);
    // 질문 = H1, 페이지 제목은 H1 이 아니다(설계서 §5 T2 H1 질문형).
    expect(html).toContain('<h1 class="wp-block-heading kplant-t2__title">원고 시드 도구는 어떤 순서로 초안을 만드나요?</h1>');
  });

  it('원고의 구역 순서가 달라도 결과는 패턴 순서', () => {
    const [front, ...rest] = SAMPLE.split('\n## ');
    const shuffled = [front, ...rest.reverse()].join('\n## ');
    const a = renderPage(parseSource(SAMPLE, '_sample.md').src);
    const b = renderPage(parseSource(shuffled.endsWith('\n') ? shuffled : `${shuffled}\n`, '_sample.md').src);
    expect(b).toBe(a);
  });

  it('패턴의 잠금 속성 유지 — 바깥 그룹 하나, templateLock contentOnly + lock{move, remove}', () => {
    const html = renderPage(parseSource(SAMPLE, '_sample.md').src);
    expect(html.startsWith('<!-- wp:group {"tagName":"div","templateLock":"contentOnly","lock":{"move":true,"remove":true},"className":"kplant-t2","layout":{"type":"constrained"}} -->')).toBe(true);
    expect(html.endsWith('</div>\n<!-- /wp:group -->')).toBe(true);
  });

  it.each([
    ['guide.md', 'kplant-t3', ['kplant-t3__title', 'kplant-t3__answer', 'wp:kplant/review-badge', 'kplant-sec-basis', 'kplant-sec-question', 'kplant-sec-urgent']],
    ['info.md', 'kplant-t4', ['wp:kplant/review-badge', 'kplant-sec-table', 'kplant-sec-notes']],
    ['entity-clinic.md', 'kplant-t5 kplant-t5--clinic', ['kplant-t5__title', 'wp:kplant/review-badge', 'kplant-sec-facts', 'kplant-sec-intro']],
    ['entity-doctor.md', 'kplant-t5 kplant-t5--doctor', ['kplant-t5__title', 'wp:kplant/review-badge', 'kplant-sec-career', 'kplant-sec-philosophy']],
  ])('%s → %s 패턴 순서·잠금', (file, cls, marks) => {
    const html = renderPage(parseSource(fixture(file), `_${file}`).src);
    expect(html).toContain(`"templateLock":"contentOnly","lock":{"move":true,"remove":true},"className":"${cls}"`);
    const pos = positions(html, marks);
    expect(pos.every((p) => p >= 0), JSON.stringify(pos)).toBe(true);
    expect([...pos].sort((a, b) => a - b)).toEqual(pos);
  });
});

describe('FAQ = Rank Math FAQ 블록', () => {
  it('FAQ 3개 → FAQ 항목 3(블록 속성 questions 3 = 화면 항목 3)', () => {
    const html = renderPage(parseSource(SAMPLE, '_sample.md').src);
    expect(html.match(/<div class="rank-math-faq-item">/g) ?? []).toHaveLength(3);
    const attrs = /<!-- wp:rank-math\/faq-block (\{.*?\}) -->/.exec(html)?.[1];
    const parsed = JSON.parse(attrs!) as { questions: { id: string; title: string; content: string; visible: boolean }[] };
    expect(parsed.questions.map((q) => [q.id, q.title, q.content, q.visible])).toEqual([
      ['faq-1', '형식 시험 질문 하나는 무엇인가요?', '형식 시험 답변 하나입니다.', true],
      ['faq-2', '형식 시험 질문 둘은 무엇인가요?', '형식 시험 답변 둘입니다.', true],
      ['faq-3', '형식 시험 질문 셋은 무엇인가요?', '형식 시험 답변 셋입니다.', true],
    ]);
  });

  it('FAQ 0개 → 빈 FAQ 블록(속성 없음 — 패턴과 같음)', () => {
    const text = SAMPLE.replace(/faq:\n(?: {2}.*\n)+/, 'faq: []\n');
    const html = renderPage(parseSource(text, '_sample.md').src);
    expect(html).toContain('<!-- wp:rank-math/faq-block /-->');
    expect(html).not.toContain('rank-math-faq-item');
  });
});

describe('글자는 이스케이프 — 원고 글자가 블록·HTML 을 깨지 않는다', () => {
  it('< > & " \' -- 가 본문·블록 속성에 그대로 들어가지 않는다', () => {
    const text = SAMPLE.replace('형식 시험 답변 하나입니다.', 'A & "B" <i>x</i> --> \'y\'').replace('형식 시험 원리 문단 1입니다.', 'A & B <b> "c" \'d\'');
    const html = renderPage(parseSource(text, '_sample.md').src);
    expect(html).toContain('<p>A &amp; B &lt;b&gt; &quot;c&quot; &#039;d&#039;</p>');
    expect(html).not.toContain('<i>x</i>');
    const attrs = /<!-- wp:rank-math\/faq-block (\{.*?\}) -->/.exec(html)![1];
    expect(attrs).not.toMatch(/--|<|>|&(?!#)/);
    expect((JSON.parse(attrs) as { questions: { content: string }[] }).questions[0].content).toBe('A & "B" <i>x</i> --> \'y\'');
    expect(html).toContain('<div class="rank-math-answer">A &amp; &quot;B&quot; &lt;i&gt;x&lt;/i&gt; --&gt; &#039;y&#039;</div>');
  });
});

describe('원장 이력 네 칸(대표 2026-11-26 "그림처럼 4칸")', () => {
  const page = (name: string) => readFileSync(new URL(`../../../content/pages/${name}`, import.meta.url), 'utf8');
  const doctor = fixture('entity-doctor.md');

  it('고시환 대표원장 원고 → 이력 표(직함·전문의·학력) 아래 묶음 네 칸, 옛 홈페이지 순서·글자(前, 쉼표·마지막 마침표)', () => {
    const html = renderPage(parseSource(page('about__doctors__go-sihwan.md'), 'about__doctors__go-sihwan.md').src, 'http://127.0.0.1:9412/wp-content/themes/kplant');
    const career = html.slice(html.indexOf('kplant-sec-career'), html.indexOf('kplant-sec-philosophy'));
    expect([...career.matchAll(/<th scope="row">(.*?)<\/th>/g)].map((m) => m[1])).toEqual(['직함', '전문의', '학력']);
    expect([...career.matchAll(/<h3 class="wp-block-heading">(.*?)<\/h3>/g)].map((m) => m[1])).toEqual(['주요경력', '학술활동', '대외활동', '출간 저서']);
    expect(career.match(/class="wp-block-group kplant-history__group"/g) ?? []).toHaveLength(4);
    expect(career.indexOf('</table>')).toBeLessThan(career.indexOf('kplant-history'));
    expect(career).toContain('<li>前, 방배동 홍은소아과 대표원장</li>');
    expect(career).toContain('<li>배달이유식 아기밥(닥터고 웰빙하우스) 창립</li>');
    expect(career).toContain('<li>외 유아 및 소아청소년 건강을 위한 총저서 37권 출판.</li>');
    expect(career).not.toContain('최초');
    expect(career).not.toContain('삼당사');
  });

  it('정헌종 원장 원고 → 사진 없이 이력 표 3줄(대표 문구 그대로), 묶음 칸·진료 철학 없음', () => {
    const html = renderPage(parseSource(page('about__doctors__jeong-heonjong.md'), 'about__doctors__jeong-heonjong.md').src);
    expect(html).not.toContain('kplant-t5__photo');
    expect(html).not.toContain('kplant-history');
    expect(html).not.toContain('kplant-sec-philosophy');
    expect([...html.matchAll(/<tr><th scope="row">(.*?)<\/th><td>(.*?)<\/td><\/tr>/g)].map((m) => [m[1], m[2]])).toEqual([
      ['직함', '원장'],
      ['진료', '매주 일요일 진료(매월 마지막주 일요일 휴진)'],
      ['경력', '중앙대학교, 서울대학교 소아과 전공의 수료'],
    ]);
  });

  it.each([
    ['표 앞에 묶음', doctor.replace('## 이력\n\n', '## 이력\n\n### 앞 묶음\n\n- 값\n\n'), '먼저 "- 항목: 값" 목록 하나'],
    ['묶음 뒤 목록 없음', doctor.replace('### 형식 시험 묶음 둘\n\n- 형식 시험 항목 3\n', '### 형식 시험 묶음 둘\n\n문단입니다.\n'), '"### 묶음" 다음에는 목록 하나'],
    ['묶음 이름 겹침', doctor.replace('### 형식 시험 묶음 둘', '### 형식 시험 묶음 하나'), '두 번 있다'],
  ])('이력 모양 오류 — %s', (_label, text, msg) => {
    expect(() => renderPage(parseSource(text, '_entity-doctor.md').src)).toThrow(msg);
  });
});

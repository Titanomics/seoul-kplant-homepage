/**
 * Task 13 — 원고 읽기(tools/seed-pages/src/source.ts). 계획 Step 1: `sources` 비면 오류 `출처 없음` / `answer` 120자 초과 경고.
 * 원고 = content/pages/<path를 __로 이은 이름>.md, frontmatter(YAML 일부) + 본문 `## 구역`(kind별).
 */
import { LEAK_SAMPLE } from '../../ad-rules/leak';
import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import { parseSource, sourceFileName } from '../src/source';

const SAMPLE = readFileSync(new URL('../../../content/pages/_sample.md', import.meta.url), 'utf8');

/** 원고 문자열 — frontmatter 한 줄을 바꾸거나 지운다(값 undefined = 줄 삭제). */
function withFront(text: string, key: string, value: string | undefined): string {
  const [, front, body] = /^---\r?\n([\s\S]*?)\r?\n---\r?\n([\s\S]*)$/.exec(text)!;
  const lines = front.split(/\r?\n/);
  const out: string[] = [];
  let skipping = false;
  let done = false;
  for (const line of lines) {
    if (skipping && /^\s/.test(line)) continue;
    skipping = false;
    if (line.startsWith(`${key}:`)) {
      skipping = true; // 블록 값(목록) 줄도 같이 바꾼다
      if (value !== undefined) out.push(`${key}: ${value}`);
      done = true;
      continue;
    }
    out.push(line);
  }
  if (!done && value !== undefined) out.push(`${key}: ${value}`);
  return `---\n${out.join('\n')}\n---\n${body}`;
}

describe('parseSource — _sample.md', () => {
  it('frontmatter·구역을 읽는다(형식 시험용, 로컬 전용)', () => {
    const { src, warnings } = parseSource(SAMPLE, '_sample.md');
    expect(src.path).toBe('implant/seed-sample');
    expect(src.kind).toBe('clinic');
    expect(src.local_only).toBe(true);
    expect(src.sources).toEqual([{ title: '원고 시드 형식 시험용 출처(실제 출처 아님)', url: 'https://example.com/seed-sample-source', accessed: '2026-11-16' }]);
    expect(src.faq).toHaveLength(3);
    expect(src.faq[0]).toEqual({ q: '형식 시험 질문 하나는 무엇인가요?', a: '형식 시험 답변 하나입니다.' });
    expect(Object.keys(src.sections)).toEqual(['원리', '과정', '비교', '이런 분께', '부작용과 주의사항', '치료 후 관리', '정보표']);
    expect(warnings).toEqual([]);
  });

  it('원고 파일 이름 = path 의 / 를 __ 로', () => {
    expect(sourceFileName('implant/precocious-puberty')).toBe('implant__precocious-puberty.md');
  });
});

describe('출처 없음', () => {
  it('sources: [] → 오류 "출처 없음"', () => {
    expect(() => parseSource(withFront(SAMPLE, 'sources', '[]'), '_sample.md')).toThrow(/출처 없음/);
  });
  it('sources 줄이 없음 → 오류 "출처 없음"', () => {
    expect(() => parseSource(withFront(SAMPLE, 'sources', undefined), '_sample.md')).toThrow(/출처 없음/);
  });
  it('병원소개(about/)·진료안내(guide/)는 출처 생략·빈 목록 허용, 의학 경로·비슷한 이름은 계속 오류', () => {
    for (const path of ['about/tour', 'about/doctors/kang-insik', 'guide/hours', 'guide']) {
      const text = withFront(SAMPLE, 'path', path);
      expect(parseSource(withFront(text, 'sources', undefined), '_sample.md').src.sources, path).toEqual([]);
      expect(parseSource(withFront(text, 'sources', '[]'), '_sample.md').src.sources, path).toEqual([]);
    }
    for (const path of ['implant/short-stature', 'health/fever', 'guidebook/x', 'about-us', 'pogok-pediatrics-hours-parking']) {
      expect(() => parseSource(withFront(withFront(SAMPLE, 'path', path), 'sources', undefined), '_sample.md'), path).toThrow(/출처 없음/);
    }
  });
  it('병원소개·진료안내라도 적은 출처는 그대로 검사(주소 형식)', () => {
    const text = withFront(SAMPLE, 'path', 'guide/certificates').replace('url: https://example.com/seed-sample-source', 'url: example.com/x');
    expect(() => parseSource(text, '_sample.md')).toThrow(/출처.*http/);
  });
  it('출처 주소가 http(s) 가 아님 → 오류', () => {
    const text = SAMPLE.replace('url: https://example.com/seed-sample-source', 'url: example.com/x');
    expect(() => parseSource(text, '_sample.md')).toThrow(/출처.*http/);
  });
});

describe('answer 120자 경고', () => {
  it('121자 → 경고(오류 아님)', () => {
    const long = '가'.repeat(121);
    const { warnings } = parseSource(withFront(SAMPLE, 'answer', long), '_sample.md');
    expect(warnings.join('\n')).toMatch(/answer 120자 초과\(121자\)/);
  });
  it('120자 → 경고 없음', () => {
    const { warnings } = parseSource(withFront(SAMPLE, 'answer', '가'.repeat(120)), '_sample.md');
    expect(warnings.join('\n')).not.toMatch(/answer/);
  });
});

describe('형식 오류는 요청 전에 막는다', () => {
  it.each([
    ['kind', 'blog', /kind/],
    ['data_asof', '2026-13-01', /data_asof/],
    ['path', '/Growth/Sample/', /path/],
    ['question', undefined, /question/],
  ])('%s=%s → 오류', (key, value, re) => {
    expect(() => parseSource(withFront(SAMPLE, key, value), '_sample.md')).toThrow(re);
  });

  it('파일 이름이 path 와 다름 → 오류(_ 로 시작하는 시험 원고는 예외)', () => {
    expect(() => parseSource(SAMPLE, 'implant__other.md')).toThrow(/파일 이름/);
    expect(() => parseSource(SAMPLE, 'implant__seed-sample.md')).not.toThrow();
  });

  it('kind 패턴에 없는 구역 → 오류', () => {
    expect(() => parseSource(`${SAMPLE}\n## 후기\n\n문단\n`, '_sample.md')).toThrow(/구역.*후기/);
  });

  it('FAQ 는 T2(clinic) 패턴에만 — 다른 kind 에 FAQ 가 있으면 오류', () => {
    const text = withFront(SAMPLE, 'kind', 'info');
    expect(() => parseSource(text, '_sample.md')).toThrow(/FAQ|faq/);
  });

  it('금지 문자열(Global Constraints·[미확인]) → 오류', () => {
    for (const bad of ['<br>', '000-0000', LEAK_SAMPLE, '[미확인]']) {
      expect(() => parseSource(SAMPLE.replace('형식 시험 원리 문단 1입니다.', `형식 시험 ${bad}`), '_sample.md'), bad).toThrow(/금지 문자열/);
    }
  });

  it('검토자·검토일은 원고에 쓰지 않는다(원장 승인 때 자동) → 오류', () => {
    expect(() => parseSource(withFront(SAMPLE, 'reviewed_by', '1'), '_sample.md')).toThrow(/reviewed_by/);
  });

  it('SEO 길이 범위 밖 → 경고(title 50~60, description 150~160)', () => {
    const { warnings } = parseSource(withFront(SAMPLE, 'seo_title', '짧은 제목'), '_sample.md');
    expect(warnings.join('\n')).toMatch(/seo_title/);
  });
});

describe('hours_table — info 표 자리에 진료시간 설정 표 블록(2026-11-25 "홈 진료시간 표와 같은 값 한 곳에서")', () => {
  const INFO_HOURS = readFileSync(new URL('./fixtures/info-hours.md', import.meta.url), 'utf8');
  const INFO = readFileSync(new URL('./fixtures/info.md', import.meta.url), 'utf8');

  it('info + hours_table: true → "## 표" 없이 통과, 렌더는 표 대신 kplant/hours-table 블록', async () => {
    const { src } = parseSource(INFO_HOURS, '_info-hours.md');
    expect(src.hours_table).toBe(true);
    expect('표' in src.sections).toBe(false);
    const { renderPage, toMarkupInput } = await import('../src/render');
    expect(toMarkupInput(src)).toEqual({ fn: 'kplant_t4_markup', input: { hoursTable: true, notes: ['형식 시험 주석 하나.', '진료문의 032-542-2879'] } });
    const html = renderPage(src);
    expect(html).toContain('<!-- wp:kplant/hours-table /-->');
    expect(html).not.toContain('wp:table');
  });

  it('hours_table 이 없으면 false(기존 원고 그대로)', () => {
    expect(parseSource(INFO, '_info.md').src.hours_table).toBe(false);
  });

  it('hours_table: true 인데 "## 표" 도 있으면 오류(같은 시간을 두 벌로 두지 않는다)', () => {
    expect(() => parseSource(withFront(INFO, 'hours_table', 'true'), '_info.md')).toThrow(/hours_table: true 면 "## 표" 를 쓰지 않는다/);
  });

  it('info 가 아닌 원고의 hours_table → 오류, true/false 가 아니면 오류', () => {
    expect(() => parseSource(withFront(SAMPLE, 'hours_table', 'true'), '_sample.md')).toThrow(/hours_table 은 info\(T4\) 원고에만/);
    expect(() => parseSource(withFront(INFO_HOURS, 'hours_table', '"yes"'), '_info-hours.md')).toThrow(/hours_table 은 true 또는 false/);
  });

  it('실제 원고 guide/hours 는 진료시간 설정 표 블록을 쓴다', async () => {
    const text = readFileSync(new URL('../../../content/pages/guide__hours.md', import.meta.url), 'utf8');
    const { src } = parseSource(text, 'guide__hours.md');
    const { renderPage } = await import('../src/render');
    expect(src.hours_table).toBe(true);
    expect(renderPage(src)).toContain('<!-- wp:kplant/hours-table /-->');
  });
});

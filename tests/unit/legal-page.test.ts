/**
 * 개인정보처리방침 페이지(대표 승인 2026-11-25) — 저장소 원문(content/legal/privacy.md)이 02 초안 사본(docs/legal/privacy-policy-draft-2026-11-25.md)의
 * 본문과 글자 하나까지 같은지(문구 바꾸지 않음), 블록 마크업 변환이 형식을 지키는지.
 * 본문 = 시행일 줄부터 제14조 끝까지 · 인용 칸(> 초안 메모·근거·확인 메모) 뺌 · 부록 A·B 뺌(상담 게시판을 열 때만 — 저장소 문서로만).
 */
import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import { LegalPageError, PRIVACY_PAGE, legalMarkup, privacyMarkup } from '../../tools/legal-page';

const DRAFT = readFileSync(new URL('../../docs/legal/privacy-policy-draft-2026-11-25.md', import.meta.url), 'utf8');
const BODY = readFileSync(new URL('../../content/legal/privacy.md', import.meta.url), 'utf8');

/** 초안 → 게시 본문(시행일 줄 ~ 부록 A 앞, 인용 줄 뺌, 빈 줄 겹침 하나로, 끝 구분선 뺌). */
function bodyOf(draft: string): string {
  const lines = draft.split('\n');
  const start = lines.findIndex((l) => l.startsWith('**시행일:'));
  const end = lines.findIndex((l) => l.startsWith('## 부록 A'));
  const part = lines.slice(start, end);
  while (part.length && ['', '---'].includes(part[part.length - 1].trim())) part.pop();
  const out: string[] = [];
  for (const l of part) {
    if (l.startsWith('>')) continue;
    if (l.trim() === '' && out.length && out[out.length - 1].trim() === '') continue;
    out.push(l);
  }
  return `${out.join('\n').replace(/^\n+|\n+$/g, '')}\n`;
}

describe('개인정보처리방침 원문', () => {
  it('저장소 본문 = 02 초안 본문 그대로(문구 바꾸지 않음)', () => {
    expect(BODY).toBe(bodyOf(DRAFT));
  });

  it('시행일 자리표시·조문 14개·위탁 업체·책임자, 부록·초안 메모·게시 전 조건 인용은 없음', () => {
    expect(BODY.startsWith('**시행일: 【오픈일】**\n')).toBe(true);
    expect(BODY).toContain('1. 이 처리방침은 【오픈일】부터 적용합니다.');
    const h2 = [...BODY.matchAll(/^## (.+)$/gm)].map((m) => m[1]);
    expect(h2[0]).toBe('한눈에 보기');
    expect(h2.slice(1).map((t) => /^제(\d+)조 /.exec(t)?.[1])).toEqual(Array.from({ length: 14 }, (_, i) => String(i + 1)));
    expect(BODY).toContain('| 주식회사 읏차차 | 홈페이지 유지보수 |');
    expect(BODY).toContain('| 성명 | 고시환 |');
    for (const gone of ['부록', '초안 메모', '부분 확인 — 근거', '확인됨(대표', '(초안)']) expect(BODY, gone).not.toContain(gone);
    expect(BODY).not.toMatch(/^>/m);
  });
});

describe('legalMarkup — 블록 마크업', () => {
  const html = privacyMarkup();

  it('페이지 = 최상위 privacy · 제목 개인정보처리방침(바닥글 법적 링크 글자)', () => {
    expect(PRIVACY_PAGE).toEqual({ slug: 'privacy', title: '개인정보처리방침' });
  });

  it('h2 15개(한눈에 보기 + 제1~14조) · 표 6개 · 번호 목록 · 시행일 굵게 · H1 없음(템플릿이 제목)', () => {
    expect(html.match(/<!-- wp:heading -->/g)).toHaveLength(15);
    expect(html.match(/<!-- wp:table /g)).toHaveLength(6);
    expect(html.match(/<!-- wp:list \{"ordered":true\} -->/g)?.length).toBeGreaterThanOrEqual(6);
    expect(html).toContain('<p><strong>시행일: 【오픈일】</strong></p>');
    expect(html).not.toMatch(/<h1/);
    expect(html).toContain('<th>위탁받는 자</th><th>위탁 업무</th>');
    expect(html).toContain('<td>주식회사 읏차차</td><td>홈페이지 유지보수</td>');
  });

  it('글자는 이스케이프(따옴표·꺾쇠), 받지 않는 형식은 멈춘다', () => {
    expect(legalMarkup('## 가 <b>\n\n"따옴표" 문단')).toBe(
      '<!-- wp:heading -->\n<h2 class="wp-block-heading">가 &lt;b&gt;</h2>\n<!-- /wp:heading -->\n\n<!-- wp:paragraph -->\n<p>&quot;따옴표&quot; 문단</p>\n<!-- /wp:paragraph -->',
    );
    for (const bad of ['# 제목', '> 인용', '- 글머리 목록', '### 작은 제목', '<p>html</p>', '**짝 안 맞음', '---', '[링크](https://example.com)', '문단 첫 줄\n<b>둘째 줄 html</b>', '문단 첫 줄\n---']) {
      expect(() => legalMarkup(bad), bad).toThrow(LegalPageError);
    }
    expect(() => legalMarkup('| a | b |\n| --- | --- |\n| 1 |')).toThrow(/칸 수/);
    expect(() => legalMarkup('1. 하나\n이어짐')).toThrow(/번호 목록 바로 뒤에는 빈 줄/);
  });
});

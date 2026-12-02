/**
 * 개인정보처리방침 페이지 — 저장소 원문(content/legal/privacy.md)의 필수 내용과 블록 마크업 변환 형식.
 * 홈페이지에서 직접 받는 개인정보가 없다는 전제(상담 폼·회원·댓글 없음)의 처리방침이다.
 */
import { leakHits } from '../../tools/ad-rules/leak';
import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import { LegalPageError, PRIVACY_PAGE, legalMarkup, privacyMarkup } from '../../tools/legal-page';

const BODY = readFileSync(new URL('../../content/legal/privacy.md', import.meta.url), 'utf8');

describe('개인정보처리방침 원문', () => {
  it('시행일 자리표시·조문 14개·위탁 업체·책임자(강인식 대표원장 — 대표 답 2026-12-02)', () => {
    expect(BODY.startsWith('**시행일: 【오픈일】**\n')).toBe(true);
    expect(BODY).toContain('1. 이 처리방침은 【오픈일】부터 적용합니다.');
    const h2 = [...BODY.matchAll(/^## (.+)$/gm)].map((m) => m[1]);
    expect(h2[0]).toBe('한눈에 보기');
    expect(h2.slice(1).map((t) => /^제(\d+)조 /.exec(t)?.[1])).toEqual(Array.from({ length: 14 }, (_, i) => String(i + 1)));
    expect(BODY).toContain('서울케이플란트치과의원(이하 "병원")');
    expect(BODY).toContain('| 카페24 주식회사 | 홈페이지 서버(호스팅) 운영 |');
    expect(BODY).toContain('| 성명 | 강인식 |');
    expect(BODY).toContain('| 전화 | 032-542-2879 |');
    expect(BODY).toContain('| 홈페이지에서 직접 받는 개인정보 | 없음');
    expect(BODY).not.toMatch(/^>/m);
  });

  it('다른 병원 값·없는 연락처(팩스·전자우편)가 없다', () => {
    expect(leakHits(BODY)).toEqual([]);
    for (const gone of ['팩스', '전자우편']) expect(BODY, gone).not.toContain(gone);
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

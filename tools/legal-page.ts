/**
 * 법적 문서 페이지(개인정보처리방침) — 저장소 원문 content/legal/privacy.md → 워드프레스 블록 마크업(대표 승인 2026-11-25).
 *
 * 원문 = docs/legal/privacy-policy-draft-2026-11-25.md(병원확인 최소화 02 초안 그대로 사본)의 본문만 — 시행일 줄부터 제14조까지,
 * 초안 메모·근거 인용 칸(> …)·부록 A·B(상담 게시판을 열 때만 — 저장소 문서로만) 제외. 문구는 바꾸지 않는다(시험: tests/unit/legal-page.test.ts).
 * 시행일은 자리표시 【오픈일】 그대로 — 게시 전에 오픈일로 바꾼다(runbook §7 게시 전 조건).
 *
 * 쓰는 곳: setup-site(운영 — 없을 때만 **초안**으로 만든다, 게시는 게시 전 조건 뒤 사람이), fixtures(로컬 — 게시, 바닥글 법적 링크·화면 시험).
 * 페이지 = 최상위 slug `privacy`, 제목 `개인정보처리방침`(바닥글 법적 링크 글자 = 제목 — 시행령 제31조 제2항 "개인정보처리방침" 이름, 굵게는 테마 CSS
 * .kplant-footer-nav__legal a). H1 은 템플릿(kplant/page-title)이 그린다 — 본문은 h2 부터.
 *
 * 받는 마크다운(이 문서에 쓰인 것만): `## 제목` · 문단(빈 줄로 구분, 줄 이음) · `| 표 |`(머리 줄 + 구분 줄 + 내용) · `1. 번호 목록` · 줄 안 `**굵게**`.
 * 그 밖의 형식(# H1·### ·> 인용·- 목록·링크·HTML)은 오류 — 원문에 없는 형식이 들어오면 조용히 바꾸지 않고 멈춘다.
 */
import { readFileSync } from 'node:fs';
import { escHtml } from './seed-pages/src/render';

export const PRIVACY_PAGE = { slug: 'privacy', title: '개인정보처리방침' } as const;

export const PRIVACY_SOURCE = new URL('../content/legal/privacy.md', import.meta.url);

export class LegalPageError extends Error {}

/** 글자 → HTML(이스케이프 + **굵게** 만). */
function inline(text: string): string {
  if (/\[[^\]]*\]\([^)]*\)/.test(text)) throw new LegalPageError(`마크다운 링크는 받지 않는다(글자 그대로 쓴다): ${JSON.stringify(text.slice(0, 40))}`);
  const parts = text.split('**');
  if (parts.length % 2 === 0) throw new LegalPageError(`짝이 안 맞는 ** : ${JSON.stringify(text)}`);
  return parts.map((s, i) => (i % 2 === 1 ? `<strong>${escHtml(s)}</strong>` : escHtml(s))).join('');
}

const para = (text: string) => `<!-- wp:paragraph -->\n<p>${inline(text)}</p>\n<!-- /wp:paragraph -->`;

const heading = (text: string) => `<!-- wp:heading -->\n<h2 class="wp-block-heading">${inline(text)}</h2>\n<!-- /wp:heading -->`;

const olist = (items: string[]) =>
  `<!-- wp:list {"ordered":true} -->\n<ol class="wp-block-list">${items.map((t) => `<!-- wp:list-item -->\n<li>${inline(t)}</li>\n<!-- /wp:list-item -->`).join('')}</ol>\n<!-- /wp:list -->`;

const table = (head: string[], rows: string[][]) =>
  '<!-- wp:table {"hasFixedLayout":false,"className":"kplant-table"} -->\n<figure class="wp-block-table kplant-table"><table>' +
  `<thead><tr>${head.map((t) => `<th>${inline(t)}</th>`).join('')}</tr></thead>` +
  `<tbody>${rows.map((r) => `<tr>${r.map((t) => `<td>${inline(t)}</td>`).join('')}</tr>`).join('')}</tbody>` +
  '</table></figure>\n<!-- /wp:table -->';

/** 법적 문서 마크다운 → 블록 마크업(블록 사이 빈 줄 하나). */
export function legalMarkup(md: string): string {
  const lines = md.replace(/^﻿/, '').split(/\r?\n/);
  const out: string[] = [];
  let i = 0;
  const where = (n: number) => `${n + 1}번째 줄`;
  while (i < lines.length) {
    const line = lines[i];
    if (line.trim() === '') {
      i++;
      continue;
    }
    const h2 = /^## +(.+?)\s*$/.exec(line);
    if (h2) {
      out.push(heading(h2[1]));
      i++;
      continue;
    }
    if (/^(#|>|[-*] |<|-{3,}\s*$|\*{3,}\s*$)/.test(line)) throw new LegalPageError(`${where(i)}: 받지 않는 형식(## 제목·문단·표·번호 목록만) — ${JSON.stringify(line.slice(0, 40))}`);
    if (/^\s*\|/.test(line)) {
      const start = i;
      const rows: string[][] = [];
      while (i < lines.length && /^\s*\|/.test(lines[i])) {
        rows.push(lines[i].trim().replace(/^\|/, '').replace(/\|$/, '').split('|').map((c) => c.trim()));
        i++;
      }
      if (rows.length < 3 || !rows[1].every((c) => /^:?-{3,}:?$/.test(c))) throw new LegalPageError(`${where(start)}: 표는 머리 줄 + 구분 줄(| --- |) + 내용 줄`);
      const [head, , ...body] = rows;
      if (body.some((r) => r.length !== head.length)) throw new LegalPageError(`${where(start)}: 표의 칸 수가 줄마다 다르다`);
      out.push(table(head, body));
      continue;
    }
    if (/^\d+\. /.test(line)) {
      const items: string[] = [];
      while (i < lines.length && /^\d+\. /.test(lines[i])) {
        items.push(lines[i].replace(/^\d+\. +/, '').trim());
        i++;
      }
      if (i < lines.length && lines[i].trim() !== '') throw new LegalPageError(`${where(i)}: 번호 목록 바로 뒤에는 빈 줄`);
      out.push(olist(items));
      continue;
    }
    const text: string[] = [];
    while (i < lines.length && lines[i].trim() !== '' && !/^(#|>|\s*\||\d+\. |[-*] |<|-{3,}\s*$)/.test(lines[i])) {
      text.push(lines[i].trim());
      i++;
    }
    out.push(para(text.join(' ')));
  }
  return out.join('\n\n');
}

/** 개인정보처리방침 페이지 본문(블록 마크업) — 저장소 원문에서. */
export function privacyMarkup(): string {
  return legalMarkup(readFileSync(PRIVACY_SOURCE, 'utf8'));
}

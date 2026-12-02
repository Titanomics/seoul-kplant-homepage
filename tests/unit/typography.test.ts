/**
 * 수정 1차(대표 지시 2026-11-19 "문단 여백이나 글 단락 세부 수정 진행해 (줄넘김 이상하게 하지 말라고)") — 글 줄바꿈·문단 규칙(파일만 읽는다).
 *
 * ① 한글 단어 가운데서 끊기지 않게: body word-break keep-all. 긴 영문·숫자는 줄을 넘칠 때만 끊는다(overflow-wrap break-word —
 *    anywhere 는 최소 폭 계산까지 바꿔 좁은 칸에서 한글 낱말이 글자 단위로 끊긴다).
 * ② 제목·짧은 문구는 고르게(text-wrap balance), 본문은 pretty.
 * ③ 문단 여백·줄 간격은 한 기준(토큰 --kplant-lh-body · --kplant-flow)으로.
 * ④ 메뉴 이름 짧은 마디는 안 끊김(.kplant-nw nowrap) — 끊는 자리는 서버가 <wbr> 로 준다(menuLabel).
 * ⑤ 테마 PHP 가 화면 글에 <br> 을 넣지 않는다.
 */
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';

const THEME = join(__dirname, '../../wp-content/themes/kplant');
const css = readFileSync(join(THEME, 'assets/css/site.css'), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');

/** 선택자 → 선언 블록(같은 선택자가 여러 번이면 모두). @media 안쪽도 포함. */
function rules(): { selector: string; body: string }[] {
  const out: { selector: string; body: string }[] = [];
  const re = /([^{}]+)\{([^{}]*)\}/g;
  for (let m = re.exec(css); m; m = re.exec(css)) out.push({ selector: m[1].trim(), body: m[2] });
  return out;
}
const decl = (body: string, prop: string) => new RegExp(`(?:^|;|\\s)${prop}\\s*:\\s*([^;]+)`).exec(body)?.[1].trim();
const bySelector = (pred: (sel: string[]) => boolean) => rules().filter((r) => pred(r.selector.split(',').map((s) => s.trim())));

describe('글 줄바꿈·문단 규칙(site.css)', () => {
  it('① body: word-break keep-all · overflow-wrap break-word(anywhere 아님)', () => {
    const body = bySelector((s) => s.includes('body'));
    expect(body.map((r) => decl(r.body, 'word-break')).filter(Boolean)).toContain('keep-all');
    const wraps = body.map((r) => decl(r.body, 'overflow-wrap')).filter(Boolean);
    expect(wraps).toContain('break-word');
    expect(wraps).not.toContain('anywhere');
  });

  it('② 제목 h1~h4 = text-wrap balance · 본문 문단·목록 = text-wrap pretty', () => {
    // 부모 테마(Twenty Twenty-Five)가 h1~h6 에 pretty 를 같은 세기로 건다 → 우리 규칙은 'body h1' 처럼 한 단계 세게.
    const balance = bySelector((s) => ['h1', 'h2', 'h3', 'h4'].every((h) => s.includes(`body ${h}`))).map((r) => decl(r.body, 'text-wrap'));
    expect(balance).toContain('balance');
    const pretty = bySelector((s) => ['p', 'li', 'dd'].every((t) => s.includes(t))).map((r) => decl(r.body, 'text-wrap'));
    expect(pretty).toContain('pretty');
  });

  it('③ :root 토큰 --kplant-lh-body · --kplant-flow 를 두고 본문 문단 규칙이 그것을 쓴다', () => {
    const root = bySelector((s) => s.includes(':root')).map((r) => r.body).join(';');
    expect(decl(root, '--kplant-lh-body')).toMatch(/^1\.\d+$/);
    expect(decl(root, '--kplant-flow')).toMatch(/^[\d.]+(em|rem|px)$/);
    const usesLh = rules().filter((r) => /var\(--kplant-lh-body\)/.test(r.body));
    const usesFlow = rules().filter((r) => /var\(--kplant-flow\)/.test(r.body));
    expect(usesLh.length, 'line-height 토큰을 쓰는 규칙').toBeGreaterThanOrEqual(3);
    expect(usesFlow.length, '문단 여백 토큰을 쓰는 규칙').toBeGreaterThanOrEqual(2);
  });

  it('④ .kplant-nw = white-space nowrap · 메뉴 링크 text-wrap balance', () => {
    expect(bySelector((s) => s.includes('.kplant-nw')).map((r) => decl(r.body, 'white-space'))).toContain('nowrap');
    const menu = bySelector((s) => s.some((x) => /\.kplant-gnb__sub a$/.test(x))).map((r) => decl(r.body, 'text-wrap'));
    expect(menu).toContain('balance');
  });
});

describe('⑤ 테마 PHP — 화면 글에 손으로 넣은 <br> 없음', () => {
  for (const file of ['inc/class-blocks.php', 'inc/page-markup.php', 'inc/t2-markup.php']) {
    it(file, () => {
      const code = readFileSync(join(THEME, file), 'utf8')
        .split('\n')
        .filter((l) => !/^\s*(\/\*\*?|\*|\/\/)/.test(l))
        .join('\n');
      expect(code.match(/<br\s*\/?>/gi) ?? []).toEqual([]);
    });
  }
});

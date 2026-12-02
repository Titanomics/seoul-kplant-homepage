import { readFileSync, rmSync, writeFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import { parseSource, SourceError } from '../src/source';
import { renderPage } from '../src/render';

const doctor = readFileSync(new URL('./fixtures/entity-doctor.md', import.meta.url), 'utf8');
const theme = 'http://127.0.0.1:9413/wp-content/themes/kplant';
const team = doctor.replace(/## 이력[\s\S]*/, '## 의료진 안내\n\n아이와 온 가족을 진료합니다.\n\n몸과 마음을 함께 살핍니다.\n');
const withPhoto = (src: string) => doctor.replace('kind: entity', `kind: entity\nphoto:\n  src: ${src}\n  alt: 고시환 대표원장`);

describe('수정 2차 — 의료진 원고', () => {
  it('team: 제목·배지·의료진 안내만 같은 잠금 안에 출력', () => {
    const html = renderPage(parseSource(team, '_team.md').src, theme);
    expect(html).toContain('"templateLock":"contentOnly"');
    expect(html).toContain('kplant-t5 kplant-t5--team');
    expect(html).toContain('<!-- wp:kplant/review-badge /-->');
    expect(html).toContain('<h2 class="wp-block-heading">의료진 안내</h2>');
    expect(html).toContain('<p>몸과 마음을 함께 살핍니다.</p>');
    expect(html).not.toMatch(/병원 정보|병원 소개|진료 철학|이력/);
  });
  it.each(['병원 정보', '병원 소개', '이력', '진료 철학'])('team + %s 혼합 거부', (section) => {
    expect(() => renderPage(parseSource(`${team}\n## ${section}\n\n문단\n`, '_team.md').src, theme)).toThrow(SourceError);
  });
  it('테마 파일 사진은 목적 사이트 절대 주소와 alt로 렌더', () => {
    const html = renderPage(parseSource(withPhoto('assets/img/doctor-01-director.webp'), '_doctor.md').src, theme);
    expect(html).toContain(`<figure class="wp-block-image size-full kplant-t5__photo"><img src="${theme}/assets/img/doctor-01-director.webp" alt="고시환 대표원장"/></figure>`);
  });
  it.each(['assets/img/absent-doctor.webp', '../style.css', 'https://example.com/photo.webp'])('없는/테마 밖 사진 거부: %s', (src) => {
    expect(() => parseSource(withPhoto(src), '_doctor.md')).toThrow(/photo.*(파일|경로)/);
  });
  it('사진이 아닌 파일 거부(Codex P2): 실재하는 .txt·.php·이름만 .webp 인 글자 파일', () => {
    const dir = new URL('../../../wp-content/themes/kplant/assets/img/', import.meta.url);
    const names = ['__p2-not-image.txt', '__p2-not-image.php', '__p2-not-image.webp', '__p2-not-image.png'];
    try {
      for (const n of names) writeFileSync(new URL(n, dir), 'not an image\n');
      expect(() => parseSource(withPhoto('assets/img/__p2-not-image.txt'), '_doctor.md')).toThrow(/사진 파일/);
      expect(() => parseSource(withPhoto('assets/img/__p2-not-image.php'), '_doctor.md')).toThrow(/사진 파일/);
      expect(() => parseSource(withPhoto('assets/img/__p2-not-image.webp'), '_doctor.md')).toThrow(/사진 형식이 아니다/);
      expect(() => parseSource(withPhoto('assets/img/__p2-not-image.png'), '_doctor.md')).toThrow(/사진 형식이 아니다/);
      expect(parseSource(withPhoto('assets/img/doctor-01-director.webp'), '_doctor.md').src.photo?.src).toBe('assets/img/doctor-01-director.webp');
      expect(parseSource(withPhoto('assets/img/logo-horizontal.png'), '_doctor.md').src.photo?.src).toBe('assets/img/logo-horizontal.png');
    } finally {
      for (const n of names) rmSync(new URL(n, dir), { force: true });
    }
  });
  it('짧은 photo 맵도 받는다', () => {
    const source = doctor.replace('kind: entity', 'kind: entity\nphoto: {src: assets/img/doctor-01-director.webp, alt: 고시환 대표원장}');
    expect(renderPage(parseSource(source, '_doctor.md').src, theme)).toContain('kplant-t5__photo');
  });
  it('주소 없는 병원 제공 자료는 허용', () => {
    const source = team.replace('형식 시험용 출처(실제 출처 아님)', '병원 제공 자료(2026-10-22 받음)').replace(/    url: .*\r?\n/, '');
    expect(parseSource(source, '_team.md').src.sources[0].url).toBe('');
  });
  it('의학 출처 주소 생략은 거부', () => {
    expect(() => parseSource(doctor.replace(/    url: .*\r?\n/, ''), '_doctor.md')).toThrow(/http/);
  });
  it('병원 제공 자료라도 잘못된 주소·문자열 아닌 값은 거부', () => {
    for (const url of ['javascript:alert(1)', '/relative', 'https://', 'true']) {
      const source = team.replace('형식 시험용 출처(실제 출처 아님)', '병원 제공 자료').replace(/    url: .*\r?\n/, `    url: ${url}\n`);
      expect(() => parseSource(source, '_team.md')).toThrow(SourceError);
    }
  });
});

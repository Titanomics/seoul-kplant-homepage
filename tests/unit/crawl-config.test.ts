/**
 * Task 9 — robots 원본(wp-content/plugins/kplant-core/config/robots.txt)·Rank Math 설정(dev/rank-math-settings.json)·블루프린트 적용.
 * 응답(robots.txt·llms.txt·사이트맵)은 e2e crawl.spec.ts 가 본다. 여기서는 원본 파일의 규칙만.
 */
import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';

const read = (p: string) => readFileSync(new URL(`../../${p}`, import.meta.url), 'utf8');
const BOTS = ['GPTBot', 'OAI-SearchBot', 'ChatGPT-User', 'ClaudeBot', 'Claude-SearchBot', 'anthropic-ai', 'Google-Extended', 'PerplexityBot', 'Applebot-Extended', 'CCBot', 'Yeti'];

function groups(text: string): Map<string, string[]> {
  const out = new Map<string, string[]>();
  let current: string[] | null = null;
  for (const raw of text.split(/\r?\n/)) {
    const l = raw.trim();
    const ua = l.match(/^User-agent:\s*(.+)$/i);
    if (ua) out.set(ua[1].trim(), (current = []));
    else if (/^(Allow|Disallow):/i.test(l) && current) current.push(l);
    else if (l === '') current = null;
  }
  return out;
}

describe('config/robots.txt', () => {
  const text = read('wp-content/plugins/kplant-core/config/robots.txt');
  const g = groups(text);

  it('명시 허용 봇 11개(계획 Global Constraints) + 나머지(*) — 그룹마다 같은 차단 경로', () => {
    expect([...g.keys()].sort()).toEqual(['*', ...BOTS].sort());
    const common = g.get('*')!;
    expect(common).toEqual(['Disallow: /wp-admin/', 'Allow: /wp-admin/admin-ajax.php', 'Disallow: /*mod=document', 'Disallow: /*mod=editor', 'Disallow: /*mod=remove', 'Disallow: /*kboard_content_redirect=', 'Disallow: /*kboard_redirect=']);
    for (const bot of BOTS) expect(g.get(bot), bot).toEqual(['Allow: /', ...common]);
  });

  it('Sitemap 줄·전체 차단·llms 안내는 원본에 없다(코드가 홈 주소로 붙인다)', () => {
    expect(text).not.toMatch(/^Sitemap:/im);
    expect(text).not.toMatch(/^Disallow:\s*\/\s*$/im);
    expect(text).not.toContain('llms.txt');
  });
});

describe('dev/rank-math-settings.json', () => {
  const s = JSON.parse(read('dev/rank-math-settings.json'));

  it('사이트맵 켬·브레드크럼 켬·Rank Math 자체 LocalBusiness(Local SEO)·llms.txt 모듈 끔', () => {
    expect(s.modules.on).toContain('sitemap');
    expect(s.modules.off).toEqual(expect.arrayContaining(['local-seo', 'llms-txt']));
    expect(s.modules.on.filter((m: string) => s.modules.off.includes(m))).toEqual([]);
    expect(s.general.breadcrumbs).toBe('on');
    expect(s.sitemap).toMatchObject({ pt_page_sitemap: 'on', pt_post_sitemap: 'on', authors_sitemap: 'off' });
  });

  // 코디네이터 2026-11-26: 홈 <title> 이 "삼성아이웰소아청소년과 -"(Rank Math 기본 '%sitename% %page% %sep% %sitedesc%' — 태그라인이 비어 구분자만 남음)·
  // 2쪽 "… Page 2 of 2 -". 다른 쪽(%title% %sep% %sitename%)과 같은 형식 + 대표 승인 문구만(홈 히어로 보조 문구 = 병원 슬로건, docs/design/copy-sources.md §2-1 "확인").
  it('홈 제목 형식 = "병원 슬로건 %sep% %sitename%" — 빈 사이트 설명(%sitedesc%)·영어 쪽 번호(%page%) 변수 없음', () => {
    expect(s.titles.homepage_title).toBe('부모의 마음으로 미래의 건강과 꿈을 키웁니다 %sep% %sitename%');
    expect(s.titles.homepage_title).not.toMatch(/%sitedesc%|%page%|%pagenumber%/);
    expect(read('docs/design/copy-sources.md')).toContain('| 보조 문구 | "부모의 마음으로 미래의 건강과 꿈을 키웁니다" |');
    expect(read('wp-content/themes/kplant/patterns/home-hero.php')).toContain('<p class="kplant-hero__lead">부모의 마음으로 미래의 건강과 꿈을 키웁니다</p>');
  });

  it('블루프린트가 이 파일을 적용한다(파일 쓰기 → runPHP 병합)', () => {
    const bp = read('dev/blueprint.json');
    expect(bp).toContain('./rank-math-settings.json');
    expect(bp).toContain('kplant_dev_rank_math_settings');
  });
});

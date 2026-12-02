/**
 * 옛 주소 301 표(kplant-core/config/redirects.csv) — 기존 홈페이지 seoulkplant.kr 실측(analysis/kplant/site-crawl/crawl-2026-12-02.json)의
 * 200 응답 /sub/… 주소를 빠짐없이 덮고, 옛 쪽의 치료 이름과 도착 페이지 제목이 맞는지(다른 치료로 보내지 않는지) 본다.
 */
import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';

const read = (p: string) => readFileSync(new URL(`../../${p}`, import.meta.url), 'utf8');
const rows = read('wp-content/plugins/kplant-core/config/redirects.csv')
  .trim()
  .split('\n')
  .slice(1)
  .map((l) => l.split(','))
  .map(([from, query, to]) => ({ from, query, to }));
const crawl = JSON.parse(read('analysis/kplant/site-crawl/crawl-2026-12-02.json')) as { path: string; status: number; h1?: string[] }[];
const sitemap = JSON.parse(read('content/sitemap.json')) as { pages: { path: string; title: string; legacy?: string[] }[] };
const titleOf = (to: string) => sitemap.pages.find((p) => `/${p.path}/` === to)?.title;

describe('redirects.csv 형식', () => {
  it('머리글·열 3개·옛 주소 중복 없음·대상은 / 로 시작하고 끝난다', () => {
    expect(read('wp-content/plugins/kplant-core/config/redirects.csv').split('\n')[0]).toBe('from_path,from_query,to_path');
    expect(new Set(rows.map((r) => r.from)).size).toBe(rows.length);
    for (const r of rows) {
      expect(r.from, r.from).toMatch(/^\/sub\/[a-z_\/0-9]+\.php$/);
      expect(r.query, r.from).toBe('*');
      expect(r.to, r.from).toMatch(/^\/(?:[a-z0-9-]+\/)*$/);
    }
  });
});

describe('매핑 원천을 빠짐없이 덮는다', () => {
  const legacy = crawl.filter((c) => c.status === 200 && c.path.startsWith('/sub/')).map((c) => c.path.split('?')[0]);
  const want = [...new Set(legacy)].sort();

  it('실측 200 응답 /sub/… 주소(쿼리 뺀 것) 전부 = CSV 의 옛 주소 전부', () => {
    expect(want.length).toBeGreaterThanOrEqual(29);
    expect(rows.map((r) => r.from).sort()).toEqual(want);
  });

  it('대상은 사이트맵에 있는 페이지이거나 홈·칼럼 목록', () => {
    for (const r of rows) {
      if (['/', '/columns/'].includes(r.to)) continue;
      expect(titleOf(r.to), `${r.from} → ${r.to}`).toBeDefined();
    }
  });

  it('사이트맵 legacy 와 CSV 가 같은 대응이다', () => {
    for (const p of sitemap.pages) for (const l of p.legacy ?? []) expect(rows.find((r) => r.from === l)?.to, l).toBe(`/${p.path}/`);
  });
});

describe('치료 이름 대조 — 옛 쪽 H1 의 핵심 낱말이 도착 페이지 제목에 있다', () => {
  const KEY: Record<string, string> = {
    '/sub/implant/hl_01.php': '상악동', '/sub/implant/hl_02.php': '뼈이식', '/sub/implant/hl_03.php': '틀니', '/sub/implant/hl_04.php': '재수술', '/sub/implant/hl_05.php': '전체',
    '/sub/implant/navigation_implant.php': '네비게이션', '/sub/implant/extraction_implant.php': '즉시',
    '/sub/orthodontics/orthodontics_01.php': '장치별', '/sub/orthodontics/orthodontics_02.php': '증상별', '/sub/orthodontics/orthodontics_03.php': '시기별',
    '/sub/simmi/simmi_01.php': '미백', '/sub/simmi/simmi_02.php': '라미네이트', '/sub/simmi/simmi_03.php': '레진', '/sub/simmi/simmi_04.php': '잇몸성형', '/sub/simmi/simmi_05.php': '틀니',
    '/sub/natural/natural_01.php': '충치', '/sub/natural/natural_02.php': '잇몸치료', '/sub/natural/natural_03.php': '신경치료',
    '/sub/general/general_01.php': '사랑니', '/sub/general/general_02.php': '스케일링', '/sub/general/general_03.php': '턱관절',
  };
  it.each(Object.entries(KEY))('%s → 제목에 "%s"', (from, word) => {
    const h1 = (crawl.find((c) => c.path === from)?.h1 ?? []).join(' ');
    expect(h1.replace(/\s/g, ''), '옛 쪽 H1').toContain(word);
    const to = rows.find((r) => r.from === from)!.to;
    expect(titleOf(to), `${from} → ${to}`).toContain(word);
  });

  it('그 밖: 소개·의료진·장비·둘러보기·오시는 길·소아·증례·칼럼', () => {
    const to = (f: string) => rows.find((r) => r.from === f)?.to;
    expect([to('/sub/introduce.php'), to('/sub/doctors.php'), to('/sub/device.php'), to('/sub/interior.php'), to('/sub/info.php')]).toEqual(['/about/', '/about/doctors/', '/about/equipment/', '/about/tour/', '/guide/hours/']);
    expect([to('/sub/children/children_01.php'), to('/sub/case_list.php'), to('/sub/column_list.php'), to('/sub/column.php')]).toEqual(['/kids/', '/', '/columns/', '/columns/']);
  });
});

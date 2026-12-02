/**
 * Task 10 — 옛 주소 301 매핑표(wp-content/plugins/kplant-core/config/redirects.csv) 형식·빠짐 검사(워드프레스 없이).
 *
 * 원천(계획 Task 10 Step 1): analysis/kplant/ref-structure/measure/navigation-tree.tsv 의 seoulkplant.kr 경로 전부
 *   + 숨김 sub02_06·sub04_01·sub04_02·sub03_02 + 같은 경로의 /m/ 판 + 공지 상세 /sub/sub01_04.html?ptype=view&idx=…
 * 대상(브리프): Task 9 주소 구조(1차 허브 7개 — 병원 의견 2026-11-19·/notices/·/columns/·/consult/·/about/doctors/{slug}/) 또는 content/sitemap.json 경로, 또는 홈 /.
 * 열: from_path,from_query,to_path — from_query 빈칸 = 쿼리 없음, * = 쿼리 무시, 그 밖 = 정확 일치.
 */
import { readFileSync } from 'node:fs';
import { describe, expect, test } from 'vitest';

const root = new URL('../../', import.meta.url);
const read = (p: string) => readFileSync(new URL(p, root), 'utf8');

interface Row {
  from_path: string;
  from_query: string;
  to_path: string;
}

function rows(): { header: string; rows: Row[]; raw: string } {
  const raw = read('wp-content/plugins/kplant-core/config/redirects.csv');
  const lines = raw.split(/\r?\n/).filter((l) => l.trim() !== '');
  const [header, ...body] = lines;
  return {
    header,
    raw,
    rows: body.map((l) => {
      const f = l.split(',');
      return { from_path: f[0], from_query: f[1], to_path: f[2], extra: f.length } as Row & { extra: number };
    }),
  };
}

// 병원 의견(2026-11-19 수정 1차): 발달·언어 허브 삭제(8 → 7). 지운 페이지로 가던 행은 그 1차 허브로, 허브도 없어졌으면 홈으로.
const HUBS = ['about', 'guide', 'growth', 'checkup', 'allergy', 'adult', 'health'];
const REMOVED = [
  'development',
  'development/language-therapy',
  'development/play-therapy',
  'development/sensory-integration',
  'development/adhd',
  'development/developmental-assessment',
  'checkup/language-screening',
  'allergy/atopy-rhinitis-growth',
  'allergy/food-allergy-weaning',
  'allergy/respiratory-rapid-test',
  'adult/diabetes',
  'adult/menopause',
];
const sitemapPaths = new Set((JSON.parse(read('content/sitemap.json')).pages as { path: string }[]).map((p) => p.path.replace(/^\/|\/$/g, '')));

/** Task 9 주소 구조 + sitemap.json 경로 + 홈. */
function validTarget(to: string): boolean {
  if (to === '/') return true;
  const m = /^\/(.+)\/$/.exec(to);
  if (!m) return false;
  const p = m[1];
  return HUBS.includes(p) || ['notices', 'columns', 'consult'].includes(p) || /^about\/doctors\/[a-z0-9-]+$/.test(p) || sitemapPaths.has(p);
}

/** navigation-tree.tsv 의 seoulkplant.kr 주소(조각 #… 빼고) → {path, query}. 홈 / 은 옮길 것이 없다(같은 주소). */
function navUrls(): { path: string; query: string; label: string }[] {
  const tsv = read('analysis/kplant/ref-structure/measure/navigation-tree.tsv').replace(/^﻿/, '');
  const [head, ...lines] = tsv.split(/\r?\n/).filter((l) => l.trim() !== '');
  const cols = head.split('\t');
  const urlAt = cols.indexOf('url');
  const labelAt = cols.indexOf('label');
  return lines
    .map((l) => l.split('\t'))
    .filter((f) => /^https?:\/\/(www\.)?seoulkdent\.com\//.test(f[urlAt] ?? ''))
    .map((f) => {
      const u = new URL(f[urlAt]);
      return { path: u.pathname, query: u.search.replace(/^\?/, ''), label: f[labelAt] };
    })
    .filter((u) => u.path !== '/');
}

describe('redirects.csv 형식', () => {
  test('머리줄 = from_path,from_query,to_path · 행마다 3열 · 따옴표 없음', () => {
    const { header, rows: list, raw } = rows();
    expect(header).toBe('from_path,from_query,to_path');
    expect(raw.includes('"')).toBe(false);
    expect(list.length).toBeGreaterThan(0);
    for (const r of list as (Row & { extra: number })[]) expect(r.extra, JSON.stringify(r)).toBe(3);
  });

  test('from_path 는 / 로 시작 · to_path 는 /…/ 꼴 · (from_path, from_query) 중복 0 · 제자리 대상 0', () => {
    const seen = new Set<string>();
    for (const r of rows().rows) {
      expect(r.from_path, JSON.stringify(r)).toMatch(/^\//);
      expect(r.to_path, JSON.stringify(r)).toMatch(/^\/([a-z0-9-]+\/)*$/);
      const key = `${r.from_path.toLowerCase()}?${r.from_query}`;
      expect(seen.has(key), `중복 ${key}`).toBe(false);
      seen.add(key);
      expect(r.to_path).not.toBe(r.from_path);
    }
  });

  test('대상 = Task 9 주소 구조(허브 7·/notices/·/columns/·/consult/·/about/doctors/{slug}/)·sitemap.json 경로·홈만', () => {
    const bad = rows().rows.filter((r) => !validTarget(r.to_path));
    expect(bad).toEqual([]);
  });
});

describe('병원 의견 2026-11-19 — 지운 페이지로 가는 행 없음', () => {
  test('to_path 가 지운 12쪽·발달 허브를 가리키지 않는다', () => {
    const bad = rows().rows.filter((r) => REMOVED.includes(r.to_path.replace(/^\/|\/$/g, '')) || r.to_path.startsWith('/development/'));
    expect(bad).toEqual([]);
  });

  test('옛 발달 3쪽(sub04_01·02·03) → 허브도 없어져 홈 / · 옛 갱년기(sub05_02) → 성인 진료 허브 /adult/ (PC·모바일 2꼴 모두)', () => {
    const list = rows().rows;
    for (const prefix of ['/sub/', '/m/sub/', '/m/']) {
      for (const f of ['sub04_01', 'sub04_02', 'sub04_03']) expect(list.find((r) => r.from_path === `${prefix}${f}.html`)?.to_path, `${prefix}${f}`).toBe('/');
      expect(list.find((r) => r.from_path === `${prefix}sub05_02.html`)?.to_path, `${prefix}sub05_02`).toBe('/adult/');
    }
  });
});

describe('매핑 원천을 빠짐없이 덮는다', () => {
  let cache: Row[] | null = null;
  const all = () => (cache ??= rows().rows);
  const has = (path: string, query: string) =>
    all().some((r) => r.from_path.toLowerCase() === path.toLowerCase() && (r.from_query === '*' || r.from_query === query || (r.from_query === '' && query === '')));

  test('navigation-tree.tsv 의 seoulkplant.kr 경로 전부(홈 / 제외)', () => {
    const urls = navUrls();
    expect(urls.length).toBeGreaterThanOrEqual(25);
    const missing = urls.filter((u) => !has(u.path, u.query)).map((u) => `${u.label} ${u.path}?${u.query}`);
    expect(missing).toEqual([]);
  });

  test('숨김 4쪽 sub02_06·sub04_01·sub04_02·sub03_02', () => {
    for (const s of ['sub02_06', 'sub04_01', 'sub04_02', 'sub03_02']) expect(has(`/sub/${s}.html`, ''), s).toBe(true);
  });

  test('/sub/ 행마다 같은 쿼리·같은 대상의 /m/ 판 2꼴(/m/sub/X.html — 계획 · /m/X.html — 실측 ref-visual-agy L31~32) + /m/·/m/index.html → 홈', () => {
    const list = all();
    const subs = list.filter((r) => r.from_path.startsWith('/sub/'));
    expect(subs.length).toBeGreaterThanOrEqual(23);
    for (const r of subs) {
      const file = r.from_path.slice('/sub/'.length);
      for (const m of [`/m/sub/${file}`, `/m/${file}`]) {
        const twin = list.find((x) => x.from_path === m && x.from_query === r.from_query);
        expect(twin?.to_path, `${m}?${r.from_query}`).toBe(r.to_path);
      }
    }
    for (const p of ['/m/', '/m/index.html', '/index.html']) expect(list.find((r) => r.from_path === p)?.to_path, p).toBe('/');
  });

  test('공지 상세 — idx=5566 정확 행(Review Focus 3) + 그 밖 쿼리(*) 모두 /notices/(이전한 공지 0건)', () => {
    const notice = all().filter((r) => r.from_path === '/sub/sub01_04.html');
    expect(notice.find((r) => r.from_query === 'ptype=view&idx=5566')?.to_path).toBe('/notices/');
    expect(notice.find((r) => r.from_query === '*')?.to_path).toBe('/notices/');
  });

  test('계획 Step 2 대상값 — sub04_00 → /growth/ · sub03_01 → 영유아검진 /checkup/infant-checkup/', () => {
    const to = (p: string) => all().find((r) => r.from_path === p)?.to_path;
    expect(to('/sub/sub04_00.html')).toBe('/growth/');
    expect(to('/sub/sub03_01.html')).toBe('/checkup/infant-checkup/');
    expect(to('/m/sub/sub03_01.html')).toBe('/checkup/infant-checkup/');
  });
});

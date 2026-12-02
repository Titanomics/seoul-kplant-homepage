import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';

type Step = Record<string, any>;
const blueprint = JSON.parse(readFileSync(join(__dirname, '../../dev/blueprint.json'), 'utf8')) as { steps: Step[] };
const pluginSources = blueprint.steps.filter((s) => s.step === 'installPlugin').map((s) => s.pluginData);

describe('dev/blueprint.json', () => {
  it('묶음(bundled) 플러그인은 설치하지 않는다 — 상담 게시판(KBoard)을 쓰지 않는다', () => {
    expect(pluginSources.filter((p) => p.resource === 'bundled')).toEqual([]);
  });

  it('Rank Math·PublishPress Revisions는 wordpress.org에서 확인한 버전으로 고정한다', () => {
    const org = pluginSources.filter((p) => p.resource === 'wordpress.org/plugins').map((p) => p.slug);
    expect(org).toEqual(['seo-by-rank-math.1.0.283.zip', 'revisionary.4.3.6.zip']);
  });

  // 대표 결정 2026-11-12: 계정 연결 없이 마법사 건너뛰기. 건너뛰기 처리기(class-registration.php:284)와 같은 옵션 값을
  // Rank Math 설치·활성화 전에 넣는다 → 첫 관리 요청 마법사 리다이렉트(class-registration.php:190, invalid 일 때만 걸림)가 없다.
  it('Rank Math 설치 전에 rank_math_registration_skip=1(건너뛰기 처리기와 같은 값)을 넣는다', () => {
    const optionsAt = blueprint.steps.findIndex((s) => s.step === 'setSiteOptions' && s.options?.rank_math_registration_skip !== undefined);
    const rankMathAt = blueprint.steps.findIndex((s) => s.step === 'installPlugin' && String(s.pluginData?.slug).startsWith('seo-by-rank-math'));
    expect(optionsAt).toBeGreaterThanOrEqual(0);
    expect(blueprint.steps[optionsAt].options.rank_math_registration_skip).toBe('1');
    expect(optionsAt).toBeLessThan(rankMathAt);
  });

  // Task 6(코디네이터 결정, Task 3 미결): PublishPress 기본값 1은 수정안 편집 화면에서 Rank Math 패널을 끈다(rvy_init.php:29-45).
  // 0이면 직원이 수정안 편집기에서 SEO 제목·설명을 고칠 수 있고, 저장은 수정안에만 들어간다(승인 전 공개값 불변 — tests/e2e/schema.spec.ts).
  // PublishPress 는 활성화 때 이 옵션을 쓰지 않으므로(activation_rvy.php) 설치 전 setSiteOptions 에 넣어도 유지된다.
  it('PublishPress 옵션 rvy_revision_edit_disable_rank_math=0(수정안 편집기에서 Rank Math 패널 켬)을 설치 전에 넣는다', () => {
    const optionsAt = blueprint.steps.findIndex((s) => s.step === 'setSiteOptions' && s.options?.rvy_revision_edit_disable_rank_math !== undefined);
    const revisionaryAt = blueprint.steps.findIndex((s) => s.step === 'installPlugin' && String(s.pluginData?.slug).startsWith('revisionary'));
    expect(optionsAt).toBeGreaterThanOrEqual(0);
    expect(blueprint.steps[optionsAt].options.rvy_revision_edit_disable_rank_math).toBe('0');
    expect(optionsAt).toBeLessThan(revisionaryAt);
  });

  // Task 3: 이후 모든 권한 시험의 전제. 역할은 kplant-core 활성화가 만들므로 그 뒤에 계정을 만든다.
  it('kplant-core 활성화 뒤에 시험 계정 4개를 역할과 함께 만든다(seedbot = kplant_staff)', () => {
    const activateAt = blueprint.steps.findIndex((s) => s.step === 'activatePlugin' && s.pluginPath === 'kplant-core/kplant-core.php');
    const accountsAt = blueprint.steps.findIndex((s) => s.step === 'runPHP' && String(s.code).includes('wp_insert_user'));
    expect(activateAt).toBeGreaterThanOrEqual(0);
    expect(accountsAt).toBeGreaterThan(activateAt);
    const code = String(blueprint.steps[accountsAt].code);
    const accounts = Object.fromEntries([...code.matchAll(/'(\w+)'\s*=>\s*'(kplant_\w+)'/g)].map((m) => [m[1], m[2]]));
    expect(accounts).toEqual({
      staff1: 'kplant_staff',
      director1: 'kplant_director',
      columnbot: 'kplant_columnbot',
      seedbot: 'kplant_staff',
    });
  });

  // Task 7(코디네이터 2026-11-13 "pnpm dev 하나로 홈 예시"): 로컬 시드는 계정 단계 뒤 마지막 단계에서 dev/mu-plugins 의 함수로만 —
  // 원천은 content/sitemap.json(마운트), 운영 시드(Task 13 seed-pages)와 다른 파일.
  it('마지막 단계 = 로컬 홈 예시 시드(kplant_dev_seed, content/sitemap.json 마운트 경로) — 계정 단계 뒤', () => {
    const last = blueprint.steps[blueprint.steps.length - 1];
    const accountsAt = blueprint.steps.findIndex((s) => s.step === 'runPHP' && String(s.code).includes('wp_insert_user'));
    expect(last.step).toBe('runPHP');
    expect(String(last.code)).toContain("kplant_dev_seed( '/wordpress/wp-content/kplant-content/sitemap.json' )");
    expect(blueprint.steps.length - 1).toBeGreaterThan(accountsAt);
    const start = readFileSync(join(__dirname, '../../dev/start.ts'), 'utf8');
    expect(start).toContain("['content', '/wordpress/wp-content/kplant-content']");
    const seed = readFileSync(join(__dirname, '../../dev/mu-plugins/kplant-dev-seed.php'), 'utf8');
    expect(seed).toMatch(/if \( 'local' !== wp_get_environment_type\(\) \) \{\s*return;/);
    expect(seed, '원고를 그린 결과로 채운다').toContain("kplant_dev_seed_rendered()");
    expect(seed, 'phase 2 는 초안').toContain("2 === (int) ( $p['phase'] ?? 1 ) ? 'draft' : 'publish'");
  });
});

describe('content/sitemap.json', () => {
  const sitemap = JSON.parse(readFileSync(join(__dirname, '../../content/sitemap.json'), 'utf8')) as {
    pages: { path: string; title: string; parent: string | null; kind: string; menu_order: number }[];
  };
  const HUBS = ['about', 'guide', 'implant', 'ortho', 'esthetic', 'preserve', 'general', 'kids', 'health'];

  it('다른 병원(소아과) 허브·페이지가 없다', () => {
    const bad = sitemap.pages.filter((p) => /^(growth|checkup|allergy|adult|development)(\/|$)/.test(p.path));
    expect(bad).toEqual([]);
  });

  it('형식 { pages: [{ path, title, parent, kind, menu_order, phase, legacy? }] } — kind 5종, phase 1·2, 경로는 영문 소문자·숫자·하이픈', () => {
    expect(Object.keys(sitemap)).toEqual(['pages']);
    for (const p of sitemap.pages) {
      expect(Object.keys(p).filter((k) => k !== 'legacy').sort(), p.path).toEqual(['kind', 'menu_order', 'parent', 'path', 'phase', 'title']);
      expect([1, 2], p.path).toContain((p as { phase?: number }).phase);
      expect(['hub', 'clinic', 'guide', 'info', 'entity'], p.path).toContain(p.kind);
      expect(p.path, p.path).toMatch(/^[a-z0-9]+(?:-[a-z0-9]+)*(?:\/[a-z0-9]+(?:-[a-z0-9]+)*)*$/);
      expect(Number.isInteger(p.menu_order), p.path).toBe(true);
    }
    expect(new Set(sitemap.pages.map((p) => p.path)).size, '경로 중복 없음').toBe(sitemap.pages.length);
  });

  it('1차 허브 = 9개(설계서 §4 — 이 순서, 최상위), 부모는 직계 경로, 고정 메뉴 3개(notices·consult·columns)는 페이지로 넣지 않는다', () => {
    const hubs = sitemap.pages.filter((p) => p.kind === 'hub').sort((a, b) => a.menu_order - b.menu_order);
    expect(hubs.map((h) => h.path)).toEqual(HUBS);
    expect(hubs.every((h) => h.parent === null)).toBe(true);
    const paths = new Set(sitemap.pages.map((p) => p.path));
    for (const p of sitemap.pages.filter((x) => x.parent !== null)) {
      expect(paths.has(p.parent!), `${p.path} 부모`).toBe(true);
      expect(p.path.startsWith(`${p.parent}/`) && !p.path.slice(p.parent!.length + 1).includes('/'), `${p.path} 직계`).toBe(true);
    }
    expect(sitemap.pages.filter((p) => ['notices', 'consult', 'columns'].includes(p.path))).toEqual([]);
    expect(sitemap.pages.filter((p) => p.path.startsWith('about/doctors/')).map((p) => p.path), '원장 3명(김한영 원장 제외 — 대표 답 2026-12-02)').toEqual(['about/doctors/kang-insik', 'about/doctors/son-jihyun', 'about/doctors/kim-hyerin']);
    expect(sitemap.pages.filter((p) => p.kind === 'clinic')).toHaveLength(24);
    expect(sitemap.pages.filter((p) => (p as { phase?: number }).phase === 2).map((p) => p.path).sort()).toEqual(['gyeyang-implant-revision', 'gyeyang-orthodontics', 'health/faq', 'health/glossary', 'jakjeon-dental-night-hours', 'jakjeon-station-dental-parking']);
  });
});

import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import { VENDOR } from '../../dev/fetch-vendor';

type Step = Record<string, any>;
const blueprint = JSON.parse(readFileSync(join(__dirname, '../../dev/blueprint.json'), 'utf8')) as { steps: Step[] };
const pluginSources = blueprint.steps.filter((s) => s.step === 'installPlugin').map((s) => s.pluginData);

describe('dev/blueprint.json', () => {
  it('KBoard zip은 fetch-vendor가 받는 파일과 정확히 같은 것만 설치한다', () => {
    const bundled = pluginSources.filter((p) => p.resource === 'bundled').map((p) => p.path);
    expect(bundled).toEqual(VENDOR.map((v) => `./vendor/${v.file}`));
  });

  it('Rank Math·PublishPress Revisions는 wordpress.org에서 확인한 버전으로 고정한다', () => {
    const org = pluginSources.filter((p) => p.resource === 'wordpress.org/plugins').map((p) => p.slug);
    expect(org).toEqual(['seo-by-rank-math.1.0.282.zip', 'revisionary.4.3.2.zip']);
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
    // 병원 의견(2026-11-19 수정 1차): 발달·언어 허브 전체를 지워 보류 초안은 정헌종 원장·비만치료 2쪽만 남았다.
    // 대표 지시(2026-11-26): 정헌종 원장은 의료진 소개에 넣는다 → 보류는 비만치료 1쪽.
    expect(seed).toMatch(/const KPLANT_DEV_SEED_HOLD = array\( 'adult\/obesity' \);/);
    expect(seed, '정헌종 원장 쪽 본문(이력 표)').toContain("case 'about/doctors/jeong-heonjong':");
  });
});

describe('content/sitemap.json', () => {
  const sitemap = JSON.parse(readFileSync(join(__dirname, '../../content/sitemap.json'), 'utf8')) as {
    pages: { path: string; title: string; parent: string | null; kind: string; menu_order: number }[];
  };
  // 병원 의견(2026-11-19 수정 1차): 발달·언어 허브 삭제(8 → 7), 성장·성조숙증을 진료 허브 맨 앞으로. 계획 Global Constraints 와 다르다.
  const HUBS = ['about', 'guide', 'growth', 'checkup', 'allergy', 'adult', 'health'];
  /** 병원 의견으로 지운 페이지(빨간 동그라미) — 사이트맵·시드·메뉴 어디에도 없어야 한다. */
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

  it('병원 의견으로 지운 12쪽(발달·언어 허브·하위 5, 언어발달 선별검사, 아토피·비염 성장, 이유식 알레르기, 호흡기 신속검사, 당뇨병, 갱년기)이 없다', () => {
    const paths = new Set(sitemap.pages.map((p) => p.path));
    expect(REMOVED.filter((p) => paths.has(p))).toEqual([]);
    expect(sitemap.pages.filter((p) => p.path.startsWith('development/'))).toEqual([]);
  });

  it('형식 { pages: [{ path, title, parent, kind, menu_order }] } — 키 정확히 5개, kind 5종, 경로는 영문 소문자·숫자·하이픈', () => {
    expect(Object.keys(sitemap)).toEqual(['pages']);
    for (const p of sitemap.pages) {
      expect(Object.keys(p).sort(), p.path).toEqual(['kind', 'menu_order', 'parent', 'path', 'title']);
      expect(['hub', 'clinic', 'guide', 'info', 'entity'], p.path).toContain(p.kind);
      expect(p.path, p.path).toMatch(/^[a-z0-9]+(?:-[a-z0-9]+)*(?:\/[a-z0-9]+(?:-[a-z0-9]+)*)*$/);
      expect(Number.isInteger(p.menu_order), p.path).toBe(true);
    }
    expect(new Set(sitemap.pages.map((p) => p.path)).size, '경로 중복 없음').toBe(sitemap.pages.length);
  });

  it('1차 허브 = 7개(병원 의견 2026-11-19 — 성장·성조숙증이 진료 허브 맨 앞, 이 순서, 최상위), 부모는 직계 경로, 고정 메뉴 3개(notices·consult·columns)는 페이지로 넣지 않음', () => {
    const hubs = sitemap.pages.filter((p) => p.kind === 'hub').sort((a, b) => a.menu_order - b.menu_order);
    expect(hubs.map((h) => h.path)).toEqual(HUBS);
    expect(hubs.every((h) => h.parent === null)).toBe(true);
    const paths = new Set(sitemap.pages.map((p) => p.path));
    for (const p of sitemap.pages.filter((x) => x.parent !== null)) {
      expect(paths.has(p.parent!), `${p.path} 부모`).toBe(true);
      expect(p.path.startsWith(`${p.parent}/`) && !p.path.slice(p.parent!.length + 1).includes('/'), `${p.path} 직계`).toBe(true);
    }
    expect(sitemap.pages.filter((p) => ['notices', 'consult', 'columns'].includes(p.path))).toEqual([]);
    expect(sitemap.pages.find((p) => p.path === 'about/doctors/go-sihwan')?.kind, '원장 slug(국어 로마자 표기법)').toBe('entity');
  });
});

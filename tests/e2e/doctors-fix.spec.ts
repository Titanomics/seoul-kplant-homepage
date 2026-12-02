/**
 * 수정 2차: 로컬 Playground 시드에 실제 원고를 적용하고 사진·카드·출처·반응형 화면을 확인한다.
 * 대상은 로컬(http://127.0.0.1:포트)만 — 원고를 실제로 저장하므로 운영·다른 호스트는 거부한다. 처음에는 9413 시드 서버로 고정했으나
 * CI(.github/workflows/ci.yml)는 새로 띄운 9412 Playground 를 쓰므로 포트는 묶지 않는다(2026-11-23 CI 실측: 9412 에서 beforeAll 실패).
 * 출처 정리(2026-11-20 대표 "병원소개,진료안내 등에는 굳이 출처가 필요없지 않을까?"): 병원소개·진료안내 원고는 '병원 제공 자료' 출처를 뺐다
 * → 출처 구역·citation 없음. 제증명 수수료는 법정 상한 문장의 근거(법령)만 남는다.
 * 대표 지시(2026-11-26): 손지현 원장(매주 일요일 진료, 사진 없음)을 의료진 카드·원장 쪽에 넣고, 강인식 대표원장 이력은 옛 홈페이지 그림처럼 네 칸
 * (주요경력·학술활동·대외활동·출간 저서 — 넓은 화면 2×2, 390 은 한 줄씩), 진료시간 표 일요일 줄 = '매주 일요일 손지현 원장 · 매월 마지막주 일요일 휴진'.
 */
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { expect, test } from '@playwright/test';
import { parseSource } from '../../tools/seed-pages/src/source';
import { renderPage } from '../../tools/seed-pages/src/render';
import { seedMeta } from '../../tools/seed-pages/src/create';
import { login, restGet, restPost } from './wp';
import { AD_BANNED } from './ad-rules';

const OUTPUT = process.env.KPLANT_DOCTORS_OUTPUT ?? 'logs/doctors-fix';
const CAPTURE_ONLY = process.env.KPLANT_DOCTORS_CAPTURE_ONLY?.split(',');
const FILES = ['about__doctors', 'about__doctors__kang-insik', 'about__doctors__son-jihyun', 'about__tour', 'guide__certificates', 'guide__fees', 'guide__hours', 'guide__tests'];
const TARGETS = [
  { path: '/about/doctors/', name: 'team', photo: '.kplant-doctor-cards img' },
  { path: '/about/doctors/kang-insik/', name: 'doctor', photo: '.kplant-t5__photo img' },
  { path: '/about/doctors/son-jihyun/', name: 'jeong', photo: '' },
  { path: '/guide/hours/', name: 'hours', photo: '' },
];

// WordPress escapes JSON hyphens when persisting blocks; compare parsed attributes,
// while retaining an exact comparison of the surrounding markup and text.
const canonicalBlocks = (content: string) => content.replace(
  /(<!-- wp:[\w/-]+ )({.*?})( \/?-->)/g,
  (_comment, prefix, attributes, suffix) => `${prefix}${JSON.stringify(JSON.parse(attributes))}${suffix}`,
);

test.beforeAll(async ({ baseURL }) => {
  test.setTimeout(240_000);
  expect(baseURL ?? '', '이 시험은 로컬 Playground(http://127.0.0.1:포트)에서만 원고를 적용한다').toMatch(/^http:\/\/127\.0\.0\.1:[0-9]{1,5}$/);
  mkdirSync(OUTPUT, { recursive: true });
  const admin = await login(baseURL!, 'admin');
  const changes: unknown[] = [];
  try {
    for (const file of FILES) {
      const src = parseSource(readFileSync(`content/pages/${file}.md`, 'utf8'), `${file}.md`).src;
      const lookup = await restGet(admin, `/kplant/v1/pages/by-path?path=${src.path}`);
      expect(lookup.status, src.path).toBe(200);
      const id = lookup.body.id;
      const before = await restGet(admin, `/wp/v2/pages/${id}?context=edit`);
      expect(before.status).toBe(200);
      expect(before.body.status).toBe('publish');
      const content = renderPage(src, `${baseURL}/wp-content/themes/kplant`);
      const saved = await restPost(admin, `/wp/v2/pages/${id}`, { title: src.title, content, meta: seedMeta(src) });
      expect(saved.status, `${src.path}: ${JSON.stringify(saved.body).slice(0, 200)}`).toBe(200);
      const after = await restGet(admin, `/wp/v2/pages/${id}?context=edit`);
      expect(after.status).toBe(200);
      changes.push({ path: src.path, id, bodyChanged: canonicalBlocks(before.body.content.raw) !== canonicalBlocks(after.body.content.raw),
        sourcesChanged: JSON.stringify(before.body.meta.kplant_sources) !== JSON.stringify(after.body.meta.kplant_sources),
        reviewedBefore: { by: before.body.meta.kplant_reviewed_by, at: before.body.meta.kplant_reviewed_at },
        reviewedAfter: { by: after.body.meta.kplant_reviewed_by, at: after.body.meta.kplant_reviewed_at } });
      writeFileSync(`${OUTPUT}/source-application.json`, JSON.stringify({ measuredAt: new Date().toISOString(), changes }, null, 2));
      expect(canonicalBlocks(after.body.content.raw)).toBe(canonicalBlocks(content));
      expect(after.body.meta.kplant_sources).toEqual(src.sources);
    }
    writeFileSync(`${OUTPUT}/source-application.json`, JSON.stringify({ measuredAt: new Date().toISOString(), changes }, null, 2));
  } finally { await admin.ctx.dispose(); }
});

for (const width of [1440, 1024, 390]) {
  for (const target of TARGETS) {
    test(`${target.name} ${width}: 원고 반영·사진 비율·출처·가로 넘침 없음`, async ({ page }) => {
      await page.setViewportSize({ width, height: width < 768 ? 844 : 900 });
      expect((await page.goto(target.path, { waitUntil: 'networkidle' }))?.status()).toBe(200);
      await page.evaluate(() => document.fonts.ready);
      await expect(page.locator('main')).toBeVisible();
      await expect(page.locator('.kplant-sources')).toHaveCount(0);
      await expect(page.locator('main')).not.toContainText('병원 제공 자료');
      const html = await page.content();
      expect(html).not.toContain('seoulkplant.kr/sub/');
      const citations = await page.locator('script[type="application/ld+json"]').evaluateAll((scripts) => {
        const found: Record<string, unknown>[] = [];
        const walk = (value: any) => {
          if (!value || typeof value !== 'object') return;
          if (Array.isArray(value.citation)) found.push(...value.citation);
          for (const next of Object.values(value)) if (next && typeof next === 'object') walk(next);
        };
        for (const script of scripts) walk(JSON.parse(script.textContent || '{}'));
        return found;
      });
      expect(citations, '출처 없는 병원 정보 쪽 — citation 없음').toEqual([]);
      // 원장 승인 전 — 검토 배지·검토 필드(reviewedBy·lastReviewed) 없음(대표 지시 2026-11-26 "원장 검토 배지·검토일은 만들지 않는다").
      await expect(page.locator('main .kplant-review-badge')).toHaveCount(0);
      const reviewKeys = await page.locator('script[type="application/ld+json"]').evaluateAll((scripts) => {
        const found: string[] = [];
        const walk = (value: any) => {
          if (!value || typeof value !== 'object') return;
          for (const key of ['reviewedBy', 'lastReviewed']) if (key in value) found.push(key);
          for (const next of Object.values(value)) if (next && typeof next === 'object') walk(next);
        };
        for (const script of scripts) walk(JSON.parse(script.textContent || '{}'));
        return found;
      });
      expect(reviewKeys, '검토 필드 없음').toEqual([]);
      // 적용한 원고 화면에 의료광고 금지 표현 0(강인식 "아동발달전문지도사"만 예외 — tests/e2e/ad-rules.ts).
      expect((await page.locator('main').innerText()).match(AD_BANNED)?.[0] ?? null, '의료광고 금지 표현').toBeNull();
      if (target.name === 'team') {
        await expect(page.locator('.kplant-t5--team h2')).toHaveText('의료진 안내');
        await expect(page.locator('.kplant-t5--team')).toContainText('서울케이플란트치과는 강인식 대표원장(통합치의학과 전문의)과 손지현 원장이 아이와 온 가족을 진료합니다. 매주 일요일은 손지현 원장이 진료하고, 매월 마지막주 일요일은 휴진합니다.');
        await expect(page.locator('.kplant-t5--team')).not.toContainText('병원 정보');
        // 카드 = 게시된 원장 쪽, 메뉴 순서(강인식 10 → 손지현 20). 손지현 원장은 사진이 없어 사진 없는 카드(자리 표시 이미지 없음).
        const cards = page.locator('.kplant-doctor-cards article');
        await expect(cards).toHaveCount(2);
        await expect(cards.locator('.kplant-doctor__name')).toHaveText(['강인식 대표원장', '손지현 원장']);
        await expect(cards.nth(0).locator('.kplant-doctor__creds li')).toHaveText(['통합치의학과 전문의', '연세대학교 치과대학 영상치의학 박사 과정수료']);
        await expect(cards.nth(1).locator('.kplant-doctor__creds li')).toHaveText(['매주 일요일 진료(매월 마지막주 일요일 휴진)', '중앙대학교, 서울대학교 소아과 전공의 수료']);
        await expect(cards.nth(1)).toHaveClass(/kplant-doctor--no-photo/);
        await expect(cards.nth(1).locator('img')).toHaveCount(0);
        await expect(cards.nth(0).locator('a')).toHaveAttribute('href', /\/about\/doctors\/kang-insik\/$/);
        await expect(cards.nth(1).locator('a')).toHaveAttribute('href', /\/about\/doctors\/son-jihyun\/$/);
      } else {
        await expect(page.locator('.kplant-doctor-cards')).toHaveCount(0);
      }
      if (target.name === 'hours') {
        // 2026-11-25: 원고 표 대신 진료시간 설정 표 블록(hours_table) — 홈 진료시간 표와 같은 값(일요일 진료 원장 포함) 한 곳.
        const live = page.locator('main .kplant-sec-table .wp-block-kplant-hours-table');
        await expect(live).toHaveCount(1);
        await expect(live).toContainText('일요일 진료');
        await expect(live.locator('tr', { hasText: '일요일 진료' }).locator('td')).toHaveText('매주 일요일 손지현 원장 · 매월 마지막주 일요일 휴진');
        // 원장 이름은 이 쪽에서 표(설정 값) 한 곳만 — 주석 문단에 고정 글로 두 벌 쓰지 않는다(관리 화면에서 바꾸면 어긋남, agy Neon P3).
        await expect(page.locator('main .kplant-sec-notes')).not.toContainText('손지현');
        await expect(live).toContainText('매주 월요일');
        await expect(page.locator('main .kplant-sec-table figure.wp-block-table')).toHaveCount(0);
      }
      if (target.name === 'doctor') {
        // 이력 네 칸 — 옛 홈페이지 그림 순서. 넓은 화면(768 이상)은 2×2, 390 은 한 줄씩 쌓인다.
        const groups = page.locator('main .kplant-sec-career .kplant-history > .kplant-history__group');
        await expect(groups.locator('h3')).toHaveText(['주요경력', '학술활동', '대외활동', '출간 저서']);
        for (const [i, n] of [[0, 8], [1, 8], [2, 8], [3, 12]] as const) await expect(groups.nth(i).locator('li')).toHaveCount(n);
        await expect(page.locator('main .kplant-sec-career')).not.toContainText('최초');
        const boxes = await groups.evaluateAll((els) => els.map((el) => { const r = el.getBoundingClientRect(); return { x: Math.round(r.x), y: Math.round(r.y) }; }));
        if (width >= 768) {
          expect(boxes[0].y, '1행').toBe(boxes[1].y);
          expect(boxes[2].y, '2행').toBe(boxes[3].y);
          expect(boxes[1].x, '2열').toBeGreaterThan(boxes[0].x);
          expect(boxes[2].y, '2행이 1행 아래').toBeGreaterThan(boxes[0].y);
        } else {
          expect(new Set(boxes.map((b) => b.x)).size, '한 열').toBe(1);
          expect([...boxes].sort((a, b) => a.y - b.y)).toEqual(boxes);
        }
      }
      if (target.name === 'jeong') {
        await expect(page.locator('main h1')).toHaveText('손지현 원장');
        await expect(page.locator('main .kplant-t5 img')).toHaveCount(0);
        await expect(page.locator('main .kplant-sec-career tbody tr')).toHaveText(['직함원장', '진료매주 일요일 진료(매월 마지막주 일요일 휴진)', '경력중앙대학교, 서울대학교 소아과 전공의 수료']);
      }
      let photoDimensions: unknown = null;
      if (target.photo) {
        const image = page.locator(target.photo);
        await image.scrollIntoViewIfNeeded();
        await expect(image).toHaveAttribute('alt', '강인식 대표원장');
        await expect.poll(() => image.evaluate((el: HTMLImageElement) => el.complete && el.naturalWidth)).toBe(500);
        const dimensions = await image.evaluate((el: HTMLImageElement) => ({ width: el.width, height: el.height, naturalWidth: el.naturalWidth, naturalHeight: el.naturalHeight }));
        expect(dimensions.naturalHeight).toBe(868);
        expect(dimensions.width).toBeLessThanOrEqual(500);
        expect(dimensions.width / dimensions.height).toBeCloseTo(500 / 868, 2);
        photoDimensions = dimensions;
      }
      const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
      expect(overflow).toBeLessThanOrEqual(1);
      if (CAPTURE_ONLY && !CAPTURE_ONLY.includes(`${target.name}-${width}`)) return;
      // 전체 페이지 캡처에서 고정 하단 바가 본문 중간을 덮지 않도록 실제 문서 높이로 펼친다.
      await page.evaluate(() => window.scrollTo(0, 0));
      await page.setViewportSize({ width, height: await page.evaluate(() => document.documentElement.scrollHeight) });
      await page.screenshot({ path: `${OUTPUT}/${target.name}-${width}.png`, fullPage: true });
      writeFileSync(`${OUTPUT}/${target.name}-${width}.json`, JSON.stringify({ measuredAt: new Date().toISOString(), path: target.path, viewportWidth: width, overflow, photoDimensions, screenshot: `${target.name}-${width}.png` }, null, 2));
    });
  }
}

test('제증명 수수료: 병원 제공 자료 빠지고 법정 상한 근거(법령)만 링크로 남음', async ({ page }) => {
  expect((await page.goto('/guide/certificates/', { waitUntil: 'networkidle' }))?.status()).toBe(200);
  await expect(page.locator('.kplant-sources li')).toHaveCount(1);
  await expect(page.locator('.kplant-sources')).toContainText('의료기관의 제증명수수료 항목 및 금액에 관한 기준');
  await expect(page.locator('.kplant-sources a')).toHaveAttribute('href', /^https:\/\/www\.law\.go\.kr\//);
  await expect(page.locator('main')).not.toContainText('병원 제공 자료');
});

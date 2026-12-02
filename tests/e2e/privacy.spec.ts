/**
 * 개인정보처리방침 페이지(대표 승인 2026-11-25 — 병원 명의·책임자 고시환 대표원장·위탁 "주식회사 읏차차").
 * 로컬은 pnpm fixtures 가 저장소 원문(content/legal/privacy.md → tools/legal-page.ts)으로 /privacy/ 를 게시해 둔다(운영은 setup-site 가 초안으로만).
 * 바닥글 법적 링크 이름 = 정확히 "개인정보처리방침", 굵게(시행령 제31조 제2항 — 다른 링크와 구분). 부록(상담 동의)은 페이지에 없다.
 */
import { expect, test } from '@playwright/test';
import { privacyMarkup } from '../../tools/legal-page';
import { login, restGet } from './wp';

test('바닥글 법적 링크 "개인정보처리방침"(굵게) → /privacy/ — 홈·다른 쪽 모두', async ({ page }) => {
  for (const path of ['/', '/guide/hours/']) {
    expect((await page.goto(path, { waitUntil: 'domcontentloaded' }))?.status(), path).toBe(200);
    const link = page.locator('.kplant-footer-nav__legal a', { hasText: '개인정보처리방침' });
    await expect(link, path).toHaveCount(1);
    await expect(link).toHaveText('개인정보처리방침');
    await expect(link).toHaveAttribute('href', /\/privacy\/$/);
    expect(Number(await link.evaluate((a) => getComputedStyle(a).fontWeight)), `${path} 굵게`).toBeGreaterThanOrEqual(700);
    await expect(link).toHaveClass(/\bkplant-footer-nav__privacy\b/);
    // 다른 법적 링크(로컬 시드의 환자 권리·이용약관 등)는 보통 굵기 — 개인정보처리방침만 구분(2026-11-25).
    for (const other of await page.locator('.kplant-footer-nav__legal a:not(.kplant-footer-nav__privacy)').all()) {
      expect(Number(await other.evaluate((a) => getComputedStyle(a).fontWeight)), `${path} ${await other.innerText()} 보통 굵기`).toBeLessThan(700);
    }
  }
});

test('코어 이모지 꺼짐 — 공개 화면 HTML 에 이모지 스크립트·s.w.org 없음, s.w.org 요청 0(처리방침 "외부 요청 없음" 전제)', async ({ browser, baseURL }) => {
  // 로컬은 consult 시험 때문에 KBoard 가 켜져 있어 세션 쿠키·우편번호 스크립트가 나온다(운영은 KBoard 미설치 — runbook §3-2, 02 초안 게시 전 조건 1).
  // 그래서 여기서는 우리 코드가 책임지는 이모지만 고정한다. KBoard 를 끈 상태 실측(Set-Cookie 0·외부 요청 0)은 보고서에 남긴다.
  const ctx = await browser.newContext({ baseURL, storageState: { cookies: [], origins: [] } });
  try {
    const page = await ctx.newPage();
    const swOrg: string[] = [];
    page.on('request', (r) => {
      if (/(^|\.)s\.w\.org$/.test(new URL(r.url()).hostname)) swOrg.push(r.url());
    });
    for (const path of ['/', '/privacy/', '/guide/hours/']) {
      expect((await page.goto(path, { waitUntil: 'networkidle' }))?.status(), path).toBe(200);
      const html = await page.content();
      expect(html, `${path} s.w.org`).not.toContain('s.w.org');
      expect(html, `${path} wp-emoji`).not.toContain('wp-emoji');
    }
    expect(swOrg).toEqual([]);
  } finally {
    await ctx.close();
  }
});

test('/privacy/ — H1 개인정보처리방침 · 시행일 자리표시 · 제1~14조 · 위탁·책임자 · 부록 없음 · 본문 = 저장소 원문 변환', async ({ page, baseURL }) => {
  expect((await page.goto('/privacy/', { waitUntil: 'domcontentloaded' }))?.status()).toBe(200);
  await expect(page.locator('h1')).toHaveCount(1);
  await expect(page.locator('h1')).toHaveText('개인정보처리방침');
  const body = page.locator('main .wp-block-post-content');
  await expect(body).toContainText('시행일: 【오픈일】');
  const h2 = (await body.locator('h2').allInnerTexts()).map((t) => t.trim());
  expect(h2[0]).toBe('한눈에 보기');
  expect(h2.slice(1).map((t) => /^제(\d+)조 /.exec(t)?.[1])).toEqual(Array.from({ length: 14 }, (_, i) => String(i + 1)));
  await expect(body).toContainText('주식회사 읏차차');
  await expect(body).toContainText('카페24 주식회사');
  await expect(body.locator('table', { hasText: '성명' })).toContainText('고시환');
  for (const gone of ['부록', '초안', '게시 전 조건 1', '비밀 상담 게시판을 열 때']) await expect(body).not.toContainText(gone);

  const admin = await login(baseURL!, 'admin');
  try {
    const found = await restGet(admin, '/kplant/v1/pages/by-path?path=privacy');
    expect(found.status).toBe(200);
    const raw = await restGet(admin, `/wp/v2/pages/${found.body.id}?context=edit&_fields=content,title,parent,status`);
    expect(raw.body.title.raw).toBe('개인정보처리방침');
    expect(raw.body.parent).toBe(0);
    expect(raw.body.content.raw, '저장된 본문 = content/legal/privacy.md 변환').toBe(privacyMarkup());
  } finally {
    await admin.ctx.dispose();
  }
});

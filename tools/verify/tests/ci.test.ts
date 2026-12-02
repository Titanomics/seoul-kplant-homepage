/**
 * Task 14 Step 3 — .github/workflows/ci.yml 순서(2026-11-29 부터 수동 실행만): vitest → Playground 기동·/wp-json/ 200 대기 → pnpm fixtures → test:php → e2e →
 * (Playground 끄고 새로 기동·/wp-json/ 200 대기 → pnpm fixtures) → verify http://127.0.0.1:9412. 비밀값을 쓰지 않는다(로컬 Playground 만).
 * verify 를 새 사이트에서 하는 까닭: e2e 가 일부러 만든 시험 쪽(같은 SEO 제목·404 쿼리 링크 등)이 아니라 공개 시험 콘텐츠를 본다(2026-11-24 CI 실측).
 */
import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';

const yml = readFileSync(new URL('../../../.github/workflows/ci.yml', import.meta.url), 'utf8');

describe('ci.yml', () => {
  it('수동 실행만(2026-11-29 — GitHub Actions 결제 없이: push 마다 실패 기록이 쌓이지 않게, 로컬 pnpm check:all 이 완료 증거)', () => {
    expect(yml).toMatch(/^on:\n {2}workflow_dispatch:/m);
    expect(yml).not.toMatch(/^ {2}push:/m);
  });

  it('순서: vitest → 기동·/wp-json/ 대기 → fixtures → test:php → e2e → 끄고 새로 기동·대기 → fixtures → verify', () => {
    const steps = [
      'run: pnpm test\n',
      'nohup pnpm dev',
      '/wp-json/',
      'run: pnpm fixtures',
      'run: pnpm test:php',
      'run: pnpm e2e',
      "pkill -TERM -f 'wp-playground/cli/wp-playground.js'",
      'nohup pnpm dev',
      '/wp-json/',
      'run: pnpm fixtures',
      'run: pnpm verify "$WP_URL"',
    ];
    // 각 단계를 앞 단계 뒤에서 찾는다(주석의 같은 글자는 건너뜀) — 하나라도 없으면 -1.
    const jobs = yml.slice(yml.indexOf('\njobs:'));
    let from = 0;
    const at = steps.map((s) => {
      const i = jobs.indexOf(s, from);
      from = i < 0 ? jobs.length : i + s.length;
      return i;
    });
    expect(at.every((i) => i >= 0), JSON.stringify(steps.map((s, i) => [s, at[i]]))).toBe(true);
    // 순서가 바뀌면(예: e2e 가 test:php 앞) 뒤 단계를 못 찾는다 → 위에서 걸린다. 각 단계는 jobs 안에 정해진 횟수만
    // (fixtures 만 두 번 — 시험 사이트·검증용 새 사이트).
    for (const s of new Set(steps.filter((x) => x.startsWith('run: pnpm')))) expect(jobs.split(s).length - 1, s).toBe(s === 'run: pnpm fixtures' ? 2 : 1);
    expect(yml).toContain('WP_URL: http://127.0.0.1:9412');
  });

  it('비밀값·운영 주소 없음', () => {
    expect(yml).not.toMatch(/secrets\./);
    expect(yml).not.toMatch(/https:\/\/(?!github)/);
  });
});

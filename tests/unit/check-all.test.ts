// 2026-11-29 — `pnpm check:all` 결과 표·종료 코드(GitHub CI 대신 로컬 전체 검사가 완료 증거).
import { describe, expect, it } from 'vitest';
import { summarizeSteps } from '../../tools/check-all';

describe('check:all 집계', () => {
  it('전부 통과 → 0', () => {
    const r = summarizeSteps([{ name: 'a', ok: true, seconds: 1 }, { name: 'b', ok: true, seconds: 2 }]);
    expect(r.exitCode).toBe(0);
    expect(r.text).toContain('전부 통과 — 2단계, 종료 코드 0');
  });
  it('하나라도 실패·건너뜀 → 1', () => {
    expect(summarizeSteps([{ name: 'a', ok: true, seconds: 1 }, { name: 'b', ok: false, seconds: 2 }]).exitCode).toBe(1);
    expect(summarizeSteps([{ name: 'a', ok: true, seconds: 1 }, { name: 'b', ok: null, seconds: 0, note: '서버가 뜨지 않음' }]).exitCode).toBe(1);
  });
  it('단계가 없으면 1', () => {
    expect(summarizeSteps([]).exitCode).toBe(1);
  });
});

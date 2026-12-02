import { describe, expect, it } from 'vitest';
import { workerArgs } from '../../dev/start';

describe('dev/start workerArgs — KPLANT_PG_WORKERS → Playground CLI --workers', () => {
  it('값 없음·빈 값이면 인자 없음(기본 동작 그대로), 양의 정수면 --workers=N, 그 밖의 값은 오류', () => {
    expect(workerArgs({})).toEqual([]);
    expect(workerArgs({ KPLANT_PG_WORKERS: '' })).toEqual([]);
    expect(workerArgs({ KPLANT_PG_WORKERS: '2' })).toEqual(['--workers=2']);
    expect(workerArgs({ KPLANT_PG_WORKERS: ' 12 ' })).toEqual(['--workers=12']);
    for (const bad of ['0', '-1', '1.5', 'two', '2x', '02']) {
      expect(() => workerArgs({ KPLANT_PG_WORKERS: bad })).toThrow(/KPLANT_PG_WORKERS/);
    }
  });
});

describe('dev/start phpArg — KPLANT_PG_PHP → Playground CLI --php(기본 8.3, 카페24 신청 판 8.4 시험용 — 2026-11-25)', () => {
  it('값 없음·빈 값이면 --php=8.3, "숫자.숫자"면 그 판, 그 밖은 오류', async () => {
    const { phpArg } = await import('../../dev/start');
    expect(phpArg({})).toBe('--php=8.3');
    expect(phpArg({ KPLANT_PG_PHP: '' })).toBe('--php=8.3');
    expect(phpArg({ KPLANT_PG_PHP: '8.4' })).toBe('--php=8.4');
    expect(phpArg({ KPLANT_PG_PHP: ' 8.2 ' })).toBe('--php=8.2');
    for (const bad of ['8', '8.4.1', 'latest', '8,4', '84']) {
      expect(() => phpArg({ KPLANT_PG_PHP: bad })).toThrow(/KPLANT_PG_PHP/);
    }
  });
});

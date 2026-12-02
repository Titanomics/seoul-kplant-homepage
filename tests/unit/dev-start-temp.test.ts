import { existsSync, mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterEach, describe, expect, it } from 'vitest';
import { playgroundTempDir, preparePlaygroundTemp } from '../../dev/start';

// Playground 임시 폴더(Task 6 수정 11 chore): Windows 디스크 정리가 %TEMP%(…\AppData\Local\Temp)를 지워 떠 있는 사이트가 깨진 사고
// (2026-11-13 19:24, 2026-11-15 16:26) 재발 방지 — TEMP·TMP 를 따로 주지 않으면 %TEMP% 밖 고정 폴더(홈 아래 kplant-pg-tmp)를 쓴다.
const HOME = 'C:\\Users\\me';
const SYSTEM = { LOCALAPPDATA: 'C:\\Users\\me\\AppData\\Local', TEMP: 'C:\\Users\\me\\AppData\\Local\\Temp', TMP: 'C:\\Users\\me\\AppData\\Local\\Temp' };

describe('dev/start playgroundTempDir — Playground 자식 프로세스의 TEMP·TMP', () => {
  it('Windows 에서 TEMP·TMP 가 시스템 기본(%LOCALAPPDATA%\\Temp)이면 홈 아래 고정 폴더', () => {
    expect(playgroundTempDir(SYSTEM, 'win32', HOME)).toBe('C:\\Users\\me\\kplant-pg-tmp');
  });

  it('Windows 에서 TEMP·TMP 가 없어도 홈 아래 고정 폴더(LOCALAPPDATA 가 없으면 홈\\AppData\\Local 기준)', () => {
    expect(playgroundTempDir({}, 'win32', HOME)).toBe('C:\\Users\\me\\kplant-pg-tmp');
  });

  it('시스템 기본 Temp 안의 하위 폴더도 기본으로 본다(디스크 정리 대상) — 대소문자·슬래시 차이 무시', () => {
    expect(playgroundTempDir({ ...SYSTEM, TEMP: 'C:\\Users\\me\\AppData\\Local\\Temp\\claude\\x', TMP: '' }, 'win32', HOME)).toBe('C:\\Users\\me\\kplant-pg-tmp');
    expect(playgroundTempDir({ ...SYSTEM, TEMP: 'c:/users/ME/appdata/local/temp', TMP: 'C:/Users/me/AppData/Local/Temp/' }, 'win32', HOME)).toBe('C:\\Users\\me\\kplant-pg-tmp');
  });

  it('TEMP·TMP 를 기본 밖으로 따로 주면 그 값(둘 다 같은 폴더로)', () => {
    expect(playgroundTempDir({ ...SYSTEM, TEMP: 'C:/Users/ab977/kplant-pg-tmp', TMP: 'C:/Users/ab977/kplant-pg-tmp' }, 'win32', HOME)).toBe('C:/Users/ab977/kplant-pg-tmp');
    expect(playgroundTempDir({ ...SYSTEM, TMP: 'D:\\pg-tmp' }, 'win32', HOME)).toBe('D:\\pg-tmp');
  });

  it('저장소 설정 KPLANT_PG_TMP 가 있으면 그 폴더가 먼저(어느 OS 든)', () => {
    expect(playgroundTempDir({ ...SYSTEM, KPLANT_PG_TMP: 'E:\\kplant-tmp' }, 'win32', HOME)).toBe('E:\\kplant-tmp');
    expect(playgroundTempDir({ KPLANT_PG_TMP: ' /srv/kplant-tmp ' }, 'linux', '/home/me')).toBe('/srv/kplant-tmp');
  });

  it('Windows 밖은(디스크 정리 사고 없음) KPLANT_PG_TMP 가 없으면 바꾸지 않는다(null)', () => {
    expect(playgroundTempDir({ TMPDIR: '/tmp' }, 'linux', '/home/me')).toBeNull();
    expect(playgroundTempDir({}, 'darwin', '/Users/me')).toBeNull();
  });
});

describe('dev/start preparePlaygroundTemp — 폴더가 없으면 만들고 자식 환경(TEMP·TMP)을 돌려준다', () => {
  let home = '';
  afterEach(() => {
    if (home) rmSync(home, { recursive: true, force: true });
    home = '';
  });

  // Windows 판정(C:\… 경로)은 어느 OS 에서 돌려도 같게 — 리눅스 CI 디스크에 Windows 경로를 만들지 않도록 만들 폴더만 받아 적는다.
  it('Windows 기본 Temp 면 홈 아래 kplant-pg-tmp 를 만들고 TEMP·TMP 를 그 폴더로', () => {
    const made: string[] = [];
    const env = preparePlaygroundTemp({ ...SYSTEM, PATH: 'x' }, 'win32', HOME, (d) => made.push(d));
    expect(made).toEqual(['C:\\Users\\me\\kplant-pg-tmp']);
    expect(env).toMatchObject({ TEMP: 'C:\\Users\\me\\kplant-pg-tmp', TMP: 'C:\\Users\\me\\kplant-pg-tmp', PATH: 'x' });
  });

  // 실제 디스크에 폴더가 생기는지는 이 OS 의 경로로(KPLANT_PG_TMP — 어느 OS 든 쓰는 설정) 확인한다.
  it('정한 폴더가 없으면 실제로 만든다(이 OS 의 임시 경로, 중첩 폴더 포함)', () => {
    home = mkdtempSync(join(tmpdir(), 'kplant-t11-home-'));
    const dir = join(home, 'nested', 'kplant-pg-tmp');
    expect(existsSync(dir)).toBe(false);
    const env = preparePlaygroundTemp({ KPLANT_PG_TMP: dir, PATH: 'x' }, process.platform, home);
    expect(existsSync(dir)).toBe(true);
    expect(env).toMatchObject({ TEMP: dir, TMP: dir, PATH: 'x' });
  });

  it('바꿀 것이 없으면 받은 환경 그대로', () => {
    const given = { TMPDIR: '/tmp', PATH: 'y' };
    expect(preparePlaygroundTemp(given, 'linux', '/home/me')).toEqual(given);
  });
});

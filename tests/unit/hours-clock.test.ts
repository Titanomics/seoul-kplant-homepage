/**
 * Task 5 — 시험용 현재 시각(필터 kplant_now)은 로컬 시험 도우미만 요청과 잇는다.
 * 배포 코드(wp-content/)는 필터를 열어 두기만 하고, 요청 값(헤더·쿼리·쿠키)으로 시각을 바꾸는 길을 만들지 않는다(코디네이터 브리프).
 */
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join, relative } from 'node:path';
import { describe, expect, it } from 'vitest';

const ROOT = join(__dirname, '../..');

/** 다른 시험 파일(tools/seed-pages/tests/doctors-fix.test.ts)이 테마 assets/img 에 잠깐 만들었다 지우는 임시 파일(__p2-not-image.*)은 건너뛴다 —
 * vitest 는 파일들을 동시에 돌려, 목록을 읽은 뒤 stat·읽기 전에 지워지면 ENOENT(2026-11-25 로컬 관찰). */
const vanished = (e: unknown) => (e as NodeJS.ErrnoException)?.code === 'ENOENT';

function phpFiles(dir: string): string[] {
  return readdirSync(dir).flatMap((name) => {
    const path = join(dir, name);
    let isDir: boolean;
    try {
      isDir = statSync(path).isDirectory();
    } catch (e) {
      if (vanished(e)) return [];
      throw e;
    }
    return isDir ? phpFiles(path) : name.endsWith('.php') ? [path] : [];
  });
}

function readIfPresent(path: string): string {
  try {
    return readFileSync(path, 'utf8');
  } catch (e) {
    if (vanished(e)) return '';
    throw e;
  }
}

const deployed = phpFiles(join(ROOT, 'wp-content')).filter((p) => !/[\\/]tests[\\/]/.test(p) && !/__p2-not-image/.test(p));
const helper = readFileSync(join(ROOT, 'dev/mu-plugins/kplant-hours-test.php'), 'utf8');

describe('kplant_now — 시험용 현재 시각 주입은 로컬 전용', () => {
  it('배포 코드(wp-content, 시험 파일 제외)에는 kplant_now 필터를 거는 곳·시험 헤더가 없다', () => {
    expect(deployed.length).toBeGreaterThan(0);
    const offenders = deployed.filter((p) => {
      const src = readIfPresent(p);
      return /add_filter\(\s*['"]kplant_now['"]/.test(src) || /x[-_]kplant[-_]now/i.test(src);
    });
    expect(offenders.map((p) => relative(ROOT, p))).toEqual([]);
  });

  it('배포 코드에서 kplant_now 를 읽는 곳은 Rules::now() 한 곳(apply_filters)뿐이다', () => {
    const readers = deployed.filter((p) => /apply_filters\(\s*['"]kplant_now['"]/.test(readIfPresent(p)));
    expect(readers.map((p) => relative(ROOT, p).replace(/\\/g, '/'))).toEqual(['wp-content/plugins/kplant-core/src/Hours/Rules.php']);
  });

  it('시험 도우미는 로컬 환경 확인 뒤에만 필터를 건다', () => {
    const guard = helper.indexOf("if ( 'local' !== wp_get_environment_type() ) {");
    const hook = helper.search(/add_filter\(\s*'kplant_now'/);
    expect(guard).toBeGreaterThan(0);
    expect(hook).toBeGreaterThan(guard);
    expect(helper.slice(guard, hook)).toContain('return;');
  });
});

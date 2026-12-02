/**
 * Task 14 — 배포 묶음(pnpm build-zip) → dist/kplant-theme.zip·dist/kplant-core.zip. zip 목록에 dev/·tests/ 없음(계획 Step 1).
 * 워드프레스 업로드 형식: 맨 위 폴더 하나(kplant/ · kplant-core/) 아래에 파일. 압축을 풀면 원본과 같은 바이트(CRC·크기 확인).
 */
import { mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { afterEach, describe, expect, it } from 'vitest';
import { buildZips, readZip, zipDir } from '../../build-zip';

const ROOT = fileURLToPath(new URL('../../../', import.meta.url));
const dirs: string[] = [];
const tmp = () => {
  const d = mkdtempSync(join(tmpdir(), 'kplant-zip-'));
  dirs.push(d);
  return d;
};
afterEach(() => {
  for (const d of dirs.splice(0)) rmSync(d, { recursive: true, force: true });
});

const badEntry = (n: string) => /(^|\/)(dev|tests)(\/|$)/.test(n);

describe('zipDir', () => {
  it('dev/·tests/(어느 깊이든) 폴더를 빼고, 맨 위 폴더 이름 아래에 담는다', () => {
    const src = tmp();
    for (const [p, body] of [
      ['plugin.php', '<?php // main'],
      ['src/A.php', '<?php // a'],
      ['src/tests/inner.test.php', 'x'],
      ['tests/a.test.php', 'x'],
      ['dev/seed.php', 'x'],
      ['assets/tests-helper.js', 'keep — 이름에 tests 가 들어가도 폴더가 아니면 담는다'],
      ['config/robots.txt', 'User-agent: *'],
    ] as const) {
      mkdirSync(join(src, p, '..'), { recursive: true });
      writeFileSync(join(src, p), body);
    }
    const zip = zipDir(src, 'my-plugin');
    const names = readZip(zip).map((e) => e.name);
    expect(names.filter(badEntry)).toEqual([]);
    expect(names).toEqual(
      expect.arrayContaining(['my-plugin/plugin.php', 'my-plugin/src/A.php', 'my-plugin/assets/tests-helper.js', 'my-plugin/config/robots.txt']),
    );
    expect(names.every((n) => n.startsWith('my-plugin/'))).toBe(true);
    const entry = readZip(zip).find((e) => e.name === 'my-plugin/src/A.php')!;
    expect(entry.data.toString('utf8')).toBe('<?php // a');
  });
});

describe('buildZips(실제 저장소)', () => {
  it('dist/kplant-theme.zip·kplant-core.zip — dev/·tests/ 없음, 주요 파일 있음, 원본과 같은 바이트', () => {
    const out = tmp();
    const r = buildZips({ root: ROOT, outDir: out });
    expect(r.map((z) => z.file.replace(/\\/g, '/').split('/').pop())).toEqual(['kplant-theme.zip', 'kplant-core.zip']);

    const theme = readZip(readFileSync(join(out, 'kplant-theme.zip')));
    const core = readZip(readFileSync(join(out, 'kplant-core.zip')));
    for (const list of [theme, core]) expect(list.map((e) => e.name).filter(badEntry)).toEqual([]);
    expect(theme.map((e) => e.name)).toEqual(expect.arrayContaining(['kplant/style.css', 'kplant/theme.json', 'kplant/functions.php']));
    expect(theme.every((e) => e.name.startsWith('kplant/'))).toBe(true);
    expect(core.map((e) => e.name)).toEqual(expect.arrayContaining(['kplant-core/kplant-core.php', 'kplant-core/config/robots.txt']));
    expect(core.every((e) => e.name.startsWith('kplant-core/'))).toBe(true);
    // 원본 저장소에는 tests/ 가 있다 → 빠졌는지 의미 있는 시험
    expect(core.some((e) => e.name.includes('.test.php'))).toBe(false);

    const main = core.find((e) => e.name === 'kplant-core/kplant-core.php')!;
    expect(main.data.equals(readFileSync(join(ROOT, 'wp-content/plugins/kplant-core/kplant-core.php')))).toBe(true);
  });
});

import { spawnSync } from 'node:child_process';
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { describe, expect, it } from 'vitest';
import { decide } from '../../tools/gate-target.mjs';

/**
 * 관문 A안 3차(2026-11-12 코디네이터 결정, Codex 3차 재검증 뒤): URL을 해석해 로컬인지 가리는 방식을 버리고 허용 목록으로 판정한다.
 * - zip 관문: 걸리면 항상 차단(로컬 Playground는 폴더를 직접 마운트하므로 zip 업로드가 필요 없다).
 * - wp 관문: 명령 전체(앞뒤 공백 제거)가 정확한 허용 형태 3종 중 하나와 완전히 같을 때만 통과.
 * 시험 이름의 "보수적 오탐 허용" = 실제로는 안전할 수 있지만 허용 목록 밖이라 차단하는 경우.
 */
const SCRIPT = fileURLToPath(new URL('../../tools/gate-target.mjs', import.meta.url));

const LOCAL = 'http://127.0.0.1:9412';
const PROD = 'https://kplant.example.com';
const EXAMPLE = 'https://prod.example';
type EnvFile = string | string[];
const wp = (command: string, env: Record<string, string> = {}, envFile: EnvFile = '') => decide({ mode: 'wp', command, env, envFile });
const zip = (command: string, env: Record<string, string> = {}, envFile: EnvFile = '') => decide({ mode: 'zip', command, env, envFile });

describe('wp 허용 목록 — 통과해야 하는 형태', () => {
  it('(a) setup-site·probe-cafe24 + 리터럴 로컬 URL (WP_URL 없어도 통과)', () => {
    expect(wp(`pnpm setup-site ${LOCAL}`).ok).toBe(true);
    expect(wp('pnpm.cmd setup-site http://localhost:9412/').ok).toBe(true);
    expect(wp(`pnpm probe-cafe24 ${LOCAL}/`).ok).toBe(true);
    expect(wp('pnpm.cmd probe-cafe24 http://localhost:9412').ok).toBe(true);
    expect(wp(`  pnpm setup-site ${LOCAL}  `).ok).toBe(true); // 앞뒤 공백은 지운다
  });

  it('(a) WP_URL이 있으면 그 값도 정확히 로컬일 때 통과', () => {
    expect(wp(`pnpm setup-site ${LOCAL}`, { WP_URL: LOCAL }, `WP_URL=${LOCAL}/\n`).ok).toBe(true);
  });

  it('(b) seed-pages(--only 경로) + WP_URL 정확히 로컬', () => {
    expect(wp('pnpm seed-pages', { WP_URL: LOCAL }).ok).toBe(true);
    expect(wp('pnpm.cmd seed-pages --only about/doctors_1', {}, `WP_URL=${LOCAL}\n`).ok).toBe(true);
    expect(wp('pnpm seed-pages --only health-faq', {}, 'WP_USER=seedbot\nWP_URL="http://localhost:9412/"\n').ok).toBe(true);
    expect(wp('pnpm seed-pages', { WP_URL: 'http://localhost:9412' }, `export WP_URL='${LOCAL}/'\n`).ok).toBe(true);
  });

  it('(c) column-sync --publish(--backfill) + WP_URL 정확히 로컬', () => {
    expect(wp('pnpm column-sync --publish', { WP_URL: 'http://localhost:9412/' }).ok).toBe(true);
    expect(wp('pnpm.cmd column-sync --publish --backfill', {}, `WP_URL=${LOCAL}\r\n`).ok).toBe(true);
  });
});

describe('wp 허용 목록 — 허용 형태라도 WP_URL 조건이 안 맞으면 차단', () => {
  it('(b)(c) WP_URL이 프로세스 환경·.env 어디에도 없으면 차단', () => {
    const r = wp('pnpm seed-pages');
    expect(r.ok).toBe(false);
    expect(r.reason).toMatch(/WP_URL/);
    expect(wp('pnpm column-sync --publish').ok).toBe(false);
  });

  it('(b)(c) 있는 곳 중 하나라도 운영이면 차단', () => {
    expect(wp('pnpm seed-pages', { WP_URL: PROD }).ok).toBe(false);
    expect(wp('pnpm seed-pages', { WP_URL: LOCAL }, `WP_URL=${PROD}\n`).ok).toBe(false);
    expect(wp('pnpm column-sync --publish', { WP_URL: PROD }, `WP_URL=${LOCAL}\n`).ok).toBe(false);
    expect(wp('pnpm seed-pages', {}, `WP_URL=${LOCAL}\nWP_URL=${PROD}\n`).ok).toBe(false);
  });

  it('(a) 리터럴이 로컬이어도 WP_URL이 운영이면 차단', () => {
    expect(wp(`pnpm setup-site ${LOCAL}`, { WP_URL: PROD }).ok).toBe(false);
    expect(wp(`pnpm probe-cafe24 ${LOCAL}`, {}, `WP_URL=${PROD}\n`).ok).toBe(false);
  });

  it('WP_URL 값이 정확한 4가지 문자열이 아니면 차단(경로·포트·스킴·userinfo·꼬리·주석·변수·빈 값)', () => {
    for (const v of [
      `${LOCAL}/wp-json`,
      `${LOCAL}//`,
      'https://127.0.0.1:9412',
      'http://127.0.0.1:9412',
      'http://127.0.0.1',
      `${LOCAL}@prod.example`,
      'http://localhost:9412.prod.example',
      'http://localhost(x)@prod.example',
      'http://LOCALHOST:9412',
      '${PROD_URL}',
      '',
    ]) {
      expect(wp('pnpm seed-pages', {}, `WP_URL=${v}\n`).ok, v).toBe(false);
      expect(wp('pnpm seed-pages', { WP_URL: v }).ok, v).toBe(false);
    }
    // 프로세스 환경 값은 문자 그대로 비교한다(주석이 붙은 값 = 다른 값).
    expect(wp('pnpm seed-pages', { WP_URL: `${LOCAL} # 로컬` }).ok).toBe(false);
  });
});

describe('wp — .env 는 node:util.parseEnv 결과로 판정(Codex 4차 M1)', () => {
  const NOTE_MULTILINE = `NOTE='\nWP_URL=${LOCAL}\n'\n`;

  it('M1 재현: 따옴표 안 여러 줄 값 속의 WP_URL 줄은 정의가 아니다 → 대상 불명 차단', () => {
    expect(wp('pnpm seed-pages', {}, NOTE_MULTILINE).ok).toBe(false);
    expect(wp('pnpm column-sync --publish', {}, NOTE_MULTILINE).ok).toBe(false);
    expect(wp('pnpm seed-pages', {}, NOTE_MULTILINE).reason).toMatch(/대상/);
  });

  it('M1 재현: WP_URL:값 형태는 parseEnv가 읽지 않는다 → 대상 불명 차단', () => {
    expect(wp('pnpm seed-pages', {}, `WP_URL:${LOCAL}\n`).ok).toBe(false);
    expect(wp('pnpm column-sync --publish', {}, `WP_URL:${LOCAL}\n`).ok).toBe(false);
  });

  it('정상 .env(WP_URL=http://127.0.0.1:9412)는 통과', () => {
    expect(wp('pnpm seed-pages', {}, `WP_URL=${LOCAL}\n`).ok).toBe(true);
    expect(wp('pnpm column-sync --publish', {}, `WP_URL=${LOCAL}\n`).ok).toBe(true);
  });

  it('parseEnv가 읽는 표기(값 뒤 주석·export·따옴표·백틱)는 파서 결과대로 통과', () => {
    expect(wp('pnpm seed-pages', {}, `WP_URL=${LOCAL} # 로컬\n`).ok).toBe(true);
    expect(wp('pnpm seed-pages', {}, `export WP_URL="${LOCAL}/"\n`).ok).toBe(true);
    expect(wp('pnpm seed-pages', {}, `WP_URL=\`${LOCAL}\`\n`).ok).toBe(true);
  });

  it('원문에 값이 다른 WP_URL 정의가 더 있으면(중복·여러 줄 값 속) 대상 불명 차단', () => {
    expect(wp('pnpm seed-pages', {}, `WP_URL=${LOCAL}\nWP_URL=${PROD}\n`).ok).toBe(false);
    expect(wp('pnpm seed-pages', {}, `WP_URL=${PROD}\nWP_URL=${LOCAL}\n`).ok).toBe(false);
    expect(wp('pnpm seed-pages', {}, `NOTE='\nWP_URL=${PROD}\n'\nWP_URL=${LOCAL}\n`).ok).toBe(false);
    expect(wp('pnpm seed-pages', {}, `WP_URL="${LOCAL}\n${PROD}"\n`).ok).toBe(false);
  });

  it('(a) 형태도 .env 가 파서 결과와 어긋나면 차단', () => {
    expect(wp(`pnpm setup-site ${LOCAL}`, {}, NOTE_MULTILINE).ok).toBe(false);
    expect(wp(`pnpm setup-site ${LOCAL}`, {}, `WP_URL:${PROD}\n`).ok).toBe(false);
  });

  it('소문자 키 wp_url(Windows 환경 변수는 대소문자 무시)도 WP_URL로 본다', () => {
    expect(wp('pnpm seed-pages', { WP_URL: LOCAL }, `wp_url=${PROD}\n`).ok).toBe(false);
  });

  it('.env·.env.local 은 파일마다 따로 파싱한다(한 파일의 따옴표가 다른 파일로 이어지지 않음)', () => {
    expect(wp('pnpm seed-pages', {}, [`WP_URL=${LOCAL}\n`, `WP_URL=${PROD}\n`]).ok).toBe(false);
    expect(wp('pnpm seed-pages', {}, [`WP_URL=${LOCAL}\n`, `WP_URL=${LOCAL}/\n`]).ok).toBe(true);
    expect(wp('pnpm seed-pages', {}, [`NOTE='x\n`, `WP_URL=${LOCAL}\n'\n`]).ok).toBe(true);
  });

  it('보수적 오탐 허용 — WP_URL 글자가 정의가 아닌 곳(주석·다른 키 이름·다른 값 속)에 있으면 차단', () => {
    expect(wp('pnpm seed-pages', {}, `# WP_URL=${PROD}\nWP_URL=${LOCAL}\n`).ok).toBe(false);
    expect(wp('pnpm seed-pages', {}, `MY_WP_URL=${PROD}\nWP_URL=${LOCAL}\n`).ok).toBe(false);
    expect(wp('pnpm seed-pages', {}, `NOTE=see WP_URL\nWP_URL=${LOCAL}\n`).ok).toBe(false);
  });
});

describe('wp 허용 목록 — Codex 3차 사례(URL 해석 우회) 전부 차단', () => {
  it('userinfo·따옴표 결합 URL', () => {
    expect(wp('pnpm setup-site http://localhost(x)@prod.example').ok).toBe(false);
    expect(wp('pnpm setup-site http://localhost".prod.example').ok).toBe(false);
    expect(wp(`pnpm setup-site ${LOCAL}@prod.example`).ok).toBe(false);
    expect(wp('pnpm probe-cafe24 http://localhost:9412.prod.example').ok).toBe(false);
  });

  it('스킴 없는 호스트·--connect-to', () => {
    expect(wp('pnpm setup-site prod.example/upload').ok).toBe(false);
    expect(wp(`pnpm probe-cafe24 --connect-to 127.0.0.1:9412:prod.example:443 ${LOCAL}`).ok).toBe(false);
  });

  it('미확정 변수 $1 $@ $* $global:target $script:target', () => {
    for (const v of ['$1', '$@', '$*', '$global:target', '$script:target']) {
      expect(wp(`pnpm setup-site ${v}`, { WP_URL: LOCAL }).ok, v).toBe(false);
      expect(wp(`pnpm seed-pages --only ${v}`, { WP_URL: LOCAL }).ok, v).toBe(false);
    }
  });

  it('설정·파일 인자 -K·-F·-J·--url=@파일', () => {
    expect(wp('pnpm seed-pages --url=@target.txt', { WP_URL: LOCAL }).ok).toBe(false);
    expect(wp(`pnpm setup-site -K site.conf ${LOCAL}`).ok).toBe(false);
    expect(wp('pnpm seed-pages -F evil.cfg', { WP_URL: LOCAL }).ok).toBe(false);
    expect(wp('pnpm seed-pages -J prod.example', { WP_URL: LOCAL }).ok).toBe(false);
  });
});

describe('wp 허용 목록 — 이전 사례(1·2차) 전부 차단', () => {
  it('운영 주소·로컬처럼 보이는 운영 주소·섞인 주소', () => {
    expect(wp(`pnpm setup-site ${PROD}`).ok).toBe(false);
    expect(wp(`pnpm probe-cafe24 ${PROD}`).ok).toBe(false);
    expect(wp('pnpm setup-site http://127.0.0.1.example.com').ok).toBe(false);
    expect(wp('pnpm setup-site http://localhost.example.com:9412').ok).toBe(false);
    expect(wp(`pnpm setup-site ${LOCAL} ${PROD}`).ok).toBe(false);
  });

  it('주석·echo·명령 치환·구분자(Codex 1·2차 H1)', () => {
    expect(wp(`pnpm seed-pages # ${LOCAL}`, { WP_URL: EXAMPLE }).ok).toBe(false);
    expect(wp(`echo ${LOCAL} $(pnpm seed-pages)`, { WP_URL: EXAMPLE }).ok).toBe(false);
    expect(wp(`echo ${LOCAL}; pnpm seed-pages`, { WP_URL: LOCAL }).ok).toBe(false);
    expect(wp(`curl -s ${LOCAL}/wp-json/ | pnpm seed-pages`, { WP_URL: LOCAL }).ok).toBe(false);
    expect(wp(`pnpm seed-pages ${LOCAL}; pnpm setup-site ${PROD}`, { WP_URL: LOCAL }).ok).toBe(false);
    expect(wp('pnpm seed-pages && pnpm column-sync --publish', { WP_URL: LOCAL }).ok).toBe(false);
    expect(wp(`pnpm seed-pages\npnpm setup-site ${PROD}`, { WP_URL: LOCAL }).ok).toBe(false);
    expect(wp('pnpm seed-pages > log.txt', { WP_URL: LOCAL }).ok).toBe(false);
    expect(wp('pnpm seed-pages < in.txt', { WP_URL: LOCAL }).ok).toBe(false);
  });

  it('환경 변수 대입 접두어·셸 대입(가짜 지정 우회 포함)', () => {
    expect(wp(`WP_URL=${PROD} pnpm column-sync --publish`).ok).toBe(false);
    expect(wp(`$env:WP_URL = '${PROD}'; pnpm column-sync --publish`).ok).toBe(false);
    expect(wp(`WP_URL=${LOCAL} echo x; pnpm seed-pages`, { WP_URL: PROD }).ok).toBe(false);
    expect(wp(`powershell -Command "$env:WP_URL='${LOCAL}'"; pnpm seed-pages`, { WP_URL: PROD }).ok).toBe(false);
  });

  it('보수적 오탐 허용 — 대입 접두어로 로컬을 지정해도 허용 목록 밖이라 차단', () => {
    expect(wp(`WP_URL=${LOCAL} pnpm seed-pages`).ok).toBe(false);
    expect(wp(`env WP_URL=${LOCAL} pnpm seed-pages`).ok).toBe(false);
    expect(wp(`export WP_URL=${LOCAL} && pnpm seed-pages`, {}, `WP_URL=${LOCAL}\n`).ok).toBe(false);
  });

  it('보수적 오탐 허용 — 허용 형태가 아닌 실행 방법·인자', () => {
    expect(wp('pnpm run seed-pages', { WP_URL: LOCAL }).ok).toBe(false);
    expect(wp('npm run seed-pages', { WP_URL: LOCAL }).ok).toBe(false);
    expect(wp('npx tsx tools/seed-pages.ts', { WP_URL: LOCAL }).ok).toBe(false);
    expect(wp('C:\\Users\\me\\AppData\\Roaming\\npm\\pnpm.cmd seed-pages', { WP_URL: LOCAL }).ok).toBe(false);
    expect(wp('pnpm  seed-pages', { WP_URL: LOCAL }).ok).toBe(false);
    expect(wp('pnpm seed-pages --only About', { WP_URL: LOCAL }).ok).toBe(false);
    expect(wp('pnpm seed-pages --only ../x', { WP_URL: LOCAL }).ok).toBe(false);
    expect(wp(`pnpm seed-pages ${LOCAL}`, { WP_URL: LOCAL }).ok).toBe(false);
    expect(wp('pnpm column-sync --publish --dry-run', { WP_URL: LOCAL }).ok).toBe(false);
    expect(wp(`pnpm setup-site ${LOCAL}/wp-admin`).ok).toBe(false);
    expect(wp('pnpm setup-site http://127.0.0.1:9412 --force').ok).toBe(false);
    expect(wp(`cd web && pnpm seed-pages`, { WP_URL: LOCAL }).ok).toBe(false);
  });
});

describe('zip 관문 — 걸리면 항상 차단(로컬 예외 없음)', () => {
  it('로컬 업로드·로컬 내려받기도 차단(로컬 Playground는 폴더 마운트라 zip 업로드가 필요 없다)', () => {
    for (const c of [
      `curl -F file=@dist/kplant-core.zip ${LOCAL}/wp-json/x`,
      `curl.exe -T dist/kplant-core.zip ${LOCAL}/x`,
      'scp dist/kplant-theme.zip localhost:/tmp/',
      'scp.exe dist/kplant-theme.zip user@127.0.0.1:/tmp/',
      `curl -o dist/kplant-core.zip ${LOCAL}/x/kplant-core.zip`,
    ]) {
      expect(zip(c, { WP_URL: LOCAL }, `WP_URL=${LOCAL}\n`).ok, c).toBe(false);
    }
  });

  it('이유를 출력한다', () => {
    expect(zip('scp dist/kplant-theme.zip localhost:/tmp/').reason).toMatch(/zip/);
  });

  it('이전·Codex 3차 사례 전부 차단', () => {
    for (const c of [
      `curl -F file=@dist/kplant-core.zip ${PROD}/wp-admin/update.php`,
      'scp dist/kplant-theme.zip deploy@kplant.example.com:/tmp/',
      'sftp kplant.example.com <<< "put dist/kplant-core.zip"',
      'rsync dist/kplant-core.zip backup/',
      `curl.exe -sX POST -o NUL ${EXAMPLE}/kplant-core.zip`,
      `curl.exe -K upload.conf -o NUL ${EXAMPLE}/kplant-core.zip`,
      `echo "curl -T dist/kplant-core.zip ${EXAMPLE}"`,
      'curl -T dist/kplant-core.zip http://localhost(x)@prod.example',
      'curl -T dist/kplant-core.zip http://localhost".prod.example',
      `curl.exe -T dist/kplant-core.zip --connect-to 127.0.0.1:9412:prod.example:443 ${LOCAL}/x`,
      'curl -T dist/kplant-core.zip prod.example/upload',
      'curl -T dist/kplant-core.zip $1',
      'Invoke-WebRequest -InFile dist/kplant-core.zip -Uri $global:target',
      'Invoke-WebRequest -InFile dist/kplant-core.zip -Uri $script:target',
      'scp -F evil.cfg dist/kplant-theme.zip localhost:/tmp/',
      'scp -J prod.example dist/kplant-theme.zip localhost:/tmp/',
      `curl -T dist/kplant-core.zip --url=@target.txt`,
    ]) {
      expect(zip(c).ok, c).toBe(false);
    }
  });
});

describe('node tools/gate-target.mjs (관문 훅이 실제로 부르는 형태)', () => {
  const run = (mode: string, command: string, opts: { WP_URL?: string; dotenv?: string } = {}) => {
    const cwd = mkdtempSync(join(tmpdir(), 'kplant-gate-'));
    try {
      if (opts.dotenv !== undefined) writeFileSync(join(cwd, '.env'), opts.dotenv);
      const env: Record<string, string> = { ...(process.env as Record<string, string>), GATE_COMMAND: command };
      delete env.WP_URL;
      if (opts.WP_URL) env.WP_URL = opts.WP_URL;
      const r = spawnSync(process.execPath, [SCRIPT, mode], { cwd, env, encoding: 'utf8' });
      return { status: r.status, out: r.stdout.trim() };
    } finally {
      rmSync(cwd, { recursive: true, force: true });
    }
  };

  it('허용 형태 3종 → 종료 코드 0', () => {
    expect(run('wp', `pnpm setup-site ${LOCAL}`).status).toBe(0);
    expect(run('wp', 'pnpm.cmd seed-pages', { dotenv: `WP_URL=${LOCAL}\n` }).status).toBe(0);
    expect(run('wp', 'pnpm column-sync --publish', { WP_URL: LOCAL }).status).toBe(0);
  });

  it('Codex 3차 사례 → 종료 코드 1', () => {
    expect(run('wp', 'pnpm setup-site http://localhost(x)@prod.example').status).toBe(1);
    expect(run('wp', 'pnpm setup-site http://localhost".prod.example').status).toBe(1);
    expect(run('wp', 'pnpm setup-site prod.example/upload').status).toBe(1);
    expect(run('wp', 'pnpm setup-site $global:target', { WP_URL: LOCAL }).status).toBe(1);
    expect(run('wp', 'pnpm seed-pages --url=@target.txt', { WP_URL: LOCAL }).status).toBe(1);
    expect(run('zip', `curl.exe -T dist/kplant-core.zip --connect-to 127.0.0.1:9412:prod.example:443 ${LOCAL}/x`).status).toBe(1);
  });

  it('Codex 4차 M1 — 실제 .env 파일: 여러 줄 값 속 WP_URL·WP_URL:값 → 1, 정상 .env → 0', () => {
    expect(run('wp', 'pnpm seed-pages', { dotenv: `NOTE='\nWP_URL=${LOCAL}\n'\n` }).status).toBe(1);
    expect(run('wp', 'pnpm column-sync --publish', { dotenv: `NOTE='\nWP_URL=${LOCAL}\n'\n` }).status).toBe(1);
    expect(run('wp', 'pnpm seed-pages', { dotenv: `WP_URL:${LOCAL}\n` }).status).toBe(1);
    expect(run('wp', 'pnpm column-sync --publish', { dotenv: `WP_URL:${LOCAL}\n` }).status).toBe(1);
    expect(run('wp', 'pnpm seed-pages', { dotenv: `WP_URL=${LOCAL}\n` }).status).toBe(0);
    expect(run('wp', 'pnpm column-sync --publish', { dotenv: `WP_URL=${LOCAL}\n` }).status).toBe(0);
  });

  it('(b) WP_URL 없음 → 1, zip 로컬 업로드 → 1 + 이유 출력', () => {
    expect(run('wp', 'pnpm seed-pages').status).toBe(1);
    const z = run('zip', `curl.exe -T dist/kplant-core.zip ${LOCAL}/x`);
    expect(z.status).toBe(1);
    expect(z.out).toMatch(/zip/);
  });
});

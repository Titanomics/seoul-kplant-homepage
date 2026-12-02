/**
 * `pnpm render-pages` — content/pages/*.md 를 블록 마크업으로 그려 content/rendered.json 에 쓴다.
 * 로컬 미리보기 시드(dev/mu-plugins/kplant-dev-seed.php)가 이 파일로 페이지를 채운다 — 운영 초안 도구와 같은 원고·같은 렌더.
 * 테마 주소는 자리표시 https://theme.invalid/kplant 으로 두고 시드가 그 사이트의 테마 주소로 바꾼다. `--check` = 파일이 지금 원고와 같은지만 본다(다르면 종료 1).
 */
import { readFileSync, writeFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { seedMeta } from '../seed-pages/src/create';
import { renderPage } from '../seed-pages/src/render';
import { loadSources } from '../seed-pages/src/source';

const ROOT = fileURLToPath(new URL('../../', import.meta.url));
export const RENDERED = `${ROOT}content/rendered.json`;

export function buildRendered(): string {
  const out: Record<string, { title: string; kind: string; html: string; meta: Record<string, unknown> }> = {};
  for (const { src } of loadSources(`${ROOT}content/pages`)) {
    if (src.local_only) continue;
    out[src.path] = { title: src.title, kind: src.kind, html: renderPage(src, 'https://theme.invalid/kplant'), meta: seedMeta(src) };
  }
  return `${JSON.stringify(out, null, 1)}\n`;
}

if (process.argv[1] && fileURLToPath(import.meta.url) === resolve(process.argv[1])) {
  const text = buildRendered();
  if (process.argv.includes('--check')) {
    let same = false;
    try {
      same = readFileSync(RENDERED, 'utf8') === text;
    } catch {
      same = false;
    }
    console.log(same ? 'content/rendered.json 은 원고와 같다' : 'content/rendered.json 이 원고와 다르다 — pnpm manuscripts');
    process.exitCode = same ? 0 : 1;
  } else {
    writeFileSync(RENDERED, text, 'utf8');
    console.log(`content/rendered.json — ${Object.keys(JSON.parse(text)).length}쪽`);
  }
}

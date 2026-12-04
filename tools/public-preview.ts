/** Build a public, credential-free Playground preview from the current checkout.
 * Usage: node --import tsx tools/public-preview.ts
 * Output stays in ignored dist/public-preview; never reads a WordPress database or .env.
 */
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { resolve, join } from 'node:path';
import { execFileSync } from 'node:child_process';
import { zipDir, readZip, PACKAGES } from './build-zip';
import { buildRendered } from './manuscripts/render-json';
import { privacyMarkup } from './legal-page';

const root = resolve(import.meta.dirname, '..');
const out = join(root, 'dist/public-preview');
const contentDir = join(out, 'content-source');
const publish = join(out, 'repository');
mkdirSync(contentDir, { recursive: true });
mkdirSync(publish, { recursive: true });
const sha = execFileSync('git', ['rev-parse', 'HEAD'], { cwd: root, encoding: 'utf8' }).trim();
const sourcePages = JSON.parse(buildRendered());
const sitemap = JSON.parse(readFileSync(join(root, 'content/sitemap.json'), 'utf8')).pages;
const allowed = new Set(Object.keys(sourcePages));
for (const path of [...allowed]) {
  let parent = path;
  while (parent.includes('/')) { parent = parent.slice(0, parent.lastIndexOf('/')); allowed.add(parent); }
}
const pages = sitemap.filter((p: any) => p.phase === 1 && allowed.has(p.path)).map((p: any) => ({
  ...p, ...(sourcePages[p.path] ?? { html: '', meta: {} }),
  template: p.kind === 'hub' ? 'page-hub' : '',
}));
pages.push({ path: 'consult', title: '상담·예약 안내', parent: null, menu_order: 0, html: '', meta: {}, template: '' });
pages.push({ path: 'privacy', title: '개인정보처리방침', parent: null, menu_order: 911, html: privacyMarkup(), meta: {}, template: '' });
if (pages.some((p: any) => /sample|fixture|test/.test(p.path) || /로컬 시안용 자리 표시|원고 준비 중/.test(p.html))) throw new Error('Fixture content is forbidden');
writeFileSync(join(contentDir, 'pages.json'), JSON.stringify(pages));
writeFileSync(join(contentDir, 'rank-math-settings.json'), readFileSync(join(root, 'dev/rank-math-settings.json')));
writeFileSync(join(contentDir, 'seed.php'), readFileSync(join(root, 'tools/public-preview/seed.php')));
for (const p of PACKAGES) {
  const zip = zipDir(join(root, p.src), p.top);
  const files = readZip(zip);
  if (files.some(f => /(^|\/)(dev|tests|\.env|wp-config\.php|\.ht\.sqlite)(\/|$)/.test(f.name))) throw new Error(`Forbidden file in ${p.zip}`);
  writeFileSync(join(publish, p.zip), zip);
}
writeFileSync(join(publish, 'content.zip'), zipDir(contentDir, 'kplant-content'));
const base = 'https://raw.githubusercontent.com/Titanomics/seoul-kplant-homepage-preview/main/';
const resource = (name: string) => ({ resource: 'url', url: base + name });
const blueprint: any = {
  $schema: 'https://playground.wordpress.net/blueprint-schema.json',
  meta: { title: '서울케이플란트치과 홈페이지 미리보기', description: `원고 검토용 미리보기 · source ${sha}`, author: 'Titanomics' },
  landingPage: '/', login: false,
  preferredVersions: { php: '8.3', wp: 'latest' },
  steps: [
    { step: 'defineWpConfigConsts', consts: { WP_ENVIRONMENT_TYPE: 'staging', DISABLE_WP_CRON: true, DISALLOW_FILE_EDIT: true, DISALLOW_FILE_MODS: true } },
    { step: 'setSiteOptions', options: { blogname: '서울케이플란트치과', blogdescription: '', timezone_string: 'Asia/Seoul', blog_public: '0', revisionary_activation_done: '1', rank_math_registration_skip: '1', rvy_revision_edit_disable_rank_math: '0' } },
    { step: 'installTheme', themeData: { resource: 'wordpress.org/themes', slug: 'twentytwentyfive' }, ifAlreadyInstalled: 'skip', options: { activate: false } },
    { step: 'installPlugin', pluginData: { resource: 'wordpress.org/plugins', slug: 'seo-by-rank-math.1.0.283.zip' }, options: { activate: true } },
    { step: 'installPlugin', pluginData: { resource: 'wordpress.org/plugins', slug: 'revisionary.4.3.6.zip' }, options: { activate: true } },
    { step: 'installTheme', themeData: resource('kplant-theme.zip'), options: { activate: true } },
    { step: 'installPlugin', pluginData: resource('kplant-core.zip'), options: { activate: true } },
    { step: 'unzip', zipFile: resource('content.zip'), extractToPath: '/tmp/kplant-preview' },
    { step: 'runPHP', code: "<?php require '/tmp/kplant-preview/kplant-content/seed.php';" },
  ],
};
writeFileSync(join(publish, 'blueprint.json'), JSON.stringify(blueprint, null, 2) + '\n');
const local = JSON.parse(JSON.stringify(blueprint));
for (const step of local.steps) for (const key of ['themeData', 'pluginData', 'zipFile']) {
  if (step[key]?.url?.startsWith(base)) step[key] = { resource: 'bundled', path: step[key].url.slice(base.length) };
}
writeFileSync(join(publish, 'blueprint-local.json'), JSON.stringify(local, null, 2));
writeFileSync(join(publish, 'index.html'), readFileSync(join(root, 'tools/public-preview/index.html')));
writeFileSync(join(publish, '.nojekyll'), '');
writeFileSync(join(publish, 'robots.txt'), 'User-agent: *\nDisallow: /\n');
writeFileSync(join(publish, '.gitignore'), 'blueprint-local.json\n');
writeFileSync(join(publish, 'README.md'), `# 서울케이플란트치과 홈페이지 미리보기\n\n[홈페이지 바로 보기](https://titanomics.github.io/seoul-kplant-homepage-preview/)\n\n원고 검토용 미리보기이며 운영 홈페이지가 아닙니다. 원장 검토를 거쳤다는 표시를 넣지 않았습니다.\n\n- 원천: Titanomics/seoul-kplant-homepage, commit ${sha}\n- 실제 원고 및 안내 ${pages.length}쪽. 병원소개·의료진·진료 상세·진료시간·비급여·상담 예약 안내·개인정보처리방침을 포함합니다.\n- 브라우저 안의 독립된 WordPress Playground에 테마·코어·content.zip을 설치합니다. 새로 열 때마다 새 사이트를 만들며 운영 서버와 연결되지 않습니다.\n- content.zip은 실제 원고 JSON과 설치 코드만 담습니다. DB, 인증 키, 비밀번호, 세션, 응용 프로그램 비밀번호, 개발용 mu-plugin, 시험 글·댓글·가짜 상담 글을 포함하지 않습니다.\n- WordPress 기본 관리자 이름과 비밀번호는 실행 중 임의 값으로 바꾸고 로그인·관리 화면을 차단합니다. 관리자 blueprint는 제공하지 않습니다.\n- Pages와 WordPress에 noindex/nofollow/noarchive를 적용하고 예약 작업과 메일 전송을 끕니다.\n- 공지·칼럼은 비어 있습니다. 개인정보처리방침의 시행일 등 미확정 항목은 원문 그대로입니다.\n- PHP 8.3, WordPress latest, Twenty Twenty-Five, Rank Math 1.0.283, PublishPress Revisions 4.3.6을 사용합니다.\n\n[WordPress Playground에서 직접 열기](https://playground.wordpress.net/?blueprint-url=https://raw.githubusercontent.com/Titanomics/seoul-kplant-homepage-preview/main/blueprint.json)\n\n재생성: 원천 저장소에서 node --import tsx tools/public-preview.ts. 출력은 git 밖 dist/public-preview/repository이며 blueprint-local.json은 로컬 검증 전용으로 게시하지 않습니다.\n`);
writeFileSync(join(out, 'manifest.json'), JSON.stringify({ sourceCommit: sha, builtAt: new Date().toISOString(), pages: pages.map((p: any) => p.path) }, null, 2));
console.log(JSON.stringify({ out, sourceCommit: sha, pages: pages.length, packages: ['content.zip', ...PACKAGES.map(p => p.zip)] }));

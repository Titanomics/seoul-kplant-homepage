/** 로컬 미리보기 화면 캡처 — `node tools/shot.mjs <폴더>`(기본 reports/). 로컬 사이트(127.0.0.1:9412)만. */
import { chromium } from '@playwright/test';
import { mkdirSync } from 'node:fs';
const out = process.argv[2] ?? 'reports';
mkdirSync(out, { recursive: true });
const shots = [
  ['home-1440', '/', 1440, 900],
  ['home-390', '/', 390, 844],
  ['clinic-revision-1440', '/implant/revision/', 1440, 900],
  ['clinic-wisdom-390', '/general/wisdom-tooth/', 390, 844],
  ['doctor-1440', '/about/doctors/kim-hyerin/', 1440, 900],
  ['fees-1440', '/guide/fees/', 1440, 900],
  ['hours-390', '/guide/hours/', 390, 844],
];
const b = await chromium.launch();
for (const [name, path, w, h] of shots) {
  const p = await b.newPage({ viewport: { width: w, height: h } });
  await p.goto(`http://127.0.0.1:9412${path}`, { waitUntil: 'networkidle' });
  await p.screenshot({ path: `${out}/${name}.png`, fullPage: true });
  await p.close();
}
await b.close();
console.log(`${shots.length}장 → ${out}/`);

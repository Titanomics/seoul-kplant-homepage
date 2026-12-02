/**
 * `pnpm build-zip` — 운영 업로드용 묶음(Task 14): dist/kplant-theme.zip(자식 테마 → 맨 위 폴더 kplant/) ·
 * dist/kplant-core.zip(자체 플러그인 → kplant-core/). 어느 깊이든 dev/·tests/ 폴더와 .git·node_modules·.DS_Store 는 넣지 않는다.
 * 워드프레스 관리 화면 "테마 추가 > 테마 업로드"·"플러그인 추가 > 플러그인 업로드"에 그대로 올리는 형식(맨 위 폴더 하나).
 * 운영 업로드는 대표가 직접 한다(.claude/gates.json — zip 업로드 관문은 항상 차단). 의존성 없이 node:zlib(deflate·crc32)로 쓴다.
 * 만든 뒤 다시 읽어 목록·CRC 를 확인하고(readZip) dev/·tests/ 가 있으면 종료 1.
 */
import { mkdirSync, readdirSync, readFileSync, statSync, writeFileSync } from 'node:fs';
import { join, relative, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { crc32, deflateRawSync, inflateRawSync } from 'node:zlib';

export const EXCLUDED_DIRS = new Set(['dev', 'tests', '.git', 'node_modules']);
const EXCLUDED_FILES = new Set(['.DS_Store', 'Thumbs.db']);

export const PACKAGES = [
  { src: 'wp-content/themes/kplant', top: 'kplant', zip: 'kplant-theme.zip' },
  { src: 'wp-content/plugins/kplant-core', top: 'kplant-core', zip: 'kplant-core.zip' },
] as const;

function dosTime(d: Date): { time: number; date: number } {
  const y = Math.max(1980, d.getFullYear());
  return { time: (d.getHours() << 11) | (d.getMinutes() << 5) | Math.floor(d.getSeconds() / 2), date: ((y - 1980) << 9) | ((d.getMonth() + 1) << 5) | d.getDate() };
}

interface Entry {
  name: string;
  data: Buffer;
  mtime: Date;
  dir: boolean;
}

function walk(root: string, top: string): Entry[] {
  const out: Entry[] = [{ name: `${top}/`, data: Buffer.alloc(0), mtime: statSync(root).mtime, dir: true }];
  const visit = (dir: string) => {
    for (const name of readdirSync(dir).sort()) {
      const abs = join(dir, name);
      const st = statSync(abs);
      const rel = relative(root, abs).split(/[\\/]/).join('/');
      if (st.isDirectory()) {
        if (EXCLUDED_DIRS.has(name)) continue;
        out.push({ name: `${top}/${rel}/`, data: Buffer.alloc(0), mtime: st.mtime, dir: true });
        visit(abs);
      } else if (st.isFile() && !EXCLUDED_FILES.has(name)) {
        out.push({ name: `${top}/${rel}`, data: readFileSync(abs), mtime: st.mtime, dir: false });
      }
    }
  };
  visit(root);
  return out;
}

/** 폴더 하나 → zip 바이트(맨 위 폴더 이름 = top). */
export function zipDir(srcDir: string, top: string): Buffer {
  const locals: Buffer[] = [];
  const centrals: Buffer[] = [];
  let offset = 0;
  for (const e of walk(srcDir, top)) {
    const name = Buffer.from(e.name, 'utf8');
    const deflate = !e.dir && e.data.length > 0;
    const body = deflate ? deflateRawSync(e.data, { level: 9 }) : e.data;
    const crc = e.dir ? 0 : crc32(e.data);
    const { time, date } = dosTime(e.mtime);
    const local = Buffer.alloc(30);
    local.writeUInt32LE(0x04034b50, 0);
    local.writeUInt16LE(20, 4);
    local.writeUInt16LE(0x0800, 6); // 파일 이름 UTF-8
    local.writeUInt16LE(deflate ? 8 : 0, 8);
    local.writeUInt16LE(time, 10);
    local.writeUInt16LE(date, 12);
    local.writeUInt32LE(crc >>> 0, 14);
    local.writeUInt32LE(body.length, 18);
    local.writeUInt32LE(e.data.length, 22);
    local.writeUInt16LE(name.length, 26);
    local.writeUInt16LE(0, 28);
    const central = Buffer.alloc(46);
    central.writeUInt32LE(0x02014b50, 0);
    central.writeUInt16LE(20, 4);
    central.writeUInt16LE(20, 6);
    central.writeUInt16LE(0x0800, 8);
    central.writeUInt16LE(deflate ? 8 : 0, 10);
    central.writeUInt16LE(time, 12);
    central.writeUInt16LE(date, 14);
    central.writeUInt32LE(crc >>> 0, 16);
    central.writeUInt32LE(body.length, 20);
    central.writeUInt32LE(e.data.length, 24);
    central.writeUInt16LE(name.length, 28);
    central.writeUInt16LE(0, 30);
    central.writeUInt16LE(0, 32);
    central.writeUInt16LE(0, 34);
    central.writeUInt16LE(0, 36);
    central.writeUInt32LE(e.dir ? 0x10 : 0, 38);
    central.writeUInt32LE(offset, 42);
    locals.push(local, name, body);
    centrals.push(central, name);
    offset += local.length + name.length + body.length;
  }
  const cd = Buffer.concat(centrals);
  const count = centrals.length / 2;
  const end = Buffer.alloc(22);
  end.writeUInt32LE(0x06054b50, 0);
  end.writeUInt16LE(count, 8);
  end.writeUInt16LE(count, 10);
  end.writeUInt32LE(cd.length, 12);
  end.writeUInt32LE(offset, 16);
  return Buffer.concat([...locals, cd, end]);
}

/** zip 읽기(목록 + 풀린 바이트) — CRC·크기가 다르면 오류. 이 도구가 만든 형식(저장·deflate, ZIP64 없음)만. */
export function readZip(buf: Buffer): { name: string; data: Buffer; dir: boolean }[] {
  let eocd = -1;
  for (let i = buf.length - 22; i >= Math.max(0, buf.length - 22 - 65535); i--) {
    if (buf.readUInt32LE(i) === 0x06054b50) {
      eocd = i;
      break;
    }
  }
  if (eocd < 0) throw new Error('zip 끝 레코드 없음');
  const count = buf.readUInt16LE(eocd + 10);
  let p = buf.readUInt32LE(eocd + 16);
  const out: { name: string; data: Buffer; dir: boolean }[] = [];
  for (let n = 0; n < count; n++) {
    if (buf.readUInt32LE(p) !== 0x02014b50) throw new Error(`중앙 디렉터리 ${n} 서명 오류`);
    const method = buf.readUInt16LE(p + 10);
    const crc = buf.readUInt32LE(p + 16);
    const csize = buf.readUInt32LE(p + 20);
    const usize = buf.readUInt32LE(p + 24);
    const nlen = buf.readUInt16LE(p + 28);
    const xlen = buf.readUInt16LE(p + 30);
    const clen = buf.readUInt16LE(p + 32);
    const off = buf.readUInt32LE(p + 42);
    const name = buf.subarray(p + 46, p + 46 + nlen).toString('utf8');
    p += 46 + nlen + xlen + clen;
    if (buf.readUInt32LE(off) !== 0x04034b50) throw new Error(`${name}: 로컬 헤더 서명 오류`);
    const start = off + 30 + buf.readUInt16LE(off + 26) + buf.readUInt16LE(off + 28);
    const raw = buf.subarray(start, start + csize);
    const data = method === 8 ? inflateRawSync(raw) : method === 0 ? Buffer.from(raw) : (() => { throw new Error(`${name}: 압축 방식 ${method}`); })();
    if (data.length !== usize || (crc32(data) >>> 0) !== crc) throw new Error(`${name}: 크기·CRC 불일치`);
    out.push({ name, data, dir: name.endsWith('/') });
  }
  return out;
}

/** 두 묶음을 outDir 에 쓴다(기본 저장소 dist/). */
export function buildZips(opts: { root: string; outDir?: string }): { file: string; entries: number; bytes: number }[] {
  const outDir = opts.outDir ?? join(opts.root, 'dist');
  mkdirSync(outDir, { recursive: true });
  return PACKAGES.map((p) => {
    const buf = zipDir(join(opts.root, p.src), p.top);
    const file = join(outDir, p.zip);
    writeFileSync(file, buf);
    return { file, entries: readZip(buf).length, bytes: buf.length };
  });
}

if (process.argv[1] && fileURLToPath(import.meta.url) === process.argv[1]) {
  const root = resolve(fileURLToPath(new URL('..', import.meta.url)));
  let bad = 0;
  for (const z of buildZips({ root })) {
    const list = readZip(readFileSync(z.file));
    const banned = list.filter((e) => /(^|\/)(dev|tests)(\/|$)/.test(e.name));
    bad += banned.length;
    console.log(`${relative(root, z.file)} — 항목 ${list.length} · ${(z.bytes / 1024).toFixed(1)}KB · dev/·tests/ ${banned.length}개`);
  }
  process.exit(bad === 0 ? 0 : 1);
}

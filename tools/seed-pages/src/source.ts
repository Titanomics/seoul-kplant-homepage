/**
 * 원고 읽기(Task 13) — content/pages/<path를 __로 이은 이름>.md.
 *
 * frontmatter(맨 위 --- … ---, YAML 의 작은 부분만 — 아래) 키(계획 Task 13 Interfaces):
 *   path · title · kind(clinic|guide|info|entity) · question · answer · data_asof(Y-m-d) · sources[{title,url,accessed}](about/·guide/ 는 생략 가능) · faq[{q,a}] ·
 *   seo_title · seo_description · local_only?(true = 127.0.0.1 에만) · photo?{src,alt}(원장·테마 상대 경로)
 *   · hours_table?(true = info 의 표 자리에 진료시간 설정 표 블록 kplant/hours-table — 홈 진료시간 표와 같은 값 한 곳, "## 표" 는 쓰지 않는다. 2026-11-25)
 *   검토자·검토일(reviewed_by·reviewed_at)은 받지 않는다 — 원장 승인 때 자동 기록(Task 6). 모르는 키는 오류.
 * 본문 = `## 구역`(kind 별 — KIND_SECTIONS). 결과 블록 순서는 원고 순서가 아니라 kind 의 패턴 순서(render.ts).
 *   clinic(T2): 원리(문단) · 과정(목록) · 비교(설명 문단 → 표 → 안내 문단) · 이런 분께(안내 문단 → 목록 또는 `### 묶음` + 목록) · 정보표(`- 항목: 값`)
 *               · 관련(받되 본문에 넣지 않음 — 템플릿 page.html 이 같은 허브의 게시된 하위로 그린다, Task 7 수정 3)
 *   guide(T3):  근거(설명 문단 → 표) · 하위 질문(`### 질문` + 문단) · 이럴 땐 바로 병원(안내 문단 → 목록)
 *   info(T4):   표(설명 문단 → 표) · 주석(문단). hours_table: true 면 표 대신 진료시간 설정 표 블록(관리 화면 값 — 일요일 진료 원장 포함)
 *   entity(T5): 병원 정보(`- 항목: 값`) · 병원 소개(문단) / 이력(`- 항목: 값` 목록 → [`### 묶음` + 목록 …]) · 진료 철학(문단) / 의료진 안내(문단) — 서로 섞지 않는다.
 *               이력의 `### 묶음` = 원장 이력 네 칸(주요경력·학술활동·대외활동·출간 저서 — 대표 2026-11-26, 옛 홈페이지 배치). 모양 검사는 render.ts.
 * 오류(요청 전에 막음): 출처 없음 · 형식 · 금지 문자열(Global Constraints + [미확인]·충돌 번호 C1~C50) · kind 패턴에 자리 없는 값.
 * 경고(만들기는 함): answer 120자 초과 · SEO 길이(title 50~60, description 150~160 — 설계서 §8) · 관련 구역(본문에 안 들어감).
 *
 * YAML 부분: `키: 값`(따옴표 없는 값·"JSON 문자열"·'작은따옴표'), `키: []`, `키:` 아래 `  - 값` 또는 `  - 키: 값` + `    키: 값` 목록,
 * photo 한 단계 맵(인라인 또는 들여쓰기), true/false, 줄 첫머리 # 주석. 그 밖(여러 줄 값·중첩 맵 등)은 오류(줄 번호와 함께).
 */
import { leakHits } from '../../ad-rules/leak';
import { adHits, checkT2Source, SIDE_EFFECT_HEADING } from '../../ad-rules/rules';
import { readdirSync, readFileSync, realpathSync, statSync } from 'node:fs';
import { isAbsolute, join, relative, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

export type Kind = 'clinic' | 'guide' | 'info' | 'entity';

export interface Source {
  title: string;
  url: string;
  accessed: string;
}

export interface Faq {
  q: string;
  a: string;
}

/** 본문 블록. */
export type Block =
  | { type: 'p'; text: string }
  | { type: 'list'; ordered: boolean; items: string[] }
  | { type: 'table'; head: string[]; rows: string[][] }
  | { type: 'h3'; text: string };

export interface PageSource {
  path: string;
  title: string;
  kind: Kind;
  question: string;
  answer: string;
  data_asof: string;
  sources: Source[];
  faq: Faq[];
  seo_title: string;
  seo_description: string;
  local_only: boolean;
  /** true = info 표 자리에 진료시간 설정 표 블록(kplant/hours-table). 원고 표를 두 벌로 두지 않는다. */
  hours_table: boolean;
  /** true = info 표 자리에 비급여 진료비 설정 표 블록(kplant/fees-table). */
  fees_table: boolean;
  photo?: { src: string; alt: string };
  /** `## 이름` → 블록들(원고에 쓴 순서). */
  sections: Record<string, Block[]>;
}

export const KINDS: Kind[] = ['clinic', 'guide', 'info', 'entity'];

/** kind 별 받는 구역 이름. 패턴 순서는 render.ts. */
export const KIND_SECTIONS: Record<Kind, string[]> = {
  clinic: ['원리', '과정', '비교', '이런 분께', '부작용과 주의사항', '치료 후 관리', '정보표', '관련'],
  guide: ['근거', '하위 질문', '이럴 땐 바로 병원'],
  info: ['표', '주석'],
  entity: ['병원 정보', '병원 소개', '이력', '진료 철학', '의료진 안내'],
};

/** 패턴 구역이 비면 안 되는 것(잠긴 패턴 — 직원은 구역을 더할 수 없다). */
const REQUIRED_SECTIONS: Record<Kind, string[]> = {
  clinic: ['원리', '과정', '부작용과 주의사항', '정보표'],
  guide: [],
  info: ['표'],
  entity: [],
};

/** 출처를 생략할 수 있는 병원 자기 정보 경로 — 병원소개(about)·진료안내(guide) 허브와 그 아래(Nav HUBS 이름). */
const SOURCE_OPTIONAL = /^(about|guide)(\/|$)/;
const KEYS = ['path', 'title', 'kind', 'question', 'answer', 'data_asof', 'sources', 'faq', 'seo_title', 'seo_description', 'local_only', 'photo', 'hours_table', 'fees_table'];
const THEME_ROOT = fileURLToPath(new URL('../../../wp-content/themes/kplant/', import.meta.url));

/**
 * 금지 문자열(계획 Global Constraints "검증 0건" + 공통 조건 [미확인]·C## 문구). 원고 어디에든 있으면 오류.
 * C## = content-inventory §5 충돌 번호 C1~C50(앞뒤가 영문·숫자가 아닌 C+번호).
 */
const FORBIDDEN: [label: string, re: RegExp][] = [
  ['<br>', /<br\s*\/?>/i],
  ['000-0000', /000-0000/],
  ['Heal without Scalpel', /Heal without Scalpel/i],
  ['[미확인]', /\[미확인\]/],
  ['충돌 번호 C##', /(?<![A-Za-z0-9])C(?:[1-9]|[1-4][0-9]|50)(?![0-9])/],
];

const len = (s: string) => [...s].length;

export class SourceError extends Error {}

/** path → 원고 파일 이름(계획: path 를 __ 로 이은 이름). */
export function sourceFileName(path: string): string {
  return `${path.split('/').join('__')}.md`;
}

type Value = string | boolean | Value[] | { [k: string]: string | boolean };

function scalar(raw: string, where: string): string | boolean {
  const v = raw.trim();
  if (v.startsWith('"')) {
    try {
      const s = JSON.parse(v) as unknown;
      if (typeof s === 'string') return s;
    } catch {
      // 아래 오류
    }
    throw new SourceError(`${where}: 큰따옴표 값 형식 오류(JSON 문자열)`);
  }
  if (v.startsWith("'")) {
    if (!/^'(?:[^']|'')*'$/.test(v)) throw new SourceError(`${where}: 작은따옴표 값 형식 오류`);
    return v.slice(1, -1).replace(/''/g, "'");
  }
  if (v === 'true') return true;
  if (v === 'false') return false;
  if (/^[[{|>&*!]/.test(v) && v !== '[]') throw new SourceError(`${where}: 지원하지 않는 YAML 형식(${v.slice(0, 1)}) — 따옴표로 감싼다`);
  return v;
}

/** frontmatter(YAML 부분) → 키·값. */
export function parseFrontmatter(text: string, lineOffset = 1): Record<string, Value> {
  const out: Record<string, Value> = {};
  const lines = text.split(/\r?\n/);
  let listKey: string | null = null;
  let item: Record<string, string | boolean> | null = null;
  let itemIndent = -1;
  lines.forEach((line, i) => {
    const where = `frontmatter ${i + lineOffset}번째 줄`;
    if (line.trim() === '' || /^\s*#/.test(line)) return;
    if (/\t/.test(line.match(/^\s*/)![0])) throw new SourceError(`${where}: 들여쓰기에 탭을 쓰지 않는다`);
    const indent = line.match(/^ */)![0].length;
    if (indent === 0) {
      const m = /^([A-Za-z_][A-Za-z0-9_]*):(?:\s+(.*))?$/.exec(line);
      if (!m) throw new SourceError(`${where}: "키: 값" 형식이 아니다`);
      const [, key, rest] = m;
      if (key in out) throw new SourceError(`${where}: ${key} 가 두 번 있다`);
      item = null;
      if (key === 'photo') {
        item = {};
        out[key] = item;
        listKey = key;
        itemIndent = 2;
        if (rest?.trim()) {
          if (!/^\{.*\}$/.test(rest.trim())) throw new SourceError(`${where}: photo 는 {src, alt} 맵`);
          const entries = rest.trim().slice(1, -1).match(/(?:"(?:\\.|[^"\\])*"|'(?:''|[^'])*'|[^,"'])+/g) ?? [];
          for (const entry of entries) {
            const kv = /^\s*([a-z_]+):\s*(.*?)\s*$/.exec(entry);
            if (!kv || kv[1] in item) throw new SourceError(`${where}: photo 맵 형식 오류`);
            item[kv[1]] = scalar(kv[2], where);
          }
          listKey = null;
          item = null;
        }
        return;
      }
      if (rest === undefined || rest.trim() === '') {
        out[key] = [];
        listKey = key;
        return;
      }
      listKey = null;
      out[key] = rest.trim() === '[]' ? [] : scalar(rest, where);
      return;
    }
    if (listKey === null) throw new SourceError(`${where}: 들여쓴 줄은 "키:" 목록 아래에만`);
    const list = out[listKey] as Value[];
    const dash = /^( *)- (.*)$/.exec(line);
    if (dash) {
      if (!Array.isArray(list)) throw new SourceError(`${where}: photo 는 목록이 아닌 맵`);
      const body = dash[2];
      const kv = /^([A-Za-z_][A-Za-z0-9_]*):(?:\s+(.*))?$/.exec(body);
      if (kv && !/^["']/.test(body)) {
        item = { [kv[1]]: scalar(kv[2] ?? '', where) };
        itemIndent = dash[1].length + 2;
        list.push(item);
      } else {
        item = null;
        list.push(scalar(body, where));
      }
      return;
    }
    const kv = /^( *)([A-Za-z_][A-Za-z0-9_]*):(?:\s+(.*))?$/.exec(line);
    if (kv && item && kv[1].length === itemIndent) {
      if (kv[2] in item) throw new SourceError(`${where}: ${kv[2]} 가 두 번 있다`);
      item[kv[2]] = scalar(kv[3] ?? '', where);
      return;
    }
    throw new SourceError(`${where}: 목록 항목 형식 오류("  - 키: 값" 다음 줄은 "    키: 값")`);
  });
  return out;
}

/** 본문(마크다운 부분) → 구역별 블록. */
export function parseBody(text: string, lineOffset: number): Record<string, Block[]> {
  const sections: Record<string, Block[]> = {};
  const lines = text.split(/\r?\n/);
  let current: Block[] | null = null;
  let i = 0;
  const where = (n: number) => `본문 ${n + lineOffset}번째 줄`;
  while (i < lines.length) {
    const line = lines[i];
    if (line.trim() === '') {
      i++;
      continue;
    }
    const h2 = /^## +(.+?)\s*$/.exec(line);
    if (h2) {
      const name = h2[1];
      if (name in sections) throw new SourceError(`${where(i)}: 구역 "## ${name}" 이 두 번 있다`);
      current = sections[name] = [];
      i++;
      continue;
    }
    if (/^#(?!##)/.test(line)) throw new SourceError(`${where(i)}: 제목은 "## 구역" 과 "### 묶음" 만 쓴다(H1 = frontmatter)`);
    if (current === null) throw new SourceError(`${where(i)}: 첫 "## 구역" 앞에 글이 있다`);
    const h3 = /^### +(.+?)\s*$/.exec(line);
    if (h3) {
      current.push({ type: 'h3', text: h3[1] });
      i++;
      continue;
    }
    if (/^\s*\|/.test(line)) {
      const start = i;
      const rows: string[][] = [];
      while (i < lines.length && /^\s*\|/.test(lines[i])) {
        const cells = lines[i].trim().replace(/^\|/, '').replace(/\|$/, '').split('|').map((c) => c.trim());
        rows.push(cells);
        i++;
      }
      if (rows.length < 2 || !rows[1].every((c) => /^:?-{3,}:?$/.test(c))) throw new SourceError(`${where(start)}: 표는 머리 줄 + 구분 줄(| --- |) + 내용 줄`);
      const head = rows[0];
      const body = rows.slice(2);
      if (body.length === 0) throw new SourceError(`${where(start)}: 표에 내용 줄이 없다`);
      if (body.some((r) => r.length !== head.length)) throw new SourceError(`${where(start)}: 표의 칸 수가 줄마다 다르다`);
      current.push({ type: 'table', head, rows: body });
      continue;
    }
    const li = /^(?:([-*])|(\d+)\.) +(.*)$/;
    if (li.test(line)) {
      const ordered = /^\d+\./.test(line);
      const items: string[] = [];
      while (i < lines.length && lines[i].trim() !== '') {
        const m = li.exec(lines[i]);
        if (m) {
          if (/^\d+\./.test(lines[i]) !== ordered) throw new SourceError(`${where(i)}: 한 목록 안에서 - 와 1. 을 섞지 않는다`);
          items.push(m[3].trim());
        } else if (/^\s+\S/.test(lines[i]) && items.length) items[items.length - 1] += ` ${lines[i].trim()}`;
        else break;
        i++;
      }
      current.push({ type: 'list', ordered, items });
      continue;
    }
    const para: string[] = [];
    while (i < lines.length && lines[i].trim() !== '' && !/^(#|\s*\||(?:[-*]|\d+\.) )/.test(lines[i])) {
      para.push(lines[i].trim());
      i++;
    }
    current.push({ type: 'p', text: para.join(' ') });
  }
  return sections;
}

const str = (v: Value | undefined): string => (typeof v === 'string' ? v : '');

/**
 * 원고 원문 → PageSource + 경고. fileName = content/pages 안 파일 이름(_ 로 시작하면 시험 원고 — 이름 규칙 예외).
 * 형식이 틀리면 SourceError(요청 전에 막는다).
 */
export function parseSource(text: string, fileName: string): { src: PageSource; warnings: string[] } {
  const m = /^---\r?\n([\s\S]*?)\r?\n---[ \t]*(?:\r?\n([\s\S]*))?$/.exec(text.replace(/^﻿/, ''));
  if (!m) throw new SourceError(`${fileName}: 맨 위 --- … --- frontmatter 가 없다`);
  const frontLines = m[1].split(/\r?\n/).length;
  const fm = parseFrontmatter(m[1], 2);
  const warnings: string[] = [];
  const fail = (msg: string): never => {
    throw new SourceError(`${fileName}: ${msg}`);
  };

  for (const key of Object.keys(fm)) {
    if (/^reviewed_(by|at)$|^kplant_reviewed/.test(key)) fail(`${key} 는 원고에 쓰지 않는다 — 검토자·검토일은 원장 승인 때 자동 기록(Task 6)`);
    if (!KEYS.includes(key)) fail(`모르는 키 ${key} (받는 키: ${KEYS.join(', ')})`);
  }

  for (const key of ['path', 'title', 'kind', 'data_asof', 'seo_title', 'seo_description']) {
    if (typeof fm[key] !== 'string' || str(fm[key]).trim() === '') fail(`${key} 가 없다(문자열)`);
  }
  const path = str(fm.path).trim();
  if (!/^[a-z0-9][a-z0-9-]*(\/[a-z0-9][a-z0-9-]*)*$/.test(path)) fail(`path 형식 오류 ${JSON.stringify(path)} — 영문 소문자·숫자·- 의 slug 를 / 로 이은 경로(앞뒤 / 없음)`);
  if (!fileName.startsWith('_') && fileName !== sourceFileName(path)) fail(`파일 이름이 path 와 다르다 — ${sourceFileName(path)} 이어야 한다`);
  const kind = str(fm.kind) as Kind;
  if (!KINDS.includes(kind)) fail(`kind 는 ${KINDS.join('|')} 중 하나(받은 값 ${JSON.stringify(fm.kind)})`);

  const asof = str(fm.data_asof);
  const day = /^\d{4}-\d{2}-\d{2}$/.test(asof) ? new Date(`${asof}T00:00:00Z`) : null;
  const valid = day !== null && !Number.isNaN(day.getTime()) && day.toISOString().slice(0, 10) === asof;
  if (!valid) fail(`data_asof 는 실제 날짜 YYYY-MM-DD(받은 값 ${JSON.stringify(asof)})`);

  // 출처 — 의학 정보 쪽은 비면 오류(설계서 §6-2: 출처는 페이지 하단 출처 목록에 남긴다).
  // 병원소개(about/)·진료안내(guide/)는 병원 자기 정보라 출처를 생략할 수 있다(대표 2026-11-20 "병원소개,진료안내 등에는 굳이 출처가 필요없지 않을까?").
  // 생략하면 출처 구역·citation 이 없다(빈 목록 = 구역 없음). 적으면 아래 검사를 그대로 받는다.
  const rawSources = fm.sources ?? (SOURCE_OPTIONAL.test(path) ? [] : undefined);
  if (rawSources === undefined || (Array.isArray(rawSources) && rawSources.length === 0 && !SOURCE_OPTIONAL.test(path))) fail('출처 없음 — sources 에 {title, url, accessed} 를 하나 이상(병원소개 about/·진료안내 guide/ 만 생략 가능)');
  if (!Array.isArray(rawSources)) fail('sources 는 목록(  - title: … / url: … / accessed: …)');
  const sources = (rawSources as Value[]).map((s, i): Source => {
    if (typeof s !== 'object' || Array.isArray(s)) fail(`sources ${i + 1}번째: {title, url, accessed} 형식이 아니다`);
    const o = s as Record<string, string | boolean>;
    const extra = Object.keys(o).filter((k) => !['title', 'url', 'accessed'].includes(k));
    if (extra.length) fail(`sources ${i + 1}번째: 모르는 키 ${extra.join(', ')}`);
    const title = typeof o.title === 'string' ? o.title.trim() : '';
    if (o.url !== undefined && typeof o.url !== 'string') fail(`sources ${i + 1}번째: 출처 주소는 문자열`);
    const url = typeof o.url === 'string' ? o.url.trim() : '';
    const accessed = typeof o.accessed === 'string' ? o.accessed.trim() : '';
    if (!title) fail(`sources ${i + 1}번째: title 없음`);
    let ok = false;
    try {
      ok = /^https?:\/\//i.test(url) && ['http:', 'https:'].includes(new URL(url).protocol);
    } catch {
      ok = false;
    }
    if (!ok && !(url === '' && title.includes('병원 제공 자료'))) fail(`sources ${i + 1}번째: 출처 주소는 http(s):// 절대 주소(병원 제공 자료만 생략 가능, 받은 값 ${JSON.stringify(url)})`);
    if (!/^\d{4}-\d{2}-\d{2}$/.test(accessed)) fail(`sources ${i + 1}번째: accessed(확인일) 는 YYYY-MM-DD`);
    return { title, url, accessed };
  });

  const rawFaq = fm.faq ?? [];
  if (!Array.isArray(rawFaq)) fail('faq 는 목록(  - q: … / a: …) 또는 []');
  const faq = (rawFaq as Value[]).map((f, i): Faq => {
    const o = (typeof f === 'object' && !Array.isArray(f) ? f : {}) as Record<string, string | boolean>;
    const q = typeof o.q === 'string' ? o.q.trim() : '';
    const a = typeof o.a === 'string' ? o.a.trim() : '';
    if (!q || !a || Object.keys(o).some((k) => k !== 'q' && k !== 'a')) fail(`faq ${i + 1}번째: {q, a} 둘 다 있어야 한다`);
    return { q, a };
  });
  if (faq.length > 0 && kind !== 'clinic') fail(`FAQ(Rank Math FAQ 블록)는 T2 clinic 패턴에만 있다 — kind ${kind} 원고의 faq 는 [] 로`);

  const question = str(fm.question).trim();
  const answer = str(fm.answer).trim();
  if (kind === 'clinic' || kind === 'guide') {
    if (!question) fail(`question 이 없다(kind ${kind} = H1 질문형)`);
    if (!answer) fail(`answer 가 없다(kind ${kind} = 핵심 답변·첫 문단 직답)`);
  } else if (question || answer) {
    fail(`question·answer 는 kind ${kind} 패턴에 자리가 없다(H1 = title) — 지운다`);
  }
  if (len(answer) > 120) warnings.push(`answer 120자 초과(${len(answer)}자) — 핵심 답변은 짧게(설계서 §5)`);

  const seoTitle = str(fm.seo_title).trim();
  const seoDesc = str(fm.seo_description).trim();
  if (len(seoTitle) < 50 || len(seoTitle) > 60) warnings.push(`seo_title ${len(seoTitle)}자 — 50~60자 권장(설계서 §8)`);
  if (len(seoDesc) < 150 || len(seoDesc) > 160) warnings.push(`seo_description ${len(seoDesc)}자 — 150~160자 권장(설계서 §8)`);

  if (fm.local_only !== undefined && typeof fm.local_only !== 'boolean') fail('local_only 는 true 또는 false');
  if (fm.hours_table !== undefined && typeof fm.hours_table !== 'boolean') fail('hours_table 은 true 또는 false');
  if (fm.fees_table !== undefined && typeof fm.fees_table !== 'boolean') fail('fees_table 은 true 또는 false');
  const feesTable = fm.fees_table === true;
  if (feesTable && (kind !== 'info' || fm.hours_table === true)) fail('fees_table 은 info(T4) 원고에만, hours_table 과 함께 쓰지 않는다');
  const hoursTable = fm.hours_table === true || feesTable;
  if (hoursTable && kind !== 'info') fail('hours_table 은 info(T4) 원고에만 쓴다');

  const sections = parseBody(m[2] ?? '', frontLines + 3);
  for (const name of Object.keys(sections)) {
    if (!KIND_SECTIONS[kind].includes(name)) fail(`구역 "## ${name}" 은 kind ${kind} 패턴에 없다(받는 구역: ${KIND_SECTIONS[kind].join(' · ')})`);
  }
  if (hoursTable && '표' in sections) fail('hours_table: true 면 "## 표" 를 쓰지 않는다 — 표 자리는 진료시간 설정 표 블록(같은 시간을 원고에 두 벌로 두지 않는다)');
  for (const name of REQUIRED_SECTIONS[kind]) {
    if (hoursTable && name === '표') continue;
    if (!(name in sections) || sections[name].length === 0) fail(`구역 "## ${name}" 이 없다(kind ${kind} 패턴의 고정 구역)`);
  }
  if (kind === 'entity' && '의료진 안내' in sections && Object.keys(sections).length !== 1) fail('의료진 안내는 병원·원장 구역과 섞지 않는다');
  let photo: PageSource['photo'];
  if (fm.photo !== undefined) {
    if (kind !== 'entity' || !('이력' in sections) || '의료진 안내' in sections || '병원 정보' in sections || '병원 소개' in sections) fail('photo 는 entity 원장 원고에만 쓴다');
    const p = fm.photo;
    if (typeof p !== 'object' || Array.isArray(p) || Object.keys(p).some((k) => !['src', 'alt'].includes(k))) fail('photo 는 {src, alt} 맵');
    const obj = p as Record<string, string | boolean>;
    const src = str(obj.src).trim();
    const alt = str(obj.alt).trim();
    if (!/^assets\/img\/[A-Za-z0-9_./-]+$/.test(src) || src.split('/').includes('..')) fail('photo.src 는 테마 assets/img 안 상대 경로');
    if (!alt) fail('photo.alt 가 없다');
    // 사진 파일만(Codex 교차 검증 P2 2026-11-20): 확장자 + 파일 머리 서명이 그 형식과 맞아야 한다(이름만 바꾼 글자 파일 거부).
    const ext = /\.(webp|png|jpe?g|avif)$/i.exec(src)?.[1].toLowerCase();
    if (!ext) fail(`photo.src 는 사진 파일(.webp·.png·.jpg·.jpeg·.avif)만: ${src}`);
    let head: Buffer = Buffer.alloc(0);
    try {
      const root = realpathSync(THEME_ROOT);
      const file = realpathSync(resolve(root, src));
      const rel = relative(root, file);
      if (rel.startsWith('..') || isAbsolute(rel) || !statSync(file).isFile()) fail('photo.src 파일은 테마 안에 있어야 한다');
      head = readFileSync(file).subarray(0, 16);
    } catch {
      fail(`photo.src 파일 없음 또는 테마 밖 경로: ${src}`);
    }
    const ascii = (from: number, to: number) => head.subarray(from, to).toString('latin1');
    const signature: Record<string, boolean> = {
      webp: ascii(0, 4) === 'RIFF' && ascii(8, 12) === 'WEBP',
      png: head.subarray(0, 8).equals(Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a])),
      jpg: head[0] === 0xff && head[1] === 0xd8 && head[2] === 0xff,
      jpeg: head[0] === 0xff && head[1] === 0xd8 && head[2] === 0xff,
      avif: ascii(4, 8) === 'ftyp' && ['avif', 'avis'].includes(ascii(8, 12)),
    };
    if (!signature[ext as string]) fail(`photo.src 파일 내용이 .${ext} 사진 형식이 아니다: ${src}`);
    photo = { src, alt };
  }
  if ('관련' in sections) warnings.push('"## 관련" 은 본문에 넣지 않는다 — 템플릿이 같은 허브의 게시된 하위 페이지로 그린다(Task 7 수정 3)');

  // 의료광고 금지 표현(설계서 §6A — 정본 kplant-core/config/ad-rules.json). 머리말 주석 줄(# …)은 화면에 안 나가므로 뺀다.
  const shown = text
    .split('\n')
    .filter((l) => !/^\s*#\s/.test(l))
    .join('\n');
  const ad = adHits(shown);
  if (ad.length > 0) {
    const line = shown.slice(0, [...shown].slice(0, ad[0].index).join('').length).split('\n').length;
    fail(`의료광고 금지 표현: ${ad[0].match} (줄 ${line} — ${ad[0].rule})`);
  }
  if (kind === 'clinic') {
    const flat: Record<string, string> = {};
    for (const [name, bs] of Object.entries(sections)) flat[name] = bs.map((b) => JSON.stringify(b)).join('');
    const side = (sections[SIDE_EFFECT_HEADING] ?? []).map((b) => (b.type === 'list' ? b.items.join('') : b.type === 'p' || b.type === 'h3' ? b.text : '')).join('');
    const problems = checkT2Source({ sections: { [SIDE_EFFECT_HEADING]: side } });
    if (problems.length > 0) fail(problems[0]);
  }

  const leaked = leakHits(text);
  if (leaked.length > 0) fail(`금지 문자열 ${leaked[0]} 이 있다(다른 병원 이름·값 — Global Constraints 검증 0건)`);
  for (const [label, re] of FORBIDDEN) {
    if (re.test(text)) fail(`금지 문자열 ${label} 이 있다(Global Constraints — 검증 0건)`);
  }

  return {
    src: {
      path,
      title: str(fm.title).trim(),
      kind,
      question,
      answer,
      data_asof: asof,
      sources,
      faq,
      seo_title: seoTitle,
      seo_description: seoDesc,
      local_only: fm.local_only === true,
      hours_table: hoursTable && !feesTable,
      fees_table: feesTable,
      ...(photo ? { photo } : {}),
      sections,
    },
    warnings,
  };
}

/** content/pages 의 원고 전부(이름순). only = 그 path 하나만. 읽기·형식 오류는 그대로 던진다. */
export function loadSources(dir: string, only?: string): { file: string; src: PageSource; warnings: string[] }[] {
  const files = readdirSync(dir)
    .filter((f) => f.endsWith('.md'))
    .sort();
  const out = files.map((file) => ({ file, ...parseSource(readFileSync(join(dir, file), 'utf8'), file) }));
  const seen = new Map<string, string>();
  for (const s of out) {
    const dup = seen.get(s.src.path);
    if (dup) throw new SourceError(`같은 path ${s.src.path} 원고가 둘: ${dup} · ${s.file}`);
    seen.set(s.src.path, s.file);
  }
  return only === undefined ? out : out.filter((s) => s.src.path === only);
}

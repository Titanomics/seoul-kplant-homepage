/**
 * 원고 → 블록 마크업(Task 13). 테마 PHP 패턴 함수와 글자 하나까지 같은 출력(기준 파일 비교 — tests/parity.test.ts + kplant-core/tests/seed-render.test.php):
 *   clinic → kplant_t2_markup(inc/t2-markup.php)        패턴 kplant/clinic-detail(T2)
 *   guide  → kplant_t3_markup(inc/page-markup.php)      패턴 kplant/guide-question(T3)
 *   info   → kplant_t4_markup                            패턴 kplant/info-table-page(T4)
 *   entity → kplant_t5_clinic_markup | kplant_t5_doctor_markup   패턴 kplant/entity-clinic·entity-doctor(T5)
 * 블록 순서 = 패턴 순서(원고 구역 순서와 무관). 바깥 그룹 잠금 = templateLock "contentOnly" + lock{move, remove}(Task 8 — 직원은 글자만).
 * 본문 블록은 정적 블록 + kplant/review-badge(검토 배지 — 원장 승인 때만 그려짐) + rank-math/faq-block 뿐(새 서버 렌더 블록 없음 — Task 6 규칙).
 * 관련·예약·전화·출처·이전/다음·T4 기준일은 템플릿이 그린다 — 본문에 넣지 않는다.
 */
import { SourceError, type Block, type PageSource } from './source';

/** PHP esc_html(ENT_QUOTES, 이미 있는 문자 참조는 다시 바꾸지 않음)과 같은 결과(일반 글자). */
export function escHtml(text: string): string {
  return text
    .replace(/&(?!(?:[A-Za-z][A-Za-z0-9]*|#[0-9]+|#[xX][0-9A-Fa-f]+);)/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#039;');
}

/** PHP serialize_block_attributes(코어 blocks.php)와 같은 직렬화(JSON_UNESCAPED_SLASHES|UNICODE + -- < > & \" 이스케이프). */
export function serializeBlockAttributes(attrs: unknown): string {
  return JSON.stringify(attrs)
    .replace(/\u2028/g, '\\u2028')
    .replace(/\u2029/g, '\\u2029')
    .replace(/--/g, '\\u002d\\u002d')
    .replace(/</g, '\\u003c')
    .replace(/>/g, '\\u003e')
    .replace(/&/g, '\\u0026')
    .replace(/\\"/g, '\\u0022');
}

// ── Kplant_Markup(inc/page-markup.php)과 같은 조각 ────────────────────────────────────────────────

const p = (text: string, cls = ''): string =>
  cls === ''
    ? `<!-- wp:paragraph -->\n<p>${escHtml(text)}</p>\n<!-- /wp:paragraph -->`
    : `<!-- wp:paragraph {"className":"${cls}"} -->\n<p class="${cls}">${escHtml(text)}</p>\n<!-- /wp:paragraph -->`;

const h = (level: number, text: string, cls = ''): string => {
  const attrs: Record<string, unknown> = {};
  if (level !== 2) attrs.level = level;
  if (cls !== '') attrs.className = cls;
  const json = Object.keys(attrs).length ? ` ${JSON.stringify(attrs)}` : '';
  return `<!-- wp:heading${json} -->\n<h${level} class="wp-block-heading${cls === '' ? '' : ` ${cls}`}">${escHtml(text)}</h${level}>\n<!-- /wp:heading -->`;
};

const ul = (items: string[], ordered = false): string => {
  const tag = ordered ? 'ol' : 'ul';
  let out = `<!-- wp:list${ordered ? ' {"ordered":true}' : ''} -->\n<${tag} class="wp-block-list">`;
  for (const item of items) out += `<!-- wp:list-item -->\n<li>${escHtml(item)}</li>\n<!-- /wp:list-item -->`;
  return `${out}</${tag}>\n<!-- /wp:list -->`;
};

const table = (head: string[], rows: string[][], caption = '', wide = false, rowHead = false): string => {
  const cls = `kplant-table${wide ? ' kplant-table--wide' : ''}`;
  let out = `<!-- wp:table {"hasFixedLayout":false,"className":"${cls}"} -->\n<figure class="wp-block-table ${cls}"><table>`;
  if (head.length) out += `<thead><tr>${head.map((t) => `<th>${escHtml(t)}</th>`).join('')}</tr></thead>`;
  out += '<tbody>';
  for (const row of rows) {
    out += `<tr>${row.map((t, i) => (rowHead && i === 0 ? `<th scope="row">${escHtml(t)}</th>` : `<td>${escHtml(t)}</td>`)).join('')}</tr>`;
  }
  out += '</tbody></table>';
  if (caption !== '') out += `<figcaption class="wp-element-caption">${escHtml(caption)}</figcaption>`;
  return `${out}</figure>\n<!-- /wp:table -->`;
};

const section = (slug: string, inner: string, extra = ''): string => {
  const cls = `kplant-sec kplant-sec-${slug} ${extra}`.trim();
  return `<!-- wp:group {"tagName":"section","className":"${cls}","layout":{"type":"default"}} -->\n<section class="wp-block-group ${cls}">${inner}</section>\n<!-- /wp:group -->`;
};

const locked = (cls: string, parts: string[]): string =>
  `<!-- wp:group {"tagName":"div","templateLock":"contentOnly","lock":{"move":true,"remove":true},"className":"${cls}","layout":{"type":"constrained"}} -->\n<div class="wp-block-group ${cls}">` +
  `${parts.filter((s) => s !== '').join('\n\n')}</div>\n<!-- /wp:group -->`;

const facts = (rows: [string, string][]): string => table([], rows, '', false, true);

const group = (cls: string, inner: string): string =>
  `<!-- wp:group {"tagName":"div","className":"${cls}","layout":{"type":"default"}} -->\n<div class="wp-block-group ${cls}">${inner}</div>\n<!-- /wp:group -->`;

/** 원장 이력 묶음 칸 — 바깥 kplant-history(넓은 화면 2열·좁은 화면 1열, site.css) 안에 묶음마다 h3 + 목록. */
const history = (groups: [string, string[]][]): string =>
  group('kplant-history', groups.map(([title, items]) => group('kplant-history__group', `${h(3, title)}\n\n${ul(items)}`)).join('\n\n'));

const BADGE = '<!-- wp:kplant/review-badge /-->';

// ── 패턴 함수 입력 배열(PHP $c) ────────────────────────────────────────────────────────────────

type Pair = [string, string];
type TableIn = { caption: string; head: string[]; rows: string[][] };

export interface T2Input {
  title: string;
  answer: string[];
  principle: string[];
  process: string[];
  compare: (TableIn & { notes: string[] }) | null;
  audience: { intro: string; groups: Record<string, string[]> } | null;
  sideEffects: string[];
  aftercare: string[];
  info: Pair[];
  faq: Pair[];
}
export interface T3Input {
  title: string;
  answer: string;
  basis: TableIn;
  questions: [string, string[]][];
  urgent: { intro: string; items: string[] };
}
export interface T4Input {
  table?: TableIn;
  /** true = 표 자리에 진료시간 설정 표 블록(kplant/hours-table — 검토 허용 목록 안, 지문 가림). table 은 받지 않는다. */
  hoursTable?: true;
  /** true = 표 자리에 비급여 진료비 설정 표 블록(kplant/fees-table — 관리 화면 값). */
  feesTable?: true;
  notes: string[];
}
export interface T5ClinicInput {
  title: string;
  facts: Pair[];
  intro: string[];
}
export interface T5DoctorInput {
  title: string;
  photo?: { src: string; alt: string };
  career: Pair[];
  /** 이력 표 아래 묶음 칸(`### 묶음` + 목록 — 원장 이력 네 칸, 대표 2026-11-26). 없으면 키를 두지 않는다. */
  history?: [string, string[]][];
  philosophy: string[];
}
export interface T5TeamInput {
  title: string;
  intro: string[];
}

export type MarkupCall =
  | { fn: 'kplant_t2_markup'; input: T2Input }
  | { fn: 'kplant_t3_markup'; input: T3Input }
  | { fn: 'kplant_t4_markup'; input: T4Input }
  | { fn: 'kplant_t5_clinic_markup'; input: T5ClinicInput }
  | { fn: 'kplant_t5_doctor_markup'; input: T5DoctorInput }
  | { fn: 'kplant_t5_team_markup'; input: T5TeamInput };

function t2(c: T2Input): string {
  const h2 = (t: string) => h(2, t);
  const out: string[] = [];
  out.push(h(1, c.title, 'kplant-t2__title'));
  let answer = p('핵심 답변', 'kplant-answer__label');
  for (const s of c.answer) answer += `\n\n${p(s)}`;
  answer += `\n\n${BADGE}`;
  out.push(`<!-- wp:group {"tagName":"div","className":"kplant-answer","layout":{"type":"default"}} -->\n<div class="wp-block-group kplant-answer">${answer}</div>\n<!-- /wp:group -->`);
  out.push(section('principle', `${h2('어떤 치료인가요')}\n\n${c.principle.map((t) => p(t)).join('\n\n')}`));
  out.push(section('process', `${h2('치료 과정')}\n\n${ul(c.process, true)}`));
  if (c.compare) {
    const notes = c.compare.notes.map((n) => `\n\n${p(n, 'kplant-table-note')}`).join('');
    out.push(section('compare', `${h2('한눈에 비교')}\n\n${table(c.compare.head, c.compare.rows, c.compare.caption)}${notes}`));
  }
  if (c.audience) {
    let aud = h2('이런 분께 권합니다') + (c.audience.intro === '' ? '' : `\n\n${p(c.audience.intro)}`);
    for (const [label, items] of Object.entries(c.audience.groups)) aud += `${label === '' ? '' : `\n\n${h(3, label)}`}\n\n${ul(items)}`;
    out.push(section('audience', aud));
  }
  out.push(section('side-effects', `${h2('부작용과 주의사항')}\n\n${c.sideEffects.map((t) => p(t)).join('\n\n')}`));
  if (c.aftercare.length > 0) out.push(section('aftercare', `${h2('치료 후 관리')}\n\n${ul(c.aftercare)}`));
  out.push(section('info', `${h2('진료 정보')}\n\n${table([], c.info, '')}`));
  const questions = c.faq.map(([q, a], i) => ({ id: `faq-${i + 1}`, title: q, content: a, visible: true }));
  let faq: string;
  if (questions.length === 0) faq = '<!-- wp:rank-math/faq-block /-->';
  else {
    const items = questions
      .map((q) => `<div class="rank-math-faq-item"><h3 class="rank-math-question">${escHtml(q.title)}</h3><div class="rank-math-answer">${escHtml(q.content)}</div></div>`)
      .join('');
    faq = `<!-- wp:rank-math/faq-block ${serializeBlockAttributes({ questions })} -->\n<div class="wp-block-rank-math-faq-block">${items}</div>\n<!-- /wp:rank-math/faq-block -->`;
  }
  if (questions.length > 0) out.push(section('faq', `${h2('자주 묻는 질문')}\n\n${faq}`));
  return locked('kplant-t2', [out.join('\n\n')]);
}

function t3(c: T3Input): string {
  const parts = [h(1, c.title, 'kplant-t3__title')];
  parts.push(
    `<!-- wp:group {"tagName":"div","className":"kplant-answer kplant-t3__answer","layout":{"type":"default"}} -->\n<div class="wp-block-group kplant-answer kplant-t3__answer">` +
      `${p(c.answer, 'kplant-t3__lead')}\n\n${BADGE}</div>\n<!-- /wp:group -->`,
  );
  if (c.basis.rows.length) parts.push(section('basis', `${h(2, '한눈에 보는 기준')}\n\n${table(c.basis.head, c.basis.rows, c.basis.caption)}`));
  for (const [q, answers] of c.questions) parts.push(section('question', `${h(2, q)}\n\n${answers.map((a) => p(a)).join('\n\n')}`));
  if (c.urgent.items.length) {
    const intro = c.urgent.intro.trim();
    parts.push(section('urgent', `${h(2, '이럴 땐 바로 병원')}${intro === '' ? '' : `\n\n${p(intro)}`}\n\n${ul(c.urgent.items)}`, 'kplant-urgent'));
  }
  return locked('kplant-t3', parts);
}

const HOURS_TABLE = '<!-- wp:kplant/hours-table /-->';
const FEES_TABLE = '<!-- wp:kplant/fees-table /-->';

function t4(c: T4Input): string {
  const t = c.table ?? { caption: '', head: [], rows: [] };
  const parts = [BADGE, section('table', c.feesTable ? FEES_TABLE : c.hoursTable ? HOURS_TABLE : table(t.head, t.rows, t.caption, true))];
  const notes = c.notes.filter((s) => s.trim() !== '');
  if (notes.length) parts.push(section('notes', `${h(2, '안내·문의')}\n\n${notes.map((n) => p(n, 'kplant-table-note')).join('\n\n')}`));
  return locked('kplant-t4', parts);
}

function t5Clinic(c: T5ClinicInput): string {
  const parts = [h(1, c.title, 'kplant-t5__title'), BADGE, section('facts', `${h(2, '병원 정보')}\n\n${facts(c.facts)}`)];
  if (c.intro.length) parts.push(section('intro', `${h(2, '병원 소개')}\n\n${c.intro.map((t) => p(t)).join('\n\n')}`));
  return locked('kplant-t5 kplant-t5--clinic', parts);
}

function t5Doctor(c: T5DoctorInput): string {
  const parts = [h(1, c.title, 'kplant-t5__title'), BADGE];
  if (c.photo) parts.push(`<!-- wp:image {"sizeSlug":"full","linkDestination":"none","className":"kplant-t5__photo"} -->\n<figure class="wp-block-image size-full kplant-t5__photo"><img src="${escHtml(c.photo.src)}" alt="${escHtml(c.photo.alt)}"/></figure>\n<!-- /wp:image -->`);
  const groups = c.history ?? [];
  parts.push(section('career', `${h(2, '이력')}\n\n${facts(c.career)}${groups.length ? `\n\n${history(groups)}` : ''}`));
  if (c.philosophy.length) parts.push(section('philosophy', `${h(2, '진료 철학')}\n\n${c.philosophy.map((t) => p(t)).join('\n\n')}`));
  return locked('kplant-t5 kplant-t5--doctor', parts);
}

function t5Team(c: T5TeamInput): string {
  return locked('kplant-t5 kplant-t5--team', [h(1, c.title, 'kplant-t5__title'), BADGE, section('intro', `${h(2, '의료진 안내')}\n\n${c.intro.map((t) => p(t)).join('\n\n')}`)]);
}

export function markup(call: MarkupCall): string {
  switch (call.fn) {
    case 'kplant_t2_markup':
      return t2(call.input);
    case 'kplant_t3_markup':
      return t3(call.input);
    case 'kplant_t4_markup':
      return t4(call.input);
    case 'kplant_t5_clinic_markup':
      return t5Clinic(call.input);
    case 'kplant_t5_doctor_markup':
      return t5Doctor(call.input);
    case 'kplant_t5_team_markup':
      return t5Team(call.input);
  }
}

// ── 원고 구역 → 입력 배열 ──────────────────────────────────────────────────────────────────────

function shape(src: PageSource, name: string, msg: string): never {
  throw new SourceError(`${src.path}: 구역 "## ${name}" — ${msg}`);
}

const blocks = (src: PageSource, name: string): Block[] => src.sections[name] ?? [];

function paragraphs(src: PageSource, name: string): string[] {
  return blocks(src, name).map((b) => (b.type === 'p' ? b.text : shape(src, name, '문단만 쓴다')));
}

function oneList(src: PageSource, name: string): string[] {
  const bs = blocks(src, name);
  if (bs.length !== 1 || bs[0].type !== 'list') shape(src, name, '목록(- 또는 1.) 하나만 쓴다');
  return (bs[0] as Extract<Block, { type: 'list' }>).items;
}

/** `- 항목: 값` 목록 → 2열 표 줄. */
function pairs(src: PageSource, name: string): Pair[] {
  return oneList(src, name).map((item) => {
    const m = /^(.+?)\s*[:：]\s*(.+)$/.exec(item);
    if (!m) shape(src, name, `"항목: 값" 형식이 아니다 — ${JSON.stringify(item)}`);
    return [m![1].trim(), m![2].trim()] as Pair;
  });
}

/**
 * 원장 "## 이력" = `- 항목: 값` 목록 하나(이력 표 — 앞 3줄은 의료진 카드 요약) → [`### 묶음` + 목록]…(이력 네 칸, 대표 2026-11-26).
 * 묶음 이름이 겹치거나 목록이 비면 오류.
 */
function career(src: PageSource): { career: Pair[]; history: [string, string[]][] } {
  const name = '이력';
  const bs = blocks(src, name);
  if (bs.length === 0 || bs[0].type !== 'list') shape(src, name, '먼저 "- 항목: 값" 목록 하나, 그다음 "### 묶음" + 목록 반복');
  const rows = (bs[0] as Extract<Block, { type: 'list' }>).items.map((item) => {
    const m = /^(.+?)\s*[:：]\s*(.+)$/.exec(item);
    if (!m) shape(src, name, `"항목: 값" 형식이 아니다 — ${JSON.stringify(item)}`);
    return [m![1].trim(), m![2].trim()] as Pair;
  });
  const rest = bs.slice(1);
  if (rest.length % 2 !== 0) shape(src, name, '"### 묶음" 다음에는 목록 하나');
  const groups: [string, string[]][] = [];
  for (let i = 0; i < rest.length; i += 2) {
    const [label, list] = [rest[i], rest[i + 1]];
    if (label.type !== 'h3' || list.type !== 'list') shape(src, name, '"### 묶음" 다음에는 목록 하나');
    const title = (label as { text: string }).text;
    if (groups.some(([t]) => t === title)) shape(src, name, `묶음 "${title}" 이 두 번 있다`);
    groups.push([title, (list as { items: string[] }).items]);
  }
  return { career: rows, history: groups };
}

/** [설명 문단] → 표 → [안내 문단…]. */
function tableSection(src: PageSource, name: string, allowNotes: boolean): TableIn & { notes: string[] } {
  const bs = blocks(src, name);
  const at = bs.findIndex((b) => b.type === 'table');
  if (at < 0 || bs.filter((b) => b.type === 'table').length !== 1) shape(src, name, '표 하나가 있어야 한다');
  const before = bs.slice(0, at);
  const after = bs.slice(at + 1);
  if (before.length > 1 || before.some((b) => b.type !== 'p')) shape(src, name, '표 앞에는 설명 문단 하나까지');
  if (after.some((b) => b.type !== 'p')) shape(src, name, '표 뒤에는 안내 문단만');
  if (!allowNotes && after.length) shape(src, name, '표 뒤 문단은 이 패턴에 자리가 없다');
  const t = bs[at] as Extract<Block, { type: 'table' }>;
  return {
    caption: before.length ? (before[0] as { text: string }).text : '',
    head: t.head,
    rows: t.rows,
    notes: after.map((b) => (b as { text: string }).text),
  };
}

/** 문단·목록을 줄 목록으로(부작용·치료 후 관리 — 문단과 목록을 섞어 써도 된다). */
function lines(src: PageSource, name: string): string[] {
  const out: string[] = [];
  for (const b of blocks(src, name)) {
    if (b.type === 'p') out.push(b.text);
    else if (b.type === 'list') out.push(...b.items);
    else shape(src, name, '문단과 목록만');
  }
  if (out.length === 0) shape(src, name, '내용이 비었다');
  return out;
}

function audience(src: PageSource): NonNullable<T2Input['audience']> {
  const name = '이런 분께';
  const bs = [...blocks(src, name)];
  const intro = bs[0]?.type === 'p' ? (bs.shift() as { text: string }).text : '';
  const groups: Record<string, string[]> = {};
  if (bs.length === 1 && bs[0].type === 'list') groups[''] = bs[0].items;
  else {
    if (bs.length === 0 || bs.length % 2 !== 0) shape(src, name, '[안내 문단] 다음 목록 하나, 또는 "### 묶음" + 목록 반복');
    for (let i = 0; i < bs.length; i += 2) {
      const [label, list] = [bs[i], bs[i + 1]];
      if (label.type !== 'h3' || list.type !== 'list') shape(src, name, '"### 묶음" 다음에는 목록');
      if ((label as { text: string }).text in groups) shape(src, name, `묶음 "${(label as { text: string }).text}" 이 두 번 있다`);
      groups[(label as { text: string }).text] = (list as { items: string[] }).items;
    }
  }
  return { intro, groups };
}

function questions(src: PageSource): [string, string[]][] {
  const name = '하위 질문';
  const out: [string, string[]][] = [];
  for (const b of blocks(src, name)) {
    if (b.type === 'h3') out.push([b.text, []]);
    else if (b.type === 'p' && out.length) out[out.length - 1][1].push(b.text);
    else shape(src, name, '"### 질문" 다음에 답 문단');
  }
  if (out.some(([, a]) => a.length === 0)) shape(src, name, '답 문단이 없는 질문이 있다');
  return out;
}

/** 원고 → 테마 패턴 함수 이름 + 입력 배열(PHP 와 같은 모양). 구역 모양이 틀리면 SourceError. */
export function toMarkupInput(src: PageSource, themeUrl?: string): MarkupCall {
  switch (src.kind) {
    case 'clinic':
      return {
        fn: 'kplant_t2_markup',
        input: {
          title: src.question,
          answer: [src.answer],
          principle: paragraphs(src, '원리'),
          process: oneList(src, '과정'),
          compare: '비교' in src.sections ? tableSection(src, '비교', true) : null,
          audience: '이런 분께' in src.sections ? audience(src) : null,
          sideEffects: lines(src, '부작용과 주의사항'),
          aftercare: '치료 후 관리' in src.sections ? lines(src, '치료 후 관리') : [],
          info: pairs(src, '정보표'),
          faq: src.faq.map((f) => [f.q, f.a] as Pair),
        },
      };
    case 'guide': {
      const basis = '근거' in src.sections ? tableSection(src, '근거', false) : { caption: '', head: [], rows: [], notes: [] };
      const urgentBlocks = [...blocks(src, '이럴 땐 바로 병원')];
      const intro = urgentBlocks[0]?.type === 'p' ? (urgentBlocks.shift() as { text: string }).text : '';
      if (urgentBlocks.length > 1 || (urgentBlocks.length === 1 && urgentBlocks[0].type !== 'list')) shape(src, '이럴 땐 바로 병원', '[안내 문단] 다음 목록 하나');
      return {
        fn: 'kplant_t3_markup',
        input: {
          title: src.question,
          answer: src.answer,
          basis: { caption: basis.caption, head: basis.head, rows: basis.rows },
          questions: questions(src),
          urgent: { intro, items: urgentBlocks.length ? (urgentBlocks[0] as { items: string[] }).items : [] },
        },
      };
    }
    case 'info': {
      if (src.fees_table) return { fn: 'kplant_t4_markup', input: { feesTable: true, notes: paragraphs(src, '주석') } };
      if (src.hours_table) return { fn: 'kplant_t4_markup', input: { hoursTable: true, notes: paragraphs(src, '주석') } };
      const t = tableSection(src, '표', false);
      return { fn: 'kplant_t4_markup', input: { table: { caption: t.caption, head: t.head, rows: t.rows }, notes: paragraphs(src, '주석') } };
    }
    case 'entity': {
      if ('의료진 안내' in src.sections) {
        if (Object.keys(src.sections).length !== 1 || src.photo) throw new SourceError(`${src.path}: 의료진 안내는 병원·원장 구역과 섞지 않는다`);
        const intro = paragraphs(src, '의료진 안내');
        if (!intro.length) throw new SourceError(`${src.path}: 의료진 안내 문단이 없다`);
        return { fn: 'kplant_t5_team_markup', input: { title: src.title, intro } };
      }
      const doctor = '이력' in src.sections || '진료 철학' in src.sections;
      if (doctor && ('병원 정보' in src.sections || '병원 소개' in src.sections)) {
        throw new SourceError(`${src.path}: entity 원고에 병원(병원 정보·병원 소개)과 원장(이력·진료 철학) 구역을 섞지 않는다`);
      }
      if (doctor) {
        if (!('이력' in src.sections)) throw new SourceError(`${src.path}: 원장 페이지에는 "## 이력" 이 있어야 한다`);
        if (src.photo && (!themeUrl || !/^https?:\/\//.test(themeUrl))) throw new SourceError(`${src.path}: photo 렌더에는 대상 테마 절대 주소가 필요하다`);
        const photo = src.photo ? { ...src.photo, src: `${themeUrl!.replace(/\/$/, '')}/${src.photo.src}` } : undefined;
        const c = career(src);
        return {
          fn: 'kplant_t5_doctor_markup',
          input: { title: src.title, ...(photo ? { photo } : {}), career: c.career, ...(c.history.length ? { history: c.history } : {}), philosophy: paragraphs(src, '진료 철학') },
        };
      }
      if (!('병원 정보' in src.sections)) throw new SourceError(`${src.path}: entity 원고에는 "## 병원 정보"(병원) 또는 "## 이력"(원장)이 있어야 한다`);
      return { fn: 'kplant_t5_clinic_markup', input: { title: src.title, facts: pairs(src, '병원 정보'), intro: paragraphs(src, '병원 소개') } };
    }
  }
}

/** 원고 → 페이지 본문(블록 마크업). */
export function renderPage(src: PageSource, themeUrl?: string): string {
  return markup(toMarkupInput(src, themeUrl));
}

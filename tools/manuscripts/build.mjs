/**
 * `node tools/manuscripts/build.mjs` — 원고 자료(clinic-data.mjs + 이 파일의 사실 쪽)를 content/pages/*.md 로 쓴다.
 * 원고의 정본은 자료 파일이다(md 를 손으로 고치지 않는다 — 고칠 때는 자료를 고치고 다시 만든다).
 * 쓴 뒤에는 `pnpm test`(tools/seed-pages 의 parseSource 가 실제 원고 전부를 읽어 의료광고 금지 표현·부작용 구역을 검사한다).
 */
import { mkdirSync, readFileSync, readdirSync, rmSync, writeFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { CLINIC, GUIDES } from './clinic-data.mjs';

const ROOT = fileURLToPath(new URL('../../', import.meta.url));
const OUT = `${ROOT}content/pages/`;
const ASOF = '2026-12-02';
const SITE = 'https://seoulkplant.kr/sub/';
const NAME = '서울케이플란트치과';
const TAIL = `인천 계양구 작전동 ${NAME}`;
const PHONE = '032-542-2879';

const yamlStr = (s) => (/[:#\[\]{}&*!|>'"%@`,]|^\s|\s$|^-/.test(s) ? JSON.stringify(s) : s);
const fileName = (path) => `${path.split('/').join('__')}.md`;
const cut = (s, n) => ([...s].length <= n ? s : `${[...s].slice(0, n - 1).join('')}…`);

function front(o) {
  const lines = ['---', `path: ${o.path}`, `title: ${yamlStr(o.title)}`, `kind: ${o.kind}`];
  if (o.photo) lines.push(`photo: {src: ${o.photo.src}, alt: ${o.photo.alt}}`);
  if (o.question) lines.push(`question: ${yamlStr(o.question)}`, `answer: ${yamlStr(o.answer)}`);
  lines.push(`data_asof: ${ASOF}`);
  if (o.hoursTable) lines.push('hours_table: true');
  if (o.feesTable) lines.push('fees_table: true');
  if (o.sources?.length) {
    lines.push('sources:');
    for (const s of o.sources) lines.push(`  - title: ${yamlStr(s.title)}`, `    url: ${s.url}`, `    accessed: ${ASOF}`);
  } else lines.push('sources: []');
  if (o.faq?.length) {
    lines.push('faq:');
    for (const [q, a] of o.faq) lines.push(`  - q: ${yamlStr(q)}`, `    a: ${yamlStr(a)}`);
  } else lines.push('faq: []');
  lines.push(`seo_title: ${yamlStr(o.seoTitle)}`, `seo_description: ${yamlStr(o.seoDescription)}`);
  for (const n of o.notes ?? []) lines.push(`# ${n}`);
  lines.push('---', '');
  return lines.join('\n');
}
const table = (head, rows) => [`| ${head.join(' | ')} |`, `| ${head.map(() => '---').join(' | ')} |`, ...rows.map((r) => `| ${r.join(' | ')} |`)].join('\n');
const ul = (items) => items.map((i) => `- ${i}`).join('\n');
const ol = (items) => items.map((i, k) => `${k + 1}. ${i}`).join('\n');

const pages = [];

// ── 진료 상세(T2)
for (const c of CLINIC) {
  const info = c.info.map(([k, v]) => (k === '건강보험' && c.path !== 'kids/prevention' ? [k, '진찰 뒤 안내'] : [k, v]));
  let body = `## 원리\n\n${c.principle.join('\n\n')}\n\n## 과정\n\n${ol(c.process)}\n\n`;
  if (c.compare) body += `## 비교\n\n${c.compare.caption}\n\n${table(c.compare.head, c.compare.rows)}\n\n${c.compare.notes.join('\n\n')}${c.compare.notes.length ? '\n\n' : ''}`;
  if (c.audience) body += `## 이런 분께\n\n${ul(c.audience)}\n\n`;
  body += `## 부작용과 주의사항\n\n${c.side.join('\n\n')}\n\n`;
  if (c.care?.length) body += `## 치료 후 관리\n\n${ul(c.care)}\n\n`;
  body += `## 정보표\n\n${ul(info.map(([k, v]) => `${k}: ${v}`))}\n`;
  pages.push({
    file: fileName(c.path),
    text:
      front({
        path: c.path, title: c.title, kind: 'clinic', question: c.question, answer: c.answer, faq: c.faq,
        sources: [{ title: `${NAME} 기존 홈페이지 — ${c.title}`, url: SITE + c.legacy }],
        seoTitle: cut(`${c.title} — ${c.question} | ${TAIL}`, 60),
        seoDescription: cut(`${c.answer} ${c.principle[0]} ${TAIL}의 ${c.title} 안내입니다.`, 160),
        notes: [
          `초안 — 원장 승인 전에는 공개되지 않는다. 검토 담당: ${c.reviewer}(편집기 "의학 정보" 패널의 검토자는 승인한 원장으로 자동 기록).`,
          '사실의 원천: 기존 홈페이지 해당 쪽(2026-12-02 실측)과 병원 원고. 홍보 문장은 옮기지 않았다.',
          ...(c.review ? [`원장 검토 필요: ${c.review}`] : []),
          '건강보험 적용 여부는 자료에 없어 "진찰 뒤 안내"로 적었다(확인되면 정보표를 고친다).',
        ],
      }) + body,
  });
}

// ── 가이드(T3)
for (const g of GUIDES) {
  let body = `## 근거\n\n${g.basisCaption}\n\n${table(g.basisHead, g.basis)}\n\n`;
  if (g.questions.length) body += `## 하위 질문\n\n${g.questions.map(([q, a]) => `### ${q}\n\n${a.join('\n\n')}`).join('\n\n')}\n\n`;
  body += `## 이럴 땐 바로 병원\n\n${ul(g.urgent)}\n`;
  pages.push({
    file: fileName(g.path),
    text:
      front({
        path: g.path, title: g.title, kind: 'guide', question: g.question, answer: g.answer, faq: [],
        sources: [{ title: `${NAME} 기존 홈페이지 — 소아진료`, url: SITE + g.legacy }],
        seoTitle: cut(`${g.title} — ${g.question} | ${TAIL}`, 60),
        seoDescription: cut(`${g.answer} ${TAIL}의 소아진료 안내입니다. 전화 ${PHONE}.`, 160),
        notes: ['초안 — 원장 승인 전에는 공개되지 않는다.', '사실의 원천: 기존 홈페이지 소아진료 쪽(2026-12-02 실측)과 병원 원고 5-6.'],
      }) + body,
  });
}

// ── 사실 쪽(병원소개·진료안내) — 출처: 기존 홈페이지·병원 원고·대표 답 2026-12-02
const DOCTORS = [
  {
    slug: 'kang-insik', name: '강인식', role: '대표원장', specialty: '통합치의학과 전문의', edu: '연세대학교 치과대학 영상치의학 박사 과정수료',
    groups: [
      ['학회', ['대한구강악안면임플란트학회 정회원', '미국 임플란트학회 정회원', '대한영상치의학회 정회원', '대한치과보철학회 정회원']],
      ['자문', ['오스템 임플란트 자문위원', '메가젠 임플란트 자문위원']],
      ['경력', ['전) 강남고운미소치과 대표원장']],
    ],
  },
  {
    slug: 'son-jihyun', name: '손지현', role: '원장', specialty: '치과보존과 전문의', edu: '서울대학교 치과대학 치과보존학 박사과정 수료',
    groups: [
      ['경력', ['서울대학교 치과병원 인턴', '서울대학교 치과병원 치과보존과 레지던트']],
      ['수상', ['서울특별시 치과의사회 회장상 수상', '대한치과근관치료학회 Excellence award']],
    ],
  },
  {
    slug: 'kim-hyerin', name: '김혜린', role: '원장', specialty: '치과교정과 전문의', edu: '경희대학교 치의학대학원 석사과정 졸업',
    groups: [
      ['경력', ['강동경희대학교 치과병원 인턴', '강동경희대학교 치과병원 치과교정과 전공의 수료', '경희대학교 치과병원 바이오급속교정클리닉 명예 인스트럭터/자문의', '전) 서울바른치과교정과치과 부원장', '전) 서울숙면치과 교정원장']],
      ['학회', ['대한치과교정학회 정회원', '미국치과교정학회(AAO) 국제회원, WFO 회원', '턱관절장애 교육 연구회 수료']],
      ['수상·인증', ['2022 대한치과교정학회 포스터 최우수상', '대한치과교정학회 인증의', '인비절라인(invisalign) 인증의']],
    ],
  },
];
const PARKING = '건물 뒤 카리스호텔 주차장(인천 계양구 계양대로 28)을 이용하실 수 있으며, 병원 이용 시간만큼 주차를 지원합니다.';
const ADDRESS = '인천광역시 계양구 계양대로 32, 2~3층';

pages.push({
  file: 'about.md',
  text:
    front({
      path: 'about', title: '병원소개', kind: 'entity',
      seoTitle: cut(`${NAME} 소개 — 통합치의학과·치과보존과·치과교정과 전문의 진료 | 인천 계양구 작전동`, 60),
      seoDescription: cut(`${NAME}는 ${ADDRESS}에 있는 치과입니다. 통합치의학과·치과보존과·치과교정과 전문의가 함께 진료하며, 2층 임플란트센터·통합진료센터와 3층 치아교정센터를 운영합니다. 전화 ${PHONE}.`, 160),
      notes: ['출처: 기존 홈페이지 진료 철학(https://seoulkplant.kr/sub/introduce.php)·바닥글, 대표 답 2026-12-02(대표자 강인식·주차).'],
    }) +
    `## 병원 정보\n\n${ul([`상호: ${NAME}의원`, '대표원장: 강인식', '진료과목: 치과', `전화: ${PHONE}`, `주소: ${ADDRESS}`, '층별 안내: 2층 임플란트센터·통합진료센터 / 3층 치아교정센터', `주차: ${PARKING}`])}\n\n## 병원 소개\n\n내 가족의 치료를 믿고 맡길 수 있는 치과가 되겠습니다.\n\n${NAME}는 통합치의학과·치과보존과·치과교정과 전문의가 함께 진료합니다.\n\n소아·청소년부터 어르신까지, 작전동·효성동·계산동 주민의 온 가족 치아 건강을 살피는 가족치과를 목표로 합니다.\n\n과잉 없는 정직한 진료, 책임감 있고 꼼꼼한 진료를 중요하게 생각합니다.\n`,
});
pages.push({
  file: 'about__doctors.md',
  text:
    front({
      path: 'about/doctors', title: '의료진 소개', kind: 'entity',
      seoTitle: cut(`의료진 소개 — 강인식 대표원장·손지현 원장·김혜린 원장 | ${TAIL}`, 60),
      seoDescription: cut(`${NAME} 의료진을 소개합니다. 강인식 대표원장(통합치의학과 전문의), 손지현 원장(치과보존과 전문의), 김혜린 원장(치과교정과 전문의)이 진료합니다. ${ADDRESS}. 전화 ${PHONE}.`, 160),
      notes: ['원장 카드는 템플릿(doctor-cards)이 게시된 원장 쪽에서 메뉴 순서대로 그린다(강인식 10 → 손지현 20 → 김혜린 30).', '김한영 원장은 지금 진료하지 않아 뺐다(대표 답 2026-12-02).'],
    }) +
    `## 의료진 안내\n\n${NAME}는 강인식 대표원장(통합치의학과 전문의), 손지현 원장(치과보존과 전문의), 김혜린 원장(치과교정과 전문의)이 진료합니다.\n\n진단 단계부터 과목이 다른 전문의가 함께 치료 방향을 의논합니다.\n`,
});
for (const d of DOCTORS) {
  pages.push({
    file: `about__doctors__${d.slug}.md`,
    text:
      front({
        path: `about/doctors/${d.slug}`, title: `${d.name} ${d.role}`, kind: 'entity',
        photo: { src: `assets/img/doctors/${d.slug}.webp`, alt: `${d.name} ${d.role}` },
        sources: [{ title: `${NAME} 기존 홈페이지 — 의료진 소개(이력 출처)`, url: `${SITE}doctors.php` }],
        seoTitle: cut(`${d.name} ${d.role} — ${d.specialty} 이력 | ${TAIL}`, 60),
        seoDescription: cut(`${NAME} ${d.name} ${d.role}을 소개합니다. ${d.specialty}, ${d.edu}. 학회·경력 등 이력은 기존 홈페이지 의료진 소개에 적힌 그대로 옮겼습니다. ${ADDRESS}. 전화 ${PHONE}.`, 160),
        notes: ['이력(학회·수상·자문·인증 포함)은 기존 홈페이지 의료진 소개(https://seoulkplant.kr/sub/doctors.php, 2026-12-02)와 병원 원고 4에 적힌 표기 그대로다(대표 결정 2026-12-02 — 수상·자문위원·인증의 표기 넣는다).'],
      }) +
      `## 이력\n\n${ul([`직함: ${d.role}`, `전문의: ${d.specialty}`, `학력: ${d.edu}`])}\n\n${d.groups.map(([g, items]) => `### ${g}\n\n${ul(items)}`).join('\n\n')}\n`,
  });
}
const EQUIP = [
  ['저선량 3D CT', '턱뼈와 치아를 3차원 영상으로 촬영하는 진단 장비'],
  ['구강스캐너', '입안을 3차원으로 스캔해 본을 뜨는 장비'],
  ['UV 임플란트 액티베이터', '식립 전 임플란트 표면에 자외선을 쬐는 장비'],
  ['3D 프린터', 'CT·구강스캔 자료로 임플란트 가이드와 기공물을 원내에서 만드는 장비'],
  ['전동 마취 주입기', '마취액을 넣는 속도와 압력을 기계가 조절하는 장비'],
  ['핸드피스 전용 소독기', '핸드피스 안팎을 134℃ 고온 스팀으로 소독하는 장비'],
  ['novacare 소독수 장치', '진료용 물을 전기분해해 차아염소산수(HOCl) 소독수로 공급하는 장치'],
  ['고온고압·플라즈마 멸균기', '진료 도구와 기구를 멸균하는 장비'],
];
pages.push({
  file: 'about__equipment.md',
  text:
    front({
      path: 'about/equipment', title: '장비·감염관리', kind: 'info',
      seoTitle: cut(`장비·감염관리 — 3D CT·구강스캐너·멸균 장비 안내 | ${TAIL}`, 60),
      seoDescription: cut(`${NAME}가 쓰는 진단 장비와 감염관리 장비를 안내합니다. 저선량 3D CT, 구강스캐너, 3D 프린터, 핸드피스 전용 소독기, 소독수 장치, 고온고압·플라즈마 멸균기의 쓰임을 표로 정리했습니다.`, 160),
      notes: ['출처: 기존 홈페이지 장비소개(https://seoulkplant.kr/sub/device.php)와 병원 원고 7. 이름·용도만 옮겼다(효능·비교 문구 없음). "무통마취기"는 금지 표현이라 "전동 마취 주입기"로 적었다.'],
    }) +
    `## 표\n\n${NAME}가 쓰는 진단·감염관리 장비\n\n${table(['장비', '쓰는 곳'], EQUIP)}\n\n## 주석\n\n진료 기구는 환자마다 따로 쓰고, 쓴 기구는 소독·멸균 과정을 거칩니다.\n\n문의: ${PHONE}\n`,
});
pages.push({
  file: 'about__tour.md',
  text:
    front({
      path: 'about/tour', title: '병원 둘러보기', kind: 'info',
      seoTitle: cut(`병원 둘러보기 — 2층 임플란트센터·통합진료센터, 3층 치아교정센터 | ${TAIL}`, 60),
      seoDescription: cut(`${NAME} 원내 공간을 안내합니다. 2층 임플란트센터(데스크·상담실·대기실·진료실·수술실·턱관절치료실)와 통합진료센터, 3층 치아교정센터를 둘러보세요. ${ADDRESS}.`, 160),
      notes: ['출처: 기존 홈페이지 둘러보기(https://seoulkplant.kr/sub/interior.php — 17장, 층·장소 이름표). 사진은 원고 형식에 자리가 없어 표만 담는다 — 사진 17장은 편집기에서 넣는다(로컬 시안은 dev 시드가 넣음).'],
    }) +
    `## 표\n\n원내 공간(기존 홈페이지 둘러보기 기준)\n\n${table(['층', '공간'], [['2층 임플란트센터', '데스크, 상담실, 대기실, 복도, 파우더룸, 수술실, 진료실, 턱관절치료실'], ['2층 통합진료센터', '상담실, 진료실, 대기실, 파우더룸'], ['3층 치아교정센터', '복도, 진료실, 상담실, 대기실']])}\n\n## 주석\n\n${NAME}는 ${ADDRESS}에 있습니다.\n\n진료시간과 오시는 길은 진료시간·오시는 길·주차 페이지에서 안내합니다. 문의: ${PHONE}\n`,
});
pages.push({
  file: 'guide__hours.md',
  text:
    front({
      path: 'guide/hours', title: '진료시간·오시는 길·주차', kind: 'info', hoursTable: true,
      seoTitle: cut(`진료시간·오시는 길·주차 — 화·목 야간진료 20:30까지 | 작전역 4번 출구 ${NAME}`, 60),
      seoDescription: cut(`${NAME}는 월·수·금 09:30~18:30, 화·목 09:30~20:30(야간진료), 토 09:30~14:00에 진료합니다. 일요일·공휴일 휴진. 인천1호선 작전역 4번 출구에서 걸어서 약 5분, ${ADDRESS}. 전화 ${PHONE}.`, 160),
      notes: ['표는 원고에 글로 쓰지 않고 진료시간 설정 표 블록(hours_table: true)이 그린다 — 홈 진료시간 표와 같은 값.', '출처: 기존 홈페이지 오시는 길(https://seoulkplant.kr/sub/info.php — 버스·지하철·주차 안내 이미지의 글자), 대표 답 2026-12-02(야간에도 모든 진료·주차는 병원 이용 시간만큼).'],
    }) +
    `## 주석\n\n화요일·목요일은 20:30까지 야간진료를 하며, 야간에도 모든 진료를 받으실 수 있습니다. 토요일은 점심시간 없이 진료하고, 일요일·공휴일은 휴진합니다.\n\n오시는 길: ${ADDRESS}입니다.\n\n지하철: 인천1호선 작전역 4번 출구에서 걸어서 약 5분입니다.\n\n버스: 「작전동 삼성 홈플러스」 정류장에서 내리면 바로 앞입니다(30, 86, 88, 90, 583, 584-1).\n\n주차: ${PARKING}\n\n진료 문의: ${PHONE}\n`,
});
pages.push({
  file: 'guide__fees.md',
  text:
    front({
      path: 'guide/fees', title: '비급여 진료비', kind: 'info', feesTable: true,
      seoTitle: cut(`비급여 진료비 — 임플란트·보철·교정·미백 금액 안내 | ${TAIL}`, 60),
      seoDescription: cut(`${NAME}의 비급여 진료비입니다. 임플란트, 뼈이식, 크라운, 라미네이트, 인레이, 레진, 교정, 치아미백, 턱관절 장치 금액을 항목별 표로 안내합니다. 부가세 별도 항목은 표에 표시했습니다. 전화 ${PHONE}.`, 160),
      notes: ['표는 원고에 글로 쓰지 않고 비급여 설정 표 블록(fees_table: true — kplant/fees-table)이 그린다. 금액은 관리 화면 "비급여 진료비"에서 직원이 고친다(대표 결정 2026-12-02).', '초기값 = 기존 홈페이지 비급여 수가표 41항목(지금 적용가 — 대표 답 2026-12-02): kplant-core/config/fees.php.'],
    }) +
    `## 주석\n\n치료 범위와 재료에 따라 비용이 달라질 수 있습니다. 진찰 뒤에 안내해 드립니다.\n\n부가세 칸이 "별도"인 항목은 표의 금액에 부가세 10%가 더해집니다.\n\n문의: ${PHONE}\n`,
});

// ── 쓰기(예전 원고는 지우고 다시 — _sample.md 는 둔다)
mkdirSync(OUT, { recursive: true });
for (const f of readdirSync(OUT)) if (f.endsWith('.md') && f !== '_sample.md') rmSync(OUT + f);
for (const p of pages) writeFileSync(OUT + p.file, p.text, 'utf8');
console.log(`원고 ${pages.length}개를 썼다 → content/pages/ (진료 상세 ${CLINIC.length} · 가이드 ${GUIDES.length} · 사실 쪽 ${pages.length - CLINIC.length - GUIDES.length})`);
void readFileSync;

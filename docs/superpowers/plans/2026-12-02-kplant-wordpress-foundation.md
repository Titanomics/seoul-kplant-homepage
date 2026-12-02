# 서울케이플란트치과 워드프레스 기반 구현 계획

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** 삼성아이웰 저장소의 검증된 구조를 가져와 서울케이플란트치과용 테마·플러그인·도구로 바꾸고, 로컬 워드프레스에서 `pnpm check:all` 종료 0(의료광고 검사·다른 병원 이름 0건 포함)까지 통과시킨다.

**Architecture:** 워드프레스 + 부모 테마 Twenty Twenty-Five 위에 자식 테마 `kplant`(디자인·블록 패턴 T1~T6 치과판)와 자체 플러그인 `kplant-core`(진료시간·구조화 데이터·페이지 메타·권한·주소·301·robots/llms·상담 바로가기·칼럼 예약 작업)를 얹는다. SEO 는 Rank Math, 원장 승인은 PublishPress Revisions. 원고 시드·검증·배포 묶음은 같은 저장소의 TypeScript 도구. 자동 작업은 워드프레스 안 예약 작업, 완료 증거는 로컬 전체 검사. 로컬은 WordPress Playground CLI.

**Tech Stack:** 삼성아이웰 `package.json`(커밋 `d9a53ad`) 그대로 시작 — Node ≥22.12 · pnpm · TypeScript(tsx) · vitest · Playwright · `@wp-playground/cli` · PHP 8.3(로컬)/8.4(카페24 신청) · Rank Math SEO · PublishPress Revisions. 판 번호는 Task 0 에서 최신 확인 뒤 고정.

**Spec:** `docs/superpowers/specs/2026-12-02-kplant-geo-multipage-design.md`. 근거: `analysis/kplant/content/{hospital-manuscript,site-survey,photo-inventory}.md`, `analysis/kplant/site-crawl/`.

**범위:** 설계서 §10 의 0단계(로컬에서 되는 것)·1단계(기반)·2단계 ①(사실만으로 되는 쪽의 초안). **범위 밖(별도 계획):** 2단계 ② 진료 원고 26쪽(진료 상세 25 + 소아 외상 가이드 1)(3소스 보강·원장 승인), 3단계 오픈(카페24 계정·DNS), 4단계 측정.

## Global Constraints

- **시작 조건**: 충족 — 대표 승인 2026-12-02(설계서 §3). 운영 배포·카페24·외부 게시·결제는 이 계획 범위 밖.
- **대표 결정 2026-12-02 반영(아래 Task 본문보다 이 줄이 우선)**: ① 원장 3명(강인식 대표원장, 손지현·김혜린 원장 — 김한영 원장은 진료하지 않아 뺌: 대표 답 2026-12-02), 대표자 = 강인식, 원내 사진 17장 모두 사용, 주차 = 병원 이용 시간만큼 ② 원장 이력에 수상·자문위원·인증의 **넣는다**(사이트·원고 표기 그대로, 의료진 페이지 이력 표에만 + 출처 줄) ③ 비급여표 = 관리 화면(`kplant_fees` 옵션·권한 `kplant_manage_fees`·블록 `kplant/fees-table`), 직원 저장 즉시 반영 ④ 칼럼 = 블로그 `seoulkdent` 허용 분류 `치아건강컬럼` **바로 게시**(검토 대기 아님), 금지어 걸린 글만 건너뛰고 기록 ⑤ 사진 = `materials/web/site/`(사이트 게시본)와 장비 8장, 허용 목록 `materials/web/approved.json` ⑥ 색 = 남색 `#002063`·글자 `#3E3A39`(로고 SVG).
- 본보기 저장소 `Titanomics/samsung-iwell-homepage` 는 **읽기만**(커밋 `d9a53ad` 고정). 그 저장소에 push·PR 하지 않는다.
- 이 저장소: 로컬 커밋만. 깃허브 원격 만들기·push·외부 게시·배포는 대표 허락 뒤.
- 이름: 테마 폴더 `kplant`, 플러그인 폴더 `kplant-core`, PHP 네임스페이스 `Kplant\Core`, 옵션·메타·훅 접두사 `kplant_`, 블록 네임스페이스 `kplant/`, 역할 `kplant_staff`·`kplant_director`·`kplant_columnbot`, 배포 zip `dist/kplant-theme.zip`·`dist/kplant-core.zip`, 로컬 주소 `http://127.0.0.1:9412`(삼성아이웰 9411 과 겹치지 않게).
- 병원 기본 정보(병원 확인 전 잠정값 — 출처 조사 §1): 이름 `서울케이플란트치과` · 법적 명칭 `서울케이플란트치과의원` · 주소 `인천광역시 계양구 계양대로 32, 2~3층` · 우편번호 `21120` · 전화 `032-542-2879` · 사업자등록번호 `532-05-03396` · 좌표 `37.5266254313376, 126.722658158482` · 네이버 예약 `https://m.booking.naver.com/booking/13/bizes/1627519` · 카카오톡 채널 `https://pf.kakao.com/_qNyMX` · 블로그 `https://blog.naver.com/seoulkdent` · 인스타그램 `https://www.instagram.com/seoulkplantdental`. 대표자 이름은 병원 확인(§12-1) 전 빈 값.
- 진료시간(원고 1·조사 §1, 시간대 `Asia/Seoul`): 월·수·금 09:30~12:30·14:00~18:30 / 화·목 09:30~12:30·14:00~20:30 / 토 09:30~14:00(점심 없이) / 일요일·공휴일·대체공휴일 휴진.
- 1차 허브 9개: `/about/` `/guide/` `/implant/` `/ortho/` `/esthetic/` `/preserve/` `/general/` `/kids/` `/health/`. 게시판형: `/notices/`·`/columns/`. 상담 안내 `/consult/`. 의료진 `/about/doctors/{slug}/`. 전체 목록은 설계서 §4.
- **다른 병원 이름 금지 문자열(공개 화면·소스 파일·배포 zip 모두 0건)**: `삼성아이웰` `아이웰` `iwell` `Iwell` `IWELL` `samsungiwell` `고시환` `정헌종` `소아청소년과` `용인` `처인` `포곡` `031-322` `gfph` `진심스마트` `HS신경외과` `박희승` `hs-spine` `hsns` `centralbone`. 예외: `docs/`·`analysis/` 의 출처 표기(본보기 저장소 이름)와 이 금지 목록을 담은 파일 자신.
- **의료광고 금지 표현(설계서 §6A)**: 원고(`content/pages/*.md`)·공개 화면·메타·JSON-LD·llms.txt·테마 패턴의 기본 문구에서 0건. 화면 표시 금지: `<br />` 문자 그대로, `000-0000`.
- **이 병원 확정 외부 값(이 목록 밖의 외부 링크·ID 가 공개 화면·JSON-LD 에 나오면 실패)**: 네이버 예약 `1627519` · 카카오 채널 `_qNyMX` · 네이버 플레이스 `1150569460` · 카카오맵 `932277660` · 블로그 `seoulkdent` · 인스타그램 `seoulkplantdental` · 전화 `032-542-2879`. 정본 `tools/ad-rules/identity.json`.
- **의료광고 규칙 정본**: `wp-content/plugins/kplant-core/config/ad-rules.json`(언어 중립 — 금지 낱말·앞뒤 예외·부정 꼬리 목록만, 정규식 고급 기능 없음). TypeScript(`tools/ad-rules/rules.ts`)와 PHP(`Kplant\Core\AdRules`)가 **이 파일을 읽어** 같은 순서로 판정한다. 플러그인 zip 에 들어간다.
- 메타 길이: title 50~60자, description 150~160자 — 범위 밖은 경고.
- 팀 규칙: 키·토큰 평문 금지(`.env` 는 git 밖) · API 키는 매번 대표 승인 · 운영 쓰기는 관문 통과 후 · 완료는 명령 결과로만 보고하고 Codex 교차 검증을 거친다.
- 사진: `materials/web/approved.json` 에 있는 파일만 테마 `assets/img/` 에 넣는다 — 기존 사이트 게시본(원장 4·원내 13·로고)과 장비 8장. 모니터에 방사선 영상이 보이는 원내 02·04·15·16 과 zip 으로 받은 휘장 있는 원장 사진은 목록에 없다.

## Review Focus

1. **다른 병원 이름 유출** — 복사해 온 233개 파일에 `iwell`·`아이웰`이 있다(2026-12-02 실측). 이름 바꾸기 뒤 소스·zip·공개 화면 0건 → Task 1·2.
2. **야간·토요일·공휴일** — 화·목 20:30 마감, 토요일 점심 없음, 공휴일인 화·목요일은 야간진료 날이어도 휴진, 대체공휴일 휴진 → Task 3.
3. **시간대** — 서버가 UTC 여도 KST 자정 직후의 "오늘"이 맞다(UTC 2026-12-07 15:30 = KST 12-08 00:30 화요일) → Task 3.
4. **의료광고 검사 오탐·미탐** — `전문의` 통과·`임플란트 전문` 차단, `치료`·`의료` 안의 `무료` 오탐 없음, 부정문 예외 → Task 2.
5. **부작용 구역 강제** — T2 원고에 `## 부작용과 주의사항` 이 비면 시드가 거부 → Task 9.
6. **쿼리 붙은 옛 주소** — `/sub/column.php?id=1`·`/sub/column_list.php?cat=17`·`?tag=…` 도 301 → Task 8.
7. **승인 우회** — 직원이 게시된 의학 페이지를 고쳐도 원장 승인 전 공개 화면·메타는 그대로(가져온 시험이 그대로 통과) → Task 1·5.
8. **금지 표현이 든 글의 게시** — 원장이 승인해도 서버가 거부하고 공개본은 그대로 → Task 9A.
9. **칼럼** — 허용 분류 글은 바로 게시, 금지어 걸린 글은 생성 0·기록 1 → Task 10.
10. **다른 병원 외부 ID** — 같은 호스트의 다른 병원 경로(예약 번호·채널 ID)가 남지 않는다 → Task 1·11.

---

## File Structure

```
seoul-kplant-homepage/
├─ package.json · tsconfig · vitest.config.ts · playwright.config.ts · .gitignore · .env.example · .claude/gates.json
├─ dev/blueprint.json · start.ts · loopback-only.mjs · rank-math-settings.json · mu-plugins/kplant-*.php(로컬 전용)
├─ wp-content/themes/kplant/
│  ├─ style.css · theme.json · functions.php · inc/ · assets/{css,js,img}
│  ├─ parts/header.html · footer.html · bottom-bar.html · quick-bar.html
│  ├─ templates/front-page.html · page.html · page-hub.html · page-consult.html · single.html · category.html
│  └─ patterns/home-*.php(T1) · clinic-detail.php(T2 치과판) · guide-question.php(T3) · info-table-page.php · equipment-page.php(T4) · entity-clinic.php · entity-doctor.php(T5) · answer-box.php
├─ wp-content/plugins/kplant-core/
│  ├─ kplant-core.php
│  ├─ config/clinic.php · hours.php · holidays.php · redirects.csv · robots.txt · column-sync.json
│  ├─ src/Hours/{Rules,Store,Admin,Render}.php · Schema/Graph.php · PageMeta.php · EditorPanel.php · EditorBlocks.php
│  ├─ src/Roles.php · ApprovalGuard.php · ReviewAudit.php · Routes.php · Nav.php · Redirects.php · Crawl.php · Jobs.php · Settings.php · Popups.php · Sources.php
│  ├─ src/Consult/Links.php · src/Columns/{Source,Sync,Import,Meta,Rest}.php · src/AdRules.php(Task 2) · src/PublishGuard.php(Task 9A)
│  └─ tests/*.test.php
├─ tools/check-all.ts · php-test.ts · setup-site.ts · fixtures.ts · build-zip.ts · gate-target.mjs · legal-page.ts
├─ tools/ad-rules/rules.ts · leak.ts(금지 문자열·의료광고 규칙 한 벌 — 단위·e2e·verify·seed 가 같이 씀)
├─ tools/seed-pages/src/{source,render,create,cli}.ts · tools/verify/src/{crawl,checks,report,cli}.ts · probe-cafe24.ts
├─ content/sitemap.json · content/pages/*.md · content/legal/privacy.md · content/backlog.md
├─ tests/unit/*.test.ts · tests/e2e/*.spec.ts
└─ docs/(설계서·계획·runbook-cafe24.md·external-check-2026-12.md) · analysis/kplant/ · materials/web/
```

---

### Task 0: 외부 상태·법 조문 확인 (코드 없음 — 대표 결정 전에도 가능)

**Files:** Create `docs/external-check-2026-12.md`

**Interfaces:**
- Produces: 확인표 — 항목·확인일·출처 주소·값. Task 1 이후가 이 표의 판 번호·조문 번호를 쓴다.

- [ ] **Step 1:** 카페24 뉴매니지드 워드프레스 상품 페이지·도움말을 다시 읽어 기록: PHP 선택지, SSL, 자동 백업, 웹방화벽 예외 불가, `DISABLE_WP_CRON`(삼성아이웰 runbook §3-1·§6 의 2026-11-25~29 값과 달라진 것이 있는지).
- [ ] **Step 2:** wordpress.org API 로 Rank Math·PublishPress Revisions 의 현재 판·최종 업데이트·tested 값을 기록. `@wp-playground/cli`·Playwright·vitest 는 npm 최신 확인.
- [ ] **Step 3:** 국가법령정보센터에서 의료법 제56조 제2항 각 호·제57조·제27조 제3항·제3조의5, 시행령 제23조 원문을 읽어 설계서 §6A 표의 호 번호를 대조. 다르면 설계서 번호를 고친다. 병원 자체 홈페이지가 제57조 사전심의 대상인지 대한치과의사협회 의료광고심의위원회 안내를 찾아 "대상/비대상/문의 필요"로 기록.
- [ ] **Step 4:** 의료법 제45조(비급여 진료비용 고지)와 시행규칙의 인터넷 홈페이지 게시 규정을 읽어 `/guide/fees/` 에 꼭 있어야 하는 항목(제증명 수수료 포함 여부)을 기록.
- [ ] **Step 5:** Commit `docs: 외부 상태·법 조문 확인(2026-12)`

### Task 1: 뼈대 가져오기·이름 바꾸기·관문·로컬 기동

**Files:** Copy(본보기 `d9a53ad` 에서): `package.json` `pnpm-lock.yaml` `pnpm-workspace.yaml` `vitest.config.ts` `playwright.config.ts` `tsconfig.json`(있으면) `.env.example` `.gitattributes` `dev/` `wp-content/` `tools/` `tests/` `content/legal/privacy.md` `docs/runbook-cafe24.md` · **가져오지 않음**: `analysis/` `logs/` `content/pages/*`(`_sample.md` 만) `content/i18n/` `content/sitemap.json` `docs/design/` `docs/i18n-research-*` `.github/` `tools/column-sync/`(예전 외부 도구 — 칼럼은 플러그인 안 `Columns\Sync`) `tools/i18n-pages.ts` `src/I18n*` `src/Hours/Translate.php` `src/Consult/{Policy,Lockout,Retention,CommentLock}.php` `src/DaumVerify.php` 와 그 시험들 `templates/page-lang.html` `themes/iwell/assets/img/` 의 **이미지 전부** · **가져옴(지우지 않음)**: `src/Comments.php`(댓글·핑백 닫기)와 `tests/comments.test.php`·`tests/e2e/comments.spec.ts` · Modify `.gitignore`(본보기의 `dist/`·`.env*`·`dev/vendor/`·`test-results/`·`playwright-report/` 줄 — 이미 있음, `reports/` 추가) · Create `.claude/gates.json`, `tools/ad-rules/leak.ts`, `tools/ad-rules/identity.json`, `materials/web/approved.json`, `tests/unit/leak.test.ts`, `tests/unit/identity.test.ts`, `tests/unit/approved-images.test.ts`, `tests/fixtures/leak/`(일부러 금지 문자열을 넣은 시험 자료 — 이 폴더만 유출 검사 예외)

**Interfaces:**
- Produces: `pnpm dev` → `http://127.0.0.1:9412` · `pnpm test` · `pnpm test:php` · `pnpm e2e` · `pnpm check:all`(가져온 단계 그대로 — `fetch-vendor`(KBoard) 단계는 뺀다) · `LEAK_BANNED: RegExp`(Global Constraints 금지 문자열) · `scanLeaks(root: string, opts: { exclude: string[] }): { file: string; line: number; match: string }[]`

- [ ] **Step 1: 실패하는 시험** `tests/unit/leak.test.ts`: `scanLeaks('.', { exclude: ['docs/', 'analysis/', 'node_modules/', 'tools/ad-rules/leak.ts', 'tests/fixtures/leak/', 'materials/', 'dist/', 'reports/'] })` 결과가 빈 배열(금지 문자열을 일부러 쓰는 시험은 모두 `tests/fixtures/leak/` 의 파일을 읽는다 — 시험 코드 안에 직접 쓰지 않는다) / fixture 문자열 `"삼성아이웰 소아청소년과"`·`"iwell_hours"`·`"진심스마트치과"` 는 각각 1건 이상 걸린다 / `"well"`·`"아이"` 는 안 걸린다. `identity.test.ts`: 소스 전체에서 찾은 `booking.naver.com/…`·`pf.kakao.com/…`·`place.naver.com/…`·`blog.naver.com/…`·`rss.blog.naver.com/…`·`youtube.com/…`·`instagram.com/…` 주소와 `tel:` 값이 모두 `identity.json` 목록 안(본보기의 유튜브 채널·예약 주소가 남으면 실패). `approved-images.test.ts`: `themes/kplant/assets/img/` 의 사진 파일(jpg·png·webp)이 모두 `approved.json` 에 있고 sha256 이 같다(선 아이콘 svg 는 대상 아님).
- [ ] **Step 2:** 파일을 복사한다(본보기 저장소를 임시 폴더에 `gh repo clone Titanomics/samsung-iwell-homepage <임시폴더>`(얕은 복제 아님) → `git -C <임시폴더> checkout d9a53adaff6e74098f2f4cea92cb673f565b04fc` → `git -C <임시폴더> rev-parse HEAD` 가 그 값인지 확인, 위 목록만 복사. Windows 긴 경로 오류가 나면 `git -c core.longpaths=true`). `pnpm install` → `pnpm test tests/unit/leak.test.ts` **FAIL**(수백 건).
- [ ] **Step 3:** 이름 바꾸기(파일·폴더 이름 포함): `iwell-core`→`kplant-core`, 테마 폴더 `iwell`→`kplant`, `Iwell\`→`Kplant\`, `iwell_`→`kplant_`, `iwell/`(블록)→`kplant/`, `iwell-`→`kplant-`, `IWELL_`→`KPLANT_`, 포트 9411→9412. 가져오지 않은 클래스를 부르는 줄(`kplant-core.php` 의 등록, `Jobs` 의 상담 삭제 작업 `RETENTION`, `check-all.ts` 의 `fetch-vendor` 단계, 테마의 언어 전환 단추)을 지운다. 병원 값이 든 파일(`config/clinic.php`·`hours.php`·`column-sync.json`·`redirects.csv`·패턴 기본 문구·`privacy.md`)은 이 단계에서 **빈 값·한 줄짜리 자리표시 없이** Global Constraints 값으로 바꾼다(진료시간 규칙 로직은 Task 3).
- [ ] **Step 4:** `pnpm test tests/unit/leak.test.ts` PASS(0건). 남은 것은 문구를 하나씩 읽고 고친다(일괄 치환으로 지우지 않는다 — 소아과 문장이 치과 사이트에 남으면 안 된다).
- [ ] **Step 5:** `pnpm dev` → `curl -s -o /dev/null -w "%{http_code}" http://127.0.0.1:9412/` 가 `200`. `pnpm test:php`·`pnpm e2e smoke`·`pnpm e2e comments` PASS(새 글·가져온 글 모두 `comment_status`·`ping_status` = `closed`, 비로그인 `POST /wp-json/wp/v2/comments` 거부, `wp-comments-post.php` 직접 제출 거부). 병원 고유라 깨지는 가져온 시험(소아 메뉴·마지막주 일요일·다국어·상담 게시판)은 **지우지 말고** 이 Task 에서는 `test.fixme`/건너뜀 목록(`docs/ported-tests.md` 에 파일·이유·되살릴 Task 번호)으로 옮긴다.
- [ ] **Step 6:** `team-rules:project-gates` 스킬로 `.claude/gates.json`(본보기의 3개 관문을 `kplant-(theme|core)` zip·`setup-site|seed-pages|probe-cafe24`·포트 9412 로) + `tools/gate-target.mjs` + `tests/unit/gates.test.ts` PASS.
- [ ] **Step 7:** Commit `chore: 삼성아이웰 뼈대 가져오기·이름 바꾸기·관문·로컬 기동(다른 병원 이름 0건)`

### Task 2: 의료광고 규칙 한 벌

**Files:** Create `wp-content/plugins/kplant-core/config/ad-rules.json`, `tools/ad-rules/rules.ts`, `wp-content/plugins/kplant-core/src/AdRules.php`, `tests/unit/ad-rules.test.ts`, `wp-content/plugins/kplant-core/tests/ad-rules.test.php`, `tests/fixtures/ad-rules/cases.json`(시험 문장과 기대 판정 — TS·PHP 시험이 같은 파일을 읽는다) · Modify `tests/e2e/ad-rules.ts`(가져온 파일 → `tools/ad-rules/rules.ts` 를 다시 내보내기만)

**Interfaces:**
- Produces: `ad-rules.json` `{ banned: [{ term: string, rule: string, gapOk?: boolean(낱말 사이 조사·공백 허용), innerExceptions?: string[], followOnly?: string[](뒤에 이 낱말이 올 때만 금지 — 예: 안전한 + 치료/시술/수술/식립/진료, 완전 + 멸균/제거/회복) }], negationTails: string[](예: "다고 할 수 없", "지는 않", "지 않"), allowedSpecialist: string[] }` · `adHits(text: string): { match: string; index: number; rule: string }[]`(TS) · `Kplant\Core\AdRules::hits(string $text): list<array{match:string, index:int, rule:string}>`(PHP — 같은 알고리즘: 낱말 찾기 → 낱말 안 예외 → 뒤따름 조건 → 부정 꼬리, 정규식 엔진 차이가 없도록 문자열 함수로) · `ALLOWED_SPECIALIST: string[]` = `['통합치의학과 전문의', '치과보존과 전문의', '치과교정과 전문의']` · `checkT2Source(src: { sections: Record<string, string> }): string[]`(오류 문구 목록 — `부작용과 주의사항` 구역 없음/빈 값이면 `'부작용 구역 없음'`)

- [ ] **Step 1: 실패하는 시험** (각각 한 줄씩 `adHits` 결과 길이 확인):
  - (아래 문장은 모두 `tests/fixtures/ad-rules/cases.json` 에 `{ text, hit: boolean }` 로 넣고 TS·PHP 시험이 같이 읽는다)
  - 걸려야 함: `임플란트 전문 병원` · `임플란트 전문` · `심미 전문가` · `임플란트 치료 보증제` · `평생 사후관리` · `무통마취기` · `치아 손상 없음` · `감염걱정 없는 안전한 치료` · `안전한 식립이 가능합니다` · `대학병원급 진료 시스템` · `타 치과에서 불가능하다고` · `숙련된 10년 임상 노하우` · `획기적으로` · `치료 후기` · `전후 사진` · `증례` · `이벤트` · `무료 상담` · `완벽하게 제거` · `최소 100% 만족` · `부작용이 없습니다` · `통증은 전혀 없습니다` · `통증 ZERO` · `완전 멸균` · `단 한 번에 해결` · `성공률 98%` · `소개해 주시면 사은품`
  - 안 걸려야 함: `통합치의학과 전문의` · `치과보존과 전문의 손지현 원장` · `전문의 협진` · `치료` · `의료진` · `재료` · `진료 시 주차 지원` · `환자 안전을 위한 멸균 절차` · `부작용이 없다고 할 수 없습니다` · `통증이 없지는 않습니다` · `증상에 따라 설명의 범위가 달라집니다` · `스케일링은 건강보험이 적용될 수 있습니다` · `부기와 통증은 약 3일째 최고조에 이릅니다` · `완전히 굳기 전에는 딱딱한 음식을 피합니다` · `부작용이 없지는 않습니다`
  - `checkT2Source({ sections: { '부작용과 주의사항': '' } })` → `['부작용 구역 없음']`
- [ ] **Step 2:** `pnpm test tests/unit/ad-rules.test.ts` FAIL
- [ ] **Step 3:** 구현. 금지 낱말·예외의 출발점은 medlaw-lint `data/banned.json`(스킬 폴더는 저장소 밖이라 직접 읽지 않고, 내용을 `ad-rules.json` 으로 옮겨 적은 뒤 설계서 §6A 목록을 더한다). PHP `AdRules` 와 `ad-rules.test.php`(같은 `cases.json` 을 읽어 전 문장 같은 판정)도 이 Task 에서 만든다 — Task 9A·10 이 쓴다.
- [ ] **Step 4:** `pnpm test tests/unit/ad-rules.test.ts`·`pnpm test:php` PASS. 이어서 `adHits` 를 `analysis/kplant/content/hospital-manuscript.md` 에 돌려 걸린 줄 목록을 `docs/manuscript-ad-hits.md` 로 저장(원고를 그대로 못 쓰는 줄의 목록 — 2단계 원고 작업의 입력).
- [ ] **Step 5:** Commit `feat(ad-rules): 치과 의료광고 금지 규칙·부작용 구역 검사`

### Task 3: 병원 설정·진료시간 규칙

**Files:** Modify `kplant-core/config/clinic.php`·`config/hours.php`·`config/holidays.php`, `src/Hours/Rules.php`·`Store.php`·`Render.php`·`Admin.php`, `tests/hours-rules.test.php`·`hours-render.test.php`, `tests/e2e/hours.spec.ts`

**Interfaces:**
- Produces: `Kplant\Core\Hours\Store::config(): array` — 키 `weekly`(1~6 세션, 7 = `[]`) · `closedWeekdays`=[7] · `closedOnHolidays`=true(공휴일·대체공휴일 휴진 — 본보기의 `holidayHours`·`closeLastSunday`·`mondayHolidayPolicy`·`sundayDoctor` 는 지운다) · `exceptions` · `holidays` · `Rules::forDate(DateTimeImmutable, array): array{open: bool, reason: ?string, sessions: list<array{from,to}>, night: bool}`(`night` = 마지막 세션 `to` 가 19:00 이후) · `Rules::today(?DateTimeImmutable): DateTimeImmutable`(항상 KST) · 블록 `kplant/hours-table`·`kplant/today-bar`(문구 `오늘 진료 09:30~18:30` / `오늘 야간진료 20:30까지` / `오늘 휴진 · {사유}`)

- [ ] **Step 1: 실패하는 시험:** 2026-12-07(월) → open `[09:30–12:30, 14:00–18:30]`·`night=false` / 12-08(화) → `[09:30–12:30, 14:00–20:30]`·`night=true` / 12-12(토) → `[09:30–14:00]` 한 세션 / 12-13(일) → closed `정기 휴진(일요일)` / **12-25(금, 성탄절) → closed `공휴일 휴진`** / **`holidays.php` 에서 고른 화요일 또는 목요일 공휴일 1개와 대체공휴일 1개(날짜는 그 파일 값을 시험에 적는다) → 둘 다 closed `공휴일 휴진`** / 예외 2026-12-31 `{closed:true, reason:'연말 휴진'}` → 사유 그대로 / 예외 2026-12-24 세션 `[09:30–13:00]` → 그 값 / **`today(UTC 2026-12-07 15:30)` → 2026-12-08** / 표 HTML 에 `화·목`·`20:30`·`점심시간 12:30~14:00`·`일요일·공휴일 휴진` 글자 / 바: `kplant_now`=12-08 10:00 → `오늘 야간진료 20:30까지`
- [ ] **Step 2:** `pnpm test:php` FAIL
- [ ] **Step 3:** 구현. `holidays.php` = 2026~2027 대한민국 공휴일(대체공휴일 포함, 한국천문연구원 특일 정보 — 본보기 파일 값을 출처와 대조해 그대로 쓴다).
- [ ] **Step 4:** PASS(`pnpm test:php`, `pnpm e2e hours`)
- [ ] **Step 5:** Commit `feat(hours): 치과 진료시간 — 야간·토요일·공휴일 휴진`

### Task 4: 사이트맵·허브·메뉴·주소

**Files:** Create `content/sitemap.json` · Modify `src/Nav.php`, `src/Routes.php`, `tools/setup-site.ts`, `tools/fixtures.ts`, `tests/nav.test.php`, `tests/routes.test.php`, `tests/e2e/layout.spec.ts`, `tests/e2e/seed.spec.ts`

**Interfaces:**
- Produces: `content/sitemap.json` `{ pages: [{ path, title, parent, kind: "hub"|"clinic"|"guide"|"info"|"entity", menu_order, phase: 1|2, legacy?: string[](이 페이지로 오는 옛 주소 — 설계서 §4 의 `←`) }] }` — 설계서 §4 의 허브 9 + 페이지 전부(의료진 개별은 §12-1 확인 전 `kang-insik`·`son-jihyun`·`kim-hyerin` 3개만) · `Nav::tree()`(게시된 페이지에서 1차 9개 + 고정 메뉴 3개: `/notices/`→about, `/consult/`→guide, `/columns/`→health) · `pnpm setup-site <baseUrl>`(허브 9 + `/consult/` + `/privacy/` 초안) · `pnpm fixtures`(로컬 전용: 허브마다 kind 별 공개 시험 페이지)

- [ ] **Step 1: 실패하는 시험:** `phase` 2 인 것은 지역 4·`health/faq`·`health/glossary` 6개뿐 / `legacy` 를 모두 모으면 crawl JSON 의 200 응답 `/sub/…`(쿼리 없음) 29개 중 `case_list.php`·`column_list.php` 를 뺀 27개와 **집합이 같다**(`children_01.php` 는 `kids` 허브의 `legacy`) / `sitemap.json` 의 모든 `parent` 가 존재하는 `path` / 허브 9개의 `path` = Global Constraints 목록 / `kind:"clinic"` 25개(임플란트 7·교정 3·심미보철 5·자연치아 3·일반 3·소아 4)·`kind:"guide"` 5개(소아 외상 1 + 지역 4) / `Nav::tree()` 1차 순서 = 병원소개·진료안내·임플란트·치아교정·심미보철·자연치아·일반진료·소아진료·건강정보 / 초안 페이지는 메뉴에 없음 / E2E: 폭 390·768·1024·1440 에서 `scrollWidth <= clientWidth`, 1024 에서 1차 메뉴 9개가 겹치지 않음(각 항목 `getBoundingClientRect` 가 서로 안 겹침) / `setup-site` 두 번 → 허브 중복 0
- [ ] **Step 2:** FAIL
- [ ] **Step 3:** 구현
- [ ] **Step 4:** PASS
- [ ] **Step 5:** Commit `feat(nav): 치과 사이트맵 — 허브 9·메뉴·주소`

### Task 5: 구조화 데이터 — Dentist·Person

**Files:** Modify `src/Schema/Graph.php`, `src/PageMeta.php`, `tests/schema.test.php`, `tests/e2e/schema.spec.ts`

**Interfaces:**
- Produces: `Graph::clinicInfo(): array`(config/clinic.php 단일 창구) · `Graph::clinic(): array` — `@type: ["Dentist","MedicalClinic"]`·`name`·`address`(+`postalCode`)·`geo`·`telephone`·`medicalSpecialty: "https://schema.org/Dentistry"`·`openingHoursSpecification`(요일·세션별)·`specialOpeningHoursSpecification`(앞으로 60일의 공휴일·예외 — 휴진은 `opens`=`closes`=`00:00`)·`sameAs`(블로그·인스타그램·카카오 채널·네이버 플레이스·카카오맵 — 값 있는 것만) · `Graph::dentists(): array` — 게시된 의료진 페이지마다 `Person`(`name`·`jobTitle`·`worksFor`·`hasCredential[{name: 전문의 과목}]`·`alumniOf[]`) — 메타 키 `kplant_dentist` `{ slug, name, jobTitle, specialty, alumniOf[], memberOf[] }`(Task 9 원고 frontmatter 의 `dentist` 객체가 그대로 이 메타가 된다) · 검토자 연결: `kplant_reviewed_by`(승인한 원장의 사용자 ID — 승인 때 자동) → 그 사용자의 표시 이름과 `kplant_dentist.name` 이 같은 게시된 의료진 페이지의 Person `@id`(없으면 `Person{name}` 만) · `Graph::page(WP_Post)`(MedicalWebPage + `reviewedBy`→그 Person `@id`·`lastReviewed`) · 페이지 메타 등록(이 Task): `kplant_dentist`·`kplant_reviewer_hint`(string)·`kplant_medlaw_review`({date, ok, issues[]})·`kplant_kind`(string) — 모두 `show_in_rest`·수정 이력 대상(Task 9 시드·Task 9A 가 쓴다) · **출력하지 않는 속성**: `priceRange`·`aggregateRating`·`review`·`award`·`founder`·`knowsAbout`

- [ ] **Step 1: 실패하는 시험:** `Graph::clinic()['@type']` = `['Dentist','MedicalClinic']` / 주간 명세에 `Sunday` 없음·`Tuesday` 둘째 세션 `closes`=`20:30`·`Saturday` 한 세션 `14:00` / `kplant_now`=2026-12-08 → `specialOpeningHoursSpecification` 에 2026-12-25 `00:00`/`00:00` / JSON 전체 문자열에 `priceRange`·`aggregateRating`·`award` 없음 / JSON 전체에 `adHits` 0 / E2E: 의료진 시험 페이지 HTML 의 `@graph` 에 `Person` 1개·`hasCredential[0].name`=`치과보존과 전문의`, 진료 시험 페이지에 `MedicalWebPage`·`BreadcrumbList`, **원장 3명(fixture) 중 `director2`(표시 이름 = 둘째 의료진)가 승인한 페이지의 `reviewedBy.@id` 가 둘째 의료진 Person 의 `@id` 와 같고 `lastReviewed` = 승인일**, `application/ld+json` 스크립트는 페이지당 1개
- [ ] **Step 2:** FAIL
- [ ] **Step 3:** 구현(본보기 `Physician`·`Pediatric`·`faxNumber` 줄을 바꾼다. 팩스는 값이 없으므로 키째 뺀다).
- [ ] **Step 4:** PASS
- [ ] **Step 5:** Commit `feat(schema): Dentist·Person·MedicalWebPage 한 그래프`

### Task 6: 테마 1 — 색·공통 틀·홈(T1)·시안 승인

**Files:** Modify `themes/kplant/theme.json`·`style.css`·`assets/css/*`·`parts/*.html`·`patterns/home-*.php`·`templates/front-page.html`·`inc/icons.php`, `tests/home.test.php`, `tests/e2e/home-geo.spec.ts`·`layout.spec.ts`, `tools/mockup.ts` · Copy `materials/web/` 의 허용 사진 4장(`approved.json`) → `themes/kplant/assets/img/`

**Interfaces:**
- Consumes: Task 3 블록, Task 4 `Nav`, Task 5 `clinicInfo()`
- Produces: `theme.json` 팔레트(로고 원본 받기 전 잠정: 남색 `#001F60`·바탕 흰색·웜 아이보리 — 기존 사이트 `/images/businfo.png` 아이콘 색 관찰값, 로고 받으면 교체) · 홈 구역 순서 = 설계서 §5 T1 · 패턴 `kplant/home-concerns`(고민 6칸 → `/implant/`·`/implant/revision/`·`/ortho/`·`/preserve/`·`/general/`·`/kids/` — 대상이 비공개면 그 허브 → 홈) · 하단 바(전화 `tel:0325422879` / 예약 = 상담 바로가기 첫 값 / `/guide/hours/` / `/guide/hours/#map`) · `pnpm mockup` → `reports/mockup-{home,t2}-{390,1440}.png`

- [ ] **Step 1: 실패하는 시험:** 홈 JS 끈 HTML 에 구역 제목 순서(고민 6칸 → 진료시간 → 의료진 → 클리닉 → 둘러보기 → 공지·칼럼 → 오시는 길) / 홈 H1 = `서울케이플란트치과`(키워드 나열 아님, 40자 이하) / 홈 글자 전체 `adHits` 0·`LEAK_BANNED` 0 / 고민 6칸 링크가 모두 200 / 390: 하단 바 보임, 1440: 퀵바 보임 / 모든 `img` 에 `alt` / `approved-images.test.ts`(Task 1) 통과 — `assets/img/` 사진은 허용 4장뿐
- [ ] **Step 2:** FAIL
- [ ] **Step 3:** 구현(소아과 문구·아이콘을 치과용으로 다시 쓴다. 특징 문구는 사실만: `화·목 야간진료 20:30까지`·`통합치의학과·치과보존과·치과교정과 전문의 진료`·`2층 임플란트센터·통합진료센터, 3층 치아교정센터`).
- [ ] **Step 4:** PASS → `pnpm mockup` → **대표 시안 승인 관문**(홈 390·1440). 승인 전 Task 7 로 넘어가지 않는다.
- [ ] **Step 5:** Commit `feat(theme): 치과 색·공통 틀·홈 T1`

### Task 7: 테마 2 — T2 치과판·T3~T5·장비 쪽·상담 안내

**Files:** Modify `patterns/clinic-detail.php`·`guide-question.php`·`info-table-page.php`·`entity-clinic.php`·`entity-doctor.php`, `inc/t2-markup.php`·`page-markup.php`, `templates/page-consult.html`, `src/Consult/Links.php`, `src/Settings.php` · Create `patterns/equipment-page.php` · Test `tests/templates.test.php`·`theme-blocks.test.php`, `tests/e2e/templates.spec.ts`·`t2-review.spec.ts`·`editor-blocks.spec.ts`

**Interfaces:**
- Produces: 패턴 `kplant/clinic-detail` 구역 순서 — 핵심 답변 → `어떤 치료인가요` → `치료 과정` → `다른 방법과 비교` → `이런 분께` → **`부작용과 주의사항`** → **`치료 후 관리`** → `진료 정보`(표: 마취·소요시간·건강보험 적용 여부·비급여 진료비 링크 `/guide/fees/`) → `담당 의료진` → FAQ → 관련 → 예약 → 출처 → 이전/다음 · 패턴 `kplant/equipment-page`(기준일 → 장비 표(이름·용도) → 감염관리 절차 목록) · T3 상자 제목 `이럴 땐 바로 치과에 연락하세요` · T5 원장: 표 행 `전문의 과목`·`학력`·`경력`·`학회`·`수상·자문·인증`(메타 `kplant_dentist.honors[]`) · `Consult\Links` 허용 호스트: `booking.naver.com`·`m.booking.naver.com`·`talk.naver.com`·`pf.kakao.com`(https 만) · `/consult/` 문구에 `증상이나 주민등록번호 같은 개인정보는 채팅·예약 메모에 자세히 쓰지 마세요`

- [ ] **Step 1: 실패하는 시험:** T2 시험 페이지 JS 끈 HTML 의 H2 순서가 위와 같고 `부작용과 주의사항` 이 `이런 분께` 뒤·`치료 후 관리` 앞 / 모든 패턴의 기본 문구 `adHits` 0 / T5 원장 패턴에 `수상·자문·인증` 행이 있고(값 없으면 행 숨김) 표 아래 출처 줄 / 상담 바로가기에 `https://m.booking.naver.com/booking/13/bizes/1627519` 저장 성공, `http://…`·`https://evil.example/…` 는 세 칸 모두 저장 안 됨 / 값 없으면 전화 단추만 / 직원 편집기에서 T2 그룹 `templateLock === "contentOnly"`·FAQ 블록 삭제 불가(가져온 시험)
- [ ] **Step 2:** FAIL
- [ ] **Step 3:** 구현
- [ ] **Step 4:** PASS → `pnpm mockup` T2 390·1440 캡처 → 대표 시안 승인(T2).
- [ ] **Step 5:** Commit `feat(theme): T2 치과판(부작용·치료 후 관리)·T3~T5·장비·상담 안내`

### Task 8: 옛 주소 301·robots·llms·사이트맵

**Files:** Modify `config/redirects.csv`, `config/robots.txt`, `src/Redirects.php`, `src/Crawl.php`, `tests/redirects.test.php`, `tests/unit/redirects-csv.test.ts`, `tests/e2e/redirects.spec.ts`·`crawl.spec.ts`

**Interfaces:**
- Produces: `redirects.csv`(`from_path,from_query,to_path`) — `content/sitemap.json` 의 `legacy`(27행, Task 4)에서 만든 행 + `/sub/case_list.php`→`/` + `/sub/column_list.php`,`*`→`/columns/` + `/sub/column.php`,`id=1`→이전한 칼럼 글(없으면 `/columns/`)(`/index.php` 는 워드프레스 기본 동작이 `/` 로 모은다 — 표에 넣지 않고 e2e 로만 확인). 한 주소씩 대응표(정본은 설계서 §4): `introduce`→`/about/` · `doctors`→`/about/doctors/` · `device`→`/about/equipment/` · `interior`→`/about/tour/` · `info`→`/guide/hours/` · `implant/hl_01`→`/implant/sinus-lift/` · `hl_02`→`/implant/bone-graft/` · `hl_03`→`/implant/overdenture/` · `hl_04`→`/implant/revision/` · `hl_05`→`/implant/full-arch/` · `navigation_implant`→`/implant/guided/` · `extraction_implant`→`/implant/immediate/` · `orthodontics_01`→`/ortho/appliances/` · `_02`→`/ortho/by-condition/` · `_03`→`/ortho/by-age/` · `simmi_01`→`/esthetic/whitening/` · `simmi_02`→`/esthetic/laminate/` · `simmi_03`→`/esthetic/resin/` · `simmi_04`→`/esthetic/gum-contouring/` · `simmi_05`→`/esthetic/denture/` · `natural_01`→`/preserve/cavity/` · `natural_02`→`/preserve/gum/` · `natural_03`→`/preserve/root-canal/` · `general_01`→`/general/wisdom-tooth/` · `general_02`→`/general/scaling/` · `general_03`→`/general/tmj/` · `children_01`→`/kids/` · `/llms.txt`(병원 요약·`Store::config()` 진료시간(야간 포함)·게시 페이지 목록) · robots(11봇 `Allow: /`, `/wp-admin/` 차단, Sitemap 2줄)

- [ ] **Step 1: 실패하는 시험:** CSV 의 `/sub/…` 행 가운데 쿼리 칸이 빈 것과 `*`(쿼리 무시)인 것의 `from_path` 집합이 크롤 JSON 에서 뽑은 200 응답·쿼리 없는 `/sub/…` 주소 집합(29개)과 **정확히 같다**(숫자를 시험에 적지 않고 JSON 에서 계산) / **치료 이름 대조**: 각 행에 대해 크롤 JSON 의 옛 H1(예: `simmi_01` = `치아미백`, `general_03` = `턱관절 치료`)의 핵심 낱말이 `sitemap.json` 의 도착 페이지 `title` 에 들어 있다(대조표 `tests/fixtures/redirect-keywords.json`: 옛 주소 → 낱말, 27행) / `match('/sub/implant/hl_04.php', [])` → `/implant/revision/` / `match('/sub/column.php', ['id'=>'1'])` → 매핑값 / `match('/sub/column_list.php', ['tag'=>'#이갈이 장치'])` → `/columns/` / `match('/sub/info.php', [])` → `/guide/hours/` / `match('/implant/', [])` → null / 대상 비공개 → 허브 → 홈 / E2E(`pnpm fixtures`): CSV 모든 행 301 이고 `Location` 을 따라가면 200 이며 도착 화면 H1 에 그 낱말이 있음 / llms.txt 에 `20:30`·`화`·`목` 글자, `adHits` 0, 비공개 주소 없음 / robots 봇 11·Sitemap 2줄
- [ ] **Step 2:** FAIL
- [ ] **Step 3:** 구현
- [ ] **Step 4:** PASS
- [ ] **Step 5:** Commit `feat(crawl): 옛 주소 301·robots·llms(야간진료 포함)`

### Task 9: 원고 시드 도구·사실 쪽 초안

**Files:** Modify `tools/seed-pages/src/{source,render,create,cli}.ts`·`tests/*` · Create `content/pages/about.md`·`about__doctors.md`·`about__doctors__{kang-insik,kim-hanyoung,son-jihyun,kim-hyerin}.md`·`about__equipment.md`·`about__tour.md`·`guide__hours.md`·`guide__fees.md`·`content/backlog.md`

**Interfaces:**
- Consumes: Task 2 `adHits`·`checkT2Source`, Task 7 패턴
- Produces: 원고 frontmatter `{ path, title, kind, question, answer, data_asof, sources[], faq[], seo_title, seo_description, dentist?: { slug, name, jobTitle, specialty, alumniOf[], memberOf[], honors[] }(의료진 쪽만 — 메타 `kplant_dentist`), reviewer_slug?: string(검토를 맡을 원장의 `dentist.slug` — 메타 `kplant_reviewer_hint`, 편집 패널에 "검토 담당" 으로만 보이고 실제 `reviewedBy` 는 승인자), medlaw_review?: { date, ok, issues[] }, fees?: [{ group, item, amount: number, unit, vat: "포함"|"별도", note }](비급여 쪽만), local_only? }` + kind 별 본문 구역(clinic = Task 7 의 T2 구역 이름 그대로) · `parseSource()` 가 **`adHits` 1건 이상이면 오류**(문구·줄 번호), kind `clinic` 에서 `checkT2Source` 오류면 거부 · `createDraft()` = 없을 때만 초안 생성(가져온 동작)

- [ ] **Step 1: 실패하는 시험:** 본문에 `무통마취기` 가 든 원고 → 오류 `의료광고 금지 표현: 무통 (줄 N)` / clinic 원고에 `## 부작용과 주의사항` 없음 → 오류 `부작용 구역 없음` / `sources` 비면 `출처 없음` / `content/pages/*.md` 전부 `parseSource` 통과(실제 원고 검사) / `guide__hours.md` 렌더 결과에 `kplant/hours-table` 블록(시간을 글자로 다시 쓰지 않음) / `about__doctors__*.md` 4개(kang-insik·kim-hanyoung·son-jihyun·kim-hyerin)의 `dentist.honors` 가 기존 사이트 약력의 수상·자문위원·인증의 줄과 글자 그대로 같다 / `guide__fees.md` 는 `local_only: true`(병원 확인 §12-3 전 운영 생성 금지), 렌더 결과 표의 머리글이 `분류·항목·금액(원)·단위·부가세·비고` 이고 표 위에 `기준일`, `fees` 행에 `vat` 가 없거나 `amount` 가 숫자가 아니면 오류 `비급여 행 형식`, 원고의 "+ VAT 10%" 4행(라미네이트 4전치 이상·미백 1 cycle·미백 3 cycle 등)은 `vat: "별도"` / `about__doctors__kim-hyerin.md` 를 시드한 초안의 메타 `kplant_dentist.specialty` = `치과교정과 전문의` / 강인식 원장 학력은 `박사과정 수료`(“박사”만 단독으로 쓰지 않음)
- [ ] **Step 2:** FAIL
- [ ] **Step 3:** 구현 + 사실 쪽 원고 작성. 값은 조사 §1·§3·§4 와 원고에서만 가져오고 출처 줄을 `sources` 에 적는다. 오시는 길(버스 노선·작전역 4번 출구 도보 5분·카리스호텔 주차장)은 `guide__hours.md` 에 글자로. 장비 8종은 이름·용도만(효능 문구 없음, `무통마취기`→`전동 마취 주입기`). 의료진은 전문의 과목·학력·경력·학회·수상·자문위원·인증의(사이트 표기 그대로). 비급여는 원고 파일이 아니라 `config/fees.php` 초기값(41항목)과 관리 화면 — `guide__fees.md` 는 표 위아래 안내문과 `kplant/fees-table` 블록만 담는다.
- [ ] **Step 4:** PASS
- [ ] **Step 5:** Commit `feat(seed): 의료광고·부작용 검사를 거는 시드 도구·사실 쪽 초안 9개`

### Task 9A: 게시·승인 서버 검사 (금지 표현·부작용 구역)

**Files:** Create `kplant-core/src/PublishGuard.php`, `tests/publish-guard.test.php`, `tests/e2e/publish-guard.spec.ts` · Modify `kplant-core.php`(등록), `src/EditorPanel.php`·`assets/editor-panel.js`("검토 담당"·LLM 검수 요약·거부 사유 표시), (메타 `kplant_reviewer_hint`·`kplant_medlaw_review`·`kplant_kind` 는 Task 5 에서 등록됨)

**Interfaces:**
- Consumes: Task 2 `AdRules::hits`, Task 7 T2 구역 이름, 가져온 `ApprovalGuard`·`ReviewAudit`
- Produces: `Kplant\Core\PublishGuard::problems(array $postarr): list<string>` — 검사 대상: 제목·본문(블록을 렌더한 글자)·`rank_math_title`·`rank_math_description`. 규칙: ① `AdRules::hits` 1건 이상 → `의료광고 금지 표현: {match}` ② 진료 상세(메타 `kplant_kind` = `clinic` — 시드가 `sitemap.json` 의 kind 를 넣는다, Task 5 등록)에서 `부작용과 주의사항` H2 다음 구역의 글자(태그·공백 뺀)가 80자 미만이거나 `상담 시 안내` 뿐 → `부작용 구역이 비었습니다` ③ 그 구역에 `display:none`·`hidden`·`<details>`·글자 크기 축소 클래스가 있으면 → `부작용 구역을 숨길 수 없습니다` · 적용 지점: 글·페이지가 `publish` 로 바뀌는 모든 길(`wp_insert_post_data` 필터 — 편집기·REST·빠른 편집)과 PublishPress Revisions 수정안 승인(가져온 `ApprovalGuard` 가 쓰는 같은 훅). 문제가 있으면 상태를 이전 값으로 되돌리고(새 글은 `draft`), 사유를 글 메타 `kplant_publish_blocked`(list<string>, 시각)에 남기며 REST 는 `403 {code: "kplant_publish_blocked", message, problems}`. 대상 글 종류: 고정 페이지·글(공지·칼럼)·팝업.

- [ ] **Step 1: 실패하는 시험:** `problems()` — 본문 `임플란트 전문 병원` → 1건 / SEO 설명 `평생 보증` → 1건 / T2 부작용 구역 빈 문단 → `부작용 구역이 비었습니다` / 그 구역을 `<details>` 로 감쌈 → `숨길 수 없습니다` / 정상 T2(부작용 120자) → 빈 배열 · E2E: `director1` 이 금지 표현 든 초안을 게시 시도 → 상태 `draft` 유지·비로그인 주소 404·편집 패널에 사유 / **이미 게시된 페이지**에 `staff1` 이 금지 표현을 넣은 수정안 제출 → `director1` 승인 시도 → 거부, 비로그인 화면·JSON-LD 는 이전 글 그대로 / REST `POST /wp/v2/pages/{id}` `status=publish` + 금지 표현 → 403 `kplant_publish_blocked` / `staff1` 공지 글에 `이벤트` → 게시 거부 / 금지 표현을 지우고 다시 승인 → 공개
- [ ] **Step 2:** `pnpm test:php`·`pnpm e2e publish-guard` FAIL
- [ ] **Step 3:** 구현
- [ ] **Step 4:** PASS
- [ ] **Step 5:** Commit `feat(guard): 게시·승인 때 의료광고·부작용 구역 서버 검사`

### Task 10: 칼럼 예약 작업(블로그 연결·바로 게시·의료광고 글 건너뛰기) + 비급여 관리 화면

**Files:** Modify `config/column-sync.json`, `src/Columns/{Source,Sync,Import,Meta}.php`, `src/Jobs.php`, `src/Settings.php`, `tests/columns-sync.test.php`·`columns-import.test.php`·`jobs.test.php`, `tests/e2e/columns.spec.ts`·`jobs.spec.ts` 

**Interfaces:**
- Produces: `column-sync.json` `{ blogId: "seoulkdent", rss: "https://rss.blog.naver.com/seoulkdent.xml", minChars: 300, runLimit: 10, runPauseMs: 1000, backfillLimit: 50, backfillPauseMs: 3000, retryAfterHours: 24, allowCategories: [], excludeLogNos: [] }`(허용 분류 빈 값 = 미리보기만) · 금지어 판정은 Task 2 `AdRules::hits` · `Sync::run()` 결과 `{ seen, created, skipped, skipped_ad: list<{logNo, title, hits}>, failed, preview }` · 가져온 글의 상태 = `publish`(본보기와 같음 — 대표 결정 2026-12-02), `allowCategories: ["치아건강컬럼"]` · **비급여**: `config/fees.php`(초기 41항목)·`src/Fees/{Store,Admin,Render}.php`·블록 `kplant/fees-table`·권한 `kplant_manage_fees`(직원·원장), 저장 때 `AdRules::hits` 1건 이상이면 저장 거부 · 예약 작업 `kplant_column_sync`(매일 10:10·22:10 KST) 하나만 · 관리 화면 자동 작업 표에 "의료광고 검사로 건너뜀 N건" 줄

- [ ] **Step 1: 실패하는 시험:** 스위치 꺼짐 → `created 0`·`preview` 에 제목 / 허용 분류 글 본문에 `임플란트 이벤트` → `skipped_ad` 1·글 생성 0 / 깨끗한 글 + 스위치 켬 → 글 1개 생성·상태 `publish`·작성일 = 원문 날짜·비로그인 `/columns/` 에 보임 / 허용 분류 밖 글(`개원소식`) → 생성 0 / **비급여**: `staff1` 이 관리 화면에서 금액을 바꿔 저장 → 승인 없이 비로그인 `/guide/fees/` 표에 새 금액·기준일 / 비고에 `할인` → 저장 거부·화면은 이전 값 / 표 머리글 `분류·항목·금액(원)·단위·부가세·비고` / 같은 글 두 번 → 글 1개 / `Jobs::JOBS` 에 작업 1개(`kplant_column_sync`) / 스위치 꺼짐이 기본
- [ ] **Step 2:** FAIL
- [ ] **Step 3:** 구현. AI 호출 없음. 사진은 서버가 내려받아 미디어로(가져온 동작). 
- [ ] **Step 4:** PASS
- [ ] **Step 5:** Commit `feat(columns): 병원 블로그 칼럼 예약 작업 — 미리보기 기본·의료광고 글 건너뜀`

### Task 11: 검증·배포 묶음·전체 검사·운영 절차

**Files:** Modify `tools/verify/src/checks.ts`·`tests/*`, `tools/build-zip.ts`, `tools/check-all.ts`, `tools/legal-page.ts`, `content/legal/privacy.md`, `docs/runbook-cafe24.md`, `README.md`, `docs/ported-tests.md`

**Interfaces:**
- Produces: `pnpm verify <baseUrl>` — 가져온 검사(링크 200·title 고유·canonical·h1 1개·JSON-LD·화면 FAQ = FAQPage·img alt·robots·llms·404·RSS) + **`adHits` 0(본문·title·description·JSON-LD·llms)** + **`LEAK_BANNED` 0** + **kind clinic 쪽의 `부작용과 주의사항` 구역: H2 가 있고, 그 아래 보이는 글자 80자 이상, `<details>`·`hidden`·`display:none` 안에 있지 않음** + **외부 링크·`sameAs`·`tel:` 이 `identity.json` 목록 안** + **댓글 폼·`comment-reply` 스크립트 없음** · `pnpm build-zip` → `dist/kplant-theme.zip`·`dist/kplant-core.zip`(zip 안 `LEAK_BANNED` 0·`dev/`·`tests/` 없음) · `pnpm check:all` 종료 코드 하나

- [ ] **Step 1: 실패하는 시험:** fixture 본문에 `임플란트 전문 병원` → verify 실패 1 / fixture JSON-LD `description` 에 `보증` → 실패 / fixture 에 `아이웰` → 실패 / clinic fixture 에 부작용 H2 없음 → 실패 / H2 는 있고 내용 10자 → 실패 / 내용이 `<details>` 안 → 실패 / fixture 에 `pf.kakao.com/_다른채널` 링크 → 실패 / 정상 fixture → 실패 0 / zip 목록에 `dev/`·`tests/` 없음·zip 안 파일 내용 `LEAK_BANNED` 0
- [ ] **Step 2:** FAIL
- [ ] **Step 3:** 구현. `privacy.md` 를 "받는 개인정보 없음·접속 기록·쿠키·수탁사 카페24" 로 다시 쓴다(보호책임자 칸은 §12-10 전 자리 비움 → `/privacy/` 는 초안 유지). `docs/ported-tests.md` 의 건너뜀 목록을 0으로(되살리거나, 치과에 없는 기능 시험은 지우고 이유 기록).
- [ ] **Step 4:** `pnpm check:all` → **종료 0** 과 단계별 표를 `reports/check-all-YYYYMMDD.md` 로 저장. 로컬 사이트에 fire-your-seo-agency Phase 0 진단을 돌려 점수표 저장(오픈 전 기준선).
- [ ] **Step 5:** `docs/runbook-cafe24.md` 를 이 병원 값으로 고친다(도메인 `seoulkplant.kr`·2차 도메인 예 `new.seoulkplant.kr`·플러그인 2개·예약 작업 1개·상담 바로가기 초기값·`www`→비`www` 301·옛 PHP 파일을 웹 루트에 두지 않기·병원 확인 대기 목록 = 설계서 §12). `README.md` 에 검사 방법.
- [ ] **Step 6:** Codex 교차 검증(`codex exec`, 별도 세션)에 `git diff main...HEAD` 와 `reports/check-all-*.md` 를 주고 Review Focus 10개를 확인받아 지적을 반영, 결과를 설계서 §14 에 기록.
- [ ] **Step 7:** Commit `feat(verify): 의료광고·유출 검사를 넣은 크롤러 눈 검증·배포 zip·전체 검사·운영 절차`

---

## 자체 점검 (작성자)

- Codex 교차 검증 1차(2026-12-02, 24건) 반영: 주소 29개 집합 대조·치료 이름 대조(Task 4·8) · 규칙 정본 `ad-rules.json` 과 PHP 판정을 Task 2 로 앞당김 · **Task 9A 신설(게시를 막는 서버 검사)** · 칼럼 검토 대기(Task 10) · 원장·검토자 메타 연결(Task 5·9) · 비급여표 열(Task 9) · 고정 커밋 받는 절차·유출 시험 자료 경로·외부 ID 대조·이미지 허용 목록·댓글 닫기(Task 1) · verify 부작용 실질 검사(Task 11).
- 설계서 대응: §2 실패 조건(Task 1 유출·Task 2 광고·Task 11 verify) · §4 사이트맵(Task 4·8) · §5 템플릿 T1(Task 6)·T2~T5(Task 7)·T6(가져온 그대로 — Task 1 시험) · §6 규칙 7~10(Task 9) · §6A(Task 2·9·9A·10·11) · §7(Task 6) · §8 레인(Task 5·8·11) · §9 표 각 행(Task 1·3·5·7·8·10·11) · §10 0단계(Task 0·1)·1단계(Task 2~11). 범위 밖: 진료 원고 26쪽·오픈·측정.
- 가져온 기능 중 손대지 않고 시험만 통과시키는 것: 권한·원장 승인(Roles·ApprovalGuard·ReviewAudit), 페이지 메타·편집 패널, 팝업, 블록 잠금, 게시판 템플릿, `build-zip`·`probe-cafe24`·`gate-target`.
- 대표·병원 답을 기다리는 값은 코드에 지어 넣지 않는다: 대표자 이름, 김한영 원장 페이지, 비급여표 운영 게시, 로고 색, 칼럼 허용 분류.

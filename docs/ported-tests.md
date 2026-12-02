# 가져온 시험 가운데 지운 것

본보기 저장소에서 가져온 시험 중 이 병원에 없는 규칙·기능에 묶인 것을 지웠다. 같은 동작은 치과 기준 새 시험으로 본다.

- 진료시간: 옛 규칙(월요일·마지막주 일요일 휴진, 공휴일 오전 진료, 일요일 진료 원장) → `kplant-core/tests/hours-dental.test.php`
- 옛 주소: sub0X·/m/ → `kplant-core/tests/redirects.test.php`(새로 씀)·`tests/unit/redirects-csv.test.ts`
- 상담 게시판(KBoard)·상담 글 자동 삭제: 기능을 가져오지 않음(설계서 §2·§9)
- 다국어: 가져오지 않음
- 옛 블로그 사본에 묶인 칼럼 도구 시험(tools/column-sync/tests 의 cli·rss·sync·naver) → PHP `columns-sync.test.php` 와 `golden`

## PHP 시험 블록

| 파일 | 시험 이름 |
|---|---|
| hours-render.test.php | 바 문구 — 진료일(점심 있음·없음), 휴진일(사유·사유 없음), 공휴일 진료일(공휴일명 없음) |
| hours-render.test.php | 표 — 기본값: 화~금 / 토·일·공휴일 / 휴진 매주 월요일 · 매월 마지막주 일요일 |
| hours-render.test.php | 표 — 설정이 바뀌면 묶음도 다시 계산(떨어진 요일·다른 토요일·공휴일 휴진·휴진 요일 여럿·마지막주 일요일 끔) |
| hours-render.test.php | 표 — 공휴일 시간이 어느 요일과도 다르면 따로 줄, 일요일이 휴진 요일(closedWeekdays)이면 마지막주 일요일은 쓰지 않음, 월요일 진료 |
| hours-render.test.php | 표 — mondayHolidayPolicy=closed(기본): 2027-03-01(월·3·1절) 휴진, 휴진 줄 "매주 월요일 · 매월 마지막주 일요일" 그대로 |
| hours-render.test.php | 표 — mondayHolidayPolicy=open: 2027-03-01(월·3·1절) 공휴일 시간 진료와 같게 휴진 줄 "매주 월요일(공휴일이면 공휴일 진료시간)" |
| hours-render.test.php | 표 — mondayHolidayPolicy=open 이어도 공휴일 시간이 없으면(공휴일 휴진) 월요일에 단서를 붙이지 않는다 |
| hours-render.test.php | 표 — 휴진 요일이 아니고 세션만 빈 요일(수)은 공휴일이면 공휴일 시간 진료 → 단서, 휴진 요일(월)은 단서 없음, 요일순 |
| hours-render.test.php | 표 — 일요일이 세션만 비어 있으면(휴진 요일 아님) 공휴일 단서를 달고, 마지막주 일요일은 공휴일이어도 휴진이라 그 줄을 남긴다 |
| hours-render.test.php | 블록 kplant/today-bar·kplant/hours-table 이 서버 렌더로 등록되고, 사유의 HTML 은 이스케이프된다 |
| hours-render.test.php | 표 — 기본값: 휴진 줄 바로 앞에 "일요일 진료 | 매주 일요일 손지현 원장 · 매월 마지막주 일요일 휴진"(대표 2026-11-26), 요일 묶음(weeklyRows)은 그대로 |
| hours-render.test.php | 표 — 일요일 진료 원장: 빈 값이면 줄 없음 · 일요일이 휴진 요일이거나 세션이 없으면 줄 없음 · 값은 이스케이프 · 휴진 줄이 없으면 맨 뒤 |
| hours-render.test.php | 옵션 sundayDoctor 가 블록 표·llms.txt 에 같은 글자로 반영된다(관리 화면 저장값 = 옵션) |
| hours-rules.test.php | 2026-11-17(화) → 09:00~13:00 · 14:00~18:00 진료(점심 13~14시) |
| hours-rules.test.php | 2026-11-16(월) → 휴진 "정기 휴진(월요일)" |
| hours-rules.test.php | 2026-11-22(일, 마지막 아님) → 09:00~13:00 진료 |
| hours-rules.test.php | 2026-11-29(일, 그달 다섯 번째 = 마지막 일요일) → 휴진 "정기 휴진(마지막주 일요일)" |
| hours-rules.test.php | 2026-12-27(일, 그달 네 번째이자 마지막 일요일) → 휴진 |
| hours-rules.test.php | 2026-12-20(일, 네 번째지만 마지막 아님) → 09:00~13:00 진료 |
| hours-rules.test.php | 2026-12-25(금, 기독탄신일) → 공휴일 시간 09:00~13:00, reason = 공휴일 이름 |
| hours-rules.test.php | 기본 설정 키(계획 인터페이스) — weekly 1~7, holidayHours, closedWeekdays=[1], closeLastSunday=true, mondayHolidayPolicy=closed, exceptions, doctorsByDate, sundayD |
| hours-rules.test.php | sundayDoctor 옵션 — 문자열이면 정리해 교체(빈 값 = 표시 안 함), 문자열 아님·UTF-8 아님은 기본값 |
| hours-rules.test.php | 월요일 공휴일(2026-03-02 대체공휴일(3·1절)) → 휴진(mondayHolidayPolicy=closed) / open 으로 바꾸면 공휴일 시간 |
| hours-rules.test.php | 마지막주 일요일이 공휴일이어도 휴진이 우선(정기 휴진 > 공휴일 진료) / closeLastSunday=false 면 진료 |
| hours-rules.test.php | 토요일 공휴일(2026-10-03 개천절) → 공휴일 시간 09:00~13:00 |
| hours-rules.test.php | forDate 는 어느 시간대의 시각을 받아도 서울 날짜로 판정(UTC 2026-11-16 15:30 = 서울 11-17 화) |
| hours-rules.test.php | doctorsByDate — 진료일엔 담당 의사, 휴진일엔 null |
| hours-rules.test.php | M1 재현 3건 — 중첩 값이 잘못돼도 기본값으로 복구(경고 없음): weekly 문자열 / 세션 from 배열 / closeLastSunday null |
| hours-rules.test.php | 정상적인 빈 세션 목록([])과 false 는 보존 — 수요일 휴진·공휴일 휴진·정기 휴진 요일 없음·마지막 일요일 진료 |
| hours-rules.test.php | 키별 형식 오류는 그 부분만 기본값 — 세션(HH:MM·from<to·목록), closedWeekdays(1~7 정수), closeLastSunday(bool), mondayHolidayPolicy(closed|open) |
| hours-rules.test.php | M2 — 세 날짜 맵 키에 NUL·끝 줄바꿈·전각 숫자가 있어도 Store::config() 가 멈추지 않고 그 항목만 버림 |
| jobs.test.php | Jobs — 예약 등록: 두 작업 모두 있음 · 상담 daily 03:40 KST · 칼럼 twicedaily 10:10/22:10 KST · 두 번 불러도 그대로(중복 0) |
| jobs.test.php | Jobs — 반복이 다르면(예: 예전 매시) 바로잡음 · 비활성화(uninstall) 때 둘 다 지움 · 다음 요청 init 에서 다시 생김 |
| jobs.test.php | Jobs::shouldKick·overdue — DISABLE_WP_CRON 서버에서 15분 넘게 밀린 작업만, 10분에 한 번, 방문 요청만 |
| jobs.test.php | Jobs::runRetention — KBoard 꺼짐·남은 상담 글 0 → 건너뜀 · KBoard 켜짐 + 상담 게시판 없음 → 실패(조용히 0건 아님) · 기록은 옵션에 |
| jobs.test.php | Jobs::runRetention — 시험 상담 게시판: 성공 "삭제한 상담 글 N건" = Retention::run 과 같은 규칙(작성 + 90일 지난 글만 지움) |
| jobs.test.php | Jobs — 같은 작업이 도는 중(잠금)이면 시작하지 않고 기록도 덮지 않음 · 중간에 끊기면 "중간에 멈춤" 기록·잠금 풀림 |
| jobs.test.php | 설정 화면 — "자동 작업" 표(두 작업·지금 실행·칼럼 자동 게시) · 크론 비밀값 없음 · 외부 호출 경로(POST /kplant/v1/consult/retention) 닫힘 |
| jobs.test.php | Jobs::rows — 화면·알림판 공용 줄: 이름·다음 예정·마지막 실행·결과·실행 방식 |
| redirects.test.php | CSV — 열 from_path,from_query,to_path · 행을 읽는다 · from/to 모두 / 로 시작 |
| redirects.test.php | 계획 Step 2 — sub04_00 → /implant/ · 공지 상세 idx=5566 → /notices/ · /m/sub/sub03_01.html → 영유아검진 · /implant/ → null |
| redirects.test.php | 숨김 4쪽 — sub02_06 → 비급여 · sub03_02 → 상담 · sub04_01·sub04_02 → 발달 허브가 없어져 홈(병원 의견 2026-11-19) |
| redirects.test.php | 공개 목적지 규칙 — 대상 페이지를 비공개로 바꾸면 match 가 그 1차 허브로, 허브도 비공개면 / 로(되돌리면 다시 대상) |
| redirects.test.php | 게시판 대상 — 공지 게시 글 0건(목록 닫힘)이면 /notices/ 대신 소속 허브 /about/ 로 |
| rev1.test.php | ① 1차 허브 7개 — 발달·언어 없음, 순서 = 병원소개·진료안내·임플란트·영유아검진·알레르기·성인·건강정보 |
| rev1.test.php | ② 홈 진료 타일 — 키·사춘기·성조숙증 맨 앞(강조 is-featured), 다음 치아교정 → 알레르기 → 온가족 접종·내과, 말 늦음·발열 없음 |
| rev1.test.php | ③ 진료시간 요약 = Store 설정에서 계산 — "일요일·공휴일 진료 · 매주 월요일 휴진 · 매월 마지막주 일요일 휴진" |
| rev1.test.php | ③ 맨 위 띠·홈 체크 목록(kplant/topbar-note) = 요약 그대로 — "월요일 휴진" 포함 |
| rev1.test.php | ③ llms·진료시간 표 줄에도 월요일 휴진(같은 Store 설정) |
| rev1.test.php | ⑤ 단추 — 값이 없으면 네이버·카카오 단추 0·전화 1, 상담 게시판·/consult/ 단추 없음 |
| rev1.test.php | 퀵바 유튜브·블로그 — 병원 채널·블로그(config/clinic.php youtube·blog, 대표 지시 2026-11-23) · 진료시간 다음 · 새 창 · rel noopener · 공식 로고 · 하단 바에는 없음 |
| rev1.test.php | ③ 요약 = 표와 같은 판정(공휴일에도 쉬는 요일만 "(공휴일 포함)") — 섞인 설정 조합(agy Neon P2 2026-11-25) |
| schema.test.php | 주간 openingHoursSpecification — 화~금 두 세션·토일 오전, 월요일(정기 휴진) 없음 |
| schema.test.php | kplant_now=2026-11-17 10:00 KST — 11-29(마지막주 일요일) opens=closes=00:00, 12-27 휴진, 12-25·2027-01-01 공휴일 시간 |
| schema.test.php | 공휴일이 정기 일정과 같거나(일요일 설날) 정기 휴진 월요일이어도 공휴일이면 넣는다 — 2027-02 |
| schema.test.php | 수정 8 결정 2 — 해석된 본문(동기화 패턴 안 포함)에 다른 글·댓글·사용자 프로필·사이트 설정·외부 주소를 그리는 블록·짧은 코드·블록 연결이 있으면 검토 기록을 붙일 수 없다: core/query(공지 제목)를 원장이 REST 게시 → 기록 없음 / latest |
| sealable.test.php | 수정 9 결정 1 — 허용 목록 = 필요한 최소 13개(T1~T5 패턴·dev 시드·설계서 §5 가 쓰는 서버 렌더 블록 + 명시 예외), 짧은 코드 허용 목록은 비어 있다 / 뺀 25개는 설치본에 등록된 서버 렌더 블록이다(시험이 뜻을 가짐) |
| served-output.test.php | 수정 12 C8-1 파생(Codex §3 1054·1056·1060) — 루프 안에서만 [kboard_latest] 를 덧붙이거나·목록 밖 서버 렌더 블록을 그리거나·루프 밖에서만 빈 값을 내는 필터: 승인 렌더가 실제 화면과 같은 메인 질의·루프 안이라 실행이 보인다 |
| served-output.test.php | 수정 12 C8-1 파생(Codex §3 1058) — 로그인이면 빈 값·익명이면 [kboard_latest] 실행(각주 안): (수정 13) 승인 계산은 고정 문맥(익명·요청 인자 없음)이라 원장이 로그인해 게시해도 실행이 보인다 → 처음부터 검토 불가(기록 0·"" |
| served-output.test.php | 수정 12 C8-1 파생(Codex §3 1064) — 감시 훅(pre_do_shortcode_tag)을 거치지 않고 KBoard 짧은 코드 함수를 직접 부르는 필터: 직원 KBoard 글 제목이 든 화면을 원장이 승인(로그인 공개 화면 111) → 직원 글 제목 변경 |
| served-output.test.php | 수정 13 C9-1 B(Codex KBoard 임의 쿼리) — 승인 페이지 본문에 KBoard 최신 글(짧은 코드 함수 직접 — 공급 KBUrl 이 $_GET 을 게시판 링크에 다시 넣는다): 깨끗한 주소 익명 111 → ?utm_source=qa13 익명 1회: 그  |
| served-output.test.php | 수정 13 Ruling 2 고정 문맥 — C9-1 다른 문: KBoard 링크에 $_GET 이 들어가는 승인 페이지(짧은 코드 함수 직접)를 원장이 승인 → 지문 캐시가 빗나간 때(세대) 익명 REST GET /wp/v2/pages/{id}?utm_source=x ·  |
| served-output.test.php | 수정 14 C10-2 B(Codex env10·collection10·edges10·session10) — 본문에 KBoard 게시판 목록(공급 kboard_builder — 데스크톱 5·모바일 2, 조회순 ≠ 최신순)이 붙는 원장 승인 페이지: 지문 캐시가 빗나간 때 |
| served-output.test.php | 수정 16 과잉 차단 없음 — 시드 원장 승인 페이지(T2·T3 예방접종 주의사항·T4 검사 안내·T5 병원 허브·T5 원장·허브 성장·미디어 그림 5장 — lazy 순번 auto sizes) 본문을 원장이 게시: 익명·직원·원장 × 데스크톱·모바일 공개 111 · 승 |
| theme-blocks.test.php | 수정 3 결정 2 — 테마 kplant 블록(Task 7 이 등록한 21개 + Task 8 템플릿 블록 5개 + 상담·예약 안내 1개 + 의료진 카드 1개 + 외국어 번역 안내 1개 + 외국어 원천 블록 2개(kplant-core I18n\Cells — source-t |

## 화면 시험(e2e) — 3단계에서 뺀 것·고친 것 (2026-12-03)

본보기의 화면 시험 182개 가운데 이 병원에 없는 기능만 다루는 것을 뺐다. 남은 시험은 기대값을 이 병원 값으로 바꿨다.

| 파일 | 뺀 시험 | 이유 |
|---|---|---|
| doctors-fix.spec.ts(파일 삭제) | 의료진·진료시간·원장 이력 원고 반영(폭 3개 × 4쪽), 제증명 수수료 | 본보기 병원의 원고 수정 회차 전용. 제증명 쪽 없음(병원 답: 제증명표 없음) |
| editor-blocks.spec.ts(파일 삭제) | 외국어 진료시간·예방접종 수정안 편집기 | 외국어 쪽 없음 |
| crawl.spec.ts | 다음 웹마스터도구 인증 줄 | 그 설정 화면을 옮기지 않음 |
| hours.spec.ts | 일요일 진료 원장 | 일요일 휴진 |
| layout.spec.ts | 비교표 묶음 안내(R06), 홈 진료 타일 순서 | 본보기 병원의 검사·진료 과목 전용 |
| served-output.spec.ts | 게시판 플러그인 짧은 코드·목록을 쓰는 통제 시험 4개 | 게시판 플러그인을 쓰지 않음(상담은 네이버 예약·카카오톡·전화) |
| jobs.spec.ts | 상담 글 자동 삭제 예약 | 상담 게시판 없음 — 예약 작업은 칼럼 1개 |
| popups.spec.ts | 외국어 홈에는 팝업 없음 | 외국어 쪽 없음(홈만·다른 쪽 없음은 남김) |

새로 넣은 것: `tests/e2e/kplant.spec.ts`(홈 사이트 이름·Dentist·원장 3명, 진료 상세 24쪽의 부작용 구역·금지 표현 0, 비급여표 41줄과 직원 화면, 옛 주소 301, 게시 검사 — 금지 표현·부작용 구역 없는 진료 상세·예약 게시·블록 속성).
시험 도우미 `dev/mu-plugins/kplant-compat-gate.php`: PublishPress Revisions 4.3.6 이 수정안 만들기 링크에 nonce 를 요구해, 관리 화면 링크와 같은 nonce 를 내주는 길을 넣었다(로컬 전용).


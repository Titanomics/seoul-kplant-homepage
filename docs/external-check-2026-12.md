# 외부 상태 확인 (2026-12-02, 계획 Task 0)

| 항목 | 값 | 출처 | 확인 |
|---|---|---|---|
| 워드프레스 최신판 | 7.1.5 | https://api.wordpress.org/core/version-check/1.7/ | 2026-12-02 직접 |
| Rank Math SEO | 1.0.283 (2026-11-25 갱신, tested 7.1.5, PHP ≥ 7.4) | wordpress.org 플러그인 API `seo-by-rank-math` | 직접 |
| PublishPress Revisions(`revisionary`) | 4.3.6 (2026-11-25 갱신, tested 7.1.5, PHP ≥ 8.2) | wordpress.org 플러그인 API | 직접 |
| `@wp-playground/cli` | 최신 3.1.67 (본보기 고정 3.1.64 — 본보기 판으로 시작) | `npm view` | 직접 |
| Playwright · vitest · tsx | 최신 1.65.2 · 5.1.2 · 4.23.15 (본보기 1.65.0 · 5.1.0 · 4.23.15) | `npm view` | 직접 |
| 이 PC | Node v24.15.0, pnpm 은 PATH 에 없음 → `corepack pnpm`(package.json 의 `packageManager` 판) | 실행 | 직접 |
| 도메인 | `seoulkplant.kr` 네임서버 = ns1·ns2.cafe24.com / .co.kr, A 222.122.198.190 | `nslookup` | 직접 |
| 병원 블로그 RSS | 200, 33건, 분류 치아건강컬럼 27·개원소식 4·케이플란트 story 1·진료공지 1 | https://rss.blog.naver.com/seoulkdent.xml | 직접 |
| 카페24 뉴매니지드 워드프레스(PHP 8.4 신청·무료 SSL·자동 백업 7일·웹방화벽 예외 불가·`DISABLE_WP_CRON`) | 본보기 runbook 의 2026-11-25~29 확인값 | 본보기 `docs/runbook-cafe24.md` §3-1·§6 | **이번에 다시 읽지 않음** — 운영 설치 계획 때 다시 확인 |
| 의료법 56조 ② 각 호 ↔ 설계서 §6A | "표 1→②2호, 2~14→같은 번호, 15→②1호, 포괄 조항 ②15호" | Codex 교차 검증(2026-12-02, 국가법령정보센터 현행본 대조라고 보고) | **작성자 직접 원문 대조 못 함**(law.go.kr 본문이 스크립트로 그려져 curl 로 안 읽힘) — 오픈 전 사람 확인 |
| 의료법 57조(사전심의) 대상 여부 · 45조(비급여 고지) 게시 항목 | 미확인 | — | **남음** — 오픈 전 확인(병원 자체 홈페이지의 심의 대상 여부, 제증명 수수료 게시) |

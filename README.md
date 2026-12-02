# 서울케이플란트치과 홈페이지

카페24 뉴매니지드 워드프레스 기반 GEO 다중 페이지 사이트(비공개 저장소). 운영 배포는 대표 허락 뒤.

- 기존 사이트: https://seoulkplant.kr/
- 설계서: docs/superpowers/specs/2026-12-02-kplant-geo-multipage-design.md
- 구현 계획: docs/superpowers/plans/2026-12-02-kplant-wordpress-foundation.md
- 운영 설치 절차: docs/runbook-cafe24.md
- 병원 원자료: materials/raw/ (git 밖, 원본 보관) · 웹용 사본 materials/web/(허용 목록 approved.json)

## 로컬에서 보기

```
corepack pnpm install
corepack pnpm dev          # http://127.0.0.1:9412 (관리자 admin / password)
node tools/shot.mjs reports  # 화면 캡처 → reports/
```

## 원고

- 진료 원고 자료: tools/manuscripts/clinic-data.mjs (사실의 원천 = 기존 홈페이지·병원 원고)
- `corepack pnpm manuscripts` → content/pages/*.md 와 content/rendered.json(로컬 미리보기가 쓰는 렌더 결과)
- 원고는 의료광고 금지 표현(kplant-core/config/ad-rules.json)과 부작용 구역 검사를 통과해야 만들어진다. 운영에서는 초안 → 원장 승인 뒤 공개.

## 검사

- **로컬 전체 검사(완료 증거)**: `corepack pnpm check:all` — 단위(vitest) → 배포 zip → Playground → 시험 콘텐츠 → PHP 시험 → e2e 전체 → 새 Playground → verify, 끝에 단계별 표와 종료 코드 하나(전부 통과 = 0). GitHub Actions 는 쓰지 않는다.
- 자동 작업(칼럼 자동 등록)은 워드프레스 안 예약 작업(kplant-core `Jobs`)이 돈다.
- 운영 쓰기(zip 업로드·초안 생성 도구의 운영 주소 실행)는 관문(.claude/gates.json)이 막는다 — 설치 담당자가 직접 한다.

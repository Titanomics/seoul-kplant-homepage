<?php
/**
 * Plugin Name: kplant-core
 * Description: 서울케이플란트치과 자체 기능(진료시간·구조화 데이터·페이지 메타·권한·주소·상담 바로가기·칼럼 자동 등록·홈 팝업).
 * Version: 0.1.0
 * Requires at least: 6.7
 * Requires PHP: 8.2
 * License: GPL-2.0-or-later
 */

defined( 'ABSPATH' ) || exit;

// src/ 아래 클래스: Kplant\Core\Foo\Bar → src/Foo/Bar.php
spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'Kplant\\Core\\';
		if ( 0 !== strncmp( $class, $prefix, strlen( $prefix ) ) ) {
			return;
		}
		$file = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( is_file( $file ) ) {
			require $file;
		}
	}
);

// 활성화 시: 역할·카테고리(Task 3) → 고유주소·재작성 규칙·허브 상태(Task 9 — 카테고리가 먼저 있어야 한다).
register_activation_hook( __FILE__, array( Kplant\Core\Roles::class, 'install' ) );
register_activation_hook( __FILE__, array( Kplant\Core\Routes::class, 'install' ) );
register_activation_hook( __FILE__, array( Kplant\Core\Jobs::class, 'install' ) );      // 예약 작업 2개(2026-11-29 — GitHub Actions 대신)
register_deactivation_hook( __FILE__, array( Kplant\Core\Jobs::class, 'uninstall' ) );

// 활성화 시: 사이트 이름을 병원 이름으로(워드프레스 기본 이름 "My WordPress Website" 등 — 한 번만, 그 뒤에는 설정 → 일반에서 고친 값을 건드리지 않는다).
register_activation_hook(
	__FILE__,
	static function (): void {
		if ( '1' === get_option( 'kplant_blogname_set', '' ) ) {
			return;
		}
		$info = Kplant\Core\Schema\Graph::clinicInfo();
		update_option( 'blogname', (string) $info['name'] );
		update_option( 'kplant_blogname_set', '1', false );
	}
);

Kplant\Core\Roles::register();
Kplant\Core\PublishGuard::register(); // 게시·승인 서버 검사 — 의료광고 금지 표현·부작용 구역(Task 9A)
Kplant\Core\ApprovalGuard::register();
Kplant\Core\Hours\Render::register(); // 블록 kplant/today-bar·kplant/hours-table(Task 5)
Kplant\Core\Fees::register();         // 비급여 진료비 — 관리 화면(직원 바로 수정)·블록 kplant/fees-table
Kplant\Core\Hours\Admin::register();  // 관리자 메뉴 `진료시간`(Task 5)
Kplant\Core\Sources::register();      // 고정 페이지 공개 원천 의존성 해석기(Task 6 수정 7 결정 2) — PageMeta 보다 먼저(같은 훅에서 기억을 먼저 비운다)
Kplant\Core\Fingerprint::register();  // 출력 지문 — 공개 화면 결과·관찰한 의존성·세대 캐시(Task 6 수정 10)
Kplant\Core\Seal::register();         // 원장 승인 지문(Task 6 수정 7 결정 1, 수정 10 지문 형식 2)
Kplant\Core\PageMeta::register();     // 페이지 메타·검토 자동 기록·블록 kplant/review-badge·REST kplant/v1/pages/by-path(Task 6)
Kplant\Core\LiveSeal::register();     // 공개 판정 = 실제로 보낸 화면 — 출력 버퍼·영역 표식·승인 지문 비교·검토 표시 넣기/지우기(Task 6 수정 12)
Kplant\Core\ReviewAudit::register();  // 재승인 필요 페이지 목록 — 도구 → 원장 검토 점검·wp kplant review-check(Task 6 수정 10 결정 5)
Kplant\Core\EditorPanel::register();  // 편집기 패널 "의학 정보"(Task 6)
Kplant\Core\EditorBlocks::register(); // 편집기에서 kplant 자동 블록을 실제 모양으로(ServerSideRender) + 직원은 옮기기·지우기 잠금(2026-11-27)
Kplant\Core\Schema\Graph::register(); // Rank Math JSON-LD 한 @graph — MedicalClinic·Physician·MedicalWebPage·DefinedTermSet(Task 6)
Kplant\Core\Nav::register();          // 게시된 페이지 계층 → 메뉴·브레드크럼·형제 이동, 공개 목적지 규칙(Task 7)
Kplant\Core\Columns\Meta::register(); // 칼럼 글 메타 계약 kplant_naver_log_no·kplant_imported_at(Task 8 — 값 쓰기는 Task 12)
Kplant\Core\Columns\Rest::register(); // 칼럼 수신 API kplant/v1/columns/state·attempt·import, media/import — 서버 잠금·중복 방지(Task 12). 이 PC 에서 pnpm column-sync 로 돌릴 때만 쓴다
Kplant\Core\Routes::register();       // 고유주소·/notices/·/columns/ 목록·옛 /category/ 301·빈 게시판 404·빈 허브 비공개(Task 9)
Kplant\Core\Crawl::register();        // robots.txt(봇 11개·Sitemap 2줄)·llms.txt(Task 9)
Kplant\Core\Redirects::register();    // 옛 주소 301 — config/redirects.csv(PC /sub/·모바일 /m/·공지 상세), 404 요청만·공개 목적지 규칙(Task 10)
Kplant\Core\Jobs::register();              // 예약 작업(WP-Cron): 상담 글 자동 삭제 매일 03:40 · 칼럼 자동 등록 10:10·22:10 KST + 마지막 실행 표시(2026-11-29 — GitHub Actions 대신)
Kplant\Core\Settings::register();          // 설정 > kplant-core 설정: 자동 작업·상담 바로가기·다음 인증 줄
Kplant\Core\Comments::register();           // 워드프레스 기본 댓글·핑백 늘 닫힘(기존 글 포함, 설정 → 토론 기본값 closed) — 봇 댓글로 이름·이메일·IP 수집 막기(2026-11-25)
Kplant\Core\Emoji::register();              // 코어 이모지 스크립트·s.w.org 요청 끄기 — 처리방침 "외부 요청·쿠키 없음" 전제(2026-11-25)
Kplant\Core\Popups::register();             // 홈 팝업(2026-11-27): 관리 메뉴 `팝업`(직원 바로 게시) · 한국어 홈에만 · 기간·금지 표현 검사 · 쿠키 없음(오늘 하루 = 기기 localStorage 날짜만)

<?php
/**
 * Task 7 수정 3 — 테마 kplant 블록과 원장 검토 기록(Task 6 수정 8 SEALABLE_BLOCKS)·다른 페이지 제목 원천. `pnpm test:php`
 *
 * ① 결정 2(코디네이터 결정 — 관련 페이지는 탐색 장치라 템플릿으로, 예약·전화·출처도 템플릿으로 옮겨 설계서 순서 유지, 허용 목록 추가 없음):
 *    - 테마 kplant 블록은 하나도 허용 목록에 없다 → 본문에 넣으면 검토 불가(닫힌 쪽).
 *    - T2 본문(kplant_t2_markup — FAQ 까지)은 원장이 게시하면 검토 표시가 붙고, 관련·예약·전화·출처는 템플릿(page.html)이 그 페이지 화면에 그린다.
 *    - 출처(kplant_sources)는 검토 대상 메타 — 템플릿에서 그려도 바뀌면 검토 표시가 빠진다.
 * ② 다른 페이지 제목 = Nav 색인의 게시본 행(코디네이터 결정 — get_page_by_path 는 상태 조건이 없어 같은 부모·같은 슬러그의 직원 초안을 집을 수
 *    있다): 관련 페이지·홈 FAQ 링크(faqLink)·브레드크럼에서 직원 같은 슬러그 초안의 제목이 나오지 않는다. 시험은 먼저 "덫이 걸렸는지"
 *    (get_page_by_path 가 그 초안을 돌려주는지)를 확인하고 판정한다.
 *
 * schema.test.php(이 파일보다 먼저 불러온다 — 러너가 이름순)·nav.test.php 의 도우미를 쓴다. 만든 글은 시험마다 지우고, 시드 페이지 슬러그를
 * 잠시 비키면 끝에 되돌린다.
 */

use Kplant\Core\Nav;
use Kplant\Core\Sources;

/** kplant-core 가 등록하는 kplant 블록(허용 목록 안 — 오늘 진료 바·진료시간 표·검토 배지). 그 밖의 kplant/* = 테마 블록(Task 7). */
const KPLANT_T7F3_CORE_BLOCKS = array( 'kplant/today-bar', 'kplant/hours-table', 'kplant/review-badge' );

/** 직원(staff1)이 REST 로 초안 고정 페이지를 만든다(슬러그 없음 — 초안은 비어 있다). */
function kplant_t7f3_staff_draft( string $title ): int {
	$r = kplant_t6_rest_req_as( 'staff1', 'POST', '/wp/v2/pages', array( 'title' => $title, 'status' => 'draft' ) );
	assert_same( 201, $r->get_status(), '직원 초안 ' . wp_json_encode( $r->get_data()['message'] ?? '' ) );
	return (int) $r->get_data()['id'];
}

/**
 * 직원이 자기 초안의 슬러그·부모(·메뉴 순서)를 바꾼다 — 관리 화면 페이지 목록 "빠른 편집"(admin-ajax inline-save → edit_post → wp_update_post)과 같은
 * 저장 함수. 초안은 슬러그 중복 검사를 건너뛴다(wp_unique_post_slug — draft·pending 은 받은 값 그대로). REST(블록 편집기)는 초안 슬러그도 게시본처럼
 * 중복을 피하지만(class-wp-rest-posts-controller.php create·update), 이 저장 함수는 아니다.
 */
function kplant_t7f3_staff_move( int $id, string $slug, int $parent, int $menu_order = 0 ): void {
	$r = kplant_t6_as( 'staff1', static fn() => wp_update_post( array( 'ID' => $id, 'post_name' => $slug, 'post_parent' => $parent, 'menu_order' => $menu_order ), true ) );
	assert_same( $id, $r, '직원 초안 옮기기 ' . ( is_wp_error( $r ) ? $r->get_error_message() : '' ) );
	$post = get_post( $id );
	assert_same( array( 'draft', $slug, $parent ), array( $post->post_status, $post->post_name, (int) $post->post_parent ), '직원 초안 — 같은 부모·같은 슬러그(초안 그대로)' );
}

/** 덫 확인: 워드프레스 get_page_by_path 가 이 경로에서 직원 초안을 돌려준다(상태 조건 없음 — 이 상태에서 판정해야 시험이 뜻을 가진다). */
function kplant_t7f3_assert_trap( string $path, int $draft, int $published ): void {
	$found = get_page_by_path( $path, OBJECT, 'page' );
	assert_same( $draft, $found instanceof WP_Post ? (int) $found->ID : 0, "덫 — get_page_by_path('$path') 는 직원 초안($draft)을 돌려준다(게시본 $published 아님)" );
	assert_same( true, Nav::isPublic( $path ), "덫 — '$path' 는 게시본이 있어 공개" );
}

/** $id 의 단일 화면에서 템플릿 블록 하나를 그린다(page.html 이 그리는 것과 같은 블록·문맥). */
function kplant_t7f3_template_block( int $id, string $name ): string {
	return kplant_t6_on_screen(
		$id,
		static fn() => render_block(
			array(
				'blockName'    => $name,
				'attrs'        => array(),
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			)
		)
	);
}

test(
	'수정 3 결정 2 — 테마 kplant 블록(Task 7 이 등록한 21개 + Task 8 템플릿 블록 5개 + 상담·예약 안내 1개 + 의료진 카드 1개 + 외국어 번역 안내 1개 + 외국어 원천 블록 2개(kplant-core I18n\Cells — source-table·hours-line) = 31개)은 허용 목록에 없다: 본문에 넣으면 block:kplant/… 로 검토 불가(심어 둔 승인도 출력에서 0·빈 값). 의료진·관련 페이지·예약·전화·출처는 본문이 아니라 템플릿 page.html 이 그린다',
	function () {
		$theme = array_values( array_filter( array_keys( WP_Block_Type_Registry::get_instance()->get_all_registered() ), static fn( string $n ): bool => str_starts_with( $n, 'kplant/' ) && ! in_array( $n, KPLANT_T7F3_CORE_BLOCKS, true ) ) );
		sort( $theme );
		// Task 8: 템플릿 전용 블록 5개 추가(asof·profile-links — page.html, child-list — page-hub.html, post-meta·post-prev-next — single.html). 본문 금지 규칙 그대로.
		// 수정 1차(2026-11-19): consult-guide — 템플릿 page-consult(/consult/ 상담·예약 안내) 전용.
		// 수정 2차: doctor-cards — page.html 전용, Sources::SEALABLE_BLOCKS는 그대로.
		// 외국어 쪽(2026-11-26): lang-note — 템플릿 page-lang 전용(번역 안내·한국어 쪽 링크), 본문 금지 규칙 그대로.
		// kplant-core I18n\Cells 의 source-table·hours-line 은 외국어 원고 본문에 쓰지만 허용 목록 밖 → 그 쪽은 원장 승인 지문을 찍을 수 없다(외국어 쪽은 검토 배지 없음 — 대표 결정).
		assert_same( 31, count( $theme ), '테마 kplant 블록 수 ' . implode( ',', $theme ) );
		$template = (string) file_get_contents( get_theme_file_path( 'templates/page.html' ) );
		$at       = array_map( static fn( string $n ): int|false => strpos( $template, "<!-- wp:$n /-->" ), array( 'post-content {"layout":{"type":"constrained"}}', 'kplant/doctor-cards', 'kplant/related', 'kplant/cta', 'kplant/sources', 'kplant/prev-next' ) );
		assert_same( false, in_array( false, $at, true ), 'page.html — 본문 뒤 관련·예약·전화·출처·이전/다음 ' . wp_json_encode( $at ) );
		$sorted = $at;
		sort( $sorted );
		assert_same( $sorted, $at, 'page.html — 본문 → 관련 → 예약·전화 → 출처 → 이전/다음' );
		$made = array();
		try {
			foreach ( $theme as $name ) {
				$id = $made[] = kplant_t6_reviewed_page_with( "<!-- wp:$name /-->" );
				assert_same( array( "block:$name" ), Sources::of( get_post( $id ) )['unresolved'], "$name — 해석 불완전 사유" );
				kplant_t7_assert_lapses_on_output( $id, "$name 본문" );
			}
		} finally {
			kplant_t6_cleanup( ...$made );
		}
	}
);

test(
	'수정 3 결정 2·3 — T2 본문(kplant_t2_markup — FAQ 까지, 로컬 시드 T2 원문)을 원장이 성장 허브 아래 게시 → 검토 배지·reviewedBy·lastReviewed(해석 불완전 없음), 그 화면에 템플릿 관련(같은 허브 게시 하위)·예약·전화·출처 / 출처는 검토 대상 메타 — 관리자가 바꾸면 템플릿 출처는 새 값, 검토 표시 없음',
	function () {
		assert_same( true, function_exists( 'kplant_t2_markup' ) && function_exists( 'kplant_dev_seed_t2' ), 'T2 마크업(테마)·로컬 시드 원문(dev mu-plugin)' );
		$content = kplant_t2_markup( kplant_dev_seed_t2() );
		foreach ( array( 'kplant/related', 'kplant/cta', 'kplant/sources' ) as $tail ) {
			assert_same( false, str_contains( $content, "wp:$tail" ), "T2 본문에 $tail 없음(템플릿)" );
		}
		$r = kplant_t7_rand();
		kplant_t7_with_hub(
			'implant',
			static function ( int $hub ) use ( $content, $r ): void {
				$made = array();
				try {
					$sibling = $made[] = kplant_t7_page( "t7f3-sib-$r", "원장 확인 형제 $r", $hub, 'publish', -100 );
					$c       = kplant_t6_rest_req_as(
						'director1',
						'POST',
						'/wp/v2/pages',
						array(
							'title'      => kplant_t8_name( 't2' ),
							'status'     => 'draft',
							'parent'     => $hub,
							'menu_order' => -99,
							'content'    => $content,
							'meta'       => array(
								'kplant_data_asof' => '2026-11-01',
								'kplant_sources'   => array( array( 'title' => "원장 확인 출처 $r", 'url' => 'https://www.kdca.go.kr/', 'accessed' => '2026-11-01' ) ),
							),
						)
					);
					assert_same( 201, $c->get_status(), '원장 T2 초안 ' . wp_json_encode( $c->get_data()['message'] ?? '' ) );
					$page = $made[] = (int) $c->get_data()['id'];
					$p    = kplant_t6_with( kplant_t6_kst( '2026-11-17 10:00' ), null, static fn() => kplant_t6_rest_as( 'director1', $page, array( 'status' => 'publish' ) ) );
					assert_same( 200, $p->get_status(), '원장 T2 게시 ' . wp_json_encode( $p->get_data()['message'] ?? '' ) );

					assert_same( array(), Sources::of( get_post( $page ) )['unresolved'], 'T2 본문 — 해석 불완전 사유 없음' );
					kplant_t7_assert_review_shown( $page, '2026-11-17', 'T2 본문 원장 게시' );

					$related = kplant_t7f3_template_block( $page, 'kplant/related' );
					assert_same( true, str_contains( $related, "원장 확인 형제 $r" ) && str_contains( $related, 'href="' . esc_url( get_permalink( $sibling ) ) . '"' ), '템플릿 관련 — 같은 허브 게시 하위(제목·주소)' );
					assert_same( false, str_contains( $related, 'href="' . esc_url( get_permalink( $page ) ) . '"' ), '템플릿 관련 — 자기 제외' );
					assert_same( true, str_contains( kplant_t7f3_template_block( $page, 'kplant/cta' ), 'tel:0325422879' ), '템플릿 예약·전화 — 병원 전화' );
					assert_same( true, str_contains( kplant_t7f3_template_block( $page, 'kplant/sources' ), "원장 확인 출처 $r" ), '템플릿 출처 — 페이지 메타' );

					kplant_t6_run_as( 'admin', '2026-11-20', static fn() => update_post_meta( $page, 'kplant_sources', array( array( 'title' => "관리자 미검토 출처 $r", 'url' => 'https://example.org/', 'accessed' => '2026-11-20' ) ) ) );
					assert_same( true, str_contains( kplant_t7f3_template_block( $page, 'kplant/sources' ), "관리자 미검토 출처 $r" ), '관리자 출처 변경 뒤 — 템플릿 출처는 새 값' );
					kplant_t6_assert_no_review_shown( $page, '관리자 출처 변경 뒤 — 검토 표시 없음(출처 = 검토 대상 메타)' );
				} finally {
					kplant_t6_cleanup( ...$made );
				}
			}
		);
	}
);

test(
	'수정 3 — 관련 페이지(템플릿 kplant/related = Nav::related) 제목·주소 = 게시본: 같은 허브에 게시본과 같은 부모·같은 슬러그의 직원 초안(get_page_by_path 가 집는 것, 메뉴 순서 맨 앞)이 있어도 직원 초안 제목 없음',
	function () {
		$r = kplant_t7_rand();
		kplant_t7_with_hub(
			'preserve', // 수정 1차(2026-11-19): 발달·언어 허브 삭제 → 자연치아 허브를 빌린다
			static function ( int $hub ) use ( $r ): void {
				$made = array();
				try {
					// 직원 초안이 먼저(작은 ID) — 슬러그 없이 만들고, 게시본이 생긴 뒤 같은 부모·같은 슬러그·맨 앞 메뉴 순서로 옮긴다.
					$draft   = $made[] = kplant_t7f3_staff_draft( "UNREVIEWED 직원 초안 관련 $r" );
					$current = $made[] = kplant_t7_page( "t7f3-cur-$r", "관련 현재 $r", $hub, 'publish', -100 );
					$target  = $made[] = kplant_t7_page( "t7f3-target-$r", "원장 확인 관련 제목 $r", $hub, 'publish', -99 );
					kplant_t7f3_staff_move( $draft, "t7f3-target-$r", $hub, -101 );
					kplant_t7f3_assert_trap( "preserve/t7f3-target-$r", $draft, $target );

					$list = Nav::related( $current );
					assert_same( array( "원장 확인 관련 제목 $r", get_permalink( $target ) ), array( $list[0]['title'] ?? null, $list[0]['url'] ?? null ), 'Nav::related 첫 항목 = 게시본 제목·주소' );
					$html = kplant_t7f3_template_block( $current, 'kplant/related' );
					assert_same( true, str_contains( $html, "원장 확인 관련 제목 $r" ), '관련 페이지 — 게시본 제목' );
					assert_same( false, str_contains( $html, 'UNREVIEWED' ), '관련 페이지 — 직원 초안 제목 없음' );
				} finally {
					kplant_t6_cleanup( ...$made );
				}
			}
		);
	}
);

test(
	'수정 3 — 홈 FAQ 답 끝 링크(faqLink) 이름 = 게시본 제목: 같은 부모·같은 슬러그의 직원 초안(get_page_by_path 가 집는 것)이 있어도 "{게시본 제목} 안내", 직원 초안 제목 없음',
	function () {
		$r = kplant_t7_rand();
		kplant_t7_with_hub(
			'ortho',
			static function ( int $hub ) use ( $r ): void {
				$slug  = 'infant-checkup'; // 홈 FAQ 5번(HOME_FAQ) 목적지.
				$made  = array();
				$moved = 0;
				try {
					$draft = $made[] = kplant_t7f3_staff_draft( "UNREVIEWED 직원 초안 FAQ $r" );
					// 시드 게시본이 있으면 잠시 슬러그를 비키고, 직원 초안보다 늦은(큰 ID) 게시본을 같은 자리에 만든다.
					$seed = get_posts( array( 'post_type' => 'page', 'post_parent' => $hub, 'name' => $slug, 'post_status' => 'any', 'fields' => 'ids', 'suppress_filters' => true ) );
					foreach ( $seed as $id ) {
						kplant_t7_as_admin( static fn() => wp_update_post( array( 'ID' => (int) $id, 'post_name' => "$slug-hold-$r" ) ) );
						$moved = (int) $id;
					}
					$target = $made[] = kplant_t7_page( $slug, "원장 확인 영유아검진 $r", $hub );
					kplant_t7f3_staff_move( $draft, $slug, $hub );
					kplant_t7f3_assert_trap( "ortho/$slug", $draft, $target );

					$html = Kplant_Theme_Blocks::homeFaq( array(), null );
					assert_same( true, str_contains( $html, "원장 확인 영유아검진 $r 안내" ), '홈 FAQ 링크 — 게시본 제목' );
					assert_same( false, str_contains( $html, 'UNREVIEWED' ), '홈 FAQ 링크 — 직원 초안 제목 없음' );
				} finally {
					kplant_t6_cleanup( ...$made );
					if ( $moved > 0 ) {
						kplant_t7_as_admin( static fn() => wp_update_post( array( 'ID' => $moved, 'post_name' => $slug ) ) );
					}
				}
			}
		);
	}
);

test(
	'수정 3 — 브레드크럼(화면 블록·Rank Math BreadcrumbList 같은 원천) 조상 이름 = 게시본: 조상과 같은 부모·같은 슬러그의 직원 초안(get_page_by_path 가 집는 것)이 있어도 직원 초안 제목 없음',
	function () {
		$r    = kplant_t7_rand();
		$made = array();
		try {
			$draft  = $made[] = kplant_t7f3_staff_draft( "UNREVIEWED 직원 초안 상위 $r" );
			$parent = $made[] = kplant_t7_page( "t7f3-bc-$r", "원장 확인 상위 $r" );
			$child  = $made[] = kplant_t7_page( "child-$r", "원장 확인 하위 $r", $parent );
			kplant_t7f3_staff_move( $draft, "t7f3-bc-$r", 0 );
			kplant_t7f3_assert_trap( "t7f3-bc-$r", $draft, $parent );

			assert_same( array( '홈', "원장 확인 상위 $r", "원장 확인 하위 $r" ), array_column( Nav::breadcrumb( $child ), 'title' ), '브레드크럼 항목' );
			$html = kplant_t6_on_screen( $child, static fn() => render_block( array( 'blockName' => 'kplant/breadcrumb', 'attrs' => array(), 'innerBlocks' => array(), 'innerHTML' => '', 'innerContent' => array() ) ) );
			assert_same( true, str_contains( $html, "원장 확인 상위 $r" ), '화면 브레드크럼 — 게시본 조상 이름' );
			assert_same( false, str_contains( $html, 'UNREVIEWED' ), '화면 브레드크럼 — 직원 초안 제목 없음' );
			$crumbs = kplant_t6_on_screen( $child, static fn() => apply_filters( 'rank_math/frontend/breadcrumb/items', array( array( 'Home', home_url( '/' ) ) ) ) );
			assert_same( array( '홈', "원장 확인 상위 $r", "원장 확인 하위 $r" ), array_column( $crumbs, 0 ), 'BreadcrumbList 원천(Rank Math 항목)' );
		} finally {
			kplant_t6_cleanup( ...$made );
		}
	}
);

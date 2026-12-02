<?php
/**
 * Task 9 — 주소 구조(Routes)·빈 허브 비공개·robots/llms(Crawl). `pnpm test:php`
 * 시험이 만든 글·페이지는 끝에 지운다(이름에 난수). 시드 허브·하위는 읽기만.
 */

use Kplant\Core\Crawl;
use Kplant\Core\Nav;
use Kplant\Core\Routes;

function kplant_t9_as( string $login, callable $fn ): mixed {
	$before = get_current_user_id();
	$user   = get_user_by( 'login', $login );
	if ( ! $user ) {
		throw new Kplant_Assertion_Failed( "시험 계정 없음: $login" );
	}
	wp_set_current_user( $user->ID );
	try {
		return $fn();
	} finally {
		wp_set_current_user( $before );
	}
}

function kplant_t9_rand(): string {
	return strtolower( wp_generate_password( 6, false ) );
}

/** 고정 페이지(계정 $login, 템플릿·본문 선택). */
function kplant_t9_page( string $login, array $args ): int {
	return kplant_t9_as(
		$login,
		static function () use ( $args ): int {
			$id = wp_insert_post( wp_slash( $args + array( 'post_type' => 'page' ) ), true );
			if ( is_wp_error( $id ) ) {
				throw new Kplant_Assertion_Failed( '페이지 만들기 실패: ' . $id->get_error_message() );
			}
			return (int) $id;
		}
	);
}

function kplant_t9_status( int $id ): string {
	clean_post_cache( $id );
	return (string) get_post_status( $id );
}

test( '고유주소 — 글 /%category%/%postname%/, 공지·칼럼 카테고리 주소 = /notices/·/columns/', function () {
	assert_same( '/%category%/%postname%/', get_option( 'permalink_structure' ), '활성화 때 고유주소' );
	foreach ( Routes::BOARDS as $slug ) {
		$term = get_term_by( 'slug', $slug, 'category' );
		assert_same( true, $term instanceof WP_Term, "$slug 카테고리" );
		assert_same( home_url( "/$slug/" ), get_term_link( $term ), "$slug 목록 주소" );
	}
	$uncat = get_term_by( 'slug', 'uncategorized', 'category' );
	if ( $uncat instanceof WP_Term ) {
		assert_same( home_url( '/category/uncategorized/' ), get_term_link( $uncat ), '다른 카테고리는 기본 주소 그대로' );
	}
} );

test( '재작성 규칙 — ^(notices|columns)/?$ · ^(notices|columns)/page/(\d+)/?$ → 카테고리 목록(맨 앞), llms.txt', function () {
	global $wp_rewrite;
	$rules = $wp_rewrite->wp_rewrite_rules();
	$keys  = array_keys( $rules );
	assert_same( 'index.php?category_name=$matches[1]', $rules['^(notices|columns)/?$'] ?? null, '목록' );
	assert_same( 'index.php?category_name=$matches[1]&paged=$matches[2]', $rules['^(notices|columns)/page/(\d+)/?$'] ?? null, '쪽' );
	assert_same( 'index.php?kplant_llms=1', $rules['^llms\.txt$'] ?? null, 'llms.txt' );
	$first_page_rule = array_search( '(.?.+?)(?:/([0-9]+))?/?$', $keys, true );
	assert_same( true, false === $first_page_rule || array_search( '^(notices|columns)/?$', $keys, true ) < $first_page_rule, '고정 페이지 규칙보다 앞' );
} );

test( '옛 목록 주소 → 새 주소(301 대상) — /category/(notices|columns)(/page/N)? 만', function () {
	assert_same( '/notices/', Routes::legacyTarget( 'category/notices' ) );
	assert_same( '/columns/', Routes::legacyTarget( 'category/columns/' ) );
	assert_same( '/notices/page/2/', Routes::legacyTarget( 'category/notices/page/2' ) );
	assert_same( null, Routes::legacyTarget( 'category/uncategorized' ), '다른 카테고리 그대로' );
	assert_same( null, Routes::legacyTarget( 'notices' ) );
	assert_same( null, Routes::legacyTarget( 'category/notices/feed' ), '피드는 건드리지 않음' );
	assert_same( null, Routes::legacyTarget( 'category/noticesx' ) );
} );

test( '게시판 열림 = 카테고리에 게시 글 1건 이상(코디네이터 ③) — 초안·예약·비공개는 세지 않음, Nav 고정 항목과 같은 값', function () {
	$rand = kplant_t9_rand();
	$cat  = get_term_by( 'slug', 'columns', 'category' );
	$live = get_posts(
		array(
			'post_type'      => 'post',
			'post_status'    => 'publish',
			'category_name'  => 'columns',
			'fields'         => 'ids',
			'posts_per_page' => -1,
		)
	);
	kplant_t9_as( 'admin', static fn() => array_map( static fn( $id ) => wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ) ), $live ) );
	$made = array();
	try {
		Routes::flush();
		assert_same( false, Routes::boardOpen( 'columns' ), '0건 → 닫힘' );
		assert_same( false, Nav::routeAvailable( 'columns' ), 'Nav 고정 항목도 닫힘' );
		foreach ( array( 'draft', 'private', 'pending' ) as $status ) {
			$made[] = kplant_t9_as( 'admin', static fn() => wp_insert_post( array( 'post_title' => "T9 $status $rand", 'post_status' => $status, 'post_category' => array( $cat->term_id ) ) ) );
		}
		Routes::flush();
		assert_same( false, Routes::boardOpen( 'columns' ), '게시 아닌 글만 → 닫힘' );
		$made[] = kplant_t9_as( 'admin', static fn() => wp_insert_post( array( 'post_title' => "T9 publish $rand", 'post_status' => 'publish', 'post_category' => array( $cat->term_id ) ) ) );
		assert_same( true, Routes::boardOpen( 'columns' ), '게시 1건 → 열림(같은 요청 안에서도)' );
		assert_same( true, Nav::routeAvailable( 'columns' ), 'Nav 고정 항목 열림' );
		assert_same( home_url( '/columns/' ), Nav::publicUrl( 'columns' ), '공개 목적지 = 목록 주소' );
		assert_same( false, Routes::boardOpen( 'uncategorized' ), '게시판 아닌 카테고리는 열지 않음' );
	} finally {
		foreach ( $made as $id ) {
			wp_delete_post( (int) $id, true );
		}
		kplant_t9_as( 'admin', static fn() => array_map( static fn( $id ) => wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ) ), $live ) );
		Routes::flush();
	}
} );

test( '빈 허브 비공개 — 템플릿 page-hub 를 하위 없이 게시하면 비공개+표식, 원장이 하위를 게시하면 자동 게시(사용자 0 — 검토 기록 0·본문 그대로), 하위가 모두 내려가면 다시 비공개', function () {
	$rand    = kplant_t9_rand();
	$content = "<!-- wp:paragraph -->\n<p onclick=\"\">T9 허브 $rand</p>\n<!-- /wp:paragraph -->";
	$hub     = kplant_t9_page( 'admin', array( 'post_title' => "T9 허브 $rand", 'post_name' => "t9-hub-$rand", 'post_status' => 'publish', 'page_template' => 'page-hub', 'post_content' => $content ) );
	$kids    = array();
	try {
		assert_same( 'private', kplant_t9_status( $hub ), '하위 없음 → 비공개' );
		assert_same( '1', (string) get_post_meta( $hub, Routes::HUB_WAITING, true ), '자동 비공개 표식' );
		assert_same( $content, get_post( $hub )->post_content, '자동 비공개도 본문 그대로' );
		assert_same( false, Nav::isPublic( "t9-hub-$rand" ), 'Nav 비공개' );

		$after = kplant_t9_as(
			'director1',
			static function () use ( $hub, $rand, &$kids ): array {
				$kids[] = (int) wp_insert_post( array( 'post_type' => 'page', 'post_title' => "T9 하위 $rand", 'post_name' => 'k1', 'post_parent' => $hub, 'post_status' => 'publish' ) );
				return array( wp_get_current_user()->user_login, false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' ) );
			}
		);
		assert_same( array( 'director1', false ), $after, '자동 전환 뒤 원래 사용자·kses 상태 그대로' );
		assert_same( 'publish', kplant_t9_status( $hub ), '원장 하위 게시 → 허브 게시' );
		assert_same( '', (string) get_post_meta( $hub, Routes::HUB_WAITING, true ), '표식 지움' );
		assert_same( $content, get_post( $hub )->post_content, '자동 게시도 본문 그대로(사용자 0 저장이 kses 로 다시 거르지 않음)' );
		assert_same( 0, (int) get_post_meta( $hub, 'kplant_reviewed_by', true ), '자동 게시 = 검토자 없음' );
		assert_same( '', (string) get_post_meta( $hub, 'kplant_reviewed_at', true ), '자동 게시 = 검토일 없음' );
		assert_same( true, Nav::isPublic( "t9-hub-$rand" ), 'Nav 공개' );

		kplant_t9_as( 'director1', static fn() => wp_update_post( array( 'ID' => $kids[0], 'post_status' => 'draft' ) ) );
		assert_same( 'private', kplant_t9_status( $hub ), '하위 초안 → 다시 비공개' );
		assert_same( '1', (string) get_post_meta( $hub, Routes::HUB_WAITING, true ), '표식 다시' );

		kplant_t9_as( 'director1', static fn() => wp_update_post( array( 'ID' => $kids[0], 'post_status' => 'publish' ) ) );
		assert_same( 'publish', kplant_t9_status( $hub ), '다시 게시' );
		wp_trash_post( $kids[0] );
		assert_same( 'private', kplant_t9_status( $hub ), '휴지통 → 비공개' );
		wp_untrash_post( $kids[0] );
		kplant_t9_as( 'director1', static fn() => wp_update_post( array( 'ID' => $kids[0], 'post_status' => 'publish' ) ) );
		assert_same( 'publish', kplant_t9_status( $hub ), '되살려 게시 → 게시' );
		wp_delete_post( $kids[0], true );
		assert_same( 'private', kplant_t9_status( $hub ), '영구 삭제 → 비공개' );

		// 하위를 다른 부모로 옮기면 옛 허브는 하위가 없어진다.
		$kids[] = kplant_t9_page( 'director1', array( 'post_title' => "T9 하위2 $rand", 'post_name' => 'k2', 'post_parent' => $hub, 'post_status' => 'publish' ) );
		assert_same( 'publish', kplant_t9_status( $hub ) );
		kplant_t9_as( 'director1', static fn() => wp_update_post( array( 'ID' => $kids[1], 'post_parent' => 0 ) ) );
		assert_same( 'private', kplant_t9_status( $hub ), '하위를 옮김 → 비공개' );
	} finally {
		foreach ( $kids as $id ) {
			wp_delete_post( $id, true );
		}
		wp_delete_post( $hub, true );
	}
} );

test( '빈 허브 — 표식 없는 손 비공개·초안 허브는 하위가 게시돼도 그대로(승인 우회 없음), 허브 템플릿이 아닌 페이지는 규칙 밖', function () {
	$rand   = kplant_t9_rand();
	$manual = kplant_t9_page( 'admin', array( 'post_title' => "T9 손 $rand", 'post_name' => "t9-manual-$rand", 'post_status' => 'private', 'page_template' => 'page-hub' ) );
	$draft  = kplant_t9_page( 'staff1', array( 'post_title' => "T9 직원 초안 허브 $rand", 'post_name' => "t9-staffhub-$rand", 'post_status' => 'draft', 'page_template' => 'page-hub' ) );
	$plain  = kplant_t9_page( 'admin', array( 'post_title' => "T9 보통 $rand", 'post_name' => "t9-plain-$rand", 'post_status' => 'publish' ) );
	$kids   = array();
	try {
		foreach ( array( $manual, $draft ) as $parent ) {
			$kids[] = kplant_t9_page( 'director1', array( 'post_title' => "T9 하위 $rand", 'post_name' => 'k' . $parent, 'post_parent' => $parent, 'post_status' => 'publish' ) );
		}
		assert_same( 'private', kplant_t9_status( $manual ), '손 비공개 그대로' );
		assert_same( 'draft', kplant_t9_status( $draft ), '직원 초안 허브 그대로(원장이 게시해야 공개)' );
		assert_same( 'publish', kplant_t9_status( $plain ), '허브 템플릿 아닌 하위 없는 페이지는 게시 그대로' );
	} finally {
		foreach ( array_merge( $kids, array( $manual, $draft, $plain ) ) as $id ) {
			wp_delete_post( $id, true );
		}
	}
} );

test( '시드 허브 7개(병원 의견 2026-11-19) — 게시된 하위가 있어 모두 게시(규칙이 시드를 숨기지 않음)', function () {
	foreach ( array_keys( Nav::HUBS ) as $slug ) {
		$hub = get_page_by_path( $slug, OBJECT, 'page' );
		if ( ! $hub instanceof WP_Post ) {
			continue; // 시드 없는 사이트.
		}
		assert_same( 'page-hub', get_page_template_slug( $hub ), "$slug 허브 템플릿" );
		assert_same( 'publish', $hub->post_status, "$slug 게시" );
	}
} );

test( 'robots — 맨 위 llms 안내 주석, config/robots.txt 원본, Sitemap 2줄(홈 주소), 사이트 비공개 설정이면 손대지 않음', function () {
	$out   = Crawl::robots( "User-agent: *\nDisallow: /\n", '1' );
	$lines = explode( "\n", trim( $out ) );
	assert_same( '# llms.txt: ' . home_url( '/llms.txt' ), $lines[0], '첫 줄' );
	assert_same( true, str_contains( $out, "User-agent: GPTBot\nAllow: /\nDisallow: /wp-admin/\n" ), '봇 그룹' );
	assert_same( array( 'Sitemap: ' . home_url( '/sitemap_index.xml' ), 'Sitemap: ' . home_url( '/feed/' ) ), array_values( array_filter( $lines, static fn( $l ) => str_starts_with( $l, 'Sitemap:' ) ) ) );
	assert_same( "User-agent: *\nDisallow: /\n", Crawl::robots( "User-agent: *\nDisallow: /\n", '0' ), 'blog_public=0 이면 그대로' );
	assert_same( true, has_filter( 'robots_txt', array( Crawl::class, 'robots' ) ) > 10, 'Rank Math(10)보다 늦게' );
} );

// ── Task 9 수정 1(Codex T9-C02~C04) ────────────────────────────────

test( 'T9-C02 robots — blog_public 거짓 값(코어가 넘기는 bool false·0·\'0\'·\'\'·null)이면 들어온 출력 그대로, 참 값이면 11봇 그룹', function () {
	$sentinel = "User-agent: *\nDisallow: /\n";
	foreach ( array( false, 0, '0', '', null ) as $public ) {
		assert_same( $sentinel, Crawl::robots( $sentinel, $public ), '거짓 값 ' . var_export( $public, true ) );
	}
	foreach ( array( true, 1, '1' ) as $public ) {
		assert_same( true, str_contains( Crawl::robots( $sentinel, $public ), "User-agent: GPTBot\nAllow: /\n" ), '참 값 ' . var_export( $public, true ) );
	}
} );

test( 'T9-C02 robots — 실제 코어 do_robots(): blog_public=0 이면 우리 필터가 있어도 없을 때와 같은 출력(봇 허용 그룹·llms 주석·Sitemap 줄 없음)', function () {
	if ( headers_sent() ) {
		throw new Kplant_Assertion_Failed( '머리가 이미 나가 do_robots 를 부를 수 없다' );
	}
	$old = get_option( 'blog_public' );
	$run = static function (): string {
		ob_start();
		do_robots();
		return (string) ob_get_clean();
	};
	try {
		update_option( 'blog_public', '0' );
		$captured = null;
		$spy      = static function ( $output, $public ) use ( &$captured ) {
			$captured = $public;
			return $output;
		};
		add_filter( 'robots_txt', $spy, 99, 2 );
		$with = $run();
		remove_filter( 'robots_txt', $spy, 99 );
		assert_same( false, $captured, '코어가 필터에 넘기는 값 = bool false' );
		remove_filter( 'robots_txt', array( Crawl::class, 'robots' ), 100 );
		$without = $run();
		add_filter( 'robots_txt', array( Crawl::class, 'robots' ), 100, 2 );
		assert_same( $without, $with, '검색 차단 설정 = 코어(와 앞 필터) 출력 그대로' );
		foreach ( array( 'GPTBot', '# llms.txt', 'Sitemap: ' . home_url( '/feed/' ) ) as $ours ) {
			assert_same( false, str_contains( $with, $ours ), "우리 줄 없음: $ours" );
		}
		update_option( 'blog_public', '1' );
		assert_same( true, str_contains( $run(), "User-agent: GPTBot\nAllow: /\n" ), '공개 설정 = 11봇 허용' );
	} finally {
		update_option( 'blog_public', $old );
		has_filter( 'robots_txt', array( Crawl::class, 'robots' ) ) || add_filter( 'robots_txt', array( Crawl::class, 'robots' ), 100, 2 );
		header( 'Content-Type: application/json; charset=UTF-8' ); // do_robots 가 바꾼 시험 응답 머리 되돌림.
	}
} );

test( 'T9-C03 비밀번호 글 — 비밀번호만 있는 게시판은 닫힘(목록 404·Nav·llms 없음), 비밀번호 없는 글 1건이면 열림', function () {
	$rand = kplant_t9_rand();
	$cat  = get_term_by( 'slug', 'columns', 'category' );
	$live = get_posts(
		array(
			'post_type'      => 'post',
			'post_status'    => 'publish',
			'category_name'  => 'columns',
			'fields'         => 'ids',
			'posts_per_page' => -1,
		)
	);
	kplant_t9_as( 'admin', static fn() => array_map( static fn( $id ) => wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ) ), $live ) );
	$made = array();
	try {
		$made[] = kplant_t9_as( 'admin', static fn() => wp_insert_post( array( 'post_title' => "T9 비밀 칼럼 $rand", 'post_name' => "t9-secret-$rand", 'post_status' => 'publish', 'post_password' => 'secret', 'post_category' => array( $cat->term_id ) ) ) );
		Routes::flush();
		assert_same( false, Routes::boardOpen( 'columns' ), '비밀번호 글만 → 닫힘' );
		assert_same( false, Nav::routeAvailable( 'columns' ), 'Nav 고정 항목도 닫힘' );
		assert_same( false, str_contains( Crawl::llms(), home_url( '/columns/' ) ), 'llms 게시판 링크 없음' );
		$made[] = kplant_t9_as( 'admin', static fn() => wp_insert_post( array( 'post_title' => "T9 공개 칼럼 $rand", 'post_status' => 'publish', 'post_category' => array( $cat->term_id ) ) ) );
		assert_same( true, Routes::boardOpen( 'columns' ), '비밀번호 없는 게시 1건 → 열림' );
		kplant_t9_as( 'admin', static fn() => wp_update_post( array( 'ID' => $made[1], 'post_password' => 'secret' ) ) );
		assert_same( false, Routes::boardOpen( 'columns' ), '그 글에 비밀번호를 걸면 다시 닫힘(같은 요청)' );
	} finally {
		foreach ( $made as $id ) {
			wp_delete_post( (int) $id, true );
		}
		kplant_t9_as( 'admin', static fn() => array_map( static fn( $id ) => wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ) ), $live ) );
		Routes::flush();
	}
} );

test( 'T9-C03 비밀번호 하위 — 허브는 비밀번호 하위만으로 공개되지 않고, 하위의 비밀번호를 풀면 공개, 다시 걸면 비공개', function () {
	$rand = kplant_t9_rand();
	$hub  = kplant_t9_page( 'admin', array( 'post_title' => "T9 비번 허브 $rand", 'post_name' => "t9-pwhub-$rand", 'post_status' => 'publish', 'page_template' => 'page-hub' ) );
	$kid  = 0;
	try {
		assert_same( 'private', kplant_t9_status( $hub ), '하위 없음 → 비공개' );
		$kid = kplant_t9_page( 'director1', array( 'post_title' => "T9 비번 하위 $rand", 'post_name' => 'secret-child', 'post_parent' => $hub, 'post_status' => 'publish', 'post_password' => 'secret' ) );
		assert_same( false, Routes::hasPublishedChild( $hub ), '비밀번호 하위는 하위로 세지 않음' );
		assert_same( 'private', kplant_t9_status( $hub ), '비밀번호 하위만 → 그대로 비공개' );
		kplant_t9_as( 'director1', static fn() => wp_update_post( array( 'ID' => $kid, 'post_password' => '' ) ) );
		assert_same( 'publish', kplant_t9_status( $hub ), '비밀번호를 풀면 → 공개' );
		kplant_t9_as( 'director1', static fn() => wp_update_post( array( 'ID' => $kid, 'post_password' => 'secret' ) ) );
		assert_same( 'private', kplant_t9_status( $hub ), '다시 걸면 → 비공개' );
	} finally {
		$kid && wp_delete_post( $kid, true );
		wp_delete_post( $hub, true );
	}
} );

test( 'T9-C03 llms — 비밀번호 페이지(허브 하위·바닥글 최상위)의 제목·주소 없음, 그 아래 비밀번호 없는 게시 하위는 남음', function () {
	$rand   = kplant_t9_rand();
	$growth = get_page_by_path( 'implant', OBJECT, 'page' );
	$secret = kplant_t9_page( 'admin', array( 'post_title' => "T9 비밀 페이지 $rand", 'post_name' => "t9-pw-$rand", 'post_parent' => $growth ? $growth->ID : 0, 'post_status' => 'publish', 'post_password' => 'secret' ) );
	$under  = kplant_t9_page( 'admin', array( 'post_title' => "T9 그 아래 공개 $rand", 'post_name' => "t9-open-$rand", 'post_parent' => $secret, 'post_status' => 'publish' ) );
	$footer = kplant_t9_page( 'admin', array( 'post_title' => "T9 비밀 바닥글 $rand", 'post_name' => "t9-pwfoot-$rand", 'post_status' => 'publish', 'post_password' => 'secret' ) );
	try {
		$t = Crawl::llms();
		// 주소는 링크 꼴 '](주소)' 로 본다 — 그 아래 공개 하위의 주소가 부모 slug 를 품는다.
		foreach ( array( '](' . get_permalink( $secret ) . ')', "T9 비밀 페이지 $rand", '](' . get_permalink( $footer ) . ')', "T9 비밀 바닥글 $rand" ) as $hidden ) {
			assert_same( false, str_contains( $t, $hidden ), "비밀번호 페이지 없음: $hidden" );
		}
		assert_same( true, str_contains( $t, '[T9 그 아래 공개 ' . $rand . '](' . get_permalink( $under ) . ')' ), '비밀번호 없는 하위는 남음' );
		if ( $growth ) {
			assert_same( true, str_contains( $t, '[' . $growth->post_title . '](' . get_permalink( $growth ) . ')' ), '허브 링크 그대로' );
		}
	} finally {
		foreach ( array( $under, $secret, $footer ) as $id ) {
			wp_delete_post( $id, true );
		}
	}
} );

/** kses_init_filters() 가 거는 필터(WP 7.1 wp-includes/kses.php) — 훅·함수·우선순위별로 지금 걸려 있나. */
function kplant_t9_kses(): array {
	$out = array();
	foreach (
		array(
			array( 'title_save_pre', 'wp_filter_kses', 10 ),
			array( 'pre_comment_content', 'wp_filter_post_kses', 10 ),
			array( 'pre_comment_content', 'wp_filter_kses', 10 ),
			array( 'content_save_pre', 'wp_filter_global_styles_post', 9 ),
			array( 'content_filtered_save_pre', 'wp_filter_global_styles_post', 9 ),
			array( 'content_save_pre', 'wp_filter_post_kses', 10 ),
			array( 'excerpt_save_pre', 'wp_filter_post_kses', 10 ),
			array( 'content_filtered_save_pre', 'wp_filter_post_kses', 10 ),
		) as list( $hook, $fn, $priority )
	) {
		$out[ "$hook $fn $priority" ] = has_filter( $hook, $fn, $priority );
	}
	return $out;
}

/**
 * 허브 하나(하위 1개 게시 → 허브 게시)를 만들어 두고, $prepare 로 요청 상태(사용자·kses)를 만든 뒤 하위 상태를 바꿔 허브 자동 전환을 일으킨다.
 * 돌려줌: [전환 전 kses, 전환 뒤 kses, 전환 뒤 사용자, 허브 상태, 예외 메시지|null]. 끝나면 시험 전 상태로 되돌린다.
 */
function kplant_t9_kses_case( callable $prepare, ?callable $explode = null ): array {
	$user0 = get_current_user_id();
	$kses0 = kplant_t9_kses();
	$rand  = kplant_t9_rand();
	$hub   = kplant_t9_page( 'admin', array( 'post_title' => "T9 kses 허브 $rand", 'post_name' => "t9-kses-$rand", 'post_status' => 'publish', 'page_template' => 'page-hub' ) );
	$kid   = kplant_t9_page( 'admin', array( 'post_title' => "T9 kses 하위 $rand", 'post_name' => 'k', 'post_parent' => $hub, 'post_status' => 'publish' ) );
	$error = null;
	$bomb  = static function ( $data, $postarr ) use ( $hub ) {
		if ( (int) ( $postarr['ID'] ?? 0 ) === $hub ) {
			throw new RuntimeException( 'T9 전환 중 예외' );
		}
		return $data;
	};
	try {
		if ( 'publish' !== kplant_t9_status( $hub ) ) {
			throw new Kplant_Assertion_Failed( '준비: 하위 게시 → 허브 게시' );
		}
		$prepare();
		$before = kplant_t9_kses();
		global $wp_filter, $wp_current_filter;
		$hooks = null;
		$stack = $wp_current_filter;
		if ( $explode ) {
			add_filter( 'wp_insert_post_data', $bomb, 10, 2 );
			// 예외는 진행 중인 훅(wp_after_insert_post·wp_insert_post_data)을 반쯤 돈 채로 빠져나간다 → 시험 뒤 훅 표를 그 전으로 되돌린다.
			$hooks = array_map( static fn( $h ) => clone $h, $wp_filter );
		}
		try {
			wp_update_post( array( 'ID' => $kid, 'post_status' => 'draft' ) );
		} catch ( RuntimeException $e ) {
			$error = $e->getMessage();
		}
		$after = array( $before, kplant_t9_kses(), get_current_user_id(), kplant_t9_status( $hub ), $error );
		if ( null !== $hooks ) {
			$wp_filter         = $hooks; // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- 시험: 예외로 반쯤 돈 훅 표 되돌림.
			$wp_current_filter = $stack; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		}
		remove_filter( 'wp_insert_post_data', $bomb, 10 );
		if ( $explode ) {
			Routes::syncHub( $hub ); // 예외 뒤 되부름 막기 표식이 남지 않았나 — 다시 맞추면 비공개.
			$after[] = kplant_t9_status( $hub );
		}
		return $after;
	} finally {
		remove_filter( 'wp_insert_post_data', $bomb, 10 );
		wp_set_current_user( $user0 );
		kses_remove_filters();
		foreach ( $kses0 as $key => $on ) {
			if ( $on ) {
				list( $hook, $fn, $priority ) = explode( ' ', $key );
				add_filter( $hook, $fn, (int) $priority );
			}
		}
		wp_delete_post( $kid, true );
		wp_delete_post( $hub, true );
	}
}

test( 'T9-C04 kses — (사용자 0 + kses 뗀 상태)에서 허브 자동 전환 → 뗀 상태 그대로, 같은 요청의 다음 저장 바이트 그대로', function () {
	$all_off = array_fill_keys( array_keys( kplant_t9_kses() ), false );
	list( $before, $after, $user, $hub ) = kplant_t9_kses_case(
		static function (): void {
			wp_set_current_user( 0 );
			kses_remove_filters();
		}
	);
	assert_same( $all_off, $before, '준비: 사용자 0 · kses 뗌' );
	assert_same( $all_off, $after, '전환 뒤에도 kses 뗀 상태 그대로' );
	assert_same( 0, $user, '사용자 0 그대로' );
	assert_same( 'private', $hub, '전환은 일어남(하위 초안 → 허브 비공개)' );

	// Codex 재현(final-regression.php kses): 같은 요청에서 전환 전에 저장한 초안을 전환 뒤 같은 원문으로 다시 저장 → 바이트 그대로.
	$user0 = get_current_user_id();
	$rand  = kplant_t9_rand();
	$raw   = '<!-- wp:paragraph --><p onclick="void(0)">T9 raw ' . $rand . '</p><!-- /wp:paragraph --><script>void(0)</script>[t9_shortcode]';
	$hub2  = kplant_t9_page( 'admin', array( 'post_title' => "T9 kses 허브2 $rand", 'post_name' => "t9-kses2-$rand", 'post_status' => 'publish', 'page_template' => 'page-hub' ) );
	$kid2  = kplant_t9_page( 'admin', array( 'post_title' => "T9 kses 하위2 $rand", 'post_name' => 'k', 'post_parent' => $hub2, 'post_status' => 'publish' ) );
	$doc   = 0;
	try {
		wp_set_current_user( 0 );
		kses_remove_filters();
		$doc = (int) wp_insert_post( wp_slash( array( 'post_type' => 'page', 'post_title' => "T9 다음 저장 $rand", 'post_status' => 'draft', 'post_content' => $raw ) ) );
		assert_same( $raw, get_post( $doc )->post_content, '전환 전 저장 = 원문' );
		wp_update_post( array( 'ID' => $kid2, 'post_status' => 'draft' ) );
		assert_same( 'private', kplant_t9_status( $hub2 ), '전환 일어남' );
		wp_update_post( wp_slash( array( 'ID' => $doc, 'post_content' => $raw ) ) );
		clean_post_cache( $doc );
		assert_same( hash( 'sha256', $raw ), hash( 'sha256', get_post( $doc )->post_content ), '전환 뒤 같은 요청의 다음 저장 바이트 그대로' );
	} finally {
		wp_set_current_user( $user0 );
		kses_init();
		foreach ( array( $doc, $kid2, $hub2 ) as $id ) {
			$id && wp_delete_post( $id, true );
		}
	}
} );

test( 'T9-C04 kses — (직원 + kses 걸림) → 걸림 그대로 · (관리자 unfiltered_html) → 뗀 그대로 · (관리자 + 손으로 건 kses) → 걸림 그대로', function () {
	$staff = get_user_by( 'login', 'staff1' );
	$admin = get_user_by( 'login', 'admin' );
	list( $before, $after, $user, $hub ) = kplant_t9_kses_case( static fn() => wp_set_current_user( $staff->ID ) );
	assert_same( true, $before[ 'content_save_pre wp_filter_post_kses 10' ], '준비: 직원 = kses 걸림' );
	assert_same( $before, $after, '직원: 전환 뒤 kses 그대로' );
	assert_same( $staff->ID, $user, '직원 그대로' );
	assert_same( 'private', $hub );

	list( $before, $after, $user ) = kplant_t9_kses_case( static fn() => wp_set_current_user( $admin->ID ) );
	assert_same( false, $before[ 'content_save_pre wp_filter_post_kses 10' ], '준비: 관리자 = unfiltered_html(kses 없음)' );
	assert_same( $before, $after, '관리자: 전환 뒤 그대로' );
	assert_same( $admin->ID, $user );

	list( $before, $after, $user ) = kplant_t9_kses_case(
		static function () use ( $admin ): void {
			wp_set_current_user( $admin->ID );
			kses_init_filters();
		}
	);
	assert_same( true, $before[ 'content_save_pre wp_filter_post_kses 10' ], '준비: 관리자 + 손으로 건 kses' );
	assert_same( $before, $after, '관리자 + 손으로 건 kses: 전환 뒤에도 걸림(사용자 기준으로 다시 정하지 않음)' );
	assert_same( $admin->ID, $user );

	list( $before, $after, $user ) = kplant_t9_kses_case(
		static function (): void {
			wp_set_current_user( 0 );
			kses_init();
		}
	);
	assert_same( true, $before[ 'content_save_pre wp_filter_post_kses 10' ], '준비: 사용자 0 + kses 걸림(익명 요청 기본)' );
	assert_same( $before, $after, '사용자 0 + kses 걸림: 전환 뒤에도 걸림' );
	assert_same( 0, $user );
} );

test( 'T9-C04 kses — 전환 중 예외가 나도 원래 사용자·kses 상태 그대로, 되부름 막기 표식도 남지 않음', function () {
	$staff   = get_user_by( 'login', 'staff1' );
	$all_off = array_fill_keys( array_keys( kplant_t9_kses() ), false );
	$r       = kplant_t9_kses_case(
		static function (): void {
			wp_set_current_user( 0 );
			kses_remove_filters();
		},
		static fn() => true
	);
	assert_same( 'T9 전환 중 예외', $r[4], '예외가 전환에서 났다' );
	assert_same( $all_off, $r[1], '사용자 0 + kses 뗌: 예외 뒤에도 뗀 상태' );
	assert_same( 0, $r[2], '사용자 0 그대로' );
	assert_same( 'publish', $r[3], '예외로 전환 안 됨' );
	assert_same( 'private', $r[5], '예외 뒤 다시 맞추면 전환(표식 남지 않음)' );

	$r = kplant_t9_kses_case( static fn() => wp_set_current_user( $staff->ID ), static fn() => true );
	assert_same( 'T9 전환 중 예외', $r[4] );
	assert_same( $r[0], $r[1], '직원: 예외 뒤에도 kses 그대로' );
	assert_same( $staff->ID, $r[2], '직원 그대로' );

	// 전환 창(kses 뗌)과 원래 상태가 다른 경우 — 되돌림이 예외 때도 도는지 가른다.
	$r = kplant_t9_kses_case(
		static function (): void {
			wp_set_current_user( 0 );
			kses_init();
		},
		static fn() => true
	);
	assert_same( true, $r[0][ 'content_save_pre wp_filter_post_kses 10' ], '준비: 사용자 0 + kses 걸림(익명 요청 기본)' );
	assert_same( $r[0], $r[1], '사용자 0 + kses 걸림: 예외 뒤에도 걸림' );
	assert_same( 0, $r[2] );

	$admin = get_user_by( 'login', 'admin' );
	$r     = kplant_t9_kses_case(
		static function () use ( $admin ): void {
			wp_set_current_user( $admin->ID );
			kses_init_filters();
		},
		static fn() => true
	);
	assert_same( true, $r[0][ 'content_save_pre wp_filter_post_kses 10' ], '준비: 관리자 + 손으로 건 kses' );
	assert_same( $r[0], $r[1], '관리자 + 손으로 건 kses: 예외 뒤에도 걸림' );
	assert_same( $admin->ID, $r[2] );
} );

test( 'llms — 머리(이름·정의 문장·갱신·인용 안내)·병원 정보·Store 진료시간·Nav 게시 페이지만', function () {
	$rand  = kplant_t9_rand();
	$hub   = get_page_by_path( 'implant', OBJECT, 'page' );
	$draft = kplant_t9_page( 'admin', array( 'post_title' => "T9 초안 $rand", 'post_name' => "t9-d-$rand", 'post_parent' => $hub ? $hub->ID : 0, 'post_status' => 'draft' ) );
	try {
		$t = Crawl::llms();
		$l = explode( "\n", $t );
		assert_same( '# 서울케이플란트치과', $l[0] );
		assert_same( true, (bool) preg_match( '/^갱신 \d{4}-\d{2}-\d{2}$/m', $t ), '갱신 줄' );
		assert_same( true, str_contains( $t, "\n인용할 때는 해당 페이지 주소를 함께 적어 주세요.\n" ), '인용 안내' );
		assert_same( true, str_contains( $t, '- 화~금: 09:00~18:00 (점심 13:00~14:00)' ), '진료시간(Render::weeklyRows)' );
		assert_same( false, str_contains( $t, "t9-d-$rand" ), '초안 없음' );
		if ( $hub ) {
			assert_same( true, str_contains( $t, '[' . $hub->post_title . '](' . get_permalink( $hub ) . ')' ), '허브 링크' );
		}
	} finally {
		wp_delete_post( $draft, true );
	}
} );

test( 'llms 갱신일 — 게시 페이지·공지·칼럼·진료시간 설정 중 가장 최근(KST), 진료시간 저장도 반영', function () {
	$before = Crawl::updatedAt();
	assert_same( true, (bool) preg_match( '/^\d{4}-\d{2}-\d{2}$/', $before ), '형식' );
	$old = get_option( 'kplant_hours', null );
	update_option( Crawl::HOURS_CHANGED, 0 );
	try {
		$opt                                   = is_array( $old ) ? $old : array();
		$opt['exceptions']['2099-01-05'] = array( 'closed' => true, 'reason' => 'T9' );
		update_option( 'kplant_hours', $opt );
		$today = ( new DateTimeImmutable( 'now', new DateTimeZone( 'Asia/Seoul' ) ) )->format( 'Y-m-d' );
		assert_same( true, (int) get_option( Crawl::HOURS_CHANGED ) > 0, '진료시간 저장 시각 기록' );
		assert_same( $today, Crawl::updatedAt(), '진료시간 저장 → 오늘' );
	} finally {
		null === $old ? delete_option( 'kplant_hours' ) : update_option( 'kplant_hours', $old );
	}
} );

test( 'Rank Math 설정(로컬 블루프린트가 dev/rank-math-settings.json 병합) — 사이트맵·스키마 모듈 켬, Local SEO·llms.txt 모듈 끔, 브레드크럼 켬, 페이지·글 사이트맵 켬·작성자 사이트맵 끔', function () {
	if ( 'local' !== wp_get_environment_type() ) {
		return;
	}
	$modules = (array) get_option( 'rank_math_modules', array() );
	foreach ( array( 'sitemap', 'rich-snippet' ) as $on ) {
		assert_same( true, in_array( $on, $modules, true ), "모듈 $on 켬" );
	}
	foreach ( array( 'local-seo', 'llms-txt' ) as $off ) {
		assert_same( false, in_array( $off, $modules, true ), "모듈 $off 끔" );
	}
	assert_same( 'on', ( (array) get_option( 'rank-math-options-general' ) )['breadcrumbs'] ?? null, '브레드크럼' );
	$sitemap = (array) get_option( 'rank-math-options-sitemap' );
	assert_same( array( 'on', 'on', 'off' ), array( $sitemap['pt_page_sitemap'] ?? null, $sitemap['pt_post_sitemap'] ?? null, $sitemap['authors_sitemap'] ?? null ), '사이트맵 키' );
	assert_same( true, count( (array) get_option( 'rank-math-options-titles' ) ) > 10, '다른 묶음(titles)은 병합으로 그대로' );
	assert_same( '내 가족의 치료를 믿고 맡길 수 있는 치과가 되겠습니다 %sep% %sitename%', ( (array) get_option( 'rank-math-options-titles' ) )['homepage_title'] ?? null, '홈 제목 형식(2026-11-26)' );
} );

test( '홈 쪽 나눔 없음(2026-11-26) — pagedHomeTarget: 홈 page/N·?paged=N → 홈, 게시판 쪽 나눔·다른 주소·1쪽은 그대로', function () {
	assert_same( '/', Routes::pagedHomeTarget( 'page/2', true, 2 ), '/page/2/' );
	assert_same( '/', Routes::pagedHomeTarget( 'page/99', false, 0 ), '없는 쪽 번호(404 로 판정된 요청)도 홈으로' );
	assert_same( '/', Routes::pagedHomeTarget( '', true, 3 ), '/?paged=3' );
	assert_same( null, Routes::pagedHomeTarget( '', true, 0 ), '홈 1쪽' );
	assert_same( null, Routes::pagedHomeTarget( '', true, 1 ), '?paged=1' );
	assert_same( null, Routes::pagedHomeTarget( 'notices/page/2', false, 2 ), '공지 2쪽' );
	assert_same( null, Routes::pagedHomeTarget( 'columns/page/3', false, 3 ), '칼럼 3쪽' );
	assert_same( null, Routes::pagedHomeTarget( 'guide/page-2', false, 0 ), '다른 고정 페이지' );
	assert_same( null, Routes::pagedHomeTarget( 'page/2/extra', false, 0 ), 'page/N 뒤에 더 있는 경로' );
	assert_same( true, has_action( 'template_redirect', array( Routes::class, 'redirectPagedHome' ) ) !== false, 'template_redirect 걸림' );
	assert_same( true, has_filter( 'rank_math/frontend/disable_adjacent_rel_links', array( Routes::class, 'noHomeRelLinks' ) ) !== false, 'rel next·prev 필터 걸림' );
} );

/** 게시판 목록 화면($slug, $paged 쪽, 더할 질의 $extra)을 흉내 내고 $fn 실행 뒤 되돌린다. */
function kplant_t9_on_board( string $slug, int $paged, callable $fn, array $extra = array() ): mixed {
	global $wp_query, $wp_the_query;
	$saved = array( $wp_query, $wp_the_query );
	$query = new WP_Query( array( 'category_name' => $slug, 'paged' => $paged ) + $extra );
	// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- 시험: 공개 목록의 전역 질의를 흉내 낸다(끝나면 되돌림).
	$wp_query     = $query;
	$wp_the_query = $query;
	// phpcs:enable
	try {
		return $fn();
	} finally {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 되돌림.
		list( $wp_query, $wp_the_query ) = $saved;
	}
}

test( '게시판 목록 2쪽 이상 <title> — 1쪽 그대로, 2쪽부터 목록 이름 뒤 "N쪽"(verify title 고유 — /notices/ 와 /notices/page/2/ 가 같았다)', function () {
	foreach ( Routes::BOARDS as $slug ) {
		$term = get_term_by( 'slug', $slug, 'category' );
		assert_same( true, $term instanceof WP_Term, "$slug 카테고리" );
		$name  = $term->name;
		$title = "$name - 시험 사이트";
		kplant_t9_on_board(
			$slug,
			0,
			static fn() => assert_same( $title, apply_filters( 'rank_math/frontend/title', $title ), "$slug 1쪽 그대로" )
		);
		kplant_t9_on_board(
			$slug,
			2,
			static function () use ( $slug, $name, $title ): void {
				assert_same( array( true, true ), array( is_category( $slug ), is_paged() ), "$slug 2쪽 흉내" );
				assert_same( "$name 2쪽 - 시험 사이트", apply_filters( 'rank_math/frontend/title', $title ), "$slug 2쪽" );
				assert_same( '따로 준 제목 2쪽', apply_filters( 'rank_math/frontend/title', '따로 준 제목' ), "$slug 2쪽 — 이름으로 시작하지 않는 제목은 끝에" );
			}
		);
		kplant_t9_on_board(
			$slug,
			13,
			static fn() => assert_same( "$name 13쪽 - 시험 사이트", apply_filters( 'rank_math/frontend/title', $title ), "$slug 13쪽" )
		);
	}
	// 게시판 카테고리와 검색·날짜 조건이 겹친 2쪽은 그대로 — Rank Math 검색·날짜 형식이 이미 %page% 를 넣는다(Codex 5차 P2).
	foreach ( array( 'search' => array( 's' => '검사' ), 'date' => array( 'year' => 2026 ) ) as $kind => $extra ) {
		kplant_t9_on_board(
			'notices',
			2,
			static function () use ( $kind ): void {
				assert_same( true, 'search' === $kind ? is_search() : is_date(), "$kind 흉내" );
				assert_same( '검색 - Page 2 of 2 - 시험 사이트', apply_filters( 'rank_math/frontend/title', '검색 - Page 2 of 2 - 시험 사이트' ), "공지 + $kind 2쪽 그대로" );
			},
			$extra
		);
	}
	// 게시판이 아닌 카테고리 목록 2쪽·글 화면은 그대로(Rank Math 기본 형식·다른 화면을 건드리지 않음).
	kplant_t9_on_board(
		'uncategorized',
		2,
		static fn() => assert_same( '미분류 - 시험 사이트', apply_filters( 'rank_math/frontend/title', '미분류 - 시험 사이트' ), '다른 카테고리 2쪽 그대로' )
	);
	assert_same( '글 제목 - 시험 사이트', apply_filters( 'rank_math/frontend/title', '글 제목 - 시험 사이트' ), '목록이 아니면 그대로' );
} );

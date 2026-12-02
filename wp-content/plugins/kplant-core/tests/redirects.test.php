<?php
/**
 * Task 10 — 옛 주소 301(Redirects). `pnpm test:php`
 * 계획 Step 2: sub04_00 → /implant/ · 공지 상세 idx=5566 → 매핑값(없으면 /notices/) · /m/sub/sub03_01.html → 영유아검진 대상 ·
 *   /implant/ → null · 대상 페이지를 비공개로 바꾸면 허브로, 허브도 비공개면 / 로.
 * 시드(dev/mu-plugins/kplant-dev-seed.php) 페이지 상태를 바꾼 시험은 끝에 되돌린다.
 */

use Kplant\Core\Nav;
use Kplant\Core\Redirects;
use Kplant\Core\Routes;

function kplant_t10_admin( callable $fn ): mixed {
	$before = get_current_user_id();
	$user   = get_user_by( 'login', 'admin' );
	if ( ! $user ) {
		throw new Kplant_Assertion_Failed( '시험 계정 없음: admin' );
	}
	wp_set_current_user( $user->ID );
	try {
		return $fn();
	} finally {
		wp_set_current_user( $before );
	}
}

function kplant_t10_page_id( string $path ): int {
	$page = get_page_by_path( $path, OBJECT, 'page' );
	if ( ! $page instanceof WP_Post ) {
		throw new Kplant_Assertion_Failed( "시드 페이지 없음: $path" );
	}
	return (int) $page->ID;
}

function kplant_t10_set_status( int $id, string $status ): void {
	kplant_t10_admin( static fn() => wp_update_post( array( 'ID' => $id, 'post_status' => $status ) ) );
	clean_post_cache( $id );
	Nav::flush();
	Routes::flush();
}



test( '쿼리 규칙 — 빈칸 = 쿼리 없음 · * = 쿼리 무시 · 그 밖 = 정확 일치(순서 무관) · 정확 > 빈칸 > *', function () {
	$rows = Redirects::parse(
		"from_path,from_query,to_path\n" .
		"/q.html,*,/any/\n" .
		"/q.html,,/none/\n" .
		"/q.html,ptype=view&idx=7,/exact/\n" .
		"/only.html,,/none/\n" .
		"/star.html,*,/any/\n" .
		"/m/,*,/\n"
	);
	assert_same( '/exact/', Redirects::find( $rows, '/q.html', array( 'ptype' => 'view', 'idx' => '7' ) ), '정확 일치' );
	assert_same( '/exact/', Redirects::find( $rows, '/q.html', array( 'idx' => '7', 'ptype' => 'view' ) ), '순서 무관' );
	assert_same( '/none/', Redirects::find( $rows, '/q.html', array() ), '쿼리 없음 → 빈칸 행이 * 보다 먼저' );
	assert_same( '/any/', Redirects::find( $rows, '/q.html', array( 'idx' => '8', 'ptype' => 'view' ) ), '다른 값 → *' );
	assert_same( '/any/', Redirects::find( $rows, '/q.html', array( 'ptype' => 'view', 'idx' => '7', 'x' => '1' ) ), '쿼리가 더 붙으면 정확 일치 아님 → *' );
	assert_same( '/none/', Redirects::find( $rows, '/only.html', array() ), '빈칸 = 쿼리 없을 때만' );
	assert_same( null, Redirects::find( $rows, '/only.html', array( 'a' => '1' ) ), '빈칸 행은 쿼리가 있으면 안 맞음' );
	assert_same( '/any/', Redirects::find( $rows, '/star.html', array() ), '* = 쿼리 없어도' );
	assert_same( '/any/', Redirects::find( $rows, '/STAR.html', array( 'utm_source' => 'x' ) ), '* = 아무 쿼리 · 대소문자 무관' );
	assert_same( '/', Redirects::find( $rows, '/m', array() ), '끝 / 무관' );
	assert_same( null, Redirects::find( $rows, '/nope.html', array() ), '없는 경로' );
} );









test( 'template_redirect 등록 — redirect_canonical(10) 보다 먼저', function () {
	$priority = has_action( 'template_redirect', array( Redirects::class, 'redirect' ) );
	assert_same( true, false !== $priority && $priority < 10, '우선순위 ' . var_export( $priority, true ) );
} );

test(
	'CSV(치과) — 옛 주소 30행: /sub/….php · 쿼리 무시(*) · 대상은 / 로 시작하고 끝난다',
	function () {
		$rows = Redirects::rows();
		assert_same( 30, count( $rows ) );
		foreach ( $rows as $r ) {
			assert_same( 1, preg_match( '#^/sub/[a-z_/0-9]+\\.php$#', (string) $r['from_path'] ), (string) $r['from_path'] );
			assert_same( '*', (string) $r['from_query'] );
			assert_same( 1, preg_match( '#^/(?:[a-z0-9-]+/)*$#', (string) $r['to_path'] ), (string) $r['to_path'] );
		}
	}
);

test(
	'find — 치료마다 맞는 쪽으로(재수술·상악동·미백·라미네이트·신경치료·스케일링·턱관절), 쿼리가 붙어도, 표에 없으면 null',
	function () {
		$rows = Redirects::rows();
		$to   = static fn( string $path, array $q = array() ): ?string => Redirects::find( $rows, $path, $q );
		assert_same( '/implant/revision/', $to( '/sub/implant/hl_04.php' ) );
		assert_same( '/implant/sinus-lift/', $to( '/sub/implant/hl_01.php' ) );
		assert_same( '/esthetic/whitening/', $to( '/sub/simmi/simmi_01.php' ) );
		assert_same( '/esthetic/laminate/', $to( '/sub/simmi/simmi_02.php' ) );
		assert_same( '/preserve/root-canal/', $to( '/sub/natural/natural_03.php' ) );
		assert_same( '/general/scaling/', $to( '/sub/general/general_02.php' ) );
		assert_same( '/general/tmj/', $to( '/sub/general/general_03.php' ) );
		assert_same( '/guide/hours/', $to( '/sub/info.php' ) );
		assert_same( '/columns/', $to( '/sub/column.php', array( 'id' => '1' ) ) );
		assert_same( '/columns/', $to( '/sub/column_list.php', array( 'tag' => '#이갈이 장치' ) ) );
		assert_same( '/', $to( '/sub/case_list.php' ) );
		assert_same( null, $to( '/implant/' ) );
		assert_same( null, $to( '/sub/nope.php' ) );
	}
);

<?php
/**
 * Task 10 — 옛 주소 301(Redirects). `pnpm test:php`
 * 계획 Step 2: sub04_00 → /growth/ · 공지 상세 idx=5566 → 매핑값(없으면 /notices/) · /m/sub/sub03_01.html → 영유아검진 대상 ·
 *   /growth/ → null · 대상 페이지를 비공개로 바꾸면 허브로, 허브도 비공개면 / 로.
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

test( 'CSV — 열 from_path,from_query,to_path · 행을 읽는다 · from/to 모두 / 로 시작', function () {
	$rows = Redirects::rows();
	assert_same( true, count( $rows ) >= 70, '행 수(PC 25 + 모바일 50)' );
	foreach ( $rows as $row ) {
		assert_same( array( 'from_path', 'from_query', 'to_path' ), array_keys( $row ), '열 이름' );
		assert_same( '/', $row['from_path'][0], 'from_path ' . $row['from_path'] );
		assert_same( '/', $row['to_path'][0], 'to_path ' . $row['to_path'] );
	}
	$parsed = Redirects::parse( "from_path,from_query,to_path\n/a.html,,/growth/\n\nnot-a-path,,/x/\n/b.html,*,nope\n/c.html,x=1,/guide/\n" );
	assert_same(
		array(
			array(
				'from_path'  => '/a.html',
				'from_query' => '',
				'to_path'    => '/growth/',
			),
			array(
				'from_path'  => '/c.html',
				'from_query' => 'x=1',
				'to_path'    => '/guide/',
			),
		),
		$parsed,
		'빈 줄·/ 로 시작하지 않는 행은 건너뜀'
	);
	assert_same( array(), Redirects::parse( "a,b,c\n/a.html,,/growth/\n" ), '머리줄이 다르면 0행' );
} );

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

test( '계획 Step 2 — sub04_00 → /growth/ · 공지 상세 idx=5566 → /notices/ · /m/sub/sub03_01.html → 영유아검진 · /growth/ → null', function () {
	assert_same( true, Nav::isPublic( 'growth' ), '전제: 시드 허브 growth 공개' );
	assert_same( '/growth/', Redirects::match( '/sub/sub04_00.html', array() ) );
	assert_same( '/growth/', Redirects::match( '/sub/sub04_00.html', array( 'utm_source' => 'naver' ) ), '쿼리가 붙어도(* 행)' );

	assert_same( true, Routes::boardOpen( 'notices' ), '전제: 시드 공지 1건 → /notices/ 열림' );
	assert_same( '/notices/', Redirects::find( Redirects::rows(), '/sub/sub01_04.html', array( 'ptype' => 'view', 'idx' => '5566' ) ), '매핑값(이전한 공지 없음 → /notices/)' );
	assert_same( '/notices/', Redirects::match( '/sub/sub01_04.html', array( 'ptype' => 'view', 'idx' => '5566' ) ), 'Review Focus 3' );
	assert_same( '/notices/', Redirects::match( '/sub/sub01_04.html', array( 'ptype' => 'view', 'idx' => '1234' ) ), '다른 공지 상세' );
	assert_same( '/notices/', Redirects::match( '/sub/sub01_04.html', array() ), '공지 목록' );
	assert_same( '/notices/', Redirects::match( '/m/sub/sub01_04.html', array( 'ptype' => 'view', 'idx' => '5566' ) ), '모바일 공지 상세' );

	assert_same( true, Nav::isPublic( 'checkup/infant-checkup' ), '전제: 시드 영유아검진 공개' );
	assert_same( '/checkup/infant-checkup/', Redirects::match( '/m/sub/sub03_01.html', array() ), '모바일(계획 꼴)' );
	assert_same( '/checkup/infant-checkup/', Redirects::match( '/m/sub03_01.html', array() ), '모바일(실측 꼴)' );
	assert_same( '/checkup/infant-checkup/', Redirects::match( '/sub/sub03_01.html', array() ), 'PC' );

	assert_same( null, Redirects::match( '/growth/', array() ), '새 주소는 건드리지 않음' );
	assert_same( null, Redirects::match( '/', array() ), '홈' );
	assert_same( null, Redirects::match( '/sub/sub99_99.html', array() ), '표에 없는 옛 주소' );
	assert_same( '/', Redirects::match( '/m/', array() ), '모바일 홈 → 홈' );
	assert_same( '/', Redirects::match( '/index.html', array() ), '옛 홈 파일 → 홈' );
} );

test( '숨김 4쪽 — sub02_06 → 비급여 · sub03_02 → 상담 · sub04_01·sub04_02 → 발달 허브가 없어져 홈(병원 의견 2026-11-19)', function () {
	assert_same( '/guide/fees/', Redirects::match( '/sub/sub02_06.html', array() ) );
	assert_same( '/consult/', Redirects::match( '/sub/sub03_02.html', array() ) );
	assert_same( '/', Redirects::find( Redirects::rows(), '/sub/sub04_01.html', array() ), '매핑값 = 홈(발달·언어 허브 삭제)' );
	assert_same( '/', Redirects::find( Redirects::rows(), '/sub/sub04_02.html', array() ), '매핑값 = 홈' );
	assert_same( '/', Redirects::match( '/sub/sub04_01.html', array() ), '홈' );
	assert_same( '/', Redirects::match( '/m/sub04_02.html', array() ), '모바일 → 홈' );
	assert_same( '/', Redirects::match( '/m/sub/sub04_03.html', array() ), '옛 언어치료 → 홈' );
	assert_same( '/adult/', Redirects::match( '/sub/sub05_02.html', array() ), '옛 갱년기 → 성인 진료 허브' );
	assert_same( false, Nav::isPublic( 'development' ), '발달 허브 없음' );
} );

test( '공개 목적지 규칙 — 대상 페이지를 비공개로 바꾸면 match 가 그 1차 허브로, 허브도 비공개면 / 로(되돌리면 다시 대상)', function () {
	$page = kplant_t10_page_id( 'checkup/infant-checkup' );
	$hub  = kplant_t10_page_id( 'checkup' );
	assert_same( 'publish', get_post_status( $page ), '전제: 대상 공개' );
	assert_same( 'publish', get_post_status( $hub ), '전제: 허브 공개' );
	try {
		kplant_t10_set_status( $page, 'private' );
		assert_same( '/checkup/', Redirects::match( '/sub/sub03_01.html', array() ), '대상 비공개 → 허브' );
		assert_same( '/checkup/', Redirects::match( '/m/sub03_01.html', array() ), '모바일도 같음' );
		kplant_t10_set_status( $hub, 'private' );
		assert_same( '/', Redirects::match( '/sub/sub03_01.html', array() ), '허브도 비공개 → 홈' );
		assert_same( '/checkup/vaccination-schedule/', Redirects::match( '/sub/sub02_04.html', array() ), '허브가 비공개여도 대상이 공개면 대상 그대로' );
	} finally {
		kplant_t10_set_status( $hub, 'publish' );
		kplant_t10_set_status( $page, 'publish' );
	}
	assert_same( 'publish', get_post_status( $hub ), '되돌림: 허브' );
	assert_same( '/checkup/infant-checkup/', Redirects::match( '/sub/sub03_01.html', array() ), '되돌리면 다시 대상' );
} );

test( '게시판 대상 — 공지 게시 글 0건(목록 닫힘)이면 /notices/ 대신 소속 허브 /about/ 로', function () {
	$live = get_posts(
		array(
			'post_type'      => 'post',
			'post_status'    => 'publish',
			'category_name'  => 'notices',
			'fields'         => 'ids',
			'posts_per_page' => -1,
		)
	);
	try {
		kplant_t10_admin( static fn() => array_map( static fn( $id ) => wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ) ), $live ) );
		Routes::flush();
		Nav::flush();
		assert_same( false, Routes::boardOpen( 'notices' ), '전제: 닫힘' );
		assert_same( '/about/', Redirects::match( '/sub/sub01_04.html', array( 'ptype' => 'view', 'idx' => '5566' ) ) );
	} finally {
		kplant_t10_admin( static fn() => array_map( static fn( $id ) => wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ) ), $live ) );
		Routes::flush();
		Nav::flush();
	}
	assert_same( '/notices/', Redirects::match( '/sub/sub01_04.html', array( 'ptype' => 'view', 'idx' => '5566' ) ), '되돌림' );
} );

test( 'template_redirect 등록 — redirect_canonical(10) 보다 먼저', function () {
	$priority = has_action( 'template_redirect', array( Redirects::class, 'redirect' ) );
	assert_same( true, false !== $priority && $priority < 10, '우선순위 ' . var_export( $priority, true ) );
} );

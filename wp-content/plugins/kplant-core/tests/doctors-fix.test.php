<?php
/** 수정 2차: 게시본에서 읽는 의료진 카드·주소 없는 병원 출처. */

/** 파일 로딩 순서와 무관하게 관리자 권한으로 시험 페이지만 만든다. */
function kplant_doctors_test_page( array $postarr = array(), array $meta = array() ): int {
	$before = get_current_user_id();
	$admin = get_user_by( 'login', 'admin' );
	if ( ! $admin ) {
		throw new Kplant_Assertion_Failed( '시험 관리자 없음' );
	}
	wp_set_current_user( $admin->ID );
	try {
		$id = wp_insert_post( $postarr + array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => '의료진 시험 ' . wp_generate_password( 6, false ) ), true );
		if ( is_wp_error( $id ) ) {
			throw new Kplant_Assertion_Failed( $id->get_error_message() );
		}
		foreach ( $meta as $key => $value ) {
			update_post_meta( $id, $key, $value );
		}
		return (int) $id;
	} finally {
		wp_set_current_user( $before );
	}
}

function kplant_doctors_test_cleanup( int ...$ids ): void {
	foreach ( $ids as $id ) {
		wp_delete_post( $id, true );
	}
	\Kplant\Core\Nav::flush();
}

test( 'doctor-cards: 게시된 바로 아래 원장만 메뉴 순서·원문 사진·이력, 초안·비공개·병원·손자 제외', function () {
	$ids = array();
	try {
		$parent = $ids[] = kplant_doctors_test_page();
		$content = kplant_t5_doctor_markup( array( 'title' => '본문 제목', 'photo' => array( 'src' => home_url( '/doctor.webp' ), 'alt' => '게시본 사진 & 설명' ), 'career' => array( array( '전문의', '통합치의학과 전문의' ), array( '학력', '대학 의학과 박사' ) ), 'philosophy' => array( '철학' ) ) );
		$second = $ids[] = kplant_doctors_test_page( array( 'post_parent' => $parent, 'post_title' => '두 번째 원장', 'menu_order' => 20, 'post_content' => $content ) );
		$first = $ids[] = kplant_doctors_test_page( array( 'post_parent' => $parent, 'post_title' => '첫 번째 원장', 'menu_order' => 10, 'post_content' => $content ) );
		foreach ( array( 'draft', 'private' ) as $status ) {
			$ids[] = kplant_doctors_test_page( array( 'post_parent' => $parent, 'post_status' => $status, 'post_title' => '숨긴 원장 ' . $status, 'post_content' => $content ) );
		}
		$ids[] = kplant_doctors_test_page( array( 'post_parent' => $parent, 'post_title' => '병원 페이지', 'post_content' => kplant_t5_team_markup( array( 'title' => '목록', 'intro' => array( '안내' ) ) ) ) );
		$ids[] = kplant_doctors_test_page( array( 'post_parent' => $first, 'post_title' => '손자 원장', 'post_content' => $content ) );
		\Kplant\Core\Nav::flush();
		$html = Kplant_Theme_Blocks::doctorCards( array(), (object) array( 'context' => array( 'postId' => $parent ) ) );
		assert_same( 2, substr_count( $html, '<article ' ) );
		assert_same( true, strpos( $html, '첫 번째 원장' ) < strpos( $html, '두 번째 원장' ) );
		foreach ( array( '숨긴 원장', '병원 페이지', '손자 원장', '본문 제목' ) as $excluded ) {
			assert_same( false, str_contains( $html, $excluded ), $excluded );
		}
		foreach ( array( '통합치의학과 전문의', '대학 의학과 박사', 'alt="게시본 사진 &amp; 설명"', 'src="' . home_url( '/doctor.webp' ) . '"', 'href="' . get_permalink( $first ) . '"', '자세히 보기' ) as $expected ) {
			assert_same( true, str_contains( $html, $expected ), $expected );
		}
	} finally { kplant_doctors_test_cleanup( ...array_reverse( $ids ) ); }
} );

test( 'doctor-cards: 비밀번호 보호 원장은 익명·로그인 모두 카드에서 빠진다(Codex P1)', function () {
	$ids    = array();
	$before = get_current_user_id();
	try {
		$parent  = $ids[] = kplant_doctors_test_page();
		$content = kplant_t5_doctor_markup( array( 'title' => '보호 원장', 'photo' => array( 'src' => home_url( '/protected-doctor.webp' ), 'alt' => '보호 사진' ), 'career' => array( array( '전문의', 'PASSWORD_PRIVATE_CAREER' ) ), 'philosophy' => array() ) );
		$open    = kplant_t5_doctor_markup( array( 'title' => '공개 원장', 'career' => array( array( '전문의', '공개 자격' ) ), 'philosophy' => array() ) );
		$ids[]   = kplant_doctors_test_page( array( 'post_parent' => $parent, 'post_title' => '보호 원장', 'menu_order' => 10, 'post_password' => 'secret-pass', 'post_content' => $content ) );
		$ids[]   = kplant_doctors_test_page( array( 'post_parent' => $parent, 'post_title' => '공개 원장', 'menu_order' => 20, 'post_content' => $open ) );
		\Kplant\Core\Nav::flush();
		foreach ( array( 0, (int) get_user_by( 'login', 'admin' )->ID ) as $user ) {
			wp_set_current_user( $user );
			$html = Kplant_Theme_Blocks::doctorCards( array(), (object) array( 'context' => array( 'postId' => $parent ) ) );
			assert_same( 1, substr_count( $html, '<article ' ), "user {$user}" );
			foreach ( array( '보호 원장', 'PASSWORD_PRIVATE_CAREER', 'protected-doctor.webp', '보호 사진' ) as $leak ) {
				assert_same( false, str_contains( $html, $leak ), "user {$user}: {$leak}" );
			}
			assert_same( true, str_contains( $html, '공개 자격' ), "user {$user}" );
		}
	} finally {
		wp_set_current_user( $before );
		kplant_doctors_test_cleanup( ...array_reverse( $ids ) );
	}
} );

test( 'doctor-cards: 제목에 겹치는 직함 제외·다른 자격 유지', function () {
	$ids = array();
	try {
		$parent = $ids[] = kplant_doctors_test_page();
		$ids[] = kplant_doctors_test_page( array( 'post_parent' => $parent, 'post_title' => '강인식 대표원장', 'post_content' => kplant_t5_doctor_markup( array( 'title' => '강인식 대표원장', 'career' => array( array( '직함', '대표원장' ), array( '전문의', '통합치의학과 전문의' ), array( '학력', '연세대학교 치과대학 영상치의학 박사 과정수료' ) ), 'philosophy' => array() ) ) ) );
		\Kplant\Core\Nav::flush();
		$html = Kplant_Theme_Blocks::doctorCards( array(), (object) array( 'context' => array( 'postId' => $parent ) ) );
		assert_same( true, str_contains( $html, '<h2 class="kplant-doctor__name">강인식 대표원장</h2>' ) );
		assert_same( false, str_contains( $html, '<li>대표원장</li>' ), '제목에 있는 직함은 자격 목록에서 제외' );
		assert_same( true, str_contains( $html, '<ul class="kplant-doctor__creds"><li>통합치의학과 전문의</li><li>연세대학교 치과대학 영상치의학 박사 과정수료</li></ul>' ), '다른 자격은 순서대로 유지' );
	} finally { kplant_doctors_test_cleanup( ...array_reverse( $ids ) ); }
} );

test( 'doctor-cards: 사진 없는 원장도 글자·링크 표시, 대상 없음은 빈 출력', function () {
	$ids = array();
	try {
		$parent = $ids[] = kplant_doctors_test_page();
		$block = (object) array( 'context' => array( 'postId' => $parent ) );
		\Kplant\Core\Nav::flush();
		assert_same( '', Kplant_Theme_Blocks::doctorCards( array(), $block ) );
		$ids[] = kplant_doctors_test_page( array( 'post_parent' => $parent, 'post_title' => '사진 없는 원장', 'post_content' => kplant_t5_doctor_markup( array( 'title' => '원장', 'career' => array( array( '전문의', '게시본 자격' ) ), 'philosophy' => array() ) ) ) );
		\Kplant\Core\Nav::flush();
		$html = Kplant_Theme_Blocks::doctorCards( array(), $block );
		assert_same( true, str_contains( $html, '사진 없는 원장' ) && str_contains( $html, '게시본 자격' ) && str_contains( $html, '자세히 보기' ) );
		assert_same( false, str_contains( $html, '<img' ) );
		assert_same( '', Kplant_Theme_Blocks::doctorCards( array(), (object) array( 'context' => array( 'postId' => 0 ) ) ) );
	} finally { kplant_doctors_test_cleanup( ...array_reverse( $ids ) ); }
} );

test( '병원 제공 자료: 화면은 링크 없는 글자, Graph citation은 빈 url 키 제외', function () {
	$title = '서울케이플란트치과 병원 제공 자료(2026-10-22 받음)';
	$id = kplant_doctors_test_page( array(), array( 'kplant_data_asof' => '2026-10-22', 'kplant_sources' => array( array( 'title' => $title, 'accessed' => '2026-10-22' ) ) ) );
	try {
		$html = Kplant_Theme_Blocks::sources( array(), (object) array( 'context' => array( 'postId' => $id ) ) );
		assert_same( true, str_contains( $html, $title ) );
		assert_same( false, str_contains( $html, '<a ' ) );
		assert_same( array( array( '@type' => 'CreativeWork', 'name' => $title ) ), \Kplant\Core\Schema\Graph::page( get_post( $id ) )['citation'] );
	} finally { kplant_doctors_test_cleanup( $id ); }
} );

test( '출처 정리: 주소 없는 병원 제공 자료만 유지, 의학 출처·제목 없음·잘못된 주소 삭제', function () {
	$provided = array( 'title' => '병원 제공 자료', 'url' => '', 'accessed' => '2026-10-22' );
	assert_same( array( $provided ), \Kplant\Core\PageMeta::sanitizeSources( array( $provided ) ), '주소 없음 유지' );
	assert_same( array(), \Kplant\Core\PageMeta::sanitizeSources( array( array( 'title' => '의학 출처' ), array( 'title' => '', 'url' => 'https://example.org/' ) ) ), '일반 출처 주소 없음·제목 없음 삭제' );
	foreach ( array( 'javascript:alert(1)', 'not-a-url', '/relative', 'https://' ) as $invalid ) {
		assert_same( array(), \Kplant\Core\PageMeta::sanitizeSources( array( array( 'title' => '병원 제공 자료', 'url' => $invalid ) ) ), '잘못된 주소: ' . $invalid );
	}
	foreach ( array( true, 123, array() ) as $invalid ) {
		assert_same( array(), \Kplant\Core\PageMeta::sanitizeSources( array( array( 'title' => '병원 제공 자료', 'url' => $invalid ) ) ), '주소 문자열만 허용' );
	}
} );

test( '의학 정보 출처 REST 저장도 같은 규칙: 병원 자료 유지·의학 출처와 잘못된 주소 삭제', function () {
	$id = kplant_doctors_test_page();
	$before = get_current_user_id();
	wp_set_current_user( get_user_by( 'login', 'admin' )->ID );
	try {
		$provided = array( 'title' => '병원 제공 자료', 'url' => '', 'accessed' => '2026-10-22' );
		$request = new WP_REST_Request( 'POST', '/wp/v2/pages/' . $id );
		$request->set_param( 'meta', array( 'kplant_sources' => array( $provided, array( 'title' => '의학 출처', 'url' => '' ), array( 'title' => '병원 제공 자료', 'url' => 'javascript:alert(1)' ) ) ) );
		$response = rest_do_request( $request );
		assert_same( 200, $response->get_status() );
		assert_same( array( $provided ), $response->get_data()['meta']['kplant_sources'] );
		assert_same( array( $provided ), get_post_meta( $id, 'kplant_sources', true ) );
	} finally {
		wp_set_current_user( $before );
		kplant_doctors_test_cleanup( $id );
	}
} );

test( 'doctor-cards: 이력 표의 앞 3줄(요약)만 카드에 — 주요경력 등 긴 목록 줄은 원장 페이지에서만(2026-11-25)', function () {
	$ids = array();
	try {
		$parent = $ids[] = kplant_doctors_test_page();
		$career = array( array( '직함', '대표원장' ), array( '전문의', '통합치의학과 전문의' ), array( '학력', '연세대학교 치과대학 영상치의학 박사 과정수료' ), array( '주요경력', 'LONG_CAREER_ROW' ), array( '출간 저서', 'LONG_BOOK_ROW' ) );
		$ids[]  = kplant_doctors_test_page( array( 'post_parent' => $parent, 'post_title' => '강인식 대표원장', 'post_content' => kplant_t5_doctor_markup( array( 'title' => '강인식 대표원장', 'career' => $career, 'philosophy' => array() ) ) ) );
		\Kplant\Core\Nav::flush();
		$html = Kplant_Theme_Blocks::doctorCards( array(), (object) array( 'context' => array( 'postId' => $parent ) ) );
		assert_same( 3, Kplant_Theme_Blocks::CARD_CAREER_ROWS );
		assert_same( true, str_contains( $html, '<ul class="kplant-doctor__creds"><li>통합치의학과 전문의</li><li>연세대학교 치과대학 영상치의학 박사 과정수료</li></ul>' ), '요약 줄만: ' . $html );
		foreach ( array( 'LONG_CAREER_ROW', 'LONG_BOOK_ROW' ) as $hidden ) {
			assert_same( false, str_contains( $html, $hidden ), $hidden );
		}
	} finally { kplant_doctors_test_cleanup( ...array_reverse( $ids ) ); }
} );

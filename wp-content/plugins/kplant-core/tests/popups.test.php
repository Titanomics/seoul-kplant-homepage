<?php
/**
 * 홈 팝업(Popups — 2026-11-27): 기간 계산·고칠 점·금지 표현·권한·게시 막기·화면 HTML. `pnpm test:php`
 *
 * 러너는 REST 요청 안에서 돈다. 사용자를 바꿔 가며 확인하고 끝나면 원래 사용자로 되돌린다. 만든 팝업은 시험마다 지운다.
 */

use Kplant\Core\Popups;
use Kplant\Core\Roles;

/** 사용자 $login 으로 $fn 실행 뒤 원래 사용자로. */
function kplant_pop_as( string $login, callable $fn ): mixed {
	$before = get_current_user_id();
	$user   = get_user_by( 'login', $login );
	if ( ! $user ) {
		throw new Kplant_Assertion_Failed( "시험 계정 없음: $login" );
	}
	wp_set_current_user( $user->ID );
	try {
		return $fn( $user );
	} finally {
		wp_set_current_user( $before );
	}
}

/** 팝업 하나(임시글로 만들고 값 넣은 뒤 $status 로). @return int 글 ID */
function kplant_pop_make( string $title, array $meta, string $status = 'publish', int $order = 0 ): int {
	$id = wp_insert_post(
		array(
			'post_type'   => Popups::TYPE,
			'post_title'  => $title,
			'post_status' => 'draft',
			'menu_order'  => $order,
		),
		true
	);
	if ( is_wp_error( $id ) ) {
		throw new Kplant_Assertion_Failed( '팝업 만들기 실패: ' . $id->get_error_message() );
	}
	$keys = array(
		'text'  => Popups::META_TEXT,
		'link'  => Popups::META_LINK,
		'start' => Popups::META_START,
		'end'   => Popups::META_END,
	);
	foreach ( $meta as $k => $v ) {
		update_post_meta( $id, $keys[ $k ], $v );
	}
	if ( 'draft' !== $status ) {
		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => $status,
			)
		);
	}
	return (int) $id;
}

function kplant_pop_cleanup( int ...$ids ): void {
	foreach ( $ids as $id ) {
		if ( $id > 0 ) {
			wp_delete_post( $id, true );
		}
	}
}

/** 바르게 채운 값. */
function kplant_pop_ok( array $over = array() ): array {
	return $over + array(
		'text'  => '12월 25일(목) 성탄절 휴진, 12월 31일(수) 오후 1시까지 진료',
		'link'  => '/notices/',
		'start' => '2026-12-01',
		'end'   => '2026-12-31',
	);
}

// ── 기간 계산 ─────────────────────────────────────────────

test(
	'기간: 시작일·끝일 모두 그날 포함, 끝일 다음 날 끝남, 시작 전 = 시작 전, 시작일 빈칸 = 바로',
	function () {
		$cases = array(
			array( '2026-12-01', '2026-12-31', '2026-11-30', 'scheduled' ),
			array( '2026-12-01', '2026-12-31', '2026-12-01', 'active' ),
			array( '2026-12-01', '2026-12-31', '2026-12-15', 'active' ),
			array( '2026-12-01', '2026-12-31', '2026-12-31', 'active' ),
			array( '2026-12-01', '2026-12-31', '2027-01-01', 'ended' ),
			array( '', '2026-12-31', '2026-01-01', 'active' ),
			array( '', '2026-12-31', '2027-01-01', 'ended' ),
			array( '2026-12-05', '2026-12-05', '2026-12-05', 'active' ),
			array( '2026-12-05', '2026-12-05', '2026-12-06', 'ended' ),
		);
		foreach ( $cases as [ $start, $end, $today, $want ] ) {
			assert_same( $want, Popups::window( $start, $end, $today ), "$start ~ $end · 오늘 $today" );
		}
	}
);

test(
	'기간: 끝일 없음·틀린 날짜·끝일 < 시작일 = invalid(보이지 않음)',
	function () {
		foreach ( array( array( '2026-12-01', '' ), array( '2026-12-01', '2026-02-30' ), array( '2026-13-01', '2026-12-31' ), array( '2026-12-10', '2026-12-09' ), array( '20261201', '2026-12-31' ) ) as [ $start, $end ] ) {
			assert_same( 'invalid', Popups::window( $start, $end, '2026-12-05' ), "$start ~ $end" );
		}
	}
);

test(
	'오늘 = 서울 날짜(필터 kplant_now) — UTC 2026-11-30 15:30 은 서울 12-01',
	function () {
		$fix = static fn(): DateTimeImmutable => new DateTimeImmutable( '2026-11-30T15:30:00Z' );
		add_filter( 'kplant_now', $fix );
		try {
			assert_same( '2026-12-01', Popups::today() );
		} finally {
			remove_filter( 'kplant_now', $fix );
		}
	}
);

// ── 고칠 점·금지 표현 ───────────────────────────────────────

test(
	'고칠 점: 바르게 채우면 없음, 칸마다 코드',
	function () {
		assert_same( array( 'codes' => array(), 'hit' => '' ), Popups::problems( '12월 진료일정 안내', kplant_pop_ok() ) );
		assert_same( array( 'codes' => array(), 'hit' => '' ), Popups::problems( '12월 진료일정 안내', kplant_pop_ok( array( 'link' => '', 'start' => '' ) ) ), '주소·시작일은 선택' );
		$code = static fn( string $title, array $over ): array => Popups::problems( $title, kplant_pop_ok( $over ) )['codes'];
		assert_same( array( 'title_missing' ), $code( '  ', array() ) );
		assert_same( array( 'title_too_long' ), $code( str_repeat( '가', 41 ), array() ) );
		assert_same( array(), $code( str_repeat( '가', 40 ), array() ), '40자는 통과' );
		assert_same( array( 'text_missing' ), $code( '안내', array( 'text' => '' ) ) );
		assert_same( array( 'text_too_long' ), $code( '안내', array( 'text' => str_repeat( '가', 501 ) ) ) );
		assert_same( array( 'link_invalid' ), $code( '안내', array( 'link' => 'javascript:alert(1)' ) ) );
		assert_same( array( 'link_invalid' ), $code( '안내', array( 'link' => '//evil.example/' ) ) );
		assert_same( array(), $code( '안내', array( 'link' => 'https://blog.naver.com/seoulkdent' ) ), 'https 주소' );
		assert_same( array( 'start_invalid' ), $code( '안내', array( 'start' => '2026-02-30' ) ) );
		assert_same( array( 'end_missing' ), $code( '안내', array( 'end' => '' ) ) );
		assert_same( array( 'end_invalid' ), $code( '안내', array( 'end' => '12/31' ) ) );
		assert_same( array( 'end_before_start' ), $code( '안내', array( 'start' => '2026-12-10', 'end' => '2026-12-09' ) ) );
	}
);

test(
	'금지 표현(AD_BANNED 와 같은 식): 제목·글 어디든 걸리면 banned + 걸린 말',
	function () {
		assert_same( array( 'codes' => array( 'banned' ), 'hit' => '이벤트' ), Popups::problems( '연말 이벤트 안내', kplant_pop_ok() ) );
		assert_same( array( 'codes' => array( 'banned' ), 'hit' => '할인' ), Popups::problems( '독감 접종 안내', kplant_pop_ok( array( 'text' => '12월 독감 접종 할인' ) ) ) );
		foreach ( array( '최고', '1위', '100%', '완치', '후기', '임플란트 전문', '이벤트', '보증' ) as $word ) {
			assert_same( true, null !== Popups::bannedHit( "안내 $word" ), $word );
		}
		foreach ( array( '12월 진료일정 안내', '통합치의학과 전문의 진료', '화·목 야간진료 20:30까지', '성탄절 휴진 안내' ) as $text ) {
			assert_same( null, Popups::bannedHit( $text ), $text );
		}
	}
);

test(
	'편집 화면 입력 정리: 문자열 아닌 값은 빈칸, 순서 0~999, 태그 제거',
	function () {
		$f = Popups::fields(
			array(
				'kplant_popup_text'  => array( 'x' ),
				'kplant_popup_link'  => '/notices/',
				'kplant_popup_start' => '2026-12-01',
				'kplant_popup_end'   => '2026-12-31',
				'kplant_popup_order' => '5000',
			)
		);
		assert_same( '', $f['text'] );
		assert_same( 999, $f['order'] );
		assert_same( true, $f['link_ok'] );
		assert_same( "휴진\n안내", Popups::fields( array( 'kplant_popup_text' => "<b>휴진</b>\n안내" ) )['text'] );
		assert_same( false, Popups::fields( array( 'kplant_popup_link' => 'javascript:alert(1)' ) )['link_ok'] );
	}
);

// ── 권한 ───────────────────────────────────────────────

test(
	'권한: 직원(staff1·seedbot)·원장·관리자는 팝업 만들기·게시·고치기·지우기(남의 것 포함), 칼럼 봇·비로그인은 불가',
	function () {
		$type = get_post_type_object( Popups::TYPE );
		assert_same( true, null !== $type, '글 종류 kplant_popup' );
		$id = kplant_pop_as( 'admin', static fn(): int => kplant_pop_make( '권한 시험', kplant_pop_ok( array( 'start' => '', 'end' => '2099-12-31' ) ) ) );
		try {
			foreach ( array( 'staff1' => true, 'seedbot' => true, 'director1' => true, 'admin' => true, 'columnbot' => false ) as $login => $want ) {
				$user = get_user_by( 'login', $login );
				foreach ( array( 'create_posts', 'publish_posts', 'edit_posts', 'edit_others_posts', 'delete_published_posts' ) as $cap ) {
					assert_same( $want, user_can( $user, $type->cap->$cap ), "$login · $cap" );
				}
				foreach ( array( 'edit_post', 'delete_post' ) as $meta ) {
					assert_same( $want, user_can( $user, $meta, $id ), "$login · $meta(관리자가 만든 팝업)" );
				}
			}
			assert_same( false, user_can( 0, 'edit_post', $id ), '비로그인 · edit_post' );
			assert_same( true, get_role( Roles::STAFF )->has_cap( Popups::CAPABILITY ), '직원 역할에 kplant_manage_popups' );
			assert_same( true, get_role( 'administrator' )->has_cap( Popups::CAPABILITY ), '관리자 역할' );
			assert_same( false, get_role( Roles::COLUMNBOT )->has_cap( Popups::CAPABILITY ), '칼럼 봇 역할에는 없음' );
			assert_same( false, get_role( Roles::STAFF )->has_cap( 'publish_pages' ), '직원 고정 페이지 게시는 여전히 불가' );
		} finally {
			kplant_pop_cleanup( $id );
		}
	}
);

test(
	'글 종류: 공개 주소·검색·REST·메뉴 연결 없음(관리 화면만)',
	function () {
		$type = get_post_type_object( Popups::TYPE );
		assert_same( array( false, false, true, false, false, true ), array( $type->public, $type->publicly_queryable, $type->exclude_from_search, $type->show_in_rest, $type->show_in_nav_menus, $type->show_ui ) );
		assert_same( false, is_post_type_viewable( Popups::TYPE ) );
	}
);

// ── 게시 막기 ─────────────────────────────────────────────

test(
	'직원이 게시: 바르면 publish, 금지 표현·끝일 없음·글 없음이면 임시글(draft)',
	function () {
		$ids = kplant_pop_as(
			'staff1',
			static fn(): array => array(
				'ok'     => kplant_pop_make( '12월 진료일정 안내', kplant_pop_ok() ),
				'banned' => kplant_pop_make( '연말 이벤트 안내', kplant_pop_ok() ),
				'no_end' => kplant_pop_make( '진료일정', kplant_pop_ok( array( 'end' => '' ) ) ),
				'empty'  => kplant_pop_make( '진료일정', kplant_pop_ok( array( 'text' => '' ) ) ),
			)
		);
		try {
			assert_same( 'publish', get_post_status( $ids['ok'] ), '바른 팝업' );
			foreach ( array( 'banned', 'no_end', 'empty' ) as $k ) {
				assert_same( 'draft', get_post_status( $ids[ $k ] ), $k );
			}
		} finally {
			kplant_pop_cleanup( ...array_values( $ids ) );
		}
	}
);

test(
	'게시된 팝업의 저장 값이 나중에 금지 표현으로 바뀌어도 화면 목록(active)에서 빠진다',
	function () {
		$id = kplant_pop_as( 'staff1', static fn(): int => kplant_pop_make( '진료일정', kplant_pop_ok() ) );
		try {
			assert_same( array( $id ), wp_list_pluck( Popups::active( array( get_post( $id ) ), '2026-12-10' ), 'ID' ) );
			update_post_meta( $id, Popups::META_TEXT, '연말 할인' );
			assert_same( array(), Popups::active( array( get_post( $id ) ), '2026-12-10' ) );
		} finally {
			kplant_pop_cleanup( $id );
		}
	}
);

// ── 화면 목록·HTML ──────────────────────────────────────────

test(
	'화면 목록: 게시 + 기간 안만, 순서(작은 수 먼저), 최대 3개',
	function () {
		$ids = kplant_pop_as(
			'staff1',
			static fn(): array => array(
				'b'      => kplant_pop_make( '두 번째', kplant_pop_ok(), 'publish', 2 ),
				'a'      => kplant_pop_make( '첫 번째', kplant_pop_ok(), 'publish', 1 ),
				'd'      => kplant_pop_make( '네 번째', kplant_pop_ok(), 'publish', 4 ),
				'c'      => kplant_pop_make( '세 번째', kplant_pop_ok(), 'publish', 3 ),
				'ended'  => kplant_pop_make( '끝남', kplant_pop_ok( array( 'end' => '2026-12-09' ) ) ),
				'later'  => kplant_pop_make( '시작 전', kplant_pop_ok( array( 'start' => '2026-12-11' ) ) ),
				'draft'  => kplant_pop_make( '임시글', kplant_pop_ok(), 'draft' ),
			)
		);
		try {
			$posts = array_map( 'get_post', array_values( $ids ) );
			assert_same( array( '첫 번째', '두 번째', '세 번째' ), wp_list_pluck( Popups::active( $posts, '2026-12-10' ), 'post_title' ) );
		} finally {
			kplant_pop_cleanup( ...array_values( $ids ) );
		}
	}
);

test(
	'화면 HTML: hidden 묶음·비모달 대화상자·제목 h2(이름)·글 팝업은 글자·주소 링크·두 단추, 기간 data 속성',
	function () {
		$id = kplant_pop_as( 'staff1', static fn(): int => kplant_pop_make( '성탄절 휴진 안내', kplant_pop_ok( array( 'text' => "12월 25일 휴진\n26일 정상 진료" ) ) ) );
		try {
			$html = Popups::markup( array( get_post( $id ) ), '2026-12-10' );
			assert_same( 1, preg_match( '/^<div class="kplant-popups" data-kplant-popups data-today="2026-12-10" hidden>/', $html ), '묶음 hidden' );
			assert_same( 1, substr_count( $html, 'role="dialog" aria-modal="false" aria-labelledby="kplant-popup-' . $id . '-title"' ), '대화상자' );
			assert_same( true, str_contains( $html, '<h2 class="kplant-popup__title" id="kplant-popup-' . $id . '-title">성탄절 휴진 안내</h2>' ), '제목' );
			assert_same( true, str_contains( $html, '12월 25일 휴진<br>' ), '줄바꿈' );
			assert_same( true, str_contains( $html, 'href="' . esc_url( home_url( '/notices/' ) ) . '">자세히 보기</a>' ), '주소' );
			assert_same( true, str_contains( $html, 'data-start="2026-12-01" data-end="2026-12-31"' ), '기간' );
			assert_same( true, str_contains( $html, '>오늘 하루 보지 않기</button>' ) && str_contains( $html, '>닫기</button>' ), '단추' );
			assert_same( 0, preg_match( '/<h1|<script|cookie/i', $html ), 'h1·스크립트·쿠키 없음' );
		} finally {
			kplant_pop_cleanup( $id );
		}
	}
);

test(
	'화면 HTML: 그림 팝업 — img alt = 글(그림 속 글자), 지연 로딩, 주소 없으면 원본 그림으로',
	function () {
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$upload = wp_upload_bits( 'kplant-popup-test-' . wp_generate_password( 6, false ) . '.png', null, base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==' ) );
		assert_same( false, (bool) $upload['error'], '시험 그림 올리기' );
		$att = wp_insert_attachment( array( 'post_mime_type' => 'image/png', 'post_title' => 'popup test', 'post_status' => 'inherit' ), $upload['file'] );
		wp_update_attachment_metadata( $att, wp_generate_attachment_metadata( $att, $upload['file'] ) );
		$id = kplant_pop_as( 'staff1', static fn(): int => kplant_pop_make( '진료일정', kplant_pop_ok( array( 'link' => '' ) ) ) );
		set_post_thumbnail( $id, $att );
		try {
			$html = Popups::markup( array( get_post( $id ) ), '2026-12-10' );
			assert_same( 1, preg_match( '/<a class="kplant-popup__media" href="([^"]+)"><img [^>]*>/', $html, $m ), '그림 링크' );
			assert_same( wp_get_attachment_url( $att ), html_entity_decode( $m[1] ), '주소 없음 → 원본 그림' );
			assert_same( true, str_contains( $m[0], 'alt="' . esc_attr( kplant_pop_ok()['text'] ) . '"' ), 'alt = 글' );
			assert_same( true, str_contains( $m[0], 'loading="lazy"' ), '지연 로딩' );
			assert_same( false, str_contains( $html, 'kplant-popup__text' ), '그림 팝업은 글 문단 없음(대체 글로만)' );
		} finally {
			kplant_pop_cleanup( $id );
			wp_delete_attachment( $att, true );
		}
	}
);

// ── Neon 교차 검토 보강(2026-11-27) ─────────────────────────────

test(
	'끝난 팝업이 50개 넘게 쌓여도(순서 0) 지금 팝업(순서 1)이 홈 목록에 든다 — 끝난 것은 DB 에서 먼저 거른다',
	function () {
		$today = '2026-12-10';
		$ids   = kplant_pop_as(
			'admin',
			static function (): array {
				$ids = array();
				for ( $i = 0; $i < 52; $i++ ) {
					$ids[] = kplant_pop_make( "끝난 안내 $i", kplant_pop_ok( array( 'start' => '2026-01-01', 'end' => '2026-01-31' ) ), 'publish', 0 );
				}
				$ids[] = kplant_pop_make( '지금 안내', kplant_pop_ok(), 'publish', 1 );
				$ids[] = kplant_pop_make( '시작 전 안내', kplant_pop_ok( array( 'start' => '2026-12-20' ) ), 'publish', 0 );
				$ids[] = kplant_pop_make( '시작일 없는 안내', kplant_pop_ok( array( 'start' => '' ) ), 'publish', 2 );
				return $ids;
			}
		);
		try {
			$titles = wp_list_pluck( Popups::candidates( $today ), 'post_title' );
			assert_same( array( '지금 안내', '시작일 없는 안내' ), array_values( array_intersect( $titles, array( '지금 안내', '시작일 없는 안내', '시작 전 안내' ) ) ), '후보 = 기간 안' );
			assert_same( array(), array_values( preg_grep( '/^끝난 안내/', $titles ) ), '끝난 팝업은 후보 아님' );
			assert_same( array( '지금 안내', '시작일 없는 안내' ), wp_list_pluck( Popups::active( Popups::candidates( $today ), $today ), 'post_title' ) );
		} finally {
			kplant_pop_cleanup( ...$ids );
		}
	}
);

test(
	'게시 막기 경로: 예약(future)·비공개(private)·meta_input 으로 함께 넣은 금지 표현도 임시글로',
	function () {
		$ids = kplant_pop_as(
			'staff1',
			static function (): array {
				$future  = kplant_pop_make( '연말 할인 안내', kplant_pop_ok(), 'draft' );
				$private = kplant_pop_make( '진료 안내', kplant_pop_ok( array( 'text' => '최고의 진료' ) ), 'draft' );
				wp_update_post( array( 'ID' => $future, 'post_status' => 'future', 'post_date' => '2099-01-01 09:00:00', 'post_date_gmt' => '2099-01-01 00:00:00' ) );
				wp_update_post( array( 'ID' => $private, 'post_status' => 'private' ) );
				$meta = (int) wp_insert_post(
					array(
						'post_type'   => Popups::TYPE,
						'post_title'  => '진료 안내',
						'post_status' => 'publish',
						'meta_input'  => array(
							Popups::META_TEXT => '완치 보장',
							Popups::META_END  => '2026-12-31',
						),
					)
				);
				$clean = (int) wp_insert_post(
					array(
						'post_type'   => Popups::TYPE,
						'post_title'  => '진료 안내',
						'post_status' => 'publish',
						'meta_input'  => array(
							Popups::META_TEXT => '12월 진료 안내',
							Popups::META_END  => '2026-12-31',
						),
					)
				);
				return compact( 'future', 'private', 'meta', 'clean' );
			}
		);
		try {
			assert_same( 'draft', get_post_status( $ids['future'] ), '예약' );
			assert_same( 'draft', get_post_status( $ids['private'] ), '비공개' );
			assert_same( 'draft', get_post_status( $ids['meta'] ), 'meta_input 금지 표현' );
			assert_same( 'publish', get_post_status( $ids['clean'] ), 'meta_input 바른 값' );
		} finally {
			kplant_pop_cleanup( ...array_values( $ids ) );
		}
	}
);

test(
	'편집 화면 저장(nonce·$_POST): 칸 값이 저장되고 순서가 menu_order 로, 금지 표현이면 임시글이지만 입력은 남는다',
	function () {
		$before = $_POST;
		$ids    = array();
		try {
			kplant_pop_as(
				'staff1',
				static function () use ( &$ids ): void {
					foreach ( array( 'ok' => '12월 진료 안내', 'bad' => '12월 이벤트 안내' ) as $k => $text ) {
						$_POST = array(
							Popups::NONCE_FIELD => wp_create_nonce( Popups::NONCE ),
							'kplant_popup_text'  => $text,
							'kplant_popup_link'  => '/notices/',
							'kplant_popup_start' => '2026-12-01',
							'kplant_popup_end'   => '2026-12-31',
							'kplant_popup_order' => '7',
						);
						$ids[ $k ] = (int) wp_insert_post( $_POST + array( 'post_type' => Popups::TYPE, 'post_title' => '안내', 'post_status' => 'publish' ) );
					}
				}
			);
			assert_same( 'publish', get_post_status( $ids['ok'] ) );
			assert_same( 7, (int) get_post( $ids['ok'] )->menu_order, '순서 → menu_order' );
			assert_same( array( 'text' => '12월 진료 안내', 'link' => '/notices/', 'start' => '2026-12-01', 'end' => '2026-12-31' ), Popups::stored( $ids['ok'] ) );
			assert_same( 'draft', get_post_status( $ids['bad'] ), '금지 표현 → 임시글' );
			assert_same( '12월 이벤트 안내', Popups::stored( $ids['bad'] )['text'], '입력은 남김' );
			$loc = Popups::redirectLocation( 'post.php?post=' . $ids['bad'] . '&action=edit&message=6', $ids['bad'] );
			assert_same( false, str_contains( $loc, 'message=6' ), 'WP "게시됨" 알림 뺌' );
		} finally {
			$_POST = $before;
			kplant_pop_cleanup( ...array_values( $ids ) );
		}
	}
);

test(
	'목록 상태 문구(예약·검토 대기·비공개·임시글·휴지통)와 주소 500자 상한',
	function () {
		$post = static fn( string $status ): WP_Post => new WP_Post( (object) array( 'ID' => 0, 'post_type' => Popups::TYPE, 'post_status' => $status, 'post_title' => '안내' ) );
		$f    = kplant_pop_ok();
		assert_same( '예약됨(안 보임 — 게시 날짜 뒤 기간을 따름)', Popups::state( $post( 'future' ), $f ) );
		assert_same( '검토 대기(안 보임)', Popups::state( $post( 'pending' ), $f ) );
		assert_same( '비공개(안 보임)', Popups::state( $post( 'private' ), $f ) );
		assert_same( '임시글(안 보임)', Popups::state( $post( 'draft' ), $f ) );
		assert_same( '휴지통', Popups::state( $post( 'trash' ), $f ) );
		assert_same( null, Popups::link( '/' . str_repeat( 'a', 500 ) ), '501자' );
		assert_same( '/' . str_repeat( 'a', 499 ), Popups::link( '/' . str_repeat( 'a', 499 ) ), '500자' );
	}
);

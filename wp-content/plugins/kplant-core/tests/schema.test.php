<?php
/**
 * Task 6 — 페이지 메타·검토 자동 기록·구조화 데이터(한 @graph)·검토 배지·경로 조회. `pnpm test:php`
 *
 * 진료시간 데이터는 Store::config()+Rules 만 쓴다(화면 바·표와 같은 값). "오늘"은 Rules::today()(필터 kplant_now).
 * 옵션 kplant_hours 는 건드리지 않는다(pre_option 필터로 흉내). 만든 글은 시험마다 지운다. 끝나면 비로그인(0)으로 되돌린다.
 */

use Kplant\Core\PageMeta;
use Kplant\Core\Schema\Graph;

/** kplant_now 를 $now 로, (주면) 옵션 kplant_hours 를 $option 으로 두고 $fn 실행 뒤 걷어낸다. */
function kplant_t6_with( ?DateTimeImmutable $now, ?array $option, callable $fn ): mixed {
	$now_filter    = static fn() => $now;
	$option_filter = static fn() => $option ?? array();
	if ( null !== $now ) {
		add_filter( 'kplant_now', $now_filter );
	}
	add_filter( 'pre_option_kplant_hours', $option_filter );
	try {
		return $fn();
	} finally {
		remove_filter( 'kplant_now', $now_filter );
		remove_filter( 'pre_option_kplant_hours', $option_filter );
	}
}

function kplant_t6_kst( string $datetime ): DateTimeImmutable {
	return new DateTimeImmutable( $datetime, new DateTimeZone( 'Asia/Seoul' ) );
}

/** 사용자 $login 으로 $fn 실행 후 원래 사용자로. */
function kplant_t6_as( string $login, callable $fn ): mixed {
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

/**
 * 관리자로 고정 페이지를 만들고 메타를 넣는다(관리자는 검토 기록 대상 아님). 검토자·검토일은 "원장이 이전에 승인한 기록"을 심는 것이라
 * 맨 뒤에 쓴다 — 관리자가 게시된 페이지의 검토 대상 메타를 바꾸면 검토 기록을 0·'' 으로 쓰기 때문(Task 6 수정 4).
 */
function kplant_t6_page( array $postarr = array(), array $meta = array() ): int {
	$meta = array_diff_key( $meta, array_flip( PageMeta::READONLY_KEYS ) ) + array_intersect_key( $meta, array_flip( PageMeta::READONLY_KEYS ) );
	return kplant_t6_as(
		'admin',
		static function () use ( $postarr, $meta ): int {
			$id = wp_insert_post(
				$postarr + array(
					'post_type'   => 'page',
					'post_status' => 'publish',
					'post_title'  => 'T6 시험 ' . wp_generate_password( 6, false ),
				),
				true
			);
			if ( is_wp_error( $id ) ) {
				throw new Kplant_Assertion_Failed( '시험 페이지 생성 실패: ' . $id->get_error_message() );
			}
			foreach ( $meta as $key => $value ) {
				update_post_meta( $id, $key, $value );
			}
			if ( absint( $meta['kplant_reviewed_by'] ?? 0 ) > 0 ) {
				// 원장 승인 기록을 심으면 그 승인의 지문도 함께(수정 7 결정 1 — 원장이 승인할 때 남는 값과 같다).
				PageMeta::seal( (int) $id );
			}
			return (int) $id;
		}
	);
}

function kplant_t6_cleanup( int ...$ids ): void {
	foreach ( $ids as $id ) {
		if ( $id > 0 ) {
			wp_delete_post( $id, true );
		}
	}
}

/** specialOpeningHoursSpecification → 날짜 → 항목 목록. */
function kplant_t6_special_by_date( array $clinic ): array {
	$by = array();
	foreach ( $clinic['specialOpeningHoursSpecification'] ?? array() as $spec ) {
		assert_same( $spec['validFrom'], $spec['validThrough'], '특별 시간은 하루 단위' );
		$by[ $spec['validFrom'] ][] = $spec;
	}
	return $by;
}

function kplant_t6_closed_spec( string $ymd, string $description ): array {
	return array(
		'@type'        => 'OpeningHoursSpecification',
		'validFrom'    => $ymd,
		'validThrough' => $ymd,
		'opens'        => '00:00',
		'closes'       => '00:00',
		'description'  => $description,
	);
}

// ── 병원 기본 정보(config/clinic.php 한 곳) ─────────────────────────────

test(
	'Graph::clinic() — MedicalClinic 이름·주소·전화·팩스·진료과(Pediatric)·@id, 기본 정보는 config/clinic.php 한 곳에서',
	function () {
		$clinic = kplant_t6_with( kplant_t6_kst( '2026-11-17 10:00' ), null, static fn() => Graph::clinic() );
		assert_same( 'MedicalClinic', $clinic['@type'] );
		assert_same( home_url( '/#clinic' ), $clinic['@id'] );
		assert_same( Graph::clinicId(), $clinic['@id'] );
		assert_same( home_url( '/' ), $clinic['url'] );
		assert_same( '삼성아이웰소아청소년과', $clinic['name'] );
		assert_same( '031-322-7799', $clinic['telephone'] );
		assert_same( '031-322-7798', $clinic['faxNumber'] );
		assert_same( 'Pediatric', $clinic['medicalSpecialty'] );
		assert_same(
			array(
				'@type'           => 'PostalAddress',
				'streetAddress'   => '포곡읍 포곡로 113, 2층(우상빌딩)',
				'addressLocality' => '용인시 처인구',
				'addressRegion'   => '경기도',
				'addressCountry'  => 'KR',
			),
			$clinic['address']
		);
		$info = Graph::clinicInfo();
		assert_same( '경기도 용인시 처인구 포곡읍 포곡로 113, 2층(우상빌딩)', $info['addressText'], '화면용 주소 한 줄' );
		assert_same( $clinic['name'], $info['name'] );
		assert_same( $clinic['telephone'], $info['telephone'] );
	}
);

// ── 주간 진료시간 ───────────────────────────────────────────────────────

test(
	'주간 openingHoursSpecification — 화~금 두 세션·토일 오전, 월요일(정기 휴진) 없음',
	function () {
		$clinic = kplant_t6_with( kplant_t6_kst( '2026-11-17 10:00' ), null, static fn() => Graph::clinic() );
		$weekly = $clinic['openingHoursSpecification'];
		foreach ( $weekly as $spec ) {
			assert_same( false, in_array( 'Monday', (array) $spec['dayOfWeek'], true ), '월요일 없음' );
			assert_same( false, isset( $spec['validFrom'] ), '주간 명세에는 날짜 없음' );
		}
		$tue_fri = array( 'Tuesday', 'Wednesday', 'Thursday', 'Friday' );
		assert_same(
			array(
				array( '@type' => 'OpeningHoursSpecification', 'dayOfWeek' => $tue_fri, 'opens' => '09:00', 'closes' => '13:00' ),
				array( '@type' => 'OpeningHoursSpecification', 'dayOfWeek' => $tue_fri, 'opens' => '14:00', 'closes' => '18:00' ),
				array( '@type' => 'OpeningHoursSpecification', 'dayOfWeek' => array( 'Saturday', 'Sunday' ), 'opens' => '09:00', 'closes' => '13:00' ),
			),
			$weekly
		);
	}
);

test(
	'주간 명세는 설정을 따른다 — 월요일을 열면(closedWeekdays=[]·weekly[1]) 월요일이 들어간다',
	function () {
		$option = array(
			'closedWeekdays' => array(),
			'weekly'         => array( 1 => array( array( 'from' => '10:00', 'to' => '12:00' ) ) ),
		);
		$weekly = kplant_t6_with( kplant_t6_kst( '2026-11-17 10:00' ), $option, static fn() => Graph::clinic()['openingHoursSpecification'] );
		assert_same( array( '@type' => 'OpeningHoursSpecification', 'dayOfWeek' => array( 'Monday' ), 'opens' => '10:00', 'closes' => '12:00' ), $weekly[0] );
	}
);

// ── 앞으로 60일의 휴진·공휴일(specialOpeningHoursSpecification) ─────────

test(
	'kplant_now=2026-11-17 10:00 KST — 11-29(마지막주 일요일) opens=closes=00:00, 12-27 휴진, 12-25·2027-01-01 공휴일 시간',
	function () {
		$clinic = kplant_t6_with( kplant_t6_kst( '2026-11-17 10:00' ), null, static fn() => Graph::clinic() );
		$by     = kplant_t6_special_by_date( $clinic );
		assert_same( array( kplant_t6_closed_spec( '2026-11-29', '정기 휴진(마지막주 일요일)' ) ), $by['2026-11-29'] ?? null, '11-29' );
		assert_same( array( kplant_t6_closed_spec( '2026-12-27', '정기 휴진(마지막주 일요일)' ) ), $by['2026-12-27'] ?? null, '12-27' );
		$holiday = static fn( string $ymd, string $name ): array => array(
			array(
				'@type'        => 'OpeningHoursSpecification',
				'validFrom'    => $ymd,
				'validThrough' => $ymd,
				'opens'        => '09:00',
				'closes'       => '13:00',
				'description'  => $name,
			),
		);
		assert_same( $holiday( '2026-12-25', '기독탄신일' ), $by['2026-12-25'] ?? null, '12-25(금, 공휴일 시간)' );
		assert_same( $holiday( '2027-01-01', '1월 1일' ), $by['2027-01-01'] ?? null, '2027-01-01' );

		// 정기 일정과 같은 날은 넣지 않는다: 지난 날·평일·정기 휴진 월요일·마지막주 아닌 일요일.
		foreach ( array( '2026-11-16', '2026-11-17', '2026-11-18', '2026-11-22', '2026-11-23', '2026-12-20' ) as $ymd ) {
			assert_same( false, isset( $by[ $ymd ] ), "$ymd 없음" );
		}
		// 날짜순, 범위 = 오늘 ~ 오늘+59일.
		$dates = array_keys( $by );
		$sorted = $dates;
		sort( $sorted );
		assert_same( $sorted, $dates, '날짜순' );
		assert_same( true, strcmp( end( $dates ), '2027-01-15' ) <= 0, '60일 안' );
	}
);

test(
	'60일 경계와 예외 — 오늘·오늘+59일 예외는 들어가고 어제·오늘+60일은 빠진다, 임시 진료시간은 세션별 항목',
	function () {
		$option = array(
			'exceptions' => array(
				'2026-11-16' => array( 'closed' => true, 'reason' => '어제' ),
				'2026-11-17' => array( 'closed' => true, 'reason' => '오늘 임시 휴진' ),
				'2026-12-24' => array( array( 'from' => '09:00', 'to' => '11:00' ), array( 'from' => '12:00', 'to' => '15:00' ) ),
				'2027-01-15' => array( 'closed' => true, 'reason' => '마지막 날' ),
				'2027-01-16' => array( 'closed' => true, 'reason' => '범위 밖' ),
				'2026-12-30' => array( 'closed' => true, 'reason' => '' ),
			),
		);
		$by = kplant_t6_with( kplant_t6_kst( '2026-11-17 10:00' ), $option, static fn() => kplant_t6_special_by_date( Graph::clinic() ) );
		assert_same( array( kplant_t6_closed_spec( '2026-11-17', '오늘 임시 휴진' ) ), $by['2026-11-17'] ?? null, '오늘' );
		assert_same( array( kplant_t6_closed_spec( '2027-01-15', '마지막 날' ) ), $by['2027-01-15'] ?? null, '오늘+59' );
		assert_same( false, isset( $by['2026-11-16'] ), '어제 없음' );
		assert_same( false, isset( $by['2027-01-16'] ), '오늘+60 없음' );
		$closed_no_reason = kplant_t6_closed_spec( '2026-12-30', '' );
		unset( $closed_no_reason['description'] );
		assert_same( array( $closed_no_reason ), $by['2026-12-30'] ?? null, '사유 없는 휴진 — description 없음(바도 "오늘 휴진")' );
		$session = static fn( string $from, string $to ): array => array(
			'@type'        => 'OpeningHoursSpecification',
			'validFrom'    => '2026-12-24',
			'validThrough' => '2026-12-24',
			'opens'        => $from,
			'closes'       => $to,
		);
		assert_same( array( $session( '09:00', '11:00' ), $session( '12:00', '15:00' ) ), $by['2026-12-24'] ?? null, '임시 진료시간' );
	}
);

test(
	'공휴일이 정기 일정과 같거나(일요일 설날) 정기 휴진 월요일이어도 공휴일이면 넣는다 — 2027-02',
	function () {
		$by = kplant_t6_with( kplant_t6_kst( '2027-01-20 10:00' ), null, static fn() => kplant_t6_special_by_date( Graph::clinic() ) );
		assert_same( '09:00', $by['2027-02-07'][0]['opens'] ?? null, '02-07(일, 설날) 공휴일 시간' );
		assert_same( '설날', $by['2027-02-07'][0]['description'] ?? null );
		assert_same( array( kplant_t6_closed_spec( '2027-02-08', '정기 휴진(월요일)' ) ), $by['2027-02-08'] ?? null, '02-08(월, 설날 연휴) — 월요일 공휴일 휴진' );
		assert_same( array( kplant_t6_closed_spec( '2027-02-28', '정기 휴진(마지막주 일요일)' ) ), $by['2027-02-28'] ?? null, '02-28 마지막주 일요일' );
	}
);

test(
	'시간대 — UTC 2026-11-16 15:30(= KST 11-17 00:30)의 오늘은 11-17: 11-16 예외는 빠지고 11-17 예외는 들어간다',
	function () {
		$option = array(
			'exceptions' => array(
				'2026-11-16' => array( 'closed' => true, 'reason' => '전날' ),
				'2026-11-17' => array( 'closed' => true, 'reason' => '당일' ),
			),
		);
		$by = kplant_t6_with( new DateTimeImmutable( '2026-11-16T15:30:00Z' ), $option, static fn() => kplant_t6_special_by_date( Graph::clinic() ) );
		assert_same( false, isset( $by['2026-11-16'] ) );
		assert_same( '당일', $by['2026-11-17'][0]['description'] ?? null );
	}
);

// ── 페이지 메타 등록(REST·수정 이력) ─────────────────────────────────

test(
	'메타 6개 + Rank Math 2개 — show_in_rest 등록, wp_post_revision_meta_keys 에 모두 들어간다',
	function () {
		$keys = array( 'kplant_data_asof', 'kplant_reviewed_by', 'kplant_reviewed_at', 'kplant_sources', 'kplant_physician', 'kplant_terms', 'rank_math_title', 'rank_math_description' );
		assert_same( $keys, array_merge( PageMeta::KEYS, PageMeta::RANK_MATH_KEYS ) );
		$registered = get_registered_meta_keys( 'post', 'page' );
		foreach ( $keys as $key ) {
			assert_same( true, isset( $registered[ $key ] ), "$key 등록" );
			assert_same( true, ! empty( $registered[ $key ]['show_in_rest'] ), "$key show_in_rest" );
			assert_same( true, $registered[ $key ]['single'], "$key single" );
		}
		// 우리 필터 함수만으로(시험 도우미가 더하는 키와 섞이지 않게) 8개 모두.
		assert_same( $keys, PageMeta::revisionMetaKeys( array() ) );
		assert_same(
			array( 'footnotes', 'rank_math_title', 'kplant_data_asof', 'kplant_reviewed_by', 'kplant_reviewed_at', 'kplant_sources', 'kplant_physician', 'kplant_terms', 'rank_math_description' ),
			PageMeta::revisionMetaKeys( array( 'footnotes', 'rank_math_title' ) ),
			'기존 키 뒤에 중복 없이 덧붙임'
		);
		$actual = wp_post_revision_meta_keys( 'page' );
		assert_same( array(), array_values( array_diff( $keys, $actual ) ), '실제 필터 결과에 8개 모두' );
	}
);

test(
	'메타 쓰기 권한 — Rank Math·기준일·출처는 edit_post(직원: 초안 O·게시 페이지 X, 원장 O), 검토자·검토일은 누구도 직접 못 씀',
	function () {
		$published = kplant_t6_page();
		// 직원 자신의 초안 — PublishPress 기본값 require_edit_others_drafts=1 은 직원(수정자)이 남의 미게시 글을 못 고치게 한다
		// (revisionary_main.php:1132-1140, defaults_rvy.php:46) → 남의 초안은 edit_post 부터 거짓.
		$draft = kplant_t6_page( array( 'post_status' => 'draft', 'post_author' => get_user_by( 'login', 'staff1' )->ID ) );
		try {
			$can =static fn( string $login, int $id, string $key ): bool => kplant_t6_as( $login, static fn() => current_user_can( 'edit_post_meta', $id, $key ) );
			foreach ( array( 'rank_math_title', 'rank_math_description', 'kplant_data_asof', 'kplant_sources' ) as $key ) {
				assert_same( true, $can( 'staff1', $draft, $key ), "staff1 · 초안 · $key" );
				assert_same( false, $can( 'staff1', $published, $key ), "staff1 · 게시 · $key" );
				assert_same( true, $can( 'director1', $published, $key ), "director1 · 게시 · $key" );
			}
			foreach ( PageMeta::READONLY_KEYS as $key ) {
				foreach ( array( 'staff1', 'director1', 'admin' ) as $login ) {
					assert_same( false, $can( $login, $draft, $key ), "$login · $key 직접 쓰기" );
				}
			}
		} finally {
			kplant_t6_cleanup( $published, $draft );
		}
	}
);

test(
	'메타 정리 — 기준일은 실제 날짜만, 출처는 제목·http(s) 주소가 있는 항목만, 용어는 용어·설명 둘 다',
	function () {
		$id = kplant_t6_page( array( 'post_status' => 'draft' ) );
		try {
			update_post_meta( $id, 'kplant_data_asof', '2026-02-30' );
			assert_same( '', get_post_meta( $id, 'kplant_data_asof', true ), '없는 날짜' );
			update_post_meta( $id, 'kplant_data_asof', '2026-11-01' );
			assert_same( '2026-11-01', get_post_meta( $id, 'kplant_data_asof', true ) );
			update_post_meta(
				$id,
				'kplant_sources',
				array(
					array( 'title' => ' 질병관리청 ', 'url' => 'https://www.kdca.go.kr/', 'accessed' => '2026-11-01' ),
					array( 'title' => '스크립트', 'url' => 'javascript:alert(1)', 'accessed' => '' ),
					array( 'title' => '', 'url' => 'https://example.test/', 'accessed' => '' ),
					array( 'title' => '날짜 틀림', 'url' => 'https://example.test/a', 'accessed' => '2026-13-01' ),
					'문자열',
				)
			);
			assert_same(
				array(
					array( 'title' => '질병관리청', 'url' => 'https://www.kdca.go.kr/', 'accessed' => '2026-11-01' ),
					array( 'title' => '날짜 틀림', 'url' => 'https://example.test/a', 'accessed' => '' ),
				),
				get_post_meta( $id, 'kplant_sources', true )
			);
			update_post_meta(
				$id,
				'kplant_terms',
				array(
					array( 'term' => '성조숙증', 'description' => '또래보다 사춘기가 일찍 시작되는 것.' ),
					array( 'term' => '', 'description' => '용어 없음' ),
				)
			);
			assert_same( array( array( 'term' => '성조숙증', 'description' => '또래보다 사춘기가 일찍 시작되는 것.' ) ), get_post_meta( $id, 'kplant_terms', true ) );
		} finally {
			kplant_t6_cleanup( $id );
		}
	}
);

// ── 검토 자동 기록 ─────────────────────────────────────────────────

test(
	'원장(director1)이 게시하면 검토자=원장 ID·검토일=KST 오늘(kplant_now) / 관리자 게시는 기록 안 함',
	function () {
		$by_director = kplant_t6_page( array( 'post_status' => 'draft' ) );
		$by_admin    = kplant_t6_page( array( 'post_status' => 'draft' ) );
		try {
			$director = get_user_by( 'login', 'director1' );
			kplant_t6_with(
				new DateTimeImmutable( '2026-11-16T15:30:00Z' ), // KST 11-17 00:30
				null,
				static fn() => kplant_t6_as( 'director1', static fn() => wp_update_post( array( 'ID' => $by_director, 'post_status' => 'publish' ), true ) )
			);
			assert_same( 'publish', get_post_status( $by_director ) );
			assert_same( $director->ID, (int) get_post_meta( $by_director, 'kplant_reviewed_by', true ), '검토자' );
			assert_same( '2026-11-17', get_post_meta( $by_director, 'kplant_reviewed_at', true ), '검토일(KST)' );

			kplant_t6_as( 'admin', static fn() => wp_update_post( array( 'ID' => $by_admin, 'post_status' => 'publish' ), true ) );
			assert_same( 0, (int) get_post_meta( $by_admin, 'kplant_reviewed_by', true ), '관리자 게시 — 검토자 없음' );
			assert_same( '', get_post_meta( $by_admin, 'kplant_reviewed_at', true ) );
		} finally {
			kplant_t6_cleanup( $by_director, $by_admin );
		}
	}
);

test(
	'원장이 초안으로만 저장하면 기록 안 함 / 게시된 페이지를 원장이 고치면 다시 기록',
	function () {
		$id = kplant_t6_page( array( 'post_status' => 'draft' ) );
		try {
			kplant_t6_as( 'director1', static fn() => wp_update_post( array( 'ID' => $id, 'post_content' => '초안' ), true ) );
			assert_same( '', get_post_meta( $id, 'kplant_reviewed_at', true ), '초안 저장' );
			kplant_t6_with( kplant_t6_kst( '2026-11-17 10:00' ), null, static fn() => kplant_t6_as( 'director1', static fn() => wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ) ) ) );
			assert_same( '2026-11-17', get_post_meta( $id, 'kplant_reviewed_at', true ) );
			kplant_t6_with( kplant_t6_kst( '2026-11-20 09:00' ), null, static fn() => kplant_t6_as( 'director1', static fn() => wp_update_post( array( 'ID' => $id, 'post_content' => '고침' ) ) ) );
			assert_same( '2026-11-20', get_post_meta( $id, 'kplant_reviewed_at', true ), '게시 페이지 수정' );
		} finally {
			kplant_t6_cleanup( $id );
		}
	}
);

// ── 예약 발행(future → cron 공개) 검토 기록(Task 6 수정 M1) ──────────────
// 원장이 예약(future)으로 저장하는 순간 = 승인. 승인자·승인일은 보호 내부 메타 _kplant_pending_review 에 두었다가
// 로그인 없는 cron(또는 원장 아닌 계정)이 future → publish 로 바꿀 때 kplant_reviewed_by·kplant_reviewed_at 으로 옮긴다(검토일 = 승인일).

const KPLANT_T6_PENDING = '_kplant_pending_review';

/** 내부 승인 메타(없으면 null). */
function kplant_t6_pending( int $id ): ?array {
	$value = get_post_meta( $id, KPLANT_T6_PENDING, true );
	return is_array( $value ) && array() !== $value ? $value : null;
}

/** $login 으로 고정 페이지를 예약(future, 1시간 뒤) 상태로 만든다. 예약하는 순간의 "오늘"은 $now(kplant_now). $postarr = 본문·발췌 등 덧붙일 값. */
function kplant_t6_schedule( string $login, DateTimeImmutable $now, array $meta = array(), array $postarr = array() ): int {
	$gmt = gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS );
	return kplant_t6_with(
		$now,
		null,
		static fn() => kplant_t6_as(
			$login,
			static function () use ( $gmt, $meta, $postarr ): int {
				$id = wp_insert_post(
					$postarr + array(
						'post_type'     => 'page',
						'post_status'   => 'future',
						'post_title'    => 'T6 예약 ' . wp_generate_password( 6, false ),
						'post_date_gmt' => $gmt,
						'post_date'     => get_date_from_gmt( $gmt ),
						'meta_input'    => $meta,
					),
					true
				);
				if ( is_wp_error( $id ) ) {
					throw new Kplant_Assertion_Failed( '예약 페이지 생성 실패: ' . $id->get_error_message() );
				}
				assert_same( 'future', get_post_status( $id ), '예약 상태' );
				return (int) $id;
			}
		)
	);
}

/**
 * wp-cron 처럼 공개: 예약 시각을 지난 시각으로 당기고, 로그인 없이(사용자 0) check_and_publish_future_post(워드프레스 cron 훅
 * publish_future_post 의 처리 함수 — 안에서 wp_publish_post). 공개하는 순간의 "오늘"은 $now(kplant_now).
 */
function kplant_t6_cron_publish( int $id, DateTimeImmutable $now ): void {
	kplant_t6_cron_run( $id, $now );
	assert_same( 'publish', get_post_status( $id ), 'cron 공개' );
}

/** kplant_t6_cron_publish 에서 공개 확인만 뺀 것 — 예약 시각을 지난 시각으로 당기고 로그인 없이 check_and_publish_future_post. */
function kplant_t6_cron_run( int $id, DateTimeImmutable $now ): void {
	global $wpdb;
	$past = gmdate( 'Y-m-d H:i:s', time() - MINUTE_IN_SECONDS );
	$wpdb->update( $wpdb->posts, array( 'post_date_gmt' => $past, 'post_date' => get_date_from_gmt( $past ) ), array( 'ID' => $id ) );
	clean_post_cache( $id );
	$before = get_current_user_id();
	wp_set_current_user( 0 );
	try {
		kplant_t6_with( $now, null, static fn() => check_and_publish_future_post( $id ) );
	} finally {
		wp_set_current_user( $before );
		wp_clear_scheduled_hook( 'publish_future_post', array( $id ) );
	}
}

test(
	'M1 재현 — director1 이 예약하면 승인 기록(내부 메타)만 남고, 로그인 없는 cron 공개 때 검토자=원장·검토일=예약한 날(공개일 아님)',
	function () {
		$director = get_user_by( 'login', 'director1' );
		$id       = kplant_t6_schedule( 'director1', kplant_t6_kst( '2026-11-18 10:00' ), array( 'kplant_data_asof' => '2026-11-01' ) );
		try {
			assert_same( array( 'by' => $director->ID, 'at' => '2026-11-18' ), kplant_t6_pending( $id ), '예약 = 승인: 승인자·승인일(KST)' );
			assert_same( 0, (int) get_post_meta( $id, 'kplant_reviewed_by', true ), '공개 전 — 검토자 아직 없음' );
			assert_same( '', get_post_meta( $id, 'kplant_reviewed_at', true ) );

			kplant_t6_cron_publish( $id, kplant_t6_kst( '2026-11-25 09:00' ) );
			assert_same( $director->ID, (int) get_post_meta( $id, 'kplant_reviewed_by', true ), '검토자 = 예약한 원장' );
			assert_same( '2026-11-18', get_post_meta( $id, 'kplant_reviewed_at', true ), '검토일 = 승인(예약)일' );
			assert_same( null, kplant_t6_pending( $id ), '내부 메타는 옮긴 뒤 지운다' );
			assert_same( array( '@type' => 'Person', 'name' => $director->display_name ), Graph::page( get_post( $id ) )['reviewedBy'] ?? null, 'MedicalWebPage reviewedBy' );
			assert_same( '2026-11-18', Graph::page( get_post( $id ) )['lastReviewed'] ?? null, 'MedicalWebPage lastReviewed' );
		} finally {
			kplant_t6_cleanup( $id );
		}
	}
);

test(
	'원장이 예약한 뒤 다시 저장(예약 유지)하면 승인일 갱신 / 관리자가 날짜만 바꾸거나 같은 값으로 다시 저장하면 승인 그대로(수정 2: 검토 대상을 바꾸면 무효 — 아래 시험) / 관리자가 지금 게시해도(future → publish) 원장 승인으로 기록',
	function () {
		$director = get_user_by( 'login', 'director1' );
		$id       = kplant_t6_schedule( 'director1', kplant_t6_kst( '2026-11-18 10:00' ), array( 'kplant_data_asof' => '2026-11-01', 'rank_math_title' => '원장 확인 제목' ) );
		try {
			kplant_t6_with( kplant_t6_kst( '2026-11-19 10:00' ), null, static fn() => kplant_t6_as( 'director1', static fn() => wp_update_post( array( 'ID' => $id, 'post_content' => '원장 수정' ), true ) ) );
			assert_same( array( 'by' => $director->ID, 'at' => '2026-11-19' ), kplant_t6_pending( $id ), '원장 재저장 — 승인일 갱신' );
			$later = gmdate( 'Y-m-d H:i:s', time() + 2 * HOUR_IN_SECONDS );
			kplant_t6_with( kplant_t6_kst( '2026-11-20 10:00' ), null, static fn() => kplant_t6_as( 'admin', static fn() => wp_update_post( array( 'ID' => $id, 'post_date_gmt' => $later, 'post_date' => get_date_from_gmt( $later ), 'edit_date' => true ), true ) ) );
			assert_same( 'future', get_post_status( $id ), '관리자 · 날짜만 바꿈' );
			assert_same( array( 'by' => $director->ID, 'at' => '2026-11-19' ), kplant_t6_pending( $id ), '날짜만 바꾸면 승인 유지' );
			// 블록 편집기처럼 지금 값 그대로(본문·제목·검토 대상 메타)를 REST 로 다시 보내도 바뀐 것이 없으면 승인 유지.
			$post = get_post( $id );
			$same = kplant_t6_as(
				'admin',
				static function () use ( $id, $post ): WP_REST_Response {
					$request = new WP_REST_Request( 'POST', "/wp/v2/pages/$id" );
					$request->set_body_params(
						array(
							'title'   => $post->post_title,
							'content' => $post->post_content,
							'excerpt' => $post->post_excerpt,
							'meta'    => array(
								'kplant_data_asof' => '2026-11-01',
								'rank_math_title' => '원장 확인 제목',
							),
						)
					);
					return rest_ensure_response( rest_do_request( $request ) );
				}
			);
			assert_same( 200, $same->get_status(), '관리자 · 같은 값 REST 저장' );
			assert_same( 'future', $same->get_data()['status'] );
			assert_same( array( 'by' => $director->ID, 'at' => '2026-11-19' ), kplant_t6_pending( $id ), '같은 값 — 승인 유지' );

			kplant_t6_with( kplant_t6_kst( '2026-11-21 10:00' ), null, static fn() => kplant_t6_as( 'admin', static fn() => wp_publish_post( $id ) ) );
			assert_same( 'publish', get_post_status( $id ) );
			assert_same( $director->ID, (int) get_post_meta( $id, 'kplant_reviewed_by', true ), '관리자가 공개 — 검토자는 승인한 원장' );
			assert_same( '2026-11-19', get_post_meta( $id, 'kplant_reviewed_at', true ) );
			assert_same( null, kplant_t6_pending( $id ) );
		} finally {
			kplant_t6_cleanup( $id );
		}
	}
);

test(
	'원장 아닌 계정이 예약하면 기록 안 함 — 관리자 예약 / 원장 예약을 초안으로 되돌린 뒤 관리자가 다시 예약 / 승인자가 원장이 아닌 내부 값',
	function () {
		$staff = get_user_by( 'login', 'staff1' );
		$by_admin = kplant_t6_schedule( 'admin', kplant_t6_kst( '2026-11-18 10:00' ), array( 'kplant_data_asof' => '2026-11-01' ) );
		$undone   = kplant_t6_schedule( 'director1', kplant_t6_kst( '2026-11-18 10:00' ) );
		$planted  = kplant_t6_schedule( 'admin', kplant_t6_kst( '2026-11-18 10:00' ) );
		try {
			assert_same( null, kplant_t6_pending( $by_admin ), '관리자 예약 — 승인 기록 없음' );
			kplant_t6_cron_publish( $by_admin, kplant_t6_kst( '2026-11-25 09:00' ) );
			assert_same( 0, (int) get_post_meta( $by_admin, 'kplant_reviewed_by', true ), '관리자 예약 → cron 공개 — 검토자 없음' );
			assert_same( '', get_post_meta( $by_admin, 'kplant_reviewed_at', true ) );

			assert_same( true, null !== kplant_t6_pending( $undone ) );
			kplant_t6_as( 'director1', static fn() => wp_update_post( array( 'ID' => $undone, 'post_status' => 'draft' ), true ) );
			assert_same( null, kplant_t6_pending( $undone ), '예약에서 빠지면(초안) 그 승인은 끝난다' );
			$gmt = gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS );
			kplant_t6_as( 'admin', static fn() => wp_update_post( array( 'ID' => $undone, 'post_status' => 'future', 'post_date_gmt' => $gmt, 'post_date' => get_date_from_gmt( $gmt ), 'edit_date' => true ), true ) );
			assert_same( 'future', get_post_status( $undone ) );
			kplant_t6_cron_publish( $undone, kplant_t6_kst( '2026-11-25 09:00' ) );
			assert_same( 0, (int) get_post_meta( $undone, 'kplant_reviewed_by', true ), '관리자가 다시 예약 → 검토자 없음' );

			// 사람이 쓸 수 없는 값이지만(보호 메타) 승인자가 원장이 아니면 옮기지 않는다(심어진 값·그 사이 역할이 빠진 계정).
			update_post_meta( $planted, KPLANT_T6_PENDING, array( 'by' => $staff->ID, 'at' => '2026-11-18' ) );
			kplant_t6_cron_publish( $planted, kplant_t6_kst( '2026-11-25 09:00' ) );
			assert_same( 0, (int) get_post_meta( $planted, 'kplant_reviewed_by', true ), '승인자가 원장 아님 — 기록 안 함' );
			assert_same( null, kplant_t6_pending( $planted ) );
		} finally {
			kplant_t6_cleanup( $by_admin, $undone, $planted );
		}
	}
);

test(
	'내부 승인 메타는 보호 메타 — REST 노출 없음, edit_post_meta 거짓(직원·원장·관리자), REST 로 보내도 쓰이지 않는다(직원 초안·관리자 예약 페이지)',
	function () {
		$director   = get_user_by( 'login', 'director1' );
		$registered = get_registered_meta_keys( 'post', 'page' );
		assert_same( true, isset( $registered[ KPLANT_T6_PENDING ] ), '등록(값 정리·쓰기 차단)' );
		assert_same( false, (bool) ( $registered[ KPLANT_T6_PENDING ]['show_in_rest'] ?? true ), 'show_in_rest 없음' );
		assert_same( '_', KPLANT_T6_PENDING[0], '밑줄 키(워드프레스 보호 메타 — 사용자 지정 필드 상자에 안 보임)' );

		$draft     = kplant_t6_page( array( 'post_status' => 'draft', 'post_author' => get_user_by( 'login', 'staff1' )->ID ) );
		// Rank Math updateMeta 는 자기 요청 안에서 is_protected_meta 필터를 모두 지우고 'rank_math_ 로 시작하면 보호'로 바꾼다
		// (includes/rest/class-shared.php:154-155, 지우지 않고 남김) → 그 요청에서는 밑줄 키도 보호가 아니다. 그래도 못 쓰게 하는 것은
		// auth_callback 거짓 — 보호 판정을 강제로 끈 채로 확인한다.
		$unprotect = static fn(): bool => false;
		add_filter( 'is_protected_meta', $unprotect, 999 );
		try {
			foreach ( array( 'staff1', 'director1', 'admin' ) as $login ) {
				assert_same( false, kplant_t6_as( $login, static fn() => current_user_can( 'edit_post_meta', $draft, KPLANT_T6_PENDING ) ), "$login · 보호 판정이 꺼져도 직접 쓰기 불가" );
			}
		} finally {
			remove_filter( 'is_protected_meta', $unprotect, 999 );
		}
		$scheduled = kplant_t6_schedule( 'admin', kplant_t6_kst( '2026-11-18 10:00' ) );
		$writes    = 0;
		$count     = static function ( $meta_id, $object_id, $meta_key ) use ( &$writes ): void {
			if ( KPLANT_T6_PENDING === $meta_key ) {
				++$writes;
			}
		};
		add_action( 'added_post_meta', $count, 10, 3 );
		add_action( 'updated_post_meta', $count, 10, 3 );
		try {
			foreach ( array( 'staff1', 'director1', 'admin' ) as $login ) {
				assert_same( false, kplant_t6_as( $login, static fn() => current_user_can( 'edit_post_meta', $draft, KPLANT_T6_PENDING ) ), "$login · 직접 쓰기" );
			}
			$planted = array( 'by' => $director->ID, 'at' => '2001-01-01' );
			$rest    = static function ( string $login, string $route, array $params ): WP_REST_Response {
				return kplant_t6_as(
					$login,
					static function () use ( $route, $params ): WP_REST_Response {
						$request = new WP_REST_Request( 'POST', $route );
						$request->set_body_params( $params );
						return rest_ensure_response( rest_do_request( $request ) );
					}
				);
			};
			$created = $rest( 'staff1', '/wp/v2/pages', array( 'title' => 'T6 심기', 'status' => 'draft', 'meta' => array( KPLANT_T6_PENDING => $planted, 'kplant_data_asof' => '2026-11-02' ) ) );
			assert_same( 201, $created->get_status(), '직원 · 초안(보내도 오류 없이 무시)' );
			$created_id = (int) $created->get_data()['id'];
			assert_same( false, array_key_exists( KPLANT_T6_PENDING, $created->get_data()['meta'] ), '응답 meta 에 없음' );
			assert_same( '2026-11-02', $created->get_data()['meta']['kplant_data_asof'], '다른 메타는 저장' );

			$edited = $rest( 'admin', "/wp/v2/pages/$scheduled", array( 'meta' => array( KPLANT_T6_PENDING => $planted ) ) );
			assert_same( 200, $edited->get_status(), '관리자 · 예약 페이지 수정' );
			assert_same( 'future', get_post_status( $scheduled ) );
			assert_same( 0, $writes, 'REST 요청으로 내부 메타가 쓰이지 않음' );
			assert_same( null, kplant_t6_pending( $scheduled ) );
			kplant_t6_cron_publish( $scheduled, kplant_t6_kst( '2026-11-25 09:00' ) );
			assert_same( 0, (int) get_post_meta( $scheduled, 'kplant_reviewed_by', true ), '심으려던 값으로 기록되지 않음' );
		} finally {
			remove_action( 'added_post_meta', $count, 10 );
			remove_action( 'updated_post_meta', $count, 10 );
			kplant_t6_cleanup( $draft, $scheduled, $created_id ?? 0 );
		}
	}
);

// ── 예약 페이지를 승인 뒤 고치면 승인 무효(Task 6 수정 2) ────────────────
// 코디네이터 결정: ① 직원·봇(kplant_staff·kplant_columnbot·seedbot)은 예약 고정 페이지를 편집·수정안 만들기 불가(수정안 흐름은 게시된 페이지만)
// ② 원장 아닌 계정(관리자·로그인 없음 포함)이 본문·제목·발췌·검토 대상 메타를 바꾸면 승인 삭제 + 검토 대기(pending) → cron 이 공개하지 않음
// ③ 원장이 고치면 승인자·승인일을 그 원장·오늘로 새로 쓴다.

/** 원장이 예약(승인)한 의학 페이지 — 본문·발췌·검토 대상 메타 6개를 모두 채운다. */
function kplant_t6_approved( DateTimeImmutable $now ): int {
	return kplant_t6_schedule(
		'director1',
		$now,
		array(
			'kplant_data_asof'       => '2026-11-01',
			'kplant_sources'         => array( array( 'title' => '질병관리청', 'url' => 'https://www.kdca.go.kr/', 'accessed' => '2026-11-01' ) ),
			'kplant_physician'       => array( 'name' => '원장 확인 의료진' ),
			'kplant_terms'           => array( array( 'term' => '성조숙증', 'description' => '이차 성징이 또래보다 이르게 나타나는 것' ) ),
			'rank_math_title'       => '원장 확인 SEO 제목',
			'rank_math_description' => '원장 확인 SEO 설명',
		),
		array(
			'post_content' => '원장이 확인한 본문',
			'post_excerpt' => '원장이 확인한 발췌',
		)
	);
}

/** 관리자 REST 저장(블록 편집기·봇 경로). */
function kplant_t6_rest_as( string $login, int $id, array $params ): WP_REST_Response {
	return kplant_t6_as(
		$login,
		static function () use ( $id, $params ): WP_REST_Response {
			$request = new WP_REST_Request( 'POST', "/wp/v2/pages/$id" );
			$request->set_body_params( $params );
			return rest_ensure_response( rest_do_request( $request ) );
		}
	);
}

test(
	'수정 2 ① — 예약 고정 페이지: 직원·봇(staff1·seedbot·columnbot)은 편집(edit_post)·수정안 만들기(copy_post) 불가 — 원장이 쓴 페이지·직원 초안을 원장이 예약한 페이지(작성자 = 직원) 모두 / 원장·관리자는 편집 가능 / 게시된 페이지 수정안은 직원 그대로',
	function () {
		$staff       = get_user_by( 'login', 'staff1' );
		$by_director = kplant_t6_schedule( 'director1', kplant_t6_kst( '2026-11-18 10:00' ) );
		$by_staff    = kplant_t6_page( array( 'post_status' => 'draft', 'post_author' => $staff->ID ) );
		$published   = kplant_t6_page();
		try {
			$gmt = gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS );
			kplant_t6_with( kplant_t6_kst( '2026-11-18 10:00' ), null, static fn() => kplant_t6_as( 'director1', static fn() => wp_update_post( array( 'ID' => $by_staff, 'post_status' => 'future', 'post_date_gmt' => $gmt, 'post_date' => get_date_from_gmt( $gmt ), 'edit_date' => true ), true ) ) );
			assert_same( 'future', get_post_status( $by_staff ), '직원 초안 → 원장 예약' );
			assert_same( $staff->ID, (int) get_post( $by_staff )->post_author, '작성자는 직원 그대로' );

			foreach ( array( 'staff1', 'seedbot', 'columnbot' ) as $login ) {
				foreach ( array( '원장 작성' => $by_director, '직원 작성' => $by_staff ) as $label => $id ) {
					assert_same( false, kplant_t6_as( $login, static fn() => current_user_can( 'edit_post', $id ) ), "$login · $label 예약 페이지 · 편집" );
					assert_same( false, kplant_t6_as( $login, static fn() => current_user_can( 'copy_post', $id ) ), "$login · $label 예약 페이지 · 수정안 만들기" );
				}
			}
			foreach ( array( 'director1', 'admin' ) as $login ) {
				foreach ( array( '원장 작성' => $by_director, '직원 작성' => $by_staff ) as $label => $id ) {
					assert_same( true, kplant_t6_as( $login, static fn() => current_user_can( 'edit_post', $id ) ), "$login · $label 예약 페이지 · 편집" );
				}
			}
			assert_same( true, kplant_t6_as( 'staff1', static fn() => current_user_can( 'copy_post', $published ) ), '게시된 페이지 — 직원 수정안 만들기 가능(기존 흐름)' );
		} finally {
			kplant_t6_cleanup( $by_director, $by_staff, $published );
		}
	}
);

test(
	'수정 2 ② — 원장 예약(승인) 뒤 원장 아닌 계정이 본문·제목·발췌·검토 대상 메타 6개 중 하나라도 바꾸면 승인 삭제·검토 대기(pending)·cron 예약 해제 → 예약 시각이 지나 cron 이 돌아도 공개·기록 안 함 (관리자 PHP·REST·meta_input·메타 직접 쓰기·삭제·본문+지금 게시·로그인 없는 코드)',
	function () {
		$changes = array(
			'본문'                 => array( 'admin', static fn( int $id ) => wp_update_post( array( 'ID' => $id, 'post_content' => '관리자가 고친 본문' ), true ) ),
			'제목'                 => array( 'admin', static fn( int $id ) => wp_update_post( array( 'ID' => $id, 'post_title' => '관리자가 고친 제목' ), true ) ),
			'발췌'                 => array( 'admin', static fn( int $id ) => wp_update_post( array( 'ID' => $id, 'post_excerpt' => '관리자가 고친 발췌' ), true ) ),
			'meta_input 출처'      => array( 'admin', static fn( int $id ) => wp_update_post( array( 'ID' => $id, 'meta_input' => array( 'kplant_sources' => array( array( 'title' => '다른 출처', 'url' => 'https://example.org/', 'accessed' => '' ) ) ) ), true ) ),
			'kplant_data_asof'       => array( 'admin', static fn( int $id ) => update_post_meta( $id, 'kplant_data_asof', '2026-11-05' ) ),
			'kplant_physician'       => array( 'admin', static fn( int $id ) => update_post_meta( $id, 'kplant_physician', array( 'name' => '다른 의료진' ) ) ),
			'kplant_terms'           => array( 'admin', static fn( int $id ) => update_post_meta( $id, 'kplant_terms', array( array( 'term' => '용어', 'description' => '관리자 설명' ) ) ) ),
			'rank_math_title'       => array( 'admin', static fn( int $id ) => update_post_meta( $id, 'rank_math_title', '관리자 SEO 제목' ) ),
			'rank_math_description 삭제' => array( 'admin', static fn( int $id ) => delete_post_meta( $id, 'rank_math_description' ) ),
			'REST 본문'            => array( 'admin', static fn( int $id ) => kplant_t6_rest_as( 'admin', $id, array( 'content' => '관리자가 REST 로 고친 본문' ) ) ),
			'REST 메타'            => array( 'admin', static fn( int $id ) => kplant_t6_rest_as( 'admin', $id, array( 'meta' => array( 'rank_math_description' => '관리자 REST 설명' ) ) ) ),
			'REST 메타 + 지금 게시' => array( 'admin', static fn( int $id ) => kplant_t6_rest_as( 'admin', $id, array( 'meta' => array( 'kplant_data_asof' => '2026-11-06' ), 'status' => 'publish', 'date_gmt' => gmdate( 'Y-m-d\TH:i:s', time() - MINUTE_IN_SECONDS ) ) ) ),
			'본문 + 지금 게시'      => array(
				'admin',
				static function ( int $id ) {
					$past = gmdate( 'Y-m-d H:i:s', time() - MINUTE_IN_SECONDS );
					return wp_update_post( array( 'ID' => $id, 'post_content' => '관리자 본문 지금 게시', 'post_status' => 'publish', 'post_date_gmt' => $past, 'post_date' => get_date_from_gmt( $past ), 'edit_date' => true ), true );
				},
			),
			'로그인 없는 코드 · 본문' => array( '', static fn( int $id ) => wp_update_post( array( 'ID' => $id, 'post_content' => '로그인 없이 고친 본문' ), true ) ),
		);
		foreach ( $changes as $label => list( $login, $change ) ) {
			$id = kplant_t6_approved( kplant_t6_kst( '2026-11-18 10:00' ) );
			try {
				assert_same( true, null !== kplant_t6_pending( $id ), "$label · 시작 — 원장 승인 있음" );
				assert_same( true, false !== wp_next_scheduled( 'publish_future_post', array( $id ) ), "$label · 시작 — cron 예약 있음" );
				$result = kplant_t6_with(
					kplant_t6_kst( '2026-11-20 10:00' ),
					null,
					static function () use ( $login, $change, $id ) {
						if ( '' !== $login ) {
							return kplant_t6_as( $login, static fn() => $change( $id ) );
						}
						$before = get_current_user_id();
						wp_set_current_user( 0 );
						try {
							return $change( $id );
						} finally {
							wp_set_current_user( $before );
						}
					}
				);
				assert_same( false, is_wp_error( $result ), "$label · 저장 오류 없음" );
				if ( $result instanceof WP_REST_Response ) {
					assert_same( 200, $result->get_status(), "$label · REST 200" );
					assert_same( 'pending', $result->get_data()['status'], "$label · REST 응답 상태 = 검토 대기" );
				}
				assert_same( 'pending', get_post_status( $id ), "$label · 검토 대기로 내림" );
				assert_same( null, kplant_t6_pending( $id ), "$label · 승인 삭제" );
				assert_same( false, wp_next_scheduled( 'publish_future_post', array( $id ) ), "$label · cron 예약 해제" );

				kplant_t6_cron_run( $id, kplant_t6_kst( '2026-11-25 09:00' ) );
				assert_same( 'pending', get_post_status( $id ), "$label · 예약 시각 지나 cron 이 돌아도 공개 안 함" );
				assert_same( 0, (int) get_post_meta( $id, 'kplant_reviewed_by', true ), "$label · 검토자 기록 없음" );
				assert_same( '', get_post_meta( $id, 'kplant_reviewed_at', true ), "$label · 검토일 기록 없음" );
			} finally {
				kplant_t6_cleanup( $id );
			}
		}
	}
);

test(
	'수정 2 ② — 원장이 승인하지 않은 예약 페이지(관리자 예약)는 관리자가 고쳐도 상태 그대로(지킬 승인이 없음) / 원장 승인 페이지라도 검토 대상 밖(슬러그·메뉴 순서)만 바꾸면 승인 유지',
	function () {
		$director = get_user_by( 'login', 'director1' );
		$by_admin = kplant_t6_schedule( 'admin', kplant_t6_kst( '2026-11-18 10:00' ) );
		$approved = kplant_t6_approved( kplant_t6_kst( '2026-11-18 10:00' ) );
		try {
			kplant_t6_as( 'admin', static fn() => wp_update_post( array( 'ID' => $by_admin, 'post_content' => '관리자 본문' ), true ) );
			assert_same( 'future', get_post_status( $by_admin ), '관리자 예약 — 그대로 예약' );
			kplant_t6_as( 'admin', static fn() => wp_update_post( array( 'ID' => $approved, 'post_name' => 't6-slug-' . wp_generate_password( 4, false, false ), 'menu_order' => 3 ), true ) );
			assert_same( 'future', get_post_status( $approved ), '슬러그·메뉴 순서 — 예약 유지' );
			assert_same( array( 'by' => $director->ID, 'at' => '2026-11-18' ), kplant_t6_pending( $approved ), '슬러그·메뉴 순서 — 승인 유지' );
		} finally {
			kplant_t6_cleanup( $by_admin, $approved );
		}
	}
);

test(
	'수정 2 ③ — 관리자 수정으로 검토 대기가 된 페이지를 원장이 다시 예약하면 승인자·승인일 = 그 원장·그날, 원장이 예약 중 메타만 고쳐도 승인일 갱신 → cron 공개 때 새 기록',
	function () {
		$director = get_user_by( 'login', 'director1' );
		$id       = kplant_t6_approved( kplant_t6_kst( '2026-11-18 10:00' ) );
		try {
			kplant_t6_with( kplant_t6_kst( '2026-11-20 10:00' ), null, static fn() => kplant_t6_as( 'admin', static fn() => wp_update_post( array( 'ID' => $id, 'post_content' => '관리자가 고친 본문' ), true ) ) );
			assert_same( 'pending', get_post_status( $id ), '관리자 수정 → 검토 대기' );

			kplant_t6_with( kplant_t6_kst( '2026-11-21 10:00' ), null, static fn() => kplant_t6_as( 'director1', static fn() => wp_update_post( array( 'ID' => $id, 'post_status' => 'future' ), true ) ) );
			assert_same( 'future', get_post_status( $id ), '원장 다시 예약' );
			assert_same( array( 'by' => $director->ID, 'at' => '2026-11-21' ), kplant_t6_pending( $id ), '재승인 — 원장·그날' );

			kplant_t6_with( kplant_t6_kst( '2026-11-22 10:00' ), null, static fn() => kplant_t6_as( 'director1', static fn() => update_post_meta( $id, 'rank_math_title', '원장이 다시 고친 SEO 제목' ) ) );
			assert_same( 'future', get_post_status( $id ), '원장 메타 수정 — 예약 유지' );
			assert_same( array( 'by' => $director->ID, 'at' => '2026-11-22' ), kplant_t6_pending( $id ), '원장 메타 수정 — 승인일 갱신' );

			kplant_t6_cron_publish( $id, kplant_t6_kst( '2026-11-25 09:00' ) );
			assert_same( $director->ID, (int) get_post_meta( $id, 'kplant_reviewed_by', true ), '검토자 = 다시 승인한 원장' );
			assert_same( '2026-11-22', get_post_meta( $id, 'kplant_reviewed_at', true ), '검토일 = 마지막 승인일(공개일 11-25 아님)' );
			assert_same( '관리자가 고친 본문', get_post( $id )->post_content, '원장이 확인한 판(관리자 수정 포함)이 공개' );
		} finally {
			kplant_t6_cleanup( $id );
		}
	}
);

// ── 승인된 예약 수정안(PublishPress future-revision)을 승인 뒤 고치면 승인 무효(Task 6 수정 3) ──────────
// 코디네이터 결정: ① 직원·봇은 승인된 예약 수정안을 편집할 수 없다(edit_post·메타 REST 거부 — 예약 페이지와 같은 수준)
// ② 원장 아닌 계정(관리자·로그인 없음 포함)이 검토 대상을 바꾸면 PublishPress 예약 승인 취소(제출 상태 pending-revision 으로) +
//    그 수정안의 승인·검토 정보 지움 → 예약 시각이 지나 반영 처리기가 돌아도 게시본 그대로 ③ 원장이 고치면 승인 = 원장·오늘
// ④ 날짜만·같은 값 재저장(미저장 메타의 빈 기본값 포함)은 유지.
// 수정안은 PublishPress 4.3.2 저장 형식 그대로 만든다(post_type page + post_mime_type, comment_count·_rvy_base_post_id = 게시본,
// 예약 승인 = revision-action_rvy.php:512-536 과 같은 값 + revision_approved 때 우리 기록). 관리 화면 처리기 실제 흐름은 E2E 가 돈다.

const KPLANT_T6_AS_HOOK = 'publish_revision_rvy_action_scheduler';

/**
 * 원장이 게시·검토한 페이지(검토 11-17)와 직원이 만든 수정안을 원장이 $approved_on 에 예약 승인한 상태.
 * 수정안 메타는 게시본 메타 복사 + 수정안 본문 — $skip 키는 수정안에 저장하지 않는다(미저장 메타).
 *
 * @return array{0: int, 1: int} [게시본 id, 수정안 id]
 */
function kplant_t6_scheduled_revision( DateTimeImmutable $approved_on, array $skip = array() ): array {
	global $wpdb;
	if ( ! function_exists( 'as_schedule_single_action' ) || ! function_exists( 'rvy_in_revision_workflow' ) ) {
		throw new Kplant_Assertion_Failed( 'PublishPress Revisions·Action Scheduler 가 없음' );
	}
	$director  = get_user_by( 'login', 'director1' );
	$meta      = array(
		'kplant_data_asof'       => '2026-11-01',
		'kplant_sources'         => array( array( 'title' => '질병관리청', 'url' => 'https://www.kdca.go.kr/', 'accessed' => '2026-11-01' ) ),
		'kplant_physician'       => array( 'name' => '원장 확인 의료진' ),
		'kplant_terms'           => array( array( 'term' => '성조숙증', 'description' => '이차 성징이 또래보다 이르게 나타나는 것' ) ),
		'rank_math_title'       => '원장 확인 SEO 제목',
		'rank_math_description' => '원장 확인 SEO 설명',
	);
	$published = kplant_t6_page(
		array(
			'post_content' => '원장이 게시한 본문',
			'post_excerpt' => '원장이 게시한 발췌',
		),
		$meta + array(
			'kplant_reviewed_by' => $director->ID,
			'kplant_reviewed_at' => '2026-11-17',
		)
	);
	$revision = kplant_t6_as(
		'admin',
		static fn() => wp_insert_post(
			array(
				'post_type'      => 'page',
				'post_status'    => 'pending',
				'post_mime_type' => 'pending-revision',
				'post_author'    => get_user_by( 'login', 'staff1' )->ID,
				'post_title'     => get_post( $published )->post_title,
				'post_content'   => '직원 제출본 — 원장이 확인한 본문',
				'post_excerpt'   => '원장이 확인한 발췌',
			),
			true
		)
	);
	if ( is_wp_error( $revision ) ) {
		throw new Kplant_Assertion_Failed( '수정안 생성 실패: ' . $revision->get_error_message() );
	}
	$revision = (int) $revision;
	$wpdb->update( $wpdb->posts, array( 'comment_count' => $published ), array( 'ID' => $revision ) );
	clean_post_cache( $revision );
	update_post_meta( $revision, '_rvy_base_post_id', $published );
	foreach ( array_diff_key( $meta, array_flip( $skip ) ) as $key => $value ) {
		update_post_meta( $revision, $key, $value );
	}
	update_post_meta( $revision, 'kplant_reviewed_by', $director->ID );
	update_post_meta( $revision, 'kplant_reviewed_at', '2026-11-17' );

	// 예약 승인(PublishPress 처리기와 같은 저장): 미래 날짜 + future-revision(상태 pending) + 반영 작업 + 승인자. 그리고 revision_approved → 우리 기록.
	$gmt = gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS );
	$wpdb->update(
		$wpdb->posts,
		array(
			'post_mime_type' => 'future-revision',
			'post_status'    => 'pending',
			'post_date_gmt'  => $gmt,
			'post_date'      => get_date_from_gmt( $gmt ),
		),
		array( 'ID' => $revision )
	);
	clean_post_cache( $revision );
	as_schedule_single_action( strtotime( $gmt . ' UTC' ), KPLANT_T6_AS_HOOK, array( $revision ), 'revisionary', true );
	update_post_meta( $revision, '_rvy_approved_by', $director->ID );
	kplant_t6_with( $approved_on, null, static fn() => kplant_t6_as( 'director1', static fn() => PageMeta::recordOnApproval( $published, $revision ) ) );
	return array( $published, $revision );
}

/** 수정안 상태 요약. */
function kplant_t6_rev_state( int $revision ): array {
	clean_post_cache( $revision );
	$post = get_post( $revision );
	return array(
		'mime'        => $post ? $post->post_mime_type : null,
		'status'      => $post ? $post->post_status : null,
		'approved_by' => metadata_exists( 'post', $revision, '_rvy_approved_by' ) ? (int) get_post_meta( $revision, '_rvy_approved_by', true ) : null,
		'review'      => array( (int) get_post_meta( $revision, 'kplant_reviewed_by', true ), (string) get_post_meta( $revision, 'kplant_reviewed_at', true ) ),
		'scheduled'   => false !== as_next_scheduled_action( KPLANT_T6_AS_HOOK, array( $revision ), 'revisionary' ),
	);
}

/** 게시본 요약(본문·검토). */
function kplant_t6_live_state( int $published ): array {
	clean_post_cache( $published );
	return array(
		'content' => get_post( $published )->post_content,
		'review'  => array( (int) get_post_meta( $published, 'kplant_reviewed_by', true ), (string) get_post_meta( $published, 'kplant_reviewed_at', true ) ),
	);
}

/**
 * 예약 시각이 지난 뒤 PublishPress 반영 처리기를 로그인 없이(사용자 0) 돌린다 — 실측(t6-fix3-probe-before.log): 쿠키 없는 페이지 로드가
 * 띄운 wp-cron → action_scheduler_run_queue → publish_revision_rvy_action_scheduler(rvy_init.php:87) → rvy_publish_scheduled_revisions.
 */
function kplant_t6_rvy_publish_due( int $revision, DateTimeImmutable $now ): void {
	global $wpdb;
	$past = gmdate( 'Y-m-d H:i:s', time() - MINUTE_IN_SECONDS );
	$wpdb->update( $wpdb->posts, array( 'post_date_gmt' => $past, 'post_date' => get_date_from_gmt( $past ) ), array( 'ID' => $revision ) );
	clean_post_cache( $revision );
	$before = get_current_user_id();
	wp_set_current_user( 0 );
	try {
		kplant_t6_with( $now, null, static fn() => do_action( KPLANT_T6_AS_HOOK, $revision ) );
	} finally {
		wp_set_current_user( $before );
	}
}

function kplant_t6_rest_route_as( string $login, string $route, array $params ): WP_REST_Response {
	return kplant_t6_as(
		$login,
		static function () use ( $route, $params ): WP_REST_Response {
			$request = new WP_REST_Request( 'POST', $route );
			$request->set_body_params( $params );
			return rest_ensure_response( rest_do_request( $request ) );
		}
	);
}

function kplant_t6_rev_cleanup( int $published, int $revision ): void {
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( KPLANT_T6_AS_HOOK, array( $revision ), 'revisionary' );
	}
	kplant_t6_cleanup( $revision, $published );
}

test(
	'수정 3 ① — 승인된 예약 수정안: 직원·봇(staff1·seedbot·columnbot)은 편집(edit_post) 불가, staff1 REST 본문·메타·Rank Math updateMeta 403, 수정안·승인 그대로 / 원장·관리자는 편집 가능 / 제출 전 수정안(pending-revision)은 작성한 직원이 그대로 편집',
	function () {
		list( $published, $revision ) = kplant_t6_scheduled_revision( kplant_t6_kst( '2026-11-19 10:00' ) );
		$director                     = get_user_by( 'login', 'director1' );
		try {
			$before = kplant_t6_rev_state( $revision );
			assert_same( array( 'future-revision', 'pending', $director->ID, array( $director->ID, '2026-11-19' ), true ), array( $before['mime'], $before['status'], $before['approved_by'], $before['review'], $before['scheduled'] ), '시작 — 원장 예약 승인' );
			foreach ( array( 'staff1', 'seedbot', 'columnbot' ) as $login ) {
				assert_same( false, kplant_t6_as( $login, static fn() => current_user_can( 'edit_post', $revision ) ), "$login · 승인된 예약 수정안 편집" );
			}
			foreach ( array( 'director1', 'admin' ) as $login ) {
				assert_same( true, kplant_t6_as( $login, static fn() => current_user_can( 'edit_post', $revision ) ), "$login · 편집 가능" );
			}
			$body = kplant_t6_rest_as( 'staff1', $revision, array( 'content' => 'UNAPPROVED 직원 본문' ) );
			assert_same( 403, $body->get_status(), 'staff1 · REST 본문' );
			$meta = kplant_t6_rest_as( 'staff1', $revision, array( 'meta' => array( 'rank_math_title' => 'UNAPPROVED 직원 제목' ) ) );
			assert_same( 403, $meta->get_status(), 'staff1 · REST 메타' );
			$rank = kplant_t6_rest_route_as( 'staff1', '/rankmath/v1/updateMeta', array( 'objectType' => 'post', 'objectID' => $revision, 'meta' => array( 'rank_math_description' => 'UNAPPROVED 직원 설명' ) ) );
			assert_same( 403, $rank->get_status(), 'staff1 · Rank Math updateMeta' );
			assert_same( '직원 제출본 — 원장이 확인한 본문', get_post( $revision )->post_content, '수정안 본문 그대로' );
			assert_same( '원장 확인 SEO 제목', get_post_meta( $revision, 'rank_math_title', true ) );
			assert_same( '원장 확인 SEO 설명', get_post_meta( $revision, 'rank_math_description', true ) );
			assert_same( $before, kplant_t6_rev_state( $revision ), '예약 승인 그대로' );

			// 제출 전 수정안은 원장이 승인할 때의 내용이 기준이라 직원이 고쳐도 된다(기존 흐름).
			global $wpdb;
			$wpdb->update( $wpdb->posts, array( 'post_mime_type' => 'pending-revision' ), array( 'ID' => $revision ) );
			clean_post_cache( $revision );
			assert_same( true, kplant_t6_as( 'staff1', static fn() => current_user_can( 'edit_post', $revision ) ), 'staff1 · 제출 전 수정안 편집 가능' );
		} finally {
			kplant_t6_rev_cleanup( $published, $revision );
		}
	}
);

test(
	'수정 3 ② — 원장이 예약 승인한 수정안을 원장 아닌 계정이 본문·제목·발췌·검토 대상 메타 6개 중 하나라도 바꾸면 예약 승인 취소(pending-revision·반영 작업 삭제·_rvy_approved_by 삭제·검토 정보 0/빈 값) → 예약 시각 지나 반영 처리기(로그인 없음)가 돌아도 게시본·검토 기록 그대로 (관리자 PHP·meta_input·메타 직접 쓰기·삭제·REST 본문·REST 메타·Rank Math updateMeta·로그인 없는 코드)',
	function () {
		$director = get_user_by( 'login', 'director1' );
		$changes  = array(
			'본문'                    => array( 'admin', static fn( int $id ) => wp_update_post( array( 'ID' => $id, 'post_content' => 'UNAPPROVED 관리자 본문' ), true ) ),
			'제목'                    => array( 'admin', static fn( int $id ) => wp_update_post( array( 'ID' => $id, 'post_title' => 'UNAPPROVED 관리자 제목' ), true ) ),
			'발췌'                    => array( 'admin', static fn( int $id ) => wp_update_post( array( 'ID' => $id, 'post_excerpt' => 'UNAPPROVED 관리자 발췌' ), true ) ),
			'meta_input 출처'         => array( 'admin', static fn( int $id ) => wp_update_post( array( 'ID' => $id, 'meta_input' => array( 'kplant_sources' => array( array( 'title' => 'UNAPPROVED 출처', 'url' => 'https://example.org/', 'accessed' => '' ) ) ) ), true ) ),
			'kplant_data_asof'          => array( 'admin', static fn( int $id ) => update_post_meta( $id, 'kplant_data_asof', '2026-11-05' ) ),
			'kplant_physician'          => array( 'admin', static fn( int $id ) => update_post_meta( $id, 'kplant_physician', array( 'name' => 'UNAPPROVED 의료진' ) ) ),
			'kplant_terms'              => array( 'admin', static fn( int $id ) => update_post_meta( $id, 'kplant_terms', array( array( 'term' => '용어', 'description' => 'UNAPPROVED 설명' ) ) ) ),
			'rank_math_title'          => array( 'admin', static fn( int $id ) => update_post_meta( $id, 'rank_math_title', 'UNAPPROVED SEO 제목' ) ),
			'rank_math_description 삭제' => array( 'admin', static fn( int $id ) => delete_post_meta( $id, 'rank_math_description' ) ),
			'REST 본문'               => array( 'admin', static fn( int $id ) => kplant_t6_rest_as( 'admin', $id, array( 'content' => 'UNAPPROVED 관리자 REST 본문' ) ) ),
			'REST 메타'               => array( 'admin', static fn( int $id ) => kplant_t6_rest_as( 'admin', $id, array( 'meta' => array( 'rank_math_title' => 'UNAPPROVED 관리자 REST 제목' ) ) ) ),
			'Rank Math updateMeta'    => array( 'admin', static fn( int $id ) => kplant_t6_rest_route_as( 'admin', '/rankmath/v1/updateMeta', array( 'objectType' => 'post', 'objectID' => $id, 'meta' => array( 'rank_math_title' => 'UNAPPROVED Rank Math 제목' ) ) ) ),
			'로그인 없는 코드 · 본문'  => array( '', static fn( int $id ) => wp_update_post( array( 'ID' => $id, 'post_content' => 'UNAPPROVED 로그인 없는 본문' ), true ) ),
		);
		foreach ( $changes as $label => list( $login, $change ) ) {
			list( $published, $revision ) = kplant_t6_scheduled_revision( kplant_t6_kst( '2026-11-19 10:00' ) );
			// 메타가 쓰이는 순간 수정안 상태(우리 처리 10 보다 먼저) — REST 는 글을 저장한 뒤 메타를 쓰므로, 예약 수정안으로 한 번도
			// 저장되지 않으려면 그때 이미 제출 상태여야 한다(REST 메타 사전 판정).
			$seen    = array();
			$observe = static function ( $meta_id, $object_id ) use ( $revision, &$seen ): void {
				if ( (int) $object_id === $revision ) {
					$seen[] = get_post_field( 'post_mime_type', $revision );
				}
			};
			add_action( 'updated_post_meta', $observe, 1, 2 );
			try {
				$live = kplant_t6_live_state( $published );
				assert_same( array( $director->ID, '2026-11-17' ), $live['review'], "$label · 시작 — 게시본 검토 11-17" );
				$result = kplant_t6_with(
					kplant_t6_kst( '2026-11-20 10:00' ),
					null,
					static function () use ( $login, $change, $revision ) {
						if ( '' !== $login ) {
							return kplant_t6_as( $login, static fn() => $change( $revision ) );
						}
						$before = get_current_user_id();
						wp_set_current_user( 0 );
						try {
							return $change( $revision );
						} finally {
							wp_set_current_user( $before );
						}
					}
				);
				assert_same( false, is_wp_error( $result ), "$label · 저장 오류 없음" );
				if ( $result instanceof WP_REST_Response ) {
					assert_same( 200, $result->get_status(), "$label · REST 200 " . wp_json_encode( $result->get_data() ) );
				}
				$state = kplant_t6_rev_state( $revision );
				assert_same( 'pending-revision', $state['mime'], "$label · 예약 승인 취소 → 제출 상태(pending-revision)" );
				assert_same( 'pending', $state['status'], "$label · post_status pending(PublishPress 기본 저장)" );
				assert_same( false, $state['scheduled'], "$label · 반영 작업(Action Scheduler) 삭제" );
				assert_same( null, $state['approved_by'], "$label · _rvy_approved_by 삭제" );
				assert_same( array( 0, '' ), $state['review'], "$label · 수정안 검토 정보 지움" );
				assert_same( $live, kplant_t6_live_state( $published ), "$label · 게시본 그대로" );

				if ( 'REST 메타' === $label ) {
					assert_same( array( 'pending-revision' ), array_values( array_unique( $seen ) ), "$label · 메타가 쓰일 때 이미 제출 상태(예약 수정안으로 저장된 적 없음)" );
				}

				kplant_t6_rvy_publish_due( $revision, kplant_t6_kst( '2026-11-25 09:00' ) );
				assert_same( 'pending-revision', kplant_t6_rev_state( $revision )['mime'], "$label · 예약 시각 지나 반영 처리기가 돌아도 반영 안 됨" );
				assert_same( $live, kplant_t6_live_state( $published ), "$label · 게시본·검토 기록(11-17) 그대로" );

				// 관리자가 이 수정안을 그대로 승인해 반영하면 PublishPress 는 수정안 메타를 게시본에 복사한다(revisionary_copy_postmeta —
				// rvy_apply_revision, revision-action_rvy.php:1087). 검토 정보를 0·'' 으로 덮어 두었으므로 이전 원장 검토 기록이 이 내용에 붙지 않는다.
				revisionary_copy_postmeta( $revision, $published );
				assert_same( array( 0, '' ), kplant_t6_live_state( $published )['review'], "$label · 관리자가 그대로 반영해도 원장 검토 표시 없음" );
			} finally {
				remove_action( 'updated_post_meta', $observe, 1 );
				kplant_t6_rev_cleanup( $published, $revision );
			}
		}
	}
);

test(
	'수정 3 ③ — 원장이 예약 수정안을 고치면(본문·메타) 승인 유지·승인자·승인일 = 그 원장·그날 → 반영 때 게시본 검토 = 원장·마지막 승인일 / ④ 관리자가 날짜만 바꾸거나 같은 값·미저장 메타 빈 기본값을 다시 보내면 승인 유지 → 반영 때 검토일 = 승인일',
	function () {
		$director = get_user_by( 'login', 'director1' );
		list( $published, $revision ) = kplant_t6_scheduled_revision( kplant_t6_kst( '2026-11-19 10:00' ) );
		try {
			kplant_t6_with( kplant_t6_kst( '2026-11-21 10:00' ), null, static fn() => kplant_t6_as( 'director1', static fn() => wp_update_post( array( 'ID' => $revision, 'post_content' => '원장이 다시 고친 본문' ), true ) ) );
			$state = kplant_t6_rev_state( $revision );
			assert_same( array( 'future-revision', $director->ID, array( $director->ID, '2026-11-21' ), true ), array( $state['mime'], $state['approved_by'], $state['review'], $state['scheduled'] ), '원장 본문 수정 — 승인 유지·원장·그날' );
			kplant_t6_with( kplant_t6_kst( '2026-11-22 10:00' ), null, static fn() => kplant_t6_as( 'director1', static fn() => update_post_meta( $revision, 'rank_math_title', '원장이 다시 고친 SEO 제목' ) ) );
			assert_same( array( $director->ID, '2026-11-22' ), kplant_t6_rev_state( $revision )['review'], '원장 메타 수정 — 승인일 갱신' );
			assert_same( 'future-revision', kplant_t6_rev_state( $revision )['mime'] );

			kplant_t6_rvy_publish_due( $revision, kplant_t6_kst( '2026-11-25 09:00' ) );
			$live = kplant_t6_live_state( $published );
			assert_same( '원장이 다시 고친 본문', $live['content'], '반영' );
			assert_same( array( $director->ID, '2026-11-22' ), $live['review'], '게시본 검토 = 원장·마지막 승인일(반영일 11-25 아님)' );
		} finally {
			kplant_t6_rev_cleanup( $published, $revision );
		}

		list( $published, $revision ) = kplant_t6_scheduled_revision( kplant_t6_kst( '2026-11-19 10:00' ), array( 'kplant_terms', 'rank_math_description' ) );
		try {
			$later = gmdate( 'Y-m-d H:i:s', time() + 2 * HOUR_IN_SECONDS );
			kplant_t6_with( kplant_t6_kst( '2026-11-20 10:00' ), null, static fn() => kplant_t6_as( 'admin', static fn() => wp_update_post( array( 'ID' => $revision, 'post_date_gmt' => $later, 'post_date' => get_date_from_gmt( $later ), 'edit_date' => true ), true ) ) );
			$kept = array( 'future-revision', 'pending', $director->ID, array( $director->ID, '2026-11-19' ), true );
			$now  = static function () use ( $revision ): array {
				$s = kplant_t6_rev_state( $revision );
				return array( $s['mime'], $s['status'], $s['approved_by'], $s['review'], $s['scheduled'] );
			};
			assert_same( $kept, $now(), '관리자 · 날짜만 — 승인 유지' );
			$post = get_post( $revision );
			$same = kplant_t6_rest_as(
				'admin',
				$revision,
				array(
					'title'   => $post->post_title,
					'content' => $post->post_content,
					'excerpt' => $post->post_excerpt,
					'meta'    => array(
						'kplant_data_asof'       => '2026-11-01',
						'rank_math_title'       => '원장 확인 SEO 제목',
						'kplant_terms'           => array(),
						'rank_math_description' => '',
					),
				)
			);
			assert_same( 200, $same->get_status(), '관리자 · 같은 값 + 미저장 메타 빈 기본값 REST 저장 ' . wp_json_encode( $same->get_data() ) );
			assert_same( $kept, $now(), '같은 값·빈 기본값 — 승인 유지' );

			kplant_t6_rvy_publish_due( $revision, kplant_t6_kst( '2026-11-25 09:00' ) );
			$live = kplant_t6_live_state( $published );
			assert_same( '직원 제출본 — 원장이 확인한 본문', $live['content'], '반영' );
			assert_same( array( $director->ID, '2026-11-19' ), $live['review'], '검토 = 원장·승인일' );
		} finally {
			kplant_t6_rev_cleanup( $published, $revision );
		}
	}
);

test(
	'수정 3 M2 — 원장이 예약한 페이지에 미저장 메타 4개(kplant_sources·kplant_physician·kplant_terms·rank_math_description)의 빈 기본값을 관리자가 그대로 다시 보내면(REST·update_post_meta) 변경 아님 → 예약·승인 유지 / 빈 값이 아니면 무효(대조)',
	function () {
		$director = get_user_by( 'login', 'director1' );
		$empties  = array(
			'kplant_sources'         => array( array(), array( array( 'title' => '관리자 출처', 'url' => 'https://example.org/', 'accessed' => '' ) ) ),
			'kplant_physician'       => array( array(), array( 'name' => '관리자 의료진' ) ),
			'kplant_terms'           => array( array(), array( array( 'term' => '용어', 'description' => '관리자 설명' ) ) ),
			'rank_math_description' => array( '', '관리자 SEO 설명' ),
		);
		foreach ( $empties as $key => list( $empty, $real ) ) {
			$id = kplant_t6_schedule( 'director1', kplant_t6_kst( '2026-11-18 10:00' ), array( 'kplant_data_asof' => '2026-11-01' ) );
			try {
				assert_same( false, metadata_exists( 'post', $id, $key ), "$key · 시작 — 저장 안 됨" );
				$got = kplant_t6_as( 'admin', static fn() => rest_do_request( new WP_REST_Request( 'GET', "/wp/v2/pages/$id" ) )->get_data()['meta'][ $key ] ?? 'missing' );
				assert_same( $empty, $got, "$key · REST 가 보여 주는 기본값" );
				$rest = kplant_t6_with( kplant_t6_kst( '2026-11-20 10:00' ), null, static fn() => kplant_t6_rest_as( 'admin', $id, array( 'meta' => array( $key => $got ) ) ) );
				assert_same( 200, $rest->get_status(), "$key · REST 200" );
				assert_same( 'future', $rest->get_data()['status'], "$key · REST 빈 기본값 재전송 — 예약 유지" );
				assert_same( 'future', get_post_status( $id ), "$key · REST 빈 기본값 재전송 — 저장 뒤에도 예약" );
				assert_same( array( 'by' => $director->ID, 'at' => '2026-11-18' ), kplant_t6_pending( $id ), "$key · REST — 승인 유지" );
				kplant_t6_with( kplant_t6_kst( '2026-11-20 10:00' ), null, static fn() => kplant_t6_as( 'admin', static fn() => update_post_meta( $id, $key, $empty ) ) );
				assert_same( 'future', get_post_status( $id ), "$key · update_post_meta 빈 값 — 예약 유지" );
				assert_same( array( 'by' => $director->ID, 'at' => '2026-11-18' ), kplant_t6_pending( $id ), "$key · update_post_meta — 승인 유지" );
				kplant_t6_with( kplant_t6_kst( '2026-11-20 10:00' ), null, static fn() => kplant_t6_as( 'admin', static fn() => update_post_meta( $id, $key, $real ) ) );
				assert_same( 'pending', get_post_status( $id ), "$key · 대조 — 실제 값이면 검토 대기" );
				assert_same( null, kplant_t6_pending( $id ), "$key · 대조 — 승인 삭제" );
			} finally {
				kplant_t6_cleanup( $id );
			}
		}
	}
);

test(
	'수정 3 M1 고정(의도된 동작) — 관리자가 보류된(검토 대기) 페이지를 직접 게시하면 검토 기록 없이 공개된다(검토자 0 · 검토일 빈 값) — 거짓 검토 표시 없음',
	function () {
		$id = kplant_t6_approved( kplant_t6_kst( '2026-11-18 10:00' ) );
		try {
			kplant_t6_with( kplant_t6_kst( '2026-11-20 10:00' ), null, static fn() => kplant_t6_as( 'admin', static fn() => wp_update_post( array( 'ID' => $id, 'post_content' => '관리자가 고친 본문' ), true ) ) );
			assert_same( 'pending', get_post_status( $id ), '관리자 수정 → 보류' );
			$past = gmdate( 'Y-m-d\TH:i:s', time() - MINUTE_IN_SECONDS );
			$res  = kplant_t6_with( kplant_t6_kst( '2026-11-21 10:00' ), null, static fn() => kplant_t6_rest_as( 'admin', $id, array( 'status' => 'publish', 'date_gmt' => $past ) ) );
			assert_same( 200, $res->get_status() );
			assert_same( 'publish', $res->get_data()['status'], '관리자 직접 게시 — 공개' );
			assert_same( array( 0, '' ), array( (int) get_post_meta( $id, 'kplant_reviewed_by', true ), (string) get_post_meta( $id, 'kplant_reviewed_at', true ) ), '검토 기록 없음' );
			assert_same( '', PageMeta::badgeText( $id ), '검토 배지 없음' );
			assert_same( false, isset( Graph::page( get_post( $id ) )['reviewedBy'] ), 'MedicalWebPage reviewedBy 없음' );
		} finally {
			kplant_t6_cleanup( $id );
		}
	}
);

// ── 원장 아닌 계정의 승인·직접 변경 → 게시본 검토 기록 0·''(Task 6 수정 4) ──────────────────
// 코디네이터 결정: 원장 검토 기록은 원장이 승인한 내용에만 붙는다(M1 판정 — 관리자 직접 게시 = 검토 기록 없이 공개 — 과 같은 원칙).
// ① PublishPress 수정안을 원장 아닌 계정이 승인·반영 → 게시본 검토 0·''. 원장 승인은 원장·오늘. 예약 수정안의 cron(사용자 0) 반영은
//    수정 1·3 승인 기록 경로(원장 승인이 살아 있을 때만 그 기록).
// ② 원장 아닌 계정(관리자·로그인 없는 코드)이 게시된 페이지의 검토 대상(제목·본문·발췌·메타 6개)을 직접 바꾸면 0·'' — 상태는 그대로.
//    날짜·슬러그·메뉴 순서 등 검토 대상 밖, 같은 값·빈 기본값 재저장은 유지. PublishPress 반영 저장은 ①의 규칙만(이중 적용 없음).
// ③ 원장이 다시 저장·승인하면 원장·오늘.
// 승인은 PublishPress 4.3.2 실제 처리기 rvy_revision_approve(일괄 처리 모드 — 관리 화면 nonce·redirect 없이 같은 흐름)로 한다.

/** 검토 기록 [검토자 ID, 검토일]. */
function kplant_t6_review( int $id ): array {
	clean_post_cache( $id );
	return array( (int) get_post_meta( $id, 'kplant_reviewed_by', true ), (string) get_post_meta( $id, 'kplant_reviewed_at', true ) );
}

/** 의학 페이지 검토 대상 메타 6개(원장 확인 값). $skip 키는 뺀다(저장 안 된 메타). */
function kplant_t6_medical_meta( array $skip = array() ): array {
	return array_diff_key(
		array(
			'kplant_data_asof'       => '2026-11-01',
			'kplant_sources'         => array( array( 'title' => '질병관리청', 'url' => 'https://www.kdca.go.kr/', 'accessed' => '2026-11-01' ) ),
			'kplant_physician'       => array( 'name' => '원장 확인 의료진' ),
			'kplant_terms'           => array( array( 'term' => '성조숙증', 'description' => '이차 성징이 또래보다 이르게 나타나는 것' ) ),
			'rank_math_title'       => '원장 확인 SEO 제목',
			'rank_math_description' => '원장 확인 SEO 설명',
		),
		array_flip( $skip )
	);
}

/** 원장이 게시·검토(11-17)한 의학 페이지(검토 기록은 원장 승인 기록을 심는다). $skip = 저장 안 된 검토 대상 메타. */
function kplant_t6_reviewed_live( array $skip = array() ): int {
	return kplant_t6_page(
		array(
			'post_content' => '원장이 게시한 본문',
			'post_excerpt' => '원장이 게시한 발췌',
		),
		kplant_t6_medical_meta( $skip ) + array(
			'kplant_reviewed_by' => get_user_by( 'login', 'director1' )->ID,
			'kplant_reviewed_at' => '2026-11-17',
		)
	);
}

/**
 * 직원(staff1)이 만든 제출 상태 수정안(pending-revision) — PublishPress 4.3.2 저장 형식 그대로: 게시본 메타 복사(revisionary_copy_postmeta,
 * 검토 값 포함) + 직원 본문. $date_gmt 가 있으면 그 시각(미래면 승인 = 예약), $meta 는 수정안에 직원이 쓴 메타.
 */
function kplant_t6_submitted_revision( int $published, string $content, array $meta = array(), ?string $date_gmt = null ): int {
	global $wpdb;
	$revision = kplant_t6_as(
		'admin',
		static fn() => wp_insert_post(
			array(
				'post_type'      => 'page',
				'post_status'    => 'pending',
				'post_mime_type' => 'pending-revision',
				'post_author'    => get_user_by( 'login', 'staff1' )->ID,
				'post_title'     => get_post( $published )->post_title,
				'post_content'   => $content,
				'post_excerpt'   => get_post( $published )->post_excerpt,
			),
			true
		)
	);
	if ( is_wp_error( $revision ) ) {
		throw new Kplant_Assertion_Failed( '수정안 생성 실패: ' . $revision->get_error_message() );
	}
	$revision = (int) $revision;
	$fields   = array( 'comment_count' => $published );
	if ( null !== $date_gmt ) {
		$fields += array(
			'post_date_gmt' => $date_gmt,
			'post_date'     => get_date_from_gmt( $date_gmt ),
		);
	}
	$wpdb->update( $wpdb->posts, $fields, array( 'ID' => $revision ) );
	clean_post_cache( $revision );
	update_post_meta( $revision, '_rvy_base_post_id', $published );
	revisionary_copy_postmeta( $published, $revision );
	foreach ( $meta as $key => $value ) {
		update_post_meta( $revision, $key, $value );
	}
	return $revision;
}

/** $login 이 PublishPress 승인 처리기(rvy_revision_approve)로 수정안을 승인한다 — 승인하는 날 = $now(kplant_now). 알림 메일은 보내지 않는다. */
function kplant_t6_rvy_approve( string $login, int $revision, DateTimeImmutable $now ): void {
	require_once dirname( REVISIONARY_FILE ) . '/admin/revision-action_rvy.php';
	$no_mail = static fn() => false;
	add_filter( 'pre_wp_mail', $no_mail );
	try {
		$ok = kplant_t6_with( $now, null, static fn() => kplant_t6_as( $login, static fn() => rvy_revision_approve( $revision ) ) );
	} finally {
		remove_filter( 'pre_wp_mail', $no_mail );
	}
	assert_same( true, $ok, "$login · PublishPress 승인 처리기" );
}

/** 검토 표시(배지·MedicalWebPage reviewedBy·lastReviewed)가 하나도 없는가. */
function kplant_t6_assert_no_review_shown( int $id, string $label ): void {
	assert_same( array( 0, '' ), kplant_t6_review( $id ), "$label · 검토 기록 0·''" );
	assert_same( '', PageMeta::badgeText( $id ), "$label · 검토 배지 없음" );
	$graph = Graph::page( get_post( $id ) );
	assert_same( 'MedicalWebPage', $graph['@type'] ?? null, "$label · 의학 페이지(기준일 있음)" );
	assert_same( false, isset( $graph['reviewedBy'] ), "$label · MedicalWebPage reviewedBy 없음" );
	assert_same( false, isset( $graph['lastReviewed'] ), "$label · MedicalWebPage lastReviewed 없음" );
}

test(
	'수정 4 ① ② — 직원 제출 수정안을 관리자가 원장 없이 바로 승인(PublishPress 처리기) → 게시본 새 본문, 검토 0·빈 값 · 배지·reviewedBy·lastReviewed 없음, 승인되어 남은 수정본도 0·빈 값 / 원장이 바로 승인 → 원장·오늘',
	function () {
		$director = get_user_by( 'login', 'director1' );
		foreach ( array( 'admin', 'director1' ) as $login ) {
			$published = kplant_t6_reviewed_live();
			$revision  = kplant_t6_submitted_revision( $published, "$login 승인 본문", array( 'kplant_sources' => array( array( 'title' => "$login 승인 출처", 'url' => 'https://example.org/', 'accessed' => '' ) ) ) );
			try {
				assert_same( array( $director->ID, '2026-11-17' ), kplant_t6_review( $revision ), "$login · 시작 — 수정안은 게시본 검토 값을 복사해 가진다" );
				kplant_t6_rvy_approve( $login, $revision, kplant_t6_kst( '2026-11-20 10:00' ) );
				clean_post_cache( $published );
				assert_same( 'publish', get_post_status( $published ), "$login · 게시 그대로" );
				assert_same( "$login 승인 본문", get_post( $published )->post_content, "$login · 수정안 반영" );
				assert_same( "$login 승인 출처", get_post_meta( $published, 'kplant_sources', true )[0]['title'] ?? null, "$login · 수정안 메타 반영" );
				$archived = get_post( $revision );
				if ( 'admin' === $login ) {
					kplant_t6_assert_no_review_shown( $published, '관리자 승인' );
					assert_same( 'revision', $archived ? $archived->post_type : null, '승인된 수정안 = 워드프레스 수정본' );
					assert_same( array( 0, '' ), kplant_t6_review( $revision ), '관리자 승인 — 수정본에도 원장 검토 값 없음' );
				} else {
					assert_same( array( $director->ID, '2026-11-20' ), kplant_t6_review( $published ), '원장 승인 — 원장·오늘' );
					assert_same( '2026-11-20', Graph::page( get_post( $published ) )['lastReviewed'] ?? null );
					assert_same( array( $director->ID, '2026-11-20' ), kplant_t6_review( $revision ), '원장 승인 — 수정본에도 같은 기록' );
				}
			} finally {
				kplant_t6_rev_cleanup( $published, $revision );
			}
		}
	}
);

test(
	'수정 4 ① ⑤ — 예약 수정안(미래 날짜): 관리자가 예약 승인 → 반영 처리기(로그인 없음) → 게시본 0·빈 값 / 원장이 예약 승인 → 반영 → 원장·승인일(반영일 아님). 직원이 게시본에 없던 메타를 더한 수정안 · 직원이 미리보기(PublishPress 메타 미러)해도 예약 승인 그대로',
	function () {
		$director = get_user_by( 'login', 'director1' );
		$terms    = array( array( 'term' => '수정안 용어', 'description' => '직원이 수정안에 더한 용어' ) );
		foreach ( array( 'admin', 'director1' ) as $login ) {
			// 게시본에는 용어가 없고 직원이 수정안에 더한다 → 반영 때 그 메타가 검토 기록보다 뒤에 복사된다(PublishPress 복사 순서 = 메타 ID 순).
			$published = kplant_t6_reviewed_live( array( 'kplant_terms' ) );
			$revision  = kplant_t6_submitted_revision( $published, "$login 예약 본문", array( 'kplant_terms' => $terms ), gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ) );
			try {
				// 수정안에 저장 안 된 메타(게시본에는 있음) — 미리보기 때 PublishPress 가 게시본에서 채운다(front_rvy.php:434, empty_target_only).
				delete_post_meta( $revision, 'rank_math_description' );
				kplant_t6_rvy_approve( $login, $revision, kplant_t6_kst( '2026-11-19 10:00' ) );
				$expected = 'admin' === $login ? array( 0, '' ) : array( $director->ID, '2026-11-19' );
				$state    = kplant_t6_rev_state( $revision );
				assert_same( array( 'future-revision', true ), array( $state['mime'], $state['scheduled'] ), "$login · 예약 승인" );
				assert_same( $expected, $state['review'], "$login · 수정안 검토 = 승인 기록(관리자 0·'')" );

				kplant_t6_as( 'staff1', static fn() => revisionary_copy_postmeta( $published, $revision, array( 'empty_target_only' => true ) ) );
				assert_same( '원장 확인 SEO 설명', get_post_meta( $revision, 'rank_math_description', true ), "$login · 미리보기 미러가 빈 메타를 채움" );
				assert_same( array( 'future-revision', true, $expected ), array( kplant_t6_rev_state( $revision )['mime'], kplant_t6_rev_state( $revision )['scheduled'], kplant_t6_rev_state( $revision )['review'] ), "$login · 미리보기 미러는 사람의 변경이 아니다 — 예약 승인 그대로" );

				kplant_t6_rvy_publish_due( $revision, kplant_t6_kst( '2026-11-25 09:00' ) );
				clean_post_cache( $published );
				assert_same( "$login 예약 본문", get_post( $published )->post_content, "$login · 반영" );
				assert_same( $terms, get_post_meta( $published, 'kplant_terms', true ), "$login · 수정안 용어 반영" );
				assert_same( 'publish', get_post_status( $published ) );
				if ( 'admin' === $login ) {
					kplant_t6_assert_no_review_shown( $published, '관리자 예약 승인 → 반영' );
				} else {
					assert_same( array( $director->ID, '2026-11-19' ), kplant_t6_review( $published ), '원장 예약 승인 → 반영 — 원장·승인일' );
					assert_same( '2026-11-19', Graph::page( get_post( $published ) )['lastReviewed'] ?? null );
				}
			} finally {
				kplant_t6_rev_cleanup( $published, $revision );
			}
		}
	}
);

test(
	'수정 4 ② — 원장 아닌 계정이 게시된 페이지의 검토 대상(본문·제목·발췌·메타 6개)을 직접 바꾸면 게시 그대로 · 검토 0·빈 값 · 배지·reviewedBy·lastReviewed 없음 (관리자 PHP·meta_input·메타 직접 쓰기·삭제·REST 본문·REST 메타·Rank Math updateMeta·로그인 없는 코드)',
	function () {
		$changes = array(
			'본문'                     => array( 'admin', static fn( int $id ) => wp_update_post( array( 'ID' => $id, 'post_content' => '관리자가 고친 본문' ), true ) ),
			'제목'                     => array( 'admin', static fn( int $id ) => wp_update_post( array( 'ID' => $id, 'post_title' => '관리자가 고친 제목' ), true ) ),
			'발췌'                     => array( 'admin', static fn( int $id ) => wp_update_post( array( 'ID' => $id, 'post_excerpt' => '관리자가 고친 발췌' ), true ) ),
			'meta_input 출처'          => array( 'admin', static fn( int $id ) => wp_update_post( array( 'ID' => $id, 'meta_input' => array( 'kplant_sources' => array( array( 'title' => '관리자 출처', 'url' => 'https://example.org/', 'accessed' => '' ) ) ) ), true ) ),
			'kplant_data_asof'           => array( 'admin', static fn( int $id ) => update_post_meta( $id, 'kplant_data_asof', '2026-11-05' ) ),
			'kplant_physician'           => array( 'admin', static fn( int $id ) => update_post_meta( $id, 'kplant_physician', array( 'name' => '관리자 의료진' ) ) ),
			'kplant_terms'               => array( 'admin', static fn( int $id ) => update_post_meta( $id, 'kplant_terms', array( array( 'term' => '용어', 'description' => '관리자 설명' ) ) ) ),
			'rank_math_title'           => array( 'admin', static fn( int $id ) => update_post_meta( $id, 'rank_math_title', '관리자 SEO 제목' ) ),
			'rank_math_description 삭제' => array( 'admin', static fn( int $id ) => delete_post_meta( $id, 'rank_math_description' ) ),
			'REST 본문'                => array( 'admin', static fn( int $id ) => kplant_t6_rest_as( 'admin', $id, array( 'content' => '관리자가 REST 로 고친 본문' ) ) ),
			'REST 메타'                => array( 'admin', static fn( int $id ) => kplant_t6_rest_as( 'admin', $id, array( 'meta' => array( 'kplant_sources' => array( array( 'title' => '관리자 REST 출처', 'url' => 'https://example.org/r', 'accessed' => '' ) ) ) ) ) ),
			'Rank Math updateMeta'     => array( 'admin', static fn( int $id ) => kplant_t6_rest_route_as( 'admin', '/rankmath/v1/updateMeta', array( 'objectType' => 'post', 'objectID' => $id, 'meta' => array( 'rank_math_title' => '관리자 Rank Math 제목' ) ) ) ),
			'로그인 없는 코드 · 본문'   => array( '', static fn( int $id ) => wp_update_post( array( 'ID' => $id, 'post_content' => '로그인 없이 고친 본문' ), true ) ),
		);
		$director = get_user_by( 'login', 'director1' );
		foreach ( $changes as $label => list( $login, $change ) ) {
			$id = kplant_t6_reviewed_live();
			try {
				assert_same( array( $director->ID, '2026-11-17' ), kplant_t6_review( $id ), "$label · 시작 — 원장 검토 11-17" );
				$result = kplant_t6_with(
					kplant_t6_kst( '2026-11-20 10:00' ),
					null,
					static function () use ( $login, $change, $id ) {
						if ( '' !== $login ) {
							return kplant_t6_as( $login, static fn() => $change( $id ) );
						}
						$before = get_current_user_id();
						wp_set_current_user( 0 );
						try {
							return $change( $id );
						} finally {
							wp_set_current_user( $before );
						}
					}
				);
				assert_same( false, is_wp_error( $result ), "$label · 저장 오류 없음" );
				if ( $result instanceof WP_REST_Response ) {
					assert_same( 200, $result->get_status(), "$label · REST 200 " . wp_json_encode( $result->get_data() ) );
					if ( isset( $result->get_data()['meta'] ) ) {
						assert_same( array( 0, '' ), array( $result->get_data()['meta']['kplant_reviewed_by'], $result->get_data()['meta']['kplant_reviewed_at'] ), "$label · REST 응답(편집기)도 0·''" );
					}
				}
				clean_post_cache( $id );
				assert_same( 'publish', get_post_status( $id ), "$label · 게시 그대로(내리지 않음)" );
				kplant_t6_assert_no_review_shown( $id, $label );
			} finally {
				kplant_t6_cleanup( $id );
			}
		}
	}
);

test(
	'수정 4 ② ③ — 검토 대상 밖(날짜·슬러그·메뉴 순서)·같은 값·미저장 메타 빈 기본값 재저장(REST·update_post_meta)은 기록 유지 / 실제 값이면 0·빈 값(대조) / 그 뒤 원장이 다시 저장 → 원장·오늘',
	function () {
		$director = get_user_by( 'login', 'director1' );
		$kept     = array( $director->ID, '2026-11-17' );
		$id       = kplant_t6_reviewed_live( array( 'kplant_physician', 'kplant_terms', 'rank_math_description' ) );
		try {
			$at = static fn( string $ymd, callable $fn ) => kplant_t6_with( kplant_t6_kst( "$ymd 10:00" ), null, $fn );
			$past = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
			$at( '2026-11-20', static fn() => kplant_t6_as( 'admin', static fn() => wp_update_post( array( 'ID' => $id, 'post_name' => 't6-fix4-' . strtolower( wp_generate_password( 4, false, false ) ), 'menu_order' => 4, 'post_date_gmt' => $past, 'post_date' => get_date_from_gmt( $past ), 'edit_date' => true ), true ) ) );
			assert_same( $kept, kplant_t6_review( $id ), '날짜·슬러그·메뉴 순서 — 유지' );

			$post = get_post( $id );
			$same = $at(
				'2026-11-20',
				static fn() => kplant_t6_rest_as(
					'admin',
					$id,
					array(
						'title'   => $post->post_title,
						'content' => $post->post_content,
						'excerpt' => $post->post_excerpt,
						'meta'    => kplant_t6_medical_meta( array( 'kplant_physician', 'kplant_terms', 'rank_math_description' ) ),
					)
				)
			);
			assert_same( 200, $same->get_status(), '같은 값 REST ' . wp_json_encode( $same->get_data() ) );
			assert_same( $kept, kplant_t6_review( $id ), '같은 값 REST 재저장 — 유지' );

			$shown = kplant_t6_as( 'admin', static fn() => rest_do_request( new WP_REST_Request( 'GET', "/wp/v2/pages/$id" ) )->get_data()['meta'] );
			foreach ( array( 'kplant_physician' => array(), 'kplant_terms' => array(), 'rank_math_description' => '' ) as $key => $empty ) {
				assert_same( false, metadata_exists( 'post', $id, $key ), "$key · 저장 안 됨" );
				assert_same( $empty, $shown[ $key ] ?? 'missing', "$key · REST 가 보여 주는 기본값" );
				$rest = $at( '2026-11-20', static fn() => kplant_t6_rest_as( 'admin', $id, array( 'meta' => array( $key => $shown[ $key ] ) ) ) );
				assert_same( 200, $rest->get_status(), "$key · REST 200" );
				assert_same( $kept, kplant_t6_review( $id ), "$key · 빈 기본값 REST 재전송 — 유지" );
				$at( '2026-11-20', static fn() => kplant_t6_as( 'admin', static fn() => update_post_meta( $id, $key, $empty ) ) );
				assert_same( $kept, kplant_t6_review( $id ), "$key · update_post_meta 빈 값 — 유지" );
			}
			assert_same( 'publish', get_post_status( $id ) );

			$at( '2026-11-20', static fn() => kplant_t6_as( 'admin', static fn() => update_post_meta( $id, 'kplant_terms', array( array( 'term' => '용어', 'description' => '관리자 설명' ) ) ) ) );
			assert_same( array( 0, '' ), kplant_t6_review( $id ), '대조 — 실제 값이면 0·\'\'' );

			$at( '2026-11-21', static fn() => kplant_t6_as( 'director1', static fn() => wp_update_post( array( 'ID' => $id, 'post_content' => '원장이 확인한 본문' ), true ) ) );
			assert_same( array( $director->ID, '2026-11-21' ), kplant_t6_review( $id ), '원장이 다시 저장 — 원장·오늘' );
			assert_same( '2026-11-21', Graph::page( get_post( $id ) )['lastReviewed'] ?? null );
		} finally {
			kplant_t6_cleanup( $id );
		}
	}
);

test(
	'수정 4 ② ③ — 수정 이력 되돌리기(워드프레스 wp_restore_post_revision · PublishPress 되돌리기 rvy_revision_restore = 코어 되돌림 뒤 revisionary_copy_postmeta — 둘 다 검토 대상과 검토 기록 메타를 함께 되돌린다): 관리자가 되돌리면 0·빈 값 / 원장이 되돌리면 원장·오늘',
	function () {
		$director = get_user_by( 'login', 'director1' );
		$cases    = array(
			array( 'admin', 'core', null ),
			array( 'director1', 'core', '2026-11-22' ),
			array( 'admin', 'publishpress', null ),
			array( 'director1', 'publishpress', '2026-11-22' ),
		);
		foreach ( $cases as list( $login, $how, $today ) ) {
			// 기준일만 있는 의학 페이지(수정 이력 메타 순서상 검토 기록 뒤에 바뀌는 메타가 없다).
			$id = kplant_t6_page( array( 'post_status' => 'draft', 'post_content' => '원장이 확인한 본문 A' ), array( 'kplant_data_asof' => '2026-11-01' ) );
			try {
				kplant_t6_with( kplant_t6_kst( '2026-11-17 10:00' ), null, static fn() => kplant_t6_as( 'director1', static fn() => wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ), true ) ) );
				assert_same( array( $director->ID, '2026-11-17' ), kplant_t6_review( $id ), "$login · 원장 게시" );
				$reviewed = wp_get_post_revisions( $id, array( 'numberposts' => 1 ) );
				$reviewed = reset( $reviewed );
				assert_same( array( $director->ID, '2026-11-17' ), kplant_t6_review( $reviewed->ID ), "$login · 수정 이력에도 원장 검토" );
				kplant_t6_with( kplant_t6_kst( '2026-11-20 10:00' ), null, static fn() => kplant_t6_as( 'admin', static fn() => wp_update_post( array( 'ID' => $id, 'post_content' => '관리자가 고친 본문 B' ), true ) ) );
				assert_same( array( 0, '' ), kplant_t6_review( $id ), "$login · 관리자 수정 → 0·''" );

				$restore = 'core' === $how
					? static fn() => wp_restore_post_revision( $reviewed->ID )
					: static function () use ( $reviewed, $id ): void {
						// rvy_revision_restore(revision-action_rvy.php:779-782)와 같은 순서 — 관리 화면 nonce·redirect 만 뺐다.
						wp_restore_post_revision( $reviewed->ID, array( 'post_content', 'post_title', 'post_date', 'post_date_gmt', 'post_modified', 'post_modified_gmt' ) );
						revisionary_copy_postmeta( $reviewed, $id );
					};
				kplant_t6_with( kplant_t6_kst( '2026-11-22 10:00' ), null, static fn() => kplant_t6_as( $login, $restore ) );
				clean_post_cache( $id );
				assert_same( '원장이 확인한 본문 A', get_post( $id )->post_content, "$login · $how · 되돌림" );
				if ( null === $today ) {
					kplant_t6_assert_no_review_shown( $id, "관리자 · $how 되돌림" );
				} else {
					assert_same( array( $director->ID, $today ), kplant_t6_review( $id ), "원장 · $how 되돌림 — 원장·오늘" );
				}
			} finally {
				kplant_t6_cleanup( $id );
			}
		}
	}
);

// ── 반영 내용 = 승인 내용 · 동기화 패턴·첨부 · 사용자 정의 스키마(Task 6 수정 5) ─────────────────────────────
// 원칙(수정 2~4 와 같다): 원장 검토 기록은 원장이 승인한 내용에만 붙는다. 직원 변경은 원장 승인 없이 공개되지 않는다.
// F1 수정안을 반영할 때(즉시·예약) 게시본의 검토 대상 메타 6개 = 수정안 값 — 수정안에 없는 키는 게시본에서 지운다.
//    반영 뒤 공개 내용(제목·본문·발췌·메타 6개)이 승인 내용(반영한 수정안)과 다르면 원장 기록을 붙이지 않는다(0·'').
//    예약 수정안 반영 때도 승인자가 지금 원장인지 본다(예약 페이지 수정 1 과 같은 규칙).
// F2 ① 직원·봇은 동기화 패턴(wp_block)을 만들기·고치기·지우기 불가 ② 원장 아닌 계정이 패턴을 바꾸면 그 패턴을 쓰는 페이지 검토 기록 0·''
//    (원장이 예약한 페이지는 검토 대기, 원장이 예약 승인한 수정안은 예약 승인 취소 — 수정 2·3 과 같은 규칙)
//    ③ 같은 종류(첨부): 직원·봇은 게시·예약된 고정 페이지(승인 수정안 포함)가 쓰는 첨부를 고치거나 지울 수 없다.
// F3 고정 페이지 JSON-LD 는 우리 Graph 만 — Rank Math 사용자 정의 스키마(rank_math_schema_*)는 출력에서 뺀다(설계서 §8).

const KPLANT_T6_UNREVIEWED_SOURCES = array(
	array(
		'title'    => 'UNREVIEWED 출처',
		'url'      => 'https://example.org/unreviewed',
		'accessed' => '',
	),
);

/** 관리자가 게시본에 미검토 값 두 개(kplant_sources·rank_math_description)를 넣는다(Codex 재현 F1). */
function kplant_t6_admin_adds_unreviewed( int $published, string $ymd ): void {
	kplant_t6_with(
		kplant_t6_kst( "$ymd 10:00" ),
		null,
		static fn() => kplant_t6_as(
			'admin',
			static function () use ( $published ): void {
				update_post_meta( $published, 'kplant_sources', KPLANT_T6_UNREVIEWED_SOURCES );
				update_post_meta( $published, 'rank_math_description', 'UNREVIEWED 설명' );
			}
		)
	);
	assert_same( 'UNREVIEWED 출처', PageMeta::get( $published )['sources'][0]['title'] ?? null, '관리자가 게시본에 미검토 출처 추가' );
	assert_same( 'UNREVIEWED 설명', get_post_meta( $published, 'rank_math_description', true ), '관리자가 게시본에 미검토 SEO 설명 추가' );
}

/** 게시본에 두 키가 없다(수정안에 없던 키 → 반영 때 삭제) · 공개 출처·citation 없음. */
function kplant_t6_assert_unreviewed_removed( int $published, string $label ): void {
	clean_post_cache( $published );
	foreach ( array( 'kplant_sources', 'rank_math_description' ) as $key ) {
		assert_same( false, metadata_exists( 'post', $published, $key ), "$label · 반영 뒤 게시본 $key 없음(수정안에 없던 키 삭제)" );
	}
	assert_same( array(), PageMeta::get( $published )['sources'], "$label · 공개 출처 없음" );
	assert_same( false, isset( Graph::page( get_post( $published ) )['citation'] ), "$label · JSON-LD citation 없음" );
}

/** $login 의 REST 요청(GET·DELETE 는 쿼리, 그 밖은 본문 매개변수). */
function kplant_t6_rest_req_as( string $login, string $method, string $route, array $params = array() ): WP_REST_Response {
	return kplant_t6_as(
		$login,
		static function () use ( $method, $route, $params ): WP_REST_Response {
			$request = new WP_REST_Request( $method, $route );
			if ( in_array( $method, array( 'GET', 'DELETE' ), true ) ) {
				$request->set_query_params( $params );
			} else {
				$request->set_body_params( $params );
			}
			return rest_ensure_response( rest_do_request( $request ) );
		}
	);
}

/** $login 이 만든 게시된 동기화 패턴(wp_block). */
function kplant_t6_pattern( string $content, string $login = 'admin' ): int {
	return kplant_t6_as(
		$login,
		static function () use ( $content ): int {
			$id = wp_insert_post(
				array(
					'post_type'    => 'wp_block',
					'post_status'  => 'publish',
					'post_title'   => 'T6 패턴 ' . wp_generate_password( 6, false ),
					'post_content' => $content,
				),
				true
			);
			if ( is_wp_error( $id ) ) {
				throw new Kplant_Assertion_Failed( '패턴 생성 실패: ' . $id->get_error_message() );
			}
			return (int) $id;
		}
	);
}

function kplant_t6_pattern_ref( int $id ): string {
	return '<!-- wp:block {"ref":' . $id . '} /-->';
}

const KPLANT_T6_PATTERN_BODY = '<!-- wp:paragraph --><p>원장 확인 패턴</p><!-- /wp:paragraph -->';

/** 원장이 게시·검토(11-17)한 의학 페이지 — 본문 $content. */
function kplant_t6_reviewed_page_with( string $content ): int {
	return kplant_t6_page(
		array( 'post_content' => $content ),
		kplant_t6_medical_meta() + array(
			'kplant_reviewed_by' => get_user_by( 'login', 'director1' )->ID,
			'kplant_reviewed_at' => '2026-11-17',
		)
	);
}

/** $login(빈 문자열 = 로그인 없는 코드)으로 $fn 을 $ymd 에 실행. */
function kplant_t6_run_as( string $login, string $ymd, callable $fn ): mixed {
	return kplant_t6_with(
		kplant_t6_kst( "$ymd 10:00" ),
		null,
		static function () use ( $login, $fn ) {
			if ( '' !== $login ) {
				return kplant_t6_as( $login, $fn );
			}
			$before = get_current_user_id();
			wp_set_current_user( 0 );
			try {
				return $fn();
			} finally {
				wp_set_current_user( $before );
			}
		}
	);
}

/** 첨부(가짜 파일 경로 — 파일은 만들지 않는다). $login = 올린 사람. */
function kplant_t6_attachment( string $login, string $name ): int {
	return kplant_t6_as(
		$login,
		static function () use ( $name ): int {
			$id = wp_insert_attachment(
				array(
					'post_mime_type' => 'image/png',
					'post_title'     => $name,
					'post_status'    => 'inherit',
				),
				"2026/11/$name.png",
				0,
				true
			);
			if ( is_wp_error( $id ) ) {
				throw new Kplant_Assertion_Failed( '첨부 생성 실패: ' . $id->get_error_message() );
			}
			update_post_meta( $id, '_wp_attachment_image_alt', '원장 확인 대체 글' );
			return (int) $id;
		}
	);
}

test(
	'수정 5 F1 — Codex 재현: 원장 게시본에 kplant_sources·rank_math_description 없음 → 직원 본문 수정안 → 원장 11-19 예약 승인 → 관리자가 게시본에 두 키(미검토 값) 추가 → 반영 처리기(로그인 없음) → 두 키는 수정안대로 없음(빈 기본값), 공개 내용 = 승인 내용이므로 원장·승인일',
	function () {
		$director  = get_user_by( 'login', 'director1' );
		$published = kplant_t6_reviewed_live( array( 'kplant_sources', 'rank_math_description' ) );
		$revision  = kplant_t6_submitted_revision( $published, '수정 5 직원 본문(예약)', array(), gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ) );
		try {
			foreach ( array( 'kplant_sources', 'rank_math_description' ) as $key ) {
				assert_same( false, metadata_exists( 'post', $revision, $key ), "수정안에 $key 없음(게시본 복사)" );
			}
			kplant_t6_rvy_approve( 'director1', $revision, kplant_t6_kst( '2026-11-19 10:00' ) );
			assert_same( array( 'future-revision', true ), array( kplant_t6_rev_state( $revision )['mime'], kplant_t6_rev_state( $revision )['scheduled'] ), '원장 예약 승인' );
			kplant_t6_admin_adds_unreviewed( $published, '2026-11-20' );

			kplant_t6_rvy_publish_due( $revision, kplant_t6_kst( '2026-11-25 09:00' ) );
			clean_post_cache( $published );
			assert_same( '수정 5 직원 본문(예약)', get_post( $published )->post_content, '반영' );
			kplant_t6_assert_unreviewed_removed( $published, '예약 반영' );
			assert_same( array( $director->ID, '2026-11-19' ), kplant_t6_review( $published ), '공개 내용 = 승인 내용 → 원장·승인일' );
		} finally {
			kplant_t6_rev_cleanup( $published, $revision );
		}
	}
);

test(
	'수정 5 F1 — 즉시 반영도 같은 규칙: 관리자가 게시본에 추가한 두 키(미검토 값) → 원장이 수정안 바로 승인 → 두 키 삭제(수정안에 없음), 수정안이 가진 메타는 수정안 값, 원장·오늘',
	function () {
		$director  = get_user_by( 'login', 'director1' );
		$terms     = array(
			array(
				'term'        => '수정 5 용어',
				'description' => '직원이 고친 용어',
			),
		);
		$published = kplant_t6_reviewed_live( array( 'kplant_sources', 'rank_math_description' ) );
		$revision  = kplant_t6_submitted_revision( $published, '수정 5 직원 본문(즉시)', array( 'kplant_terms' => $terms ) );
		try {
			kplant_t6_admin_adds_unreviewed( $published, '2026-11-20' );
			kplant_t6_rvy_approve( 'director1', $revision, kplant_t6_kst( '2026-11-21 10:00' ) );
			clean_post_cache( $published );
			assert_same( '수정 5 직원 본문(즉시)', get_post( $published )->post_content, '반영' );
			kplant_t6_assert_unreviewed_removed( $published, '즉시 반영' );
			assert_same( $terms, get_post_meta( $published, 'kplant_terms', true ), '수정안 메타 = 수정안 값' );
			assert_same( '원장 확인 SEO 제목', get_post_meta( $published, 'rank_math_title', true ), '수정안에 있던 값 그대로' );
			assert_same( array( $director->ID, '2026-11-21' ), kplant_t6_review( $published ), '원장 승인 — 원장·오늘' );
		} finally {
			kplant_t6_rev_cleanup( $published, $revision );
		}
	}
);

test(
	'수정 5 F1 — 반영 뒤 공개 내용 ≠ 승인 내용(다른 플러그인이 PublishPress 반영 데이터 필터로 본문을 바꿈 · 출처 메타 쓰기를 가로챔) → 원장 기록 안 붙음: 예약 반영 0·빈 값, 원장 바로 승인도 0·빈 값(원장·오늘 아님)',
	function () {
		$cases = array(
			'본문 · 예약'      => array( true, 'content' ),
			'본문 · 즉시'      => array( false, 'content' ),
			'출처 메타 · 예약' => array( true, 'meta' ),
			'출처 메타 · 즉시' => array( false, 'meta' ),
		);
		foreach ( $cases as $label => list( $scheduled, $how ) ) {
			$published = kplant_t6_reviewed_live();
			$approved  = array(
				array(
					'title'    => "수정 5 $label 승인 출처",
					'url'      => 'https://example.org/approved',
					'accessed' => '',
				),
			);
			$revision  = kplant_t6_submitted_revision( $published, "수정 5 $label 승인 본문", array( 'kplant_sources' => $approved ), $scheduled ? gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ) : null );
			$interfere = 'content' === $how
				? array(
					'revisionary_apply_revision_data',
					static function ( $update ) {
						$update['post_content'] .= ' [다른 플러그인]';
						return $update;
					},
					10,
					1,
				)
				: array(
					'update_post_metadata',
					static fn( $check, $object_id, $meta_key ) => ( (int) $object_id === $published && 'kplant_sources' === $meta_key ) ? true : $check,
					10,
					3,
				);
			$apply     = $scheduled
				? static fn() => kplant_t6_rvy_publish_due( $revision, kplant_t6_kst( '2026-11-25 09:00' ) )
				: static fn() => kplant_t6_rvy_approve( 'director1', $revision, kplant_t6_kst( '2026-11-21 10:00' ) );
			try {
				if ( $scheduled ) {
					kplant_t6_rvy_approve( 'director1', $revision, kplant_t6_kst( '2026-11-19 10:00' ) );
				}
				add_filter( ...$interfere );
				try {
					$apply();
				} finally {
					remove_filter( $interfere[0], $interfere[1], $interfere[2] );
				}
				clean_post_cache( $published );
				if ( 'content' === $how ) {
					assert_same( "수정 5 $label 승인 본문 [다른 플러그인]", get_post( $published )->post_content, "$label · 공개 본문 ≠ 승인 본문" );
				} else {
					assert_same( "수정 5 $label 승인 본문", get_post( $published )->post_content, "$label · 본문은 반영" );
					assert_same( '질병관리청', PageMeta::get( $published )['sources'][0]['title'] ?? null, "$label · 공개 출처 ≠ 승인 출처(쓰기 가로챔)" );
				}
				kplant_t6_assert_no_review_shown( $published, $label );
			} finally {
				kplant_t6_rev_cleanup( $published, $revision );
			}
		}
	}
);

test(
	'수정 5 — 예약 승인 뒤 승인한 원장의 원장 역할이 빠지면 예약 수정안 반영(로그인 없는 cron) 때 검토 기록 0·빈 값 — 예약 페이지(수정 1)와 같은 규칙: 승인자가 지금도 원장일 때만',
	function () {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$login = 't6fix5dir' . strtolower( wp_generate_password( 5, false, false ) );
		$tmp   = wp_insert_user(
			array(
				'user_login'   => $login,
				'user_pass'    => wp_generate_password(),
				'user_email'   => "$login@example.test",
				'display_name' => '임시 원장',
				'role'         => 'kplant_director',
			)
		);
		if ( is_wp_error( $tmp ) ) {
			throw new Kplant_Assertion_Failed( '임시 원장 생성 실패: ' . $tmp->get_error_message() );
		}
		$published = kplant_t6_reviewed_live();
		$revision  = kplant_t6_submitted_revision( $published, '수정 5 역할 제거 본문', array(), gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ) );
		try {
			kplant_t6_rvy_approve( $login, $revision, kplant_t6_kst( '2026-11-19 10:00' ) );
			assert_same( array( 'future-revision', array( (int) $tmp, '2026-11-19' ) ), array( kplant_t6_rev_state( $revision )['mime'], kplant_t6_rev_state( $revision )['review'] ), '임시 원장 예약 승인' );
			( new WP_User( (int) $tmp ) )->set_role( 'editor' );
			kplant_t6_rvy_publish_due( $revision, kplant_t6_kst( '2026-11-25 09:00' ) );
			clean_post_cache( $published );
			assert_same( '수정 5 역할 제거 본문', get_post( $published )->post_content, '반영' );
			kplant_t6_assert_no_review_shown( $published, '승인자 원장 역할 제거 뒤 반영' );
		} finally {
			kplant_t6_rev_cleanup( $published, $revision );
			wp_delete_user( (int) $tmp );
		}
	}
);

test(
	'수정 5 F2 ① — 직원·봇(staff1·seedbot·columnbot)은 동기화 패턴(wp_block) 만들기·고치기·지우기 불가: 권한 거짓, REST 만들기·고치기·지우기 403, 패턴 그대로 / 원장·관리자는 가능 · 직원 공지 게시 권한(publish_posts)은 그대로',
	function () {
		$block = kplant_t6_pattern( KPLANT_T6_PATTERN_BODY );
		$made  = array();
		try {
			$create_cap = get_post_type_object( 'wp_block' )->cap->create_posts;
			foreach ( array( 'staff1', 'seedbot', 'columnbot' ) as $login ) {
				kplant_t6_as(
					$login,
					static function () use ( $login, $block, $create_cap ): void {
						assert_same( false, current_user_can( $create_cap ), "$login · 패턴 만들기 권한" );
						assert_same( false, current_user_can( 'edit_post', $block ), "$login · 패턴 고치기 권한" );
						assert_same( false, current_user_can( 'delete_post', $block ), "$login · 패턴 지우기 권한" );
					}
				);
				$create = kplant_t6_rest_req_as( $login, 'POST', '/wp/v2/blocks', array( 'title' => "직원 패턴 $login", 'content' => '직원 패턴', 'status' => 'publish' ) );
				assert_same( 403, $create->get_status(), "$login · REST 만들기 " . wp_json_encode( $create->get_data() ) );
				assert_same( 403, kplant_t6_rest_req_as( $login, 'POST', "/wp/v2/blocks/$block", array( 'content' => "직원이 고친 패턴 $login" ) )->get_status(), "$login · REST 고치기" );
				assert_same( 403, kplant_t6_rest_req_as( $login, 'DELETE', "/wp/v2/blocks/$block", array( 'force' => true ) )->get_status(), "$login · REST 지우기" );
				clean_post_cache( $block );
				assert_same( array( 'publish', KPLANT_T6_PATTERN_BODY ), array( get_post_status( $block ), get_post( $block )->post_content ), "$login · 패턴 그대로" );
			}
			assert_same( true, kplant_t6_as( 'staff1', static fn() => current_user_can( 'publish_posts' ) ), '직원 공지 게시 권한은 그대로' );
			foreach ( array( 'director1', 'admin' ) as $login ) {
				$created = kplant_t6_rest_req_as( $login, 'POST', '/wp/v2/blocks', array( 'title' => "패턴 $login", 'content' => "패턴 $login", 'status' => 'publish' ) );
				assert_same( 201, $created->get_status(), "$login · 만들기 " . wp_json_encode( $created->get_data() ) );
				$made[] = (int) $created->get_data()['id'];
				assert_same( 200, kplant_t6_rest_req_as( $login, 'POST', "/wp/v2/blocks/$block", array( 'content' => "고친 패턴 $login" ) )->get_status(), "$login · 고치기" );
			}
		} finally {
			kplant_t6_cleanup( $block, ...$made );
		}
	}
);

test(
	'수정 5 F2 ② — 원장 아닌 계정(관리자·로그인 없는 코드)이 동기화 패턴의 본문·공개 상태를 바꾸거나 지우면 그 패턴을 쓰는(중첩 포함) 검토 기록 있는 고정 페이지 0·빈 값, 게시 그대로 / 다른 패턴("ref":{id}0) 페이지는 유지',
	function () {
		$director = get_user_by( 'login', 'director1' );
		$changes  = array(
			'관리자 본문'           => array( 'admin', static fn( int $b ) => wp_update_post( array( 'ID' => $b, 'post_content' => '<!-- wp:paragraph --><p>관리자가 고친 패턴</p><!-- /wp:paragraph -->' ), true ) ),
			'관리자 REST 본문'      => array( 'admin', static fn( int $b ) => kplant_t6_rest_req_as( 'admin', 'POST', "/wp/v2/blocks/$b", array( 'content' => '관리자가 REST 로 고친 패턴' ) ) ),
			'관리자 초안으로'       => array( 'admin', static fn( int $b ) => wp_update_post( array( 'ID' => $b, 'post_status' => 'draft' ), true ) ),
			'관리자 비밀번호'       => array( 'admin', static fn( int $b ) => wp_update_post( array( 'ID' => $b, 'post_password' => 'secret' ), true ) ),
			'관리자 휴지통'         => array( 'admin', static fn( int $b ) => wp_trash_post( $b ) ),
			'관리자 영구 삭제'      => array( 'admin', static fn( int $b ) => wp_delete_post( $b, true ) ),
			'로그인 없는 코드 본문' => array( '', static fn( int $b ) => wp_update_post( array( 'ID' => $b, 'post_content' => '로그인 없이 고친 패턴' ), true ) ),
		);
		foreach ( $changes as $label => list( $login, $change ) ) {
			$block  = kplant_t6_pattern( KPLANT_T6_PATTERN_BODY );
			$outer  = kplant_t6_pattern( kplant_t6_pattern_ref( $block ) );
			$direct = kplant_t6_reviewed_page_with( kplant_t6_pattern_ref( $block ) . "\n\n원장 본문" );
			$nested = kplant_t6_reviewed_page_with( kplant_t6_pattern_ref( $outer ) );
			$other  = kplant_t6_reviewed_page_with( '<!-- wp:block {"ref":' . $block . '0} /-->' );
			try {
				foreach ( array( $direct, $nested, $other ) as $id ) {
					assert_same( array( $director->ID, '2026-11-17' ), kplant_t6_review( $id ), "$label · 시작 — 원장 검토 11-17" );
				}
				$result = kplant_t6_run_as( $login, '2026-11-20', static fn() => $change( $block ) );
				assert_same( true, ! is_wp_error( $result ) && false !== $result && null !== $result, "$label · 변경 성공" );
				if ( $result instanceof WP_REST_Response ) {
					assert_same( 200, $result->get_status(), "$label · REST 200" );
				}
				kplant_t6_assert_no_review_shown( $direct, "$label · 패턴을 쓰는 페이지" );
				kplant_t6_assert_no_review_shown( $nested, "$label · 중첩 패턴을 쓰는 페이지" );
				assert_same( 'publish', get_post_status( $direct ), "$label · 게시 그대로" );
				assert_same( array( $director->ID, '2026-11-17' ), kplant_t6_review( $other ), "$label · 다른 패턴(ref {$block}0) 페이지는 유지" );
			} finally {
				kplant_t6_cleanup( $direct, $nested, $other, $outer, $block );
			}
		}
	}
);

test(
	'수정 5 F2 ② — 유지: 원장이 패턴 본문을 고침 · 관리자가 패턴 제목만(화면에 안 나옴) 바꿈 · 같은 본문 재저장 → 그 패턴을 쓰는 페이지 검토 기록 그대로',
	function () {
		$director = get_user_by( 'login', 'director1' );
		$kept     = array( $director->ID, '2026-11-17' );
		$block    = kplant_t6_pattern( KPLANT_T6_PATTERN_BODY );
		$page     = kplant_t6_reviewed_page_with( kplant_t6_pattern_ref( $block ) );
		try {
			kplant_t6_run_as( 'admin', '2026-11-20', static fn() => wp_update_post( array( 'ID' => $block, 'post_title' => '관리자가 바꾼 패턴 이름' ), true ) );
			assert_same( $kept, kplant_t6_review( $page ), '제목만 — 유지' );
			kplant_t6_run_as( 'admin', '2026-11-20', static fn() => wp_update_post( array( 'ID' => $block, 'post_content' => KPLANT_T6_PATTERN_BODY ), true ) );
			assert_same( $kept, kplant_t6_review( $page ), '같은 본문 재저장 — 유지' );
			kplant_t6_run_as( 'director1', '2026-11-21', static fn() => wp_update_post( array( 'ID' => $block, 'post_content' => '<!-- wp:paragraph --><p>원장이 고친 패턴</p><!-- /wp:paragraph -->' ), true ) );
			assert_same( $kept, kplant_t6_review( $page ), '원장 변경 — 유지' );
		} finally {
			kplant_t6_cleanup( $page, $block );
		}
	}
);

test(
	'수정 5 F2 ② — 같은 규칙(수정 2·3): 원장이 예약(승인)한 페이지가 쓰는 패턴을 관리자가 고치면 검토 대기(승인 삭제) / 원장이 예약 승인한 수정안이 쓰는 패턴을 고치면 예약 승인 취소(제출 상태·반영 작업 삭제·검토 0·빈 값)',
	function () {
		$block                        = kplant_t6_pattern( KPLANT_T6_PATTERN_BODY );
		$held                         = kplant_t6_schedule( 'director1', kplant_t6_kst( '2026-11-18 10:00' ), array( 'kplant_data_asof' => '2026-11-01' ), array( 'post_content' => kplant_t6_pattern_ref( $block ) ) );
		list( $published, $revision ) = kplant_t6_scheduled_revision( kplant_t6_kst( '2026-11-19 10:00' ) );
		global $wpdb;
		// 원장이 예약 승인한 수정안 본문이 이 패턴을 쓴다(승인 당시 내용).
		$wpdb->update( $wpdb->posts, array( 'post_content' => kplant_t6_pattern_ref( $block ) ), array( 'ID' => $revision ) );
		clean_post_cache( $revision );
		try {
			assert_same( true, null !== kplant_t6_pending( $held ), '예약 승인' );
			assert_same( array( 'future-revision', true ), array( kplant_t6_rev_state( $revision )['mime'], kplant_t6_rev_state( $revision )['scheduled'] ), '수정안 예약 승인' );
			kplant_t6_run_as( 'admin', '2026-11-20', static fn() => wp_update_post( array( 'ID' => $block, 'post_content' => '관리자가 고친 패턴' ), true ) );
			clean_post_cache( $held );
			assert_same( array( 'pending', null ), array( get_post_status( $held ), kplant_t6_pending( $held ) ), '예약 페이지 → 검토 대기·승인 삭제' );
			$state = kplant_t6_rev_state( $revision );
			assert_same( array( 'pending-revision', false, null, array( 0, '' ) ), array( $state['mime'], $state['scheduled'], $state['approved_by'], $state['review'] ), '승인 수정안 → 예약 승인 취소' );
			$director = get_user_by( 'login', 'director1' );
			assert_same( array( $director->ID, '2026-11-17' ), kplant_t6_review( $published ), '게시본(패턴 안 씀)은 유지' );
		} finally {
			kplant_t6_rev_cleanup( $published, $revision );
			kplant_t6_cleanup( $held, $block );
		}
	}
);

test(
	'수정 5 F2 ③ — 직원·봇은 게시·예약된 고정 페이지(원장이 예약 승인한 수정안 포함)가 쓰는 첨부(대표 이미지·본문 wp-image·블록 id·갤러리 ids·파일 주소)를 고치거나 지울 수 없다(권한 거짓·REST 403, 대체 글 그대로) / 쓰이지 않는 첨부·초안만 쓰는 첨부는 올린 직원이 고친다 · 원장·관리자는 고친다',
	function () {
		global $wpdb;
		$att = array();
		foreach ( array( 'featured', 'inline', 'blockid', 'gallery', 'byurl', 'revonly', 'unused', 'draftonly' ) as $name ) {
			$att[ $name ] = kplant_t6_attachment( 'staff1', 't6fix5-' . $name . '-' . strtolower( wp_generate_password( 4, false, false ) ) );
		}
		$stem  = preg_replace( '/\.png$/', '', (string) wp_get_attachment_url( $att['byurl'] ) );
		$live  = kplant_t6_page(
			array(
				'post_content' => '<!-- wp:image {"id":' . $att['inline'] . '} --><figure class="wp-block-image"><img src="x.png" alt="원장 alt" class="wp-image-' . $att['inline'] . '"/></figure><!-- /wp:image -->'
					. "\n" . '<!-- wp:cover {"id":' . $att['blockid'] . '} --><div class="wp-block-cover"></div><!-- /wp:cover -->'
					. "\n[gallery ids=\"1, " . $att['gallery'] . '"]'
					. "\n" . '<img src="' . $stem . '-300x300.png" alt="">',
			),
			array(
				'kplant_data_asof' => '2026-11-01',
				'_thumbnail_id'   => $att['featured'],
			)
		);
		$draft = kplant_t6_page(
			array(
				'post_status'  => 'draft',
				'post_content' => '<img class="wp-image-' . $att['draftonly'] . '" src="y.png">',
			)
		);
		list( $published, $revision ) = kplant_t6_scheduled_revision( kplant_t6_kst( '2026-11-19 10:00' ) );
		$wpdb->update( $wpdb->posts, array( 'post_content' => '<img class="wp-image-' . $att['revonly'] . '" src="z.png">' ), array( 'ID' => $revision ) );
		clean_post_cache( $revision );
		try {
			foreach ( array( 'staff1', 'seedbot' ) as $login ) {
				foreach ( array( 'featured', 'inline', 'blockid', 'gallery', 'byurl', 'revonly' ) as $name ) {
					$id = $att[ $name ];
					kplant_t6_as(
						$login,
						static function () use ( $login, $name, $id ): void {
							assert_same( false, current_user_can( 'edit_post', $id ), "$login · $name · 고치기 권한" );
							assert_same( false, current_user_can( 'delete_post', $id ), "$login · $name · 지우기 권한" );
						}
					);
					assert_same( 403, kplant_t6_rest_req_as( $login, 'POST', "/wp/v2/media/$id", array( 'alt_text' => "UNREVIEWED $login" ) )->get_status(), "$login · $name · REST 대체 글" );
					assert_same( 403, kplant_t6_rest_req_as( $login, 'DELETE', "/wp/v2/media/$id", array( 'force' => true ) )->get_status(), "$login · $name · REST 지우기" );
					assert_same( '원장 확인 대체 글', get_post_meta( $id, '_wp_attachment_image_alt', true ), "$login · $name · 대체 글 그대로" );
				}
			}
			foreach ( array( 'unused', 'draftonly' ) as $name ) {
				$r = kplant_t6_rest_req_as( 'staff1', 'POST', '/wp/v2/media/' . $att[ $name ], array( 'alt_text' => "직원 대체 글 $name" ) );
				assert_same( 200, $r->get_status(), "staff1 · $name · 고침 " . wp_json_encode( $r->get_data() ) );
			}
			foreach ( array( 'director1', 'admin' ) as $login ) {
				$id = $att['featured'];
				assert_same( true, kplant_t6_as( $login, static fn() => current_user_can( 'edit_post', $id ) && current_user_can( 'delete_post', $id ) ), "$login · 쓰이는 첨부 고치기·지우기 가능" );
			}
		} finally {
			kplant_t6_rev_cleanup( $published, $revision );
			kplant_t6_cleanup( $live, $draft, ...array_values( $att ) );
		}
	}
);

test(
	'수정 5 F3 — 고정 페이지 JSON-LD 는 우리 Graph 만: Rank Math 사용자 정의 스키마(schema-{메타 ID})는 Rank Math add_schema(10) 뒤·FAQ 합침(connect_schema_entities 99) 전 우선순위 11 에서 뺀다 · 블록 FAQ·기본 노드는 그대로 · 고정 페이지 아니면 그대로 · 사용자 정의 스키마가 있으면 그 스키마로 만드는 Open Graph 태그도 뺀다',
	function () {
		// Rank Math 스키마 프런트(RankMath\Schema\Frontend)는 공개 화면에서만 올라온다(이 러너는 REST) — 설치본 등록 줄로 순서를 고정한다
		// (업데이트로 우선순위가 바뀌면 이 시험이 실패한다).
		$frontend = (string) file_get_contents( WP_PLUGIN_DIR . '/seo-by-rank-math/includes/modules/schema/class-frontend.php' );
		assert_same( true, str_contains( $frontend, "\$this->action( 'rank_math/json_ld', 'add_schema', 10, 2 );" ), 'Rank Math 사용자 정의 스키마 넣기 = 10(class-frontend.php:47)' );
		assert_same( true, str_contains( $frontend, "\$this->action( 'rank_math/json_ld', 'connect_schema_entities', 99, 2 );" ), 'Rank Math FAQ 합침 = 99(class-frontend.php:48)' );
		$db = (string) file_get_contents( WP_PLUGIN_DIR . '/seo-by-rank-math/includes/modules/schema/class-db.php' );
		assert_same( true, str_contains( $db, "\$id             = 'schema-' . \$schema->meta_id;" ), '사용자 정의 스키마 키 = schema-{메타 ID}(class-db.php:78)' );
		assert_same( 11, has_filter( 'rank_math/json_ld', array( Graph::class, 'dropCustomSchemas' ) ), '우리 걸러내기 = 11' );

		$page = kplant_t6_page( array(), array( 'kplant_data_asof' => '2026-11-01' ) );
		$post = (int) kplant_t6_as(
			'admin',
			static fn() => wp_insert_post(
				array(
					'post_type'   => 'post',
					'post_status' => 'publish',
					'post_title'  => 'T6 글',
				)
			)
		);
		try {
			$data = array(
				'publisher'   => array( '@type' => 'MedicalClinic' ),
				'WebPage'     => array( '@type' => 'WebPage' ),
				'faq'         => array(
					'@type'      => 'FAQPage',
					'mainEntity' => array(),
				),
				'richSnippet' => array(
					'@type'    => 'Article',
					'headline' => '기본',
				),
				'schema-123'  => array(
					'@type'    => 'Article',
					'headline' => 'UNREVIEWED headline',
				),
				'schema-456'  => array(
					'@type'      => 'FAQPage',
					'mainEntity' => array(
						array(
							'@type' => 'Question',
							'name'  => 'UNREVIEWED 질문',
						),
					),
				),
			);
			$out  = Graph::dropCustomSchemas( $data, get_post( $page ) );
			assert_same( array( 'publisher', 'WebPage', 'faq', 'richSnippet' ), array_keys( $out ), '고정 페이지 — schema-* 만 빠짐' );
			assert_same( false, str_contains( (string) wp_json_encode( $out, JSON_UNESCAPED_UNICODE ), 'UNREVIEWED' ), '미검토 값 없음' );
			assert_same( array_keys( $data ), array_keys( Graph::dropCustomSchemas( $data, get_post( $post ) ) ), '글(고정 페이지 아님) — 그대로' );
			assert_same( array_keys( $data ), array_keys( Graph::dropCustomSchemas( $data, null ) ), '단일 화면 아님 — 그대로' );

			assert_same( false, Graph::hasCustomSchema( $page ), '사용자 정의 스키마 없음' );
			$saved = kplant_t6_rest_route_as(
				'admin',
				'/rankmath/v1/updateSchemas',
				array(
					'objectType' => 'post',
					'objectID'   => $page,
					'schemas'    => array(
						'new-1' => array(
							'@type'      => 'VideoObject',
							'name'       => 'UNREVIEWED 영상',
							'contentUrl' => 'https://example.org/unreviewed.mp4',
						),
					),
				)
			);
			assert_same( 200, $saved->get_status(), '관리자 updateSchemas ' . wp_json_encode( $saved->get_data() ) );
			assert_same( true, Graph::hasCustomSchema( $page ), '사용자 정의 스키마 저장됨(rank_math_schema_VideoObject)' );
			foreach ( Graph::SCHEMA_OG_TAGS as $tag ) {
				assert_same( 10, has_filter( "rank_math/opengraph/facebook/$tag", array( Graph::class, 'dropSchemaTag' ) ), "Open Graph $tag 걸러내기 등록" );
			}
		} finally {
			kplant_t6_cleanup( $page, $post );
		}
	}
);

// ── 작성자 = 병원 · 관리자 첨부 변경 · 각주 · 스키마 짧은 코드(Task 6 수정 6 — 수정 5 보고 §8 코디네이터 결정) ─────────────
// 원칙(수정 2~5 와 같다): 원장 검토 기록은 원장이 승인한 내용에만 붙는다. 고정 페이지 JSON-LD 는 우리 Graph 만이 원천(설계서 §8).
// ① 고정 페이지 작성자 = 병원: Article.author 등 Rank Math 작성자 참조 → #clinic, 작성자 Person(ProfilePage) 노드 없음, Open Graph 작성자 태그도
//    작성자 프로필 대신 병원(사이트 설정) 값 → 직원·seedbot 이 자기 프로필을 바꿔도 고정 페이지 공개 HTML·JSON-LD 그대로. 의료진 노드 그대로.
// ② 원장 아닌 계정이 승인 페이지가 쓰는 첨부의 대체 글·캡션·제목·설명을 바꾸면 그 첨부를 쓰는 고정 페이지에 수정 2·3·4 규칙(F2 ② 와 같은 방식).
// ④ ① 각주 메타(footnotes)도 검토 대상 메타(원장 아닌 계정 변경 → 수정 2~4 규칙, 수정안 반영 때 F1 동기화)
//    ② 고정 페이지에서 Rank Math 스키마 짧은 코드(rank_math_rich_snippet·rank_math_review_snippet — 블록 rank-math/rich-snippet·본문 자동 삽입도
//       이 짧은 코드로 그린다)는 아무것도 출력하지 않는다(F3 연장).

/** 공개 단일 화면 흉내: $id 의 단일 화면(is_singular·queried object·전역 글)에서 $fn 을 실행하고 되돌린다. */
function kplant_t6_on_screen( int $id, callable $fn ): mixed {
	global $wp_query, $wp_the_query, $post;
	$saved  = array( $wp_query, $wp_the_query, $post );
	$target = get_post( $id );
	$query  = new WP_Query( 'page' === $target->post_type ? array( 'page_id' => $id ) : array( 'p' => $id ) );
	// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- 시험: 공개 화면의 전역 질의를 흉내 낸다(끝나면 되돌림).
	$wp_query     = $query;
	$wp_the_query = $query;
	$post         = $target;
	// phpcs:enable
	setup_postdata( $target );
	try {
		assert_same( array( true, $id ), array( is_singular(), (int) get_queried_object_id() ), "단일 화면 흉내 — 글 $id" );
		return $fn();
	} finally {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 되돌림.
		list( $wp_query, $wp_the_query, $post ) = $saved;
		if ( $post instanceof WP_Post ) {
			setup_postdata( $post );
		}
	}
}

/** Rank Math 1.0.282 가 단일 화면에 만드는 작성자 모양(snippets/class-author.php:39-49 Person, class-article.php:42-46 Article.author) — $name·$bio 는 작성자 프로필. */
function kplant_t6_rank_math_author_data( WP_Post $post, string $name, string $bio, string $site ): array {
	$author = home_url( '/author/' . sanitize_title( $name ) . '/' );
	$link   = get_permalink( $post );
	return Graph::seedPublisher(
		array(
			'WebPage'     => array(
				'@type' => 'WebPage',
				'@id'   => $link . '#webpage',
				'url'   => $link,
				'name'  => 'SEO 제목',
			),
			'ProfilePage' => array(
				'@type'       => 'Person',
				'@id'         => $author,
				'name'        => $name,
				'description' => $bio,
				'url'         => $author,
				'image'       => array(
					'@type'   => 'ImageObject',
					'@id'     => 'https://secure.gravatar.com/avatar/' . md5( $name ),
					'url'     => 'https://secure.gravatar.com/avatar/' . md5( $name ),
					'caption' => $name,
				),
				'sameAs'      => array( $site, 'https://twitter.com/' . sanitize_title( $name ) ),
				'worksFor'    => array( '@id' => Graph::clinicId() ),
			),
			'richSnippet' => array(
				'@type'     => 'Article',
				'@id'       => $link . '#richSnippet',
				'headline'  => 'SEO 제목',
				'author'    => array(
					'@id'  => $author,
					'name' => $name,
				),
				'publisher' => array( '@id' => Graph::clinicId() ),
				'review'    => array(
					'@type'  => 'Review',
					'author' => array(
						'@type' => 'Person',
						'name'  => $name,
					),
				),
			),
		)
	);
}

test(
	'수정 6 ① — 고정 페이지 JSON-LD 작성자 = 병원: Article.author·중첩 author·그 밖의 옛 작성자 @id 참조 → #clinic, 작성자 Person(이름·소개·sameAs·이미지) 노드 없음, 작성자 프로필이 바뀌어도 그래프 같음, 병원 노드 1개·의료진 노드 그대로 / 글(고정 페이지 아님)은 Rank Math 그대로',
	function () {
		$director = get_user_by( 'login', 'director1' );
		$seed     = get_user_by( 'login', 'seedbot' );
		$page     = kplant_t6_page( array( 'post_author' => $seed->ID ), kplant_t6_medical_meta() + array( 'kplant_reviewed_by' => $director->ID, 'kplant_reviewed_at' => '2026-11-17' ) );
		$doctor   = kplant_t6_page( array( 'post_title' => '수정 6 의료진' ), array( 'kplant_physician' => array( 'name' => '수정6 의사' ) ) );
		$post     = (int) kplant_t6_as(
			'admin',
			static fn() => wp_insert_post(
				array(
					'post_type'   => 'post',
					'post_status' => 'publish',
					'post_title'  => 'T6 글',
					'post_author' => get_user_by( 'login', 'seedbot' )->ID,
				)
			)
		);
		try {
			assert_same( $seed->ID, (int) get_post( $page )->post_author, '작성자 = seedbot(시드 페이지와 같은 조건)' );
			$compose = static fn( int $id, string $name, string $bio, string $site ): array => kplant_t6_with(
				kplant_t6_kst( '2026-11-17 10:00' ),
				null,
				static fn() => Graph::compose( kplant_t6_rank_math_author_data( get_post( $id ), $name, $bio, $site ), get_post( $id ) )
			);
			$before = $compose( $page, 'seedbot', '', '' );
			$after  = $compose( $page, 'UNREVIEWED 이름', 'UNREVIEWED 소개', 'https://example.org/unreviewed' );

			assert_same( false, array_key_exists( 'ProfilePage', $after ), '작성자 Person(ProfilePage) 노드 없음' );
			assert_same( array( '@id' => Graph::clinicId() ), $after['richSnippet']['author'] ?? null, 'Article.author = 병원' );
			assert_same( array( '@id' => Graph::clinicId() ), $after['richSnippet']['review']['author'] ?? null, '중첩 author = 병원' );
			$json = (string) wp_json_encode( $after, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			foreach ( array( 'UNREVIEWED', '/author/', 'gravatar' ) as $needle ) {
				assert_same( false, str_contains( $json, $needle ), "작성자 프로필 값 없음($needle)" );
			}
			assert_same( $before, $after, '작성자 프로필이 바뀌어도 고정 페이지 그래프 같음' );
			$persons = array_filter( $after, static fn( $n ): bool => is_array( $n ) && in_array( 'Person', (array) ( $n['@type'] ?? array() ), true ) );
			foreach ( $persons as $key => $node ) {
				assert_same( true, in_array( 'Physician', (array) $node['@type'], true ), "남은 Person 은 의료진뿐($key)" );
			}
			assert_same( true, in_array( '수정6 의사', array_column( $persons, 'name' ), true ), '의료진 노드 그대로' );
			$orgs = array_filter( $after, static fn( $n ): bool => is_array( $n ) && 'MedicalClinic' === ( $n['@type'] ?? null ) );
			assert_same( array( 'publisher' ), array_keys( $orgs ), '병원 노드 1개' );
			assert_same( '2026-11-17', $after['WebPage']['lastReviewed'] ?? null, '검토 표시 그대로' );

			// 그 밖의 옛 작성자 @id 참조(author 아닌 키 — 다른 플러그인·테마 필터가 넣은 것)도 병원으로. 작성자 보관함을 끈 사이트의
			// 작성자 @id(페이지 주소#author — snippets/class-author.php:41)도 같은 규칙.
			$old     = get_permalink( $page ) . '#author';
			$webpage = get_permalink( $page ) . '#webpage';
			$moved   = Graph::clinicAsAuthor(
				array(
					'ProfilePage' => array(
						'@type' => 'Person',
						'@id'   => $old,
						'name'  => 'UNREVIEWED 이름',
					),
					'WebPage'     => array(
						'@id'         => $webpage,
						'creator'     => array( '@id' => $old ),
						'contributor' => array( array( '@id' => $old ) ),
					),
				),
				Graph::clinicId()
			);
			assert_same(
				array(
					'@id'         => $webpage,
					'creator'     => array( '@id' => Graph::clinicId() ),
					'contributor' => array( array( '@id' => Graph::clinicId() ) ),
				),
				$moved['WebPage'] ?? null,
				'author 아닌 키의 옛 작성자 @id 참조 → 병원'
			);
			assert_same( false, array_key_exists( 'ProfilePage', $moved ), '작성자 Person 노드 없음(#author 형식)' );

			$other = $compose( $post, 'UNREVIEWED 이름', 'UNREVIEWED 소개', 'https://example.org/unreviewed' );
			assert_same( 'UNREVIEWED 이름', $other['ProfilePage']['name'] ?? null, '글 — Rank Math 작성자 그대로' );
			assert_same( home_url( '/author/' . sanitize_title( 'UNREVIEWED 이름' ) . '/' ), $other['richSnippet']['author']['@id'] ?? null, '글 — Article.author 그대로' );
		} finally {
			kplant_t6_cleanup( $page, $doctor, $post );
		}
	}
);

test(
	'수정 6 ① — 고정 페이지 Open Graph 작성자 태그(article:author·twitter:creator)는 작성자 프로필(facebook·twitter) 대신 병원(Rank Math 사이트 설정) 값 · 사이트 설정이 없으면 출력 안 함 / 글은 그대로',
	function () {
		$page = kplant_t6_page( array( 'post_author' => get_user_by( 'login', 'seedbot' )->ID ), array( 'kplant_data_asof' => '2026-11-01' ) );
		$post = (int) kplant_t6_as(
			'admin',
			static fn() => wp_insert_post(
				array(
					'post_type'   => 'post',
					'post_status' => 'publish',
					'post_title'  => 'T6 글',
				)
			)
		);
		$site = null;
		$fill = static function ( $titles ) use ( &$site ) {
			return null === $site ? $titles : array_merge( is_array( $titles ) ? $titles : array(), $site );
		};
		add_filter( 'option_rank-math-options-titles', $fill );
		try {
			$tags = static fn(): array => array(
				apply_filters( 'rank_math/opengraph/facebook/article_author', 'https://facebook.com/unreviewed-staff' ),
				apply_filters( 'rank_math/opengraph/twitter/twitter_creator', '@unreviewed_staff' ),
			);
			$site = array(
				'facebook_author_urls' => '',
				'twitter_author_names' => '',
			);
			assert_same( array( '', '' ), kplant_t6_on_screen( $page, $tags ), '고정 페이지 · 사이트 설정 없음 → 작성자 태그 없음(빈 값은 출력 안 함 — opengraph/class-opengraph.php:182)' );
			$site = array(
				'facebook_author_urls' => 'https://facebook.com/kplant-clinic',
				'twitter_author_names' => 'kplant_clinic',
			);
			assert_same( array( 'https://facebook.com/kplant-clinic', '@kplant_clinic' ), kplant_t6_on_screen( $page, $tags ), '고정 페이지 · 병원(사이트 설정) 값' );
			assert_same( array( 'https://facebook.com/unreviewed-staff', '@unreviewed_staff' ), kplant_t6_on_screen( $post, $tags ), '글 — 그대로' );
		} finally {
			remove_filter( 'option_rank-math-options-titles', $fill );
			kplant_t6_cleanup( $page, $post );
		}
	}
);

test(
	'수정 6 ② — 원장 아닌 계정(관리자·로그인 없는 코드)이 승인 페이지가 쓰는 첨부의 대체 글·캡션·제목·설명을 바꾸면 그 첨부를 쓰는(대표 이미지·본문) 검토 기록 있는 고정 페이지 0·빈 값, 게시 그대로 / 안 쓰는 페이지 유지',
	function () {
		$director = get_user_by( 'login', 'director1' );
		$changes  = array(
			'관리자 대체 글'           => array( 'admin', static fn( int $a ) => update_post_meta( $a, '_wp_attachment_image_alt', 'UNREVIEWED alt' ) ),
			'관리자 REST 대체 글'      => array( 'admin', static fn( int $a ) => kplant_t6_rest_req_as( 'admin', 'POST', "/wp/v2/media/$a", array( 'alt_text' => 'UNREVIEWED REST alt' ) ) ),
			'관리자 캡션'              => array( 'admin', static fn( int $a ) => wp_update_post( array( 'ID' => $a, 'post_excerpt' => 'UNREVIEWED caption' ), true ) ),
			'관리자 REST 캡션'         => array( 'admin', static fn( int $a ) => kplant_t6_rest_req_as( 'admin', 'POST', "/wp/v2/media/$a", array( 'caption' => 'UNREVIEWED REST caption' ) ) ),
			'관리자 제목'              => array( 'admin', static fn( int $a ) => wp_update_post( array( 'ID' => $a, 'post_title' => 'UNREVIEWED title' ), true ) ),
			'관리자 설명'              => array( 'admin', static fn( int $a ) => wp_update_post( array( 'ID' => $a, 'post_content' => 'UNREVIEWED description' ), true ) ),
			'관리자 대체 글 지움'      => array( 'admin', static fn( int $a ) => delete_post_meta( $a, '_wp_attachment_image_alt' ) ),
			'로그인 없는 코드 대체 글' => array( '', static fn( int $a ) => update_post_meta( $a, '_wp_attachment_image_alt', 'UNREVIEWED code alt' ) ),
		);
		foreach ( $changes as $label => list( $login, $change ) ) {
			$att      = kplant_t6_attachment( 'admin', 't6fix6-' . strtolower( wp_generate_password( 6, false, false ) ) );
			$featured = kplant_t6_page( array( 'post_content' => '원장 본문' ), kplant_t6_medical_meta() + array( '_thumbnail_id' => $att, 'kplant_reviewed_by' => $director->ID, 'kplant_reviewed_at' => '2026-11-17' ) );
			$inline   = kplant_t6_reviewed_page_with( '<!-- wp:image {"id":' . $att . '} --><figure class="wp-block-image"><img src="x.png" alt="원장 확인 대체 글" class="wp-image-' . $att . '"/></figure><!-- /wp:image -->' );
			$other    = kplant_t6_reviewed_page_with( '<img class="wp-image-' . $att . '0" src="y.png">' );
			try {
				foreach ( array( $featured, $inline, $other ) as $id ) {
					assert_same( array( $director->ID, '2026-11-17' ), kplant_t6_review( $id ), "$label · 시작 — 원장 검토 11-17" );
				}
				$result = kplant_t6_run_as( $login, '2026-11-20', static fn() => $change( $att ) );
				assert_same( true, ! is_wp_error( $result ) && false !== $result && null !== $result, "$label · 변경 성공" );
				if ( $result instanceof WP_REST_Response ) {
					assert_same( 200, $result->get_status(), "$label · REST 200 " . wp_json_encode( $result->get_data() ) );
				}
				kplant_t6_assert_no_review_shown( $featured, "$label · 대표 이미지로 쓰는 페이지" );
				kplant_t6_assert_no_review_shown( $inline, "$label · 본문에 쓰는 페이지" );
				assert_same( array( 'publish', 'publish' ), array( get_post_status( $featured ), get_post_status( $inline ) ), "$label · 게시 그대로" );
				assert_same( array( $director->ID, '2026-11-17' ), kplant_t6_review( $other ), "$label · 안 쓰는 페이지(wp-image-{$att}0) 유지" );
			} finally {
				kplant_t6_cleanup( $featured, $inline, $other, $att );
			}
		}
	}
);

test(
	'수정 6 ② — 유지: 원장이 첨부 대체 글·캡션을 고침 · 관리자가 같은 값(빈 대체 글 포함)으로 다시 저장 · 관리자가 쓰이지 않는 첨부를 고침 → 검토 기록 그대로 / 같은 규칙(수정 2·3): 원장 예약 페이지가 쓰는 첨부 → 검토 대기, 원장 예약 승인 수정안이 쓰는 첨부 → 예약 승인 취소',
	function () {
		global $wpdb;
		$director = get_user_by( 'login', 'director1' );
		$kept     = array( $director->ID, '2026-11-17' );
		$att      = kplant_t6_attachment( 'admin', 't6fix6-keep-' . strtolower( wp_generate_password( 6, false, false ) ) );
		$unused   = kplant_t6_attachment( 'admin', 't6fix6-unused-' . strtolower( wp_generate_password( 6, false, false ) ) );
		$page     = kplant_t6_page( array( 'post_content' => '원장 본문' ), kplant_t6_medical_meta() + array( '_thumbnail_id' => $att, 'kplant_reviewed_by' => $director->ID, 'kplant_reviewed_at' => '2026-11-17' ) );
		// 대체 글 메타가 없는(빈 대체 글) 첨부 — 쓰이기 전에 메타를 지운다.
		$bare = kplant_t6_attachment( 'admin', 't6fix6-bare-' . strtolower( wp_generate_password( 6, false, false ) ) );
		delete_post_meta( $bare, '_wp_attachment_image_alt' );
		$bare_page = kplant_t6_page( array( 'post_content' => '원장 본문' ), kplant_t6_medical_meta() + array( '_thumbnail_id' => $bare, 'kplant_reviewed_by' => $director->ID, 'kplant_reviewed_at' => '2026-11-17' ) );
		$held_att  = kplant_t6_attachment( 'admin', 't6fix6-held-' . strtolower( wp_generate_password( 6, false, false ) ) );
		$rev_att  = kplant_t6_attachment( 'admin', 't6fix6-rev-' . strtolower( wp_generate_password( 6, false, false ) ) );
		$held     = kplant_t6_schedule( 'director1', kplant_t6_kst( '2026-11-18 10:00' ), array( 'kplant_data_asof' => '2026-11-01' ), array( 'post_content' => '<img class="wp-image-' . $held_att . '" src="h.png">' ) );
		list( $published, $revision ) = kplant_t6_scheduled_revision( kplant_t6_kst( '2026-11-19 10:00' ) );
		$wpdb->update( $wpdb->posts, array( 'post_content' => '<img class="wp-image-' . $rev_att . '" src="r.png">' ), array( 'ID' => $revision ) );
		clean_post_cache( $revision );
		try {
			kplant_t6_run_as( 'director1', '2026-11-20', static fn() => update_post_meta( $att, '_wp_attachment_image_alt', '원장이 고친 대체 글' ) );
			kplant_t6_run_as( 'director1', '2026-11-20', static fn() => wp_update_post( array( 'ID' => $att, 'post_excerpt' => '원장이 고친 캡션' ), true ) );
			assert_same( $kept, kplant_t6_review( $page ), '원장 변경 — 유지' );
			$same = kplant_t6_rest_req_as( 'admin', 'POST', "/wp/v2/media/$att", array( 'alt_text' => '원장이 고친 대체 글', 'caption' => '원장이 고친 캡션' ) );
			assert_same( 200, $same->get_status(), '관리자 같은 값 REST 재저장' );
			kplant_t6_run_as( 'admin', '2026-11-20', static fn() => wp_update_post( array( 'ID' => $att, 'post_title' => get_post( $att )->post_title ), true ) );
			assert_same( $kept, kplant_t6_review( $page ), '같은 값 재저장 — 유지' );
			// 빈 대체 글을 빈 값으로 다시 저장: 메타가 없으면 update_post_meta 가 빈 값 메타를 새로 넣는다(meta.php update_metadata → add_metadata,
			// added_post_meta 발생) — 공개 값은 그대로(빈 대체 글)라 유지.
			assert_same( false, metadata_exists( 'post', $bare, '_wp_attachment_image_alt' ), '대체 글 메타 없는 첨부' );
			$empty = kplant_t6_rest_req_as( 'admin', 'POST', "/wp/v2/media/$bare", array( 'alt_text' => '' ) );
			assert_same( 200, $empty->get_status(), '관리자 빈 대체 글 REST 저장' );
			assert_same( true, metadata_exists( 'post', $bare, '_wp_attachment_image_alt' ), '빈 값 메타가 새로 들어감(added_post_meta)' );
			assert_same( $kept, kplant_t6_review( $bare_page ), '빈 대체 글 → 빈 대체 글(같은 공개 값) — 유지' );
			kplant_t6_run_as( 'admin', '2026-11-20', static fn() => update_post_meta( $unused, '_wp_attachment_image_alt', '관리자가 고친 다른 첨부' ) );
			assert_same( $kept, kplant_t6_review( $page ), '쓰이지 않는 첨부 변경 — 유지' );

			assert_same( true, null !== kplant_t6_pending( $held ), '예약 승인' );
			assert_same( array( 'future-revision', true ), array( kplant_t6_rev_state( $revision )['mime'], kplant_t6_rev_state( $revision )['scheduled'] ), '수정안 예약 승인' );
			kplant_t6_run_as( 'admin', '2026-11-20', static fn() => update_post_meta( $held_att, '_wp_attachment_image_alt', 'UNREVIEWED alt' ) );
			clean_post_cache( $held );
			assert_same( array( 'pending', null ), array( get_post_status( $held ), kplant_t6_pending( $held ) ), '원장 예약 페이지가 쓰는 첨부 → 검토 대기·승인 삭제' );
			kplant_t6_run_as( 'admin', '2026-11-20', static fn() => wp_update_post( array( 'ID' => $rev_att, 'post_excerpt' => 'UNREVIEWED caption' ), true ) );
			$state = kplant_t6_rev_state( $revision );
			assert_same( array( 'pending-revision', false, null, array( 0, '' ) ), array( $state['mime'], $state['scheduled'], $state['approved_by'], $state['review'] ), '원장 예약 승인 수정안이 쓰는 첨부 → 예약 승인 취소' );
			assert_same( $kept, kplant_t6_review( $published ), '게시본(그 첨부 안 씀)은 유지' );
		} finally {
			kplant_t6_rev_cleanup( $published, $revision );
			kplant_t6_cleanup( $page, $bare_page, $held, $att, $bare, $unused, $held_att, $rev_att );
		}
	}
);

const KPLANT_T6_FOOTNOTES          = '[{"id":"t6-note","content":"원장 확인 각주"}]';
const KPLANT_T6_UNREVIEWED_FOOTNOTES = '[{"id":"t6-note","content":"UNREVIEWED 각주"}]';

test(
	'수정 6 ④ ① — 각주(footnotes)는 검토 대상 메타: 원장 아닌 계정(관리자 update_post_meta·REST meta·로그인 없는 코드)이 바꾸면 검토 기록 0·빈 값(게시 그대로) / 같은 값 재저장·원장 변경은 유지 / 원장 예약 페이지 → 검토 대기, 원장 예약 승인 수정안 → 예약 승인 취소',
	function () {
		$director = get_user_by( 'login', 'director1' );
		$kept     = array( $director->ID, '2026-11-17' );
		$live     = static fn(): int => kplant_t6_page(
			array( 'post_content' => '<!-- wp:footnotes /-->' ),
			kplant_t6_medical_meta() + array(
				'footnotes'         => KPLANT_T6_FOOTNOTES,
				'kplant_reviewed_by' => $director->ID,
				'kplant_reviewed_at' => '2026-11-17',
			)
		);
		$changes  = array(
			'관리자 update_post_meta' => array( 'admin', static fn( int $id ) => update_post_meta( $id, 'footnotes', KPLANT_T6_UNREVIEWED_FOOTNOTES ) ),
			'관리자 REST meta'        => array( 'admin', static fn( int $id ) => kplant_t6_rest_as( 'admin', $id, array( 'meta' => array( 'footnotes' => KPLANT_T6_UNREVIEWED_FOOTNOTES ) ) ) ),
			'관리자 각주 지움'        => array( 'admin', static fn( int $id ) => delete_post_meta( $id, 'footnotes' ) ),
			'로그인 없는 코드'        => array( '', static fn( int $id ) => update_post_meta( $id, 'footnotes', KPLANT_T6_UNREVIEWED_FOOTNOTES ) ),
		);
		foreach ( $changes as $label => list( $login, $change ) ) {
			$id = $live();
			try {
				assert_same( $kept, kplant_t6_review( $id ), "$label · 시작" );
				$result = kplant_t6_run_as( $login, '2026-11-20', static fn() => $change( $id ) );
				if ( $result instanceof WP_REST_Response ) {
					assert_same( 200, $result->get_status(), "$label · REST 200 " . wp_json_encode( $result->get_data() ) );
				}
				kplant_t6_assert_no_review_shown( $id, "$label · 각주 변경" );
				assert_same( 'publish', get_post_status( $id ), "$label · 게시 그대로" );
			} finally {
				kplant_t6_cleanup( $id );
			}
		}

		$id = $live();
		try {
			$same = kplant_t6_run_as( 'admin', '2026-11-20', static fn() => kplant_t6_rest_as( 'admin', $id, array( 'meta' => array( 'footnotes' => KPLANT_T6_FOOTNOTES ) ) ) );
			assert_same( 200, $same->get_status(), '같은 값 REST 재저장' );
			assert_same( $kept, kplant_t6_review( $id ), '같은 값 재저장 — 유지' );
			kplant_t6_run_as( 'director1', '2026-11-21', static fn() => update_post_meta( $id, 'footnotes', '[{"id":"t6-note","content":"원장이 고친 각주"}]' ) );
			assert_same( $kept, kplant_t6_review( $id ), '원장 변경 — 유지' );
		} finally {
			kplant_t6_cleanup( $id );
		}

		$held                         = kplant_t6_schedule( 'director1', kplant_t6_kst( '2026-11-18 10:00' ), array( 'kplant_data_asof' => '2026-11-01', 'footnotes' => KPLANT_T6_FOOTNOTES ) );
		list( $published, $revision ) = kplant_t6_scheduled_revision( kplant_t6_kst( '2026-11-19 10:00' ) );
		try {
			assert_same( true, null !== kplant_t6_pending( $held ), '예약 승인' );
			kplant_t6_run_as( 'admin', '2026-11-20', static fn() => update_post_meta( $held, 'footnotes', KPLANT_T6_UNREVIEWED_FOOTNOTES ) );
			clean_post_cache( $held );
			assert_same( array( 'pending', null ), array( get_post_status( $held ), kplant_t6_pending( $held ) ), '원장 예약 페이지 각주 → 검토 대기·승인 삭제' );
			kplant_t6_run_as( 'admin', '2026-11-20', static fn() => update_post_meta( $revision, 'footnotes', KPLANT_T6_UNREVIEWED_FOOTNOTES ) );
			$state = kplant_t6_rev_state( $revision );
			assert_same( array( 'pending-revision', false, null, array( 0, '' ) ), array( $state['mime'], $state['scheduled'], $state['approved_by'], $state['review'] ), '원장 예약 승인 수정안 각주 → 예약 승인 취소' );
		} finally {
			kplant_t6_rev_cleanup( $published, $revision );
			kplant_t6_cleanup( $held );
		}
		assert_same( true, in_array( 'footnotes', PageMeta::REVIEWED_META, true ), '검토 대상 메타에 footnotes' );
	}
);

test(
	'수정 6 ④ ① — 반영 때 각주도 승인 내용(F1): 원장 게시본에 각주 없음 → 직원 수정안 → 원장 11-19 예약 승인 → 관리자가 게시본에 미검토 각주 추가 → 반영 처리기(로그인 없음) → 게시본 각주 = 수정안대로 없음, 원장·승인일',
	function () {
		$director  = get_user_by( 'login', 'director1' );
		$published = kplant_t6_reviewed_live();
		$revision  = kplant_t6_submitted_revision( $published, '수정 6 각주 수정안 본문', array(), gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ) );
		try {
			assert_same( false, metadata_exists( 'post', $revision, 'footnotes' ), '수정안에 각주 없음' );
			kplant_t6_rvy_approve( 'director1', $revision, kplant_t6_kst( '2026-11-19 10:00' ) );
			kplant_t6_run_as( 'admin', '2026-11-20', static fn() => update_post_meta( $published, 'footnotes', KPLANT_T6_UNREVIEWED_FOOTNOTES ) );
			assert_same( KPLANT_T6_UNREVIEWED_FOOTNOTES, get_post_meta( $published, 'footnotes', true ), '관리자가 게시본에 미검토 각주' );
			kplant_t6_rvy_publish_due( $revision, kplant_t6_kst( '2026-11-25 09:00' ) );
			clean_post_cache( $published );
			assert_same( '수정 6 각주 수정안 본문', get_post( $published )->post_content, '반영' );
			assert_same( false, metadata_exists( 'post', $published, 'footnotes' ), '반영 뒤 게시본 각주 없음(수정안에 없던 키 삭제)' );
			assert_same( array( $director->ID, '2026-11-19' ), kplant_t6_review( $published ), '공개 내용 = 승인 내용 → 원장·승인일' );
		} finally {
			kplant_t6_rev_cleanup( $published, $revision );
		}
	}
);

test(
	'수정 6 ④ ② — 고정 페이지에서 Rank Math 스키마 짧은 코드(rank_math_rich_snippet·rank_math_review_snippet, 블록 rank-math/rich-snippet)는 아무것도 출력하지 않는다(단일 화면·공개 REST content.rendered) — 관리자가 넣은 사용자 정의 스키마(미검토)가 화면에 안 나옴 / 글은 Rank Math 그대로',
	function () {
		// 설치본(Rank Math 1.0.282)에서 찾은 스키마 짧은 코드 전부 — 그 밖의 짧은 코드(rank_math_contact_info·wpseo_*·rank_math_breadcrumb·
		// rank_math_seo_score·rank_math_html_sitemap)는 사이트 설정·브레드크럼·점수·사이트맵을 그린다(글의 사용자 정의 스키마 아님).
		$tags    = array( 'rank_math_rich_snippet', 'rank_math_review_snippet' );
		$snippet = (string) file_get_contents( WP_PLUGIN_DIR . '/seo-by-rank-math/includes/modules/schema/class-snippet-shortcode.php' );
		foreach ( $tags as $tag ) {
			assert_same( true, str_contains( $snippet, "\$this->add_shortcode( '$tag', 'rich_snippet' );" ), "설치본 스키마 짧은 코드 $tag(class-snippet-shortcode.php:47-48)" );
			assert_same( true, shortcode_exists( $tag ), "Rank Math 짧은 코드 등록됨 $tag" );
		}
		assert_same( true, str_contains( $snippet, "do_shortcode( '[rank_math_rich_snippet id=\"' . \$schema['metadata']['shortcode'] . '\"]' )" ), '본문 자동 삽입도 짧은 코드(class-snippet-shortcode.php:381)' );
		$block = (string) file_get_contents( WP_PLUGIN_DIR . '/seo-by-rank-math/includes/modules/schema/blocks/schema/class-block-schema.php' );
		assert_same( true, str_contains( $block, "return do_shortcode( '[rank_math_rich_snippet ' . trim( \$output ) . ']' );" ), '블록 rank-math/rich-snippet 도 짧은 코드(class-block-schema.php:81)' );

		$body = "[rank_math_rich_snippet]\n[rank_math_review_snippet]\n[rank_math_rich_snippet id=\"s-t6fix6\"]";
		$page = kplant_t6_page( array( 'post_content' => $body ), array( 'kplant_data_asof' => '2026-11-01' ) );
		$post = (int) kplant_t6_as(
			'admin',
			static fn() => wp_insert_post(
				array(
					'post_type'    => 'post',
					'post_status'  => 'publish',
					'post_title'   => 'T6 글',
					'post_content' => $body,
				)
			)
		);
		try {
			foreach ( array( $page, $post ) as $id ) {
				$saved = kplant_t6_rest_route_as(
					'admin',
					'/rankmath/v1/updateSchemas',
					array(
						'objectType' => 'post',
						'objectID'   => $id,
						'schemas'    => array(
							'new-1' => array(
								'@type'       => 'Service',
								'name'        => 'UNREVIEWED 서비스',
								'description' => 'UNREVIEWED 설명',
								'serviceType' => 'UNREVIEWED 종류',
								'metadata'    => array(
									'title'          => 'Service',
									'type'           => 'template',
									'shortcode'      => 's-t6fix6',
									'reviewLocation' => 'bottom',
								),
							),
						),
					)
				);
				assert_same( 200, $saved->get_status(), "관리자 updateSchemas $id " . wp_json_encode( $saved->get_data() ) );
			}
			$render = static fn(): array => array(
				'rich'   => do_shortcode( '[rank_math_rich_snippet]' ),
				'review' => do_shortcode( '[rank_math_review_snippet]' ),
				'byId'   => do_shortcode( '[rank_math_rich_snippet id="s-t6fix6"]' ),
				'block'  => WP_Block_Type_Registry::get_instance()->is_registered( 'rank-math/rich-snippet' )
					? render_block(
						array(
							'blockName'    => 'rank-math/rich-snippet',
							'attrs'        => array(),
							'innerBlocks'  => array(),
							'innerHTML'    => '',
							'innerContent' => array(),
						)
					)
					: '',
			);
			assert_same(
				array(
					'rich'   => '',
					'review' => '',
					'byId'   => '',
					'block'  => '',
				),
				kplant_t6_on_screen( $page, $render ),
				'고정 페이지 — 스키마 짧은 코드·블록 출력 없음'
			);
			$other = kplant_t6_on_screen( $post, $render );
			assert_same( true, str_contains( $other['rich'], 'UNREVIEWED 서비스' ), '글 — Rank Math 짧은 코드 그대로(' . substr( wp_strip_all_tags( $other['rich'] ), 0, 120 ) . ')' );

			// 고정 페이지 단일 화면이 아닌 곳에서 그 페이지 본문을 그릴 때(공개 REST /wp/v2/pages content.rendered — 전역 글 = 그 페이지)도 같은 규칙.
			$rendered = static function ( string $route ): string {
				$before = get_current_user_id();
				wp_set_current_user( 0 );
				try {
					$res = rest_do_request( new WP_REST_Request( 'GET', $route ) );
					assert_same( 200, $res->get_status(), "로그인 없는 REST $route" );
					return (string) ( $res->get_data()['content']['rendered'] ?? '' );
				} finally {
					wp_set_current_user( $before );
				}
			};
			assert_same( false, is_singular(), '시험 러너 화면은 단일 화면 아님' );
			$page_html = $rendered( "/wp/v2/pages/$page" );
			assert_same( false, str_contains( $page_html, 'UNREVIEWED' ) || str_contains( $page_html, 'No schema found' ), 'REST 고정 페이지 content.rendered — 스키마 짧은 코드 출력 없음(' . substr( wp_strip_all_tags( $page_html ), 0, 120 ) . ')' );
			assert_same( true, str_contains( $rendered( "/wp/v2/posts/$post" ), 'UNREVIEWED 서비스' ), 'REST 글 content.rendered — Rank Math 그대로' );
			assert_same( 10, has_filter( 'pre_do_shortcode_tag', array( Graph::class, 'dropSchemaShortcode' ) ), '걸러내기 등록(pre_do_shortcode_tag)' );
			assert_same( $tags, Graph::SCHEMA_SHORTCODES, '걸러내는 짧은 코드 = 설치본에서 찾은 스키마 짧은 코드 전부' );
		} finally {
			kplant_t6_cleanup( $page, $post );
		}
	}
);

// ── MedicalWebPage·의료진·용어 사전 ──────────────────────────────────

test(
	'Graph::page() — 기준일·출처가 있는 고정 페이지만 MedicalWebPage(reviewedBy·lastReviewed·citation), 없으면 null',
	function () {
		$director = get_user_by( 'login', 'director1' );
		$medical  = kplant_t6_page(
			array( 'post_title' => '성조숙증' ),
			array(
				'kplant_data_asof'   => '2026-11-01',
				'kplant_reviewed_by' => $director->ID,
				'kplant_reviewed_at' => '2026-11-17',
				'kplant_sources'     => array( array( 'title' => '대한소아내분비학회', 'url' => 'https://www.kspe.or.kr/', 'accessed' => '2026-11-01' ) ),
			)
		);
		$plain    = kplant_t6_page( array(), array( 'kplant_reviewed_by' => $director->ID, 'kplant_reviewed_at' => '2026-11-17' ) );
		$post_id  = kplant_t6_as( 'admin', static fn() => wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'T6 글' ) ) );
		update_post_meta( $post_id, 'kplant_data_asof', '2026-11-01' );
		try {
			$link = get_permalink( $medical );
			assert_same(
				array(
					'@type'        => 'MedicalWebPage',
					'@id'          => $link . '#webpage',
					'url'          => $link,
					'name'         => '성조숙증',
					'lastReviewed' => '2026-11-17',
					'reviewedBy'   => array( '@type' => 'Person', 'name' => $director->display_name ),
					'citation'     => array( array( '@type' => 'CreativeWork', 'name' => '대한소아내분비학회', 'url' => 'https://www.kspe.or.kr/' ) ),
				),
				Graph::page( get_post( $medical ) )
			);
			assert_same( null, Graph::page( get_post( $plain ) ), '의학 정보 없는 페이지(허브 등)' );
			assert_same( null, Graph::page( get_post( $post_id ) ), '글(post)' );
		} finally {
			kplant_t6_cleanup( $medical, $plain, $post_id );
		}
	}
);

test(
	'Graph::physicians() — 게시된 의료진 페이지만 Physician(이름·직함·진료과·학력·sameAs·worksFor), 검토자 이름이 같으면 reviewedBy 는 그 의사를 가리킨다',
	function () {
		$director  = get_user_by( 'login', 'director1' );
		$physician = array(
			'name'             => $director->display_name,
			'jobTitle'         => '대표원장',
			'medicalSpecialty' => 'Pediatric',
			'alumniOf'         => array( '○○대학교 의과대학' ),
			'sameAs'           => array( 'https://example.test/doctor' ),
		);
		$doctor = kplant_t6_page( array( 'post_title' => '의료진 시험' ), array( 'kplant_physician' => $physician ) );
		$draft  = kplant_t6_page( array( 'post_status' => 'draft' ), array( 'kplant_physician' => array( 'name' => '초안 의사' ) ) );
		$page   = kplant_t6_page( array(), array( 'kplant_data_asof' => '2026-11-01', 'kplant_reviewed_by' => $director->ID, 'kplant_reviewed_at' => '2026-11-17' ) );
		try {
			$id    = get_permalink( $doctor ) . '#physician';
			$nodes = Graph::physicians();
			$mine  = array_values( array_filter( $nodes, static fn( array $n ): bool => $n['@id'] === $id ) );
			assert_same(
				array(
					array(
						'@type'            => array( 'Person', 'Physician' ),
						'@id'              => $id,
						'name'             => $director->display_name,
						'url'              => get_permalink( $doctor ),
						'jobTitle'         => '대표원장',
						'medicalSpecialty' => 'Pediatric',
						'alumniOf'         => array( array( '@type' => 'EducationalOrganization', 'name' => '○○대학교 의과대학' ) ),
						'sameAs'           => array( 'https://example.test/doctor' ),
						'worksFor'         => array( '@id' => Graph::clinicId() ),
					),
				),
				$mine
			);
			assert_same( array(), array_values( array_filter( $nodes, static fn( array $n ): bool => '초안 의사' === $n['name'] ) ), '초안 의료진 페이지 제외' );
			assert_same( array( '@id' => $id ), Graph::page( get_post( $page ) )['reviewedBy'], '검토자 = 의료진 노드' );
		} finally {
			kplant_t6_cleanup( $doctor, $draft, $page );
		}
	}
);

test(
	'Graph::glossary() — 용어가 있으면 DefinedTermSet(hasDefinedTerm), 없으면 null',
	function () {
		$id    = kplant_t6_page( array( 'post_title' => '용어 사전' ), array( 'kplant_terms' => array( array( 'term' => '성장판', 'description' => '뼈 끝의 연골 부위.' ) ) ) );
		$empty = kplant_t6_page();
		try {
			$link = get_permalink( $id );
			assert_same(
				array(
					'@type'          => 'DefinedTermSet',
					'@id'            => $link . '#glossary',
					'url'            => $link,
					'name'           => '용어 사전',
					'hasDefinedTerm' => array(
						array(
							'@type'            => 'DefinedTerm',
							'name'             => '성장판',
							'description'      => '뼈 끝의 연골 부위.',
							'inDefinedTermSet' => array( '@id' => $link . '#glossary' ),
						),
					),
				),
				Graph::glossary( get_post( $id ) )
			);
			assert_same( null, Graph::glossary( get_post( $empty ) ) );
		} finally {
			kplant_t6_cleanup( $id, $empty );
		}
	}
);

// ── Rank Math 그래프 합치기(한 @graph, 병원 노드 하나) ─────────────────

test(
	'Rank Math json_ld — 우리 MedicalClinic 이 publisher 자리를 먼저 차지(우선순위 9), Local SEO 등 다른 publisher 는 마지막에 걷어내고 참조를 우리 @id 로',
	function () {
		$director = get_user_by( 'login', 'director1' );
		$page     = kplant_t6_page( array( 'post_title' => '그래프 시험' ), array( 'kplant_data_asof' => '2026-11-01', 'kplant_reviewed_by' => $director->ID, 'kplant_reviewed_at' => '2026-11-17' ) );
		try {
			$seeded = kplant_t6_with( kplant_t6_kst( '2026-11-17 10:00' ), null, static fn() => Graph::seedPublisher( array() ) );
			assert_same( 'MedicalClinic', $seeded['publisher']['@type'], '우선순위 9: publisher = 병원' );

			$link    = get_permalink( $page );
			$foreign = home_url( '/#organization' );
			$data    = array(
				'publisher'   => array( '@type' => array( 'Dentist', 'Organization' ), '@id' => $foreign, 'name' => '다른 값', 'openingHours' => array( 'Mo,Tu 09:00-17:00' ) ),
				'place'       => array( '@type' => 'Place', '@id' => home_url( '/#place' ) ),
				'WebSite'     => array( '@type' => 'WebSite', '@id' => home_url( '/#website' ), 'publisher' => array( '@id' => $foreign ) ),
				'WebPage'     => array( '@type' => array( 'WebPage', 'FAQPage' ), '@id' => $link . '#webpage', 'url' => $link, 'name' => 'SEO 제목' ),
				'richSnippet' => array( '@type' => 'Article', 'publisher' => array( '@id' => $foreign ), 'author' => array( '@id' => $link . '#author' ) ),
			);
			$out     = kplant_t6_with( kplant_t6_kst( '2026-11-17 10:00' ), null, static fn() => Graph::compose( $data, get_post( $page ) ) );

			assert_same( 'MedicalClinic', $out['publisher']['@type'] );
			assert_same( Graph::clinicId(), $out['publisher']['@id'] );
			assert_same( false, isset( $out['place'] ), 'Local SEO Place 제거' );
			assert_same( array( '@id' => Graph::clinicId() ), $out['WebSite']['publisher'] );
			assert_same( array( '@id' => Graph::clinicId() ), $out['richSnippet']['publisher'] );
			assert_same( array( 'MedicalWebPage', 'FAQPage' ), $out['WebPage']['@type'], 'WebPage → MedicalWebPage(FAQ 합침 유지)' );
			assert_same( 'SEO 제목', $out['WebPage']['name'], 'Rank Math 이름 유지' );
			assert_same( '2026-11-17', $out['WebPage']['lastReviewed'] );
			assert_same( array( '@type' => 'Person', 'name' => $director->display_name ), $out['WebPage']['reviewedBy'] );

			// 병원(조직) 노드는 하나뿐.
			$org_types = array( 'Organization', 'LocalBusiness', 'MedicalBusiness', 'MedicalClinic', 'MedicalOrganization', 'Dentist' );
			$orgs      = array_filter( $out, static fn( $n ): bool => is_array( $n ) && array() !== array_intersect( (array) ( $n['@type'] ?? array() ), $org_types ) );
			assert_same( array( 'publisher' ), array_keys( $orgs ) );
			// 다른 publisher @id 가 어디에도 남지 않는다.
			assert_same( false, str_contains( (string) wp_json_encode( $out ), wp_json_encode( $foreign ) ), '옛 @id 참조 없음' );
		} finally {
			kplant_t6_cleanup( $page );
		}
	}
);

test(
	'의학 정보 없는 페이지 — WebPage 그대로, 병원·의료진 노드는 들어간다',
	function () {
		$page = kplant_t6_page();
		try {
			$link = get_permalink( $page );
			$data = array(
				'WebPage' => array( '@type' => 'WebPage', '@id' => $link . '#webpage', 'url' => $link, 'name' => '허브' ),
			);
			$out  = kplant_t6_with( kplant_t6_kst( '2026-11-17 10:00' ), null, static fn() => Graph::compose( Graph::seedPublisher( $data ), get_post( $page ) ) );
			assert_same( 'WebPage', $out['WebPage']['@type'] );
			assert_same( false, isset( $out['WebPage']['reviewedBy'] ) );
			assert_same( 'MedicalClinic', $out['publisher']['@type'] );
		} finally {
			kplant_t6_cleanup( $page );
		}
	}
);

// ── 검토 배지·경로 조회 ───────────────────────────────────────────────

test(
	'검토 배지 문구 — "의학적 검토: {이름} · 기준일 {Y.m.d}", 검토자 없으면 빈 문자열',
	function () {
		$director = get_user_by( 'login', 'director1' );
		$reviewed = kplant_t6_page( array(), array( 'kplant_data_asof' => '2026-11-01', 'kplant_reviewed_by' => $director->ID, 'kplant_reviewed_at' => '2026-11-17' ) );
		$no_asof  = kplant_t6_page( array(), array( 'kplant_reviewed_by' => $director->ID, 'kplant_reviewed_at' => '2026-11-17' ) );
		$none     = kplant_t6_page( array(), array( 'kplant_data_asof' => '2026-11-01' ) );
		try {
			assert_same( '의학적 검토: ' . $director->display_name . ' · 기준일 2026.11.01', PageMeta::badgeText( $reviewed ) );
			assert_same( '의학적 검토: ' . $director->display_name, PageMeta::badgeText( $no_asof ) );
			assert_same( '', PageMeta::badgeText( $none ) );
			$html = render_block( array( 'blockName' => 'kplant/review-badge', 'attrs' => array(), 'innerBlocks' => array(), 'innerHTML' => '', 'innerContent' => array() ) );
			assert_same( '', $html, '글 맥락 없으면 빈 출력' );
		} finally {
			kplant_t6_cleanup( $reviewed, $no_asof, $none );
		}
	}
);

test(
	'PageMeta::byPath() — 부모/자식 경로, 모든 상태(초안 포함), 수정안·휴지통 제외, 없으면 null',
	function () {
		$suffix = strtolower( wp_generate_password( 6, false ) );
		$parent = kplant_t6_page( array( 'post_name' => "t6hub$suffix", 'post_status' => 'publish' ) );
		$child  = kplant_t6_page( array( 'post_name' => "t6child$suffix", 'post_status' => 'draft', 'post_parent' => $parent ) );
		$trash  = kplant_t6_page( array( 'post_name' => "t6trash$suffix", 'post_status' => 'draft', 'post_parent' => $parent ) );
		$rev    = kplant_t6_page( array( 'post_name' => "t6hub$suffix", 'post_status' => 'draft', 'post_mime_type' => 'draft-revision' ) );
		// 휴지통: wp_trash_post 는 slug 에 __trashed 를 붙이고, 처음부터 trash 로 넣으면 Rank Math 즉시 색인 모듈이 경고를 낸다
		// (class-instant-indexing.php:303) → slug 는 그대로 두고 상태만 DB 에서 바꿔 "상태로 거르는지"를 본다.
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'trash' ), array( 'ID' => $trash ) );
		clean_post_cache( $trash );
		try {
			assert_same( $child, PageMeta::byPath( "t6hub$suffix/t6child$suffix" )?->ID, '자식 초안' );
			assert_same( $child, PageMeta::byPath( "/t6hub$suffix/t6child$suffix/" )?->ID, '앞뒤 / 무시' );
			assert_same( $parent, PageMeta::byPath( "t6hub$suffix" )?->ID, '수정안이 아니라 원본' );
			assert_same( null, PageMeta::byPath( "t6hub$suffix/t6trash$suffix" ), '휴지통' );
			assert_same( null, PageMeta::byPath( "t6child$suffix" ), '부모 없이 자식 slug 만' );
			assert_same( null, PageMeta::byPath( "t6hub$suffix/없는-페이지" ) );
			assert_same( null, PageMeta::byPath( '' ) );
		} finally {
			kplant_t6_cleanup( $child, $trash, $rev, $parent );
		}
	}
);

// ── 승인 지문 · 의존성 해석기 하나 · 작성자 파생 값 = 병원(Task 6 수정 7 — Codex 재확인 3 의 8건) ─────────────────────
// 원칙: 원장 검토 기록(배지·JSON-LD reviewedBy/lastReviewed)은 원장이 승인한 내용에만 붙는다. 직원 변경은 원장 승인 없이 공개되지 않는다.
// 결정 1 승인 지문: 원장이 승인(즉시·예약·수정안 반영)할 때 해석된 공개 원천(본문·동기화 패턴 재귀·각주·첨부·대표 이미지·검토 대상 메타·
//    Rank Math 변수 펼친 값)의 지문을 남기고, 출력(배지·JSON-LD·편집 패널 REST) 때 다시 계산해 다르면 검토 기록을 내보내지 않고 그 자리에서
//    0·''(예약 페이지 검토 대기·예약 승인 수정안 승인 취소) — 이벤트 규칙(수정 2~6)과 겹으로.
// 결정 2 의존성 해석기 하나(page → core/block 재귀·순환 → 첨부·대표 이미지): 직원·봇 첨부 차단·관리자 변경 lapse·지문이 같은 결과를 쓴다.
//    C1 패턴 안 첨부, C2 "ref": 공백, C4 평문 ids= 는 의존성 아님, A 첨부 삭제, B 같은 첨부 파일 교체. C3 대표 이미지 = 검토 대상 메타.
// 결정 3 고정 페이지 작성자 파생 값 = 병원: D Rank Math 작성자 변수, C oEmbed author_name·author_url.

function kplant_t7_name( string $label ): string {
	return 't6fix7-' . $label . '-' . strtolower( wp_generate_password( 6, false, false ) );
}

/** 검토 표시(배지·MedicalWebPage reviewedBy·lastReviewed)와 검토 기록이 원장·$at 그대로인가(출력 먼저 — 출력 때 지문을 확인한다). */
function kplant_t7_assert_review_shown( int $id, string $at, string $label ): void {
	$director = get_user_by( 'login', 'director1' );
	$badge    = PageMeta::badgeText( $id );
	assert_same( true, str_starts_with( $badge, '의학적 검토: ' . $director->display_name ), "$label · 검토 배지 '$badge'" );
	$graph = Graph::page( get_post( $id ) );
	assert_same( array( '@type' => 'Person', 'name' => $director->display_name ), $graph['reviewedBy'] ?? null, "$label · MedicalWebPage reviewedBy" );
	assert_same( $at, $graph['lastReviewed'] ?? null, "$label · MedicalWebPage lastReviewed" );
	assert_same( array( $director->ID, $at ), kplant_t6_review( $id ), "$label · 검토 기록" );
}

/** 지문 단독: 검토 기록은 아직 남아 있지만(이벤트가 못 잡음) 출력(편집 패널 REST·배지·JSON-LD)에는 없고, 출력 뒤 그 자리에서 0·''. */
function kplant_t7_assert_lapses_on_output( int $id, string $label ): void {
	$director = get_user_by( 'login', 'director1' );
	assert_same( $director->ID, kplant_t6_review( $id )[0], "$label · 출력 전 — 이벤트가 못 잡아 검토 기록이 남아 있다(지문 단독 조건)" );
	$rest = kplant_t6_rest_req_as( 'admin', 'GET', "/wp/v2/pages/$id", array( 'context' => 'edit' ) );
	assert_same( 200, $rest->get_status(), "$label · 편집 패널 REST" );
	$data = $rest->get_data();
	assert_same(
		array( 0, '', 0, '' ),
		array( $data['meta']['kplant_reviewed_by'] ?? null, $data['meta']['kplant_reviewed_at'] ?? null, $data['kplant_review']['by'] ?? null, $data['kplant_review']['at'] ?? null ),
		"$label · 편집 패널 REST 검토 없음"
	);
	kplant_t6_assert_no_review_shown( $id, "$label · 출력 뒤" );
}

/**
 * $events(훅 → PageMeta 메서드 이름 목록)의 이벤트 규칙 콜백을 떼고 $fn 을 실행한 뒤 되돌린다 — 지문 단독 시험(결정 1: 이벤트가 놓친 경로를 지문이 잡는다).
 *
 * @param array<string, string[]> $events
 */
function kplant_t7_without_events( array $events, callable $fn ): mixed {
	global $wp_filter;
	$removed = array();
	foreach ( $events as $hook => $methods ) {
		$callbacks = isset( $wp_filter[ $hook ] ) ? $wp_filter[ $hook ]->callbacks : array();
		$before    = count( $removed );
		foreach ( $callbacks as $priority => $list ) {
			foreach ( $list as $cb ) {
				if ( is_array( $cb['function'] ) && PageMeta::class === $cb['function'][0] && in_array( $cb['function'][1], $methods, true ) ) {
					remove_filter( $hook, $cb['function'], $priority );
					$removed[] = array( $hook, $cb['function'], $priority, $cb['accepted_args'] );
				}
			}
		}
		assert_same( true, count( $removed ) > $before, "이벤트 훅 $hook 을 뗐다" );
	}
	try {
		return $fn();
	} finally {
		foreach ( $removed as list( $hook, $function, $priority, $args ) ) {
			add_filter( $hook, $function, $priority, $args );
		}
	}
}

/** 실제 PNG 파일(폭×높이)을 올린 첨부(대체 글 = 원장 확인 값) — 크기 메타는 워드프레스가 만든다(wp_generate_attachment_metadata). */
function kplant_t7_image( string $login, string $name, int $w = 40, int $h = 20 ): int {
	require_once ABSPATH . 'wp-admin/includes/image.php';
	$uploads = wp_upload_dir( '2026/11' );
	$file    = trailingslashit( $uploads['path'] ) . $name . '.png';
	$img     = imagecreatetruecolor( $w, $h );
	imagefilledrectangle( $img, 0, 0, $w - 1, intdiv( $h, 2 ), imagecolorallocate( $img, 21, 59, 122 ) );
	imagepng( $img, $file );
	imagedestroy( $img );
	return kplant_t6_as(
		$login,
		static function () use ( $file, $name ): int {
			$id = wp_insert_attachment(
				array(
					'post_mime_type' => 'image/png',
					'post_title'     => $name,
					'post_status'    => 'inherit',
				),
				$file,
				0,
				true
			);
			if ( is_wp_error( $id ) ) {
				throw new Kplant_Assertion_Failed( '첨부 생성 실패: ' . $id->get_error_message() );
			}
			wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $file ) );
			update_post_meta( $id, '_wp_attachment_image_alt', '원장 확인 대체 글' );
			return (int) $id;
		}
	);
}

/** 관리 화면 이미지 편집기 저장(wp_ajax_image_editor → wp_save_image 와 같은 요청 값) — $login 이 11-20 에. */
function kplant_t7_edit_image( string $login, int $id, array $request ): object {
	require_once ABSPATH . 'wp-admin/includes/image-edit.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';
	$saved    = $_REQUEST; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 시험: 편집기 요청 값을 흉내 낸다.
	$_REQUEST = wp_slash( $request + array( 'postid' => (string) $id ) );
	try {
		return kplant_t6_run_as( $login, '2026-11-20', static fn() => wp_save_image( $id ) );
	} finally {
		$_REQUEST = $saved;
	}
}

/** Rank Math 변수 치환(Helper::replace_vars — 공개 화면 제목·설명·OG·JSON-LD 가 쓰는 함수). 치환 캐시(템플릿 문자열 기준)를 피하려고 매번 다른 꼬리표. */
function kplant_t7_rank_math( string $template, int $id ): string {
	rank_math()->variables->setup(); // 공개 화면은 'wp' 단계(우선순위 25)에서 준비한다(replace-variables/class-manager.php:59-61). 두 번째부터는 스스로 건너뛴다(should_we_setup).
	$tag = ' ~' . strtolower( wp_generate_password( 10, false, false ) );
	$out = \RankMath\Helper::replace_vars( $template . $tag, get_post( $id ) );
	return str_ends_with( $out, $tag ) ? substr( $out, 0, -strlen( $tag ) ) : $out;
}

/** 예약 시각을 지난 시각으로 당기고 로그인 없이 wp-cron 훅 publish_future_post 를 그대로 부른다(check_and_publish_future_post 는 그 처리 함수). */
function kplant_t7_cron_hook( int $id, DateTimeImmutable $now ): void {
	global $wpdb;
	$past = gmdate( 'Y-m-d H:i:s', time() - MINUTE_IN_SECONDS );
	$wpdb->update( $wpdb->posts, array( 'post_date_gmt' => $past, 'post_date' => get_date_from_gmt( $past ) ), array( 'ID' => $id ) );
	clean_post_cache( $id );
	$before = get_current_user_id();
	wp_set_current_user( 0 );
	try {
		kplant_t6_with( $now, null, static fn() => do_action( 'publish_future_post', $id ) );
	} finally {
		wp_set_current_user( $before );
		wp_clear_scheduled_hook( 'publish_future_post', array( $id ) );
	}
}

test(
	'수정 7 C1 — 직원·봇(staff1·seedbot)은 원장 승인 페이지가 동기화 패턴 안(중첩 포함)에서 쓰는 첨부(FAQ 질문 이미지 imageID — 수정 9 전 gallery 짧은 코드 · 이미지 블록)를 고치거나 지울 수 없다: 권한 거짓(이미지 편집 포함), REST 대체 글·캡션 403·지우기 403, 값 그대로 / 쓰이지 않는 첨부는 올린 직원이 고친다 · 페이지 검토 표시 그대로',
	function () {
		$gallery = kplant_t6_attachment( 'staff1', kplant_t7_name( 'c1g' ) );
		$image   = kplant_t6_attachment( 'staff1', kplant_t7_name( 'c1i' ) );
		$unused  = kplant_t6_attachment( 'staff1', kplant_t7_name( 'c1u' ) );
		$outer_g = kplant_t6_pattern( kplant_t8_attachment_use( $gallery ), 'director1' );
		$inner   = kplant_t6_pattern( '<!-- wp:image {"id":' . $image . '} --><figure class="wp-block-image"><img src="x.png" alt="원장 확인 대체 글" class="wp-image-' . $image . '"/></figure><!-- /wp:image -->', 'director1' );
		$outer_i = kplant_t6_pattern( kplant_t6_pattern_ref( $inner ), 'director1' );
		$page    = kplant_t6_reviewed_page_with( kplant_t6_pattern_ref( $outer_g ) . "\n\n" . kplant_t6_pattern_ref( $outer_i ) );
		try {
			foreach ( array( 'staff1', 'seedbot' ) as $login ) {
				foreach ( array( 'FAQ 이미지 패턴' => $gallery, '중첩 패턴 이미지 블록' => $image ) as $name => $id ) {
					assert_same( false, kplant_t6_as( $login, static fn() => current_user_can( 'edit_post', $id ) ), "$login · $name · 고치기(이미지 편집 포함) 권한" );
					assert_same( false, kplant_t6_as( $login, static fn() => current_user_can( 'delete_post', $id ) ), "$login · $name · 지우기 권한" );
					$r = kplant_t6_rest_req_as( $login, 'POST', "/wp/v2/media/$id", array( 'alt_text' => "UNREVIEWED $login", 'caption' => "UNREVIEWED caption $login" ) );
					assert_same( 403, $r->get_status(), "$login · $name · REST 대체 글·캡션" );
					assert_same( 403, kplant_t6_rest_req_as( $login, 'DELETE', "/wp/v2/media/$id", array( 'force' => true ) )->get_status(), "$login · $name · REST 지우기" );
					clean_post_cache( $id );
					assert_same( array( '원장 확인 대체 글', '' ), array( get_post_meta( $id, '_wp_attachment_image_alt', true ), get_post( $id )->post_excerpt ), "$login · $name · 대체 글·캡션 그대로" );
				}
			}
			$ok = kplant_t6_rest_req_as( 'staff1', 'POST', "/wp/v2/media/$unused", array( 'alt_text' => '직원 대체 글' ) );
			assert_same( 200, $ok->get_status(), '쓰이지 않는 첨부 — 올린 직원이 고침' );
			kplant_t7_assert_review_shown( $page, '2026-11-17', '페이지 검토 그대로' );
		} finally {
			kplant_t6_cleanup( $page, $outer_g, $outer_i, $inner, $gallery, $image, $unused );
		}
	}
);

test(
	'수정 7 C1 — 관리자·로그인 없는 코드가 동기화 패턴 안(중첩 포함)에서 쓰이는 첨부의 대체 글·캡션을 바꾸면 그 패턴을 쓰는 페이지 검토 0·빈 값(배지·reviewedBy 없음), 게시 그대로 / 그 첨부를 안 쓰는 페이지(wp-image-{id}0)는 유지',
	function () {
		$director = get_user_by( 'login', 'director1' );
		$changes  = array(
			'관리자 REST 대체 글·캡션 · FAQ 이미지 패턴' => array( 'admin', 'faq', static fn( int $a ) => kplant_t6_rest_req_as( 'admin', 'POST', "/wp/v2/media/$a", array( 'alt_text' => 'UNREVIEWED alt', 'caption' => 'UNREVIEWED caption' ) ) ),
			'관리자 캡션 · 중첩 패턴 이미지 블록'     => array( 'admin', 'image', static fn( int $a ) => wp_update_post( array( 'ID' => $a, 'post_excerpt' => 'UNREVIEWED caption' ), true ) ),
			'로그인 없는 코드 대체 글 · FAQ 이미지 패턴' => array( '', 'faq', static fn( int $a ) => update_post_meta( $a, '_wp_attachment_image_alt', 'UNREVIEWED code alt' ) ),
		);
		foreach ( $changes as $label => list( $login, $where, $change ) ) {
			$att = kplant_t6_attachment( 'admin', kplant_t7_name( 'c1a' ) );
			if ( 'faq' === $where ) {
				$block = kplant_t6_pattern( kplant_t8_attachment_use( $att ), 'director1' );
				$outer = kplant_t6_pattern( KPLANT_T6_PATTERN_BODY, 'director1' );
				$ref   = $block;
			} else {
				$block = kplant_t6_pattern( '<!-- wp:image {"id":' . $att . '} --><figure class="wp-block-image"><img src="x.png" class="wp-image-' . $att . '"/></figure><!-- /wp:image -->', 'director1' );
				$outer = kplant_t6_pattern( kplant_t6_pattern_ref( $block ), 'director1' );
				$ref   = $outer;
			}
			$page  = kplant_t6_reviewed_page_with( kplant_t6_pattern_ref( $ref ) );
			$other = kplant_t6_reviewed_page_with( '<img class="wp-image-' . $att . '0" src="y.png">' );
			try {
				$result = kplant_t6_run_as( $login, '2026-11-20', static fn() => $change( $att ) );
				assert_same( true, ! is_wp_error( $result ) && false !== $result && null !== $result, "$label · 변경 성공" );
				if ( $result instanceof WP_REST_Response ) {
					assert_same( 200, $result->get_status(), "$label · REST 200 " . wp_json_encode( $result->get_data() ) );
				}
				kplant_t6_assert_no_review_shown( $page, "$label · 패턴 안 첨부를 쓰는 페이지" );
				assert_same( 'publish', get_post_status( $page ), "$label · 게시 그대로" );
				assert_same( array( $director->ID, '2026-11-17' ), kplant_t6_review( $other ), "$label · 안 쓰는 페이지 유지" );
			} finally {
				kplant_t6_cleanup( $page, $other, $outer, $block, $att );
			}
		}
	}
);

test(
	'수정 7 결정 2 → 수정 9 결정 1 — ids 없는 [gallery](동기화 패턴 안이어도 그려지는 페이지에 붙은 첨부를 그때그때 조회 — gallery_shortcode 기본값)는 등록된 짧은 코드라 검토 불가: 심어 둔 승인도 출력에서 0·빈 값, 원장이 다시 저장해도 기록 없음 / 그 첨부는 여전히 의존성 — 직원은 못 고친다(403)',
	function () {
		$director = get_user_by( 'login', 'director1' );
		$att      = kplant_t6_attachment( 'staff1', kplant_t7_name( 'child' ) );
		$block    = kplant_t6_pattern( '<!-- wp:shortcode -->[gallery]<!-- /wp:shortcode -->', 'director1' );
		$page     = kplant_t6_page( array( 'post_content' => kplant_t6_pattern_ref( $block ) ), kplant_t6_medical_meta() );
		try {
			kplant_t6_as(
				'admin',
				static function () use ( $att, $page, $director ): void {
					wp_update_post( array( 'ID' => $att, 'post_parent' => $page ), true ); // 페이지에 붙인 첨부(원장 승인 전).
					update_post_meta( $page, 'kplant_reviewed_by', $director->ID );
					update_post_meta( $page, 'kplant_reviewed_at', '2026-11-17' );
					PageMeta::seal( $page );
				}
			);
			\Kplant\Core\Sources::flush();
			$deps = \Kplant\Core\Sources::of( get_post( $page ) );
			assert_same( true, in_array( 'shortcode:gallery', $deps['unresolved'], true ), '패턴 안 [gallery] — 검토 불가 사유 shortcode:gallery' );
			assert_same( true, in_array( $att, $deps['attachments'], true ), '페이지에 붙은 첨부는 그대로 의존성(post_parent — gallery_shortcode 와 같은 조회)' );
			assert_same( 403, kplant_t6_rest_req_as( 'staff1', 'POST', "/wp/v2/media/$att", array( 'caption' => 'UNREVIEWED caption' ) )->get_status(), '직원 · 페이지에 붙은 gallery 첨부 캡션' );
			kplant_t7_assert_lapses_on_output( $page, '심어 둔 승인 — 검토 불가 페이지' );
			kplant_t6_run_as( 'director1', '2026-11-20', static fn() => wp_update_post( array( 'ID' => $page, 'post_title' => kplant_t7_name( 'resave' ) ), true ) );
			kplant_t6_assert_no_review_shown( $page, '원장이 다시 저장해도 기록 없음' );
		} finally {
			kplant_t6_cleanup( $page, $block, $att );
		}
	}
);

test(
	'수정 7 C2 — 패턴 참조의 JSON 공백("ref": id · { "ref" : id })·순환 참조(a → b → a)도 같은 규칙: 관리자가 패턴을 바꾸면 그 페이지 0·빈 값 / 다른 패턴("ref": {id}0) 페이지는 유지 · 순환에서 멈춘다',
	function () {
		$director = get_user_by( 'login', 'director1' );
		$block    = kplant_t6_pattern( KPLANT_T6_PATTERN_BODY );
		$cycle_a  = kplant_t6_pattern( KPLANT_T6_PATTERN_BODY );
		$cycle_b  = kplant_t6_pattern( '<!-- wp:block {"ref": ' . $cycle_a . '} /-->' );
		kplant_t6_as( 'admin', static fn() => wp_update_post( array( 'ID' => $cycle_a, 'post_content' => '<!-- wp:block { "ref" : ' . $cycle_b . ' } /-->' . KPLANT_T6_PATTERN_BODY ), true ) );
		$spaced = kplant_t6_reviewed_page_with( '<!-- wp:block {"ref": ' . $block . '} /-->' );
		$padded = kplant_t6_reviewed_page_with( '<!-- wp:block { "ref" : ' . $block . ' } /-->' );
		$looped = kplant_t6_reviewed_page_with( '<!-- wp:block {"ref": ' . $cycle_a . '} /-->' );
		$other  = kplant_t6_reviewed_page_with( '<!-- wp:block {"ref": ' . $block . '0} /-->' );
		try {
			assert_same( '<!-- wp:block {"ref": ' . $block . '} /-->', get_post( $spaced )->post_content, '저장된 본문에 공백 그대로' );
			$r = kplant_t6_with( kplant_t6_kst( '2026-11-20 10:00' ), null, static fn() => kplant_t6_rest_req_as( 'admin', 'POST', "/wp/v2/blocks/$block", array( 'content' => '관리자가 고친 패턴' ) ) );
			assert_same( 200, $r->get_status(), '관리자 패턴 변경' );
			kplant_t6_assert_no_review_shown( $spaced, '"ref": 공백' );
			kplant_t6_assert_no_review_shown( $padded, '{ "ref" : } 공백' );
			assert_same( array( $director->ID, '2026-11-17' ), kplant_t6_review( $other ), '다른 패턴("ref": {id}0) 유지' );
			kplant_t6_run_as( 'admin', '2026-11-20', static fn() => wp_update_post( array( 'ID' => $cycle_b, 'post_content' => '<!-- wp:block {"ref": ' . $cycle_a . '} /-->관리자 순환' ), true ) );
			kplant_t6_assert_no_review_shown( $looped, '순환 참조(a → b → a)의 b 변경' );
		} finally {
			kplant_t6_cleanup( $spaced, $padded, $looped, $other, $block, $cycle_a, $cycle_b );
		}
	}
);

test(
	'수정 7 C3 — 대표 이미지(_thumbnail_id)는 검토 대상: 관리자 REST featured_media·로그인 없는 코드 set_post_thumbnail·관리자 delete_post_thumbnail → 0·빈 값(게시 그대로) / 같은 값 재저장 유지 · 원장 변경은 원장·오늘 / 원장 예약 페이지 → 검토 대기 · 원장 예약 승인 수정안 → 예약 승인 취소 / 수정안 반영 때 수정안 값(수정안에 없으면 게시본에서 지움)',
	function () {
		$director = get_user_by( 'login', 'director1' );
		$a1       = kplant_t6_attachment( 'admin', kplant_t7_name( 'c3a' ) );
		$a2       = kplant_t6_attachment( 'admin', kplant_t7_name( 'c3b' ) );
		$with     = static fn(): int => kplant_t6_page( array( 'post_content' => '원장 본문' ), kplant_t6_medical_meta() + array( '_thumbnail_id' => $a1, 'kplant_reviewed_by' => $director->ID, 'kplant_reviewed_at' => '2026-11-17' ) );
		$rest     = $with();
		$code     = $with();
		$removed  = $with();
		$same     = $with();
		$by_dir   = $with();
		$applied  = $with();
		$held     = kplant_t6_schedule( 'director1', kplant_t6_kst( '2026-11-18 10:00' ), array( 'kplant_data_asof' => '2026-11-01', '_thumbnail_id' => $a1 ) );
		list( $published, $revision ) = kplant_t6_scheduled_revision( kplant_t6_kst( '2026-11-19 10:00' ) );
		$sub      = kplant_t6_submitted_revision( $applied, '수정 7 직원 본문(대표 이미지 뺌)' );
		try {
			assert_same( (string) $a1, (string) get_post_meta( $sub, '_thumbnail_id', true ), '수정안은 게시본 대표 이미지를 복사해 가진다' );
			$r = kplant_t6_with( kplant_t6_kst( '2026-11-20 10:00' ), null, static fn() => kplant_t6_rest_as( 'admin', $rest, array( 'featured_media' => $a2 ) ) );
			assert_same( array( 200, $a2 ), array( $r->get_status(), (int) ( $r->get_data()['featured_media'] ?? 0 ) ), '관리자 REST featured_media ' . wp_json_encode( $r->get_data()['message'] ?? '' ) );
			kplant_t6_assert_no_review_shown( $rest, '관리자 REST featured_media' );
			assert_same( 'publish', get_post_status( $rest ), '게시 그대로' );
			kplant_t6_run_as( '', '2026-11-20', static fn() => set_post_thumbnail( $code, $a2 ) );
			kplant_t6_assert_no_review_shown( $code, '로그인 없는 코드 set_post_thumbnail' );
			kplant_t6_run_as( 'admin', '2026-11-20', static fn() => delete_post_thumbnail( $removed ) );
			kplant_t6_assert_no_review_shown( $removed, '관리자 delete_post_thumbnail' );

			$s = kplant_t6_with( kplant_t6_kst( '2026-11-20 10:00' ), null, static fn() => kplant_t6_rest_as( 'admin', $same, array( 'featured_media' => $a1 ) ) );
			assert_same( 200, $s->get_status(), '같은 값 REST' );
			kplant_t6_run_as( 'admin', '2026-11-20', static fn() => set_post_thumbnail( $same, $a1 ) );
			kplant_t7_assert_review_shown( $same, '2026-11-17', '같은 값 재저장 — 유지' );
			$d = kplant_t6_with( kplant_t6_kst( '2026-11-21 10:00' ), null, static fn() => kplant_t6_rest_as( 'director1', $by_dir, array( 'featured_media' => $a2 ) ) );
			assert_same( 200, $d->get_status(), '원장 REST featured_media' );
			kplant_t7_assert_review_shown( $by_dir, '2026-11-21', '원장 변경 — 원장·오늘' );

			assert_same( true, null !== kplant_t6_pending( $held ), '예약 승인' );
			kplant_t6_run_as( 'admin', '2026-11-20', static fn() => set_post_thumbnail( $held, $a2 ) );
			clean_post_cache( $held );
			assert_same( array( 'pending', null ), array( get_post_status( $held ), kplant_t6_pending( $held ) ), '원장 예약 페이지 대표 이미지 변경 → 검토 대기·승인 삭제' );
			kplant_t6_run_as( 'admin', '2026-11-20', static fn() => update_post_meta( $revision, '_thumbnail_id', $a2 ) );
			$state = kplant_t6_rev_state( $revision );
			assert_same( array( 'pending-revision', false, null, array( 0, '' ) ), array( $state['mime'], $state['scheduled'], $state['approved_by'], $state['review'] ), '원장 예약 승인 수정안 대표 이미지 변경 → 예약 승인 취소' );

			delete_metadata( 'post', $sub, '_thumbnail_id' ); // 직원이 수정안에서 대표 이미지를 뺐다(제출 전 수정안 — 검토 규칙 밖).
			kplant_t6_rvy_approve( 'director1', $sub, kplant_t6_kst( '2026-11-19 10:00' ) );
			clean_post_cache( $applied );
			assert_same( '수정 7 직원 본문(대표 이미지 뺌)', get_post( $applied )->post_content, '원장 바로 승인 — 반영' );
			assert_same( false, metadata_exists( 'post', $applied, '_thumbnail_id' ), '반영 때 수정안에 없는 대표 이미지는 게시본에서 지운다(승인 내용 = 대표 이미지 없음)' );
			kplant_t7_assert_review_shown( $applied, '2026-11-19', '공개 내용 = 승인 내용 → 원장·승인일' );
		} finally {
			kplant_t6_rev_cleanup( $published, $revision );
			kplant_t6_cleanup( $sub, $rest, $code, $removed, $same, $by_dir, $held, $applied, $a1, $a2 );
		}
	}
);

test(
	'수정 7 C4 — 일반 문장의 ids=숫자·include=숫자·이스케이프한 짧은 코드([[gallery ids=…]], 글자 그대로 출력)는 첨부 사용이 아니다: 올린 직원이 그 첨부를 고친다(200) · 관리자가 고쳐도 그 페이지 검토 유지',
	function () {
		$att  = kplant_t6_attachment( 'staff1', kplant_t7_name( 'c4' ) );
		$page = kplant_t6_reviewed_page_with(
			'<!-- wp:paragraph --><p>Example text ids=' . $att . ' and include=' . $att . '</p><!-- /wp:paragraph -->'
			. "\n" . '<!-- wp:paragraph --><p>짧은 코드 예시: [[gallery ids="' . $att . '"]]</p><!-- /wp:paragraph -->'
		);
		try {
			$r = kplant_t6_rest_req_as( 'staff1', 'POST', "/wp/v2/media/$att", array( 'alt_text' => '직원이 고친 대체 글' ) );
			assert_same( 200, $r->get_status(), '직원 · 쓰이지 않는 첨부 대체 글 ' . wp_json_encode( $r->get_data()['message'] ?? '' ) );
			$a = kplant_t6_with( kplant_t6_kst( '2026-11-20 10:00' ), null, static fn() => kplant_t6_rest_req_as( 'admin', 'POST', "/wp/v2/media/$att", array( 'alt_text' => '관리자가 고친 대체 글' ) ) );
			assert_same( 200, $a->get_status(), '관리자 대체 글' );
			kplant_t7_assert_review_shown( $page, '2026-11-17', '평문 ids= 페이지 — 유지' );
		} finally {
			kplant_t6_cleanup( $page, $att );
		}
	}
);

test(
	'수정 7 A — 관리자가 승인 페이지가 쓰는 첨부를 영구 삭제(wp_delete_attachment·REST DELETE)하면 그 첨부를 쓰던 페이지(대표 이미지·본문·패턴 안) 0·빈 값, 게시 그대로 / 안 쓰는 페이지 유지 / 원장이 지우면 유지(검토 표시 그대로)',
	function () {
		$director = get_user_by( 'login', 'director1' );
		$changes  = array(
			'관리자 wp_delete_attachment' => array( 'admin', static fn( int $a ) => wp_delete_attachment( $a, true ) ),
			'관리자 REST DELETE'          => array( 'admin', static fn( int $a ) => kplant_t6_rest_req_as( 'admin', 'DELETE', "/wp/v2/media/$a", array( 'force' => true ) ) ),
		);
		foreach ( $changes as $label => list( $login, $change ) ) {
			$att      = kplant_t6_attachment( 'admin', kplant_t7_name( 'a' ) );
			$block    = kplant_t6_pattern( kplant_t8_attachment_use( $att ), 'director1' );
			$featured = kplant_t6_page( array( 'post_content' => '원장 본문' ), kplant_t6_medical_meta() + array( '_thumbnail_id' => $att, 'kplant_reviewed_by' => $director->ID, 'kplant_reviewed_at' => '2026-11-17' ) );
			$inline   = kplant_t6_reviewed_page_with( '<img class="wp-image-' . $att . '" src="x.png">' );
			$in_block = kplant_t6_reviewed_page_with( kplant_t6_pattern_ref( $block ) );
			$other    = kplant_t6_reviewed_page_with( '<img class="wp-image-' . $att . '0" src="y.png">' );
			try {
				$result = kplant_t6_run_as( $login, '2026-11-20', static fn() => $change( $att ) );
				assert_same( true, ! is_wp_error( $result ) && false !== $result && null !== $result, "$label · 삭제 성공" );
				if ( $result instanceof WP_REST_Response ) {
					assert_same( 200, $result->get_status(), "$label · REST 200" );
				}
				assert_same( null, get_post( $att ), "$label · 첨부 없음" );
				kplant_t6_assert_no_review_shown( $featured, "$label · 대표 이미지로 쓰던 페이지" );
				kplant_t6_assert_no_review_shown( $inline, "$label · 본문에 쓰던 페이지" );
				kplant_t6_assert_no_review_shown( $in_block, "$label · 패턴 안에서 쓰던 페이지" );
				assert_same( 'publish', get_post_status( $featured ), "$label · 게시 그대로" );
				assert_same( array( $director->ID, '2026-11-17' ), kplant_t6_review( $other ), "$label · 안 쓰는 페이지 유지" );
			} finally {
				kplant_t6_cleanup( $featured, $inline, $in_block, $other, $block, $att );
			}
		}
		$att  = kplant_t6_attachment( 'admin', kplant_t7_name( 'a-dir' ) );
		$page = kplant_t6_page( array( 'post_content' => '<img class="wp-image-' . $att . '" src="x.png">' ), kplant_t6_medical_meta() + array( '_thumbnail_id' => $att, 'kplant_reviewed_by' => $director->ID, 'kplant_reviewed_at' => '2026-11-17' ) );
		try {
			kplant_t6_run_as( 'director1', '2026-11-20', static fn() => wp_delete_attachment( $att, true ) );
			assert_same( null, get_post( $att ), '원장 삭제' );
			kplant_t7_assert_review_shown( $page, '2026-11-17', '원장 삭제 — 유지' );
		} finally {
			kplant_t6_cleanup( $page, $att );
		}
	}
);

test(
	'수정 7 B — 관리자가 승인 페이지가 쓰는 첨부의 파일 자체를 바꾸면(이미지 편집기 회전 wp_save_image · 원본 복원 wp_restore_image — _wp_attached_file·_wp_attachment_metadata) 그 첨부를 쓰는 페이지(블록 id·바뀌기 전 파일 주소만 쓰는 페이지 포함) 0·빈 값 / 같은 파일·크기의 메타 재저장(파일 크기 등 의미 없는 값만 다름)·안 쓰는 첨부 편집은 유지 / 직원·봇은 그 첨부 편집(이미지 편집기) 권한 없음',
	function () {
		$img      = kplant_t7_image( 'admin', kplant_t7_name( 'b' ) );
		$same_img = kplant_t7_image( 'admin', kplant_t7_name( 'bs' ) );
		$free_img = kplant_t7_image( 'admin', kplant_t7_name( 'bf' ) );
		$url      = wp_get_attachment_url( $img );
		$by_id    = kplant_t6_reviewed_page_with( '<!-- wp:image {"id":' . $img . '} --><figure class="wp-block-image"><img src="' . $url . '" class="wp-image-' . $img . '"/></figure><!-- /wp:image -->' );
		$by_url   = kplant_t6_reviewed_page_with( '<p><img src="' . $url . '" alt=""></p>' );
		$same     = kplant_t6_reviewed_page_with( '<img class="wp-image-' . $same_img . '" src="' . wp_get_attachment_url( $same_img ) . '">' );
		$restored = 0;
		try {
			$meta0 = wp_get_attachment_metadata( $img );
			assert_same( array( 40, 20 ), array( $meta0['width'] ?? 0, $meta0['height'] ?? 0 ), '시작 — 40×20' );
			foreach ( array( 'staff1', 'seedbot' ) as $login ) {
				assert_same( false, kplant_t6_as( $login, static fn() => current_user_can( 'edit_post', $img ) ), "$login · 이미지 편집(edit_post) 권한" );
			}
			$saved = kplant_t7_edit_image( 'admin', $img, array( 'history' => '[{"r":90}]', 'target' => 'all', 'do' => 'save', 'context' => 'edit-attachment' ) );
			assert_same( true, empty( $saved->error ), '관리자 회전 저장 ' . wp_json_encode( $saved ) );
			$meta1 = wp_get_attachment_metadata( $img );
			assert_same( array( 20, 40 ), array( $meta1['width'] ?? 0, $meta1['height'] ?? 0 ), '회전 — 20×40(같은 첨부 ID)' );
			assert_same( true, wp_get_attachment_url( $img ) !== $url, '파일 주소가 바뀌었다' );
			kplant_t6_assert_no_review_shown( $by_id, '블록 id 로 쓰는 페이지' );
			kplant_t6_assert_no_review_shown( $by_url, '바뀌기 전 파일 주소만 쓰는 페이지' );

			$restored = kplant_t6_reviewed_page_with( '<img class="wp-image-' . $img . '" src="' . wp_get_attachment_url( $img ) . '">' );
			$back     = kplant_t6_run_as( 'admin', '2026-11-21', static fn() => wp_restore_image( $img ) );
			assert_same( true, empty( $back->error ), '관리자 원본 복원 ' . wp_json_encode( $back ) );
			assert_same( $url, wp_get_attachment_url( $img ), '복원 — 원래 파일 주소' );
			kplant_t6_assert_no_review_shown( $restored, '원본 복원 — 회전본을 쓰던 페이지' );

			$meta             = wp_get_attachment_metadata( $same_img );
			$meta['filesize'] = (int) ( $meta['filesize'] ?? 0 ) + 7;
			kplant_t6_run_as( 'admin', '2026-11-20', static fn() => wp_update_attachment_metadata( $same_img, $meta ) );
			kplant_t6_run_as( 'admin', '2026-11-20', static fn() => update_attached_file( $same_img, get_attached_file( $same_img ) ) );
			$free = kplant_t7_edit_image( 'admin', $free_img, array( 'history' => '[{"r":90}]', 'target' => 'all', 'do' => 'save' ) );
			assert_same( true, empty( $free->error ), '안 쓰는 첨부 회전' );
			kplant_t7_assert_review_shown( $same, '2026-11-17', '같은 파일·크기 메타 재저장·안 쓰는 첨부 편집 — 유지' );
		} finally {
			kplant_t6_cleanup( $by_id, $by_url, $same, $restored, $img, $same_img, $free_img );
		}
	}
);

test(
	'수정 7 C — 고정 페이지 oEmbed 응답의 작성자 = 병원(author_name = 병원 이름, author_url = 병원 주소): 직원이 표시 이름을 바꿔도 그대로 / 글(고정 페이지 아님)은 작성자 그대로',
	function () {
		$staff  = get_user_by( 'login', 'staff1' );
		$name0  = $staff->display_name;
		$clinic = Graph::clinicInfo()['name'];
		$page   = kplant_t6_page( array( 'post_author' => $staff->ID ), kplant_t6_medical_meta() + array( 'kplant_reviewed_by' => get_user_by( 'login', 'director1' )->ID, 'kplant_reviewed_at' => '2026-11-17' ) );
		$post   = (int) kplant_t6_as( 'admin', static fn() => wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => '수정 7 C 공지', 'post_author' => $staff->ID ), true ) );
		try {
			$before = get_oembed_response_data( get_post( $page ), 600 );
			assert_same( array( $clinic, home_url( '/' ) ), array( $before['author_name'] ?? null, $before['author_url'] ?? null ), 'oEmbed 작성자 = 병원' );
			wp_update_user( array( 'ID' => $staff->ID, 'display_name' => 'UNREVIEWED 직원 이름' ) );
			clean_user_cache( $staff->ID );
			$after = get_oembed_response_data( get_post( $page ), 600 );
			assert_same( array( $clinic, home_url( '/' ) ), array( $after['author_name'] ?? null, $after['author_url'] ?? null ), '직원 표시 이름 변경 뒤에도 병원' );
			$p = get_oembed_response_data( get_post( $post ), 600 );
			assert_same( array( 'UNREVIEWED 직원 이름', get_author_posts_url( $staff->ID ) ), array( $p['author_name'] ?? null, $p['author_url'] ?? null ), '글은 작성자 그대로(대조)' );
		} finally {
			wp_update_user( array( 'ID' => $staff->ID, 'display_name' => $name0 ) );
			clean_user_cache( $staff->ID );
			kplant_t6_cleanup( $page, $post );
		}
	}
);

test(
	'수정 7 D — 고정 페이지의 Rank Math 작성자 변수(%name%·%post_author% = 작성자 표시 이름 → 병원 이름, %user_description% = 작성자 소개 → 빈 값)는 직원 프로필을 읽지 않는다: 승인된 제목·설명의 공개 값이 프로필 변경에 그대로 / 글(고정 페이지 아님)은 Rank Math 그대로',
	function () {
		$staff  = get_user_by( 'login', 'staff1' );
		$saved  = array( $staff->display_name, (string) get_user_meta( $staff->ID, 'description', true ) );
		$clinic = Graph::clinicInfo()['name'];
		$page   = kplant_t6_page(
			array( 'post_author' => $staff->ID ),
			array(
				'kplant_data_asof'       => '2026-11-01',
				'rank_math_title'       => 'D 승인 %name%',
				'rank_math_description' => 'D 설명 %post_author% %user_description%',
				'kplant_reviewed_by'     => get_user_by( 'login', 'director1' )->ID,
				'kplant_reviewed_at'     => '2026-11-17',
			)
		);
		$post   = (int) kplant_t6_as( 'admin', static fn() => wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => '수정 7 D 공지', 'post_author' => $staff->ID ), true ) );
		try {
			assert_same( 'D 승인 ' . $clinic, kplant_t7_rank_math( 'D 승인 %name%', $page ), '제목 %name% = 병원' );
			assert_same( 'D 설명 ' . $clinic, trim( kplant_t7_rank_math( 'D 설명 %post_author% %user_description%', $page ) ), '설명 %post_author% = 병원 · %user_description% 없음' );
			wp_update_user( array( 'ID' => $staff->ID, 'display_name' => 'UNREVIEWED 직원 이름', 'description' => 'UNREVIEWED 소개' ) );
			clean_user_cache( $staff->ID );
			assert_same( 'D 승인 ' . $clinic, kplant_t7_rank_math( 'D 승인 %name%', $page ), '프로필 변경 뒤 제목 그대로' );
			assert_same( 'D 설명 ' . $clinic, trim( kplant_t7_rank_math( 'D 설명 %post_author% %user_description%', $page ) ), '프로필 변경 뒤 설명 그대로' );
			assert_same( 'D UNREVIEWED 직원 이름 UNREVIEWED 소개', kplant_t7_rank_math( 'D %name% %user_description%', $post ), '글은 작성자 프로필 그대로(대조)' );
			kplant_t7_assert_review_shown( $page, '2026-11-17', '검토 표시 그대로' );
		} finally {
			wp_update_user( array( 'ID' => $staff->ID, 'display_name' => $saved[0], 'description' => $saved[1] ) );
			clean_user_cache( $staff->ID );
			kplant_t6_cleanup( $page, $post );
		}
	}
);

test(
	'수정 7 결정 1 지문 단독 ① — 첨부 이벤트 훅(attachment_updated)을 끈 채 관리자가 동기화 패턴 안 첨부의 캡션을 바꾸면: 출력(편집 패널 REST·배지·JSON-LD)에서 검토 기록이 사라지고 그 자리에서 0·빈 값',
	function () {
		$att   = kplant_t6_attachment( 'admin', kplant_t7_name( 'fp1' ) );
		$block = kplant_t6_pattern( kplant_t8_attachment_use( $att ), 'director1' );
		$page  = kplant_t6_reviewed_page_with( kplant_t6_pattern_ref( $block ) );
		try {
			kplant_t7_without_events(
				array( 'attachment_updated' => array( 'onAttachmentUpdated' ) ),
				static fn() => kplant_t6_run_as( 'admin', '2026-11-20', static fn() => wp_update_post( array( 'ID' => $att, 'post_excerpt' => 'UNREVIEWED caption' ), true ) )
			);
			kplant_t7_assert_lapses_on_output( $page, '패턴 안 첨부 캡션(이벤트 끔)' );
		} finally {
			kplant_t6_cleanup( $page, $block, $att );
		}
	}
);

test(
	'수정 7 결정 1 지문 단독 ② — 패턴 저장 이벤트 훅(onPatternSaved)을 끈 채 관리자가 중첩 패턴 본문을 바꾸면: 출력에서 검토 기록이 사라지고 그 자리에서 0·빈 값 / 다른 페이지는 유지',
	function () {
		$inner = kplant_t6_pattern( KPLANT_T6_PATTERN_BODY );
		$outer = kplant_t6_pattern( '<!-- wp:block {"ref": ' . $inner . '} /-->' );
		$page  = kplant_t6_reviewed_page_with( kplant_t6_pattern_ref( $outer ) );
		$other = kplant_t6_reviewed_page_with( '원장 본문' );
		try {
			kplant_t7_without_events(
				array( 'wp_after_insert_post' => array( 'onPatternSaved' ) ),
				static fn() => kplant_t6_run_as( 'admin', '2026-11-20', static fn() => wp_update_post( array( 'ID' => $inner, 'post_content' => '<!-- wp:paragraph --><p>UNREVIEWED 패턴</p><!-- /wp:paragraph -->' ), true ) )
			);
			kplant_t7_assert_lapses_on_output( $page, '중첩 패턴 본문(이벤트 끔)' );
			kplant_t7_assert_review_shown( $other, '2026-11-17', '패턴 안 쓰는 페이지 — 유지' );
		} finally {
			kplant_t6_cleanup( $page, $other, $outer, $inner );
		}
	}
);

test(
	'수정 7 결정 1 지문 단독 ④ — 검토 대상 메타 이벤트 훅(onReviewedMetaChange)을 끈 채 관리자가 게시 페이지의 출처·대표 이미지를 바꾸면: 출력에서 검토 기록이 사라지고 그 자리에서 0·빈 값 / 같은 값 재저장은 유지',
	function () {
		$att    = kplant_t6_attachment( 'admin', kplant_t7_name( 'fp4' ) );
		$hooks  = array_fill_keys( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ), array( 'onReviewedMetaChange' ) );
		$sources = kplant_t6_reviewed_live();
		$thumb  = kplant_t6_reviewed_live();
		$same   = kplant_t6_reviewed_live();
		try {
			kplant_t7_without_events( $hooks, static fn() => kplant_t6_run_as( 'admin', '2026-11-20', static fn() => update_post_meta( $sources, 'kplant_sources', KPLANT_T6_UNREVIEWED_SOURCES ) ) );
			kplant_t7_assert_lapses_on_output( $sources, '출처(이벤트 끔)' );
			kplant_t7_without_events( $hooks, static fn() => kplant_t6_run_as( 'admin', '2026-11-20', static fn() => set_post_thumbnail( $thumb, $att ) ) );
			kplant_t7_assert_lapses_on_output( $thumb, '대표 이미지(이벤트 끔)' );
			kplant_t7_without_events( $hooks, static fn() => kplant_t6_run_as( 'admin', '2026-11-20', static fn() => update_post_meta( $same, 'kplant_data_asof', '2026-11-01' ) ) );
			kplant_t7_assert_review_shown( $same, '2026-11-17', '같은 값 재저장(이벤트 끔) — 유지' );
		} finally {
			kplant_t6_cleanup( $sources, $thumb, $same, $att );
		}
	}
);

test(
	'수정 7 결정 1 지문 단독 ③ — 이벤트 규칙이 없는 경로(Rank Math %customfield(…)% 변수의 원천 메타 · %parent_title% 부모 페이지 제목)도 지문이 잡는다: 게시 페이지 → 출력에서 0·빈 값 / 원장 예약 페이지 → cron(publish_future_post)이 공개하지 않고 검토 대기 / 원장 예약 승인 수정안 → 반영 작업이 반영하지 않고 예약 승인 취소, 게시본 그대로',
	function () {
		$director = get_user_by( 'login', 'director1' );
		$note     = 'kplant_t7_note';
		$template = '원장 확인 %customfield(' . $note . ')%';
		$live     = kplant_t6_page( array( 'post_content' => '원장 본문' ), kplant_t6_medical_meta( array( 'rank_math_title' ) ) + array( $note => '원장 확인 메모', 'rank_math_title' => $template, 'kplant_reviewed_by' => $director->ID, 'kplant_reviewed_at' => '2026-11-17' ) );
		$parent   = kplant_t6_page( array( 'post_title' => '수정 7 부모' ) );
		$child    = kplant_t6_page( array( 'post_parent' => $parent ), kplant_t6_medical_meta( array( 'rank_math_title' ) ) + array( 'rank_math_title' => '%parent_title% 안내', 'kplant_reviewed_by' => $director->ID, 'kplant_reviewed_at' => '2026-11-17' ) );
		$held     = kplant_t6_schedule( 'director1', kplant_t6_kst( '2026-11-18 10:00' ), array( 'kplant_data_asof' => '2026-11-01', $note => '원장 확인 메모', 'rank_math_title' => $template ) );
		$direct   = kplant_t6_schedule( 'director1', kplant_t6_kst( '2026-11-18 10:00' ), array( 'kplant_data_asof' => '2026-11-01', $note => '원장 확인 메모', 'rank_math_title' => $template ) );
		list( $published, $revision ) = kplant_t6_scheduled_revision( kplant_t6_kst( '2026-11-19 10:00' ) );
		try {
			assert_same( '원장 확인 원장 확인 메모', kplant_t7_rank_math( $template, $live ), '시작 — 제목 변수 = 원천 메타' );
			kplant_t6_run_as( 'admin', '2026-11-20', static fn() => update_post_meta( $live, $note, 'UNREVIEWED 메모' ) );
			assert_same( '원장 확인 UNREVIEWED 메모', kplant_t7_rank_math( $template, $live ), '공개 제목이 바뀌었다' );
			kplant_t7_assert_lapses_on_output( $live, '%customfield% 원천 메타' );
			kplant_t6_run_as( 'admin', '2026-11-20', static fn() => wp_update_post( array( 'ID' => $parent, 'post_title' => 'UNREVIEWED 부모' ), true ) );
			kplant_t7_assert_lapses_on_output( $child, '%parent_title% 부모 제목' );

			assert_same( true, null !== kplant_t6_pending( $held ), '예약 승인' );
			kplant_t6_run_as( 'admin', '2026-11-20', static fn() => update_post_meta( $held, $note, 'UNREVIEWED 메모' ) );
			clean_post_cache( $held );
			assert_same( array( 'future', true ), array( get_post_status( $held ), null !== kplant_t6_pending( $held ) ), '이벤트 규칙은 못 잡음(예약·승인 그대로)' );
			kplant_t7_cron_hook( $held, kplant_t6_kst( '2026-11-25 09:00' ) );
			clean_post_cache( $held );
			assert_same( array( 'pending', null, array( 0, '' ) ), array( get_post_status( $held ), kplant_t6_pending( $held ), kplant_t6_review( $held ) ), '예약 페이지 → cron 이 공개하지 않고 검토 대기·승인 삭제' );
			// cron 훅을 거치지 않고 공개(check_and_publish_future_post 직접 — 관리자 "지금 공개"와 같은 wp_publish_post)해도 원장 기록을 옮기지 않는다.
			kplant_t6_run_as( 'admin', '2026-11-20', static fn() => update_post_meta( $direct, $note, 'UNREVIEWED 메모' ) );
			kplant_t6_cron_publish( $direct, kplant_t6_kst( '2026-11-25 09:00' ) );
			assert_same( array( 0, '' ), kplant_t6_review( $direct ), '예약 승인 지문이 다르면 공개돼도 원장 기록 없음' );
			assert_same( '', PageMeta::badgeText( $direct ), '그 페이지 검토 배지 없음' );

			kplant_t6_run_as( 'director1', '2026-11-19', static fn() => update_post_meta( $revision, $note, '원장 확인 메모' ) );
			kplant_t6_run_as( 'director1', '2026-11-19', static fn() => update_post_meta( $revision, 'rank_math_title', $template ) );
			assert_same( array( 'future-revision', true ), array( kplant_t6_rev_state( $revision )['mime'], kplant_t6_rev_state( $revision )['scheduled'] ), '원장이 고친 예약 승인 수정안(다시 승인)' );
			kplant_t6_run_as( 'admin', '2026-11-20', static fn() => update_post_meta( $revision, $note, 'UNREVIEWED 메모' ) );
			assert_same( 'future-revision', kplant_t6_rev_state( $revision )['mime'], '이벤트 규칙은 못 잡음(예약 승인 그대로)' );
			kplant_t6_rvy_publish_due( $revision, kplant_t6_kst( '2026-11-25 09:00' ) );
			$state = kplant_t6_rev_state( $revision );
			assert_same( array( 'pending-revision', false, null, array( 0, '' ) ), array( $state['mime'], $state['scheduled'], $state['approved_by'], $state['review'] ), '예약 승인 수정안 → 반영하지 않고 예약 승인 취소' );
			assert_same( '원장이 게시한 본문', kplant_t6_live_state( $published )['content'], '게시본 그대로' );
			kplant_t7_assert_review_shown( $published, '2026-11-17', '게시본 검토 그대로' );
		} finally {
			kplant_t6_rev_cleanup( $published, $revision );
			kplant_t6_cleanup( $live, $child, $parent, $held, $direct );
		}
	}
);

test(
	'수정 7 결정 1 — 원장이 바꾸면 지문도 원장 승인(과잉 차단 없음): 원장이 패턴 본문·패턴 안 첨부 캡션·대체 글·대표 이미지·Rank Math 제목(updateMeta)을 바꾸거나 쓰이는 첨부를 지워도 검토 표시 그대로',
	function () {
		$director = get_user_by( 'login', 'director1' );
		$att      = kplant_t6_attachment( 'admin', kplant_t7_name( 'dr' ) );
		$gone     = kplant_t6_attachment( 'admin', kplant_t7_name( 'dr-gone' ) );
		$thumb    = kplant_t6_attachment( 'admin', kplant_t7_name( 'dr-thumb' ) );
		$block    = kplant_t6_pattern( kplant_t8_attachment_use( $att ), 'director1' );
		$page     = kplant_t6_page( array( 'post_content' => kplant_t6_pattern_ref( $block ) . '<img class="wp-image-' . $gone . '" src="g.png">' ), kplant_t6_medical_meta() + array( 'kplant_reviewed_by' => $director->ID, 'kplant_reviewed_at' => '2026-11-17' ) );
		try {
			kplant_t6_run_as( 'director1', '2026-11-20', static fn() => wp_update_post( array( 'ID' => $block, 'post_content' => kplant_t8_attachment_use( $att ) . '<!-- wp:paragraph --><p>원장 문구</p><!-- /wp:paragraph -->' ), true ) );
			kplant_t7_assert_review_shown( $page, '2026-11-17', '원장 패턴 본문' );
			kplant_t6_run_as( 'director1', '2026-11-20', static fn() => wp_update_post( array( 'ID' => $att, 'post_excerpt' => '원장 캡션' ), true ) );
			kplant_t6_run_as( 'director1', '2026-11-20', static fn() => update_post_meta( $att, '_wp_attachment_image_alt', '원장 대체 글' ) );
			kplant_t7_assert_review_shown( $page, '2026-11-17', '원장 첨부 캡션·대체 글' );
			kplant_t6_run_as( 'director1', '2026-11-20', static fn() => set_post_thumbnail( $page, $thumb ) );
			$r = kplant_t6_rest_route_as( 'director1', '/rankmath/v1/updateMeta', array( 'objectType' => 'post', 'objectID' => $page, 'meta' => array( 'rank_math_title' => '원장 Rank Math 제목' ) ) );
			assert_same( 200, $r->get_status(), '원장 Rank Math updateMeta' );
			assert_same( '원장 Rank Math 제목', get_post_meta( $page, 'rank_math_title', true ), 'Rank Math 제목 반영' );
			kplant_t7_assert_review_shown( $page, '2026-11-17', '원장 대표 이미지·Rank Math 제목' );
			kplant_t6_run_as( 'director1', '2026-11-20', static fn() => wp_delete_attachment( $gone, true ) );
			kplant_t7_assert_review_shown( $page, '2026-11-17', '원장이 쓰이는 첨부 삭제' );
		} finally {
			kplant_t6_cleanup( $page, $block, $att, $gone, $thumb );
		}
	}
);

test(
	'수정 7 — 과잉 차단 없음: 관련 없는 첨부 편집 · 같은 값 재저장 · 직원 공지 즉시 게시 · 관리자 슬러그·날짜·메뉴 순서 변경 · 오늘 진료 바(동적 블록)가 있는 페이지를 다른 날 출력해도 검토 표시 그대로',
	function () {
		$director = get_user_by( 'login', 'director1' );
		$used     = kplant_t6_attachment( 'admin', kplant_t7_name( 'ob-used' ) );
		$free     = kplant_t6_attachment( 'admin', kplant_t7_name( 'ob-free' ) );
		$page     = kplant_t6_page(
			array( 'post_content' => "<!-- wp:kplant/review-badge /-->\n\n<!-- wp:kplant/today-bar /-->\n\n<!-- wp:kplant/hours-table /-->\n\n" . '<img class="wp-image-' . $used . '" src="u.png">' ),
			kplant_t6_medical_meta() + array( '_thumbnail_id' => $used, 'kplant_reviewed_by' => $director->ID, 'kplant_reviewed_at' => '2026-11-17' )
		);
		$notice   = 0;
		try {
			kplant_t6_run_as( 'admin', '2026-11-20', static fn() => update_post_meta( $free, '_wp_attachment_image_alt', '관리자가 고친 다른 첨부' ) );
			kplant_t6_run_as( 'admin', '2026-11-20', static fn() => wp_update_post( array( 'ID' => $free, 'post_excerpt' => '관리자가 고친 다른 캡션' ), true ) );
			$p = get_post( $page );
			kplant_t6_run_as( 'admin', '2026-11-20', static fn() => wp_update_post( array( 'ID' => $page, 'post_title' => $p->post_title, 'post_content' => $p->post_content, 'post_excerpt' => $p->post_excerpt ), true ) );
			kplant_t6_run_as( 'admin', '2026-11-20', static fn() => update_post_meta( $page, 'rank_math_title', '원장 확인 SEO 제목' ) );
			kplant_t6_run_as( 'admin', '2026-11-20', static fn() => wp_update_post( array( 'ID' => $page, 'post_name' => 'fix7-slug-' . strtolower( wp_generate_password( 4, false, false ) ), 'menu_order' => 7, 'post_date' => '2026-10-01 09:00:00', 'edit_date' => true ), true ) );
			$n = kplant_t6_with(
				kplant_t6_kst( '2026-11-20 10:00' ),
				null,
				static fn() => kplant_t6_rest_req_as( 'staff1', 'POST', '/wp/v2/posts', array( 'title' => '수정 7 공지', 'content' => '공지 본문', 'status' => 'publish', 'categories' => array( get_term_by( 'slug', 'notices', 'category' )->term_id ) ) )
			);
			assert_same( array( 201, 'publish' ), array( $n->get_status(), $n->get_data()['status'] ?? null ), '직원 공지 즉시 게시' );
			$notice = (int) $n->get_data()['id'];
			foreach ( array( '2026-11-17 10:00', '2026-11-18 09:00', '2026-11-23 15:00' ) as $now ) {
				kplant_t6_with( kplant_t6_kst( $now ), null, static fn() => kplant_t7_assert_review_shown( $page, '2026-11-17', "출력 시각 $now" ) );
			}
		} finally {
			kplant_t6_cleanup( $page, $notice, $used, $free );
		}
	}
);

test(
	'수정 7 결정 1 — 승인 경로마다 지문을 남긴다(검토 표시 그대로): 원장 REST 게시 · 원장 예약 → 로그인 없는 cron · 원장이 직원 수정안을 바로 승인(PublishPress 처리기) · 원장 예약 승인 수정안 → 반영 처리기',
	function () {
		$director = get_user_by( 'login', 'director1' );
		$made     = array();
		try {
			$c = kplant_t6_rest_req_as( 'director1', 'POST', '/wp/v2/pages', array( 'title' => '수정 7 원장 게시', 'status' => 'draft', 'content' => '<!-- wp:kplant/today-bar /-->원장 본문', 'meta' => array( 'kplant_data_asof' => '2026-11-01' ) ) );
			assert_same( 201, $c->get_status(), '원장 초안' );
			$id     = (int) $c->get_data()['id'];
			$made[] = $id;
			$pub    = kplant_t6_with( kplant_t6_kst( '2026-11-18 10:00' ), null, static fn() => kplant_t6_rest_as( 'director1', $id, array( 'status' => 'publish' ) ) );
			assert_same( 200, $pub->get_status(), '원장 게시' );
			assert_same( array( 'by' => $director->ID, 'name' => $director->display_name, 'at' => '2026-11-18' ), $pub->get_data()['kplant_review'] ?? null, '게시 응답 편집 패널 필드' );
			kplant_t7_assert_review_shown( $id, '2026-11-18', '원장 REST 게시' );

			$held   = kplant_t6_schedule( 'director1', kplant_t6_kst( '2026-11-18 10:00' ), array( 'kplant_data_asof' => '2026-11-01' ), array( 'post_content' => '<!-- wp:kplant/today-bar /-->원장 예약 본문' ) );
			$made[] = $held;
			kplant_t7_cron_hook( $held, kplant_t6_kst( '2026-11-25 09:00' ) );
			assert_same( 'publish', get_post_status( $held ), 'cron 공개' );
			kplant_t7_assert_review_shown( $held, '2026-11-18', '원장 예약 → cron' );

			$live   = kplant_t6_reviewed_live();
			$made[] = $live;
			$sub    = kplant_t6_submitted_revision( $live, '수정 7 직원 수정안 본문' );
			$made[] = $sub;
			kplant_t6_rvy_approve( 'director1', $sub, kplant_t6_kst( '2026-11-19 10:00' ) );
			kplant_t7_assert_review_shown( $live, '2026-11-19', '원장 바로 승인' );

			list( $published, $revision ) = kplant_t6_scheduled_revision( kplant_t6_kst( '2026-11-19 10:00' ) );
			$made[] = $revision;
			$made[] = $published;
			kplant_t6_rvy_publish_due( $revision, kplant_t6_kst( '2026-11-25 09:00' ) );
			assert_same( '직원 제출본 — 원장이 확인한 본문', kplant_t6_live_state( $published )['content'], '예약 수정안 반영' );
			kplant_t7_assert_review_shown( $published, '2026-11-19', '원장 예약 승인 수정안 → 반영 처리기' );
		} finally {
			foreach ( $made as $m ) {
				if ( function_exists( 'as_unschedule_all_actions' ) ) {
					as_unschedule_all_actions( KPLANT_T6_AS_HOOK, array( $m ), 'revisionary' );
				}
			}
			kplant_t6_cleanup( ...$made );
		}
	}
);

// ── 의존성 끝까지 · 동적 외부 원천 · 실제로 출력되는 SEO 값 · 검토 범위(Task 6 수정 8 — Codex 재확인 4 F1 + 경계 정리) ─────────────
// 원칙: 원장 검토 기록(배지·JSON-LD reviewedBy/lastReviewed)은 원장이 승인한 내용에만 붙는다. 직원 변경은 원장 승인 없이 공개되지 않는다.
// 결정 1: 의존성 해석기(Sources)는 워드프레스가 실제로 그리는 만큼 중첩 동기화 패턴을 따라간다(워드프레스 자체는 깊이 한도 없음 — 1000단계 실측).
//    안전 상한(Sources::MAX_DEPTH)에 걸리면 "해석 불완전" — 모든 소비처가 닫힌 쪽: 지문 불일치(검토 기록 없음·그 자리 lapse, 승인 때도 기록 안 함),
//    그 페이지가 후보인 첨부·패턴은 "사용 중"(직원·봇 403, 관리자 변경은 lapse).
// 결정 2: 해석된 본문(패턴 안 포함)에 다른 글·댓글·사용자 프로필·사이트 설정·외부 주소를 그리는 블록·짧은 코드·블록 연결이 있으면 검토 기록을 붙일 수 없는
//    페이지(결정 1 불완전과 같은 처리). 병원 설정만 읽는 kplant 블록(오늘 진료 바·진료시간 표)은 지문 밖이고 검토 유지.
// 결정 3: 검토 대상 SEO 값은 실제로 출력되는 값 — 페이지 전용 제목·설명이 비면 Rank Math 전역 템플릿, %sitename%·%sep%·%userid% 등을 펼친 값.
// 결정 4: 테마 템플릿·템플릿 파트는 원장 검토 범위 밖 — 직원·봇은 만들기·고치기·지우기 불가(403)로 고정.

/** 결정 1 안전 상한(시험 기대값 — Sources::MAX_DEPTH 와 같아야 한다). */
const KPLANT_T8_CAP = 64;

function kplant_t8_name( string $label ): string {
	return 't6fix8-' . $label . '-' . strtolower( wp_generate_password( 6, false, false ) );
}

/** 원장(director1)이 만든 $n 단계 중첩 동기화 패턴(Codex 재현과 같은 "ref": 공백 형식) — 가장 안쪽 본문 $inner, 가장 바깥 패턴 ID 를 돌려준다. */
function kplant_t8_chain( int $n, string $inner, array &$made ): int {
	$content = $inner;
	$id      = 0;
	for ( $i = 0; $i < $n; $i++ ) {
		$id      = kplant_t6_pattern( $content, 'director1' );
		$made[]  = $id;
		$content = '<!-- wp:block {"ref": ' . $id . '} /-->';
	}
	return $id;
}

/**
 * 첨부 $attachment 를 공개 출력 때 그때그때 읽는 블록 — Rank Math FAQ 질문 이미지(questions[].imageID → wp_get_attachment_image: 대체 글·파일·크기 메타).
 * 수정 9 결정 1(짧은 코드 허용 목록 비움) 전에는 [gallery ids] 짧은 코드였다 — 짧은 코드가 든 본문은 이제 검토 불가라, 같은 뜻(검토된 페이지가 쓰는 첨부 →
 * 직원 403·관리자 lapse·지문)을 지키려고 허용 목록 안 블록으로 바꿨다(수정 9 결정 2 — FAQ imageID 는 첨부 의존성).
 */
function kplant_t8_attachment_use( int $attachment ): string {
	return '<!-- wp:rank-math/faq-block ' . serialize_block_attributes( array( 'questions' => array( array( 'id' => 'faq-att-' . $attachment, 'title' => '원장 확인 질문', 'content' => '원장 확인 답', 'visible' => true, 'imageID' => $attachment ) ) ) ) . ' /-->';
}

/** 원장이 REST 로 고정 페이지 초안을 만들고 $ymd 에 게시(실제 승인 경로 — recordOnSave). 기준일 2026-11-01. */
function kplant_t8_director_publish( string $content, string $ymd = '2026-11-17' ): int {
	$c = kplant_t6_rest_req_as( 'director1', 'POST', '/wp/v2/pages', array( 'title' => kplant_t8_name( 'page' ), 'status' => 'draft', 'content' => '<!-- wp:kplant/review-badge /-->' . $content, 'meta' => array( 'kplant_data_asof' => '2026-11-01' ) ) );
	assert_same( 201, $c->get_status(), '원장 초안 ' . wp_json_encode( $c->get_data()['message'] ?? '' ) );
	$id = (int) $c->get_data()['id'];
	$p  = kplant_t6_with( kplant_t6_kst( "$ymd 10:00" ), null, static fn() => kplant_t6_rest_as( 'director1', $id, array( 'status' => 'publish' ) ) );
	assert_same( 200, $p->get_status(), '원장 게시 ' . wp_json_encode( $p->get_data()['message'] ?? '' ) );
	return $id;
}

/** 직원·봇은 첨부 $att 를 고치거나 지울 수 없다(권한 거짓·REST 캡션 403·지우기 403·캡션 그대로). */
function kplant_t8_assert_staff_blocked( int $att, string $label ): void {
	foreach ( array( 'staff1', 'seedbot' ) as $login ) {
		assert_same( false, kplant_t6_as( $login, static fn() => current_user_can( 'edit_post', $att ) ), "$label · $login · 고치기(이미지 편집 포함) 권한" );
		assert_same( false, kplant_t6_as( $login, static fn() => current_user_can( 'delete_post', $att ) ), "$label · $login · 지우기 권한" );
		$r = kplant_t6_rest_req_as( $login, 'POST', "/wp/v2/media/$att", array( 'caption' => "QA4_DEEP_HTTP_STAFF_CHANGED $login" ) );
		assert_same( 403, $r->get_status(), "$label · $login · REST 캡션" );
		assert_same( 403, kplant_t6_rest_req_as( $login, 'DELETE', "/wp/v2/media/$att", array( 'force' => true ) )->get_status(), "$label · $login · REST 지우기" );
	}
	clean_post_cache( $att );
	assert_same( '', get_post( $att )->post_excerpt, "$label · 캡션 그대로" );
}

test(
	'수정 8 결정 1 F1 — Codex 재현(직원이 올린 첨부를 12단계 중첩 동기화 패턴 안 FAQ 질문 이미지로 쓰는 페이지를 원장이 REST 게시 — 수정 9 전 [gallery]): 직원·봇은 그 첨부를 고치거나 지울 수 없다(권한 거짓·REST 403·캡션 그대로·검토 그대로) / 관리자가 캡션을 바꾸면 그 페이지 검토 0·빈 값(배지·reviewedBy·lastReviewed 없음), 게시 그대로',
	function () {
		$made = array();
		$att  = kplant_t6_attachment( 'staff1', kplant_t8_name( 'deep12' ) );
		$page = 0;
		try {
			$outer = kplant_t8_chain( 12, kplant_t8_attachment_use( $att ), $made );
			$page  = kplant_t8_director_publish( kplant_t6_pattern_ref( $outer ) );
			kplant_t7_assert_review_shown( $page, '2026-11-17', '원장 게시 — 12단계 패턴 페이지' );
			kplant_t8_assert_staff_blocked( $att, '12단계 패턴 안 첨부' );
			kplant_t7_assert_review_shown( $page, '2026-11-17', '직원·봇 시도 뒤 — 검토 그대로' );
			$a = kplant_t6_with( kplant_t6_kst( '2026-11-20 10:00' ), null, static fn() => kplant_t6_rest_req_as( 'admin', 'POST', "/wp/v2/media/$att", array( 'caption' => 'UNREVIEWED admin caption' ) ) );
			assert_same( 200, $a->get_status(), '관리자 REST 캡션' );
			kplant_t6_assert_no_review_shown( $page, '관리자가 12단계 패턴 안 첨부 캡션을 바꿈' );
			assert_same( 'publish', get_post_status( $page ), '게시 그대로' );
		} finally {
			kplant_t6_cleanup( $page, ...array_reverse( $made ) );
			kplant_t6_cleanup( $att );
		}
	}
);

test(
	'수정 8 결정 1 — 안전 상한 64: 64단계 중첩까지는 끝까지 해석(원장 게시 → 검토 표시 · 직원 403 · 관리자 캡션 변경 → 0·빈 값) / 65단계는 "해석 불완전" → 원장이 게시해도 검토 기록 없음(배지·reviewedBy 없음), 원장이 예약해도 예약 승인 없음 → cron 공개도 기록 없음, 그 안의 첨부는 직원·봇이 고칠 수 없다(403)',
	function () {
		$made   = array();
		$pages  = array();
		$at_cap = kplant_t6_attachment( 'staff1', kplant_t8_name( 'cap' ) );
		$over   = kplant_t6_attachment( 'staff1', kplant_t8_name( 'over' ) );
		try {
			$cap_outer  = kplant_t8_chain( KPLANT_T8_CAP, kplant_t8_attachment_use( $at_cap ), $made );
			$over_outer = kplant_t8_chain( KPLANT_T8_CAP + 1, kplant_t8_attachment_use( $over ), $made );

			$cap_page = $pages[] = kplant_t8_director_publish( kplant_t6_pattern_ref( $cap_outer ) );
			kplant_t7_assert_review_shown( $cap_page, '2026-11-17', '64단계 — 끝까지 해석, 원장 게시 검토 기록' );
			kplant_t8_assert_staff_blocked( $at_cap, '64단계 패턴 안 첨부' );
			$a = kplant_t6_with( kplant_t6_kst( '2026-11-20 10:00' ), null, static fn() => kplant_t6_rest_req_as( 'admin', 'POST', "/wp/v2/media/$at_cap", array( 'caption' => 'UNREVIEWED admin caption' ) ) );
			assert_same( 200, $a->get_status(), '관리자 REST 캡션(64단계)' );
			kplant_t6_assert_no_review_shown( $cap_page, '64단계 패턴 안 첨부 관리자 변경' );

			$over_page = $pages[] = kplant_t8_director_publish( kplant_t6_pattern_ref( $over_outer ) );
			kplant_t6_assert_no_review_shown( $over_page, '65단계(해석 불완전) — 원장이 게시해도 검토 기록 없음' );
			assert_same( 'publish', get_post_status( $over_page ), '65단계 — 게시는 된다(검토 기록만 없음)' );
			kplant_t8_assert_staff_blocked( $over, '65단계(해석 불완전) 패턴 안 첨부' );

			$held = $pages[] = kplant_t6_schedule( 'director1', kplant_t6_kst( '2026-11-18 10:00' ), array( 'kplant_data_asof' => '2026-11-01' ), array( 'post_content' => kplant_t6_pattern_ref( $over_outer ) ) );
			assert_same( null, kplant_t6_pending( $held ), '65단계 — 원장이 예약해도 예약 승인(내부 메타) 없음' );
			kplant_t6_cron_publish( $held, kplant_t6_kst( '2026-11-25 09:00' ) );
			kplant_t6_assert_no_review_shown( $held, '65단계 예약 → cron 공개 — 검토 기록 없음' );

			assert_same( KPLANT_T8_CAP, \Kplant\Core\Sources::MAX_DEPTH, '안전 상한 상수' );
		} finally {
			kplant_t6_cleanup( ...$pages );
			kplant_t6_cleanup( ...array_reverse( $made ) );
			kplant_t6_cleanup( $at_cap, $over );
		}
	}
);

test(
	'수정 8 결정 1·2 — 검토할 수 없는 페이지는 원장이 승인하는 순간에도 기록을 쓰지 않는다(출력 전 저장값 — 출력 때 실효에 기대지 않음): 원장이 그 페이지를 다시 저장 → 0·\'\'(검토할 수 있는 페이지는 같은 경로에서 원장·오늘) / 원장이 PublishPress 수정안(본문 core/latest-posts)을 바로 승인 → 게시본 0·\'\' · 승인되어 남은 수정본도 0·\'\'',
	function () {
		$director  = get_user_by( 'login', 'director1' );
		$external  = '<!-- wp:latest-posts /-->';
		$made      = array();
		$published = 0;
		$revision  = 0;
		try {
			$resave = static fn( int $id ) => kplant_t6_run_as( 'director1', '2026-11-21', static fn() => wp_update_post( array( 'ID' => $id, 'post_title' => kplant_t8_name( 'resave' ) ), true ) );
			$closed = $made[] = kplant_t6_page( array( 'post_content' => $external ), array( 'kplant_data_asof' => '2026-11-01' ) );
			$open   = $made[] = kplant_t6_page( array( 'post_content' => '원장 본문' ), array( 'kplant_data_asof' => '2026-11-01' ) );
			assert_same( false, is_wp_error( $resave( $closed ) ), '원장 다시 저장(검토할 수 없는 페이지)' );
			assert_same( false, is_wp_error( $resave( $open ) ), '원장 다시 저장(대조)' );
			assert_same( array( 0, '' ), kplant_t6_review( $closed ), '원장 다시 저장 — 검토할 수 없는 페이지 저장값 0·\'\'' );
			assert_same( array( $director->ID, '2026-11-21' ), kplant_t6_review( $open ), '대조 — 검토할 수 있는 페이지는 같은 경로에서 원장·오늘' );

			$published = kplant_t6_reviewed_live();
			$revision  = kplant_t6_submitted_revision( $published, $external );
			kplant_t6_rvy_approve( 'director1', $revision, kplant_t6_kst( '2026-11-20 10:00' ) );
			clean_post_cache( $published );
			assert_same( $external, get_post( $published )->post_content, '원장 바로 승인 — 수정안 반영' );
			assert_same( array( 0, '' ), kplant_t6_review( $published ), '원장 바로 승인 — 검토할 수 없는 게시본 저장값 0·\'\'' );
			assert_same( array( 0, '' ), kplant_t6_review( $revision ), '원장 바로 승인 — 승인되어 남은 수정본도 0·\'\'' );
		} finally {
			if ( $published > 0 ) {
				kplant_t6_rev_cleanup( $published, $revision );
			}
			kplant_t6_cleanup( ...$made );
		}
	}
);

test(
	'수정 8 결정 2 — 해석된 본문(동기화 패턴 안 포함)에 다른 글·댓글·사용자 프로필·사이트 설정·외부 주소를 그리는 블록·짧은 코드·블록 연결이 있으면 검토 기록을 붙일 수 없다: core/query(공지 제목)를 원장이 REST 게시 → 기록 없음 / latest-posts·rss·latest-comments·post-author-name·template-part·pattern·site-title·[kboard_latest]·글 메타 연결(block bindings)·패턴 안 query → 심어 둔 승인도 출력에서 0·빈 값',
	function () {
		$notices = get_term_by( 'slug', 'notices', 'category' )->term_id;
		$title   = 'T8 공지 ' . strtolower( wp_generate_password( 6, false, false ) );
		$n       = kplant_t6_with( kplant_t6_kst( '2026-11-17 09:00' ), null, static fn() => kplant_t6_rest_req_as( 'staff1', 'POST', '/wp/v2/posts', array( 'title' => $title, 'content' => '공지 본문', 'status' => 'publish', 'categories' => array( $notices ) ) ) );
		assert_same( array( 201, 'publish' ), array( $n->get_status(), $n->get_data()['status'] ?? null ), '직원 공지 즉시 게시' );
		$notice = (int) $n->get_data()['id'];
		$query  = '<!-- wp:query {"queryId":1,"query":{"perPage":5,"postType":"post","order":"desc","orderBy":"date","inherit":false}} --><div class="wp-block-query"><!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template --></div><!-- /wp:query -->';
		$block  = kplant_t6_pattern( $query, 'director1' );
		$cases  = array(
			'core/latest-posts'            => '<!-- wp:latest-posts /-->',
			'core/rss'                     => '<!-- wp:rss {"feedURL":"https://example.org/feed/"} /-->',
			'core/latest-comments'         => '<!-- wp:latest-comments /-->',
			'core/post-author-name'        => '<!-- wp:post-author-name /-->',
			'core/template-part'           => '<!-- wp:template-part {"slug":"header"} /-->',
			'core/pattern(테마 패턴)'      => '<!-- wp:pattern {"slug":"kplant/t8-probe"} /-->',
			'core/site-title'              => '<!-- wp:site-title /-->',
			'[kboard_latest] 짧은 코드'    => '<!-- wp:paragraph --><p>[kboard_latest id="1" url="/notices/" rpp="5"]</p><!-- /wp:paragraph -->',
			'글 메타 연결(core/post-meta)' => '<!-- wp:paragraph {"metadata":{"bindings":{"content":{"source":"core/post-meta","args":{"key":"kplant_t8_note"}}}}} --><p>원장 확인 문구</p><!-- /wp:paragraph -->',
			'동기화 패턴 안 core/query'    => kplant_t6_pattern_ref( $block ),
		);
		$made = array();
		try {
			$live = $made[] = kplant_t8_director_publish( $query );
			$html = kplant_t6_on_screen( $live, static fn() => apply_filters( 'the_content', get_post( $live )->post_content ) );
			assert_same( true, str_contains( $html, $title ), 'core/query 가 공개 HTML 에 다른 글(직원 공지) 제목을 그린다' );
			kplant_t6_assert_no_review_shown( $live, 'core/query(공지 제목) — 원장이 게시해도 검토 기록 없음' );
			foreach ( $cases as $label => $content ) {
				$page = $made[] = kplant_t6_reviewed_page_with( $content );
				kplant_t7_assert_lapses_on_output( $page, "$label — 심어 둔 승인도 출력에서 0·빈 값" );
			}
		} finally {
			kplant_t6_cleanup( ...$made );
			kplant_t6_cleanup( $block, $notice );
		}
	}
);

test(
	'수정 8 결정 2 — 과잉 차단 없음: 오늘 진료 바·진료시간 표(병원 설정만 읽는 kplant 블록)·검토 배지·페이지 자신을 읽는 블록(제목·대표 이미지·날짜·각주)·이미지·제목·목록·버튼·Rank Math FAQ·이스케이프한 [[kboard_latest]]·패턴 덮어쓰기 연결만 있는 페이지는 원장 게시 → 검토 표시, 다른 날 출력해도 그대로',
	function () {
		$att     = kplant_t6_attachment( 'admin', kplant_t8_name( 'ok' ) );
		$content = "<!-- wp:kplant/today-bar /-->\n<!-- wp:kplant/hours-table /-->\n"
			. '<!-- wp:post-title /--><!-- wp:post-featured-image /-->'
			. '<!-- wp:heading --><h2 class="wp-block-heading">원장 확인 제목</h2><!-- /wp:heading -->'
			. '<!-- wp:list --><ul class="wp-block-list"><!-- wp:list-item --><li>원장 확인 항목</li><!-- /wp:list-item --></ul><!-- /wp:list -->'
			. '<!-- wp:image {"id":' . $att . '} --><figure class="wp-block-image"><img src="x.png" alt="원장 확인 대체 글" class="wp-image-' . $att . '"/></figure><!-- /wp:image -->'
			. '<!-- wp:rank-math/faq-block {"questions":[{"id":"q1","title":"원장 확인 질문","content":"원장 확인 답","visible":true}]} --><div class="wp-block-rank-math-faq-block"></div><!-- /wp:rank-math/faq-block -->'
			. '<!-- wp:paragraph --><p>짧은 코드 예시: [[kboard_latest id="1"]]</p><!-- /wp:paragraph -->'
			. '<!-- wp:paragraph {"metadata":{"bindings":{"__default":{"source":"core/pattern-overrides"}},"name":"원장 문구"}} --><p>원장 확인 문구</p><!-- /wp:paragraph -->'
			. '<!-- wp:footnotes /-->';
		$page = 0;
		try {
			$page = kplant_t8_director_publish( $content );
			foreach ( array( '2026-11-17 10:00', '2026-11-18 09:00', '2026-11-23 15:00' ) as $now ) {
				kplant_t6_with( kplant_t6_kst( $now ), null, static fn() => kplant_t7_assert_review_shown( $page, '2026-11-17', "출력 시각 $now" ) );
			}
		} finally {
			kplant_t6_cleanup( $page, $att );
		}
	}
);

test(
	'수정 8 결정 3 — 검토 대상 SEO 값 = 실제로 출력되는 값: 페이지 전용 SEO 제목이 빈 승인 페이지는 Rank Math 전역 제목 템플릿(비면 기본값 %title% %sep% %sitename%)을, 전용 설명·발췌가 빈 페이지(또는 비밀번호 글)는 전역 설명 템플릿을 펼친 값 — 관리자가 전역 템플릿·사이트 이름·사이트 설명·구분자·조직 이름·로고·주소를 바꾸면 그 값을 쓰는 페이지는 다음 출력에서 0·빈 값 / 전용 제목의 %userid%(작성자 ID)는 관리자가 작성자를 바꾸면 0·빈 값 / 전용 제목·설명이 있는(변수 없는) 페이지와 발췌가 있는 페이지(설명 = 발췌)는 그대로',
	function () {
		$director = get_user_by( 'login', 'director1' );
		$key      = 'rank-math-options-titles';
		$saved    = array( get_option( 'blogname' ), get_option( 'blogdescription' ), get_option( $key ) );
		$sealed   = static fn( array $meta, array $postarr = array() ): int => kplant_t6_page(
			$postarr + array( 'post_content' => '원장 본문' ),
			$meta + array(
				'kplant_data_asof'   => '2026-11-01',
				'kplant_reviewed_by' => $director->ID,
				'kplant_reviewed_at' => '2026-11-17',
			)
		);
		$admin    = static fn( callable $fn ) => kplant_t6_run_as( 'admin', '2026-11-20', $fn );
		$titles   = static fn( array $set ) => $admin( static fn() => update_option( $key, array_merge( is_array( get_option( $key ) ) ? get_option( $key ) : array(), $set ) ) );
		$restore  = static function () use ( $admin, $key, $saved ): void {
			$admin( static fn() => update_option( 'blogname', $saved[0] ) );
			$admin( static fn() => update_option( 'blogdescription', $saved[1] ) );
			$admin( static fn() => update_option( $key, $saved[2] ) );
		};
		$own_desc = array( 'rank_math_description' => '원장 확인 SEO 설명' );
		$own      = array( 'rank_math_title' => '원장 확인 SEO 제목' ) + $own_desc;
		$made     = array();
		try {
			assert_same( '%title% %sep% %sitename%', ( get_option( $key )['pt_page_title'] ?? '' ), '시작 — 전역 고정 페이지 제목 템플릿(Rank Math 기본값)' );

			// 전역 제목·설명 템플릿.
			$global_title = $made[] = $sealed( $own_desc );
			$global_desc  = $made[] = $sealed( array( 'rank_math_title' => '원장 확인 SEO 제목' ) );
			$by_excerpt   = $made[] = $sealed( array( 'rank_math_title' => '원장 확인 SEO 제목' ), array( 'post_excerpt' => '원장 확인 발췌' ) );
			$locked       = $made[] = $sealed( array( 'rank_math_title' => '원장 확인 SEO 제목' ), array( 'post_excerpt' => '원장 확인 발췌', 'post_password' => 't8-secret' ) );
			$fixed        = $made[] = $sealed( $own );
			$titles( array( 'pt_page_title' => '%title% %sep% 관리자 미검토 문구' ) );
			kplant_t7_assert_lapses_on_output( $global_title, '전역 제목 템플릿 변경 — 전용 제목이 빈 페이지' );
			kplant_t7_assert_review_shown( $global_desc, '2026-11-17', '전역 제목 템플릿 변경 — 전용 제목이 있는 페이지 그대로' );
			kplant_t7_assert_review_shown( $fixed, '2026-11-17', '전역 제목 템플릿 변경 — 전용 제목·설명 페이지 그대로' );
			$titles( array( 'pt_page_description' => '관리자 미검토 설명' ) );
			kplant_t7_assert_lapses_on_output( $global_desc, '전역 설명 템플릿 변경 — 전용 설명·발췌가 빈 페이지' );
			kplant_t7_assert_lapses_on_output( $locked, '전역 설명 템플릿 변경 — 비밀번호 글(발췌 대신 전역 템플릿)' );
			kplant_t7_assert_review_shown( $by_excerpt, '2026-11-17', '전역 설명 템플릿 변경 — 발췌가 있는 페이지(설명 = 발췌) 그대로' );
			kplant_t7_assert_review_shown( $fixed, '2026-11-17', '전역 설명 템플릿 변경 — 전용 제목·설명 페이지 그대로' );
			$restore();

			// 사이트 설정 변수 — 그 변수를 쓰는 페이지만.
			$cases = array(
				'사이트 이름 %sitename%(전역 템플릿)'        => array( $own_desc, null, static fn() => update_option( 'blogname', 'T8 관리자 미검토 사이트 이름' ) ),
				'빈 전역 템플릿 = 기본값 %sitename%'         => array( $own_desc, array( 'pt_page_title' => '' ), static fn() => update_option( 'blogname', 'T8 관리자 미검토 사이트 이름' ) ),
				'구분자 %sep%(전역 템플릿)'                  => array( $own_desc, null, static fn() => $titles( array( 'title_separator' => '|' ) ) ),
				'사이트 설명 %sitedesc%'                     => array( array( 'rank_math_title' => '원장 확인 %sitedesc%' ) + $own_desc, null, static fn() => update_option( 'blogdescription', 'T8 관리자 미검토 설명' ) ),
				'조직 이름 %org_name%'                       => array( array( 'rank_math_title' => '원장 확인 %org_name%' ) + $own_desc, null, static fn() => $titles( array( 'knowledgegraph_name' => 'T8 관리자 미검토 조직' ) ) ),
				'조직 로고 %org_logo%'                       => array( array( 'rank_math_title' => '원장 확인 %org_logo%' ) + $own_desc, null, static fn() => $titles( array( 'knowledgegraph_logo' => 'https://example.org/t8-logo.png' ) ) ),
				'조직 주소 %org_url%'                        => array( array( 'rank_math_title' => '원장 확인 %org_url%' ) + $own_desc, null, static fn() => $titles( array( 'url' => 'https://example.org/t8' ) ) ),
			);
			foreach ( $cases as $label => list( $meta, $setup, $change ) ) {
				if ( null !== $setup ) {
					$titles( $setup );
				}
				$page   = $made[] = $sealed( $meta );
				$fixed2 = $made[] = $sealed( $own );
				$admin( $change );
				kplant_t7_assert_lapses_on_output( $page, "$label — 관리자 변경" );
				kplant_t7_assert_review_shown( $fixed2, '2026-11-17', "$label — 전용 제목·설명 페이지 그대로" );
				$restore();
			}

			// 같은 요청 안(글 캐시를 비우지 않고): 사이트 옵션이 바뀌면 지문 기억도 비워 다음 출력이 새 값으로 다시 계산한다.
			$same_req = $made[] = $sealed( $own_desc );
			assert_same( $director->ID, PageMeta::get( $same_req )['reviewedBy'], '같은 요청 — 변경 전 출력(지문 기억)' );
			$admin( static fn() => update_option( 'blogname', 'T8 같은 요청 사이트 이름' ) );
			assert_same( 0, PageMeta::get( $same_req )['reviewedBy'], '같은 요청 — 사이트 이름 변경 뒤 출력은 다시 계산(검토 없음)' );
			$restore();

			$by_userid = $made[] = $sealed( array( 'rank_math_title' => '원장 확인 %userid%' ) + $own_desc, array( 'post_author' => get_user_by( 'login', 'staff1' )->ID ) );
			$r         = $admin( static fn() => wp_update_post( array( 'ID' => $by_userid, 'post_author' => get_user_by( 'login', 'seedbot' )->ID ), true ) );
			assert_same( false, is_wp_error( $r ), '관리자 작성자 변경' );
			kplant_t7_assert_lapses_on_output( $by_userid, '전용 제목 %userid% — 관리자가 작성자를 바꿈' );
		} finally {
			$restore();
			kplant_t6_cleanup( ...$made );
		}
	}
);

test(
	'수정 8 결정 4 — 테마 템플릿·템플릿 파트(머리·바닥글 등)는 원장 검토 범위 밖(원장 검토 = 페이지 본문·각주·쓰는 첨부·대표 이미지·검토 대상 SEO 값): 직원·봇은 wp_template·wp_template_part 를 REST 로 만들기·고치기·지우기 불가(403, 내용 그대로) / 관리자는 가능',
	function () {
		$theme = get_stylesheet();
		$made  = array();
		try {
			$tpl = kplant_t6_rest_req_as( 'admin', 'POST', '/wp/v2/templates', array( 'slug' => kplant_t8_name( 'tpl' ), 'title' => 'T8 템플릿', 'content' => '<!-- wp:paragraph --><p>T8 템플릿 원래 문구</p><!-- /wp:paragraph -->' ) );
			assert_same( 201, $tpl->get_status(), '관리자 · 템플릿 만들기 ' . wp_json_encode( $tpl->get_data()['message'] ?? '' ) );
			$made[] = array( 'templates', (string) $tpl->get_data()['id'] );
			$part   = kplant_t6_rest_req_as( 'admin', 'POST', '/wp/v2/template-parts', array( 'slug' => kplant_t8_name( 'part' ), 'title' => 'T8 머리', 'area' => 'header', 'content' => '<!-- wp:paragraph --><p>T8 머리 원래 문구</p><!-- /wp:paragraph -->' ) );
			assert_same( 201, $part->get_status(), '관리자 · 템플릿 파트 만들기 ' . wp_json_encode( $part->get_data()['message'] ?? '' ) );
			$made[] = array( 'template-parts', (string) $part->get_data()['id'] );
			assert_same( true, str_starts_with( $made[0][1], "$theme//" ), '템플릿 id = 테마//slug' );
			foreach ( array( 'staff1', 'seedbot' ) as $login ) {
				assert_same( false, kplant_t6_as( $login, static fn() => current_user_can( 'edit_theme_options' ) ), "$login · edit_theme_options 없음" );
				foreach ( $made as list( $route, $id ) ) {
					$u = kplant_t6_rest_req_as( $login, 'POST', "/wp/v2/$route/$id", array( 'content' => "<!-- wp:paragraph --><p>UNREVIEWED $login</p><!-- /wp:paragraph -->" ) );
					assert_same( 403, $u->get_status(), "$login · $route 고치기" );
					assert_same( 403, kplant_t6_rest_req_as( $login, 'DELETE', "/wp/v2/$route/$id", array( 'force' => true ) )->get_status(), "$login · $route 지우기" );
					$c = kplant_t6_rest_req_as( $login, 'POST', "/wp/v2/$route", array( 'slug' => kplant_t8_name( 'staff' ), 'title' => 'UNREVIEWED', 'content' => 'UNREVIEWED' ) );
					assert_same( 403, $c->get_status(), "$login · $route 만들기" );
				}
			}
			foreach ( $made as list( $route, $id ) ) {
				$g = kplant_t6_rest_req_as( 'admin', 'GET', "/wp/v2/$route/$id", array( 'context' => 'edit' ) );
				assert_same( 200, $g->get_status(), "관리자 · $route 읽기" );
				assert_same( false, str_contains( (string) ( $g->get_data()['content']['raw'] ?? '' ), 'UNREVIEWED' ), "$route 내용 그대로" );
			}
			$a = kplant_t6_rest_req_as( 'admin', 'POST', '/wp/v2/templates/' . $made[0][1], array( 'content' => '<!-- wp:paragraph --><p>T8 관리자 문구</p><!-- /wp:paragraph -->' ) );
			assert_same( 200, $a->get_status(), '관리자 · 템플릿 고치기' );
		} finally {
			foreach ( $made as list( $route, $id ) ) {
				kplant_t6_rest_req_as( 'admin', 'DELETE', "/wp/v2/$route/$id", array( 'force' => true ) );
			}
		}
	}
);

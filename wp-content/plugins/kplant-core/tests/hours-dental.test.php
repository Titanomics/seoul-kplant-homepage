<?php
/**
 * 진료시간 — 서울케이플란트치과 규칙(config/hours.php): 월·수·금 09:30~18:30 / 화·목 09:30~20:30(야간) / 토 09:30~14:00(점심 없이) /
 * 평일 점심 12:30~14:00 / 일요일·공휴일·대체공휴일 휴진. 출처: 병원 원고 1 · 기존 홈페이지 오시는 길(2026-12-02).
 */

use Kplant\Core\Hours\Render;
use Kplant\Core\Hours\Rules;
use Kplant\Core\Hours\Store;
use Kplant\Core\Schema\Graph;

function kplant_hd_day( string $ymd, ?array $config = null ): array {
	return Rules::forDate( new DateTimeImmutable( $ymd . ' 10:00:00', new DateTimeZone( 'Asia/Seoul' ) ), $config ?? Store::config() );
}

const KPLANT_HD_DAY   = array( array( 'from' => '09:30', 'to' => '12:30' ), array( 'from' => '14:00', 'to' => '18:30' ) );
const KPLANT_HD_NIGHT = array( array( 'from' => '09:30', 'to' => '12:30' ), array( 'from' => '14:00', 'to' => '20:30' ) );

test(
	'기본 설정 — 요일별 세션·휴진 요일·공휴일 휴진·마지막주 일요일 규칙 없음·일요일 진료 원장 없음',
	function () {
		$c = Store::config();
		assert_same( KPLANT_HD_DAY, $c['weekly'][1] );
		assert_same( KPLANT_HD_NIGHT, $c['weekly'][2] );
		assert_same( KPLANT_HD_DAY, $c['weekly'][3] );
		assert_same( KPLANT_HD_NIGHT, $c['weekly'][4] );
		assert_same( KPLANT_HD_DAY, $c['weekly'][5] );
		assert_same( array( array( 'from' => '09:30', 'to' => '14:00' ) ), $c['weekly'][6] );
		assert_same( array(), $c['weekly'][7] );
		assert_same( array( 7 ), $c['closedWeekdays'] );
		assert_same( array(), $c['holidayHours'] );
		assert_same( false, $c['closeLastSunday'] );
		assert_same( '', $c['sundayDoctor'] );
		assert_same( true, isset( $c['holidays']['2026-12-25'] ) );
	}
);

test(
	'2026-12-07(월) 09:30~18:30 · 12-08(화) 야간 20:30 · 12-10(목) 야간 · 12-11(금) · 12-12(토) 한 세션 09:30~14:00',
	function () {
		assert_same( array( true, KPLANT_HD_DAY ), array( kplant_hd_day( '2026-12-07' )['open'], kplant_hd_day( '2026-12-07' )['sessions'] ) );
		assert_same( KPLANT_HD_NIGHT, kplant_hd_day( '2026-12-08' )['sessions'] );
		assert_same( KPLANT_HD_DAY, kplant_hd_day( '2026-12-09' )['sessions'] );
		assert_same( KPLANT_HD_NIGHT, kplant_hd_day( '2026-12-10' )['sessions'] );
		assert_same( KPLANT_HD_DAY, kplant_hd_day( '2026-12-11' )['sessions'] );
		assert_same( array( array( 'from' => '09:30', 'to' => '14:00' ) ), kplant_hd_day( '2026-12-12' )['sessions'] );
	}
);

test(
	'일요일 전부 휴진 — 12-13·12-20·12-27(마지막 일요일도 같은 사유 "정기 휴진(일요일)")',
	function () {
		foreach ( array( '2026-12-13', '2026-12-20', '2026-12-27' ) as $ymd ) {
			$d = kplant_hd_day( $ymd );
			assert_same( array( false, '정기 휴진(일요일)', array() ), array( $d['open'], $d['reason'], $d['sessions'] ), $ymd );
		}
	}
);

test(
	'공휴일·대체공휴일 휴진 — 평일 공휴일(2026-12-25 금), 야간진료 요일(화·목)의 공휴일, 대체공휴일, 토요일 공휴일',
	function () {
		$holidays = Store::config()['holidays'];
		$d        = kplant_hd_day( '2026-12-25' );
		assert_same( false, $d['open'] );
		assert_same( true, str_starts_with( (string) $d['reason'], '공휴일 휴진(' ), (string) $d['reason'] );
		$night = $sat = $sub = null;
		foreach ( $holidays as $ymd => $name ) {
			$n = (int) ( new DateTimeImmutable( $ymd, new DateTimeZone( 'Asia/Seoul' ) ) )->format( 'N' );
			if ( null === $night && in_array( $n, array( 2, 4 ), true ) ) {
				$night = $ymd;
			}
			if ( null === $sat && 6 === $n ) {
				$sat = $ymd;
			}
			if ( null === $sub && str_contains( (string) $name, '대체' ) ) {
				$sub = $ymd;
			}
		}
		assert_same( true, null !== $night && null !== $sat && null !== $sub, '공휴일 목록에 화·목 공휴일·토요일 공휴일·대체공휴일이 있다' );
		foreach ( array( $night, $sat, $sub ) as $ymd ) {
			assert_same( false, kplant_hd_day( (string) $ymd )['open'], (string) $ymd );
		}
	}
);

test(
	'예외 날짜 — 임시 휴진(사유 그대로)·그날만 다른 시간, 옵션에 예외만 넣어도 요일 기본값은 유지',
	function () {
		$saved = get_option( 'kplant_hours', null );
		update_option(
			'kplant_hours',
			array(
				'exceptions' => array(
					'2026-12-31' => array( 'closed' => true, 'reason' => '연말 휴진' ),
					'2026-12-24' => array( array( 'from' => '09:30', 'to' => '13:00' ) ),
				),
			),
			false
		);
		$c = Store::config();
		assert_same( KPLANT_HD_NIGHT, $c['weekly'][2], '기본값 유지' );
		assert_same( array( false, '연말 휴진' ), array( kplant_hd_day( '2026-12-31', $c )['open'], kplant_hd_day( '2026-12-31', $c )['reason'] ) );
		assert_same( array( array( 'from' => '09:30', 'to' => '13:00' ) ), kplant_hd_day( '2026-12-24', $c )['sessions'] );
		if ( null === $saved ) {
			delete_option( 'kplant_hours' );
		} else {
			update_option( 'kplant_hours', $saved, false );
		}
	}
);

test(
	'시간대 — 서버가 UTC 여도 KST 자정 직후의 "오늘": UTC 2026-12-07 15:30 = KST 12-08(화) → 야간진료 날',
	function () {
		$utc = new DateTimeImmutable( '2026-12-07 15:30:00', new DateTimeZone( 'UTC' ) );
		assert_same( '2026-12-08', Rules::today( $utc )->format( 'Y-m-d' ) );
		assert_same( KPLANT_HD_NIGHT, Rules::forDate( $utc, Store::config() )['sessions'] );
	}
);

test(
	'표 — 월·수·금 / 화·목 / 토 / 휴진 줄(매주 일요일 · 공휴일), 점심 표기, 블록 서버 렌더',
	function () {
		$rows = Render::tableRows( Store::config() );
		assert_same(
			array(
				array( '월·수·금', '09:30~18:30 (점심 12:30~14:00)' ),
				array( '화·목', '09:30~20:30 (점심 12:30~14:00)' ),
				array( '토', '09:30~14:00' ),
				array( '휴진', '매주 일요일 · 공휴일' ),
			),
			array_map( static fn( array $r ): array => array( (string) $r[0], (string) $r[1] ), $rows )
		);
		$html = do_blocks( '<!-- wp:kplant/hours-table /-->' );
		foreach ( array( '화·목', '20:30', '점심 12:30~14:00', '매주 일요일 · 공휴일' ) as $text ) {
			assert_same( true, str_contains( $html, $text ), $text );
		}
		assert_same( null, Render::sundayDoctorRow( Store::config() ), '일요일 진료 원장 줄 없음' );
	}
);

test(
	'오늘 진료 바 — 평일·야간·토요일·휴진 문구',
	function () {
		assert_same( '오늘 진료 09:30~18:30 (점심 12:30~14:00)', Render::todayText( kplant_hd_day( '2026-12-07' ) ) );
		assert_same( '오늘 진료 09:30~20:30 (점심 12:30~14:00)', Render::todayText( kplant_hd_day( '2026-12-08' ) ) );
		assert_same( '오늘 진료 09:30~14:00', Render::todayText( kplant_hd_day( '2026-12-12' ) ) );
		assert_same( true, str_starts_with( Render::todayText( kplant_hd_day( '2026-12-13' ) ), '오늘 휴진' ) );
	}
);

test(
	'요약(맨 위 띠) — "매주 일요일 휴진" 이 들어간다',
	function () {
		assert_same( true, str_contains( Render::summary( Store::config() ), '일요일 휴진' ), Render::summary( Store::config() ) );
	}
);

test(
	'구조화 데이터 — 주간 명세: 일요일 없음·화/목 둘째 세션 20:30·토요일 한 세션 14:00, 공휴일은 00:00~00:00',
	function () {
		$weekly = Graph::weekly( Store::config() );
		$flat   = array();
		foreach ( $weekly as $spec ) {
			foreach ( (array) $spec['dayOfWeek'] as $day ) {
				$flat[] = basename( (string) $day ) . ' ' . $spec['opens'] . '-' . $spec['closes'];
			}
		}
		assert_same( false, (bool) array_filter( $flat, static fn( string $s ): bool => str_starts_with( $s, 'Sunday' ) ), 'Sunday 없음' );
		assert_same( true, in_array( 'Tuesday 14:00-20:30', $flat, true ), implode( ', ', $flat ) );
		assert_same( true, in_array( 'Thursday 14:00-20:30', $flat, true ) );
		assert_same( true, in_array( 'Monday 14:00-18:30', $flat, true ) );
		assert_same( true, in_array( 'Saturday 09:30-14:00', $flat, true ) );
		$special = Graph::special( Store::config(), new DateTimeImmutable( '2026-12-08', new DateTimeZone( 'Asia/Seoul' ) ) );
		$xmas    = array_values( array_filter( $special, static fn( array $s ): bool => '2026-12-25' === ( $s['validFrom'] ?? '' ) ) );
		assert_same( 1, count( $xmas ), '12-25 항목' );
		assert_same( array( '00:00', '00:00' ), array( $xmas[0]['opens'], $xmas[0]['closes'] ) );
	}
);

test(
	'구조화 데이터 — 병원 노드: Dentist · 치과 진료과 · 주소·우편번호·좌표·sameAs 5개, 가격·평점·수상 속성 없음, 금지 표현 없음',
	function () {
		$c = Graph::clinic();
		assert_same( 'Dentist', $c['@type'] );
		assert_same( '서울케이플란트치과', $c['name'] );
		assert_same( 'https://schema.org/Dentistry', $c['medicalSpecialty'] );
		assert_same( '032-542-2879', $c['telephone'] );
		assert_same( array( '계양대로 32, 2~3층', '계양구', '인천광역시', '21120' ), array( $c['address']['streetAddress'], $c['address']['addressLocality'], $c['address']['addressRegion'], $c['address']['postalCode'] ) );
		assert_same( 5, count( $c['sameAs'] ) );
		assert_same( true, abs( (float) $c['geo']['latitude'] - 37.5266 ) < 0.001 );
		$json = (string) wp_json_encode( $c, JSON_UNESCAPED_UNICODE );
		foreach ( array( 'priceRange', 'aggregateRating', 'review', 'award', 'faxNumber' ) as $key ) {
			assert_same( false, str_contains( $json, '"' . $key . '"' ), $key );
		}
		assert_same( array(), Kplant\Core\AdRules::hits( $json ) );
	}
);

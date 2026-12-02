<?php
/**
 * Task 4 — 진료시간 규칙(Rules)과 단일 조회(Store). `pnpm test:php`
 *
 * 기준(공지 #37, 2026-01-19~ · 병원 확인 전 잠정값): 화~금 09:00~18:00(점심 13:00~14:00) / 토·일·공휴일 09:00~13:00(점심 없이) /
 * 휴진 매주 월요일·매월 마지막주 일요일 / 월요일이 공휴일이면 휴진(mondayHolidayPolicy — 2026-11-25 확정: 옛 홈페이지 2026년 공휴일 월요일 시간표 5건 모두 휴진.
 * 설정으로 변경 가능). 일요일 진료 원장 sundayDoctor 기본 '정헌종 원장'(매주 일요일 — 대표 2026-11-26). 시간대 Asia/Seoul.
 *
 * Store::config()는 실제 옵션 kplant_hours 를 읽는다. 시험은 옵션을 잠시 바꾸고 끝나면 원래 값(없었으면 삭제)으로 되돌린다.
 */

use Kplant\Core\Hours\Rules;
use Kplant\Core\Hours\Store;

/** 옵션 kplant_hours 를 $value(null = 옵션 없음)로 두고 $fn 을 실행한 뒤 원래대로 되돌린다. */
function kplant_t4_with_option( mixed $value, callable $fn ): mixed {
	$missing = new stdClass();
	$before  = get_option( 'kplant_hours', $missing );
	null === $value ? delete_option( 'kplant_hours' ) : update_option( 'kplant_hours', $value );
	try {
		return $fn();
	} finally {
		$before === $missing ? delete_option( 'kplant_hours' ) : update_option( 'kplant_hours', $before );
	}
}

/** 옵션이 없을 때의 설정(= config/hours.php + config/holidays.php 기본값). */
function kplant_t4_defaults(): array {
	return kplant_t4_with_option( null, static fn(): array => Store::config() );
}

function kplant_t4_day( string $ymd ): DateTimeImmutable {
	return new DateTimeImmutable( $ymd, new DateTimeZone( 'Asia/Seoul' ) );
}

/** '09:00-13:00' 형식 → list<array{from, to}> */
function kplant_t4_sessions( string ...$ranges ): array {
	return array_map(
		static function ( string $r ): array {
			[ $from, $to ] = explode( '-', $r );
			return array( 'from' => $from, 'to' => $to );
		},
		$ranges
	);
}

function kplant_t4_open( array $sessions, ?string $reason = null, ?string $doctor = null ): array {
	return array( 'open' => true, 'reason' => $reason, 'sessions' => $sessions, 'doctor' => $doctor );
}

function kplant_t4_closed( string $reason ): array {
	return array( 'open' => false, 'reason' => $reason, 'sessions' => array(), 'doctor' => null );
}

// ── 계획 Task 4 Step 1 ─────────────────────────────────────────────

test(
	'2026-11-17(화) → 09:00~13:00 · 14:00~18:00 진료(점심 13~14시)',
	function () {
		assert_same( kplant_t4_open( kplant_t4_sessions( '09:00-13:00', '14:00-18:00' ) ), Rules::forDate( kplant_t4_day( '2026-11-17' ), kplant_t4_defaults() ) );
	}
);

test(
	'2026-11-16(월) → 휴진 "정기 휴진(월요일)"',
	function () {
		assert_same( kplant_t4_closed( '정기 휴진(월요일)' ), Rules::forDate( kplant_t4_day( '2026-11-16' ), kplant_t4_defaults() ) );
	}
);

test(
	'2026-11-22(일, 마지막 아님) → 09:00~13:00 진료',
	function () {
		assert_same( kplant_t4_open( kplant_t4_sessions( '09:00-13:00' ) ), Rules::forDate( kplant_t4_day( '2026-11-22' ), kplant_t4_defaults() ) );
	}
);

test(
	'2026-11-29(일, 그달 다섯 번째 = 마지막 일요일) → 휴진 "정기 휴진(마지막주 일요일)"',
	function () {
		assert_same( kplant_t4_closed( '정기 휴진(마지막주 일요일)' ), Rules::forDate( kplant_t4_day( '2026-11-29' ), kplant_t4_defaults() ) );
	}
);

test(
	'2026-12-27(일, 그달 네 번째이자 마지막 일요일) → 휴진',
	function () {
		assert_same( kplant_t4_closed( '정기 휴진(마지막주 일요일)' ), Rules::forDate( kplant_t4_day( '2026-12-27' ), kplant_t4_defaults() ) );
	}
);

test(
	'2026-12-20(일, 네 번째지만 마지막 아님) → 09:00~13:00 진료',
	function () {
		assert_same( kplant_t4_open( kplant_t4_sessions( '09:00-13:00' ) ), Rules::forDate( kplant_t4_day( '2026-12-20' ), kplant_t4_defaults() ) );
	}
);

test(
	'2026-12-25(금, 기독탄신일) → 공휴일 시간 09:00~13:00, reason = 공휴일 이름',
	function () {
		assert_same( kplant_t4_open( kplant_t4_sessions( '09:00-13:00' ), '기독탄신일' ), Rules::forDate( kplant_t4_day( '2026-12-25' ), kplant_t4_defaults() ) );
	}
);

test(
	'옵션에 2026-12-31 휴진 예외만 넣어도 weekly 등 나머지는 기본값(깊은 병합), 12-31은 사유 그대로 휴진',
	function () {
		$exception = array( 'closed' => true, 'reason' => '원장 학회 참석(시험)' );
		$defaults  = kplant_t4_defaults();
		$merged    = kplant_t4_with_option( array( 'exceptions' => array( '2026-12-31' => $exception ) ), static fn(): array => Store::config() );

		assert_same( $defaults['weekly'], $merged['weekly'], 'weekly' );
		$expected                                = $defaults;
		$expected['exceptions']['2026-12-31'] = $exception;
		assert_same( $expected, $merged, '나머지 키 전부' );
		assert_same( kplant_t4_closed( '원장 학회 참석(시험)' ), Rules::forDate( kplant_t4_day( '2026-12-31' ), $merged ) );
	}
);

test(
	'today(UTC 2026-11-16 15:30) → 2026-11-17(Asia/Seoul) — 서버가 UTC여도 KST 기준',
	function () {
		$today = Rules::today( new DateTimeImmutable( '2026-11-16 15:30:00', new DateTimeZone( 'UTC' ) ) );
		assert_same( '2026-11-17 00:00:00 Asia/Seoul', $today->format( 'Y-m-d H:i:s e' ) );
	}
);

// ── 추가: 기본 설정 키·규칙 우선순위 ───────────────────────────────

test(
	'today() 인자 없음 → 지금의 서울 날짜 자정(Asia/Seoul)',
	function () {
		$expected = ( new DateTimeImmutable( 'now', new DateTimeZone( 'Asia/Seoul' ) ) )->format( 'Y-m-d' );
		assert_same( $expected . ' 00:00:00 Asia/Seoul', Rules::today()->format( 'Y-m-d H:i:s e' ) );
	}
);

test(
	'기본 설정 키(계획 인터페이스) — weekly 1~7, holidayHours, closedWeekdays=[1], closeLastSunday=true, mondayHolidayPolicy=closed, exceptions, doctorsByDate, sundayDoctor=정헌종 원장, holidays',
	function () {
		$c       = kplant_t4_defaults();
		assert_same( array( 'weekly', 'holidayHours', 'closedWeekdays', 'closeLastSunday', 'mondayHolidayPolicy', 'exceptions', 'doctorsByDate', 'sundayDoctor', 'holidays' ), array_keys( $c ), '키 목록' );
		$weekday = kplant_t4_sessions( '09:00-13:00', '14:00-18:00' );
		$weekend = kplant_t4_sessions( '09:00-13:00' );
		assert_same( array( 1 => array(), 2 => $weekday, 3 => $weekday, 4 => $weekday, 5 => $weekday, 6 => $weekend, 7 => $weekend ), $c['weekly'], 'weekly' );
		assert_same( $weekend, $c['holidayHours'], 'holidayHours' );
		assert_same( array( 1 ), $c['closedWeekdays'], 'closedWeekdays' );
		assert_same( true, $c['closeLastSunday'], 'closeLastSunday' );
		assert_same( 'closed', $c['mondayHolidayPolicy'], 'mondayHolidayPolicy' );
		assert_same( array(), $c['exceptions'], 'exceptions' );
		assert_same( array(), $c['doctorsByDate'], 'doctorsByDate' );
		assert_same( '정헌종 원장', $c['sundayDoctor'], 'sundayDoctor(2026년 11·12월 진료시간표 일요일 칸)' );
		assert_same( true, is_array( $c['holidays'] ) && array() !== $c['holidays'], 'holidays' );
	}
);

test(
	'sundayDoctor 옵션 — 문자열이면 정리해 교체(빈 값 = 표시 안 함), 문자열 아님·UTF-8 아님은 기본값',
	function () {
		assert_same( '시험 원장', kplant_t4_config_with( array( 'sundayDoctor' => "  시험\t원장\n" ) )['sundayDoctor'], '제어문자·앞뒤 공백 정리' );
		assert_same( '', kplant_t4_config_with( array( 'sundayDoctor' => '' ) )['sundayDoctor'], '빈 값 보존(표시 안 함)' );
		assert_same( '', kplant_t4_config_with( array( 'sundayDoctor' => " \r\n" ) )['sundayDoctor'], '공백·줄바꿈만 = 빈 값' );
		foreach ( array( null, 5, true, array( '시험 원장' ), "\xC3\x28" ) as $i => $bad ) {
			assert_same( '정헌종 원장', kplant_t4_config_with( array( 'sundayDoctor' => $bad ) )['sundayDoctor'], "sundayDoctor 오류 #$i" );
		}
		assert_same( null, Store::sundayDoctor( array( 'x' ) ), 'Store::sundayDoctor 배열 거부' );
		assert_same( '정 원장', Store::sundayDoctor( "정\x00원장" ), 'Store::sundayDoctor NUL 정리' );
	}
);

test(
	'isLastSundayOfMonth — 다섯 번째·네 번째 마지막 일요일만 참',
	function () {
		$cases = array(
			'2026-11-29' => true,  // 11월 일요일 1·8·15·22·29
			'2026-11-22' => false,
			'2026-12-27' => true,  // 12월 일요일 6·13·20·27
			'2026-12-20' => false,
			'2026-11-30' => false, // 월요일
			'2026-11-28' => false, // 토요일(마지막 주)
			'2027-02-28' => true,  // 2월 일요일 7·14·21·28
			'2027-01-31' => true,
		);
		foreach ( $cases as $ymd => $expected ) {
			assert_same( $expected, Rules::isLastSundayOfMonth( kplant_t4_day( $ymd ) ), $ymd );
		}
	}
);

test(
	'월요일 공휴일(2026-03-02 대체공휴일(3·1절)) → 휴진(mondayHolidayPolicy=closed) / open 으로 바꾸면 공휴일 시간',
	function () {
		$c = kplant_t4_defaults();
		assert_same( kplant_t4_closed( '정기 휴진(월요일)' ), Rules::forDate( kplant_t4_day( '2026-03-02' ), $c ) );
		assert_same( kplant_t4_closed( '정기 휴진(월요일)' ), Rules::forDate( kplant_t4_day( '2026-08-17' ), $c ), '대체공휴일(광복절)' );

		$c['mondayHolidayPolicy'] = 'open';
		assert_same( kplant_t4_open( kplant_t4_sessions( '09:00-13:00' ), '대체공휴일(3·1절)' ), Rules::forDate( kplant_t4_day( '2026-03-02' ), $c ) );
		assert_same( kplant_t4_closed( '정기 휴진(월요일)' ), Rules::forDate( kplant_t4_day( '2026-11-16' ), $c ), '공휴일 아닌 월요일은 그대로 휴진' );
	}
);

test(
	'마지막주 일요일이 공휴일이어도 휴진이 우선(정기 휴진 > 공휴일 진료) / closeLastSunday=false 면 진료',
	function () {
		$c                           = kplant_t4_defaults();
		$c['holidays']['2026-11-29'] = '시험 공휴일';
		assert_same( kplant_t4_closed( '정기 휴진(마지막주 일요일)' ), Rules::forDate( kplant_t4_day( '2026-11-29' ), $c ) );

		$c['closeLastSunday'] = false;
		assert_same( kplant_t4_open( kplant_t4_sessions( '09:00-13:00' ), '시험 공휴일' ), Rules::forDate( kplant_t4_day( '2026-11-29' ), $c ) );
	}
);

test(
	'토요일 공휴일(2026-10-03 개천절) → 공휴일 시간 09:00~13:00',
	function () {
		assert_same( kplant_t4_open( kplant_t4_sessions( '09:00-13:00' ), '개천절' ), Rules::forDate( kplant_t4_day( '2026-10-03' ), kplant_t4_defaults() ) );
	}
);

test(
	'예외가 가장 우선 — 세션 예외는 휴진일(월요일·마지막 일요일)도 그 시간으로 진료, 휴진 예외의 사유가 없으면 "휴진"',
	function () {
		$c                             = kplant_t4_defaults();
		$c['exceptions']['2026-11-16'] = kplant_t4_sessions( '09:00-12:00' );
		$c['exceptions']['2026-11-29'] = kplant_t4_sessions( '10:00-12:00' );
		$c['exceptions']['2026-11-18'] = array( 'closed' => true );
		assert_same( kplant_t4_open( kplant_t4_sessions( '09:00-12:00' ) ), Rules::forDate( kplant_t4_day( '2026-11-16' ), $c ) );
		assert_same( kplant_t4_open( kplant_t4_sessions( '10:00-12:00' ) ), Rules::forDate( kplant_t4_day( '2026-11-29' ), $c ) );
		assert_same( kplant_t4_closed( '휴진' ), Rules::forDate( kplant_t4_day( '2026-11-18' ), $c ) );
	}
);

test(
	'forDate 는 어느 시간대의 시각을 받아도 서울 날짜로 판정(UTC 2026-11-16 15:30 = 서울 11-17 화)',
	function () {
		$instant = new DateTimeImmutable( '2026-11-16 15:30:00', new DateTimeZone( 'UTC' ) );
		assert_same( kplant_t4_open( kplant_t4_sessions( '09:00-13:00', '14:00-18:00' ) ), Rules::forDate( $instant, kplant_t4_defaults() ) );
		assert_same( true, Rules::isLastSundayOfMonth( new DateTimeImmutable( '2026-11-28 15:30:00', new DateTimeZone( 'UTC' ) ) ), 'UTC 11-28 15:30 = 서울 11-29' );
	}
);

test(
	'doctorsByDate — 진료일엔 담당 의사, 휴진일엔 null',
	function () {
		$c                  = kplant_t4_defaults();
		$c['doctorsByDate'] = array( '2026-11-17' => '시험 원장', '2026-11-16' => '시험 원장' );
		assert_same( kplant_t4_open( kplant_t4_sessions( '09:00-13:00', '14:00-18:00' ), null, '시험 원장' ), Rules::forDate( kplant_t4_day( '2026-11-17' ), $c ) );
		assert_same( kplant_t4_closed( '정기 휴진(월요일)' ), Rules::forDate( kplant_t4_day( '2026-11-16' ), $c ) );
	}
);

test(
	'깊은 병합 규칙 — 목록(세션·closedWeekdays)은 통째로 교체, 빈 맵은 기본값 유지, 배열 아닌 옵션은 무시',
	function () {
		$defaults = kplant_t4_defaults();

		$c = kplant_t4_with_option( array( 'weekly' => array( 2 => kplant_t4_sessions( '10:00-16:00' ), 3 => array() ) ), static fn(): array => Store::config() );
		assert_same( kplant_t4_sessions( '10:00-16:00' ), $c['weekly'][2], '화요일 세션은 1개로 교체(기본 2개와 섞이지 않음)' );
		assert_same( array(), $c['weekly'][3], '수요일 빈 목록 = 휴진' );
		assert_same( $defaults['weekly'][4], $c['weekly'][4], '목요일 기본값' );
		assert_same( kplant_t4_closed( '정기 휴진(수요일)' ), Rules::forDate( kplant_t4_day( '2026-11-18' ), $c ) );

		$c = kplant_t4_with_option( array( 'closedWeekdays' => array() ), static fn(): array => Store::config() );
		assert_same( array(), $c['closedWeekdays'], 'closedWeekdays 빈 목록으로 교체' );

		$c = kplant_t4_with_option( array( 'weekly' => array(), 'holidays' => array( '2027-03-03' => '시험 임시공휴일' ) ), static fn(): array => Store::config() );
		assert_same( $defaults['weekly'], $c['weekly'], '빈 weekly 는 기본값 유지' );
		assert_same( '시험 임시공휴일', $c['holidays']['2027-03-03'] ?? null, '옵션 공휴일 추가' );
		assert_same( count( $defaults['holidays'] ) + 1, count( $c['holidays'] ), '기본 공휴일 유지' );

		assert_same( $defaults, kplant_t4_with_option( 'garbage', static fn(): array => Store::config() ), '배열 아닌 옵션' );
	}
);

// ── 옵션 형식 검증(Codex 교차 검증 M1): 잘못된 부분만 기본값으로 복구 ─────────

/** 옵션 $value 로 Store::config() 를 읽는다. */
function kplant_t4_config_with( mixed $value ): array {
	return kplant_t4_with_option( $value, static fn(): array => Store::config() );
}

test(
	'M1 재현 3건 — 중첩 값이 잘못돼도 기본값으로 복구(경고 없음): weekly 문자열 / 세션 from 배열 / closeLastSunday null',
	function () {
		$defaults = kplant_t4_defaults();
		$weekday  = kplant_t4_open( kplant_t4_sessions( '09:00-13:00', '14:00-18:00' ) );

		$c = kplant_t4_config_with( array( 'weekly' => 'garbage' ) );
		assert_same( $defaults['weekly'], $c['weekly'], "weekly='garbage'" );
		assert_same( $weekday, Rules::forDate( kplant_t4_day( '2026-11-17' ), $c ), "weekly='garbage' → 11-17 화 진료" );

		$c = kplant_t4_config_with( array( 'weekly' => array( 2 => array( array( 'from' => array(), 'to' => '13:00' ) ) ) ) );
		assert_same( $defaults['weekly'], $c['weekly'], 'from=[] 세션' );
		assert_same( $weekday, Rules::forDate( kplant_t4_day( '2026-11-17' ), $c ), 'from=[] → 화요일 기본 시간' );

		$c = kplant_t4_config_with( array( 'closeLastSunday' => null ) );
		assert_same( true, $c['closeLastSunday'], 'closeLastSunday=null' );
		assert_same( kplant_t4_closed( '정기 휴진(마지막주 일요일)' ), Rules::forDate( kplant_t4_day( '2026-11-29' ), $c ), 'closeLastSunday=null → 11-29 휴진' );
	}
);

test(
	'정상적인 빈 세션 목록([])과 false 는 보존 — 수요일 휴진·공휴일 휴진·정기 휴진 요일 없음·마지막 일요일 진료',
	function () {
		$c = kplant_t4_config_with(
			array(
				'weekly'          => array( 3 => array() ),
				'holidayHours'    => array(),
				'closedWeekdays'  => array(),
				'closeLastSunday' => false,
			)
		);
		assert_same( array(), $c['weekly'][3], 'weekly[3]' );
		assert_same( array(), $c['holidayHours'], 'holidayHours' );
		assert_same( array(), $c['closedWeekdays'], 'closedWeekdays' );
		assert_same( false, $c['closeLastSunday'], 'closeLastSunday' );
		assert_same( kplant_t4_closed( '정기 휴진(수요일)' ), Rules::forDate( kplant_t4_day( '2026-11-18' ), $c ) );
		assert_same( kplant_t4_closed( '공휴일 휴진(기독탄신일)' ), Rules::forDate( kplant_t4_day( '2026-12-25' ), $c ) );
		assert_same( kplant_t4_open( kplant_t4_sessions( '09:00-13:00' ) ), Rules::forDate( kplant_t4_day( '2026-11-29' ), $c ), '마지막 일요일 진료' );
		assert_same( kplant_t4_closed( '정기 휴진(월요일)' ), Rules::forDate( kplant_t4_day( '2026-11-16' ), $c ), '월요일은 weekly[1]=[] 로 여전히 휴진' );
	}
);

test(
	'키별 형식 오류는 그 부분만 기본값 — 세션(HH:MM·from<to·목록), closedWeekdays(1~7 정수), closeLastSunday(bool), mondayHolidayPolicy(closed|open)',
	function () {
		$d = kplant_t4_defaults();

		$bad_sessions = array(
			'from 형식'       => array( array( 'from' => '9:00', 'to' => '13:00' ) ),
			'시 범위'         => array( array( 'from' => '09:00', 'to' => '24:00' ) ),
			'분 범위'         => array( array( 'from' => '09:60', 'to' => '13:00' ) ),
			'from=to'         => array( array( 'from' => '13:00', 'to' => '13:00' ) ),
			'from>to'         => array( array( 'from' => '14:00', 'to' => '13:00' ) ),
			'to 없음'         => array( array( 'from' => '09:00' ) ),
			'to 숫자'         => array( array( 'from' => '09:00', 'to' => 1300 ) ),
			'세션이 문자열'   => array( '09:00-13:00' ),
			'목록 아님'       => array( 'am' => array( 'from' => '09:00', 'to' => '13:00' ) ),
			'일부만 잘못됨'   => array( array( 'from' => '09:00', 'to' => '12:00' ), array( 'from' => 'x', 'to' => '18:00' ) ),
			'문자열'          => '09:00-13:00',
		);
		foreach ( $bad_sessions as $label => $bad ) {
			$c = kplant_t4_config_with( array( 'weekly' => array( 2 => $bad ), 'holidayHours' => $bad ) );
			assert_same( $d['weekly'], $c['weekly'], "weekly[2] $label" );
			assert_same( $d['holidayHours'], $c['holidayHours'], "holidayHours $label" );
		}

		$c = kplant_t4_config_with( array( 'weekly' => array( 2 => kplant_t4_sessions( '10:00-16:00' ), 4 => 'x', 8 => kplant_t4_sessions( '09:00-10:00' ), 0 => array() ) ) );
		assert_same( kplant_t4_sessions( '10:00-16:00' ), $c['weekly'][2], '정상 요일은 반영' );
		assert_same( $d['weekly'][4], $c['weekly'][4], '잘못된 요일 값만 기본값' );
		assert_same( array( 1, 2, 3, 4, 5, 6, 7 ), array_keys( $c['weekly'] ), '요일 키 1~7 만' );

		foreach ( array( 'x', array( 0 ), array( 8 ), array( '1' ), array( 1.0 ), array( 'a' => 1 ), array( array( 1 ) ), null ) as $i => $bad ) {
			assert_same( array( 1 ), kplant_t4_config_with( array( 'closedWeekdays' => $bad ) )['closedWeekdays'], "closedWeekdays 오류 #$i" );
		}
		assert_same( array( 1, 3 ), kplant_t4_config_with( array( 'closedWeekdays' => array( 1, 3, 3 ) ) )['closedWeekdays'], 'closedWeekdays 정상(중복 제거)' );

		foreach ( array( 'yes', 1, 0, '', array() ) as $i => $bad ) {
			assert_same( true, kplant_t4_config_with( array( 'closeLastSunday' => $bad ) )['closeLastSunday'], "closeLastSunday 오류 #$i" );
		}

		foreach ( array( 'maybe', 'OPEN', null, true, array( 'open' ) ) as $i => $bad ) {
			assert_same( 'closed', kplant_t4_config_with( array( 'mondayHolidayPolicy' => $bad ) )['mondayHolidayPolicy'], "mondayHolidayPolicy 오류 #$i" );
		}
		assert_same( 'open', kplant_t4_config_with( array( 'mondayHolidayPolicy' => 'open' ) )['mondayHolidayPolicy'], 'mondayHolidayPolicy=open' );
	}
);

test(
	'날짜 맵(exceptions·doctorsByDate·holidays)은 잘못된 항목만 버림, 모르는 최상위 키는 버림',
	function () {
		$d = kplant_t4_defaults();
		$c = kplant_t4_config_with(
			array(
				'exceptions'    => array(
					'2026-12-31' => array( 'closed' => true, 'reason' => '시험 사유', 'extra' => 1 ),
					'2026-12-30' => kplant_t4_sessions( '09:00-12:00' ),
					'2026-12-29' => array(),                                  // 빈 목록 = 그날 휴진(정상)
					'2026-12-28' => array( 'closed' => true ),                // 사유 없음 = 정상('휴진')
					'2026-13-01' => array( 'closed' => true, 'reason' => 'x' ), // 없는 날짜
					'26-12-31'   => array( 'closed' => true, 'reason' => 'x' ),
					'2026-12-24' => array( 'closed' => 'yes', 'reason' => 'x' ),
					'2026-12-23' => array( 'closed' => true, 'reason' => array() ),
					'2026-12-22' => array( 'closed' => false ),
					'2026-12-21' => array( array( 'from' => '13:00', 'to' => '09:00' ) ),
					'2026-12-20' => 'closed',
				),
				'doctorsByDate' => array( '2026-11-17' => '시험 원장', '2026-11-18' => 5, '2026-11-19' => '', '2026-02-30' => '시험 원장' ),
				'holidays'      => array( '2027-03-03' => '시험 임시공휴일', '2027-02-30' => 'x', '2027-03-04' => '', '2027-03-05' => array() ),
				'foo'           => 'bar',
			)
		);
		assert_same(
			array(
				'2026-12-31' => array( 'closed' => true, 'reason' => '시험 사유' ),
				'2026-12-30' => kplant_t4_sessions( '09:00-12:00' ),
				'2026-12-29' => array(),
				'2026-12-28' => array( 'closed' => true, 'reason' => '' ),
			),
			$c['exceptions'],
			'exceptions'
		);
		assert_same( kplant_t4_closed( '휴진' ), Rules::forDate( kplant_t4_day( '2026-12-29' ), $c ), '빈 목록 예외' );
		assert_same( kplant_t4_closed( '휴진' ), Rules::forDate( kplant_t4_day( '2026-12-28' ), $c ), '사유 없는 휴진 예외' );
		assert_same( array( '2026-11-17' => '시험 원장' ), $c['doctorsByDate'], 'doctorsByDate' );
		assert_same( '시험 임시공휴일', $c['holidays']['2027-03-03'] ?? null, '정상 공휴일 추가' );
		assert_same( count( $d['holidays'] ) + 1, count( $c['holidays'] ), '잘못된 공휴일 버림' );
		assert_same( array_keys( $d ), array_keys( $c ), '최상위 키는 기본값과 같다(foo 버림)' );

		foreach ( array( 'x', array( array( 'closed' => true ) ) ) as $i => $bad ) {
			assert_same( array(), kplant_t4_config_with( array( 'exceptions' => $bad, 'doctorsByDate' => $bad, 'holidays' => $bad ) )['exceptions'], "exceptions 맵 아님 #$i" );
		}
	}
);

// ── 옵션 문자열 검증(Codex 재확인 M2): NUL·끝 줄바꿈·제어문자 ─────────────

test(
	'M2 — 세 날짜 맵 키에 NUL·끝 줄바꿈·전각 숫자가 있어도 Store::config() 가 멈추지 않고 그 항목만 버림',
	function () {
		$bad_keys = array( "2026-11-17\0", "2026-11-17\n", "2026-11-17\0junk", ' 2026-11-17', '２０２６-11-17', '2026-11-17 ' );
		foreach ( $bad_keys as $i => $bad ) {
			$c = kplant_t4_config_with(
				array(
					'exceptions'    => array( $bad => array( 'closed' => true, 'reason' => 'x' ), '2026-11-18' => array( 'closed' => true, 'reason' => '정상' ) ),
					'doctorsByDate' => array( $bad => '시험 원장', '2026-11-18' => '정상 원장' ),
					'holidays'      => array( $bad => '시험 공휴일', '2027-03-03' => '정상 공휴일' ),
				)
			);
			assert_same( array( '2026-11-18' => array( 'closed' => true, 'reason' => '정상' ) ), $c['exceptions'], "exceptions 키 #$i" );
			assert_same( array( '2026-11-18' => '정상 원장' ), $c['doctorsByDate'], "doctorsByDate 키 #$i" );
			assert_same( count( kplant_t4_defaults()['holidays'] ) + 1, count( $c['holidays'] ), "holidays 키 #$i" );
			assert_same( kplant_t4_open( kplant_t4_sessions( '09:00-13:00', '14:00-18:00' ) ), Rules::forDate( kplant_t4_day( '2026-11-17' ), $c ), "11-17 그대로 진료 #$i" );
		}
	}
);

test(
	'M2 — 시간·정책 문자열의 끝 줄바꿈·NUL 은 형식 오류(기본값 유지)',
	function () {
		$d = kplant_t4_defaults();
		foreach ( array( "09:00\n", "09:00\0", "09:00\r\n", '09:00 ' ) as $i => $bad ) {
			$c = kplant_t4_config_with( array( 'weekly' => array( 2 => array( array( 'from' => $bad, 'to' => '13:00' ) ) ), 'holidayHours' => array( array( 'from' => '08:00', 'to' => $bad ) ) ) );
			assert_same( $d['weekly'], $c['weekly'], "weekly from #$i" );
			assert_same( $d['holidayHours'], $c['holidayHours'], "holidayHours to #$i" );
		}
		foreach ( array( "open\n", "open\0", ' open', "open\r" ) as $i => $bad ) {
			assert_same( 'closed', kplant_t4_config_with( array( 'mondayHolidayPolicy' => $bad ) )['mondayHolidayPolicy'], "mondayHolidayPolicy #$i" );
		}
	}
);

/**
 * 옵션 값을 DB 를 거치지 않고 pre_option 필터로 넣어 Store::config() 를 읽는다.
 * 잘못된 UTF-8 이 든 값은 update_option 이 저장을 거부하므로(실측: false 반환·저장 안 됨) 이 길로만 시험할 수 있다
 * — 객체 캐시·다른 플러그인 필터가 같은 값을 넣는 경우에 해당한다.
 */
function kplant_t4_config_filtered( array $value ): array {
	$filter = static fn(): array => $value;
	add_filter( 'pre_option_kplant_hours', $filter );
	try {
		return Store::config();
	} finally {
		remove_filter( 'pre_option_kplant_hours', $filter );
	}
}

test(
	'M2 — 사유·의사·공휴일 이름의 제어문자는 공백으로 바꾸고 항목은 유지, 제어문자뿐이면 사유는 비우고(휴진 유지) 이름 항목은 버림',
	function () {
		$c = kplant_t4_config_with(
			array(
				'exceptions'    => array(
					'2026-12-31' => array( 'closed' => true, 'reason' => "학회\n참석\0(시험)\x7F" ),
					'2026-12-29' => array( 'closed' => true, 'reason' => "\n\t\0" ),
				),
				'doctorsByDate' => array( '2026-11-17' => "시험\t원장\n", '2026-11-19' => "\r\n" ),
				'holidays'      => array( '2027-03-03' => "임시\r\n공휴일", '2027-03-05' => "\0" ),
			)
		);
		assert_same(
			array(
				'2026-12-31' => array( 'closed' => true, 'reason' => '학회 참석 (시험)' ),
				'2026-12-29' => array( 'closed' => true, 'reason' => '' ),
			),
			$c['exceptions'],
			'exceptions reason'
		);
		assert_same( kplant_t4_closed( '학회 참석 (시험)' ), Rules::forDate( kplant_t4_day( '2026-12-31' ), $c ) );
		assert_same( kplant_t4_closed( '휴진' ), Rules::forDate( kplant_t4_day( '2026-12-29' ), $c ), '제어문자뿐인 사유 → 휴진은 유지' );
		assert_same( array( '2026-11-17' => '시험 원장' ), $c['doctorsByDate'], 'doctorsByDate 값' );
		assert_same( '임시 공휴일', $c['holidays']['2027-03-03'] ?? null, 'holidays 이름' );
		assert_same( false, isset( $c['holidays']['2027-03-05'] ), '제어문자뿐인 공휴일 이름은 버림' );
	}
);

test(
	'M2 — 잘못된 UTF-8(필터·캐시로 들어온 값): 사유는 비우고 휴진 유지, 의사·공휴일 이름 항목은 버림',
	function () {
		$c = kplant_t4_config_filtered(
			array(
				'exceptions'    => array( '2026-12-30' => array( 'closed' => true, 'reason' => "\xFF\xFE" ) ),
				'doctorsByDate' => array( '2026-11-17' => '정상 원장', '2026-11-18' => "\xC3\x28" ),
				'holidays'      => array( '2027-03-03' => '정상 공휴일', '2027-03-04' => "\xFF" ),
			)
		);
		assert_same( array( '2026-12-30' => array( 'closed' => true, 'reason' => '' ) ), $c['exceptions'], 'exceptions' );
		assert_same( kplant_t4_closed( '휴진' ), Rules::forDate( kplant_t4_day( '2026-12-30' ), $c ) );
		assert_same( array( '2026-11-17' => '정상 원장' ), $c['doctorsByDate'], 'doctorsByDate' );
		assert_same( array( '정상 공휴일', null ), array( $c['holidays']['2027-03-03'] ?? null, $c['holidays']['2027-03-04'] ?? null ), 'holidays' );
	}
);

test(
	'config/holidays.php — 2026년 22일·2027년 24일(관보 월력요항 + 2026 노동절·제헌절), 키 정렬·형식',
	function () {
		$h = kplant_t4_defaults()['holidays'];
		$keys = array_keys( $h );
		$sorted = $keys;
		sort( $sorted );
		assert_same( $sorted, $keys, '날짜순 정렬' );
		foreach ( $h as $ymd => $name ) {
			$d = DateTimeImmutable::createFromFormat( '!Y-m-d', (string) $ymd, new DateTimeZone( 'Asia/Seoul' ) );
			assert_same( true, false !== $d && $d->format( 'Y-m-d' ) === $ymd, "날짜 형식 $ymd" );
			assert_same( true, is_string( $name ) && '' !== $name, "이름 $ymd" );
		}
		$per_year = array_count_values( array_map( static fn( $k ): string => substr( (string) $k, 0, 4 ), $keys ) );
		assert_same( array( '2026' => 22, '2027' => 24 ), $per_year, '연도별 일수' );

		$spot = array(
			'2026-02-17' => '설날',
			'2026-03-02' => '대체공휴일(3·1절)',
			'2026-05-01' => '노동절',
			'2026-06-03' => '전국동시지방선거',
			'2026-07-17' => '제헌절',
			'2026-09-25' => '추석',
			'2026-10-05' => '대체공휴일(개천절)',
			'2027-02-09' => '대체공휴일(설날)',
			'2027-05-03' => '대체공휴일(노동절)',
			'2027-07-19' => '대체공휴일(제헌절)',
			'2027-12-27' => '대체공휴일(기독탄신일)',
		);
		foreach ( $spot as $ymd => $name ) {
			assert_same( $name, $h[ $ymd ] ?? null, $ymd );
		}
	}
);

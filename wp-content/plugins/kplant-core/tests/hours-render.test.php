<?php
/**
 * Task 5 — 진료시간 표·오늘 진료 바 문구(Render), 시험용 현재 시각 필터(kplant_now → Rules::now/today),
 * 관리자 저장 검증에 쓰는 Store::exceptions(). `pnpm test:php`
 *
 * 문구 규칙(코디네이터 결정 2026-11-12):
 *  - 바: 진료일 '오늘 진료 {첫 시작}~{마지막 끝}' + 세션 사이 빈 시간이 있으면 ' (점심 {끝}~{다음 시작})'.
 *        휴진일 '오늘 휴진 · {reason}'(사유 없으면 '오늘 휴진'). 공휴일 진료일엔 공휴일명을 쓰지 않는다.
 *  - 표: 같은 세션을 가진 요일을 묶는다(설정에서 계산). 휴진 줄 '매주 월요일 · 매월 마지막주 일요일'.
 * 옵션 kplant_hours 는 건드리지 않는다(pre_option 필터로 '옵션 없음'을 흉내).
 */

use Kplant\Core\Hours\Render;
use Kplant\Core\Hours\Rules;
use Kplant\Core\Hours\Store;

/** 옵션이 없을 때의 설정(기본값) — DB 를 쓰지 않는다. */
function kplant_t5_defaults(): array {
	$none = static fn(): array => array();
	add_filter( 'pre_option_kplant_hours', $none );
	try {
		return Store::config();
	} finally {
		remove_filter( 'pre_option_kplant_hours', $none );
	}
}

/** '09:00-13:00' 형식 → list<array{from, to}> */
function kplant_t5_sessions( string ...$ranges ): array {
	return array_map(
		static function ( string $r ): array {
			[ $from, $to ] = explode( '-', $r );
			return array( 'from' => $from, 'to' => $to );
		},
		$ranges
	);
}

/** kplant_now 필터를 $value 로 두고 $fn 실행 뒤 걷어낸다. */
function kplant_t5_with_now( mixed $value, callable $fn ): mixed {
	$filter = static fn() => $value;
	add_filter( 'kplant_now', $filter );
	try {
		return $fn();
	} finally {
		remove_filter( 'kplant_now', $filter );
	}
}

function kplant_t5_kst( string $datetime ): DateTimeImmutable {
	return new DateTimeImmutable( $datetime, new DateTimeZone( 'Asia/Seoul' ) );
}

// ── 시험용 현재 시각(kplant_now) ─────────────────────────────────────

test(
	'필터 kplant_now 가 DateTimeImmutable 을 주면 Rules::now()·today()가 그 시각(서울 날짜)을 쓴다',
	function () {
		kplant_t5_with_now(
			kplant_t5_kst( '2026-11-29 10:00' ),
			static function (): void {
				assert_same( '2026-11-29 10:00', Rules::now()->setTimezone( new DateTimeZone( 'Asia/Seoul' ) )->format( 'Y-m-d H:i' ) );
				assert_same( '2026-11-29 00:00 Asia/Seoul', Rules::today()->format( 'Y-m-d H:i e' ) );
			}
		);
		// UTC 11-16 15:30 = KST 11-17 00:30
		kplant_t5_with_now(
			new DateTimeImmutable( '2026-11-16 15:30', new DateTimeZone( 'UTC' ) ),
			static fn() => assert_same( '2026-11-17', Rules::today()->format( 'Y-m-d' ) )
		);
	}
);

test(
	'필터 kplant_now 값이 DateTimeImmutable 이 아니면(문자열·DateTime·null) 실제 시각',
	function () {
		foreach ( array( '2026-11-29 10:00', new DateTime( '2026-11-29 10:00' ), null, 0 ) as $bad ) {
			$now = kplant_t5_with_now( $bad, static fn() => Rules::now() );
			assert_same( true, abs( $now->getTimestamp() - time() ) <= 5, '실제 시각 ' . var_export( is_object( $bad ) ? get_class( $bad ) : $bad, true ) );
		}
		$today = Rules::today();
		assert_same( ( new DateTimeImmutable( 'now', new DateTimeZone( 'Asia/Seoul' ) ) )->format( 'Y-m-d' ), $today->format( 'Y-m-d' ), '필터 없음 = 서울 오늘' );
	}
);

// ── Store::exceptions(관리자 저장 전 검증 = config()와 같은 규칙) ─────────

test(
	'Store::exceptions — 맞는 날짜 항목만 남기고(세션 목록·{closed, reason}) 틀린 항목은 버린다',
	function () {
		$in  = array(
			'2026-12-31'   => array( 'closed' => true, 'reason' => "  연말\n휴진 " ),
			'2026-12-24'   => kplant_t5_sessions( '09:00-13:00' ),
			'2026-12-23'   => array( 'closed' => true ),
			'2026-13-01'   => array( 'closed' => true, 'reason' => '없는 날' ),
			'2026/12/30'   => array( 'closed' => true, 'reason' => '구분자' ),
			"2026-12-29\n" => array( 'closed' => true, 'reason' => '줄바꿈' ),
			'2026-12-28'   => kplant_t5_sessions( '9:00-13:00' ),
			'2026-12-27'   => kplant_t5_sessions( '14:00-13:00' ),
			'2026-12-26'   => array( 'closed' => 'yes' ),
			'2026-12-22'   => array( 'closed' => true, 'reason' => array( 'x' ) ),
		);
		$out = Store::exceptions( $in );
		assert_same(
			array(
				'2026-12-31' => array( 'closed' => true, 'reason' => '연말 휴진' ),
				'2026-12-24' => kplant_t5_sessions( '09:00-13:00' ),
				'2026-12-23' => array( 'closed' => true, 'reason' => '' ),
			),
			$out
		);
		assert_same( array(), Store::exceptions( 'x' ), '배열 아님' );
		assert_same( array(), Store::exceptions( null ), 'null' );
	}
);

test(
	'Store::config()의 exceptions 는 Store::exceptions()와 같은 결과(같은 검증)',
	function () {
		$raw    = array(
			'2026-12-31' => array( 'closed' => true, 'reason' => '연말' ),
			'2026-02-30' => array( 'closed' => true ),
			'2026-12-24' => kplant_t5_sessions( '09:00-13:00', '14:00-24:00' ),
		);
		$option = static fn(): array => array( 'exceptions' => $raw );
		add_filter( 'pre_option_kplant_hours', $option );
		try {
			assert_same( Store::exceptions( $raw ), Store::config()['exceptions'] );
		} finally {
			remove_filter( 'pre_option_kplant_hours', $option );
		}
	}
);

// ── 오늘 진료 바 문구 ─────────────────────────────────────────────

test(
	'바 문구 — 진료일(점심 있음·없음), 휴진일(사유·사유 없음), 공휴일 진료일(공휴일명 없음)',
	function () {
		$config = kplant_t5_defaults();
		$text   = static fn( string $ymd, array $config ): string => Render::todayText( Rules::forDate( kplant_t5_kst( $ymd ), $config ) );
		assert_same( '오늘 진료 09:00~18:00 (점심 13:00~14:00)', $text( '2026-11-17', $config ) );
		assert_same( '오늘 진료 09:00~13:00', $text( '2026-11-22', $config ) );
		assert_same( '오늘 휴진 · 정기 휴진(마지막주 일요일)', $text( '2026-11-29', $config ) );
		assert_same( '오늘 휴진 · 정기 휴진(월요일)', $text( '2026-11-16', $config ) );
		assert_same( '오늘 진료 09:00~13:00', $text( '2026-12-25', $config ), '기독탄신일(금) — 공휴일명 없음' );

		$config['exceptions']['2026-12-31'] = array( 'closed' => true, 'reason' => '' );
		$config['exceptions']['2026-12-30'] = array( 'closed' => true, 'reason' => '원장님 학회' );
		$config['exceptions']['2026-12-29'] = array();
		assert_same( '오늘 휴진', $text( '2026-12-31', $config ), '사유 없는 임시 휴진' );
		assert_same( '오늘 휴진 · 원장님 학회', $text( '2026-12-30', $config ) );
		assert_same( '오늘 휴진', $text( '2026-12-29', $config ), '빈 세션 목록 예외 = 사유 없는 휴진' );
	}
);

test(
	'시간 문구 — 세션 정렬·겹침 합치기, 빈 시간 1개 = 점심, 2개 이상 = 휴게',
	function () {
		assert_same( '09:00~18:00 (점심 13:00~14:00)', Render::span( kplant_t5_sessions( '14:00-18:00', '09:00-13:00' ) ), '순서 뒤바뀜' );
		assert_same( '09:00~18:00', Render::span( kplant_t5_sessions( '09:00-13:00', '13:00-18:00' ) ), '맞닿음 = 빈 시간 없음' );
		assert_same( '09:00~18:00', Render::span( kplant_t5_sessions( '09:00-14:00', '12:00-18:00' ) ), '겹침' );
		assert_same( '09:00~18:00 (휴게 12:00~13:00 · 15:00~15:30)', Render::span( kplant_t5_sessions( '09:00-12:00', '13:00-15:00', '15:30-18:00' ) ) );
		assert_same( '', Render::span( array() ) );
	}
);

// ── 진료시간 표(요일 묶음 — 설정에서 계산) ─────────────────────────────

test(
	'표 — 기본값: 화~금 / 토·일·공휴일 / 휴진 매주 월요일 · 매월 마지막주 일요일',
	function () {
		assert_same(
			array(
				array( '화~금', '09:00~18:00 (점심 13:00~14:00)' ),
				array( '토·일·공휴일', '09:00~13:00' ),
				array( '휴진', '매주 월요일(공휴일 포함) · 매월 마지막주 일요일' ),
			),
			Render::weeklyRows( kplant_t5_defaults() )
		);
	}
);

test(
	'표 — 설정이 바뀌면 묶음도 다시 계산(떨어진 요일·다른 토요일·공휴일 휴진·휴진 요일 여럿·마지막주 일요일 끔)',
	function () {
		$config                    = kplant_t5_defaults();
		$config['closedWeekdays']  = array( 1, 3 );
		$config['weekly'][6]       = kplant_t5_sessions( '09:00-12:00' );
		$config['holidayHours']    = array();
		$config['closeLastSunday'] = false;
		assert_same(
			array(
				array( '화·목·금', '09:00~18:00 (점심 13:00~14:00)' ),
				array( '토', '09:00~12:00' ),
				array( '일', '09:00~13:00' ),
				array( '휴진', '매주 월·수요일 · 공휴일' ),
			),
			Render::weeklyRows( $config )
		);
	}
);

test(
	'표 — 공휴일 시간이 어느 요일과도 다르면 따로 줄, 일요일이 휴진 요일(closedWeekdays)이면 마지막주 일요일은 쓰지 않음, 월요일 진료',
	function () {
		$config                   = kplant_t5_defaults();
		$config['holidayHours']   = kplant_t5_sessions( '10:00-12:00' );
		$config['weekly'][7]      = array();
		$config['closedWeekdays'] = array( 7 );
		$config['weekly'][1]      = kplant_t5_sessions( '09:00-13:00', '14:00-18:00' );
		assert_same(
			array(
				array( '월~금', '09:00~18:00 (점심 13:00~14:00)' ),
				array( '토', '09:00~13:00' ),
				array( '공휴일', '10:00~12:00' ),
				array( '휴진', '매주 일요일(공휴일 포함)' ),
			),
			Render::weeklyRows( $config )
		);
	}
);

// ── 표의 휴진 줄은 Rules 의 공휴일 판정과 같아야 한다(Codex M1, 2026-11-12) ─────────────
// Rules: 휴진 요일(closedWeekdays)이 공휴일이면 휴진 — 단 월요일이고 mondayHolidayPolicy='open'이면 공휴일 시간으로 진료.
//        세션이 비었을 뿐 휴진 요일이 아닌 요일은 공휴일이면 공휴일 시간으로 진료(공휴일 판정이 요일 시간보다 먼저).

test(
	'표 — mondayHolidayPolicy=closed(기본): 2027-03-01(월·3·1절) 휴진, 휴진 줄 "매주 월요일 · 매월 마지막주 일요일" 그대로',
	function () {
		$config = kplant_t5_defaults();
		assert_same( 'closed', $config['mondayHolidayPolicy'] );
		assert_same( false, Rules::forDate( kplant_t5_kst( '2027-03-01' ), $config )['open'], 'Rules: 월요일 공휴일 휴진' );
		assert_same( array( '휴진', '매주 월요일(공휴일 포함) · 매월 마지막주 일요일' ), Render::weeklyRows( $config )[2] );
	}
);

test(
	'표 — mondayHolidayPolicy=open: 2027-03-01(월·3·1절) 공휴일 시간 진료와 같게 휴진 줄 "매주 월요일(공휴일이면 공휴일 진료시간)"',
	function () {
		$config                        = kplant_t5_defaults();
		$config['mondayHolidayPolicy'] = 'open';
		assert_same( kplant_t5_sessions( '09:00-13:00' ), Rules::forDate( kplant_t5_kst( '2027-03-01' ), $config )['sessions'], 'Rules: 월요일 공휴일 진료' );
		assert_same( false, Rules::forDate( kplant_t5_kst( '2027-03-08' ), $config )['open'], 'Rules: 공휴일 아닌 월요일은 휴진' );
		assert_same(
			array(
				array( '화~금', '09:00~18:00 (점심 13:00~14:00)' ),
				array( '토·일·공휴일', '09:00~13:00' ),
				array( '휴진', '매주 월요일(공휴일이면 공휴일 진료시간) · 매월 마지막주 일요일' ),
			),
			Render::weeklyRows( $config )
		);
	}
);

test(
	'표 — mondayHolidayPolicy=open 이어도 공휴일 시간이 없으면(공휴일 휴진) 월요일에 단서를 붙이지 않는다',
	function () {
		$config                        = kplant_t5_defaults();
		$config['mondayHolidayPolicy'] = 'open';
		$config['holidayHours']        = array();
		assert_same( false, Rules::forDate( kplant_t5_kst( '2027-03-01' ), $config )['open'], 'Rules: 공휴일 휴진' );
		assert_same( array( '휴진', '매주 월요일 · 매월 마지막주 일요일 · 공휴일' ), Render::weeklyRows( $config )[2] );
	}
);

test(
	'표 — 휴진 요일이 아니고 세션만 빈 요일(수)은 공휴일이면 공휴일 시간 진료 → 단서, 휴진 요일(월)은 단서 없음, 요일순',
	function () {
		$config              = kplant_t5_defaults();
		$config['weekly'][3] = array();
		assert_same( kplant_t5_sessions( '09:00-13:00' ), Rules::forDate( kplant_t5_kst( '2026-06-03' ), $config )['sessions'], 'Rules: 수요일 공휴일(지방선거) 진료' );
		assert_same( false, Rules::forDate( kplant_t5_kst( '2026-06-10' ), $config )['open'], 'Rules: 평 수요일 휴진' );
		assert_same(
			array(
				array( '화·목·금', '09:00~18:00 (점심 13:00~14:00)' ),
				array( '토·일·공휴일', '09:00~13:00' ),
				array( '휴진', '매주 월요일(공휴일 포함) · 매주 수요일(공휴일이면 공휴일 진료시간) · 매월 마지막주 일요일' ),
			),
			Render::weeklyRows( $config )
		);
	}
);

test(
	'표 — 일요일이 세션만 비어 있으면(휴진 요일 아님) 공휴일 단서를 달고, 마지막주 일요일은 공휴일이어도 휴진이라 그 줄을 남긴다',
	function () {
		$config                   = kplant_t5_defaults();
		$config['weekly'][7]      = array();
		$config['closedWeekdays'] = array();
		$config['weekly'][1]      = kplant_t5_sessions( '09:00-13:00', '14:00-18:00' );
		assert_same(
			array( '휴진', '매주 일요일(공휴일이면 공휴일 진료시간) · 매월 마지막주 일요일' ),
			Render::weeklyRows( $config )[2]
		);
	}
);

test(
	'표 — 예정된 날짜별 예외: 오늘 이후만, 날짜순, "12월 31일(목) 휴진 · 사유" / 임시 진료시간',
	function () {
		$config               = kplant_t5_defaults();
		$config['exceptions'] = array(
			'2026-12-31' => array( 'closed' => true, 'reason' => '연말 휴진' ),
			'2026-12-24' => kplant_t5_sessions( '09:00-13:00' ),
			'2026-12-20' => array( 'closed' => true, 'reason' => '' ),
			'2026-12-19' => array( 'closed' => true, 'reason' => '지난 날' ),
		);
		assert_same(
			array(
				array( '12월 20일(일)', '휴진' ),
				array( '12월 24일(목)', '09:00~13:00' ),
				array( '12월 31일(목)', '휴진 · 연말 휴진' ),
			),
			Render::upcomingRows( $config, kplant_t5_kst( '2026-12-20 10:00' ) )
		);
		assert_same( array(), Render::upcomingRows( $config, kplant_t5_kst( '2027-01-01 00:00' ) ) );
	}
);

test(
	'블록 kplant/today-bar·kplant/hours-table 이 서버 렌더로 등록되고, 사유의 HTML 은 이스케이프된다',
	function () {
		$registry = WP_Block_Type_Registry::get_instance();
		assert_same( true, $registry->is_registered( 'kplant/today-bar' ), 'today-bar 등록' );
		assert_same( true, $registry->is_registered( 'kplant/hours-table' ), 'hours-table 등록' );

		$option = static fn(): array => array( 'exceptions' => array( '2026-12-31' => array( 'closed' => true, 'reason' => '<b>x</b> & "y"' ) ) );
		add_filter( 'pre_option_kplant_hours', $option );
		try {
			$html = kplant_t5_with_now( kplant_t5_kst( '2026-12-31 10:00' ), static fn(): string => do_blocks( '<!-- wp:kplant/today-bar /--><!-- wp:kplant/hours-table /-->' ) );
		} finally {
			remove_filter( 'pre_option_kplant_hours', $option );
		}
		assert_same( true, str_contains( $html, '오늘 휴진 · &lt;b&gt;x&lt;/b&gt; &amp; &quot;y&quot;' ), '바 이스케이프: ' . $html );
		assert_same( false, str_contains( $html, '<b>x</b>' ), '태그 그대로 나오지 않음' );
		assert_same( true, str_contains( $html, '화~금' ), '표 렌더' );
	}
);

// ── 일요일 진료 원장(sundayDoctor — 매주 일요일 같은 원장, 대표 2026-11-26 · 설정 값은 대표 결정 2026-11-25) ─────────────

test(
	'표 — 기본값: 휴진 줄 바로 앞에 "일요일 진료 | 매주 일요일 정헌종 원장 · 매월 마지막주 일요일 휴진"(대표 2026-11-26), 요일 묶음(weeklyRows)은 그대로',
	function () {
		$config = kplant_t5_defaults();
		assert_same(
			array(
				array( '화~금', '09:00~18:00 (점심 13:00~14:00)' ),
				array( '토·일·공휴일', '09:00~13:00' ),
				array( '일요일 진료', '매주 일요일 정헌종 원장 · 매월 마지막주 일요일 휴진' ),
				array( '휴진', '매주 월요일(공휴일 포함) · 매월 마지막주 일요일' ),
			),
			Render::tableRows( $config )
		);
		assert_same( 3, count( Render::weeklyRows( $config ) ), 'weeklyRows 에는 원장 줄이 없다' );
		$html = Render::weeklyTableHtml( $config );
		assert_same( true, str_contains( $html, '<tr><th scope="row">일요일 진료</th><td>매주 일요일 정헌종 원장 · 매월 마지막주 일요일 휴진</td></tr><tr><th scope="row">휴진</th>' ), '표 HTML: ' . $html );
	}
);

test(
	'표 — 일요일 진료 원장: 빈 값이면 줄 없음 · 일요일이 휴진 요일이거나 세션이 없으면 줄 없음 · 값은 이스케이프 · 휴진 줄이 없으면 맨 뒤',
	function () {
		$config                 = kplant_t5_defaults();
		$config['sundayDoctor'] = '';
		assert_same( Render::weeklyRows( $config ), Render::tableRows( $config ), '빈 값' );

		$config                   = kplant_t5_defaults();
		$config['closedWeekdays'] = array( 1, 7 );
		assert_same( Render::weeklyRows( $config ), Render::tableRows( $config ), '일요일 정기 휴진' );

		$config              = kplant_t5_defaults();
		$config['weekly'][7] = array();
		assert_same( null, Render::sundayDoctorRow( $config ), '일요일 세션 없음' );

		$config                 = kplant_t5_defaults();
		$config['sundayDoctor'] = '<b>김</b> 원장';
		$html                   = Render::weeklyTableHtml( $config );
		assert_same( true, str_contains( $html, '&lt;b&gt;김&lt;/b&gt; 원장' ), '이스케이프' );
		assert_same( false, str_contains( $html, '<b>김</b>' ), '태그 그대로 나오지 않음' );

		$config                    = kplant_t5_defaults();
		$config['closedWeekdays']  = array();
		$config['weekly'][1]       = kplant_t5_sessions( '09:00-13:00', '14:00-18:00' );
		$config['closeLastSunday'] = false;
		$rows                      = Render::tableRows( $config );
		assert_same( array( '일요일 진료', '매주 일요일 정헌종 원장' ), $rows[ count( $rows ) - 1 ], '휴진 줄 없음 → 맨 뒤(마지막주 휴진 꺼짐 → 뒤 문구 없음)' );
	}
);

test(
	'옵션 sundayDoctor 가 블록 표·llms.txt 에 같은 글자로 반영된다(관리 화면 저장값 = 옵션)',
	function () {
		$option = static fn(): array => array( 'sundayDoctor' => '시험 원장' );
		add_filter( 'pre_option_kplant_hours', $option );
		try {
			$html = kplant_t5_with_now( kplant_t5_kst( '2026-12-20 10:00' ), static fn(): string => do_blocks( '<!-- wp:kplant/hours-table /-->' ) );
			$llms = \Kplant\Core\Crawl::llms();
		} finally {
			remove_filter( 'pre_option_kplant_hours', $option );
		}
		assert_same( true, str_contains( $html, '<th scope="row">일요일 진료</th><td>매주 일요일 시험 원장 · 매월 마지막주 일요일 휴진</td>' ), '블록 표: ' . $html );
		assert_same( false, str_contains( $html, '정헌종' ), '기본값 대신 옵션 값' );
		assert_same( true, str_contains( $llms, "\n- 일요일 진료: 매주 일요일 시험 원장 · 매월 마지막주 일요일 휴진\n" ), 'llms 진료시간 줄' );
	}
);

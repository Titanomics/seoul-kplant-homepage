<?php
/**
 * Task 7 수정 2 — 홈 첫 문장 병원 정의(Ruling A)·홈 FAQ 의 FAQPage(Ruling B). `pnpm test:php`
 *
 * 정의 문장은 config/clinic.php(Graph::clinicInfo) 값으로만 만든다 — 다른 병원 정보를 주면 문장도 바뀌어야 한다(하드코딩 아님).
 * 홈 FAQ 는 테마 블록이 화면에 Rank Math FAQ 블록으로 그리고, 그때 그린 블록 그대로 같은 @graph 의 FAQPage 가 된다(글 목록 홈은
 * Rank Math 블록 파서가 단일 화면만 읽어 FAQ 를 못 본다 — includes/modules/schema/blocks/class-block-parser.php:48).
 */

use Kplant\Core\Schema\Graph;

/** 글 목록 홈(show_on_front = posts) 화면을 흉내 내고 $fn 실행 뒤 되돌린다. */
function kplant_t7f2_on_front( callable $fn ): mixed {
	global $wp_query, $wp_the_query;
	$saved = array( $wp_query, $wp_the_query );
	$query = new WP_Query();
	// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- 시험: 공개 홈의 전역 질의를 흉내 낸다(끝나면 되돌림).
	$query->is_home = true;
	$wp_query       = $query;
	$wp_the_query   = $query;
	// phpcs:enable
	$front = static fn() => 'posts';
	add_filter( 'pre_option_show_on_front', $front );
	try {
		assert_same( array( true, false ), array( is_front_page(), is_singular() ), '홈 흉내' );
		return $fn();
	} finally {
		remove_filter( 'pre_option_show_on_front', $front );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 되돌림.
		list( $wp_query, $wp_the_query ) = $saved;
	}
}

/** Rank Math FAQ 블록(파싱된 모양) — 질문 [제목, 답, id]. */
function kplant_t7f2_faq_block( array $questions ): array {
	return array(
		'blockName'    => 'rank-math/faq-block',
		'attrs'        => array(
			'questions' => array_map(
				static fn( array $q ): array => array(
					'id'      => $q[2],
					'title'   => $q[0],
					'content' => $q[1],
					'visible' => true,
				),
				$questions
			),
		),
		'innerBlocks'  => array(),
		'innerHTML'    => '',
		'innerContent' => array(),
	);
}

test( 'A 정의 문장 — config/clinic.php 그대로: "삼성아이웰소아청소년과는 경기도 용인시 처인구 포곡읍에 있는 소아청소년과입니다."', function () {
	$info = Graph::clinicInfo();
	assert_same( '삼성아이웰소아청소년과', $info['name'], '설정 이름' );
	assert_same( '삼성아이웰소아청소년과는 경기도 용인시 처인구 포곡읍에 있는 소아청소년과입니다.', Graph::clinicSentence() );
} );

test( 'A 정의 문장 — 다른 병원 정보를 주면 문장도 그 값으로(이름 받침 → 은/는, 읍·면·동 없으면 시·군·구까지), 진료과 이름이 없으면 빈 문장', function () {
	$base = Graph::clinicInfo();
	$info = array_replace_recursive(
		$base,
		array(
			'name'    => '가나다의원',
			'address' => array(
				'region'   => '서울특별시',
				'locality' => '강남구',
				'street'   => '역삼동 테헤란로 1, 3층',
			),
		)
	);
	assert_same( '가나다의원은 서울특별시 강남구 역삼동에 있는 소아청소년과입니다.', Graph::clinicSentence( $info ) );
	$info['address']['street'] = '테헤란로 1, 3층';
	assert_same( '가나다의원은 서울특별시 강남구에 있는 소아청소년과입니다.', Graph::clinicSentence( $info ), '읍·면·동 없음' );
	$info['name'] = '아이웰소아과';
	assert_same( '아이웰소아과는 서울특별시 강남구에 있는 소아청소년과입니다.', Graph::clinicSentence( $info ), '받침 없음 → 는' );
	$info['medicalSpecialty'] = 'Dermatology';
	assert_same( '', Graph::clinicSentence( $info ), '진료과 이름 모름 → 빈 문장(지어내지 않음)' );
} );

test( 'A 홈 meta description — 첫머리 = 정의 문장, Rank Math 홈 설명은 그 뒤, 160자를 넘으면 정의 문장만, 홈이 아니면 그대로', function () {
	$sentence = Graph::clinicSentence();
	assert_same( $sentence, Graph::homeDescription( '' ), '빈 설명' );
	assert_same( $sentence . ' 부모의 마음으로 미래의 건강과 꿈을 키웁니다', Graph::homeDescription( '부모의 마음으로 미래의 건강과 꿈을 키웁니다' ), '설정 설명은 뒤에' );
	assert_same( $sentence . ' 이미 있음', Graph::homeDescription( $sentence . ' 이미 있음' ), '이미 첫머리면 그대로' );
	$long = str_repeat( '가', 150 );
	assert_same( $sentence, Graph::homeDescription( $long ), '합쳐 160자 초과 → 정의 문장만' );
	foreach ( array( '', '짧은 설명', $long, $sentence . ' ' . $long ) as $current ) {
		assert_same( true, mb_strlen( Graph::homeDescription( $current ) ) <= 160, '≤ 160자: ' . mb_substr( $current, 0, 10 ) );
	}
	assert_same( '다른 화면 설명', apply_filters( 'rank_math/frontend/description', '다른 화면 설명' ), '홈이 아니면 그대로' );
	kplant_t7f2_on_front(
		static function () use ( $sentence ): void {
			assert_same( $sentence . ' 홈 설명', apply_filters( 'rank_math/frontend/description', '홈 설명' ), '홈 — 필터' );
		}
	);
} );

test( 'B 홈에서 그린 Rank Math FAQ 블록 → 같은 json_ld 의 FAQPage(Rank Math 와 같은 문답 모양, 주소 = 홈#id), 한 번만, 홈이 아니면 없음', function () {
	$block = kplant_t7f2_faq_block(
		array(
			array( '주차할 수 있나요?', '넓고 편리한 대형주차장<br><a href="https://example.test/guide/hours/#map">오시는 길</a>', 'faq-1' ),
			array( '진료시간은요?', '화 ~ 금요일', 'faq-2' ),
		)
	);
	// 홈이 아닐 때 그린 블록은 모으지 않는다(단일 화면은 Rank Math 블록 파서가 본문에서 읽는다).
	assert_same( '<div>x</div>', apply_filters( 'render_block_rank-math/faq-block', '<div>x</div>', $block ), '출력은 그대로' );
	assert_same( false, isset( Graph::frontFaq( array() )['faqs'] ), '홈 아님 → FAQPage 없음' );

	kplant_t7f2_on_front(
		static function () use ( $block ): void {
			Graph::captureFaq( '<div>x</div>', $block );
			$data = Graph::frontFaq( array( 'WebPage' => array( '@type' => 'CollectionPage' ) ) );
			assert_same( 'FAQPage', $data['faqs']['@type'] ?? null, 'FAQPage' );
			assert_same(
				array(
					array( '주차할 수 있나요?', '넓고 편리한 대형주차장<br><a href="https://example.test/guide/hours/#map">오시는 길</a>', home_url( '/#faq-1' ) ),
					array( '진료시간은요?', '화 ~ 금요일', home_url( '/#faq-2' ) ),
				),
				array_map( static fn( array $q ): array => array( $q['name'], $q['acceptedAnswer']['text'], $q['url'] ), $data['faqs']['mainEntity'] ),
				'문답·주소'
			);
			assert_same( false, isset( Graph::frontFaq( array() )['faqs'] ), '한 번 낸 블록은 다시 내지 않음' );
			assert_same( '', Graph::captureFaq( '', $block ), '빈 출력(질문 없음)' );
			assert_same( false, isset( Graph::frontFaq( array() )['faqs'] ), '빈 출력 블록은 모으지 않음' );
		}
	);
} );

test( 'B 홈 FAQ 1번 답(진료시간 원문 글자)의 요일·시각 = 진료시간 설정(Store::config) — 설정이 바뀌면 이 시험이 깨져 FAQ 답도 같이 고친다', function () {
	assert_same( true, class_exists( 'Kplant_Theme_Blocks' ), '테마 kplant 활성' );
	list( $question, $lines ) = Kplant_Theme_Blocks::HOME_FAQ[0];
	assert_same( '진료시간과 휴진일은 어떻게 되나요?', $question, '1번 = 진료시간 문답' );
	$text = implode( ' ', $lines );
	$time = static function ( string $pattern ) use ( $text ): array {
		if ( 1 !== preg_match( $pattern, $text, $m ) ) {
			throw new Kplant_Assertion_Failed( "FAQ 1번 답에서 못 읽음: $pattern — $text" );
		}
		return array( $m[1], $m[2] );
	};
	list( $open, $close )          = $time( '/화 ~ 금요일 AM (\d\d:\d\d) ~ PM (\d\d:\d\d)/u' );
	list( $wk_open, $wk_close )    = $time( '/토, 일, 공휴일 AM (\d\d:\d\d) ~ PM (\d\d:\d\d)/u' );
	list( $lunch_from, $lunch_to ) = $time( '/점심시간 PM (\d\d:\d\d) ~ PM (\d\d:\d\d)/u' );
	assert_same( 1, preg_match( '/매주 월요일\(공휴일 포함\) 휴진/u', $text ), '월요일(공휴일 포함) 휴진 문구 — 표·띠와 같은 표현(2026-11-25)' );
	assert_same( 1, preg_match( '/마지막주 일요일 휴진/u', $text ), '마지막주 일요일 휴진 문구' );
	assert_same( 1, preg_match( '/토, 일, 공휴일은 점심시간 없이/u', $text ), '주말·공휴일 점심 없음 문구' );

	$s        = static fn( string $from, string $to ): array => array( 'from' => $from, 'to' => $to );
	$weekday  = array( $s( $open, $lunch_from ), $s( $lunch_to, $close ) );
	$weekend  = array( $s( $wk_open, $wk_close ) );
	$config   = Kplant\Core\Hours\Store::config();
	$weekly   = array_map( array( Kplant\Core\Hours\Render::class, 'merge' ), $config['weekly'] );
	$expected = array(
		'weekly'          => array( 1 => array(), 2 => $weekday, 3 => $weekday, 4 => $weekday, 5 => $weekday, 6 => $weekend, 7 => $weekend ),
		'holidayHours'    => $weekend,
		'closedWeekdays'  => array( 1 ),
		'closeLastSunday' => true,
		// FAQ "매주 월요일(공휴일 포함) 휴진" = 공휴일인 월요일도 휴진(agy Neon P3 2026-11-25).
		'mondayHolidayPolicy' => 'closed',
	);
	assert_same(
		$expected,
		array(
			'weekly'          => $weekly,
			'holidayHours'    => Kplant\Core\Hours\Render::merge( $config['holidayHours'] ),
			'closedWeekdays'  => array_values( array_map( 'intval', $config['closedWeekdays'] ) ),
			'closeLastSunday' => (bool) $config['closeLastSunday'],
			'mondayHolidayPolicy' => (string) $config['mondayHolidayPolicy'],
		),
		'FAQ 1번 답 = 진료시간 설정'
	);
} );

<?php
/**
 * 수정 1차(병원 의견·대표 지시 2026-11-19) — `pnpm test:php`
 *
 * ① 메뉴 정리: 1차 허브 7개(발달·언어 삭제), 성장·성조숙증이 진료 허브 맨 앞. 계획 Global Constraints(8개)와 다르다 — 병원 의견으로 바뀜.
 * ② 홈 진료 타일: 키·사춘기·성조숙증 맨 앞(강조), 말 늦음·발열·독감 타일 없음, 한 줄 설명에 검사 이름 나열 없음.
 * ③ 월요일 휴진: 진료시간 요약(Render::summary — Store 설정에서 계산)에 "매주 월요일 휴진". 맨 위 띠·홈 체크 목록이 같은 함수를 쓴다.
 * ④ 줄바꿈: 메뉴 이름은 '·' 뒤·'(' 앞에서만 끊기고(<wbr>) 짧은 마디 안("오시는 길", "(따라잡기 접종)")에서는 끊기지 않는다. 홈 FAQ 에 손으로 넣은 <br> 없음.
 * ⑤ 상담 = 네이버/카카오: 설정 칸 3개(관리자만·https·칸별 허용 호스트). 값이 없으면 그 단추 없이 전화만, 있으면 그 주소로 가는 링크(rel noopener).
 *
 * 도우미 kplant_t7_as_admin()·kplant_t7_page() 는 nav.test.php 것(러너가 파일을 이름순으로 모두 읽는다).
 */

use Kplant\Core\Consult\Links;
use Kplant\Core\Hours\Render;
use Kplant\Core\Hours\Store;
use Kplant\Core\Nav;

/** 상담 바로가기 옵션을 $value 로 두고 $fn 실행 — 끝나면 원래 값으로(없었으면 지움). */
function kplant_rev1_with_links( ?array $value, callable $fn ): mixed {
	$had    = false !== get_option( Links::OPTION, false );
	$before = get_option( Links::OPTION, null );
	if ( null === $value ) {
		delete_option( Links::OPTION );
	} else {
		update_option( Links::OPTION, $value, false );
	}
	try {
		return $fn();
	} finally {
		if ( $had ) {
			update_option( Links::OPTION, $before, false );
		} else {
			delete_option( Links::OPTION );
		}
	}
}

/** HTML 안 <a> 목록 [href, rel, target, text]. */
function kplant_rev1_anchors( string $html ): array {
	preg_match_all( '~<a\b([^>]*)>(.*?)</a>~s', $html, $m, PREG_SET_ORDER );
	return array_map(
		static function ( array $a ): array {
			$attr = static fn( string $name ): ?string => preg_match( '~\b' . $name . '="([^"]*)"~', $a[1], $x ) ? html_entity_decode( $x[1] ) : null;
			return array( $attr( 'href' ), $attr( 'rel' ), $attr( 'target' ), trim( wp_strip_all_tags( $a[2] ) ) );
		},
		$m
	);
}

const KPLANT_REV1_LINKS = array(
	'naver_booking' => 'https://booking.naver.com/booking/13/bizes/100',
	'naver_talk'    => 'https://talk.naver.com/ct/w4test',
	'kakao_channel' => 'https://pf.kakao.com/_testchannel',
);

test( '① 1차 허브 7개 — 발달·언어 없음, 순서 = 병원소개·진료안내·성장·성조숙증·영유아검진·알레르기·성인·건강정보', function () {
	assert_same( array( 'about', 'guide', 'growth', 'checkup', 'allergy', 'adult', 'health' ), array_keys( Nav::HUBS ) );
	$paths = array_column( Nav::tree(), 'path' );
	assert_same( false, in_array( 'development', $paths, true ), '메뉴에 발달·언어 없음' );
	assert_same( array_values( array_intersect( array_keys( Nav::HUBS ), $paths ) ), $paths, '메뉴 순서 = 허브 목록 순서' );
} );

test( '② 홈 진료 타일 — 키·사춘기·성조숙증 맨 앞(강조 is-featured), 다음 영유아검진·예방접종 → 알레르기 → 온가족 접종·내과, 말 늦음·발열 없음', function () {
	assert_same(
		array( '키·사춘기·성조숙증', '영유아검진·예방접종', '비염·아토피·알레르기', '온가족 접종·내과' ),
		array_column( Kplant_Theme_Blocks::CONCERNS, 1 ),
		'타일 순서'
	);
	assert_same( array( 'growth', 'checkup', 'allergy', 'adult' ), array_column( Kplant_Theme_Blocks::CONCERNS, 3 ), '목적지 = 허브' );
	foreach ( Kplant_Theme_Blocks::CONCERNS as list( , $label, $line ) ) {
		assert_same( 0, preg_match( '~LH|RH|CDI|자극검사|인플루엔자|RSV|코로나|HbA1c~u', $line ), "$label 설명에 검사 이름 나열 없음: $line" );
		assert_same( true, mb_strlen( $line ) <= 24, "$label 설명 한 줄(24자 이하): $line" );
	}
	$html = Kplant_Theme_Blocks::concerns( array(), null );
	assert_same( false, str_contains( $html, '말 늦음' ), '말 늦음 타일 없음' );
	assert_same( false, str_contains( $html, '발열' ), '발열·독감 타일 없음' );
	assert_same( 1, preg_match( '~^<ul[^>]*><li class="is-featured"><a class="kplant-concern" href="[^"]*/growth/"~', $html ), '첫 타일 = 성장(강조): ' . substr( $html, 0, 300 ) );
	assert_same( 1, substr_count( $html, 'is-featured' ), '강조는 첫 타일 하나' );
} );

test( '② 클리닉 카드 한 줄 — 지운 진료(발달·당뇨병·호흡기 신속검사)를 말하지 않는다', function () {
	assert_same( false, array_key_exists( 'development', Kplant_Theme_Blocks::CLINIC_LINES ), '발달·언어 카드 없음' );
	foreach ( Kplant_Theme_Blocks::CLINIC_LINES as $hub => $line ) {
		assert_same( 0, preg_match( '~당뇨|HbA1c|호흡기 검체|언어치료~u', $line ), "$hub: $line" );
	}
} );

test( '③ 진료시간 요약 = Store 설정에서 계산 — "일요일·공휴일 진료 · 매주 월요일 휴진 · 매월 마지막주 일요일 휴진"', function () {
	assert_same( '일요일·공휴일 진료 · 매주 월요일(공휴일 포함) 휴진 · 매월 마지막주 일요일 휴진', Render::summary( Store::config() ) );
	$open_monday                   = Store::config();
	$open_monday['closedWeekdays'] = array();
	$open_monday['weekly'][1]      = $open_monday['weekly'][2];
	assert_same( '일요일·공휴일 진료 · 매월 마지막주 일요일 휴진', Render::summary( $open_monday ), '월요일을 열면 월요일 휴진이 빠진다(하드코딩 아님)' );
	$two                   = Store::config();
	$two['closedWeekdays'] = array( 1, 3 );
	assert_same( '일요일·공휴일 진료 · 매주 월·수요일(공휴일 포함) 휴진 · 매월 마지막주 일요일 휴진', Render::summary( $two ), '휴진 요일 둘' );
	$no_holiday                 = Store::config();
	$no_holiday['holidayHours'] = array();
	assert_same( '일요일 진료 · 매주 월요일 휴진 · 매월 마지막주 일요일 휴진', Render::summary( $no_holiday ), '공휴일 휴진이면 (공휴일 포함)을 붙이지 않는다' );
	$monday_open                        = Store::config();
	$monday_open['mondayHolidayPolicy'] = 'open';
	assert_same( '일요일·공휴일 진료 · 매주 월요일 휴진 · 매월 마지막주 일요일 휴진', Render::summary( $monday_open ), '공휴일 월요일에 진료하면 (공휴일 포함)을 붙이지 않는다' );
} );

test( '③ 맨 위 띠·홈 체크 목록(kplant/topbar-note) = 요약 그대로 — "월요일 휴진" 포함', function () {
	$html = Kplant_Theme_Blocks::topbarNote( array(), null );
	assert_same( true, str_contains( $html, '매주 월요일(공휴일 포함) 휴진' ), $html );
	assert_same( true, str_contains( $html, esc_html( Render::summary( Store::config() ) ) ), '요약 함수와 같은 글자' );
} );

test( '③ llms·진료시간 표 줄에도 월요일 휴진(같은 Store 설정)', function () {
	$rows = Render::weeklyRows( Store::config() );
	$off  = array_values( array_filter( $rows, static fn( array $r ): bool => '휴진' === $r[0] ) );
	assert_same( 1, count( $off ), '휴진 줄 1개' );
	assert_same( true, str_contains( $off[0][1], '매주 월요일' ), $off[0][1] );
} );

test( '④ 메뉴 이름 줄바꿈 — "·" 뒤·"(" 앞에서만 끊긴다(<wbr>), 짧은 마디는 안 끊김(kplant-nw), 글자는 그대로', function () {
	assert_same(
		'<span class="kplant-ml"><span class="kplant-nw">진료시간·</span><wbr><span class="kplant-nw">오시는 길·</span><wbr><span class="kplant-nw">주차</span></span>',
		Kplant_Theme_Blocks::menuLabel( '진료시간·오시는 길·주차' )
	);
	assert_same(
		'<span class="kplant-ml"><span class="kplant-nw">놓친 예방접종</span><wbr><span class="kplant-nw">(따라잡기 접종)</span></span>',
		Kplant_Theme_Blocks::menuLabel( '놓친 예방접종(따라잡기 접종)' )
	);
	assert_same( '<span class="kplant-ml"><span class="kplant-nw">고혈압</span></span>', Kplant_Theme_Blocks::menuLabel( '고혈압' ) );
	assert_same( '<span class="kplant-ml"><span class="kplant-nw">A&amp;B&lt;i&gt;</span></span>', Kplant_Theme_Blocks::menuLabel( 'A&B<i>' ), '이스케이프' );
	// 긴 마디(10자 넘음)는 묶지 않는다 — 좁은 열에서 넘치지 않게 띄어쓰기에서 끊길 수 있다.
	assert_same( '<span class="kplant-ml">예방접종 전후 주의사항·<wbr><span class="kplant-nw">예진표</span></span>', Kplant_Theme_Blocks::menuLabel( '예방접종 전후 주의사항·예진표' ) );
	// 괄호 안의 '·' 에서는 끊지 않는다.
	assert_same( '<span class="kplant-ml"><span class="kplant-nw">결핵 검사</span><wbr><span class="kplant-nw">(PPD·잠복결핵)</span></span>', Kplant_Theme_Blocks::menuLabel( '결핵 검사(PPD·잠복결핵)' ) );
	foreach ( array( '진료시간·오시는 길·주차', '놓친 예방접종(따라잡기 접종)', '성장판(골연령) 검사·AI 판독', 'A&B' ) as $title ) {
		assert_same( $title, html_entity_decode( wp_strip_all_tags( Kplant_Theme_Blocks::menuLabel( $title ) ) ), "글자 그대로: $title" );
	}
} );

test( '④ 머리 메가 메뉴·드로어·바닥글 — 메뉴 이름은 menuLabel 로, <br> 없음', function () {
	$header = Kplant_Theme_Blocks::siteHeader( array(), null );
	assert_same( false, str_contains( $header, '<br' ), '머리 <br> 없음' );
	if ( Nav::isPublic( 'guide/hours' ) ) {
		$label = Kplant_Theme_Blocks::menuLabel( Nav::title( 'guide/hours' ) );
		assert_same( 2, substr_count( $header, $label ), '메가 메뉴·드로어 둘 다 menuLabel' );
		assert_same( true, str_contains( Kplant_Theme_Blocks::footerNav( array(), null ), $label ), '바닥글도' );
	}
} );

test( '④ 홈 FAQ — 손으로 넣은 <br> 없이 문단(<p>), 검사 FAQ 링크는 검사 안내("… 안내 안내" 아님)', function () {
	$html = Kplant_Theme_Blocks::homeFaq( array(), null );
	if ( '' === $html ) {
		throw new Kplant_Assertion_Failed( 'Rank Math 가 꺼져 홈 FAQ 가 비었다' );
	}
	assert_same( 0, preg_match( '~<br\s*/?>~i', $html ), '<br> 없음' );
	assert_same( false, str_contains( $html, '안내 안내' ), '"안내 안내" 없음' );
	assert_same( false, str_contains( $html, 'respiratory-rapid-test' ), '지운 호흡기 신속검사 링크 없음' );
	if ( Nav::isPublic( 'guide/tests' ) ) {
		assert_same( true, str_contains( $html, esc_url( Nav::publicUrl( 'guide/tests' ) ) ), '독감·코로나 FAQ → 검사 안내' );
	}
} );

test( '⑤ 상담 바로가기 주소 검사 — https · 칸마다 허용 호스트 하나(booking.naver.com · talk.naver.com · pf.kakao.com)', function () {
	foreach ( KPLANT_REV1_LINKS as $key => $url ) {
		assert_same( $url, Links::sanitize( $key, $url ), $key );
		assert_same( $url, Links::sanitize( $key, "  $url " ), "$key 앞뒤 공백" );
	}
	assert_same( '', Links::sanitize( 'kakao_channel', '' ), '빈 값 = 지움' );
	assert_same( 'https://pf.kakao.com/_x', Links::sanitize( 'kakao_channel', 'https://PF.Kakao.com/_x' ), '호스트 대소문자' );
	$bad = array(
		array( 'naver_booking', 'http://booking.naver.com/booking/13/bizes/1' ),
		array( 'naver_booking', 'https://booking.naver.com.evil.test/x' ),
		array( 'naver_booking', 'https://evil.test/booking.naver.com' ),
		array( 'naver_booking', 'https://user:pw@booking.naver.com/x' ),
		array( 'naver_booking', 'https://booking.naver.com:8443/x' ),
		array( 'naver_booking', 'https://m.booking.naver.com/x' ),
		array( 'naver_booking', 'https://pf.kakao.com/_x' ),
		array( 'kakao_channel', 'https://talk.naver.com/ct/x' ),
		array( 'naver_talk', 'javascript:alert(1)' ),
		array( 'kakao_channel', '//pf.kakao.com/_x' ),
		array( 'kakao_channel', "https://pf.kakao.com/_x\n" ),
		array( 'kakao_channel', 'https://pf.kakao.com/_x"onmouseover=1' ),
		array( 'kakao_channel', 'https://pf.kakao.com/_x <script>' ),
		array( 'unknown', 'https://pf.kakao.com/_x' ),
	);
	foreach ( $bad as list( $key, $url ) ) {
		assert_same( null, Links::sanitize( $key, $url ), "거부: $key $url" );
	}
} );

test( '⑤ 저장 — 관리자만, 하나라도 허용 밖이면 전부 거부하고 옛 값 그대로', function () {
	kplant_rev1_with_links(
		null,
		static function (): void {
			$ok = kplant_t7_as_admin( static fn() => Links::save( KPLANT_REV1_LINKS ) );
			assert_same( true, $ok, '관리자 저장' );
			assert_same( KPLANT_REV1_LINKS, Links::values(), '저장값' );

			$bad = kplant_t7_as_admin( static fn() => Links::save( array( 'naver_booking' => 'https://evil.test/a' ) + KPLANT_REV1_LINKS ) );
			assert_same( false, $bad, '허용 밖 호스트 → 거부' );
			assert_same( KPLANT_REV1_LINKS, Links::values(), '거부 뒤 옛 값 그대로' );

			$before = get_current_user_id();
			wp_set_current_user( 0 );
			try {
				assert_same( false, Links::save( array( 'naver_booking' => '' ) + KPLANT_REV1_LINKS ), '비로그인 저장 거부' );
			} finally {
				wp_set_current_user( $before );
			}
			assert_same( KPLANT_REV1_LINKS, Links::values(), '비로그인 뒤 그대로' );

			$cleared = kplant_t7_as_admin( static fn() => Links::save( array( 'naver_booking' => '', 'naver_talk' => '', 'kakao_channel' => '' ) ) );
			assert_same( true, $cleared, '모두 비우기' );
			assert_same( array(), Links::items(), '비우면 단추 0' );
		}
	);
} );

test( '⑤ 단추 — 값이 없으면 네이버·카카오 단추 0·전화 1, 상담 게시판·/consult/ 단추 없음', function () {
	kplant_rev1_with_links(
		null,
		static function (): void {
			foreach ( array( 'band', 'hero', 'inline' ) as $variant ) {
				$a    = kplant_rev1_anchors( Kplant_Theme_Blocks::cta( array( 'variant' => $variant ), null ) );
				$tel  = array_filter( $a, static fn( array $x ): bool => str_starts_with( (string) $x[0], 'tel:' ) );
				$ext  = array_filter( $a, static fn( array $x ): bool => 1 === preg_match( '~booking\.naver|talk\.naver|pf\.kakao~', (string) $x[0] ) );
				$cons = array_filter( $a, static fn( array $x ): bool => str_contains( (string) $x[0], '/consult/' ) );
				assert_same( array( 1, 0, 0 ), array( count( $tel ), count( $ext ), count( $cons ) ), "$variant 전화 1·바로가기 0·상담 페이지 0" );
			}
			$bottom = kplant_rev1_anchors( Kplant_Theme_Blocks::bottomBar( array(), null ) );
			assert_same( array( '전화', '진료시간', '오시는 길' ), array_column( $bottom, 3 ), '하단 바 3칸' );
			$quick = kplant_rev1_anchors( Kplant_Theme_Blocks::quickBar( array(), null ) );
			assert_same( array( '전화', '진료시간', '유튜브', '블로그', '맨 위로' ), array_column( $quick, 3 ), '퀵바 5칸(유튜브·블로그 — 대표 지시 2026-11-23)' );
		}
	);
} );

test( '⑤ 단추 — 값이 있으면 그 주소로 가는 링크(rel noopener, 새 창), 하단 바는 첫 바로가기 하나', function () {
	kplant_rev1_with_links(
		KPLANT_REV1_LINKS,
		static function (): void {
			$a   = kplant_rev1_anchors( Kplant_Theme_Blocks::cta( array( 'variant' => 'band' ), null ) );
			$ext = array_values( array_filter( $a, static fn( array $x ): bool => ! str_starts_with( (string) $x[0], 'tel:' ) ) );
			assert_same( array_values( KPLANT_REV1_LINKS ), array_column( $ext, 0 ), '바로가기 3개 = 설정 주소' );
			assert_same( array( 'noopener', 'noopener', 'noopener' ), array_column( $ext, 1 ), 'rel noopener' );
			assert_same( array( '_blank', '_blank', '_blank' ), array_column( $ext, 2 ), '새 창' );
			assert_same( array( '네이버 예약', '네이버 톡톡', '카카오톡 채널' ), array_column( $ext, 3 ), '이름' );

			$bottom = kplant_rev1_anchors( Kplant_Theme_Blocks::bottomBar( array(), null ) );
			assert_same( 4, count( $bottom ), '하단 바 4칸' );
			assert_same( KPLANT_REV1_LINKS['naver_booking'], $bottom[1][0], '하단 바 두 번째 = 첫 바로가기' );
			assert_same( 'noopener', $bottom[1][1], '하단 바 rel' );

			$quick = kplant_rev1_anchors( Kplant_Theme_Blocks::quickBar( array(), null ) );
			assert_same( array_values( KPLANT_REV1_LINKS ), array_slice( array_column( $quick, 0 ), 1, 3 ), '퀵바 = 전화 다음 바로가기 3개' );

			$guide = kplant_rev1_anchors( Kplant_Theme_Blocks::consultGuide( array(), null ) );
			assert_same( array_merge( array_values( KPLANT_REV1_LINKS ), array( 'tel:0313227799' ) ), array_column( $guide, 0 ), '상담·예약 안내 = 바로가기 3 + 전화' );
		}
	);
	kplant_rev1_with_links(
		array( 'kakao_channel' => KPLANT_REV1_LINKS['kakao_channel'] ),
		static function (): void {
			$bottom = kplant_rev1_anchors( Kplant_Theme_Blocks::bottomBar( array(), null ) );
			assert_same( array( KPLANT_REV1_LINKS['kakao_channel'], '카카오톡' ), array( $bottom[1][0], $bottom[1][3] ), '카카오만 있으면 하단 바 = 카카오' );
		}
	);
} );

test( '퀵바 유튜브·블로그 — 병원 채널·블로그(config/clinic.php youtube·blog, 대표 지시 2026-11-23) · 진료시간 다음 · 새 창 · rel noopener · 공식 로고 · 하단 바에는 없음', function () {
	$channel = 'https://www.youtube.com/channel/UC6auCu-6FXG7D-ePFRdua1A';
	$blog    = \Kplant\Core\Columns\Meta::ORIGIN . \Kplant\Core\Columns\Meta::BLOG_ID;
	assert_same( $channel, Kplant_Theme_Blocks::clinic()['youtube'] ?? null, '유튜브 설정값 = 대표가 준 채널(추적 인자 ?si= 없음)' );
	assert_same( 'https://blog.naver.com/seoulkdent', $blog, '칼럼 원문 블로그 = seoulkdent(네이버 플레이스 대표 블로그 — 2026-11-25)' );
	assert_same( $blog, Kplant_Theme_Blocks::clinic()['blog'] ?? null, '블로그 설정값 = 칼럼 원문 블로그와 같은 곳' );

	$html  = Kplant_Theme_Blocks::quickBar( array(), null );
	$quick = kplant_rev1_anchors( $html );
	assert_same( array( '진료시간', '유튜브', '블로그', '맨 위로' ), array_slice( array_column( $quick, 3 ), -4 ), '진료시간 → 유튜브 → 블로그 → 맨 위로' );
	foreach ( array( '유튜브' => $channel, '블로그' => $blog ) as $name => $url ) {
		$hit = array_values( array_filter( $quick, static fn( array $x ): bool => $name === $x[3] ) );
		assert_same( 1, count( $hit ), "$name 단추 1개" );
		assert_same( array( $url, 'noopener', '_blank', $name ), $hit[0], "$name 주소·rel noopener·새 창·이름" );
	}

	// 로고(대표 "유튜브는 유튜브로고로, 블로그도추가(블로그로고)") — 선 아이콘이 아니라 공식 로고.
	foreach ( array( 'youtube\.com' => 'youtube', 'blog\.naver\.com' => 'naver-blog' ) as $host => $logo ) {
		preg_match( '~<a[^>]*' . $host . '[^>]*>(.*?)</a>~s', $html, $a );
		assert_same( 1, preg_match( '~<img class="kplant-logo kplant-logo--' . $logo . '" src="([^"]+)"[^>]*alt=""~', $a[1] ?? '', $img ), "$logo = 공식 로고 그림(alt 빈 값 — 이름은 글자)" );
		assert_same( false, str_contains( $a[1], 'kplant-icon' ), "$logo 에 선 아이콘 없음" );
		assert_same( true, str_ends_with( $img[1], "/wp-content/themes/kplant/assets/img/brand/$logo.png" ), "$logo 로고 파일 = 테마 assets/img/brand (외부 서버 호출 없음)" );
		assert_same( true, is_file( get_theme_file_path( "assets/img/brand/$logo.png" ) ), "$logo 로고 파일 있음" );
	}
	// 유튜브 = 공식 파비콘(youtube.com/s/desktop/95c3254f/img/favicon_144x144.png, 2026-11-23) 그대로 — 바이트 지문으로 고정(바꾸면 시험이 잡는다).
	assert_same( 'e39dc3d8c2f82ad2', substr( hash_file( 'sha256', get_theme_file_path( 'assets/img/brand/youtube.png' ) ), 0, 16 ), '유튜브 로고 = 받은 공식 파일 그대로' );

	$bottom = kplant_rev1_anchors( Kplant_Theme_Blocks::bottomBar( array(), null ) );
	assert_same( array(), array_values( array_filter( $bottom, static fn( array $x ): bool => 1 === preg_match( '~youtube\.com|blog\.naver\.com~', (string) $x[0] ) ) ), '모바일 하단 바는 그대로(유튜브·블로그 없음)' );
} );

test( '⑤ 옵션에 직접 들어간 허용 밖 값·모르는 키는 화면에 안 나온다(읽을 때도 검사)', function () {
	kplant_rev1_with_links(
		array(
			'kakao_channel' => 'https://evil.test/x',
			'naver_talk'    => 'javascript:alert(1)',
			'other'         => 'https://pf.kakao.com/_x',
		),
		static function (): void {
			assert_same( array(), Links::items() );
			$html = Kplant_Theme_Blocks::cta( array( 'variant' => 'band' ), null ) . Kplant_Theme_Blocks::bottomBar( array(), null ) . Kplant_Theme_Blocks::consultGuide( array(), null );
			assert_same( false, str_contains( $html, 'evil.test' ), 'evil 없음' );
			assert_same( false, str_contains( $html, 'javascript:' ), 'javascript 없음' );
		}
	);
} );

test( '⑤ 상담·예약 안내(/consult/) — 바로가기 + 전화 + "증상·개인정보는 채팅에 자세히 쓰지 마세요", 비밀 상담 게시판 연결 없음', function () {
	kplant_rev1_with_links(
		null,
		static function (): void {
			$html = Kplant_Theme_Blocks::consultGuide( array(), null );
			assert_same( array( 'tel:0313227799' ), array_column( kplant_rev1_anchors( $html ), 0 ), '값이 없으면 전화만' );
			assert_same( true, str_contains( $html, '증상' ) && str_contains( $html, '개인정보' ) && str_contains( $html, '쓰지 마세요' ), '안내 문구' );
			assert_same( false, str_contains( $html, 'kboard' ), '게시판 없음' );
		}
	);
	assert_same( '상담·예약 안내', Nav::FIXED['consult'][0], '메뉴 이름' );
} );

test( '③ 요약 = 표와 같은 판정(공휴일에도 쉬는 요일만 "(공휴일 포함)") — 섞인 설정 조합(agy Neon P2 2026-11-25)', function () {
	$mixed                   = Store::config();
	$mixed['weekly'][3]      = array(); // 수요일: 휴진 요일은 아니고 세션만 빔 → 공휴일이면 공휴일 진료.
	assert_same( '일요일·공휴일 진료 · 매주 월요일(공휴일 포함) 휴진 · 매주 수요일 휴진 · 매월 마지막주 일요일 휴진', Render::summary( $mixed ), '월(공휴일에도 휴진)·수(공휴일이면 진료)' );
	$rows = Render::weeklyRows( $mixed );
	assert_same( '매주 월요일(공휴일 포함) · 매주 수요일(공휴일이면 공휴일 진료시간) · 매월 마지막주 일요일', $rows[ count( $rows ) - 1 ][1], '표도 같은 나눔' );

	$open                        = Store::config();
	$open['closedWeekdays']      = array( 1, 3 );
	$open['mondayHolidayPolicy'] = 'open';
	assert_same( '일요일·공휴일 진료 · 매주 월요일 휴진 · 매주 수요일(공휴일 포함) 휴진 · 매월 마지막주 일요일 휴진', Render::summary( $open ), '월(공휴일이면 진료)·수(공휴일에도 휴진), 요일순' );
	$rows = Render::weeklyRows( $open );
	assert_same( '매주 월요일(공휴일이면 공휴일 진료시간) · 매주 수요일(공휴일 포함) · 매월 마지막주 일요일', $rows[ count( $rows ) - 1 ][1], '표도 같은 나눔' );
} );

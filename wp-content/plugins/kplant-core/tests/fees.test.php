<?php
/**
 * Fees — 비급여 진료비: 초기값 41항목·글상자 형식 검사·의료광고 금지 표현·표 블록·권한(대표 결정 2026-12-02: 직원이 바로 고친다).
 */

use Kplant\Core\Fees;

test(
	'Fees::data — 저장 전에는 초기값(기존 홈페이지 수가표 41항목, 부가세 별도 3항목)',
	function () {
		delete_option( Fees::OPTION );
		$d = Fees::data();
		assert_same( 41, count( $d['rows'] ) );
		assert_same( '2026-12-02', $d['asof'] );
		$vat = array_values( array_map( static fn( array $r ): string => $r['item'], array_filter( $d['rows'], static fn( array $r ): bool => '별도' === $r['vat'] ) ) );
		assert_same( array( '라미네이트 (4전치 이상)', '미백 1 cycle', '미백 3 cycle' ), $vat );
		assert_same( 1000000, $d['rows'][0]['amount'] );
		assert_same( 7000000, array_values( array_filter( $d['rows'], static fn( array $r ): bool => '인비절라인' === $r['item'] ) )[0]['amount'] );
	}
);

test(
	'Fees::parse — 줄 형식·금액·부가세·금지 표현',
	function () {
		$ok = Fees::parse( "임플란트 | 메가젠 임플란트 | 1,000,000 | | 포함 |\n\n교정 | 교정발치 | 50000원 | 치당 | 별도 | 진찰 뒤 안내" );
		assert_same( array(), $ok['errors'] );
		assert_same( array( 1000000, 50000 ), array_column( $ok['rows'], 'amount' ) );
		assert_same( '치당', $ok['rows'][1]['unit'] );

		$bad = Fees::parse( "임플란트 | 메가젠 임플란트 | 백만원 | | 포함 |" );
		assert_same( array(), $bad['rows'] );
		assert_same( true, str_contains( $bad['errors'][0], '금액은 숫자만' ) );
		assert_same( true, str_contains( Fees::parse( '임플란트 | 메가젠 | 1000 | | 면제 |' )['errors'][0], '부가세 칸' ) );
		assert_same( true, str_contains( Fees::parse( '임플란트 | 메가젠 | 1000' )['errors'][0], '칸이 5~6개' ) );
		assert_same( true, str_contains( Fees::parse( '임플란트 | 메가젠 임플란트 | 900000 | | 포함 | 12월 할인 이벤트' )['errors'][0], '의료광고 금지 표현' ) );
		assert_same( true, str_contains( Fees::parse( "\n \n" )['errors'][0], '항목이 하나도 없습니다' ) );
	}
);

test(
	'Fees — toText ↔ parse 왕복, 저장하면 표 블록에 바로 반영(기준일·머리글·금액 쉼표)',
	function () {
		delete_option( Fees::OPTION );
		$rows = Fees::data()['rows'];
		assert_same( $rows, Fees::parse( Fees::toText( $rows ) )['rows'], '왕복' );
		$rows[0]['amount'] = 1234000;
		update_option( Fees::OPTION, array( 'asof' => '2027-01-05', 'rows' => $rows ), false );
		$html = Fees::tableBlock();
		assert_same( true, str_contains( $html, '기준일 2027.01.05' ) );
		assert_same( true, str_contains( $html, '<td class="kplant-fees__amount">1,234,000</td>' ) );
		foreach ( Fees::HEAD as $h ) {
			assert_same( true, str_contains( $html, '<th scope="col">' . esc_html( $h ) . '</th>' ), $h );
		}
		assert_same( 41, substr_count( $html, '<th scope="row">' ) );
		assert_same( true, str_contains( do_blocks( '<!-- wp:kplant/fees-table /-->' ), 'kplant-fees__table' ), '블록 등록' );
		delete_option( Fees::OPTION );
	}
);

test(
	'Fees — 권한 kplant_manage_fees: 직원·원장·관리자는 있고 칼럼 계정은 없다',
	function () {
		foreach ( array( 'staff1' => true, 'director1' => true, 'admin' => true, 'columnbot' => false ) as $login => $want ) {
			$user = get_user_by( 'login', $login );
			assert_same( $want, user_can( $user, Fees::CAPABILITY ), $login );
		}
	}
);

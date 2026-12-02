<?php
/**
 * AdRules::hits — TypeScript adHits 와 같은 시험 문장(tests/fixtures/ad-rules/cases.json → Playground 에 kplant-content 옆으로 마운트한 사본이 아니라
 * 플러그인 tests/fixtures/ad-rules-cases.json — tools/ad-rules 가 단위 시험에서 두 파일이 같은지 확인한다).
 */

use Kplant\Core\AdRules;

$kplant_ad_cases = json_decode( (string) file_get_contents( __DIR__ . '/fixtures/ad-rules-cases.json' ), true );

test(
	'AdRules: 시험 문장 파일을 읽는다',
	function () use ( $kplant_ad_cases ) {
		assert_same( true, is_array( $kplant_ad_cases ) && count( $kplant_ad_cases ) >= 40 );
	}
);

test(
	'AdRules: 모든 시험 문장이 기대와 같은 판정(TypeScript 와 같은 파일)',
	function () use ( $kplant_ad_cases ) {
		$wrong = array();
		foreach ( (array) $kplant_ad_cases as $c ) {
			$hit = array() !== AdRules::hits( (string) $c['text'] );
			if ( $hit !== (bool) $c['hit'] ) {
				$wrong[] = $c['text'];
			}
		}
		assert_same( array(), $wrong );
	}
);

test(
	'AdRules: 걸린 자리·규칙·글자',
	function () {
		$h = AdRules::hits( '우리는 임플란트 전문 병원입니다' );
		assert_same( '전문', $h[0]['match'] );
		assert_same( 9, $h[0]['index'] );
		assert_same( array( '보증' ), AdRules::matches( '보증제와 보증서' ) );
	}
);

test(
	'AdRules::plain — 태그·주석을 뺀 글자',
	function () {
		assert_same( '부작용이 생길 수 있습니다.', AdRules::plain( '<!-- wp:paragraph --><p>부작용이 <strong>생길 수</strong> 있습니다.</p><!-- /wp:paragraph -->' ) );
	}
);

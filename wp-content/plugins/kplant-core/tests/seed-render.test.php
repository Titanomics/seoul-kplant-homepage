<?php
/**
 * Task 13 — 원고 시드(tools/seed-pages render.ts) 마크업 = 테마 패턴 함수 마크업. `pnpm test:php`
 *
 * 기준 파일 fixtures/seed-render.json = 시드가 만든 [{name, fn, input, html}](tools/seed-pages/tests/parity.test.ts 가 같은 파일과 비교).
 * 여기서는 같은 입력으로 테마 함수(inc/t2-markup.php·inc/page-markup.php)를 불러 html 과 글자 하나까지 같은지 본다 →
 * 시드 초안 = 패턴 kplant/clinic-detail·guide-question·info-table-page·entity-*와 같은 구조·잠금(templateLock contentOnly + lock move·remove).
 */

test( '시드 렌더 = 테마 패턴 함수(T2·T3·T4·T5 병원·T5 원장)', function () {
	$raw = file_get_contents( __DIR__ . '/fixtures/seed-render.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	assert_same( true, is_string( $raw ), '기준 파일 읽기' );
	$cases = json_decode( $raw, true );
	assert_same( true, is_array( $cases ) && count( $cases ) >= 6, '기준 파일 형식' );
	$allowed = array( 'kplant_t2_markup', 'kplant_t3_markup', 'kplant_t4_markup', 'kplant_t5_clinic_markup', 'kplant_t5_doctor_markup', 'kplant_t5_team_markup' );
	$seen    = array();
	foreach ( $cases as $case ) {
		assert_same( true, in_array( $case['fn'], $allowed, true ), "허용 함수: {$case['fn']}" );
		assert_same( true, function_exists( $case['fn'] ), "테마 함수 있음: {$case['fn']}" );
		assert_same( $case['html'], call_user_func( $case['fn'], $case['input'] ), "{$case['name']} ({$case['fn']})" );
		$seen[] = $case['fn'];
	}
	// T4 는 두 사례(글 표 · hours_table 진료시간 설정 표 블록 — 2026-11-25) — kind 마다 하나 이상, 순서 그대로.
	assert_same( $allowed, array_values( array_unique( $seen ) ), 'kind 마다 하나 이상' );
	assert_same( 2, count( array_keys( $seen, 'kplant_t4_markup', true ) ), 'T4 두 사례(글 표·진료시간 설정 표)' );
} );

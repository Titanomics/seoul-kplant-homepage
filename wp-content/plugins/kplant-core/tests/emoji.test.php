<?php
/**
 * 코어 이모지 끄기(Kplant\Core\Emoji — 처리방침 "외부 요청·쿠키 없음" 전제, agy Neon P1 2026-11-25). `pnpm test:php`
 */

use Kplant\Core\Emoji;

test( '이모지 감지 스크립트·스타일·피드·메일 훅이 모두 떨어져 있다(공개·관리·임베드)', function () {
	foreach ( Emoji::HOOKS as [ $hook, $callback ] ) {
		assert_same( false, has_action( $hook, $callback ), "$hook → $callback" );
	}
} );

test( '이모지 그림 주소 끔 · 자원 힌트에서 s.w.org 뺌(문자열·href 꼴), 다른 힌트는 그대로', function () {
	assert_same( false, apply_filters( 'emoji_svg_url', 'https://s.w.org/images/core/emoji/16.0.1/svg/' ) );
	$hints = apply_filters( 'wp_resource_hints', array( 'https://s.w.org/images/core/emoji/16.0.1/svg/', array( 'href' => '//s.w.org' ), 'https://example.org' ), 'dns-prefetch' );
	assert_same( array( 'https://example.org' ), array_values( $hints ) );
	assert_same( 'x', Emoji::resourceHints( 'x' ), '배열 아니면 그대로' );
} );

test( '자원 힌트 출력(wp_resource_hints)에 s.w.org 가 없다 — 실제 공개 화면 전체는 e2e privacy.spec 이 본다', function () {
	ob_start();
	try {
		wp_resource_hints();
	} finally {
		$html = (string) ob_get_clean();
	}
	assert_same( false, str_contains( $html, 's.w.org' ), 's.w.org: ' . $html );
} );

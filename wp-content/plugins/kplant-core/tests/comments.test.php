<?php
/**
 * 워드프레스 기본 댓글·핑백 닫기(Kplant\Core\Comments — 코디네이터 지시 2026-11-25). `pnpm test:php`
 * 새 글·페이지 기본값 닫힘, 글마다 'open' 으로 저장된 기존 글도 닫힘, 댓글 보내기(wp_handle_comment_submission·REST)·핑백 거부.
 */

use Kplant\Core\Comments;

/** 관리자 권한으로 글을 만들고 id 를 돌려준다(현재 사용자는 되돌림). */
function kplant_comments_test_post( array $postarr ): int {
	$before = get_current_user_id();
	$admin  = get_user_by( 'login', 'admin' );
	if ( ! $admin ) {
		throw new Kplant_Assertion_Failed( '시험 관리자 없음' );
	}
	wp_set_current_user( $admin->ID );
	try {
		$id = wp_insert_post( $postarr + array( 'post_status' => 'publish', 'post_title' => '댓글 시험 ' . wp_generate_password( 6, false ), 'post_content' => '본문' ), true );
		if ( is_wp_error( $id ) ) {
			throw new Kplant_Assertion_Failed( $id->get_error_message() );
		}
		return (int) $id;
	} finally {
		wp_set_current_user( $before );
	}
}

test( '댓글 기본값 — 설정 → 토론의 새 글 기본 댓글·핑백이 늘 closed(옵션 저장값과 무관)', function () {
	assert_same( 'closed', get_option( 'default_comment_status' ), 'default_comment_status' );
	assert_same( 'closed', get_option( 'default_ping_status' ), 'default_ping_status' );
	assert_same( 'closed', get_default_comment_status( 'post' ), '글 기본' );
	assert_same( 'closed', get_default_comment_status( 'page' ), '페이지 기본' );
	assert_same( 'closed', get_default_comment_status( 'post', 'pingback' ), '핑백 기본' );
} );

test( '새 글·페이지는 닫힌 채 저장, 글마다 open 으로 저장된 기존 글도 comments_open·pings_open = false', function () {
	$ids = array();
	try {
		$ids[] = $post = kplant_comments_test_post( array( 'post_type' => 'post' ) );
		$ids[] = $page = kplant_comments_test_post( array( 'post_type' => 'page' ) );
		assert_same( 'closed', get_post( $post )->comment_status, '새 글 저장값' );
		assert_same( 'closed', get_post( $post )->ping_status, '새 글 핑백 저장값' );
		assert_same( 'closed', get_post( $page )->comment_status, '새 페이지 저장값' );
		$ids[] = $old = kplant_comments_test_post( array( 'post_type' => 'post', 'comment_status' => 'open', 'ping_status' => 'open' ) );
		assert_same( 'open', get_post( $old )->comment_status, '준비: 예전처럼 open 으로 저장된 글' );
		foreach ( array( $post, $page, $old ) as $id ) {
			assert_same( false, comments_open( $id ), "comments_open #$id" );
			assert_same( false, pings_open( $id ), "pings_open #$id" );
		}
	} finally {
		foreach ( $ids as $id ) {
			wp_delete_post( $id, true );
		}
	}
} );

test( '댓글 보내기 거부 — wp-comments-post.php 처리(익명) comment_closed, REST 댓글 만들기(관리자) rest_comment_closed 403, 댓글 0건', function () {
	$before = get_current_user_id();
	$id     = kplant_comments_test_post( array( 'post_type' => 'post', 'comment_status' => 'open', 'ping_status' => 'open' ) );
	try {
		wp_set_current_user( 0 );
		$r = wp_handle_comment_submission( array( 'comment_post_ID' => $id, 'author' => '봇', 'email' => 'bot@example.com', 'url' => '', 'comment' => '댓글 시험' ) );
		assert_same( true, is_wp_error( $r ), '익명 댓글 거부' );
		assert_same( 'comment_closed', $r->get_error_code(), '익명 오류 코드' );

		wp_set_current_user( (int) get_user_by( 'login', 'admin' )->ID );
		$request = new WP_REST_Request( 'POST', '/wp/v2/comments' );
		$request->set_body_params( array( 'post' => $id, 'content' => '관리자 REST 댓글 시험' ) );
		$response = rest_do_request( $request );
		assert_same( 403, $response->get_status(), 'REST 상태' );
		assert_same( 'rest_comment_closed', $response->get_data()['code'] ?? null, 'REST 오류 코드' );

		assert_same( 0, (int) get_comments( array( 'post_id' => $id, 'count' => true, 'status' => 'all' ) ), '저장된 댓글 0' );
	} finally {
		wp_set_current_user( $before );
		wp_delete_post( $id, true );
	}
} );

test( 'XML-RPC 핑백 메서드 제거 — 다른 메서드는 그대로', function () {
	$methods = apply_filters( 'xmlrpc_methods', array( 'pingback.ping' => 'x', 'pingback.extensions.getPingbacks' => 'y', 'demo.sayHello' => 'z' ) );
	assert_same( array( 'demo.sayHello' => 'z' ), $methods );
	assert_same( 'not-array', Comments::xmlrpcMethods( 'not-array' ), '배열 아니면 그대로' );
} );

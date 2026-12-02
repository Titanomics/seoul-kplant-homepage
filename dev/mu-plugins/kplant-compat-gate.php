<?php
/**
 * Plugin Name: kplant 시험 도우미 — 수정안 nonce·상태 조회(로컬 전용)
 * Description: e2e(approval·schema·editor-blocks·t2-review)가 쓰는 관찰 장치. 배포 대상(wp-content/) 아님 — dev/ 만 Playground 에 마운트된다.
 *
 * 하는 일(전부 관찰용 — 플러그인 동작은 바꾸지 않는다):
 * 1) Rank Math 메타 2개(rank_math_title·rank_math_description)를 `wp_post_revision_meta_keys` 에 넣는다
 *    (설계서 "SEO 필드 메타는 이력 대상" — Rank Math 는 스스로 등록하지 않는다).
 * 2) 시험 REST(kplant-compat/v1): 글 상태·메타 조회(관리자), 정해진 형태의 nonce 발급(로그인한 본인 세션 기준).
 *    PublishPress Revisions 4.3.6 은 수정안 만들기 링크에도 nonce(rvy-revise-{글 ID})를 요구한다 — 관리 화면 링크와 같은 값을 내준다.
 *
 * 로컬(WP_ENVIRONMENT_TYPE=local)이 아니면 아무것도 등록하지 않는다. 접속 위치 제한은 dev/loopback-only.mjs(127.0.0.1 전용).
 */

defined( 'ABSPATH' ) || exit;

if ( 'local' !== wp_get_environment_type() ) {
	return;
}

const KPLANT_COMPAT_RANK_MATH_META = array( 'rank_math_title', 'rank_math_description' );

add_filter(
	'wp_post_revision_meta_keys',
	static fn( array $keys ): array => array_values( array_unique( array_merge( $keys, KPLANT_COMPAT_RANK_MATH_META ) ) )
);

add_action(
	'rest_api_init',
	static function (): void {
		$admin_only = static fn(): bool => 'local' === wp_get_environment_type() && current_user_can( 'manage_options' );
		$logged_in  = static fn(): bool => 'local' === wp_get_environment_type() && is_user_logged_in();

		register_rest_route(
			'kplant-compat/v1',
			'/meta/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'permission_callback' => $admin_only,
				'callback'            => static function ( WP_REST_Request $req ): WP_REST_Response {
					$post = get_post( (int) $req['id'] );
					if ( ! $post ) {
						return new WP_REST_Response( array( 'code' => 'not_found' ), 404 );
					}
					$meta = array();
					foreach ( KPLANT_COMPAT_RANK_MATH_META as $key ) {
						$meta[ $key ] = metadata_exists( 'post', $post->ID, $key ) ? get_post_meta( $post->ID, $key, true ) : null;
					}
					return new WP_REST_Response(
						array(
							'id'             => $post->ID,
							'post_type'      => $post->post_type,
							'post_status'    => $post->post_status,
							'post_mime_type' => $post->post_mime_type,
							'post_parent'    => $post->post_parent,
							'comment_count'  => (int) $post->comment_count,
							'post_content'   => $post->post_content,
							'meta'           => $meta,
							'revision_keys'  => wp_post_revision_meta_keys( 'page' ),
						),
						200
					);
				},
			)
		);

		// 관리 화면이 링크에 넣어 주는 nonce 와 같은 것. 정해진 형태만 발급(로그인한 본인 세션 기준).
		register_rest_route(
			'kplant-compat/v1',
			'/nonce',
			array(
				'methods'             => 'POST',
				'permission_callback' => $logged_in,
				'callback'            => static function ( WP_REST_Request $req ): WP_REST_Response {
					$action = (string) $req->get_param( 'action' );
					if ( ! preg_match( '/^(?:(?:approve|submit)-post_\d+\|\d+|restore-post_\d+|rvy-revise-\d+)$/D', $action ) ) {
						return new WP_REST_Response( array( 'code' => 'action_not_allowed' ), 400 );
					}
					return new WP_REST_Response( array( 'nonce' => wp_create_nonce( $action ) ), 200 );
				},
			)
		);
	}
);

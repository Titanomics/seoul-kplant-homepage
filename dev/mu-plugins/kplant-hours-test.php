<?php
/**
 * Plugin Name: kplant 진료시간 시험 도우미(로컬 전용)
 * Description: Task 5 `tests/e2e/hours.spec.ts` 전용. 배포 대상(wp-content/) 아님 — dev/ 만 Playground 에 마운트된다.
 *
 * 하는 일:
 * 1) 시험용 현재 시각: 요청 헤더 `X-Kplant-Now`(ISO 8601, 시간대 필수 — 예 `2026-11-29T10:00:00+09:00`, `2026-11-16T15:30:00Z`)가
 *    있으면 필터 `kplant_now` 값을 그 시각으로 바꾼다. 형식이 틀리면 무시(실제 시각).
 *    배포 코드(kplant-core)는 요청 값으로 시각을 바꾸지 않는다 — 필터만 열어 두고, 요청과 잇는 일은 이 로컬 파일만 한다.
 * 2) 시험 REST(kplant-hours-test/v1):
 *    - POST /nonce  로그인한 본인 세션으로 진료시간 저장 nonce(Admin::NONCE) 발급 — 권한 없는 계정(columnbot)이
 *      "nonce 는 맞지만 권한이 없는" 요청을 보내 보려고(관리 화면은 403 이라 거기서 받을 수 없다).
 *    - GET·DELETE /option  옵션 kplant_hours 조회·삭제(관리자만) — 시험 시작 상태 맞추기·"저장 안 됨" 확인.
 *
 * 로컬(WP_ENVIRONMENT_TYPE=local)이 아니면 아무것도 등록하지 않는다. 접속 위치 제한은 dev/loopback-only.mjs(127.0.0.1 전용).
 */

defined( 'ABSPATH' ) || exit;

if ( 'local' !== wp_get_environment_type() ) {
	return;
}

// 1) 시험용 현재 시각.
add_filter(
	'kplant_now',
	static function ( $now ) {
		$raw = isset( $_SERVER['HTTP_X_KPLANT_NOW'] ) ? $_SERVER['HTTP_X_KPLANT_NOW'] : '';
		if ( ! is_string( $raw ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2})?(?:Z|[+-]\d{2}:\d{2})\z/', $raw ) ) {
			return $now;
		}
		try {
			return new DateTimeImmutable( $raw );
		} catch ( Exception $e ) {
			return $now;
		}
	}
);

// 2) 시험 REST.
add_action(
	'rest_api_init',
	static function (): void {
		$admin_only = static fn(): bool => 'local' === wp_get_environment_type() && current_user_can( 'manage_options' );
		$logged_in  = static fn(): bool => 'local' === wp_get_environment_type() && is_user_logged_in();

		register_rest_route(
			'kplant-hours-test/v1',
			'/nonce',
			array(
				'methods'             => 'POST',
				'permission_callback' => $logged_in,
				'callback'            => static fn(): WP_REST_Response => new WP_REST_Response( array( 'nonce' => wp_create_nonce( 'kplant_hours_exceptions' ) ), 200 ),
			)
		);

		register_rest_route(
			'kplant-hours-test/v1',
			'/option',
			array(
				array(
					'methods'             => 'GET',
					'permission_callback' => $admin_only,
					'callback'            => static function (): WP_REST_Response {
						$missing = new stdClass();
						$value   = get_option( 'kplant_hours', $missing );
						return new WP_REST_Response( array( 'exists' => $value !== $missing, 'value' => $value === $missing ? null : $value ), 200 );
					},
				),
				array(
					'methods'             => 'DELETE',
					'permission_callback' => $admin_only,
					'callback'            => static function (): WP_REST_Response {
						delete_option( 'kplant_hours' );
						return new WP_REST_Response( array( 'deleted' => true ), 200 );
					},
				),
			)
		);
	}
);

<?php
/**
 * Plugin Name: kplant 홈 팝업 시험 도우미(로컬 전용)
 * Description: tests/e2e/popups.spec.ts 전용. 배포 대상(wp-content/) 아님 — dev/ 만 Playground 에 마운트된다.
 *
 * 시험 REST(kplant-popup-test/v1, 관리자만, 로컬(WP_ENVIRONMENT_TYPE=local)일 때만 등록):
 *  - POST   /popups  팝업 하나 — 임시글로 만들고 값(text·link·start·end·order)과 그림(image: true = 시험 그림 PNG 를 새 첨부로 —
 *                    image_png 에 base64 PNG 를 주면 그 그림, 없으면 회색 600×800)을 넣은 뒤
 *                    status(기본 publish)로 바꾼다(게시 막기 판정 Popups::holdInvalidPublish 가 저장된 값으로 본다). 응답 { id, status, image }.
 *  - DELETE /popups  모든 팝업과 이 도우미·시험이 올린 팝업 그림 첨부(제목이 'kplant-popup-e2e' 로 시작)를 완전히 지운다 — 시험 앞뒤 정리.
 * 화면 등록(직원 staff1 이 관리 화면에서 직접 올리는 흐름)은 e2e 가 브라우저로 한다. 이 도우미는 기간·여러 창 시험을 빨리 맞추는 용도.
 */

defined( 'ABSPATH' ) || exit;

if ( 'local' !== wp_get_environment_type() ) {
	return;
}

add_action(
	'rest_api_init',
	static function (): void {
		$admin_only = static fn(): bool => 'local' === wp_get_environment_type() && current_user_can( 'manage_options' );

		register_rest_route(
			'kplant-popup-test/v1',
			'/popups',
			array(
				array(
					'methods'             => 'POST',
					'permission_callback' => $admin_only,
					'callback'            => static function ( WP_REST_Request $req ): WP_REST_Response {
						$type = \Kplant\Core\Popups::TYPE;
						$id   = wp_insert_post(
							array(
								'post_type'   => $type,
								'post_title'  => (string) $req->get_param( 'title' ),
								'post_status' => 'draft',
								'menu_order'  => (int) $req->get_param( 'order' ),
							),
							true
						);
						if ( is_wp_error( $id ) ) {
							return new WP_REST_Response( array( 'error' => $id->get_error_message() ), 500 );
						}
						$meta = array(
							'text'  => \Kplant\Core\Popups::META_TEXT,
							'link'  => \Kplant\Core\Popups::META_LINK,
							'start' => \Kplant\Core\Popups::META_START,
							'end'   => \Kplant\Core\Popups::META_END,
						);
						foreach ( $meta as $param => $key ) {
							$value = $req->get_param( $param );
							if ( is_string( $value ) && '' !== $value ) {
								update_post_meta( $id, $key, $value );
							}
						}
						$image = 0;
						if ( $req->get_param( 'image' ) ) {
							require_once ABSPATH . 'wp-admin/includes/image.php';
							// 600×800 회색 PNG(GD) — 그림 비율·지연 로딩·크기 시험용. GD 가 없으면 1×1.
							$given = $req->get_param( 'image_png' );
							$png   = is_string( $given ) ? (string) base64_decode( $given, true ) : '';
							if ( "\x89PNG" !== substr( $png, 0, 4 ) ) {
								$png = '';
							}
							if ( '' === $png && function_exists( 'imagecreatetruecolor' ) ) {
								$im = imagecreatetruecolor( 600, 800 );
								imagefill( $im, 0, 0, imagecolorallocate( $im, 220, 232, 245 ) );
								ob_start();
								imagepng( $im );
								$png = (string) ob_get_clean();
								imagedestroy( $im );
							}
							if ( '' === $png ) {
								$png = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==' );
							}
							$up = wp_upload_bits( 'kplant-popup-e2e-' . wp_generate_password( 6, false ) . '.png', null, $png );
							if ( ! $up['error'] ) {
								$image = (int) wp_insert_attachment(
									array(
										'post_mime_type' => 'image/png',
										'post_title'     => 'kplant-popup-e2e',
										'post_status'    => 'inherit',
									),
									$up['file']
								);
								wp_update_attachment_metadata( $image, wp_generate_attachment_metadata( $image, $up['file'] ) );
								set_post_thumbnail( $id, $image );
							}
						}
						$status = (string) ( $req->get_param( 'status' ) ?? 'publish' );
						if ( 'draft' !== $status ) {
							wp_update_post(
								array(
									'ID'          => $id,
									'post_status' => $status,
								)
							);
						}
						return new WP_REST_Response(
							array(
								'id'     => (int) $id,
								'status' => get_post_status( $id ),
								'image'  => $image,
							),
							200
						);
					},
				),
				array(
					'methods'             => 'DELETE',
					'permission_callback' => $admin_only,
					'callback'            => static function (): WP_REST_Response {
						$ids = get_posts(
							array(
								'post_type'      => \Kplant\Core\Popups::TYPE,
								'post_status'    => 'any',
								'posts_per_page' => -1,
								'fields'         => 'ids',
							)
						);
						$trash = get_posts(
							array(
								'post_type'      => \Kplant\Core\Popups::TYPE,
								'post_status'    => 'trash',
								'posts_per_page' => -1,
								'fields'         => 'ids',
							)
						);
						$atts = get_posts(
							array(
								'post_type'      => 'attachment',
								'post_status'    => 'inherit',
								'posts_per_page' => -1,
								'fields'         => 'ids',
								's'              => 'kplant-popup-e2e',
							)
						);
						foreach ( array_unique( array_merge( $ids, $trash ) ) as $id ) {
							wp_delete_post( (int) $id, true );
						}
						$gone = 0;
						foreach ( $atts as $att ) {
							if ( str_starts_with( (string) get_the_title( (int) $att ), 'kplant-popup-e2e' ) ) {
								wp_delete_attachment( (int) $att, true );
								++$gone;
							}
						}
						return new WP_REST_Response(
							array(
								'deleted'     => count( array_unique( array_merge( $ids, $trash ) ) ),
								'attachments' => $gone,
							),
							200
						);
					},
				),
			)
		);
	}
);

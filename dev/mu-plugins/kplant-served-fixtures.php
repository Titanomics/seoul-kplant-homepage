<?php
/**
 * Plugin Name: kplant 공개 판정 시험 확장(로컬 전용 — Task 6 수정 12)
 * Description: e2e served-output.spec.ts 가 쓰는 통제된 확장. Codex 재확인 8 §3 의 문맥 분기(요청 종류·로그인·루프·직접 호출)와 공급 Rank Math HTML 사이트맵 설정.
 *
 * 로컬 Playground(dev/start.ts)만 이 폴더를 mu-plugins 로 마운트한다(배포 zip 에 넣지 않는다 — dev/ 제외). 환경 유형이 local 이 아니면 아무것도 걸지 않는다.
 * 필터는 보호 메타 _kplant_fx_kind 가 있는 고정 페이지(시험이 관리자 REST 로 만든 페이지)를 그릴 때만 움직인다 — 다른 페이지·시드 화면은 그대로.
 *   request-empty  각주 안 [kboard_latest] — REST 요청이면 빈 값(원장 REST 승인 렌더에는 없음), 공개 요청에서는 실행(Codex 1264)
 *   login-empty    로그인이면 빈 값, 익명이면 실행(Codex 1058)
 *   loop-code      루프 안에서만 the_content 에 [kboard_latest] 를 덧붙임(Codex 1054)
 *   direct-callback  the_content 에서 KBoard 짧은 코드 함수를 직접 부름(pre_do_shortcode_tag 안 거침 — Codex 1064)
 * 수정 14(Codex 재확인 10):
 *   query-link     the_content 에 페이지 보호 메타 _kplant_fx_link 의 링크를 붙임(직원 원천 흉내 — /link 가 쓰기 훅 없이 바꾼다, Codex link-collision)
 *   kboard-env     the_content 에 KBoard 게시판 목록(kboard_builder — 공급 auto_page 와 같은 호출): 글 7개·데스크톱 page_rpp 5·모바일 mobile_page_rpp 2·
 *                  최신순(뒤 글부터) ≠ 조회순(앞 글부터) — Codex B 페이지 73(모바일 UA·Sec-CH-UA-Mobile·정렬 세션)
 *   init-mobile    init 때 wp_is_mobile() 을 정적 상태로 기억하고 그 값이 참이면 본문에 글자를 붙임(고정 문맥이 되돌리지 못하는 플러그인 정적 상태 흉내)
 * 수정 15(Codex 재확인 11 C11-2):
 *   srcset-img     the_content 에 페이지 보호 메타 _kplant_fx_link 를 srcset(esc_attr)으로 둔 img 를 붙임(직원 원천 흉내 — /link 가 쓰기 훅 없이 바꾼다, Codex srcset-render11)
 * 수정 16(수정 15 관찰 O-1~O-5):
 *   area-href      the_content 에 이미지 지도(map·area href = _kplant_fx_link(esc_attr)·img usemap)를 붙임(지문에 안 들어가던 지도 링크 — O-4)
 *   kses-html      the_content 에 _kplant_fx_link 를 wp_kses_post 로 거른 HTML 그대로 붙임(직원 KSES 본문 흉내 — <del>·style url() 등, O-5·O-4)
 * 수정 17(Codex 재확인 12 C12-2): POST /wp-json/kplant-fx/v1/image — 첨부 그림(원본 1000×500 + 파생 크기) 하나를 만든다(kses-html 본문 img 가 그 첨부를 쓴다 —
 *   통제 확장 the_content 우선순위 9 라서 워드프레스 wp_filter_content_tags(12)가 srcset·sizes·lazy auto 를 붙인다).
 * 경로(관리자·로컬): POST /wp-json/kplant-fx/v1/page {kind, href?} · /kboard-title {uid, title} · /sitemap {action: configure|clear|restore, page}
 *   · GET /raw?id= (수정 13 — 저장된 검토 기록·해제 기록·공개 차이 알림을 DB 에서 그대로: 승인 계산을 돌리지 않는다)
 *   · POST /link {page, href} (수정 14 — 테이블 직접: 쓰기 훅·세대 없음) · POST /drop-note {id} (수정 14 — 알림 빈 자리 행을 지워 수정 13 이전 승인을 만든다)
 *   · GET /fixed-abort?id=&mode=exit|fatal (수정 14 — 승인 계산 렌더 중 exit·치명 오류: 들어오기 전 상태와 shutdown 뒤 상태를 옵션에 남긴다) · GET /fixed-abort-result?mode=
 */

defined( 'ABSPATH' ) || exit;

if ( 'local' !== wp_get_environment_type() ) {
	return;
}

/** 지금 그리는 글의 시험 종류(없으면 ''). */
function kplant_fx_kind(): string {
	$id = (int) get_the_ID();
	return $id > 0 ? (string) get_post_meta( $id, '_kplant_fx_kind', true ) : '';
}

/** 지금 그리는 글의 KBoard 짧은 코드. */
function kplant_fx_code(): string {
	$board = (int) get_post_meta( (int) get_the_ID(), '_kplant_fx_board', true );
	return '[kboard_latest id="' . $board . '" url="' . home_url( '/kplant-fx-board/' ) . '" rpp="5"]';
}

add_filter(
	'pre_do_shortcode_tag',
	static function ( $out, $tag ) {
		if ( 'kboard_latest' !== $tag ) {
			return $out;
		}
		$kind = kplant_fx_kind();
		if ( ( 'request-empty' === $kind && defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( 'login-empty' === $kind && is_user_logged_in() ) ) {
			return '';
		}
		return $out;
	},
	5,
	2
);

add_filter(
	'the_content',
	static function ( $html ) {
		global $shortcode_tags;
		$kind = kplant_fx_kind();
		if ( 'loop-code' === $kind && in_the_loop() ) {
			return $html . kplant_fx_code();
		}
		if ( 'direct-callback' === $kind && isset( $shortcode_tags['kboard_latest'] ) ) {
			$board = (int) get_post_meta( (int) get_the_ID(), '_kplant_fx_board', true );
			return $html . call_user_func( $shortcode_tags['kboard_latest'], array( 'id' => $board, 'url' => home_url( '/kplant-fx-board/' ), 'rpp' => 5 ) );
		}
		return $html;
	},
	9
);

/** 수정 14 init-mobile: init 때 정한 모바일 여부(플러그인 정적 상태 흉내 — 고정 문맥이 HTTP_USER_AGENT 를 비워도 이미 정해진 값). */
add_action(
	'init',
	static function (): void {
		$GLOBALS['kplant_fx_init_mobile'] = wp_is_mobile();
	},
	1
);

add_filter(
	'the_content',
	static function ( $html ) {
		$kind = kplant_fx_kind();
		$id   = (int) get_the_ID();
		if ( 'query-link' === $kind ) {
			return $html . '<p><a href="' . esc_attr( (string) get_post_meta( $id, '_kplant_fx_link', true ) ) . '">FX 선택 링크</a></p>';
		}
		if ( 'srcset-img' === $kind ) {
			return $html . '<p><img id="fx-srcset" alt="FX 같은 밀도" srcset="' . esc_attr( (string) get_post_meta( $id, '_kplant_fx_link', true ) ) . '"></p>';
		}
		if ( 'area-href' === $kind ) {
			return $html . '<p><map name="fx16"><area shape="rect" coords="0,0,40,40" href="' . esc_attr( (string) get_post_meta( $id, '_kplant_fx_link', true ) ) . '" alt="FX 지도 링크"></map><img src="/fx16/map.png" usemap="#fx16" alt="FX 지도"></p>';
		}
		if ( 'kses-html' === $kind ) {
			return $html . '<div class="fx-kses">' . wp_kses_post( (string) get_post_meta( $id, '_kplant_fx_link', true ) ) . '</div>';
		}
		if ( 'kboard-env' === $kind && function_exists( 'kboard_builder' ) ) {
			return $html . kboard_builder( array( 'id' => (int) get_post_meta( $id, '_kplant_fx_board', true ) ) );
		}
		if ( 'init-mobile' === $kind && ! empty( $GLOBALS['kplant_fx_init_mobile'] ) ) {
			return $html . '<p>FX 모바일 정적 상태가 바꾼 화면</p>';
		}
		return $html;
	},
	9
);

/** 수정 14 /fixed-abort: 승인 계산 렌더(Fingerprint::busy) 중에 exit 또는 치명 오류(E_USER_ERROR — finally 를 거치지 않는다). */
add_filter(
	'the_content',
	static function ( $html ) {
		$mode = (string) ( $GLOBALS['kplant_fx_abort'] ?? '' );
		if ( '' !== $mode && class_exists( '\Kplant\Core\Fingerprint' ) && \Kplant\Core\Fingerprint::busy() ) {
			unset( $GLOBALS['kplant_fx_abort'] );
			if ( 'exit' === $mode ) {
				exit;
			}
			trigger_error( 'kplant-fx 승인 계산 중 치명 오류', E_USER_ERROR ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error -- 시험: 진짜 치명 종료.
		}
		return $html;
	},
	1
);

/** 수정 14 /fixed-abort 상태(요청 값·주소·UA·Sec-CH-UA*·세션·사용자(같은 객체)·kses·비공개 제목 필터 — 쿠키·세션은 값 대신 해시). */
function kplant_fx_state(): array {
	$hints = array();
	foreach ( $_SERVER as $key => $value ) {
		if ( str_starts_with( (string) $key, 'HTTP_SEC_CH_UA' ) ) {
			$hints[ $key ] = $value;
		}
	}
	ksort( $hints );
	// phpcs:disable WordPress.Security.NonceVerification, WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- 시험 상태 기록.
	return array(
		'get'     => $_GET,
		'post'    => $_POST,
		'request' => $_REQUEST,
		'cookie'  => array( array_keys( $_COOKIE ), hash( 'sha256', serialize( $_COOKIE ) ) ),
		'uri'     => $_SERVER['REQUEST_URI'] ?? null,
		'query'   => $_SERVER['QUERY_STRING'] ?? null,
		'ua'      => array( array_key_exists( 'HTTP_USER_AGENT', $_SERVER ), $_SERVER['HTTP_USER_AGENT'] ?? null ),
		'hints'   => $hints,
		'session' => isset( $_SESSION ) ? hash( 'sha256', serialize( $_SESSION ) ) : '없음',
		'user'    => get_current_user_id(),
		'object'  => spl_object_id( wp_get_current_user() ),
		'kses'    => ( new ReflectionMethod( \Kplant\Core\Fingerprint::class, 'ksesState' ) )->invoke( null ),
		'title'   => apply_filters( 'private_title_format', '비공개: %s', null ),
	);
	// phpcs:enable
}

add_action(
	'rest_api_init',
	static function (): void {
		$admin = static fn(): bool => current_user_can( 'manage_options' );
		register_rest_route(
			'kplant-fx/v1',
			'/page',
			array(
				'methods'             => 'POST',
				'permission_callback' => $admin,
				'callback'            => static function ( WP_REST_Request $req ): WP_REST_Response {
					global $wpdb;
					$kind = sanitize_key( (string) $req->get_param( 'kind' ) );
					$row  = $wpdb->get_row( "SELECT * FROM {$wpdb->prefix}kboard_board_setting LIMIT 1", ARRAY_A ); // phpcs:ignore WordPress.DB
					if ( ! $row ) {
						$row = array( 'use_comment' => '', 'use_editor' => '', 'admin_user' => '', 'use_category' => '', 'category1_list' => '', 'category2_list' => '', 'category3_list' => '', 'category4_list' => '', 'category5_list' => '', 'page_rpp' => 10, 'created' => gmdate( 'YmdHis' ) );
					}
					unset( $row['uid'] );
					$wpdb->insert( $wpdb->prefix . 'kboard_board_setting', array( 'board_name' => 'kplant-fx ' . $kind, 'skin' => 'default', 'permission_read' => 'all', 'permission_write' => 'all' ) + $row ); // phpcs:ignore WordPress.DB
					$board = (int) $wpdb->insert_id;
					$uid   = (int) ( new KBContent() )->insertContent(
						array(
							'board_id'       => $board,
							'member_uid'     => (int) get_user_by( 'login', 'staff1' )->ID,
							'member_display' => 'FX 직원',
							'title'          => 'FX_KBOARD_APPROVED',
							'content'        => 'FX 본문',
							'search'         => 0,
							'secret'         => '',
							'status'         => '',
						)
					);
					$code     = '[kboard_latest id="' . $board . '" url="' . home_url( '/kplant-fx-board/' ) . '" rpp="5"]';
					$footnote = in_array( $kind, array( 'request-empty', 'login-empty' ), true );
					$director = get_user_by( 'login', 'director1' );
					$before   = get_current_user_id();
					wp_set_current_user( (int) $director->ID ); // 원장 초안(게시는 시험이 원장 REST 로 — 실제 승인 경로).
					try {
						$page = wp_insert_post(
							wp_slash(
								array(
									'post_type'    => 'page',
									'post_status'  => 'draft',
									'post_title'   => 'kplant-fx ' . $kind . ' ' . wp_generate_password( 6, false, false ),
									'post_content' => '<!-- wp:kplant/review-badge /--><!-- wp:paragraph --><p>FX 원장 확인 본문 ' . esc_html( $kind ) . '</p><!-- /wp:paragraph -->' . ( $footnote ? '<!-- wp:footnotes /-->' : '' ),
									'meta_input'   => array( 'kplant_data_asof' => '2026-11-01' ) + ( $footnote ? array( 'footnotes' => wp_json_encode( array( array( 'id' => 'fx-' . $kind, 'content' => $code ) ) ) ) : array() ),
								)
							),
							true
						);
					} finally {
						wp_set_current_user( $before );
					}
					if ( is_wp_error( $page ) ) {
						return new WP_REST_Response( array( 'error' => $page->get_error_message() ), 500 );
					}
					update_post_meta( (int) $page, '_kplant_fx_kind', $kind );
					update_post_meta( (int) $page, '_kplant_fx_board', $board );
					if ( in_array( $kind, array( 'query-link', 'srcset-img', 'area-href', 'kses-html' ), true ) ) {
						update_post_meta( (int) $page, '_kplant_fx_link', wp_slash( (string) $req->get_param( 'href' ) ) );
					}
					if ( 'kboard-env' === $kind ) {
						// 글 7개(첫 글 = 위에서 만든 것) — 최신순은 뒤 글부터(작성 시각 1분 간격), 조회순은 앞 글부터. 데스크톱 5·모바일 2.
						$wpdb->update( $wpdb->prefix . 'kboard_board_setting', array( 'page_rpp' => 5 ), array( 'uid' => $board ) ); // phpcs:ignore WordPress.DB
						$wpdb->insert( $wpdb->prefix . 'kboard_board_meta', array( 'board_id' => $board, 'key' => 'mobile_page_rpp', 'value' => '2' ) ); // phpcs:ignore WordPress.DB
						$uids = array( $uid );
						for ( $i = 2; $i <= 7; $i++ ) {
							$uids[] = (int) ( new KBContent() )->insertContent( array( 'board_id' => $board, 'member_uid' => (int) get_user_by( 'login', 'staff1' )->ID, 'member_display' => 'FX 직원', 'title' => "FX_KBOARD_ENV_$i", 'content' => 'FX 본문', 'search' => 0, 'secret' => '', 'status' => '' ) );
						}
						foreach ( $uids as $n => $one ) {
							$i = $n + 1;
							$wpdb->update( $wpdb->prefix . 'kboard_board_content', array( 'title' => "FX_KBOARD_ENV_$i", 'view' => ( 8 - $i ) * 10, 'date' => gmdate( 'YmdHis', (int) current_time( 'timestamp' ) - ( 7 - $i ) * 60 ) ), array( 'uid' => $one ) ); // phpcs:ignore WordPress.DB, WordPress.DateTime.CurrentTimeTimestamp.Requested
						}
					}
					return new WP_REST_Response( array( 'page' => (int) $page, 'board' => $board, 'uid' => $uid ), 200 );
				},
			)
		);
		register_rest_route(
			'kplant-fx/v1',
			'/raw',
			array(
				'methods'             => 'GET',
				'permission_callback' => $admin,
				'callback'            => static function ( WP_REST_Request $req ): WP_REST_Response {
					global $wpdb;
					// 수정 13: 저장된 값 그대로(DB 직접 — 편집 패널 REST 처럼 승인 계산을 돌리지 않는다): 검토 기록·해제 기록·공개 차이 알림 행 전부.
					$id   = (int) $req->get_param( 'id' );
					$rows = static fn( string $key ): array => array_map( 'maybe_unserialize', $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id", $id, $key ) ) ); // phpcs:ignore WordPress.DB
					$one  = static fn( string $key ) => $rows( $key )[0] ?? null;
					return new WP_REST_Response(
						array(
							'by'    => (int) $one( 'kplant_reviewed_by' ),
							'at'    => (string) $one( 'kplant_reviewed_at' ),
							'lapse' => $one( '_kplant_seal_lapsed' ),
							'notes' => $rows( '_kplant_live_note' ),
						),
						200
					);
				},
			)
		);
		register_rest_route(
			'kplant-fx/v1',
			'/link',
			array(
				'methods'             => 'POST',
				'permission_callback' => $admin,
				'callback'            => static function ( WP_REST_Request $req ): WP_REST_Response {
					global $wpdb;
					// 직원 원천의 링크 변경 흉내(수정 14 — Codex link-collision): 테이블 직접(쓰기 훅·세대 없음).
					$page = (int) $req->get_param( 'page' );
					$rows = $wpdb->update( $wpdb->postmeta, array( 'meta_value' => (string) $req->get_param( 'href' ) ), array( 'post_id' => $page, 'meta_key' => '_kplant_fx_link' ) ); // phpcs:ignore WordPress.DB
					wp_cache_delete( $page, 'post_meta' );
					return new WP_REST_Response( array( 'rows' => $rows ), 200 );
				},
			)
		);
		register_rest_route(
			'kplant-fx/v1',
			'/drop-note',
			array(
				'methods'             => 'POST',
				'permission_callback' => $admin,
				'callback'            => static function ( WP_REST_Request $req ): WP_REST_Response {
					global $wpdb;
					// 수정 13 이전 승인(알림 빈 자리 행 없음)을 만든다(수정 14 — Codex C10-3).
					$id   = (int) $req->get_param( 'id' );
					$rows = $wpdb->delete( $wpdb->postmeta, array( 'post_id' => $id, 'meta_key' => '_kplant_live_note' ) ); // phpcs:ignore WordPress.DB
					wp_cache_delete( $id, 'post_meta' );
					return new WP_REST_Response( array( 'rows' => $rows ), 200 );
				},
			)
		);
		register_rest_route(
			'kplant-fx/v1',
			'/image',
			array(
				'methods'             => 'POST',
				'permission_callback' => $admin,
				'callback'            => static function (): WP_REST_Response {
					// 수정 17 C12-2: 첨부 그림 하나(원본 1000×500 + 워드프레스가 만드는 파생 크기 — srcset 후보). 본문 img(wp-image-ID)에 WP 가 srcset·sizes(lazy 면 auto)를 붙인다.
					require_once ABSPATH . 'wp-admin/includes/image.php';
					$uploads = wp_upload_dir( '2026/11' );
					$name    = 'fx17-' . wp_generate_password( 8, false, false );
					$file    = trailingslashit( $uploads['path'] ) . $name . '.png';
					$img     = imagecreatetruecolor( 1000, 500 );
					imagefilledrectangle( $img, 0, 0, 999, 249, imagecolorallocate( $img, 21, 59, 122 ) );
					imagepng( $img, $file );
					imagedestroy( $img );
					$id = wp_insert_attachment( array( 'post_mime_type' => 'image/png', 'post_title' => $name, 'post_status' => 'inherit' ), $file, 0, true );
					if ( is_wp_error( $id ) ) {
						return new WP_REST_Response( array( 'error' => $id->get_error_message() ), 500 );
					}
					wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $file ) );
					return new WP_REST_Response( array( 'id' => (int) $id, 'url' => (string) wp_get_attachment_url( $id ), 'sizes' => array_keys( (array) ( wp_get_attachment_metadata( $id )['sizes'] ?? array() ) ) ), 200 );
				},
			)
		);
		register_rest_route(
			'kplant-fx/v1',
			'/fixed-abort',
			array(
				'methods'             => 'GET',
				'permission_callback' => $admin,
				'callback'            => static function ( WP_REST_Request $req ): WP_REST_Response {
					// 수정 14(Codex fixed-exit·fixed-fatal): 승인 계산(고정 문맥) 렌더 중 exit·치명 오류 → finally 를 거치지 않는다. 들어오기 전 상태와
					// shutdown 뒤(워드프레스 shutdown 동작 다음 — 이 함수가 그 뒤에 등록된다) 상태를 옵션에 남긴다.
					$mode   = 'fatal' === $req->get_param( 'mode' ) ? 'fatal' : 'exit';
					$post   = get_post( (int) $req->get_param( 'id' ) );
					$option = "kplant_fx_abort_$mode";
					delete_option( $option );
					$before = kplant_fx_state();
					register_shutdown_function(
						static function () use ( $option, $before ): void {
							$error = error_get_last();
							update_option(
								$option,
								array(
									'before' => $before,
									'after'  => kplant_fx_state(),
									'error'  => is_array( $error ) ? (string) $error['message'] : null,
								),
								false
							);
						}
					);
					$GLOBALS['kplant_fx_abort'] = $mode;
					\Kplant\Core\Fingerprint::freshly( static fn() => \Kplant\Core\Fingerprint::extract( $post ) );
					return new WP_REST_Response( array( 'reached' => true ), 200 ); // 여기 오면 재현 실패(렌더 중에 끝나야 한다).
				},
			)
		);
		register_rest_route(
			'kplant-fx/v1',
			'/fixed-abort-result',
			array(
				'methods'             => 'GET',
				'permission_callback' => $admin,
				'callback'            => static fn( WP_REST_Request $req ): WP_REST_Response => new WP_REST_Response( get_option( 'kplant_fx_abort_' . ( 'fatal' === $req->get_param( 'mode' ) ? 'fatal' : 'exit' ), null ), 200 ),
			)
		);
		register_rest_route(
			'kplant-fx/v1',
			'/kboard-title',
			array(
				'methods'             => 'POST',
				'permission_callback' => $admin,
				'callback'            => static function ( WP_REST_Request $req ): WP_REST_Response {
					global $wpdb;
					// 직원 KBoard 글 제목 — 테이블 직접(워드프레스 쓰기 훅·세대 없음: 가장 어려운 조건).
					$rows = $wpdb->update( $wpdb->prefix . 'kboard_board_content', array( 'title' => (string) $req->get_param( 'title' ) ), array( 'uid' => (int) $req->get_param( 'uid' ) ) ); // phpcs:ignore WordPress.DB
					return new WP_REST_Response( array( 'rows' => $rows ), 200 );
				},
			)
		);
		register_rest_route(
			'kplant-fx/v1',
			'/sitemap',
			array(
				'methods'             => 'POST',
				'permission_callback' => $admin,
				'callback'            => static function ( WP_REST_Request $req ): WP_REST_Response {
					$action = (string) $req->get_param( 'action' );
					if ( 'configure' === $action ) {
						$old = get_option( 'rank-math-options-sitemap', array() );
						add_option( 'kplant_fx_sitemap_backup', $old );
						update_option(
							'rank-math-options-sitemap',
							array_merge(
								is_array( $old ) ? $old : array(),
								array(
									'html_sitemap'              => 'on',
									'html_sitemap_display'      => 'page',
									'html_sitemap_page'         => (int) $req->get_param( 'page' ),
									'pt_post_html_sitemap'      => 'on',
									'pt_page_html_sitemap'      => 'off',
									'html_sitemap_show_dates'   => 'off',
									'html_sitemap_seo_titles'   => 'titles',
									'authors_html_sitemap'      => 'off',
									'tax_category_html_sitemap' => 'off',
									'tax_post_tag_html_sitemap' => 'off',
								)
							)
						);
					} elseif ( 'restore' === $action ) {
						$old = get_option( 'kplant_fx_sitemap_backup', null );
						if ( null !== $old ) {
							update_option( 'rank-math-options-sitemap', $old );
							delete_option( 'kplant_fx_sitemap_backup' );
						}
					}
					if ( class_exists( '\RankMath\Sitemap\Cache' ) ) {
						\RankMath\Sitemap\Cache::invalidate_storage( 'post' ); // 공급 사이트맵 캐시(정상 API) — 바뀐 목록이 공개되는 시점.
					}
					return new WP_REST_Response( array( 'action' => $action ), 200 );
				},
			)
		);
	}
);

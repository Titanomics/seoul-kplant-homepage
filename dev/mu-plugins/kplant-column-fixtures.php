<?php
/**
 * Plugin Name: kplant 칼럼 사진 사본(로컬 전용)
 * Description: Task 12 시험 — 서버의 네이버 사진 내려받기(POST /kplant/v1/media/import → media_sideload_image → download_url)를 네트워크 없이 답한다.
 *
 * 로컬 Playground(dev/start.ts)만 이 폴더를 mu-plugins 로 마운트한다(배포 zip 제외). 환경 유형이 local 이 아니면 아무것도 하지 않는다.
 * - 대상: https 이고 호스트가 칼럼 사진 허용 호스트(Kplant\Core\Columns\Import::IMAGE_HOSTS) 인 요청만. 그 밖의 요청은 건드리지 않는다.
 * - 답: 1×1 PNG(주소 확장자와 상관없이 — 워드프레스가 실제 형식으로 확장자를 고친다). 경로에 /missing/ 이 있으면 404.
 * - 쿼리 kplant_slow=<밀리초>(최대 5000): 그만큼 늦게 답한다 — 동시 실행 시험에서 두 요청이 확실히 겹치게.
 * - 내려받은 횟수: 요청마다 옵션 행 kplant_test_dl_{sha256(url)}_{고유값} 하나(INSERT — 동시 요청에도 잃지 않음).
 *   kplant_test_media_downloads($url) 가 센다(PHP 시험), GET /wp-json/kplant-test/v1/media-downloads?url=… 도 같은 값(e2e).
 */

defined( 'ABSPATH' ) || exit;

if ( 'local' !== wp_get_environment_type() ) {
	return;
}

const KPLANT_TEST_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

function kplant_test_media_downloads( string $url ): int {
	global $wpdb;
	$like = $wpdb->esc_like( 'kplant_test_dl_' . hash( 'sha256', $url ) . '_' ) . '%';
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) );
}

add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		$parts = wp_parse_url( (string) $url );
		$hosts = array( 'postfiles.pstatic.net', 'blogfiles.pstatic.net', 'mblogthumb-phinf.pstatic.net' );
		if ( ! is_array( $parts ) || 'https' !== ( $parts['scheme'] ?? '' ) || ! in_array( $parts['host'] ?? '', $hosts, true ) ) {
			return $pre;
		}
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')",
				'kplant_test_dl_' . hash( 'sha256', (string) $url ) . '_' . str_replace( '.', '', uniqid( '', true ) ) . wp_rand( 100, 999 ),
				(string) time()
			)
		);
		parse_str( (string) ( $parts['query'] ?? '' ), $query );
		$slow = isset( $query['kplant_slow'] ) ? min( 5000, max( 0, (int) $query['kplant_slow'] ) ) : 0;
		if ( $slow > 0 ) {
			usleep( $slow * 1000 );
		}
		if ( str_contains( (string) ( $parts['path'] ?? '' ), '/missing/' ) ) {
			return array(
				'headers'  => array(),
				'body'     => '',
				'response' => array(
					'code'    => 404,
					'message' => 'Not Found',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		}
		$body = base64_decode( KPLANT_TEST_PNG );
		if ( ! empty( $args['stream'] ) && ! empty( $args['filename'] ) ) {
			file_put_contents( $args['filename'], $body );
		}
		return array(
			'headers'  => array( 'content-type' => 'image/png' ),
			'body'     => empty( $args['stream'] ) ? $body : '',
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => empty( $args['stream'] ) ? null : $args['filename'],
		);
	},
	10,
	3
);

// 글 등록 동시 실행 시험: 제목에 kplant_slow 가 있으면 잠금 안에서 1.5초 늦게 넣는다(두 요청이 확실히 겹치게).
add_action(
	'kplant_columns_before_insert',
	static function ( string $log_no, string $title ): void {
		if ( str_contains( $title, 'kplant_slow' ) ) {
			usleep( 1500000 );
		}
	},
	10,
	2
);

// GET /wp-json/kplant-test/v1/columns-probe?url=…&logNo=… → { downloads, attachments, posts } — e2e 가 "사진 1장·글 1개·내려받기 1번"을 센다.
add_action(
	'rest_api_init',
	static function (): void {
		register_rest_route(
			'kplant-test/v1',
			'/columns-probe',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => static function ( WP_REST_Request $r ): WP_REST_Response {
					global $wpdb;
					$url    = (string) $r->get_param( 'url' );
					$log_no = (string) $r->get_param( 'logNo' );
					$count  = static fn( string $key, string $value, string $type ): int => (int) $wpdb->get_var(
						$wpdb->prepare(
							"SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID WHERE pm.meta_key = %s AND pm.meta_value = %s AND p.post_type = %s",
							$key,
							$value,
							$type
						)
					);
					return new WP_REST_Response(
						array(
							'downloads'   => '' === $url ? 0 : kplant_test_media_downloads( $url ),
							'attachments' => '' === $url ? 0 : $count( 'kplant_source_hash', hash( 'sha256', $url ), 'attachment' ),
							'posts'       => '' === $log_no ? 0 : $count( 'kplant_naver_log_no', $log_no, 'post' ),
						),
						200
					);
				},
			)
		);
	}
);

// ── 2026-11-29 칼럼 자동 등록이 워드프레스 안 예약 작업(kplant-core Jobs → Columns\Sync)으로 — 로컬은 네이버에 나가지 않는다 ─────────────
// 네이버 RSS(https://rss.blog.naver.com/{id}.xml)·모바일 글(https://m.blog.naver.com/PostView.naver?blogId=…&logNo=N) 요청은
// 마운트한 사본 폴더(tools/column-sync/tests/fixtures → wp-content/kplant-column-fixtures)의 {id}-rss.xml · post-N.html 로 답한다. 없으면 404.
// 그 밖의 네이버 블로그 주소도 404(로컬에서 실제 네이버 요청 0). 요청마다 옵션 행 kplant_test_nv_{rss|post|other}_… 하나(센다).

const KPLANT_TEST_NAVER_DIR = WP_CONTENT_DIR . '/kplant-column-fixtures/';

function kplant_test_naver_count( string $kind ): int {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( "kplant_test_nv_{$kind}_" ) . '%' ) );
}

function kplant_test_naver_reset(): void {
	global $wpdb;
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'kplant_test_nv_' ) . '%' ) );
}

add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		$parts = wp_parse_url( (string) $url );
		$host  = is_array( $parts ) ? strtolower( (string) ( $parts['host'] ?? '' ) ) : '';
		if ( ! in_array( $host, array( 'rss.blog.naver.com', 'm.blog.naver.com', 'blog.naver.com' ), true ) ) {
			return $pre;
		}
		$file = null;
		$kind = 'other';
		if ( 'rss.blog.naver.com' === $host && preg_match( '#^/([A-Za-z0-9_-]+)\.xml$#', (string) ( $parts['path'] ?? '' ), $m ) ) {
			$kind = 'rss';
			$file = $m[1] . '-rss.xml';
		} elseif ( 'm.blog.naver.com' === $host && '/PostView.naver' === ( $parts['path'] ?? '' ) ) {
			parse_str( (string) ( $parts['query'] ?? '' ), $q );
			$kind = 'post';
			$file = isset( $q['logNo'] ) && is_string( $q['logNo'] ) && preg_match( '/^\d+$/', $q['logNo'] ) ? 'post-' . $q['logNo'] . '.html' : null;
		}
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", "kplant_test_nv_{$kind}_" . str_replace( '.', '', uniqid( '', true ) ) . wp_rand( 100, 999 ), (string) $url ) );
		$fail = (string) get_option( 'kplant_test_naver_fail', '' ); // 'rss-500' · 'rss-empty' · 'net' — 수집 판정 시험
		if ( 'net' === $fail ) {
			return new WP_Error( 'http_request_failed', 'kplant 시험: 네트워크 끊김' );
		}
		$body = null !== $file && is_readable( KPLANT_TEST_NAVER_DIR . $file ) ? (string) file_get_contents( KPLANT_TEST_NAVER_DIR . $file ) : null;
		$code = null === $body ? 404 : 200;
		if ( 'rss' === $kind && 'rss-500' === $fail ) {
			$code = 500;
			$body = '';
		} elseif ( 'rss' === $kind && 'rss-empty' === $fail ) {
			$code = 200;
			$body = '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0"><channel><title>빈</title></channel></rss>';
		}
		return array(
			'headers'  => array( 'content-type' => 'rss' === $kind ? 'text/xml; charset=utf-8' : 'text/html; charset=utf-8' ),
			'body'     => (string) $body,
			'response' => array(
				'code'    => $code,
				'message' => 200 === $code ? 'OK' : 'Error',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	},
	9,
	3
);

// 설정 덮어쓰기(Columns\Sync::config — 로컬만 이 필터를 부른다): 옵션 kplant_test_column_config(배열)이 있으면 그 값을 덮어쓴다.
add_filter(
	'kplant/columns/config',
	static function ( array $config ): array {
		$over = get_option( 'kplant_test_column_config', null );
		return is_array( $over ) ? array_merge( $config, $over ) : $config;
	}
);

// e2e(tests/e2e/jobs.spec.ts) 도우미 — 관리자만:
//   GET  /kplant-test/v1/jobs                  → { next: {hook: ts}, schedule: {hook: 반복}, status: {hook: 기록}, naver: {rss, post}, cronDisabled }
//   POST /kplant-test/v1/jobs/setup {config?, publish?, fail?, reset?, reschedule?, unlock?} → 설정 덮어쓰기(null = 지움)·게시 켜기·네이버 실패 흉내·
//                                             기록과 네이버 횟수 지우기·예약 처음 상태로·크론 잠금 풀기
//   POST /kplant-test/v1/jobs/due {hook}       → 그 예약을 지금 - 60초로 다시 넣는다(다음 /wp-cron.php 요청이 돌린다)
add_action(
	'rest_api_init',
	static function (): void {
		$admin = static fn(): bool => 'local' === wp_get_environment_type() && current_user_can( 'manage_options' );
		register_rest_route(
			'kplant-test/v1',
			'/jobs',
			array(
				'methods'             => 'GET',
				'permission_callback' => $admin,
				'callback'            => static function (): WP_REST_Response {
					$out = array(
						'next'         => array(),
						'schedule'     => array(),
						'status'       => array(),
						'naver'        => array(
							'rss'  => kplant_test_naver_count( 'rss' ),
							'post' => kplant_test_naver_count( 'post' ),
						),
						'cronDisabled' => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
					);
					foreach ( array_keys( \Kplant\Core\Jobs::JOBS ) as $hook ) {
						$out['next'][ $hook ]     = wp_next_scheduled( $hook );
						$out['schedule'][ $hook ] = wp_get_schedule( $hook );
						$out['status'][ $hook ]   = (object) \Kplant\Core\Jobs::status( $hook );
					}
					return new WP_REST_Response( $out, 200 );
				},
			)
		);
		register_rest_route(
			'kplant-test/v1',
			'/jobs/setup',
			array(
				'methods'             => 'POST',
				'permission_callback' => $admin,
				'callback'            => static function ( WP_REST_Request $r ): WP_REST_Response {
					$p = (array) $r->get_json_params();
					if ( array_key_exists( 'config', $p ) ) {
						if ( is_array( $p['config'] ) ) {
							update_option( 'kplant_test_column_config', $p['config'], false );
						} else {
							delete_option( 'kplant_test_column_config' );
						}
					}
					if ( array_key_exists( 'publish', $p ) ) {
						update_option( \Kplant\Core\Columns\Sync::PUBLISH_OPTION, $p['publish'] ? '1' : '', false );
					}
					if ( array_key_exists( 'fail', $p ) ) {
						if ( is_string( $p['fail'] ) && '' !== $p['fail'] ) {
							update_option( 'kplant_test_naver_fail', $p['fail'], false );
						} else {
							delete_option( 'kplant_test_naver_fail' );
						}
					}
					if ( ! empty( $p['reschedule'] ) ) { // 예약을 처음 상태로(03:40·10:10 KST) — due 로 당긴 뒤 되돌리기
						foreach ( array_keys( \Kplant\Core\Jobs::JOBS ) as $hook ) {
							wp_clear_scheduled_hook( $hook );
						}
						\Kplant\Core\Jobs::ensureScheduled();
					}
					if ( ! empty( $p['unlock'] ) ) { // 다른 요청이 띄운 크론 잠금(doing_cron) 풀기 — 바로 /wp-cron.php 를 부르려고
						delete_transient( 'doing_cron' );
					}
					if ( ! empty( $p['reset'] ) ) {
						kplant_test_naver_reset();
						foreach ( \Kplant\Core\Jobs::JOBS as $job ) {
							delete_option( \Kplant\Core\Jobs::STATUS_PREFIX . $job[0] );
						}
						delete_option( \Kplant\Core\Columns\Import::ATTEMPTS_OPTION );
					}
					return new WP_REST_Response( array( 'ok' => true ), 200 );
				},
			)
		);
		register_rest_route(
			'kplant-test/v1',
			'/jobs/due',
			array(
				'methods'             => 'POST',
				'permission_callback' => $admin,
				'callback'            => static function ( WP_REST_Request $r ): WP_REST_Response {
					$hook = (string) $r->get_param( 'hook' );
					if ( ! isset( \Kplant\Core\Jobs::JOBS[ $hook ] ) ) {
						return new WP_REST_Response( array( 'error' => 'hook' ), 400 );
					}
					wp_clear_scheduled_hook( $hook );
					wp_schedule_event( time() - 60, \Kplant\Core\Jobs::JOBS[ $hook ][2], $hook );
					delete_transient( 'doing_cron' );
					return new WP_REST_Response( array( 'next' => wp_next_scheduled( $hook ) ), 200 );
				},
			)
		);
	}
);

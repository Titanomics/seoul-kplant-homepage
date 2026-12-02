<?php
/**
 * Task 12 — 칼럼 수신 API(src/Columns/Rest.php · Import.php). `pnpm test:php`.
 * 같은 logNo 두 번 → 글 1개(두 번째 existing:true) · kplant_imported_at = 가져온 날(KST)·existing 재호출에 그대로 · post_date = 원문 pubDate(KST)
 * · 같은 sourceUrl 사진 두 번 → 첨부 1개(서버 내려받기 1번) · 잠금 · 실패 기록 · 권한(칼럼 봇·관리자만).
 * 사진 내려받기는 dev/mu-plugins/kplant-column-fixtures.php 가 네트워크 없이 답한다(로컬 전용).
 */

use Kplant\Core\Columns\Import;
use Kplant\Core\Columns\Meta;

$t12_as = static function ( string $login, callable $fn ) {
	$before = get_current_user_id();
	$user   = get_user_by( 'login', $login );
	assert_same( true, $user instanceof WP_User, "시험 계정 $login" );
	wp_set_current_user( $user->ID );
	try {
		return $fn();
	} finally {
		wp_set_current_user( $before );
	}
};

$t12_rest = static function ( string $method, string $route, ?array $body = null ): WP_REST_Response {
	$req = new WP_REST_Request( $method, '/kplant/v1' . $route );
	if ( null !== $body ) {
		$req->set_header( 'content-type', 'application/json' );
		$req->set_body( wp_json_encode( $body ) );
	}
	return rest_ensure_response( rest_do_request( $req ) );
};

$t12_log_no = static fn(): string => '9' . wp_rand( 10000000, 99999999 ) . wp_rand( 100, 999 );

$t12_cleanup = static function ( array $post_ids ): void {
	foreach ( $post_ids as $id ) {
		wp_delete_post( (int) $id, true );
	}
};

$t12_payload = static fn( string $log_no, array $over = array() ): array => array_merge(
	array(
		'logNo'       => $log_no,
		'title'       => '시험 칼럼 ' . $log_no,
		'contentHtml' => "<!-- wp:paragraph -->\n<p>첫 문단 " . $log_no . "</p>\n<!-- /wp:paragraph -->",
		'date'        => '2026-08-06T03:07:07.000Z',
		'mediaIds'    => array(),
	),
	$over
);

test( '경로 4개가 등록돼 있다', function () {
	$routes = rest_get_server()->get_routes();
	foreach ( array( '/kplant/v1/columns/state', '/kplant/v1/columns/attempt', '/kplant/v1/media/import', '/kplant/v1/columns/import' ) as $r ) {
		assert_same( true, isset( $routes[ $r ] ), $r );
	}
} );

test( '권한: 비로그인 401 · 직원 403 · 원장 403 · 칼럼 봇·관리자 200', function () use ( $t12_as, $t12_rest ) {
	wp_set_current_user( 0 );
	assert_same( 401, $t12_rest( 'GET', '/columns/state' )->get_status(), '비로그인' );
	assert_same( 401, $t12_rest( 'POST', '/columns/import', array( 'logNo' => '1' ) )->get_status(), '비로그인 import' );
	assert_same( 403, $t12_as( 'staff1', fn() => $t12_rest( 'GET', '/columns/state' )->get_status() ), '직원' );
	assert_same( 403, $t12_as( 'director1', fn() => $t12_rest( 'POST', '/media/import', array( 'sourceUrl' => 'https://postfiles.pstatic.net/a.jpg', 'alt' => '' ) )->get_status() ), '원장' );
	assert_same( 200, $t12_as( 'columnbot', fn() => $t12_rest( 'GET', '/columns/state' )->get_status() ), '칼럼 봇' );
	assert_same( 200, $t12_as( 'admin', fn() => $t12_rest( 'GET', '/columns/state' )->get_status() ), '관리자' );
} );

test( '같은 logNo 로 import 두 번 → 글 1개, 첫 번째 201·두 번째 200 existing:true 같은 id — 칼럼 카테고리·공개·메타', function () use ( $t12_as, $t12_rest, $t12_log_no, $t12_payload, $t12_cleanup ) {
	$log_no = $t12_log_no();
	$first  = $t12_as( 'columnbot', fn() => $t12_rest( 'POST', '/columns/import', $t12_payload( $log_no ) ) );
	$second = $t12_as( 'columnbot', fn() => $t12_rest( 'POST', '/columns/import', $t12_payload( $log_no, array( 'title' => '바뀐 제목' ) ) ) );
	$ids    = get_posts(
		array(
			'post_type'   => 'post',
			'post_status' => 'any',
			'meta_key'    => Meta::LOG_NO,
			'meta_value'  => $log_no,
			'fields'      => 'ids',
		)
	);
	try {
		assert_same( 201, $first->get_status(), '첫 번째 201' );
		assert_same( 200, $second->get_status(), '두 번째 200' );
		$a = $first->get_data();
		$b = $second->get_data();
		assert_same( false, $a['existing'], '첫 번째 existing false' );
		assert_same( true, $b['existing'], '두 번째 existing true' );
		assert_same( $a['id'], $b['id'], '같은 id' );
		assert_same( get_permalink( $a['id'] ), $a['link'], 'link' );
		assert_same( 1, count( $ids ), '글 1개' );
		$post = get_post( $a['id'] );
		assert_same( 'publish', $post->post_status, '공개' );
		assert_same( '시험 칼럼 ' . $log_no, $post->post_title, '두 번째 호출이 제목을 바꾸지 않음' );
		assert_same( array( 'columns' ), wp_get_post_categories( $post->ID, array( 'fields' => 'slugs' ) ), '카테고리 columns' );
		assert_same( $log_no, get_post_meta( $post->ID, Meta::LOG_NO, true ), 'kplant_naver_log_no' );
		assert_same( (int) get_user_by( 'login', 'columnbot' )->ID, (int) $post->post_author, '작성 계정 = 칼럼 봇' );
		assert_same( 1, preg_match( '#/columns/[^/]+/$#', $a['link'] ), '주소 /columns/{slug}/' );
	} finally {
		$t12_cleanup( $ids );
	}
} );

test( 'post_date = 원문 pubDate(KST), post_date_gmt = UTC', function () use ( $t12_as, $t12_rest, $t12_log_no, $t12_payload, $t12_cleanup ) {
	$log_no = $t12_log_no();
	$res    = $t12_as( 'columnbot', fn() => $t12_rest( 'POST', '/columns/import', $t12_payload( $log_no, array( 'date' => '2026-08-06T03:07:07.000Z' ) ) ) );
	$id     = (int) $res->get_data()['id'];
	try {
		assert_same( '2026-08-06 12:07:07', get_post( $id )->post_date, 'post_date KST' );
		assert_same( '2026-08-06 03:07:07', get_post( $id )->post_date_gmt, 'post_date_gmt UTC' );
	} finally {
		$t12_cleanup( array( $id ) );
	}
} );

test( 'kplant_imported_at = 가져와 처음 올린 날 Y-m-d(KST) · existing 재호출에서 그대로', function () use ( $t12_as, $t12_rest, $t12_log_no, $t12_payload, $t12_cleanup ) {
	$log_no = $t12_log_no();
	$today  = ( new DateTimeImmutable( 'now', new DateTimeZone( 'Asia/Seoul' ) ) )->format( 'Y-m-d' );
	$res    = $t12_as( 'columnbot', fn() => $t12_rest( 'POST', '/columns/import', $t12_payload( $log_no ) ) );
	$id     = (int) $res->get_data()['id'];
	try {
		assert_same( $today, get_post_meta( $id, Meta::IMPORTED_AT, true ), '새 글 = 오늘(KST)' );
		assert_same( $today, Meta::importedAt( $id ), 'Meta::importedAt' );
		// 다른 날 가져왔던 글처럼 바꿔 두고 다시 부른다 → existing 은 값을 바꾸지 않는다.
		update_post_meta( $id, Meta::IMPORTED_AT, '2026-01-02' );
		$again = $t12_as( 'columnbot', fn() => $t12_rest( 'POST', '/columns/import', $t12_payload( $log_no ) ) );
		assert_same( true, $again->get_data()['existing'], 'existing' );
		assert_same( '2026-01-02', get_post_meta( $id, Meta::IMPORTED_AT, true ), 'existing 재호출 — 정리일 그대로' );
	} finally {
		$t12_cleanup( array( $id ) );
	}
} );

test( '정리일은 KST 날짜 — UTC 2026-11-16 15:30 = KST 11-17 00:30 → 2026-11-17', function () {
	assert_same( '2026-11-17', Import::importedAtFor( new DateTimeImmutable( '2026-11-16 15:30:00', new DateTimeZone( 'UTC' ) ) ) );
	assert_same( '2026-11-16', Import::importedAtFor( new DateTimeImmutable( '2026-11-16 14:59:59', new DateTimeZone( 'UTC' ) ) ) );
} );

test( '입력 검사: logNo 숫자·제목·본문·날짜·mediaIds — 틀리면 400, 글 0', function () use ( $t12_as, $t12_rest, $t12_log_no, $t12_payload ) {
	$log_no = $t12_log_no();
	$bad    = array(
		array( 'logNo' => '12a' ),
		array( 'logNo' => '' ),
		array( 'title' => '' ),
		array( 'contentHtml' => '' ),
		array( 'date' => '아님' ),
		array( 'mediaIds' => array( 'x' ) ),
	);
	foreach ( $bad as $over ) {
		$res = $t12_as( 'columnbot', fn() => $t12_rest( 'POST', '/columns/import', $t12_payload( $log_no, $over ) ) );
		assert_same( 400, $res->get_status(), 'bad ' . wp_json_encode( $over ) );
	}
	$ids = get_posts( array( 'post_type' => 'post', 'post_status' => 'any', 'meta_key' => Meta::LOG_NO, 'meta_value' => $log_no, 'fields' => 'ids' ) );
	assert_same( array(), $ids, '글 0' );
} );

test( 'state: imported = 원문 번호가 있는 모든 글(휴지통 포함) · attempt 기록 → attempts[logNo] = ISO 시각, 등록 성공 시 지움', function () use ( $t12_as, $t12_rest, $t12_log_no, $t12_payload, $t12_cleanup ) {
	$log_no = $t12_log_no();
	$failed = $t12_log_no();
	$rec    = $t12_as( 'columnbot', fn() => $t12_rest( 'POST', '/columns/attempt', array( 'logNo' => $failed, 'reason' => 'empty-body' ) ) );
	assert_same( 200, $rec->get_status(), 'attempt 200' );
	$t12_as( 'columnbot', fn() => $t12_rest( 'POST', '/columns/attempt', array( 'logNo' => $log_no, 'reason' => 'error' ) ) );
	$state = $t12_as( 'columnbot', fn() => $t12_rest( 'GET', '/columns/state' ) )->get_data();
	assert_same( 1, preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', (string) ( $state['attempts'][ $failed ] ?? '' ) ), '실패 시각 ISO(UTC)' );
	assert_same( true, abs( strtotime( $state['attempts'][ $failed ] ) - time() ) < 120, '실패 시각 ≈ 지금' );

	$id = (int) $t12_as( 'columnbot', fn() => $t12_rest( 'POST', '/columns/import', $t12_payload( $log_no ) ) )->get_data()['id'];
	try {
		$state = $t12_as( 'columnbot', fn() => $t12_rest( 'GET', '/columns/state' ) )->get_data();
		assert_same( true, in_array( $log_no, $state['imported'], true ), 'imported 에 있음' );
		assert_same( false, isset( $state['attempts'][ $log_no ] ), '등록 성공 → 실패 기록 지움' );
		assert_same( true, isset( $state['attempts'][ $failed ] ), '다른 글 실패 기록은 그대로' );
		wp_trash_post( $id );
		$state = $t12_as( 'columnbot', fn() => $t12_rest( 'GET', '/columns/state' ) )->get_data();
		assert_same( true, in_array( $log_no, $state['imported'], true ), '휴지통 글도 imported(다시 가져오지 않음)' );
		$again = $t12_as( 'columnbot', fn() => $t12_rest( 'POST', '/columns/import', $t12_payload( $log_no ) ) );
		assert_same( array( 200, true, $id ), array( $again->get_status(), $again->get_data()['existing'], (int) $again->get_data()['id'] ), '휴지통 글 → existing' );
		assert_same( 400, $t12_as( 'columnbot', fn() => $t12_rest( 'POST', '/columns/attempt', array( 'logNo' => 'x', 'reason' => 'e' ) ) )->get_status(), 'attempt logNo 숫자만' );
	} finally {
		Import::clearAttempt( $failed );
		$t12_cleanup( array( $id ) );
	}
} );

test( '잠금(INSERT IGNORE — 원자적): 두 번째 잡기는 실패, 풀면 다시 잡힘, 오래된 잠금은 넘겨받음', function () {
	$name = 'kplant_column_lock_t12test' . wp_rand( 1000, 9999 );
	try {
		assert_same( true, Import::acquireLock( $name, 60 ), '첫 잡기' );
		assert_same( false, Import::acquireLock( $name, 60 ), '두 번째 잡기 실패' );
		Import::releaseLock( $name );
		assert_same( true, Import::acquireLock( $name, 60 ), '푼 뒤 다시' );
		global $wpdb;
		$wpdb->update( $wpdb->options, array( 'option_value' => (string) ( time() - 120 ) ), array( 'option_name' => $name ) );
		assert_same( true, Import::acquireLock( $name, 60 ), '60초 넘은 잠금은 넘겨받음' );
		assert_same( false, Import::acquireLock( $name, 60 ), '넘겨받은 뒤 다시 잠김' );
	} finally {
		Import::releaseLock( $name );
	}
} );

test( '같은 logNo 잠금이 잡혀 있으면(다른 실행이 넣는 중) 기다린 뒤 그 글을 existing 으로 — 기다려도 없으면 409', function () use ( $t12_as, $t12_rest, $t12_log_no, $t12_payload ) {
	$log_no = $t12_log_no();
	$lock   = Import::COLUMN_LOCK_PREFIX . $log_no;
	assert_same( true, Import::acquireLock( $lock, 60 ), '다른 실행 흉내' );
	try {
		$res = $t12_as( 'columnbot', fn() => Import::importColumn( $t12_payload( $log_no ), 1 ) );
		assert_same( true, is_wp_error( $res ), '잠금 기다림 초과 → 오류' );
		assert_same( 409, $res->get_error_data()['status'], '409' );
		$ids = get_posts( array( 'post_type' => 'post', 'post_status' => 'any', 'meta_key' => Meta::LOG_NO, 'meta_value' => $log_no, 'fields' => 'ids' ) );
		assert_same( array(), $ids, '잠금 안 잡은 쪽은 글을 만들지 않음' );
	} finally {
		Import::releaseLock( $lock );
	}
} );

test( 'media/import: 같은 sourceUrl 두 번 → 첨부 1개(두 번째 existing:true 같은 id), 서버 내려받기 1번, 대체 글·출처 해시', function () use ( $t12_as, $t12_rest, $t12_cleanup ) {
	$src   = 'https://postfiles.pstatic.net/kplant-test/' . wp_rand( 100000, 999999 ) . '/photo.jpg?type=w966';
	$hash  = hash( 'sha256', $src );
	$first = $t12_as( 'columnbot', fn() => $t12_rest( 'POST', '/media/import', array( 'sourceUrl' => $src, 'alt' => '진료실 사진' ) ) );
	$again = $t12_as( 'columnbot', fn() => $t12_rest( 'POST', '/media/import', array( 'sourceUrl' => $src, 'alt' => '다른 글' ) ) );
	$atts  = get_posts( array( 'post_type' => 'attachment', 'post_status' => 'any', 'meta_key' => Import::SOURCE_HASH, 'meta_value' => $hash, 'fields' => 'ids' ) );
	try {
		assert_same( 201, $first->get_status(), '첫 번째 201 — ' . wp_json_encode( $first->get_data() ) );
		assert_same( 200, $again->get_status(), '두 번째 200' );
		$a = $first->get_data();
		$b = $again->get_data();
		assert_same( array( false, true ), array( $a['existing'], $b['existing'] ), 'existing' );
		assert_same( $a['id'], $b['id'], '같은 id' );
		assert_same( 1, count( $atts ), '첨부 1개' );
		assert_same( wp_get_attachment_url( $a['id'] ), $a['url'], '워드프레스 미디어 주소' );
		assert_same( false, str_contains( $a['url'], 'pstatic.net' ), '네이버 주소 아님' );
		assert_same( '진료실 사진', get_post_meta( $a['id'], '_wp_attachment_image_alt', true ), '대체 글(첫 번째 값)' );
		assert_same( 1, kplant_test_media_downloads( $src ), '서버 내려받기 1번' );
	} finally {
		$t12_cleanup( $atts );
	}
} );

test( 'media/import: 허용 호스트(https postfiles·blogfiles·mblogthumb-phinf)만 — 그 밖 400, 내려받기 0', function () use ( $t12_as, $t12_rest ) {
	foreach ( array( 'https://evil.example.com/a.jpg', 'http://postfiles.pstatic.net/a.jpg', 'https://dthumb-phinf.pstatic.net/a.jpg', 'https://postfiles.pstatic.net.evil.com/a.jpg', '' ) as $src ) {
		$res = $t12_as( 'columnbot', fn() => $t12_rest( 'POST', '/media/import', array( 'sourceUrl' => $src, 'alt' => '' ) ) );
		assert_same( 400, $res->get_status(), "거부 $src" );
		assert_same( 0, '' === $src ? 0 : kplant_test_media_downloads( $src ), "내려받기 0 $src" );
	}
} );

test( 'media/import: 내려받기 실패 → 오류(첨부 0), 잠금 풀림 — 다음 호출이 다시 시도', function () use ( $t12_as, $t12_rest ) {
	$src = 'https://postfiles.pstatic.net/kplant-test/missing/' . wp_rand( 100000, 999999 ) . '/photo.jpg';
	$res = $t12_as( 'columnbot', fn() => $t12_rest( 'POST', '/media/import', array( 'sourceUrl' => $src, 'alt' => '' ) ) );
	assert_same( true, $res->get_status() >= 400, '실패 상태' );
	$atts = get_posts( array( 'post_type' => 'attachment', 'post_status' => 'any', 'meta_key' => Import::SOURCE_HASH, 'meta_value' => hash( 'sha256', $src ), 'fields' => 'ids' ) );
	assert_same( array(), $atts, '첨부 0' );
	assert_same( false, (bool) get_option( Import::MEDIA_LOCK_PREFIX . hash( 'sha256', $src ) ), '잠금 풀림' );
} );

test( 'columns/import mediaIds: 붙지 않은 첨부는 그 글에 붙인다(post_parent) · 첨부가 아닌 id 는 400', function () use ( $t12_as, $t12_rest, $t12_log_no, $t12_payload, $t12_cleanup ) {
	$src    = 'https://mblogthumb-phinf.pstatic.net/kplant-test/' . wp_rand( 100000, 999999 ) . '/a.png?type=w800';
	$media  = $t12_as( 'columnbot', fn() => $t12_rest( 'POST', '/media/import', array( 'sourceUrl' => $src, 'alt' => '' ) ) )->get_data();
	$log_no = $t12_log_no();
	$post   = $t12_as( 'columnbot', fn() => $t12_rest( 'POST', '/columns/import', $t12_payload( $log_no, array( 'mediaIds' => array( (int) $media['id'] ) ) ) ) );
	$page   = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 't12 not attachment' ) );
	try {
		assert_same( 201, $post->get_status(), '201' );
		assert_same( (int) $post->get_data()['id'], (int) get_post( (int) $media['id'] )->post_parent, '첨부 → 글' );
		$bad = $t12_as( 'columnbot', fn() => $t12_rest( 'POST', '/columns/import', $t12_payload( $t12_log_no(), array( 'mediaIds' => array( $page ) ) ) ) );
		assert_same( 400, $bad->get_status(), '첨부 아님 400' );
	} finally {
		$t12_cleanup( array( (int) $post->get_data()['id'], (int) $media['id'], $page ) );
	}
} );

<?php
/**
 * 2026-11-29 — 워드프레스 안 예약 작업(Kplant\Core\Jobs). `pnpm test:php`
 *  - 예약 등록·해제: 상담 삭제 매일 03:40 KST · 칼럼 10:10/22:10 KST(twicedaily) · 빠지면 다시 넣음(zip 업데이트 대비) · 반복이 다르면 바로잡음 · 비활성화 때 지움
 *  - 밀린 작업 깨우기 판정(DISABLE_WP_CRON 서버): 15분 넘게 밀림 + 10분 안에 안 깨움 + 방문 요청일 때만
 *  - 상담 자동 삭제 작업: KBoard 꺼짐 → 건너뜀(남은 글 0) · KBoard 켜짐 + 게시판 없음 → 실패 · 시험 게시판 → 성공(삭제 수) · 기한 지난 글만 지움
 *  - 겹침 방지(잠금 중이면 기록을 덮지 않음) · 중간에 끊기면 "중간에 멈춤" · 설정 화면(크론 비밀값 없음)·외부 호출 경로 닫힘
 */

use Kplant\Core\Columns\Import;
use Kplant\Core\Consult\Retention;
use Kplant\Core\Jobs;
use Kplant\Core\Settings;

function kplant_jobs_kst( string $s ): DateTimeImmutable {
	return new DateTimeImmutable( $s, new DateTimeZone( 'Asia/Seoul' ) );
}

/** 시험 뒤 예약을 원래대로(지우고 다시 넣기). */
function kplant_jobs_restore(): void {
	foreach ( array_keys( Jobs::JOBS ) as $hook ) {
		wp_clear_scheduled_hook( $hook );
	}
	Jobs::ensureScheduled();
}

test( 'Jobs::firstRun — 다음 KST HH:MM(지금 이후, 같으면 다음 날)', function () {
	assert_same( kplant_jobs_kst( '2026-11-29 03:40:00' )->getTimestamp(), Jobs::firstRun( '03:40', kplant_jobs_kst( '2026-11-29 02:00:00' ) ) );
	assert_same( kplant_jobs_kst( '2026-11-30 03:40:00' )->getTimestamp(), Jobs::firstRun( '03:40', kplant_jobs_kst( '2026-11-29 03:40:00' ) ), '같은 시각 → 다음 날' );
	assert_same( kplant_jobs_kst( '2026-11-30 03:40:00' )->getTimestamp(), Jobs::firstRun( '03:40', kplant_jobs_kst( '2026-11-29 23:59:00' ) ) );
	assert_same( kplant_jobs_kst( '2026-11-29 10:10:00' )->getTimestamp(), Jobs::firstRun( '10:10', new DateTimeImmutable( '2026-11-29T00:00:00Z' ) ), 'UTC 로 줘도 KST 로 계산(09:00 KST → 10:10)' );
	// 여러 시각이면 가장 가까운 것(칼럼 10:10·22:10 — 낮에 설치해도 그날 22:10 에 돈다)
	assert_same( kplant_jobs_kst( '2026-11-29 10:10:00' )->getTimestamp(), Jobs::firstRun( '10:10,22:10', kplant_jobs_kst( '2026-11-29 09:00:00' ) ) );
	assert_same( kplant_jobs_kst( '2026-11-29 22:10:00' )->getTimestamp(), Jobs::firstRun( '10:10,22:10', kplant_jobs_kst( '2026-11-29 12:00:00' ) ) );
	assert_same( kplant_jobs_kst( '2026-11-30 10:10:00' )->getTimestamp(), Jobs::firstRun( '10:10,22:10', kplant_jobs_kst( '2026-11-29 22:10:00' ) ), '같은 시각 → 다음 것' );
} );

test( 'Jobs — 예약 등록: 두 작업 모두 있음 · 상담 daily 03:40 KST · 칼럼 twicedaily 10:10/22:10 KST · 두 번 불러도 그대로(중복 0)', function () {
	try {
		foreach ( array_keys( Jobs::JOBS ) as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
		$added = Jobs::ensureScheduled();
		assert_same( array( Jobs::RETENTION, Jobs::COLUMNS ), $added );
		assert_same( array( 'daily', 'twicedaily' ), array( wp_get_schedule( Jobs::RETENTION ), wp_get_schedule( Jobs::COLUMNS ) ) );
		$kst = new DateTimeZone( 'Asia/Seoul' );
		$r   = (int) wp_next_scheduled( Jobs::RETENTION );
		$c   = (int) wp_next_scheduled( Jobs::COLUMNS );
		assert_same( '03:40', wp_date( 'H:i', $r, $kst ), '상담 03:40 KST' );
		assert_same( true, in_array( wp_date( 'H:i', $c, $kst ), array( '10:10', '22:10' ), true ), '칼럼 첫 실행 = 10:10·22:10 중 가까운 것' );
		assert_same( true, $r > time() && $r <= time() + DAY_IN_SECONDS && $c > time() && $c <= time() + 12 * HOUR_IN_SECONDS, '상담 24시간 안 · 칼럼 12시간 안' );
		assert_same( 12 * HOUR_IN_SECONDS, wp_get_schedules()['twicedaily']['interval'], 'twicedaily = 12시간' );
		assert_same( array(), Jobs::ensureScheduled(), '이미 있으면 다시 넣지 않음' );
		$count = 0;
		foreach ( (array) _get_cron_array() as $events ) {
			$count += isset( $events[ Jobs::COLUMNS ] ) ? count( $events[ Jobs::COLUMNS ] ) : 0;
		}
		assert_same( 1, $count, '칼럼 예약 1개' );
	} finally {
		kplant_jobs_restore();
	}
} );

test( 'Jobs — 반복이 다르면(예: 예전 매시) 바로잡음 · 비활성화(uninstall) 때 둘 다 지움 · 다음 요청 init 에서 다시 생김', function () {
	try {
		wp_clear_scheduled_hook( Jobs::COLUMNS );
		wp_schedule_event( time() + 300, 'hourly', Jobs::COLUMNS );
		assert_same( array( Jobs::COLUMNS ), Jobs::ensureScheduled() );
		assert_same( 'twicedaily', wp_get_schedule( Jobs::COLUMNS ) );
		Jobs::uninstall();
		assert_same( array( false, false ), array( wp_next_scheduled( Jobs::RETENTION ), wp_next_scheduled( Jobs::COLUMNS ) ) );
		assert_same( 30, has_action( 'init', array( Jobs::class, 'onInit' ) ), 'init 우선순위 30 에 다시 넣기' );
		assert_same( 10, has_action( Jobs::RETENTION, array( Jobs::class, 'cronRetention' ) ) );
		assert_same( 10, has_action( Jobs::COLUMNS, array( Jobs::class, 'cronColumns' ) ) );
		assert_same( 20, has_action( 'shutdown', array( Jobs::class, 'maybeKick' ) ), '밀린 작업 깨우기 = 응답 뒤(shutdown)' );
		assert_same( false, has_action( 'wp_loaded', array( Jobs::class, 'maybeKick' ) ) );
	} finally {
		kplant_jobs_restore();
	}
	assert_same( true, false !== wp_next_scheduled( Jobs::RETENTION ) && false !== wp_next_scheduled( Jobs::COLUMNS ), '되돌림' );
} );

test( 'Jobs::shouldKick·overdue — DISABLE_WP_CRON 서버에서 15분 넘게 밀린 작업만, 10분에 한 번, 방문 요청만', function () {
	assert_same( true, Jobs::shouldKick( true, true, false, false ) );
	assert_same( false, Jobs::shouldKick( false, true, false, false ), 'WP-Cron 켜진 서버 — 워드프레스가 스스로' );
	assert_same( false, Jobs::shouldKick( true, false, false, false ), '안 밀림' );
	assert_same( false, Jobs::shouldKick( true, true, true, false ), '10분 안에 깨움' );
	assert_same( false, Jobs::shouldKick( true, true, false, true ), 'REST·AJAX·크론·POST 요청' );
	try {
		foreach ( array_keys( Jobs::JOBS ) as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
		$now = time();
		wp_schedule_event( $now - Jobs::KICK_GRACE + 60, 'daily', Jobs::RETENTION );
		wp_schedule_event( $now + 3600, 'twicedaily', Jobs::COLUMNS );
		assert_same( false, Jobs::overdue( $now ), '14분 밀림 — 아직' );
		wp_clear_scheduled_hook( Jobs::RETENTION );
		wp_schedule_event( $now - Jobs::KICK_GRACE - 60, 'daily', Jobs::RETENTION );
		assert_same( true, Jobs::overdue( $now ), '16분 밀림' );
		$late = array_values( array_filter( Jobs::rows(), static fn( array $r ): bool => 'retention' === $r['key'] ) )[0];
		assert_same( false, $late['late'], '하루는 안 넘음' );
	} finally {
		kplant_jobs_restore();
	}
} );

test( 'Jobs::runRetention — KBoard 꺼짐·남은 상담 글 0 → 건너뜀 · KBoard 켜짐 + 상담 게시판 없음 → 실패(조용히 0건 아님) · 기록은 옵션에', function () {
	$none = static fn(): array => array();
	add_filter( 'kplant/consult/board_ids', $none, 999 );
	$before = get_option( Jobs::STATUS_PREFIX . 'retention', null );
	try {
		$skip = Jobs::runRetention( 'manual', false );
		assert_same( 'skip', $skip['state'], $skip['summary'] );
		assert_same( true, str_contains( $skip['summary'], 'KBoard 꺼짐' ), $skip['summary'] );
		assert_same( 'skip', Jobs::status( Jobs::RETENTION )['state'] );
		if ( class_exists( 'KBContent' ) ) {
			$fail = Jobs::runRetention( 'cron', true );
			assert_same( 'fail', $fail['state'] );
			assert_same( true, str_contains( $fail['summary'], '상담 게시판' ), $fail['summary'] );
			assert_same( 'cron', Jobs::status( Jobs::RETENTION )['via'] );
		}
	} finally {
		remove_filter( 'kplant/consult/board_ids', $none, 999 );
		null === $before ? delete_option( Jobs::STATUS_PREFIX . 'retention' ) : update_option( Jobs::STATUS_PREFIX . 'retention', $before, false );
	}
} );

test( 'Jobs::runRetention — 시험 상담 게시판: 성공 "삭제한 상담 글 N건" = Retention::run 과 같은 규칙(작성 + 90일 지난 글만 지움)', function () {
	if ( ! class_exists( 'KBContent' ) ) {
		throw new Kplant_Assertion_Failed( 'KBoard 없음(로컬 blueprint 는 켠다)' );
	}
	global $wpdb;
	$prefix = $wpdb->prefix;
	$wpdb->insert( "{$prefix}kboard_board_setting", array( 'board_name' => 'jobs 삭제 시험 ' . wp_generate_password( 6, false ), 'skin' => 'default', 'page_rpp' => 10, 'use_comment' => 'yes', 'use_editor' => '', 'permission_read' => 'all', 'permission_write' => 'all', 'admin_user' => '', 'use_category' => '', 'category1_list' => '', 'category2_list' => '', 'category3_list' => '', 'category4_list' => '', 'category5_list' => '', 'created' => wp_date( 'YmdHis' ) ) );
	$board = (int) $wpdb->insert_id;
	assert_same( true, $board > 0, '시험 게시판' );
	$only = static fn(): array => array( $board );
	add_filter( 'kplant/consult/board_ids', $only, 999 );
	$insert = static function ( string $date ) use ( $wpdb, $prefix, $board ): int {
		$wpdb->insert( "{$prefix}kboard_board_content", array( 'board_id' => $board, 'parent_uid' => 0, 'member_uid' => 0, 'member_display' => '시험', 'title' => 'jobs 시험 글', 'content' => '본문', 'date' => $date, 'update' => $date, 'view' => 0, 'comment' => 0, 'like' => 0, 'unlike' => 0, 'vote' => 0, 'category1' => '', 'category2' => '', 'category3' => '', 'category4' => '', 'category5' => '', 'secret' => 'true', 'notice' => '', 'search' => '3', 'thumbnail_file' => '', 'thumbnail_name' => '', 'status' => '', 'password' => 'x' ) );
		return (int) $wpdb->insert_id;
	};
	try {
		$old = $insert( kplant_jobs_kst( 'now' )->modify( '-91 days' )->format( 'YmdHis' ) );
		$new = $insert( kplant_jobs_kst( 'now' )->modify( '-89 days' )->format( 'YmdHis' ) );
		$row = Jobs::runRetention( 'manual' );
		assert_same( 'ok', $row['state'], $row['summary'] );
		assert_same( true, str_contains( $row['summary'], '삭제한 상담 글 1건' ), $row['summary'] );
		$left = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT `uid` FROM `{$prefix}kboard_board_content` WHERE `board_id` = %d", $board ) ) );
		assert_same( array( $new ), $left, '89일 글만 남음(91일 글 삭제)' );
		assert_same( 'manual', Jobs::status( Jobs::RETENTION )['via'] );
		// KBoard 가 꺼졌다고 치면(같은 표·게시판 그대로) 남은 글 1건 → 건너뜀이 아니라 실패(지울 수 없음을 알림)
		$off = Jobs::runRetention( 'manual', false );
		assert_same( 'fail', $off['state'], $off['summary'] );
		assert_same( true, str_contains( $off['summary'], '상담 글 1건이 남아' ), $off['summary'] );
		unset( $old );
	} finally {
		remove_filter( 'kplant/consult/board_ids', $only, 999 );
		$wpdb->query( $wpdb->prepare( "DELETE FROM `{$prefix}kboard_board_content` WHERE `board_id` = %d", $board ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM `{$prefix}kboard_board_meta` WHERE `board_id` = %d", $board ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM `{$prefix}kboard_board_setting` WHERE `uid` = %d", $board ) );
	}
} );

test( 'Jobs — 같은 작업이 도는 중(잠금)이면 시작하지 않고 기록도 덮지 않음 · 중간에 끊기면 "중간에 멈춤" 기록·잠금 풀림', function () {
	$key    = Jobs::STATUS_PREFIX . 'retention';
	$before = get_option( $key, null );
	try {
		update_option( $key, array( 'state' => 'ok', 'at' => 1, 'summary' => '앞 기록', 'via' => 'cron', 'started' => 1 ), false );
		assert_same( true, Import::acquireLock( Jobs::LOCK_PREFIX . 'retention', Jobs::LOCK_TTL ) );
		$busy = Jobs::runRetention( 'manual', false );
		assert_same( array( true, '앞 기록' ), array( $busy['busy'] ?? false, Jobs::status( Jobs::RETENTION )['summary'] ) );
		Import::releaseLock( Jobs::LOCK_PREFIX . 'retention' );

		$running = new ReflectionProperty( Jobs::class, 'running' );
		$running->setValue( null, array( Jobs::RETENTION => 'cron' ) );
		Import::acquireLock( Jobs::LOCK_PREFIX . 'retention', Jobs::LOCK_TTL );
		Jobs::recordInterrupted();
		$s = Jobs::status( Jobs::RETENTION );
		assert_same( array( 'fail', true ), array( $s['state'], str_contains( $s['summary'], '중간에 멈춤' ) ), $s['summary'] );
		assert_same( true, Import::acquireLock( Jobs::LOCK_PREFIX . 'retention', Jobs::LOCK_TTL ), '잠금 풀림' );
		assert_same( array(), $running->getValue(), '실행 목록 비움' );
	} finally {
		Import::releaseLock( Jobs::LOCK_PREFIX . 'retention' );
		null === $before ? delete_option( $key ) : update_option( $key, $before, false );
	}
} );

test( '설정 화면 — "자동 작업" 표(두 작업·지금 실행·칼럼 자동 게시) · 크론 비밀값 없음 · 외부 호출 경로(POST /kplant/v1/consult/retention) 닫힘', function () {
	require_once ABSPATH . 'wp-admin/includes/template.php'; // submit_button() — 시험 러너는 REST 요청이라 관리 화면 함수가 없다
	$admin = get_user_by( 'login', 'admin' );
	$prev  = get_current_user_id();
	wp_set_current_user( (int) $admin->ID );
	$level = ob_get_level();
	ob_start();
	try {
		Settings::page();
	} finally {
		$html = (string) ob_get_clean();
		while ( ob_get_level() > $level ) {
			ob_end_clean();
		}
		wp_set_current_user( $prev );
	}
	foreach ( array( 'id="kplant-jobs-table"', '상담 글 자동 삭제', '칼럼 자동 등록', 'kplant-job-run-retention', 'kplant-job-run-columns', 'kplant-job-run-backfill', 'id="kplant-column-publish"', 'id="kplant-consult-links"', 'id="kplant-daum-webmaster"' ) as $needle ) {
		assert_same( true, str_contains( $html, $needle ), $needle );
	}
	foreach ( array( '크론 비밀값', 'KPLANT_CRON_SECRET', 'GitHub 저장소' ) as $gone ) {
		assert_same( false, str_contains( $html, $gone ), "없어야 함: {$gone}" );
	}
	assert_same( false, isset( rest_get_server()->get_routes()['/kplant/v1/consult/retention'] ), '외부 호출 경로 없음' );
	$res = rest_do_request( new WP_REST_Request( 'POST', '/kplant/v1/consult/retention' ) );
	assert_same( 404, $res->get_status() );
	assert_same( true, isset( rest_get_server()->get_routes()['/kplant/v1/columns/import'] ), '칼럼 수신 API 는 남김(이 PC 대안 경로)' );
} );

test( 'Jobs::raiseTimeLimit — 무제한(0)이나 이미 큰 상한은 그대로(줄이지 않음), 작은 상한만 올림', function () {
	$before = (int) ini_get( 'max_execution_time' );
	try {
		ini_set( 'max_execution_time', '0' );
		assert_same( false, Jobs::raiseTimeLimit( 300 ), '무제한 → 그대로' );
		assert_same( '0', ini_get( 'max_execution_time' ) );
		ini_set( 'max_execution_time', '600' );
		assert_same( false, Jobs::raiseTimeLimit( 300 ), '600 → 그대로' );
		assert_same( '600', ini_get( 'max_execution_time' ) );
	} finally {
		set_time_limit( $before );
	}
} );

test( 'Jobs::rows — 화면·알림판 공용 줄: 이름·다음 예정·마지막 실행·결과·실행 방식', function () {
	$rows = Jobs::rows();
	assert_same( array( 'retention', 'columns' ), array_column( $rows, 'key' ) );
	assert_same( array( '상담 글 자동 삭제', '칼럼 자동 등록(네이버 블로그)' ), array_column( $rows, 'label' ) );
	foreach ( $rows as $r ) {
		assert_same( true, is_int( $r['next'] ) && $r['next'] > 0, $r['key'] . ' 다음 예정' );
	}
	$staff = get_user_by( 'login', 'staff1' );
	assert_same( true, user_can( $staff, 'edit_posts' ), '직원은 알림판 위젯을 본다(edit_posts)' );
	assert_same( false, user_can( $staff, Jobs::CAPABILITY ), '직원은 [지금 실행] 못 함' );
} );

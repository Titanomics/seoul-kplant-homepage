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



test(
	'Jobs(치과) — 예약 작업은 칼럼 자동 등록 하나(매일 10:10·22:10 KST), 상담 글 삭제 작업 없음',
	function () {
		assert_same( array( Jobs::COLUMNS ), array_keys( Jobs::JOBS ) );
		assert_same( 'kplant_column_sync', Jobs::COLUMNS );
		assert_same( array( 'columns', 'twicedaily', '10:10,22:10' ), array( Jobs::JOBS[ Jobs::COLUMNS ][0], Jobs::JOBS[ Jobs::COLUMNS ][2], Jobs::JOBS[ Jobs::COLUMNS ][3] ) );
		Jobs::ensureScheduled();
		assert_same( true, false !== wp_next_scheduled( Jobs::COLUMNS ) );
		assert_same( false, wp_next_scheduled( 'kplant_consult_retention' ) );
	}
);

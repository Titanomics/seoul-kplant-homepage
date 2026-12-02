<?php
/**
 * Plugin Name: kplant Playground PHP 세션 경로 보정(로컬 전용)
 * Description: 로컬 Playground 에서 PHP 세션이 열리게 한다. 배포 대상(wp-content/) 아님 — dev/ 만 Playground 에 마운트된다.
 *
 * 왜(2026-11-12 Task 2 실측): @wp-playground/cli 3.1.64 의 PHP 는 session.save_path 가 '/home/web_user' 인데
 *   그 폴더가 없어서 session_start() 가 "open(/home/web_user/sess_…) failed: No such file or directory" 로 실패한다.
 *   KBoard 6.8 은 세션에 ALTCHA 문제(비회원 글쓰기)와 비밀글 비밀번호 확인 상태($_SESSION['kboard_confirm'])를 담으므로
 *   세션이 없으면 비회원 글쓰기가 "CAPTCHA unavailable"(503)로 막히고 비밀번호 확인도 유지되지 않는다.
 *   운영(카페24 PHP)은 세션 저장 경로가 있으므로 이 보정은 로컬 시험 환경을 운영과 맞추는 것뿐이다.
 *
 * 경로: Playground 작업자(worker) 여러 개가 같은 사이트 폴더(/wordpress)를 공유하므로 그 안(WP_CONTENT_DIR)에 둔다
 *   (/tmp 는 작업자마다 따로일 수 있어 요청마다 세션이 끊길 수 있다). 사이트 폴더는 매번 새로 만드는 임시 폴더다(dev/start.ts).
 *   이 폴더는 Windows 디스크에 연결된 폴더라 Playground 가 세션 파일 잠금 해제 때 "lockWholeFile: unlock failed" 경고를
 *   [WebServer] 출력에 남긴다 — 세션 읽기·쓰기는 정상(2026-11-12 compat-gate KBoard 시험 통과로 확인), 경고만 무시한다.
 * 로컬(WP_ENVIRONMENT_TYPE=local)이고 지금 경로가 쓸 수 없을 때만 바꾼다. 접속은 127.0.0.1 전용(dev/loopback-only.mjs).
 */

defined( 'ABSPATH' ) || exit;

if ( 'local' === wp_get_environment_type() && PHP_SESSION_NONE === session_status() ) {
	$kplant_session_path = (string) session_save_path();
	if ( '' === $kplant_session_path || ! is_dir( $kplant_session_path ) || ! is_writable( $kplant_session_path ) ) {
		$kplant_session_dir = WP_CONTENT_DIR . '/kplant-local-sessions';
		if ( ! is_dir( $kplant_session_dir ) ) {
			wp_mkdir_p( $kplant_session_dir );
		}
		if ( is_dir( $kplant_session_dir ) && is_writable( $kplant_session_dir ) ) {
			session_save_path( $kplant_session_dir );
		}
	}
	unset( $kplant_session_path, $kplant_session_dir );
}

<?php
/**
 * 관리자 화면 `설정 > kplant-core 설정`(manage_options) — 구역 셋을 한 화면에:
 *  1) 자동 작업(Jobs::settingsSection — 상담 글 자동 삭제·칼럼 자동 등록의 마지막 실행·결과·[지금 실행]·칼럼 자동 게시 켜기, 2026-11-29)
 *  2) 상담 바로가기 주소 3칸(Consult\Links::settingsSection — 수정 1차)
 * 예전 "크론 비밀값 새로 만들기"(GitHub Actions 가 보내던 X-Kplant-Cron 비밀값)는 없앴다 — 상담 자동 삭제가 사이트 안 예약 작업으로 돌아
 * 바깥에서 부르는 경로(POST /wp-json/kplant/v1/consult/retention)가 필요 없다(2026-11-29). 화면 주소(page=kplant-core-settings)는 그대로.
 */

namespace Kplant\Core;

defined( 'ABSPATH' ) || exit;

final class Settings {
	public const PAGE       = 'kplant-core-settings';
	public const CAPABILITY = 'manage_options';

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
	}

	public static function menu(): void {
		add_options_page( 'kplant-core 설정', 'kplant-core 설정', self::CAPABILITY, self::PAGE, array( self::class, 'page' ) );
	}

	public static function page(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.' ), 403 );
		}
		echo '<div class="wrap"><h1>kplant-core 설정</h1>';
		Jobs::settingsSection();
		Consult\Links::settingsSection();
		echo '</div>';
	}
}

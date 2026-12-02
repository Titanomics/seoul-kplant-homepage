<?php
/**
 * 편집기에서 kplant 자동 블록을 실제 모양으로(대표 2026-11-27 "편집화면에서도 실제 모양이 보이게 고쳐줘").
 *
 * 문제: 테마·플러그인의 kplant/* 블록은 서버에서만 등록돼(render_callback) 블록 편집기가 "사이트에서 'kplant/…' 블록을 지원하지 않습니다" 네모
 * (core/missing)로 그렸다 — 진료시간 표·예약 단추·오시는 길·외국어 원천 표 등이 편집기에서 안 보이고, 직원이 지워도 되는 것처럼 보였다.
 *
 * 해결(빌드 없이 — assets/editor-blocks.js, wp.* 전역만): 서버에 등록된 kplant/* 동적 블록 가운데 편집기 등록이 따로 없는 것(review-badge 는
 * 자기 스크립트가 있다)을 모두 편집기에도 등록하고, 편집 화면에서는 ServerSideRender(REST /wp/v2/block-renderer)로 **홈페이지와 같은 HTML**을 그린다.
 * 테마 CSS 는 add_editor_style(site.css — 테마 functions.php)로 편집기 안에도 실려 같은 모양이 된다. 값(진료시간·금액·주소)은 설정·한국어 원천에서
 * 오므로 편집기에서는 글자를 고칠 칸이 없다(미리보기만, 링크·단추는 눌리지 않게).
 *
 * 잠금: 블록 잠금을 풀 수 없는 계정(kplant_unlock_blocks 없음 — 직원·칼럼봇)에게는 이 블록들의 기본 잠금을 "옮기기·지우기 금지"로 두고
 * 삽입기에서 숨긴다(블록 속성 lock 의 기본값 — 기본값은 저장 때 쓰이지 않으므로 본문 글자는 그대로 → 원장 승인 지문(Seal·LiveSeal)·PublishPress
 * 수정안 흐름과 무관). 기본값에는 표식 키(kplantDefault)를 넣어, 관리자가 본문에 직접 적어 둔 잠금({move, remove})과 값이 같아져 저장 때 지워지는
 * 일이 없게 한다(agy Neon P1 2026-11-27). 직원은 잠금 해제 UI·코드 편집기가 이미 꺼져 있다(테마 functions.php — canLockBlocks·codeEditingEnabled).
 * 원장·관리자는 지금처럼 옮기고 지울 수 있다.
 *
 * 외국어 쪽 언어: 편집기 미리보기 요청은 REST 라 is_page() 가 거짓 → I18n::current() 가 그 미리보기 요청(/wp/v2/block-renderer/)에 한해
 * post_id 쪽(수정안이면 원래 쪽)으로 언어를 정한다(I18n::previewStart·previewEnd).
 */

namespace Kplant\Core;

use WP_Block_Type_Registry;

defined( 'ABSPATH' ) || exit;

final class EditorBlocks {
	public const HANDLE = 'kplant-editor-blocks';

	/** 편집기 등록을 따로 갖는 블록(EditorPanel — assets/review-badge-editor.js). */
	private const OWN_EDITOR = array( 'kplant/review-badge' );

	public static function register(): void {
		add_action( 'enqueue_block_editor_assets', array( self::class, 'enqueue' ) );
	}

	/**
	 * 편집기에 미리보기로 등록할 블록 — 서버 렌더(render_callback)가 있고 편집기 스크립트가 없는 kplant/* 전부(이름순). 이름 → {title, attributes}.
	 *
	 * @return array<string, array{title: string, category: string, attributes: object, supports: object}>
	 */
	public static function blocks(): array {
		$out = array();
		foreach ( WP_Block_Type_Registry::get_instance()->get_all_registered() as $name => $type ) {
			if ( ! str_starts_with( $name, 'kplant/' ) || in_array( $name, self::OWN_EDITOR, true ) || ! is_callable( $type->render_callback ) ) {
				continue;
			}
			if ( array() !== (array) $type->editor_script_handles ) {
				continue;
			}
			$out[ $name ] = array(
				'title'      => (string) $type->title,
				'category'   => (string) ( $type->category ?? '' ),
				'attributes' => (object) $type->get_attributes(),
				'supports'   => (object) (array) $type->supports,
			);
		}
		ksort( $out );
		return $out;
	}

	/** 잠금 기본값을 걸 계정인가(블록 잠금을 풀 권한이 없는 계정 — 직원 등). */
	public static function lockByDefault(): bool {
		return ! current_user_can( 'kplant_unlock_blocks' );
	}

	public static function enqueue(): void {
		$file = dirname( __DIR__ ) . '/assets/editor-blocks.js';
		wp_enqueue_script(
			self::HANDLE,
			plugins_url( 'assets/editor-blocks.js', dirname( __DIR__ ) . '/kplant-core.php' ),
			array( 'wp-blocks', 'wp-block-editor', 'wp-components', 'wp-data', 'wp-element', 'wp-server-side-render' ),
			(string) filemtime( $file ),
			true
		);
		wp_add_inline_script(
			self::HANDLE,
			'window.kplantEditorBlocks = ' . wp_json_encode(
				array(
					'blocks' => (object) self::blocks(),
					'lock'   => self::lockByDefault(),
					'empty'  => '(자동 표시 덩어리 — 이 쪽에서는 홈페이지에 아무것도 나오지 않습니다)',
				),
				JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
			) . ';',
			'before'
		);
	}
}

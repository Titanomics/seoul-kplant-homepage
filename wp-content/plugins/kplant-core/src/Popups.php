<?php
/**
 * 홈 팝업(진료일정·안내 — 대표 질문 2026-11-27 "관리자에서 … 팝업뜨는거는 어떻게 수정해? 진료일정이라든가").
 *
 * 관리(왼쪽 메뉴 **팝업**, 권한 kplant_manage_popups — Roles: 직원·원장·관리자): 글 종류 kplant_popup(공개 주소 없음·REST 없음·고전 편집 화면).
 * 팝업 하나 = 제목(필수 — 창 이름·화면 낭독기 이름) + 그림(선택 — 대표 이미지 칸) + 글(필수 — 그림이 있으면 그림 속 글자 그대로 = 대체 글,
 * 없으면 이 글이 창에 보인다) + 누르면 갈 주소(선택) + 게시 시작일·끝일(끝일 필수, 둘 다 그날 포함 — 서울 날짜) + 보이는 순서.
 * 직원이 바로 올리고 내린다(설계: 공지·휴진·팝업은 직원이 바로 게시) — 원장 승인 지문·검토 배지와 무관(고정 페이지가 아니다).
 *
 * 게시 막기(공개·예약으로 저장할 때 — wp_insert_post_data, 편집 화면·빠른 편집 모두): 제목·글이 비었거나 길다, 끝일 없음·날짜 틀림·끝일 < 시작일,
 * 주소 틀림, 의료광고 금지 표현(BANNED — tests/e2e/ad-rules.ts AD_BANNED 와 같은 식, 단위 시험이 같은지 본다)이면 임시글로 저장하고 고칠 점을 알린다.
 *
 * 보이는 곳: 한국어 홈(글 목록 홈 — 외국어 언어 홈 /en/ 등은 고정 페이지라 해당 없음)만. 지금 보일 팝업이 없으면 HTML·CSS·JS 를 하나도 싣지 않는다.
 * 화면(assets/popup.css·popup.js — 외부 요청 0, 쿠키 0): 바닥글(wp_footer)에 hidden 으로 넣고 스크립트가 보인다(스크립트 없으면 안 보임 — 같은 내용은 공지로).
 *  - 넓은 PC(1280px 이상): 머리 아래 왼쪽에 작은 창, 여러 개면 나란히(최대 MAX_SHOWN). 그보다 좁으면 하나씩 차례로 — 640px 미만(휴대폰)은 하단 바 위 카드, 높이 화면 30% 이하
 *    (구글 검색 센터 "Avoid intrusive interstitials and dialogs" — 전체를 가리는 창 대신 화면의 작은 부분만 쓰는 배너.
 *    https://developers.google.com/search/docs/appearance/avoid-intrusive-interstitials 2026-11-27 확인: "use banners that take up only a
 *    small fraction of the screen", "Don't obscure the entire page" — 비율 수치는 문서에 없다 → 30% 는 우리 기준(e2e 가 잰다)).
 *  - 닫기(이번 화면만) · 오늘 하루 보지 않기(이 기기 localStorage 에 `kplant-popup-hide:{번호}` = 서울 날짜 'YYYY-MM-DD' 만 — 개인정보 아님, 서버로 가지 않음).
 *  - 비모달 대화상자(role=dialog aria-modal=false, 제목으로 이름) — 열릴 때 첫 창으로 초점, Esc 닫기, Tab 은 창 안 단추 순서대로 이어 페이지로.
 *  - 고정 위치(position: fixed)라 본문 배치가 밀리지 않는다. 페이지 캐시가 있어도 끝일이 지난 창은 스크립트가 날짜(data-end)를 다시 보고 숨긴다.
 *
 * 진료시간의 '날짜별 예외'(임시 휴진 — 오늘 진료 바·진료시간 표)와는 별개다. 휴진은 진료시간 설정에 먼저 넣고, 알리려면 팝업·공지도 쓴다(편집 화면 안내).
 */

namespace Kplant\Core;

use Kplant\Core\Hours\Rules;
use WP_Post;

defined( 'ABSPATH' ) || exit;

final class Popups {
	public const TYPE       = 'kplant_popup';
	public const CAPABILITY = 'kplant_manage_popups';

	public const META_TEXT  = '_kplant_popup_text';
	public const META_LINK  = '_kplant_popup_link';
	public const META_START = '_kplant_popup_start';
	public const META_END   = '_kplant_popup_end';

	/** 편집 화면 저장 nonce. */
	public const NONCE       = 'kplant_popup_save';
	public const NONCE_FIELD = 'kplant_popup_nonce';

	/** 이 기기 저장 키 앞부분(값 = 서울 날짜 'YYYY-MM-DD' 만). popup.js 와 같다. */
	public const STORAGE_PREFIX = 'kplant-popup-hide:';

	public const TITLE_MAX = 40;
	public const TEXT_MAX  = 500;
	public const ORDER_MAX = 999;
	public const LINK_MAX  = 500;

	/** 한 번에 보이는 창 수(순서 앞쪽부터). */
	public const MAX_SHOWN = 3;

	/**
	 * 의료광고 금지 표현 — tests/e2e/ad-rules.ts AD_BANNED 와 같은 식(PCRE·u). 고칠 때 둘 다 고친다(tests/unit/popup-ad-rules.test.ts 가 같은지 본다).
	 */
	public const BANNED = '/후기|체험기|경험담|별점|리뷰|전\s?후\s?사진|치료\s?사례|시술\s?장면|보증|A\/S|최초|최고|1위|100\s?%|완치|할인|이벤트|(?<!아동발달)전문(?!의)|아동발달전문(?!지도사)/u';

	/** 고칠 점 코드 → 고정 문구(편집 화면 알림). banned 는 걸린 말을 덧붙인다. */
	public const PROBLEMS = array(
		'title_missing'   => '제목을 써 주세요(예: 12월 진료일정 안내).',
		'title_too_long'  => '제목은 40자 이내로 써 주세요.',
		'text_missing'    => '글을 써 주세요 — 그림이 있으면 그림 속 글자를 그대로, 그림이 없으면 창에 보일 글을 씁니다.',
		'text_too_long'   => '글은 500자 이내로 써 주세요.',
		'link_invalid'    => '누르면 갈 주소는 https://(또는 http://)로 시작하는 주소나 /로 시작하는 이 홈페이지 안 주소(예: /notices/)로, 500자 이내로 써 주세요.',
		'start_invalid'   => '게시 시작일을 달력에서 다시 골라 주세요.',
		'end_missing'     => '게시 끝일을 골라 주세요 — 그날이 지나면 자동으로 안 보입니다.',
		'end_invalid'     => '게시 끝일을 달력에서 다시 골라 주세요.',
		'end_before_start' => '게시 끝일이 시작일보다 앞입니다.',
		'banned'          => '의료광고에 쓸 수 없는 표현이 있습니다',
	);

	/** 공개로 보는 상태(게시 막기 대상). */
	private const LIVE = array( 'publish', 'future', 'private' );

	/** 이번 저장에서 찾은 고칠 점(redirect_post_location 이 알림 주소에 싣는다). @var array{codes: string[], hit: string, id: int}|null */
	private static ?array $held = null;

	/** 이번 요청의 지금 보일 팝업(한 번만 계산). @var WP_Post[]|null */
	private static ?array $shown = null;

	public static function register(): void {
		add_action( 'init', array( self::class, 'registerType' ) );
		add_filter( 'wp_insert_post_data', array( self::class, 'holdInvalidPublish' ), 10, 3 );
		add_action( 'save_post_' . self::TYPE, array( self::class, 'saveFields' ), 10, 2 );
		add_filter( 'redirect_post_location', array( self::class, 'redirectLocation' ), 10, 2 );
		add_action( 'add_meta_boxes_' . self::TYPE, array( self::class, 'metaBoxes' ) );
		add_action( 'edit_form_after_title', array( self::class, 'guide' ) );
		add_filter( 'enter_title_here', array( self::class, 'titlePlaceholder' ), 10, 2 );
		add_action( 'admin_notices', array( self::class, 'notices' ) );
		add_filter( 'post_updated_messages', array( self::class, 'updatedMessages' ) );
		add_filter( 'manage_' . self::TYPE . '_posts_columns', array( self::class, 'columns' ) );
		add_action( 'manage_' . self::TYPE . '_posts_custom_column', array( self::class, 'column' ), 10, 2 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_action( 'wp_footer', array( self::class, 'render' ), 5 );
	}

	// ── 글 종류 ─────────────────────────────────────────────

	public static function registerType(): void {
		$cap = self::CAPABILITY;
		register_post_type(
			self::TYPE,
			array(
				'labels'              => array(
					'name'                  => '팝업',
					'singular_name'         => '팝업',
					'menu_name'             => '팝업',
					'all_items'             => '모든 팝업',
					'add_new'               => '새 팝업',
					'add_new_item'          => '새 팝업 올리기',
					'edit_item'             => '팝업 고치기',
					'new_item'              => '새 팝업',
					'view_item'             => '팝업 보기',
					'search_items'          => '팝업 찾기',
					'not_found'             => '팝업이 없습니다.',
					'not_found_in_trash'    => '휴지통에 팝업이 없습니다.',
					'featured_image'        => '팝업 그림(선택)',
					'set_featured_image'    => '팝업 그림 고르기',
					'remove_featured_image' => '팝업 그림 빼기',
					'use_featured_image'    => '팝업 그림으로 쓰기',
					'item_published'        => '팝업을 게시했습니다.',
					'item_updated'          => '팝업을 저장했습니다.',
				),
				'description'         => '한국어 홈에 뜨는 안내 창(진료일정 등).',
				'public'              => false,
				'publicly_queryable'  => false,
				'exclude_from_search' => true,
				'show_ui'             => true,
				'show_in_menu'        => true,
				'show_in_nav_menus'   => false,
				'show_in_admin_bar'   => false,
				'show_in_rest'        => false,
				'menu_position'       => 31,
				'menu_icon'           => 'dashicons-megaphone',
				'hierarchical'        => false,
				'has_archive'         => false,
				'rewrite'             => false,
				'query_var'           => false,
				'can_export'          => true,
				'delete_with_user'    => false,
				'supports'            => array( 'title', 'thumbnail' ),
				'capability_type'     => array( 'kplant_popup', 'kplant_popups' ),
				'map_meta_cap'        => true,
				// 기본 권한을 모두 하나로 — 이 권한이 있으면 남이 만든 팝업까지 올리고·고치고·내린다(직원끼리 교대 근무).
				'capabilities'        => array(
					'edit_posts'             => $cap,
					'edit_others_posts'      => $cap,
					'edit_private_posts'     => $cap,
					'edit_published_posts'   => $cap,
					'publish_posts'          => $cap,
					'read_private_posts'     => $cap,
					'delete_posts'           => $cap,
					'delete_others_posts'    => $cap,
					'delete_private_posts'   => $cap,
					'delete_published_posts' => $cap,
					'create_posts'           => $cap,
				),
			)
		);
		// 블록 테마는 대표 이미지 지원이 기본이지만(5.9~), 꺼진 테마에서도 팝업 그림 칸이 나오게.
		if ( ! current_theme_supports( 'post-thumbnails' ) ) {
			add_theme_support( 'post-thumbnails', array( self::TYPE ) );
		}
	}

	// ── 판정(순수 함수 — 단위 시험) ───────────────────────────

	/** 서울 기준 오늘 'YYYY-MM-DD'(Hours\Rules::today — 필터 kplant_now 반영). */
	public static function today(): string {
		return Rules::today()->format( 'Y-m-d' );
	}

	/** 'YYYY-MM-DD' 실제 날짜인가. */
	public static function isDate( mixed $value ): bool {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})\z/', $value, $m ) ) {
			return false;
		}
		return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}

	/**
	 * 기간 판정(둘 다 그날 포함). 시작일 빈칸 = 이미 시작. 끝일은 필수.
	 *
	 * @return 'active'|'scheduled'|'ended'|'invalid'
	 */
	public static function window( string $start, string $end, string $today ): string {
		if ( ! self::isDate( $end ) || ( '' !== $start && ! self::isDate( $start ) ) || ! self::isDate( $today ) ) {
			return 'invalid';
		}
		if ( '' !== $start && $end < $start ) {
			return 'invalid';
		}
		if ( '' !== $start && $today < $start ) {
			return 'scheduled';
		}
		return $today > $end ? 'ended' : 'active';
	}

	/** 의료광고 금지 표현 — 걸린 말(없으면 null). */
	public static function bannedHit( string $text ): ?string {
		$hits = AdRules::matches( $text ); // 정본 config/ad-rules.json(게시 검사·칼럼과 같은 규칙)
		return array() === $hits ? null : $hits[0];
	}

	/** 누르면 갈 주소 정리 — '' = 없음, null = 틀림. 이 홈페이지 안 경로(/…, // 아님) 또는 http(s) 주소만. */
	public static function link( mixed $raw ): ?string {
		if ( ! is_string( $raw ) ) {
			return null;
		}
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return '';
		}
		if ( strlen( $raw ) > self::LINK_MAX ) {
			return null;
		}
		if ( preg_match( '/[\x00-\x20"<>\\\\]/', $raw ) ) {
			return null;
		}
		if ( '/' === $raw[0] ) {
			return '/' === ( $raw[1] ?? '' ) ? null : $raw;
		}
		if ( 1 !== preg_match( '#^https?://[^/?\#]+#i', $raw ) ) {
			return null;
		}
		$clean = esc_url_raw( $raw, array( 'http', 'https' ) );
		return '' === $clean ? null : $clean;
	}

	/**
	 * 편집 화면 입력 정리(문자열이 아니면 '' — 그 칸은 고칠 점으로 잡힌다).
	 *
	 * @param array<string, mixed> $raw $_POST 꼴(wp_unslash 한 값)
	 * @return array{text: string, link: string, link_ok: bool, start: string, end: string, order: int}
	 */
	public static function fields( array $raw ): array {
		$str  = static fn( string $key ): string => isset( $raw[ $key ] ) && is_string( $raw[ $key ] ) ? $raw[ $key ] : '';
		$link = self::link( $str( 'kplant_popup_link' ) );
		return array(
			'text'    => trim( sanitize_textarea_field( $str( 'kplant_popup_text' ) ) ),
			'link'    => $link ?? trim( sanitize_text_field( $str( 'kplant_popup_link' ) ) ),
			'link_ok' => null !== $link,
			'start'   => trim( $str( 'kplant_popup_start' ) ),
			'end'     => trim( $str( 'kplant_popup_end' ) ),
			'order'   => max( 0, min( self::ORDER_MAX, (int) $str( 'kplant_popup_order' ) ) ),
		);
	}

	/**
	 * 게시하기 전 고칠 점.
	 *
	 * @param array{text: string, link: string, link_ok?: bool, start: string, end: string} $f
	 * @return array{codes: string[], hit: string} hit = 걸린 금지 표현(없으면 '')
	 */
	public static function problems( string $title, array $f ): array {
		$codes = array();
		$title = trim( $title );
		if ( '' === $title ) {
			$codes[] = 'title_missing';
		} elseif ( mb_strlen( $title, 'UTF-8' ) > self::TITLE_MAX ) {
			$codes[] = 'title_too_long';
		}
		if ( '' === $f['text'] ) {
			$codes[] = 'text_missing';
		} elseif ( mb_strlen( $f['text'], 'UTF-8' ) > self::TEXT_MAX ) {
			$codes[] = 'text_too_long';
		}
		if ( ! ( $f['link_ok'] ?? ( null !== self::link( $f['link'] ) ) ) ) {
			$codes[] = 'link_invalid';
		}
		$start_ok = '' === $f['start'] || self::isDate( $f['start'] );
		if ( ! $start_ok ) {
			$codes[] = 'start_invalid';
		}
		if ( '' === $f['end'] ) {
			$codes[] = 'end_missing';
		} elseif ( ! self::isDate( $f['end'] ) ) {
			$codes[] = 'end_invalid';
		} elseif ( $start_ok && '' !== $f['start'] && $f['end'] < $f['start'] ) {
			$codes[] = 'end_before_start';
		}
		$hit = self::bannedHit( $title . "\n" . $f['text'] ) ?? '';
		if ( '' !== $hit ) {
			$codes[] = 'banned';
		}
		return array(
			'codes' => $codes,
			'hit'   => $hit,
		);
	}

	/** 저장된 값. @return array{text: string, link: string, start: string, end: string} */
	public static function stored( int $post_id ): array {
		$get = static fn( string $key ): string => (string) get_post_meta( $post_id, $key, true );
		return array(
			'text'  => $get( self::META_TEXT ),
			'link'  => $get( self::META_LINK ),
			'start' => $get( self::META_START ),
			'end'   => $get( self::META_END ),
		);
	}

	/**
	 * 지금 보일 팝업 — 게시됨 + 기간 안 + 고칠 점 없음(저장 뒤 다른 길로 바뀐 값도 다시 본다), 순서(작은 수 먼저)·최근 게시 순, 최대 MAX_SHOWN.
	 *
	 * @param WP_Post[] $posts
	 * @return WP_Post[]
	 */
	public static function active( array $posts, string $today ): array {
		$out = array();
		foreach ( $posts as $post ) {
			if ( ! $post instanceof WP_Post || self::TYPE !== $post->post_type || 'publish' !== $post->post_status ) {
				continue;
			}
			$f = self::stored( $post->ID );
			if ( 'active' !== self::window( $f['start'], $f['end'], $today ) || array() !== self::problems( $post->post_title, $f )['codes'] ) {
				continue;
			}
			$out[] = $post;
		}
		usort(
			$out,
			static fn( WP_Post $a, WP_Post $b ): int => array( $a->menu_order, $b->post_date_gmt, $b->ID ) <=> array( $b->menu_order, $a->post_date_gmt, $a->ID )
		);
		return array_slice( $out, 0, self::MAX_SHOWN );
	}

	// ── 저장 ─────────────────────────────────────────────

	/** 편집 화면 요청의 nonce 가 맞는가(맞으면 그 요청의 입력값을 쓴다). */
	private static function hasForm( array $postarr ): bool {
		$nonce = $postarr[ self::NONCE_FIELD ] ?? '';
		return is_string( $nonce ) && false !== wp_verify_nonce( $nonce, self::NONCE );
	}

	/**
	 * wp_insert_post_data — 공개·예약으로 저장할 때 고칠 점이 있으면 임시글로. 편집 화면이면 그 요청의 입력값, 아니면(빠른 편집 등) 저장된 값으로 본다.
	 * 편집 화면의 순서 칸은 menu_order 로 넣는다.
	 */
	public static function holdInvalidPublish( array $data, array $postarr, mixed $unsanitized = null ): array {
		if ( self::TYPE !== ( $data['post_type'] ?? '' ) ) {
			return $data;
		}
		self::$held = null; // 한 요청에서 여러 팝업을 저장해도 앞 팝업의 알림이 남지 않게.
		$raw        = is_array( $unsanitized ) ? $unsanitized : $postarr;
		if ( self::hasForm( $raw ) ) {
			$f                  = self::fields( wp_unslash( $raw ) );
			$data['menu_order'] = $f['order'];
		} else {
			$f = self::stored( (int) ( $postarr['ID'] ?? 0 ) );
			// wp_insert_post( meta_input ) 로 같이 들어오는 값 — 글 저장 뒤에 들어가므로 지금 판정에 합친다(Neon P3).
			$meta = isset( $raw['meta_input'] ) && is_array( $raw['meta_input'] ) ? wp_unslash( $raw['meta_input'] ) : array();
			foreach ( array( 'text' => self::META_TEXT, 'link' => self::META_LINK, 'start' => self::META_START, 'end' => self::META_END ) as $k => $key ) {
				if ( array_key_exists( $key, $meta ) ) {
					$f[ $k ] = is_string( $meta[ $key ] ) ? $meta[ $key ] : '';
				}
			}
		}
		if ( ! in_array( $data['post_status'] ?? '', self::LIVE, true ) ) {
			return $data;
		}
		$found = self::problems( wp_unslash( (string) ( $data['post_title'] ?? '' ) ), $f );
		if ( array() !== $found['codes'] ) {
			$data['post_status'] = 'draft';
			self::$held          = $found + array( 'id' => (int) ( $postarr['ID'] ?? 0 ) );
		}
		return $data;
	}

	/** save_post_kplant_popup — 편집 화면 칸 저장(nonce·권한 확인). 고칠 점이 있어도 입력은 남긴다(임시글). */
	public static function saveFields( int $post_id, WP_Post $post ): void {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || ! self::hasForm( $_POST ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- hasForm 이 nonce 를 본다.
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$f = self::fields( wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$values = array(
			self::META_TEXT  => mb_substr( $f['text'], 0, self::TEXT_MAX * 2, 'UTF-8' ),
			self::META_LINK  => mb_substr( $f['link'], 0, self::LINK_MAX * 2, 'UTF-8' ),
			self::META_START => self::isDate( $f['start'] ) ? $f['start'] : '',
			self::META_END   => self::isDate( $f['end'] ) ? $f['end'] : '',
		);
		foreach ( $values as $key => $value ) {
			'' === $value ? delete_post_meta( $post_id, $key ) : update_post_meta( $post_id, $key, $value );
		}
	}

	/** 고칠 점이 있었으면 WP 의 "게시됨" 알림 대신 우리 알림(고정 문구 코드 + 걸린 말). */
	public static function redirectLocation( string $location, int $post_id ): string {
		$held       = self::$held;
		self::$held = null;
		if ( null === $held || self::TYPE !== get_post_type( $post_id ) || ( $held['id'] > 0 && $held['id'] !== $post_id ) ) {
			return $location;
		}
		$location = remove_query_arg( 'message', $location );
		return add_query_arg(
			array(
				'kplant_popup_problems' => implode( ',', $held['codes'] ),
				'kplant_popup_hit'      => rawurlencode( $held['hit'] ),
			),
			$location
		);
	}

	// ── 관리 화면 ─────────────────────────────────────────

	public static function metaBoxes(): void {
		add_meta_box( 'kplant-popup-fields', '팝업 내용', array( self::class, 'fieldsBox' ), self::TYPE, 'normal', 'high' );
	}

	public static function titlePlaceholder( string $text, WP_Post $post ): string {
		return self::TYPE === $post->post_type ? '팝업 제목(예: 12월 진료일정 안내)' : $text;
	}

	/** 제목 칸 아래 안내 — 휴진은 진료시간 설정이 먼저. */
	public static function guide( WP_Post $post ): void {
		if ( self::TYPE !== $post->post_type ) {
			return;
		}
		$hours = current_user_can( 'kplant_manage_hours' ) ? admin_url( 'admin.php?page=kplant-hours' ) : '';
		echo '<div class="notice notice-info inline kplant-popup-guide"><p><strong>휴진이면 먼저</strong> 왼쪽 메뉴 ';
		echo '' !== $hours ? '<a href="' . esc_url( $hours ) . '">진료시간</a>' : '진료시간';
		echo ' → 날짜별 예외에 넣으세요(오늘 진료 바·진료시간 표가 바뀝니다). 팝업은 그 사실을 <strong>알리는</strong> 창입니다 — 한국어 홈에만 뜹니다.</p></div>';
	}

	public static function fieldsBox( WP_Post $post ): void {
		$f     = self::stored( $post->ID );
		$start = '' !== $f['start'] ? $f['start'] : ( 'auto-draft' === $post->post_status ? self::today() : '' );
		wp_nonce_field( self::NONCE, self::NONCE_FIELD );
		?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="kplant-popup-text">글(필수)</label></th>
				<td>
					<textarea id="kplant-popup-text" name="kplant_popup_text" rows="5" class="large-text" maxlength="<?php echo (int) self::TEXT_MAX; ?>" aria-describedby="kplant-popup-text-help"><?php echo esc_textarea( $f['text'] ); ?></textarea>
					<p class="description" id="kplant-popup-text-help">그림이 있으면 <strong>그림 속 글자를 그대로</strong> 씁니다(화면을 못 보는 분·검색용 대체 글). 그림이 없으면 이 글이 창에 보입니다. <?php echo (int) self::TEXT_MAX; ?>자 이내.</p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="kplant-popup-link">누르면 갈 주소(선택)</label></th>
				<td>
					<input type="text" id="kplant-popup-link" name="kplant_popup_link" class="regular-text" value="<?php echo esc_attr( $f['link'] ); ?>" placeholder="/notices/" aria-describedby="kplant-popup-link-help" />
					<p class="description" id="kplant-popup-link-help">공지 글 주소 등. 비우면 그림을 눌렀을 때 그림을 크게 봅니다.</p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="kplant-popup-start">게시 시작일</label></th>
				<td><input type="date" id="kplant-popup-start" name="kplant_popup_start" value="<?php echo esc_attr( $start ); ?>" /></td>
			</tr>
			<tr>
				<th scope="row"><label for="kplant-popup-end">게시 끝일(필수)</label></th>
				<td>
					<input type="date" id="kplant-popup-end" name="kplant_popup_end" value="<?php echo esc_attr( $f['end'] ); ?>" aria-describedby="kplant-popup-end-help" />
					<p class="description" id="kplant-popup-end-help">이 날까지 보이고, 다음 날 0시(서울)부터 자동으로 안 보입니다.</p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="kplant-popup-order">보이는 순서</label></th>
				<td>
					<input type="number" id="kplant-popup-order" name="kplant_popup_order" min="0" max="<?php echo (int) self::ORDER_MAX; ?>" step="1" value="<?php echo (int) $post->menu_order; ?>" class="small-text" aria-describedby="kplant-popup-order-help" />
					<p class="description" id="kplant-popup-order-help">작은 수가 먼저. 한 번에 <?php echo (int) self::MAX_SHOWN; ?>개까지 보입니다(넓은 PC 화면은 나란히, 좁은 화면·휴대폰은 하나씩 차례로).</p>
				</td>
			</tr>
		</table>
		<?php
	}

	/** 저장 뒤 알림(고칠 점) — 주소의 코드는 고정 문구로만, 걸린 말은 금지 표현 식에 맞을 때만 보인다. */
	public static function notices(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || self::TYPE !== $screen->post_type || ! isset( $_GET['kplant_popup_problems'] ) || ! is_string( $_GET['kplant_popup_problems'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 표시 전용(고정 문구 선택).
			return;
		}
		$codes = array_intersect( explode( ',', sanitize_text_field( wp_unslash( $_GET['kplant_popup_problems'] ) ) ), array_keys( self::PROBLEMS ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! $codes ) {
			return;
		}
		$hit = isset( $_GET['kplant_popup_hit'] ) && is_string( $_GET['kplant_popup_hit'] ) ? (string) wp_unslash( $_GET['kplant_popup_hit'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$hit = mb_strlen( $hit, 'UTF-8' ) <= 20 && self::bannedHit( $hit ) === $hit ? $hit : '';
		echo '<div class="notice notice-error kplant-popup-problems"><p><strong>게시하지 않고 임시글로 저장했습니다.</strong> 아래를 고친 뒤 다시 [공개]를 누르세요.</p><ul>';
		foreach ( $codes as $code ) {
			$message = self::PROBLEMS[ $code ];
			if ( 'banned' === $code ) {
				$message .= '' !== $hit ? '("' . $hit . '") — 다른 말로 바꿔 주세요.' : ' — 다른 말로 바꿔 주세요.';
			}
			echo '<li>' . esc_html( $message ) . '</li>';
		}
		echo '</ul></div>';
	}

	public static function updatedMessages( array $messages ): array {
		$messages[ self::TYPE ] = array(
			0  => '',
			1  => '팝업을 저장했습니다. 기간 안이면 한국어 홈에 바로 반영됩니다.',
			4  => '팝업을 저장했습니다.',
			6  => '팝업을 게시했습니다. 기간 안이면 한국어 홈에 바로 보입니다.',
			7  => '팝업을 저장했습니다.',
			8  => '팝업을 검토 대기로 저장했습니다.',
			9  => '팝업 게시를 예약했습니다.',
			10 => '팝업을 임시글로 저장했습니다(홈에 보이지 않습니다).',
		);
		return $messages;
	}

	/** 목록 칸 — 그림 · 보이는 기간 · 지금 · 순서. */
	public static function columns( array $columns ): array {
		return array(
			'cb'                 => $columns['cb'] ?? '<input type="checkbox" />',
			'title'              => '제목',
			'kplant_popup_image'  => '그림',
			'kplant_popup_period' => '보이는 기간',
			'kplant_popup_state'  => '지금',
			'kplant_popup_order'  => '순서',
		);
	}

	public static function column( string $column, int $post_id ): void {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return;
		}
		$f = self::stored( $post_id );
		switch ( $column ) {
			case 'kplant_popup_image':
				echo has_post_thumbnail( $post ) ? get_the_post_thumbnail( $post, array( 60, 60 ), array( 'alt' => '' ) ) : '—';
				break;
			case 'kplant_popup_period':
				echo esc_html( ( '' !== $f['start'] ? $f['start'] : '(바로)' ) . ' ~ ' . ( '' !== $f['end'] ? $f['end'] : '(끝일 없음)' ) );
				break;
			case 'kplant_popup_state':
				echo esc_html( self::state( $post, $f ) );
				break;
			case 'kplant_popup_order':
				echo (int) $post->menu_order;
				break;
		}
	}

	/** 목록 "지금" 칸 글자. */
	public static function state( WP_Post $post, array $f ): string {
		if ( 'publish' !== $post->post_status ) {
			return match ( $post->post_status ) {
				'trash'   => '휴지통',
				'future'  => '예약됨(안 보임 — 게시 날짜 뒤 기간을 따름)',
				'pending' => '검토 대기(안 보임)',
				'private' => '비공개(안 보임)',
				default   => '임시글(안 보임)',
			};
		}
		if ( array() !== self::problems( $post->post_title, $f )['codes'] ) {
			return '고칠 점 있음(안 보임)';
		}
		return match ( self::window( $f['start'], $f['end'], self::today() ) ) {
			'active'    => '홈에 보이는 중',
			'scheduled' => '시작 전',
			'ended'     => '끝남(안 보임)',
			default     => '날짜 확인 필요',
		};
	}

	// ── 공개 화면 ─────────────────────────────────────────

	/** 한국어 홈인가 — 사이트 첫 화면(is_front_page)만. 외국어 언어 홈(/en/·/vi/·/zh/ — 고정 페이지)은 첫 화면이 아니다. */
	public static function isKoreanHome(): bool {
		return ! is_admin() && is_front_page() && ! is_paged() && ! is_feed() && ! is_embed() && ! is_preview() && ! is_404();
	}

	/** @return WP_Post[] 이 요청에서 보일 팝업. */
	public static function shown(): array {
		if ( null !== self::$shown ) {
			return self::$shown;
		}
		if ( ! self::isKoreanHome() ) {
			return array();
		}
		$today       = self::today();
		self::$shown = self::active( self::candidates( $today ), $today );
		return self::$shown;
	}

	/**
	 * 기간 안일 수 있는 게시 팝업(끝일 ≥ 오늘, 시작일 없음 또는 ≤ 오늘 — 'YYYY-MM-DD' 글자 비교 = 날짜 순서). 끝난 팝업은 게시 상태로 계속 쌓이므로
	 * DB 에서 먼저 거른다(Neon P2 — 끝난 팝업 50개가 앞을 채워 지금 팝업이 잘리던 것). 최종 판정은 active().
	 *
	 * @return WP_Post[]
	 */
	public static function candidates( string $today ): array {
		return get_posts(
			array(
				'post_type'        => self::TYPE,
				'post_status'      => 'publish',
				'posts_per_page'   => 50,
				'orderby'          => array(
					'menu_order' => 'ASC',
					'date'       => 'DESC',
				),
				'meta_query'       => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- 팝업 수십 개 규모.
					'relation' => 'AND',
					array(
						'key'     => self::META_END,
						'value'   => $today,
						'compare' => '>=',
						'type'    => 'CHAR',
					),
					array(
						'relation' => 'OR',
						array(
							'key'     => self::META_START,
							'compare' => 'NOT EXISTS',
						),
						array(
							'key'     => self::META_START,
							'value'   => $today,
							'compare' => '<=',
							'type'    => 'CHAR',
						),
					),
				),
				'no_found_rows'    => true,
				'suppress_filters' => true,
			)
		);
	}

	public static function enqueue(): void {
		if ( array() === self::shown() ) {
			return;
		}
		$base = dirname( __DIR__ );
		$main = $base . '/kplant-core.php';
		wp_enqueue_style( 'kplant-popup', plugins_url( 'assets/popup.css', $main ), array(), (string) filemtime( $base . '/assets/popup.css' ) );
		wp_enqueue_script(
			'kplant-popup',
			plugins_url( 'assets/popup.js', $main ),
			array(),
			(string) filemtime( $base . '/assets/popup.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	public static function render(): void {
		$posts = self::shown();
		if ( array() === $posts ) {
			return;
		}
		echo self::markup( $posts, self::today() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup 이 이스케이프한다.
	}

	/** 창 묶음 HTML(hidden — popup.js 가 보인다). @param WP_Post[] $posts */
	public static function markup( array $posts, string $today ): string {
		$html = '<div class="kplant-popups" data-kplant-popups data-today="' . esc_attr( $today ) . '" hidden>';
		foreach ( $posts as $post ) {
			$html .= self::one( $post );
		}
		return $html . '</div>';
	}

	private static function one( WP_Post $post ): string {
		$f     = self::stored( $post->ID );
		$id    = 'kplant-popup-' . $post->ID;
		$title = trim( $post->post_title );
		$link  = '' === $f['link'] ? '' : ( '/' === $f['link'][0] ? home_url( $f['link'] ) : $f['link'] );
		$thumb = (int) get_post_thumbnail_id( $post );
		$body  = '';
		if ( $thumb > 0 && wp_attachment_is_image( $thumb ) ) {
			$img   = wp_get_attachment_image(
				$thumb,
				'large',
				false,
				array(
					'class'    => 'kplant-popup__img',
					'alt'      => $f['text'],
					'loading'  => 'lazy',
					'decoding' => 'async',
					'sizes'    => '(max-width: 639px) 90vw, 360px',
				)
			);
			$href  = '' !== $link ? $link : (string) wp_get_attachment_url( $thumb );
			$body .= '<a class="kplant-popup__media" href="' . esc_url( $href ) . '">' . $img . '</a>';
		} else {
			$body .= '<p class="kplant-popup__text">' . nl2br( esc_html( $f['text'] ), false ) . '</p>';
			if ( '' !== $link ) {
				$body .= '<p class="kplant-popup__more"><a href="' . esc_url( $link ) . '">자세히 보기</a></p>';
			}
		}
		return sprintf(
			'<section class="kplant-popup" id="%1$s" role="dialog" aria-modal="false" aria-labelledby="%1$s-title" tabindex="-1" data-kplant-popup="%2$d" data-start="%3$s" data-end="%4$s">'
			. '<h2 class="kplant-popup__title" id="%1$s-title">%5$s</h2>'
			. '<div class="kplant-popup__body">%6$s</div>'
			. '<div class="kplant-popup__actions">'
			. '<button type="button" class="kplant-popup__today" data-kplant-popup-today>오늘 하루 보지 않기</button>'
			. '<button type="button" class="kplant-popup__close" data-kplant-popup-close>닫기</button>'
			. '</div></section>',
			esc_attr( $id ),
			(int) $post->ID,
			esc_attr( $f['start'] ),
			esc_attr( $f['end'] ),
			esc_html( $title ),
			$body
		);
	}
}

<?php
/**
 * 게시·승인 서버 검사(설계서 §6A — 계획 Task 9A). 글·페이지가 공개(publish)로 저장되는 모든 길에서 돈다:
 * 편집기·빠른 편집·REST·원장의 수정안 승인(PublishPress Revisions 가 게시본을 wp_update_post 로 바꿀 때)·칼럼 자동 등록.
 *
 * 규칙(problems):
 *  ① 제목·본문(보이는 글자와 블록 속성 글자)·요약·SEO 제목·SEO 설명에 의료광고 금지 표현(AdRules) → "의료광고 금지 표현: …"
 *  ② 진료 상세(T2 — 본문에 패턴 kplant/clinic-detail 의 바깥 그룹 kplant-t2 가 있는 페이지)에서 "부작용과 주의사항" 구역이 없거나
 *     보이는 글자가 MIN_SIDE_EFFECT 자 미만이거나 "상담 시 안내"뿐 → "부작용 구역이 비었습니다"(의료법 56조 ②7호 — 중요 정보 누락)
 *  ③ 그 구역이 접히거나 숨겨져 있으면(details·hidden·display:none) → "부작용 구역을 숨길 수 없습니다"(시행령 23조 — 눈에 잘 띄지 않게 표시)
 *
 * 막는 방법:
 *  - REST: rest_pre_insert_{page,post} 에서 403 kplant_publish_blocked(problems 포함) — 저장 자체를 하지 않는다.
 *  - 그 밖(wp_insert_post_data, 맨 끝 우선순위): 새 글이면 상태를 draft 로, 이미 공개된 글이면 제목·본문·요약을 지금 공개본 그대로 되돌린다
 *    (공개 화면은 그대로). 사유는 글 메타 kplant_publish_blocked {at, problems} 에 남기고 편집 화면 알림으로 보여 준다.
 *  - SEO 메타(rank_math_title·rank_math_description): 금지 표현이 든 값은 저장하지 않는다(update/add_post_metadata 단락).
 *
 * 예약(future)도 공개와 같이 검사한다. 진료 상세는 본문 클래스 또는 메타 kplant_kind=clinic 으로 알아본다.
 * 범위: 고정 페이지·글(공지·칼럼). 팝업은 Popups 가 같은 AdRules 로 따로 검사한다. 로컬 시험용 스위치는 없다 — 관리자도 같은 검사를 받는다.
 */

namespace Kplant\Core;

use WP_Error;
use WP_Post;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

final class PublishGuard {
	public const META            = 'kplant_publish_blocked';
	public const TYPES           = array( 'page', 'post' );
	public const SEO_KEYS        = array( 'rank_math_title', 'rank_math_description' );
	public const HEADING         = '부작용과 주의사항';
	public const MIN_SIDE_EFFECT = 80;
	/** 공개와 같이 다루는 상태 — 예약(future)은 시간이 되면 검사 없이 공개되므로 같은 검사를 받는다. */
	public const LIVE_STATUSES   = array( 'publish', 'future' );
	/** 진료 상세 표시 메타 — 원고를 넣을 때 붙인다. 본문에서 클래스를 지워도 부작용 구역 검사를 피하지 못한다. */
	public const KIND_META       = 'kplant_kind';
	/** 화면·구조화 데이터로 나가는 글 메타 — 금지 표현이 든 값은 저장하지 않는다. */
	public const TEXT_META       = array( 'rank_math_title', 'rank_math_description', 'kplant_terms', 'kplant_physician' );

	/** 이번 요청에서 막은 글(ID → problems) — save_post 뒤 메타로 남긴다. @var array<int, list<string>> */
	private static array $blocked = array();
	/** 새 글이라 ID 가 없을 때 막은 사유(다음 save_post 에서 그 글에 붙인다). @var list<string>|null */
	private static ?array $pendingNew = null;

	public static function register(): void {
		add_filter( 'wp_insert_post_data', array( self::class, 'filterData' ), 9999, 2 );
		add_action( 'save_post', array( self::class, 'record' ), 9999, 2 );
		add_action( 'future_to_publish', array( self::class, 'recheckScheduled' ), 1 );
		foreach ( self::TYPES as $type ) {
			add_filter( "rest_pre_insert_{$type}", array( self::class, 'restPreInsert' ), 9999, 2 );
		}
		add_filter( 'update_post_metadata', array( self::class, 'guardSeoMeta' ), 10, 4 );
		add_filter( 'add_post_metadata', array( self::class, 'guardSeoMeta' ), 10, 4 );
		add_filter( 'update_post_metadata', array( self::class, 'guardKindMeta' ), 10, 4 );
		add_filter( 'delete_post_metadata', array( self::class, 'guardKindDelete' ), 10, 3 );
		add_action( 'admin_notices', array( self::class, 'notice' ) );
		add_action( 'init', array( self::class, 'registerMeta' ) );
	}

	public static function registerMeta(): void {
		register_post_meta(
			'page',
			self::KIND_META,
			array(
				'single'        => true,
				'type'          => 'string',
				'show_in_rest'  => true,
				'auth_callback' => static fn( $allowed, $key, $post_id ): bool => current_user_can( 'edit_post', (int) $post_id ),
			)
		);
		foreach ( self::TYPES as $type ) {
			register_post_meta(
				$type,
				self::META,
				array(
					'single'        => true,
					'type'          => 'object',
					'show_in_rest'  => array(
						'schema' => array(
							'type'       => 'object',
							'properties' => array(
								'at'       => array( 'type' => 'string' ),
								'problems' => array(
									'type'  => 'array',
									'items' => array( 'type' => 'string' ),
								),
							),
						),
					),
					'auth_callback' => '__return_false', // 서버만 쓴다.
				)
			);
		}
	}

	/**
	 * 공개해도 되는지 — 문제 목록(없으면 빈 배열).
	 *
	 * @param array{title?: string, content?: string, excerpt?: string, seo?: list<string>, clinic?: bool} $in content = 저장되는 블록 마크업.
	 * @return list<string>
	 */
	public static function problems( array $in ): array {
		$out     = array();
		$content = (string) ( $in['content'] ?? '' );
		$text    = trim( AdRules::plain( (string) ( $in['title'] ?? '' ) ) . "\n" . AdRules::plain( $content ) . "\n" . self::attrText( $content ) . "\n" . AdRules::plain( (string) ( $in['excerpt'] ?? '' ) ) . "\n" . implode( "\n", array_map( static fn( $v ): string => AdRules::plain( (string) $v ), (array) ( $in['seo'] ?? array() ) ) ) );
		$bad     = AdRules::matches( $text );
		if ( array() !== $bad ) {
			$out[] = '의료광고 금지 표현: ' . implode( ', ', array_slice( $bad, 0, 5 ) );
		}
		if ( ! empty( $in['clinic'] ) || self::isClinic( $content ) ) {
			$section = self::sideEffectSection( $content );
			if ( null === $section ) {
				$out[] = '부작용 구역이 비었습니다("' . self::HEADING . '" 구역이 없습니다)';
			} else {
				$plain = preg_replace( '/\s+/u', '', AdRules::plain( $section ) ) ?? '';
				$plain = str_replace( array( '상담시안내', '진찰뒤안내' ), '', $plain );
				if ( mb_strlen( $plain, 'UTF-8' ) < self::MIN_SIDE_EFFECT ) {
					$out[] = '부작용 구역이 비었습니다(' . self::MIN_SIDE_EFFECT . '자 이상 적어야 합니다)';
				}
				if ( 1 === preg_match( '/<details\b|\shidden(?:[\s=>]|$)|display\s*:\s*none|visibility\s*:\s*hidden|font-size\s*:\s*(?:0|[0-9](?:\.\d+)?px)|screen-reader-text|has-small-font-size/i', $section ) ) {
					$out[] = '부작용 구역을 숨길 수 없습니다(접기·숨김·작은 글씨 금지)';
				}
			}
		}
		return $out;
	}

	/**
	 * 블록 주석 속성(JSON)의 글자 — 서버가 그리는 블록(자주 묻는 질문 등)은 글자가 주석 안에만 있다.
	 */
	public static function attrText( string $content ): string {
		if ( ! preg_match_all( '/<!--\s*wp:[a-z0-9\/-]+\s+(\{.*?\})\s*\/?-->/s', $content, $m ) ) {
			return '';
		}
		$out = array();
		foreach ( $m[1] as $raw ) {
			$json = json_decode( $raw, true );
			if ( is_array( $json ) ) {
				array_walk_recursive(
					$json,
					static function ( $v ) use ( &$out ): void {
						// 한글이 든 값만 본다 — 너비 "100%" 같은 설정 값은 화면 글자가 아니다.
						if ( is_string( $v ) && 1 === preg_match( '/[가-힣]/u', $v ) ) {
							$out[] = AdRules::plain( $v );
						}
					}
				);
			}
		}
		return implode( "\n", $out );
	}

	/** 진료 상세로 표시된 글인가(메타). */
	public static function isClinicPost( int $post_id ): bool {
		return $post_id > 0 && 'clinic' === get_post_meta( $post_id, self::KIND_META, true );
	}

	/** 진료 상세(T2) 본문인가 — 패턴의 바깥 그룹 클래스. */
	public static function isClinic( string $content ): bool {
		return 1 === preg_match( '/class="[^"]*\bkplant-t2\b(?!_)[^"]*"/', $content );
	}

	/** "부작용과 주의사항" h2 다음부터 다음 h2 전까지의 마크업(없으면 null). */
	public static function sideEffectSection( string $content ): ?string {
		if ( 1 !== preg_match( '/<h2\b[^>]*>(?:\s|<[^>]+>)*' . preg_quote( self::HEADING, '/' ) . '(?:\s|<[^>]+>)*<\/h2>/u', $content, $m, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}
		$from = $m[0][1] + strlen( $m[0][0] );
		$rest = substr( $content, $from );
		$next = preg_match( '/<h2\b/', $rest, $n, PREG_OFFSET_CAPTURE ) ? $n[0][1] : strlen( $rest );
		// 구역을 감싼 조상 태그도 본다(구역을 통째로 숨기는 경우) — 제목 앞에서 아직 닫히지 않은 여는 태그들.
		return implode( '', self::openAncestors( substr( $content, 0, $m[0][1] ) ) ) . substr( $rest, 0, $next );
	}

	/** 글의 이 자리에서 아직 닫히지 않은 감싸개 여는 태그 목록(div·section·details 등). @return list<string> */
	public static function openAncestors( string $before ): array {
		$stack = array();
		if ( preg_match_all( '/<(\/?)(div|section|details|article|aside|figure|span|main)\b[^>]*>/i', $before, $tags, PREG_SET_ORDER ) ) {
			foreach ( $tags as $t ) {
				$name = strtolower( $t[2] );
				if ( '' === $t[1] ) {
					$stack[] = array( $name, $t[0] );
					continue;
				}
				for ( $i = count( $stack ) - 1; $i >= 0; $i-- ) {
					if ( $stack[ $i ][0] === $name ) {
						array_splice( $stack, $i, 1 );
						break;
					}
				}
			}
		}
		return array_column( $stack, 1 );
	}

	/**
	 * 예약 글이 시간이 되어 공개될 때(wp_publish_post — 저장 필터를 거치지 않는다) 한 번 더 검사한다.
	 * 예약한 뒤 규칙이 바뀌었거나 규칙 파일을 못 읽게 된 경우 공개하지 않고 초안으로 돌린다.
	 */
	public static function recheckScheduled( $post ): void {
		if ( ! $post instanceof WP_Post || ! in_array( $post->post_type, self::TYPES, true ) ) {
			return;
		}
		$problems = self::problems(
			array(
				'title'   => $post->post_title,
				'content' => $post->post_content,
				'excerpt' => $post->post_excerpt,
				'clinic'  => self::isClinicPost( (int) $post->ID ),
				'seo'     => self::seoValues( (int) $post->ID ),
			)
		);
		if ( array() === $problems ) {
			return;
		}
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'draft' ), array( 'ID' => $post->ID ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- 공개 전환 도중이라 저장 함수를 다시 부르지 않는다.
		clean_post_cache( $post->ID );
		self::$blocked[ (int) $post->ID ] = $problems; // 뒤따르는 save_post(record)가 사유를 지우지 않게.
		update_post_meta(
			(int) $post->ID,
			self::META,
			array(
				'at'       => wp_date( 'Y-m-d H:i:s' ),
				'problems' => $problems,
			)
		);
	}

	/** 지금 요청이 넣으려는 SEO 값(편집 화면 POST·REST 본문) + 저장된 값. @return list<string> */
	private static function seoValues( int $post_id, array $incoming = array() ): array {
		$out = array();
		foreach ( self::SEO_KEYS as $key ) {
			$out[] = isset( $incoming[ $key ] ) ? (string) $incoming[ $key ] : ( $post_id > 0 ? (string) get_post_meta( $post_id, $key, true ) : '' );
		}
		return $out;
	}

	/**
	 * wp_insert_post_data — 공개로 저장되려는 글을 검사한다.
	 *
	 * @param array<string, mixed> $data    슬래시가 붙은 저장 값.
	 * @param array<string, mixed> $postarr
	 * @return array<string, mixed>
	 */
	public static function filterData( $data, $postarr ) {
		if ( ! is_array( $data ) || ! in_array( $data['post_type'] ?? '', self::TYPES, true ) || ! in_array( $data['post_status'] ?? '', self::LIVE_STATUSES, true ) ) {
			return $data;
		}
		$id       = (int) ( $postarr['ID'] ?? 0 );
		$problems = self::problems(
			array(
				'title'   => wp_unslash( (string) ( $data['post_title'] ?? '' ) ),
				'content' => wp_unslash( (string) ( $data['post_content'] ?? '' ) ),
				'excerpt' => wp_unslash( (string) ( $data['post_excerpt'] ?? '' ) ),
				'clinic'  => self::isClinicPost( $id ) || 'clinic' === ( $postarr['meta_input'][ self::KIND_META ] ?? '' ),
				'seo'     => self::seoValues( $id ),
			)
		);
		if ( array() === $problems ) {
			if ( $id > 0 ) {
				unset( self::$blocked[ $id ] );
			}
			return $data;
		}
		$before = $id > 0 ? get_post( $id ) : null;
		if ( $before instanceof WP_Post && 'publish' === $before->post_status ) {
			// 이미 공개된 글: 공개본을 그대로 둔다(제목·본문·요약 되돌림).
			$data['post_title']   = wp_slash( $before->post_title );
			$data['post_content'] = wp_slash( $before->post_content );
			$data['post_excerpt'] = wp_slash( $before->post_excerpt );
			// 지금 공개본 자체가 규칙에 걸리면(규칙이 바뀐 뒤 등) 내리지는 않는다 — 원장 검토 점검에서 다룬다.
		} else {
			$data['post_status'] = $before instanceof WP_Post && ! in_array( $before->post_status, self::LIVE_STATUSES, true ) && 'auto-draft' !== $before->post_status ? $before->post_status : 'draft';
		}
		if ( $id > 0 ) {
			self::$blocked[ $id ] = $problems;
		} else {
			self::$pendingNew = $problems;
		}
		return $data;
	}

	/** save_post — 막은 사유를 메타로 남기거나(막았을 때) 지운다(통과했을 때). */
	public static function record( $post_id, $post ): void {
		$post_id = (int) $post_id;
		if ( ! $post instanceof WP_Post || ! in_array( $post->post_type, self::TYPES, true ) || wp_is_post_revision( $post_id ) ) {
			return;
		}
		if ( null !== self::$pendingNew && ! isset( self::$blocked[ $post_id ] ) ) {
			self::$blocked[ $post_id ] = self::$pendingNew;
			self::$pendingNew          = null;
		}
		if ( isset( self::$blocked[ $post_id ] ) ) {
			update_post_meta(
				$post_id,
				self::META,
				array(
					'at'       => wp_date( 'Y-m-d H:i:s' ),
					'problems' => self::$blocked[ $post_id ],
				)
			);
		} elseif ( 'publish' === $post->post_status ) {
			delete_post_meta( $post_id, self::META );
		}
	}

	/**
	 * REST 저장 전 — 공개로 저장하려는 요청이 규칙에 걸리면 403.
	 *
	 * @param \stdClass|WP_Error $prepared
	 * @return \stdClass|WP_Error
	 */
	public static function restPreInsert( $prepared, $request ) {
		if ( is_wp_error( $prepared ) || ! $request instanceof WP_REST_Request ) {
			return $prepared;
		}
		$id     = (int) ( $prepared->ID ?? 0 );
		$before = $id > 0 ? get_post( $id ) : null;
		$status = (string) ( $prepared->post_status ?? ( $before instanceof WP_Post ? $before->post_status : 'draft' ) );
		if ( ! in_array( $status, self::LIVE_STATUSES, true ) ) {
			return $prepared;
		}
		$meta     = (array) ( $request->get_param( 'meta' ) ?? array() );
		$problems = self::problems(
			array(
				'title'   => (string) ( $prepared->post_title ?? ( $before instanceof WP_Post ? $before->post_title : '' ) ),
				'content' => (string) ( $prepared->post_content ?? ( $before instanceof WP_Post ? $before->post_content : '' ) ),
				'excerpt' => (string) ( $prepared->post_excerpt ?? ( $before instanceof WP_Post ? $before->post_excerpt : '' ) ),
				'clinic'  => self::isClinicPost( $id ) || 'clinic' === ( $meta[ self::KIND_META ] ?? '' ),
				'seo'     => self::seoValues( $id, $meta ),
			)
		);
		if ( array() === $problems ) {
			return $prepared;
		}
		return new WP_Error(
			'kplant_publish_blocked',
			'게시할 수 없습니다 — ' . implode( ' / ', $problems ),
			array(
				'status'   => 403,
				'problems' => $problems,
			)
		);
	}

	/** 화면으로 나가는 메타(SEO 제목·설명, 용어 풀이, 의료진 정보)에 금지 표현이 든 값은 저장하지 않는다(null 이 아닌 값을 돌려주면 워드프레스가 저장을 건너뛴다). */
	public static function guardSeoMeta( $check, $object_id, $meta_key, $meta_value ) {
		if ( ! in_array( $meta_key, self::TEXT_META, true ) ) {
			return $check;
		}
		if ( ! in_array( get_post_type( (int) $object_id ), self::TYPES, true ) ) {
			return $check;
		}
		$parts = array();
		$value = is_string( $meta_value ) ? array( $meta_value ) : (array) maybe_unserialize( $meta_value );
		array_walk_recursive(
			$value,
			static function ( $v ) use ( &$parts ): void {
				if ( is_string( $v ) && '' !== $v ) {
					$parts[] = $v;
				}
			}
		);
		if ( array() === $parts ) {
			return $check;
		}
		return array() === AdRules::hits( AdRules::plain( implode( "\n", $parts ) ) ) ? $check : false;
	}

	/** 진료 상세 표시(kplant_kind = clinic)는 관리자만 바꾼다 — 표시를 바꿔 부작용 구역 검사를 피하지 못하게. */
	public static function guardKindMeta( $check, $object_id, $meta_key, $meta_value = null ) {
		if ( self::KIND_META !== $meta_key || ! self::isClinicPost( (int) $object_id ) ) {
			return $check;
		}
		if ( 'clinic' === $meta_value || self::mayChangeKind() ) {
			return $check;
		}
		return false;
	}

	/** 진료 상세 표시 지우기 — 값을 지정해 지워도(delete_post_meta( id, key, 'clinic' )) 관리자만. */
	public static function guardKindDelete( $check, $object_id, $meta_key ) {
		if ( self::KIND_META !== $meta_key || ! self::isClinicPost( (int) $object_id ) || self::mayChangeKind() ) {
			return $check;
		}
		return false;
	}

	private static function mayChangeKind(): bool {
		return current_user_can( 'manage_options' ) || ( defined( 'WP_CLI' ) && WP_CLI );
	}

	/** 편집 화면 알림 — 마지막으로 막힌 사유. */
	public static function notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'post' !== $screen->base || ! in_array( $screen->post_type, self::TYPES, true ) ) {
			return;
		}
		$id   = isset( $_GET['post'] ) ? (int) $_GET['post'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$meta = $id > 0 ? get_post_meta( $id, self::META, true ) : null;
		if ( ! is_array( $meta ) || empty( $meta['problems'] ) ) {
			return;
		}
		echo '<div class="notice notice-error" id="kplant-publish-blocked"><p><strong>게시하지 않았습니다</strong> (' . esc_html( (string) ( $meta['at'] ?? '' ) ) . ')</p><ul>';
		foreach ( (array) $meta['problems'] as $p ) {
			echo '<li>' . esc_html( (string) $p ) . '</li>';
		}
		echo '</ul><p>고친 뒤 다시 게시(승인)해 주세요.</p></div>';
	}
}

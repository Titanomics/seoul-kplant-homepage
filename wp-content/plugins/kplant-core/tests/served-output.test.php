<?php
/**
 * Task 6 수정 12 — 공개 판정 = 실제로 보낸 화면(Codex 재확인 8 C8-1 뒤 코디네이터 Ruling). `pnpm test:php`
 *
 * 원칙(대표 결정): 원장 검토 기록(배지·JSON-LD reviewedBy/lastReviewed)은 원장이 승인한 내용에만 붙는다. 직원 변경은 원장 승인 없이 공개되지 않는다.
 * 승인 지문 = 화면 결과(수정 10). 결과가 바뀌면 그 출력에서 검토 표시가 풀린다.
 *
 * 코디네이터 Ruling:
 *  1. 공개 판정 = 실제 출력: 원장 검토 기록이 있는 페이지의 공개 단일 화면(익명·로그인)은 출력 버퍼로 받아 본문·제목·출처 영역(표식)을 정규화해
 *     승인 때 저장한 지문과 비교 — 같으면 그대로, 다르면 그 응답에서 배지·reviewedBy·lastReviewed 를 지우고 해제 기록.
 *  2. 다른 문맥(REST content.rendered·피드·oEmbed·미리보기·발췌)은 검토 표시를 내지 않는다(배지 블록은 버퍼 판정에서만 채워지는 자리표시).
 *  3. 승인 지문은 승인 때 계산하되 실제 공개 화면과 같은 메인 질의·루프 문맥으로. 그래도 실제 출력과 다르면 배지 없음 + 점검 사유.
 *  5. 버퍼를 못 잡은 경우는 배지·reviewedBy 를 내지 않는다(닫힌 쪽).
 * 수정 13(Codex 재확인 9 C9-1 뒤 코디네이터 Ruling): 공개 응답 차이는 그 응답만 닫는다(저장된 검토 기록은 그대로 — 공개 차이 알림만, 페이지당 10분에 한 번
 * 비교-교체). 저장 기록을 지우는 것은 승인 계산(고정 문맥 — 익명·요청 인자·쿠키 없음)뿐: 편집 패널 REST·점검(그 자리에서)·저장·cron·수정안 반영.
 * 그래서 수정 12 시험 가운데 "그 출력이 기록 0·''" 단언은 "기록 그대로 + 알림"으로, 1058 은 "처음부터 검토 불가"로 바뀌었다(맨 아래 "수정 13" 묶음).
 *
 * 공개 화면은 kplant_t12_view() — 워드프레스 template-loader 와 같은 길(메인 질의 → 템플릿 → template_include → template-canvas.php)을 이 시험 요청
 * 안에서 그대로 밟는다. Rank Math 의 머리 출력은 wp 동작에서 만들어지는데 이 시험 요청(REST)에는 그 동작이 없어서, wp_head 에 Rank Math json_ld()
 * 와 같은 모양의 스크립트(우리 rank_math/json_ld 필터 함수를 거친 값)를 낸다. 실제 Rank Math 머리·사이트맵은 e2e(served-output.spec.ts)가 본다.
 *
 * schema.test.php·sealable.test.php·sealed-output.test.php(이름순으로 먼저 불러온다)의 도우미를 쓴다. 만든 글은 시험마다 지운다.
 */

use Kplant\Core\Fingerprint;
use Kplant\Core\PageMeta;
use Kplant\Core\ReviewAudit;
use Kplant\Core\Routes;
use Kplant\Core\Schema\Graph;
use Kplant\Core\Seal;
use Kplant\Core\Sources;

/** 공개 판정 클래스(수정 12) — 구현 전 코드에서도 시험이 행동 단언에서 실패하도록 이름으로만 부른다. */
const KPLANT_T12_LIVE = 'Kplant\\Core\\LiveSeal';

function kplant_t12_paragraph( string $text ): string {
	return '<!-- wp:paragraph --><p>' . esc_html( $text ) . '</p><!-- /wp:paragraph -->';
}

/** wp-includes/template-loader.php 와 같은 순서로 고른 템플릿(블록 테마 — 전역 템플릿 내용이 정해진다). 제품 코드에 기대지 않게 시험에 따로 둔다. */
function kplant_t12_template(): string {
	foreach (
		array(
			'is_embed'          => 'get_embed_template',
			'is_404'            => 'get_404_template',
			'is_front_page'     => 'get_front_page_template',
			'is_privacy_policy' => 'get_privacy_policy_template',
			'is_page'           => 'get_page_template',
			'is_singular'       => 'get_singular_template',
		) as $tag => $getter
	) {
		if ( call_user_func( $tag ) ) {
			$template = (string) call_user_func( $getter );
			if ( '' !== $template ) {
				return $template;
			}
		}
	}
	return (string) get_index_template();
}

/** wp_head — Rank Math json_ld()(includes/modules/schema/class-jsonld.php:134-165)와 같은 모양: rank_math/json_ld 의 우리 함수(9·11·100)를 거친 @graph. */
function kplant_t12_jsonld(): void {
	$post = get_queried_object();
	if ( ! $post instanceof WP_Post ) {
		return;
	}
	$link = get_permalink( $post );
	$data = Graph::filterJsonLd(
		Graph::dropCustomSchemas(
			Graph::seedPublisher(
				array(
					'WebPage' => array(
						'@type' => 'WebPage',
						'@id'   => $link . '#webpage',
						'url'   => $link,
						'name'  => get_the_title( $post ),
					),
				)
			)
		)
	);
	echo '<script type="application/ld+json" class="rank-math-schema">' . wp_json_encode( array( '@context' => 'https://schema.org', '@graph' => array_values( $data ) ), JSON_UNESCAPED_SLASHES ) . "</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 시험(Rank Math 와 같은 출력).
}

/**
 * 공개 단일 화면 한 번 = 실제로 보내는 응답. 메인 질의(page_id) → 템플릿 → template_include(공개 판정이 출력 버퍼를 건다) → template-canvas.php(본문 템플릿
 * → wp_head → 본문 → wp_footer) → 버퍼 끝(실제 요청의 shutdown wp_ob_end_flush_all 과 같은 순서로 직접) → 공개 판정 마무리(LiveSeal::commit — 실제
 * 요청에서는 shutdown 2). $login 빈 값 = 익명. $vars = 질의 변수 더함(preview 등).
 */
function kplant_t12_view( int $id, string $login = '', array $vars = array(), array $get = array(), string $uri = '' ): string {
	global $wp_query, $wp_the_query, $post, $_wp_current_template_id, $_wp_current_template_content;
	kplant_t11_next_request();
	$saved = array( $wp_query, $wp_the_query, $post ?? null, $_wp_current_template_id, $_wp_current_template_content );
	$user  = get_current_user_id();
	// 수정 13: 실제 요청처럼 요청 주소·쿼리 인자($_GET — KBoard 가 링크에 다시 넣는다). 빈 값이면 그 페이지 주소 경로(+ $get).
	$request = array( $_GET, $_REQUEST, $_SERVER['REQUEST_URI'] ?? null, $_SERVER['QUERY_STRING'] ?? null ); // phpcs:ignore WordPress.Security.NonceVerification -- 시험.
	$query_s = http_build_query( $get );
	list( $visit, $arrival ) = kplant_t14_visit( $get ); // 수정 14 A+: 가져온 쿼리 = $get · 플러그인 첫 호출이 요청마다 다시 넣는 키는 이어감.
	$_GET                    = $visit; // phpcs:ignore WordPress.Security.NonceVerification -- 시험.
	$_REQUEST                = $get;
	$_SERVER['REQUEST_URI']  = '' !== $uri ? $uri : (string) wp_parse_url( (string) get_permalink( $id ), PHP_URL_PATH ) . ( '' !== $query_s ? '?' . $query_s : '' );
	$_SERVER['QUERY_STRING'] = $query_s;
	wp_set_current_user( '' === $login ? 0 : (int) get_user_by( 'login', $login )->ID );
	$query = new WP_Query();
	// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- 시험: 공개 요청의 메인 질의(끝나면 되돌림).
	$wp_query     = $query;
	$wp_the_query = $query;
	// phpcs:enable
	$query->query( array( 'page_id' => $id ) + $vars );
	add_action( 'wp_head', 'kplant_t12_jsonld', 90 );
	$level = ob_get_level();
	ob_start();
	try {
		assert_same( array( true, $id ), array( is_singular( 'page' ), (int) get_queried_object_id() ), "공개 화면 — 페이지 $id" );
		$template = (string) apply_filters( 'template_include', kplant_t12_template() );
		( static function ( string $__template ): void {
			include $__template;
		} )( $template );
		while ( ob_get_level() > $level + 1 ) {
			ob_end_flush();
		}
		$html = (string) ob_get_clean();
		if ( class_exists( KPLANT_T12_LIVE ) ) {
			call_user_func( array( KPLANT_T12_LIVE, 'commit' ) );
		}
		return $html;
	} finally {
		while ( ob_get_level() > $level ) {
			ob_end_clean();
		}
		remove_action( 'wp_head', 'kplant_t12_jsonld', 90 );
		if ( class_exists( KPLANT_T12_LIVE ) ) {
			call_user_func( array( KPLANT_T12_LIVE, 'reset' ) );
		}
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 되돌림.
		list( $wp_query, $wp_the_query, $post, $_wp_current_template_id, $_wp_current_template_content ) = $saved;
		if ( $post instanceof WP_Post ) {
			setup_postdata( $post );
		}
		wp_set_current_user( $user );
		list( $_GET, $_REQUEST, $_SERVER['REQUEST_URI'], $_SERVER['QUERY_STRING'] ) = $request; // phpcs:ignore WordPress.Security.NonceVerification -- 되돌림.
		kplant_t14_arrival( $arrival );
	}
}

/** 응답의 검토 3표시 [배지 요소, JSON-LD reviewedBy, JSON-LD lastReviewed]. */
function kplant_t12_seen( string $html ): array {
	$by = false;
	$at = false;
	if ( preg_match_all( '~<script[^>]*type="application/ld\+json"[^>]*>(.*?)</script>~s', $html, $m ) ) {
		foreach ( $m[1] as $json ) {
			$by = $by || str_contains( $json, '"reviewedBy"' );
			$at = $at || str_contains( $json, '"lastReviewed"' );
		}
	}
	return array( (bool) preg_match( '~<p\b[^>]*\bclass="[^"]*\bkplant-review-badge\b~', $html ), $by, $at );
}

/** 공개 응답에 검토 3표시가 모두 있고(111 — 배지 요소는 본문의 배지 블록 수 $badges 만큼) 표식이 남지 않았다. */
function kplant_t12_assert_shown( string $html, string $label, int $badges = 1 ): void {
	assert_same( array( true, true, true ), kplant_t12_seen( $html ), "$label · 공개 응답 검토 3표시(배지·reviewedBy·lastReviewed)" );
	assert_same( $badges, (int) preg_match_all( '~<p\b[^>]*\bclass="[^"]*\bkplant-review-badge\b~', $html ), "$label · 배지 요소 수" );
	assert_same( false, str_contains( $html, '<!--kplant:' ) || str_contains( $html, '<!--/kplant:' ), "$label · 표식이 응답에 남지 않는다" );
}

/** 공개 응답에 검토 3표시가 하나도 없다(000) — 배지 글자도 없다. */
function kplant_t12_assert_hidden( string $html, string $label ): void {
	assert_same( array( false, false, false ), kplant_t12_seen( $html ), "$label · 공개 응답 검토 3표시 없음(000)" );
	assert_same( false, str_contains( wp_strip_all_tags( $html ), '의학적 검토:' ), "$label · 배지 글자 없음" );
	assert_same( true, str_contains( $html, 'application/ld+json' ), "$label · JSON-LD 자체는 있다(검토 필드만 없음)" );
}

/** 수정 13 공개 차이 알림 메타(보호 내부 — 구현 전 코드에서도 시험이 행동 단언에서 실패하도록 이름으로만). */
const KPLANT_T13_NOTE = '_kplant_live_note';

/** 공개 차이 알림 행 전부(DB 직접 — 객체 캐시 무관, 행 수·값). @return list<mixed> */
function kplant_t13_note_rows( int $id ): array {
	global $wpdb;
	return array_map( 'maybe_unserialize', $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id", $id, KPLANT_T13_NOTE ) ) );
}

/** 공개 차이 알림(쓴 것만 — 빈 자리 행·없음이면 null). @return array{t: int, at: string, parts: string[], url: string, n: int}|null */
function kplant_t13_note( int $id ): ?array {
	$rows = kplant_t13_note_rows( $id );
	$note = $rows[0] ?? null;
	return is_array( $note ) && (int) ( $note['t'] ?? 0 ) > 0 ? $note : null;
}

/** 공개 차이 알림 시각을 $seconds 만큼 앞으로(DB 직접 — 묶음 창이 지난 것처럼). */
function kplant_t13_age_note( int $id, int $seconds ): void {
	global $wpdb;
	$note      = kplant_t13_note( $id );
	$note['t'] = (int) $note['t'] - $seconds;
	$wpdb->update( $wpdb->postmeta, array( 'meta_value' => maybe_serialize( $note ) ), array( 'post_id' => $id, 'meta_key' => KPLANT_T13_NOTE ) );
	wp_cache_delete( $id, 'post_meta' );
}

/** 재승인 필요 목록에서 이 페이지 행. */
function kplant_t13_audit( int $id ): array {
	return array_values( array_filter( ReviewAudit::rows(), static fn( array $r ): bool => $id === $r['id'] ) );
}

/** 해제 기록(Fingerprint::LAPSE_KEY)의 바뀐 조각. */
function kplant_t12_lapse_parts( int $id ): array {
	$lapse = get_post_meta( $id, Fingerprint::LAPSE_KEY, true );
	return is_array( $lapse ) ? array_map( 'strval', (array) ( $lapse['parts'] ?? array() ) ) : array();
}

/** 직원(staff1)이 REST 로 공지 글을 게시(공지 분류). @return int 글 ID */
function kplant_t12_staff_notice( string $title ): int {
	$cat = get_category_by_slug( 'notices' );
	$r   = kplant_t6_rest_req_as( 'staff1', 'POST', '/wp/v2/posts', array( 'title' => $title, 'content' => kplant_t12_paragraph( 'T12 공지 본문' ), 'status' => 'publish', 'categories' => $cat ? array( (int) $cat->term_id ) : array() ) );
	assert_same( 201, $r->get_status(), '직원 공지 게시 ' . wp_json_encode( $r->get_data()['message'] ?? '' ) );
	return (int) $r->get_data()['id'];
}

/** 익명 REST GET. */
function kplant_t12_rest_anon( string $route, array $params = array() ): WP_REST_Response {
	$before = get_current_user_id();
	wp_set_current_user( 0 );
	try {
		$request = new WP_REST_Request( 'GET', $route );
		$request->set_query_params( $params );
		return rest_ensure_response( rest_do_request( $request ) );
	} finally {
		wp_set_current_user( $before );
	}
}

/** 본문에 $marker 가 든 글(지금 그리는 글)인가 — 시험 확장 필터가 자기 페이지에서만 움직이게. */
function kplant_t12_on( string $marker ): bool {
	$id = (int) get_the_ID();
	return $id > 0 && str_contains( (string) get_post_field( 'post_content', $id ), $marker );
}

// ── Ruling 1 — 공개 판정 = 실제 출력 ──────────────────────────────────────────────────

test(
	'수정 12 C8-1 — Codex native-sitemap3 과 같은 조건: 루프 안 the_content 필터(Rank Math HTML 사이트맵 show_on_page — is_page·is_main_query·in_the_loop, html-sitemap/class-sitemap.php:250-266)가 직원 공지 제목 목록을 승인 페이지 본문에 넣는다 → 원장 승인 → 공개 화면(익명·로그인) 111 → 직원이 자기 공지 제목만 바꿈 → 바로 다음 공개 화면 000 · (수정 13) 저장 기록 그대로·공개 차이 알림 out:body → 직원이 되돌리면 111 → 다시 바꿈 000 → 편집 패널 REST(승인 계산)가 기록 0·"" · 해제 기록 out:body / 점검(새 계산)도 실제 화면과 같은 루프 문맥이라 out:body 다름을 찾는다',
	function () {
		$notice  = 0;
		$page    = 0;
		$sitemap = static function ( $content ) use ( &$notice ) {
			if ( $notice <= 0 || ! is_page() || ! is_main_query() || ! in_the_loop() || ! kplant_t12_on( 'T12_SITEMAP_PAGE' ) ) {
				return $content;
			}
			return $content . '<div class="t12-html-sitemap"><ul><li><a href="' . esc_url( get_permalink( $notice ) ) . '">' . esc_html( get_the_title( $notice ) ) . '</a></li></ul></div>';
		};
		add_filter( 'the_content', $sitemap );
		try {
			$notice = kplant_t12_staff_notice( 'T12_NOTICE_ORIGINAL' );
			$page   = kplant_t10_publish( kplant_t12_paragraph( '원장 확인 본문 T12_SITEMAP_PAGE' ) );
			assert_same( array( get_user_by( 'login', 'director1' )->ID, '2026-11-17' ), kplant_t11_raw_review( $page ), '원장 승인 — 검토 기록' );
			$v = kplant_t12_view( $page );
			assert_same( true, str_contains( $v, 'T12_NOTICE_ORIGINAL' ), '재현 조건 — 공개 본문에 직원 공지 제목 목록(루프 안 필터)' );
			kplant_t12_assert_shown( $v, '승인 직후 익명' );
			kplant_t12_assert_shown( kplant_t12_view( $page, 'staff1' ), '승인 직후 로그인(직원)' );

			$title = static function ( string $t ) use ( &$notice ): void {
				$u = kplant_t6_rest_req_as( 'staff1', 'POST', "/wp/v2/posts/$notice", array( 'title' => $t ) );
				assert_same( 200, $u->get_status(), "직원 — 자기 공지 제목만 $t" );
			};
			$title( 'T12_NOTICE_CHANGED' );
			$v = kplant_t12_view( $page );
			assert_same( true, str_contains( $v, 'T12_NOTICE_CHANGED' ) && ! str_contains( $v, 'T12_NOTICE_ORIGINAL' ), '재현 조건 — 바뀐 공지 제목이 승인 페이지 본문에 나온다' );
			kplant_t12_assert_hidden( $v, '직원 공지 제목 변경 뒤 바로 다음 공개 화면' );
			// 수정 13 Ruling 1: 공개 응답은 그 응답만 닫는다 — 저장된 검토 기록은 그대로(해제는 승인 계산만), 공개 차이 알림만.
			$approved = array( get_user_by( 'login', 'director1' )->ID, '2026-11-17' );
			assert_same( $approved, kplant_t11_raw_review( $page ), '수정 13 — 공개 응답은 저장된 검토 기록을 바꾸지 않는다' );
			assert_same( array(), kplant_t12_lapse_parts( $page ), '수정 13 — 공개 응답은 해제 기록을 남기지 않는다' );
			assert_same( array( 'out:body' ), kplant_t13_note( $page )['parts'] ?? null, '수정 13 — 공개 차이 알림 out:body' );
			kplant_t12_assert_hidden( kplant_t12_view( $page, 'staff1' ), '그 뒤 로그인 화면' );
			$title( 'T12_NOTICE_ORIGINAL' );
			kplant_t12_assert_shown( kplant_t12_view( $page ), '수정 13 — 직원이 되돌리면(기록이 아직 3) 공개 111' );
			$title( 'T12_NOTICE_CHANGED' );
			kplant_t12_assert_hidden( kplant_t12_view( $page ), '다시 바꾼 뒤 공개' );
			assert_same( $approved, kplant_t11_raw_review( $page ), '편집 패널을 열기 전 — 기록 그대로' );
			// Ruling 2 ②: 승인 계산(편집 패널 REST — 고정 문맥 렌더)이 다르다고 보면 그때 해제.
			$edit = kplant_t6_rest_req_as( 'director1', 'GET', "/wp/v2/pages/$page", array( 'context' => 'edit' ) );
			assert_same( 0, (int) ( $edit->get_data()['kplant_review']['by'] ?? -1 ), '편집 패널 REST — 검토 값 0' );
			assert_same( array( 0, '' ), kplant_t11_raw_review( $page ), "편집 패널을 열면 기록 0·''" );
			assert_same( true, in_array( 'out:body', kplant_t12_lapse_parts( $page ), true ), '해제 기록 — out:body(실제 ' . implode( ',', kplant_t12_lapse_parts( $page ) ) . ')' );
			$fresh = Fingerprint::freshly( static fn(): array => Seal::diff( get_post( $page ) ) );
			assert_same( true, in_array( 'out:body', $fresh, true ), 'Ruling 3 — 승인 계산(새로)도 실제 화면과 같은 루프 문맥: out:body 다름(실제 ' . implode( ',', $fresh ) . ')' );
		} finally {
			remove_filter( 'the_content', $sitemap );
			kplant_t6_cleanup( $page, $notice );
		}
	}
);

test(
	'수정 12 C8-1 파생(Codex §3 1054·1056·1060) — 루프 안에서만 [kboard_latest] 를 덧붙이거나·목록 밖 서버 렌더 블록을 그리거나·루프 밖에서만 빈 값을 내는 필터: 승인 렌더가 실제 화면과 같은 메인 질의·루프 안이라 실행이 보인다 → 원장이 게시해도 처음부터 검토 불가(기록 0·"" · unresolved) → 공개 화면 000',
	function () {
		$kb      = array();
		$pages   = array();
		$code    = '';
		$filters = array();
		register_block_type(
			'kplant-t12/context',
			array(
				'api_version'     => 3,
				'render_callback' => static fn(): string => '<p>T12 루프 안 블록 출력</p>',
			)
		);
		try {
			$kb   = kplant_t11_kboard();
			$code = '[kboard_latest id="' . $kb['board'] . '" url="' . home_url( '/t12-board/' ) . '" rpp="5"]';
			$filters[] = array(
				'the_content',
				static fn( $html ) => in_the_loop() && kplant_t12_on( 'T12_LOOP_CODE' ) ? $html . $code : $html,
				9,
				1,
			);
			$filters[] = array(
				'the_content',
				static fn( $html ) => in_the_loop() && kplant_t12_on( 'T12_LOOP_BLOCK' ) ? $html . render_block( array( 'blockName' => 'kplant-t12/context', 'attrs' => array(), 'innerBlocks' => array(), 'innerHTML' => '', 'innerContent' => array() ) ) : $html,
				9,
				1,
			);
			$filters[] = array(
				'pre_do_shortcode_tag',
				static fn( $out, $tag ) => 'kboard_latest' === $tag && ! in_the_loop() && kplant_t12_on( 'T12_LOOP_EMPTY' ) ? '' : $out,
				5,
				2,
			);
			foreach ( $filters as $f ) {
				add_filter( $f[0], $f[1], $f[2], $f[3] );
			}
			$cases = array(
				'1054 루프 안 짧은 코드' => array( kplant_t12_paragraph( '원장 확인 본문 T12_LOOP_CODE' ), array(), 'shortcode:kboard_latest' ),
				'1056 루프 안 목록 밖 블록' => array( kplant_t12_paragraph( '원장 확인 본문 T12_LOOP_BLOCK' ), array(), 'block:kplant-t12/context' ),
				'1060 루프 밖이면 빈 값'  => array( kplant_t12_paragraph( '원장 확인 본문 T12_LOOP_EMPTY' ) . '<!-- wp:footnotes /-->', array( 'footnotes' => wp_json_encode( array( array( 'id' => 't12-le', 'content' => $code ) ) ) ), 'shortcode:kboard_latest' ),
			);
			foreach ( $cases as $label => list( $body, $meta, $reason ) ) {
				$pages[ $label ] = kplant_t10_publish( $body, $meta );
				assert_same( array(), Sources::of( get_post( $pages[ $label ] ) )['unresolved'], "$label · 재현 조건 — 원본 검사(Sources)는 모른다" );
				assert_same( array( 0, '' ), kplant_t11_raw_review( $pages[ $label ] ), "$label · 원장 게시 — 처음부터 검토 불가(실제 화면과 같은 루프 문맥의 승인 렌더가 실행을 본다)" );
				kplant_t11_assert_unsealable( $pages[ $label ], $reason, $label );
				kplant_t12_assert_hidden( kplant_t12_view( $pages[ $label ] ), "$label · 공개 화면" );
			}
		} finally {
			foreach ( $filters as $f ) {
				remove_filter( $f[0], $f[1], $f[2] );
			}
			unregister_block_type( 'kplant-t12/context' );
			kplant_t6_cleanup( ...array_values( $pages ) );
			kplant_t11_kboard_cleanup( $kb );
		}
	}
);

test(
	'수정 12 C8-1 파생(Codex §3 1058) — 로그인이면 빈 값·익명이면 [kboard_latest] 실행(각주 안): (수정 13) 승인 계산은 고정 문맥(익명·요청 인자 없음)이라 원장이 로그인해 게시해도 실행이 보인다 → 처음부터 검토 불가(기록 0·"" · shortcode:kboard_latest) → 로그인(원장)·익명 공개 화면 모두 000',
	function () {
		$kb    = array();
		$page  = 0;
		$empty = static fn( $out, $tag ) => 'kboard_latest' === $tag && is_user_logged_in() && kplant_t12_on( 'T12_LOGIN_EMPTY' ) ? '' : $out;
		add_filter( 'pre_do_shortcode_tag', $empty, 5, 2 );
		try {
			$kb   = kplant_t11_kboard();
			$code = '[kboard_latest id="' . $kb['board'] . '" url="' . home_url( '/t12-board/' ) . '" rpp="5"]';
			$page = kplant_t10_publish( kplant_t12_paragraph( '원장 확인 본문 T12_LOGIN_EMPTY' ) . '<!-- wp:footnotes /-->', array( 'footnotes' => wp_json_encode( array( array( 'id' => 't12-login', 'content' => $code ) ) ) ) );
			assert_same( array( 0, '' ), kplant_t11_raw_review( $page ), '수정 13 — 원장(로그인) 게시여도 승인 계산은 익명 문맥: 처음부터 검토 불가' );
			kplant_t11_assert_unsealable( $page, 'shortcode:kboard_latest', '1058 로그인이면 빈 값' );
			kplant_t12_assert_hidden( kplant_t12_view( $page, 'director1' ), '로그인(원장) 공개 화면' );
			$v = kplant_t12_view( $page );
			assert_same( true, str_contains( $v, 'T11_KBOARD_APPROVED' ), '재현 조건 — 익명 공개 화면에 직원 KBoard 글 제목' );
			kplant_t12_assert_hidden( $v, '익명 공개 화면' );
		} finally {
			remove_filter( 'pre_do_shortcode_tag', $empty, 5 );
			kplant_t6_cleanup( $page );
			kplant_t11_kboard_cleanup( $kb );
		}
	}
);

test(
	'수정 12 C8-1 파생(Codex §3 1064) — 감시 훅(pre_do_shortcode_tag)을 거치지 않고 KBoard 짧은 코드 함수를 직접 부르는 필터: 직원 KBoard 글 제목이 든 화면을 원장이 승인(로그인 공개 화면 111) → 직원 글 제목 변경(KBoard 테이블 직접 — 쓰기 훅·세대 그대로) → 바로 다음 공개 화면 000 · (수정 13) 저장 기록 그대로·알림 → 점검이 그 자리에서 해제(기록 0·"")',
	function () {
		global $wpdb;
		$kb     = array();
		$page   = 0;
		$direct = static function ( $html ) use ( &$kb ) {
			global $shortcode_tags;
			if ( array() === $kb || ! kplant_t12_on( 'T12_DIRECT_CALLBACK' ) || ! isset( $shortcode_tags['kboard_latest'] ) ) {
				return $html;
			}
			return $html . call_user_func( $shortcode_tags['kboard_latest'], array( 'id' => $kb['board'], 'url' => home_url( '/t12-board/' ), 'rpp' => 5 ) );
		};
		add_filter( 'the_content', $direct, 9 );
		try {
			$kb   = kplant_t11_kboard();
			$page = kplant_t10_publish( kplant_t12_paragraph( '원장 확인 본문 T12_DIRECT_CALLBACK' ) );
			assert_same( get_user_by( 'login', 'director1' )->ID, kplant_t11_raw_review( $page )[0], '재현 조건 — 감시 훅을 안 거쳐 승인 기록이 남는다' );
			$v = kplant_t12_view( $page, 'director1' );
			assert_same( true, str_contains( $v, 'T11_KBOARD_APPROVED' ), '재현 조건 — 승인 화면에 직원 KBoard 글 제목' );
			kplant_t12_assert_shown( $v, '승인 직후 로그인(원장) 공개 화면' );
			$gen  = kplant_t11_db_gen();
			$rows = kplant_t6_as( 'staff1', static fn() => $wpdb->update( $wpdb->prefix . 'kboard_board_content', array( 'title' => 'T12_KBOARD_STAFF_CHANGED' ), array( 'uid' => $kb['uid'] ) ) );
			assert_same( 1, $rows, '직원 글 제목 — KBoard 테이블 1행' );
			assert_same( $gen, kplant_t11_db_gen(), '재현 조건 — 세대 그대로' );
			$v = kplant_t12_view( $page );
			assert_same( true, str_contains( $v, 'T12_KBOARD_STAFF_CHANGED' ), '재현 조건 — 바뀐 직원 글 제목이 공개 화면에' );
			kplant_t12_assert_hidden( $v, '직원 글 제목 변경 뒤 바로 다음 공개 화면' );
			assert_same( array( get_user_by( 'login', 'director1' )->ID, '2026-11-17' ), kplant_t11_raw_review( $page ), '수정 13 — 공개 응답은 저장 기록을 바꾸지 않는다' );
			assert_same( array( 'out:body' ), kplant_t13_note( $page )['parts'] ?? null, '수정 13 — 공개 차이 알림 out:body' );
			// Ruling 2 ②: 점검(관리 화면·wp kplant review-check — 캐시 없이 고정 문맥 렌더)이 다르다고 보면 그 자리에서 해제.
			$rows = kplant_t13_audit( $page );
			assert_same( 'lapsed', $rows[0]['state'] ?? null, '점검 — 그 자리에서 해제됨' );
			assert_same( true, in_array( 'out:body', $rows[0]['parts'] ?? array(), true ), '점검 — 해제 조각 out:body' );
			assert_same( array( 0, '' ), kplant_t11_raw_review( $page ), "점검이 기록을 0·''" );
			kplant_t12_assert_hidden( kplant_t12_view( $page, 'director1' ), '점검 뒤 로그인(원장) 공개 화면' );
		} finally {
			remove_filter( 'the_content', $direct, 9 );
			kplant_t6_cleanup( $page );
			kplant_t11_kboard_cleanup( $kb );
		}
	}
);

// ── Ruling 2 — 다른 문맥은 닫힌 쪽 ───────────────────────────────────────────────────

test(
	'수정 12 Ruling 2 — 원장 승인 페이지라도 실제 화면 판정을 거치지 않는 출력(REST content.rendered 익명·로그인, 피드 본문, 발췌, 미리보기 화면)에는 검토 배지가 없고 미리보기 JSON-LD 에 reviewedBy·lastReviewed 가 없다 / 같은 때 공개 화면은 111',
	function () {
		$page = 0;
		try {
			$page = kplant_t10_publish( kplant_t12_paragraph( '원장 확인 본문 T12 다른 문맥' ) );
			kplant_t12_assert_shown( kplant_t12_view( $page ), '공개 화면(대조)' );
			$no_badge = static fn( string $html ): bool => ! str_contains( $html, 'kplant-review-badge' ) && ! str_contains( wp_strip_all_tags( $html ), '의학적 검토:' );
			$anon     = kplant_t12_rest_anon( "/wp/v2/pages/$page" );
			assert_same( 200, $anon->get_status(), 'REST 익명' );
			assert_same( true, str_contains( (string) $anon->get_data()['content']['rendered'], 'T12 다른 문맥' ), 'REST 익명 content.rendered — 본문은 있다' );
			assert_same( true, $no_badge( (string) $anon->get_data()['content']['rendered'] ), 'REST 익명 content.rendered — 검토 배지 없음' );
			$logged = kplant_t6_rest_req_as( 'director1', 'GET', "/wp/v2/pages/$page" );
			assert_same( true, $no_badge( (string) $logged->get_data()['content']['rendered'] ), 'REST 로그인(원장) content.rendered — 검토 배지 없음' );
			assert_same( true, $no_badge( (string) kplant_t6_on_screen( $page, static fn() => get_the_content_feed( 'rss2' ) ) ), '피드 본문 — 검토 배지 없음' );
			assert_same( true, $no_badge( (string) get_the_excerpt( $page ) ), '발췌 — 검토 배지 없음' );
			$preview = kplant_t12_view( $page, 'director1', array( 'preview' => 'true' ) );
			assert_same( true, str_contains( $preview, 'T12 다른 문맥' ), '미리보기 — 본문은 있다' );
			kplant_t12_assert_hidden( $preview, '미리보기 화면' );
			kplant_t12_assert_shown( kplant_t12_view( $page ), '그 뒤 공개 화면 그대로(다른 문맥이 기록을 내리지 않는다)' );
		} finally {
			kplant_t6_cleanup( $page );
		}
	}
);

// ── 과잉 차단 없음 ──────────────────────────────────────────────────────────────

test(
	'수정 12 과잉 차단 없음 — T2 본문(kplant_t2_markup, 로컬 시드 원문)·출처·대표 이미지·오늘 진료 바·진료시간 표가 있는 원장 승인 페이지: 익명·로그인(직원·원장·관리자) 공개 화면 모두 배지 1개·reviewedBy·lastReviewed, 표식 남지 않음 / 시각이 바뀌어도(오늘 진료 바 글자가 달라도) 그대로',
	function () {
		$att  = kplant_t7_image( 'staff1', kplant_t10_name( 't12feat' ), 400, 200 );
		$page = 0;
		try {
			assert_same( true, function_exists( 'kplant_t2_markup' ) && function_exists( 'kplant_dev_seed_t2' ), 'T2 마크업(테마)·로컬 시드 원문' );
			$t2     = kplant_t2_markup( kplant_dev_seed_t2() );
			$badges = 1 + substr_count( $t2, 'wp:kplant/review-badge' ); // kplant_t10_publish 가 맨 앞에 하나 + T2 답 상자 안.
			$page   = kplant_t10_publish(
				'<!-- wp:kplant/today-bar /--><!-- wp:kplant/hours-table /-->' . $t2,
				array( 'kplant_sources' => array( array( 'title' => "원장 확인 출처 '성조숙증' 안내", 'url' => 'https://www.kdca.go.kr/', 'accessed' => '2026-11-01' ) ) ),
				array( 'featured_media' => $att )
			);
			assert_same( get_user_by( 'login', 'director1' )->ID, kplant_t11_raw_review( $page )[0], '원장 승인 — 기록' );
			$fingerprints = 0; // Ruling 4 — 공개 응답은 따로 렌더한 지문(Fingerprint::extract — 그 안에서는 busy)을 쓰지 않는다.
			$count        = static function ( $html ) use ( &$fingerprints ) {
				$fingerprints += Fingerprint::busy() ? 1 : 0;
				return $html;
			};
			add_filter( 'the_content', $count );
			try {
				foreach ( array( '' => '익명', 'staff1' => '로그인 직원', 'director1' => '로그인 원장', 'admin' => '로그인 관리자' ) as $login => $label ) {
					$v = kplant_t6_with( kplant_t6_kst( '2026-11-18 09:00' ), null, static fn() => kplant_t12_view( $page, $login ) );
					assert_same( true, str_contains( $v, '원장 확인 출처' ), "$label · 출처 영역(템플릿)" );
					kplant_t12_assert_shown( $v, $label, $badges );
				}
			} finally {
				remove_filter( 'the_content', $count );
			}
			assert_same( 0, $fingerprints, 'Ruling 4 — 공개 응답 4번 동안 지문 렌더 0번(실제 출력으로만 판정)' );
			foreach ( array( '2026-11-22 13:30', '2026-12-25 20:00' ) as $when ) {
				kplant_t12_assert_shown( kplant_t6_with( kplant_t6_kst( $when ), null, static fn() => kplant_t12_view( $page ) ), "$when 익명", $badges );
			}
			assert_same( array( get_user_by( 'login', 'director1' )->ID, '2026-11-17' ), kplant_t11_raw_review( $page ), '공개 화면들이 기록을 내리지 않았다' );
		} finally {
			kplant_t6_cleanup( $page, $att );
		}
	}
);

// ── Ruling 5 — 버퍼 ────────────────────────────────────────────────────────────

test(
	'수정 12 Ruling 5 — 다른 코드가 렌더 중 우리 버퍼를 ob_flush 하거나 자기 버퍼를 열고 닫아도 판정 그대로(111, 응답 한 벌) / 우리 버퍼를 일찍 끝내면(ob_end_flush 하나 더 — wp_footer 전) 판정을 못 하므로 그 응답은 닫힌 쪽(배지·reviewedBy·lastReviewed 없음)',
	function () {
		$page    = 0;
		$ours    = static function (): bool {
			$status = ob_get_status();
			return str_contains( (string) ( $status['name'] ?? '' ), 'LiveSeal' );
		};
		$flush   = static function () use ( $ours ): void {
			if ( $ours() ) {
				ob_flush(); // 본문(자리표시 포함)이 이미 버퍼에 있을 때 — 판정 전에 내보내면 배지가 빠진다.
			}
		};
		$nest    = static fn() => ob_start( static fn( string $b ): string => $b );
		$unnest  = static fn() => ob_end_flush();
		$early   = static function ( $html ) use ( $ours ) {
			if ( kplant_t12_on( 'T12_BUFFER' ) && $ours() ) {
				ob_end_flush(); // 우리 버퍼를 끝낸다(잘못 짝지은 다른 코드).
			}
			return $html;
		};
		try {
			$page = kplant_t10_publish( kplant_t12_paragraph( '원장 확인 본문 T12_BUFFER' ) );
			add_action( 'wp_head', $flush, 5 );
			add_action( 'wp_head', $nest, 6 );
			add_action( 'wp_footer', $unnest, 1 );
			add_action( 'wp_footer', $flush, 2 );
			try {
				$v = kplant_t12_view( $page );
			} finally {
				remove_action( 'wp_head', $flush, 5 );
				remove_action( 'wp_head', $nest, 6 );
				remove_action( 'wp_footer', $unnest, 1 );
				remove_action( 'wp_footer', $flush, 2 );
			}
			assert_same( 1, substr_count( $v, '<!DOCTYPE html>' ), '응답 한 벌' );
			kplant_t12_assert_shown( $v, '중간 ob_flush·다른 버퍼 열고 닫음' );
			add_filter( 'the_content', $early, 999 );
			try {
				$v = kplant_t12_view( $page );
			} finally {
				remove_filter( 'the_content', $early, 999 );
			}
			assert_same( true, str_contains( $v, 'T12_BUFFER' ), '재현 조건 — 본문은 나간다' );
			kplant_t12_assert_hidden( $v, '우리 버퍼를 일찍 끝냄' );
		} finally {
			kplant_t6_cleanup( $page );
		}
	}
);

// ── Ruling 3 — 실제 화면과 승인 계산이 다르면 점검 사유 ───────────────────────────────────

test(
	'수정 12 Ruling 3 · 수정 13 Ruling 3 — 실제 공개 요청에서만 본문을 바꾸는 확장(template_include 이후에만 켜짐 — 승인 계산에는 없음): 공개 화면 000 · 저장 기록 그대로 · 점검 화면(ReviewAudit — 관리 화면·WP-CLI)에 "공개 응답이 승인과 다름(주소 …)"(조각 out:body, 요청 경로·쿼리) — 승인 계산은 같으니 점검도 기록을 바꾸지 않는다',
	function () {
		$page   = 0;
		$front  = static function ( $template ) {
			$GLOBALS['kplant_t12_front'] = true;
			return $template;
		};
		$extra  = static fn( $html ) => ! empty( $GLOBALS['kplant_t12_front'] ) && kplant_t12_on( 'T12_LIVE_ONLY' ) ? $html . '<p>T12 실제 공개 요청에서만 붙는 글자</p>' : $html;
		add_filter( 'template_include', $front, 5 );
		add_filter( 'the_content', $extra );
		try {
			$page = kplant_t10_publish( kplant_t12_paragraph( '원장 확인 본문 T12_LIVE_ONLY' ) );
			$path = (string) wp_parse_url( (string) get_permalink( $page ), PHP_URL_PATH );
			$v    = kplant_t12_view( $page, '', array(), array( 'utm_source' => 'naver_blog' ) );
			unset( $GLOBALS['kplant_t12_front'] );
			assert_same( true, str_contains( $v, 'T12 실제 공개 요청에서만' ), '재현 조건 — 실제 공개 화면에만 있는 글자' );
			kplant_t12_assert_hidden( $v, '실제 공개 화면' );
			$approved = array( get_user_by( 'login', 'director1' )->ID, '2026-11-17' );
			assert_same( $approved, kplant_t11_raw_review( $page ), '수정 13 — 저장 기록 그대로' );
			assert_same( array(), Fingerprint::freshly( static fn(): array => Seal::diff( get_post( $page ) ) ), '재현 조건 — 승인 계산(새로)은 승인 지문과 같다' );
			$rows = kplant_t13_audit( $page );
			assert_same( 1, count( $rows ), '점검 화면 목록에 있다' );
			assert_same( 'live', $rows[0]['state'], '점검 화면 — 공개 응답이 승인과 다름' );
			assert_same( array( 'out:body' ), $rows[0]['parts'], '점검 화면 — 다른 조각 out:body' );
			assert_same( "$path?utm_source=naver_blog", $rows[0]['url'] ?? null, '점검 화면 — 요청 경로와 쿼리' );
			assert_same( $approved, kplant_t11_raw_review( $page ), '점검 뒤도 기록 그대로(승인 계산은 같다)' );
			$user = get_current_user_id();
			wp_set_current_user( (int) get_user_by( 'login', 'admin' )->ID );
			ob_start();
			try {
				ReviewAudit::screen();
			} finally {
				$screen = (string) ob_get_clean();
				wp_set_current_user( $user );
			}
			assert_same( true, str_contains( wp_strip_all_tags( $screen ), "공개 응답이 승인과 다름(주소 $path?utm_source=naver_blog)" ), '관리 화면 문구 — 공개 응답이 승인과 다름(주소 …)' );
			assert_same( $approved, kplant_t11_raw_review( $page ), '관리 화면 뒤도 기록 그대로' );
		} finally {
			unset( $GLOBALS['kplant_t12_front'] );
			remove_filter( 'template_include', $front, 5 );
			remove_filter( 'the_content', $extra );
			kplant_t6_cleanup( $page );
		}
	}
);

// ── 영역만 본다 · 공개 응답의 렌더 감시 ────────────────────────────────────────────────

test(
	'수정 12 영역만 — 검토 범위 밖 템플릿(예약·전화 띠 kplant/cta — 머리·바닥글과 같은 자리, 수정 8 결정 4)이 첨부를 그리고 짧은 코드를 실행해도 승인 계산·공개 판정은 영역(본문·제목·출처)만 본다: 원장 승인 기록·공개 111 그대로, 그 첨부는 관찰 목록에 없다',
	function () {
		$att  = kplant_t7_image( 'staff1', kplant_t10_name( 't12tpl' ) );
		$page = 0;
		add_shortcode( 't12_tpl', static fn(): string => '<span>T12 템플릿 짧은 코드</span>' );
		$tpl = static fn( $html ) => kplant_t12_on( 'T12_TEMPLATE_OUT' ) ? $html . wp_get_attachment_image( $att, 'full' ) . do_shortcode( '[t12_tpl]' ) : $html;
		add_filter( 'render_block_kplant/cta', $tpl );
		try {
			$page = kplant_t10_publish( kplant_t12_paragraph( '원장 확인 본문 T12_TEMPLATE_OUT' ) );
			assert_same( get_user_by( 'login', 'director1' )->ID, kplant_t11_raw_review( $page )[0], '원장 승인 기록 — 영역 밖 짧은 코드는 검토 불가 사유가 아니다' );
			assert_same( array(), Seal::unresolved( get_post( $page ) ), '검토 불가 사유 없음' );
			assert_same( false, Fingerprint::observes( $page, 'attachment', $att ), '영역 밖 템플릿이 그린 첨부는 관찰 목록(직원 403 대상)에 없다' );
			$v = kplant_t12_view( $page );
			assert_same( true, str_contains( $v, 'T12 템플릿 짧은 코드' ) && str_contains( $v, (string) wp_basename( (string) wp_get_attachment_url( $att ) ) ), '재현 조건 — 공개 화면 템플릿에 첨부·짧은 코드 출력' );
			kplant_t12_assert_shown( $v, '공개 화면' );
		} finally {
			remove_filter( 'render_block_kplant/cta', $tpl );
			remove_shortcode( 't12_tpl' );
			kplant_t6_cleanup( $page, $att );
		}
	}
);

test(
	'수정 12 공개 응답의 렌더 감시 — 승인 계산에서는 다른 필터가 빈 값으로 막던 짧은 코드가 실제 공개 응답(template_include 이후)에서는 실행되면, 보이는 결과가 같아도(출력이 script 뿐 — 정규화 밖) 그 응답은 닫힌 쪽(000) · (수정 13) 저장 기록 그대로 · 공개 차이 알림 unresolved',
	function () {
		$page  = 0;
		add_shortcode( 't12_quiet', static fn(): string => '' );
		$front = static function ( $template ) {
			$GLOBALS['kplant_t12_front'] = true;
			return $template;
		};
		// 수정 13: 승인 계산은 고정 문맥(익명)이라 로그인 분기로는 이 조건을 못 만든다 — 실제 공개 요청에서만(template_include 이후) 실행되게.
		$quiet = static fn( $out, $tag ) => 't12_quiet' === $tag && kplant_t12_on( 'T12_QUIET' ) ? ( empty( $GLOBALS['kplant_t12_front'] ) ? '' : '<script>/* t12 */</script>' ) : $out;
		add_filter( 'template_include', $front, 5 );
		add_filter( 'pre_do_shortcode_tag', $quiet, 5, 2 );
		try {
			$page = kplant_t10_publish( kplant_t12_paragraph( '원장 확인 본문 T12_QUIET' ) . '<!-- wp:footnotes /-->', array( 'footnotes' => wp_json_encode( array( array( 'id' => 't12-q', 'content' => '각주 [t12_quiet]' ) ) ) ) );
			assert_same( get_user_by( 'login', 'director1' )->ID, kplant_t11_raw_review( $page )[0], '재현 조건 — 승인 렌더에서는 빈 값(실행 아님)이라 기록이 남는다' );
			$v = kplant_t12_view( $page );
			unset( $GLOBALS['kplant_t12_front'] );
			assert_same( true, str_contains( $v, '/* t12 */' ), '재현 조건 — 공개 응답에서는 짧은 코드가 실행됐다' );
			kplant_t12_assert_hidden( $v, '익명 공개 응답' );
			assert_same( array( get_user_by( 'login', 'director1' )->ID, '2026-11-17' ), kplant_t11_raw_review( $page ), '수정 13 — 저장 기록 그대로' );
			assert_same( array( 'unresolved' ), kplant_t13_note( $page )['parts'] ?? null, '공개 차이 알림 unresolved(보이는 결과는 같다)' );
		} finally {
			unset( $GLOBALS['kplant_t12_front'] );
			remove_filter( 'template_include', $front, 5 );
			remove_filter( 'pre_do_shortcode_tag', $quiet, 5 );
			remove_shortcode( 't12_quiet' );
			kplant_t6_cleanup( $page );
		}
	}
);

test(
	'수정 12 Ruling 4 — 공개 판정은 지문 캐시를 쓰지 않는다: 원장 승인 뒤 저장된 지문 캐시 행의 조각 값을 다른 값으로 바꿔도(세대·입력 값·시각 그대로 — 캐시 맞음) 공개 응답은 실제로 보낸 출력으로 판정해 111 · 기록 그대로 / 같은 캐시를 쓰는 승인 계산(Seal::valid)은 다르다고 본다(재현 조건)',
	function () {
		$page = 0;
		try {
			$page = kplant_t10_publish( kplant_t12_paragraph( '원장 확인 본문 T12 캐시' ) );
			kplant_t11_next_request();
			Fingerprint::of( get_post( $page ) ); // 지문 캐시 행을 지금 세대로.
			$cache = get_post_meta( $page, Fingerprint::CACHE_KEY, true );
			assert_same( true, is_array( $cache ) && is_array( $cache['h'] ?? null ), '재현 조건 — 지문 캐시 행' );
			$cache['h'] = array_map( static fn( string $h ): string => strrev( $h ), $cache['h'] );
			update_metadata( 'post', $page, Fingerprint::CACHE_KEY, $cache );
			kplant_t11_next_request();
			assert_same( false, Seal::valid( get_post( $page ) ), '재현 조건 — 캐시를 쓰는 승인 계산은 다르다고 본다' );
			kplant_t11_next_request();
			kplant_t12_assert_shown( kplant_t12_view( $page ), '공개 응답 — 실제 출력으로 판정(캐시 무관)' );
			assert_same( array( get_user_by( 'login', 'director1' )->ID, '2026-11-17' ), kplant_t11_raw_review( $page ), '기록 그대로' );
		} finally {
			kplant_t6_cleanup( $page );
		}
	}
);
// ── 수정 13 — 공개 응답 차이는 그 응답만 닫는다(Codex 재확인 9 C9-1 뒤 코디네이터 Ruling) ──────────────────────────
// Ruling 1: 공개 응답이 승인 지문과 다르면 그 응답에서만 배지·reviewedBy·lastReviewed 를 지우고 저장된 검토 기록(lapse)은 쓰지 않는다.
// Ruling 2: 저장 기록을 지우는 것은 승인 계산(고정 문맥 — 익명·요청 인자·쿠키 없음·주소 = 그 페이지 경로)뿐(편집 패널 REST·저장·cron·수정안 반영·점검).
// Ruling 3: 공개 차이는 점검 화면 알림만(덮어쓰는 한 줄, 페이지당 10분에 한 번, 비교-교체). Ruling 4·5: 쪽 나눔 2쪽·추적 인자 = 그 응답만 000.

/** 실제 공개 요청에서만(template_include 이후) 본문에 글자를 붙이는 확장 — 승인 계산과 다른 공개 응답(재현 조건). @return callable[] [template_include, the_content] */
function kplant_t13_live_only( string $marker ): array {
	$front = static function ( $template ) {
		$GLOBALS['kplant_t13_front'] = true;
		return $template;
	};
	$extra = static fn( $html ) => ! empty( $GLOBALS['kplant_t13_front'] ) && kplant_t12_on( $marker ) ? $html . '<p>T13 실제 공개 요청에서만 붙는 글자</p>' : $html;
	add_filter( 'template_include', $front, 5 );
	add_filter( 'the_content', $extra );
	return array( $front, $extra );
}

function kplant_t13_live_only_off( array $f ): void {
	unset( $GLOBALS['kplant_t13_front'] );
	remove_filter( 'template_include', $f[0], 5 );
	remove_filter( 'the_content', $f[1] );
}

/** 공개 화면 한 번(kplant_t12_view) 뒤 공개 요청 표시를 끈다. */
function kplant_t13_view( int $id, string $login = '', array $vars = array(), array $get = array(), string $uri = '' ): string {
	try {
		return kplant_t12_view( $id, $login, $vars, $get, $uri );
	} finally {
		unset( $GLOBALS['kplant_t13_front'] );
	}
}

/** 요청 인자($_GET·$_REQUEST)를 $get 으로 두고 $fn 을 부른다(실제 HTTP 요청의 쿼리 — rest_do_request 는 $_GET 을 채우지 않는다). */
function kplant_t13_with_get( array $get, callable $fn ): mixed {
	$saved    = array( $_GET, $_REQUEST ); // phpcs:ignore WordPress.Security.NonceVerification -- 시험.
	list( $visit, $arrival ) = kplant_t14_visit( $get ); // 수정 14 A+: 가져온 쿼리 = $get · 플러그인 첫 호출이 요청마다 다시 넣는 키는 이어감.
	$_GET     = $visit; // phpcs:ignore WordPress.Security.NonceVerification -- 시험.
	$_REQUEST = $get;
	try {
		return $fn();
	} finally {
		list( $_GET, $_REQUEST ) = $saved; // phpcs:ignore WordPress.Security.NonceVerification -- 되돌림.
		kplant_t14_arrival( $arrival );
	}
}

/** 감시 훅을 거치지 않고 KBoard 최신 글 함수를 직접 부르는 the_content 필터(공급 KBUrl 이 $_GET 을 게시판 링크에 다시 넣는다 — Codex kboard-real9). */
function kplant_t13_kboard_direct( array &$kb, string $marker ): callable {
	$direct = static function ( $html ) use ( &$kb, $marker ) {
		global $shortcode_tags;
		if ( array() === $kb || ! kplant_t12_on( $marker ) || ! isset( $shortcode_tags['kboard_latest'] ) ) {
			return $html;
		}
		return $html . call_user_func( $shortcode_tags['kboard_latest'], array( 'id' => $kb['board'], 'url' => home_url( '/t13-board/' ), 'rpp' => 5 ) );
	};
	add_filter( 'the_content', $direct, 9 );
	return $direct;
}

/** kses_init_filters() 가 거는 필터(WP 7.1 wp-includes/kses.php) — 지금 걸려 있나. */
function kplant_t13_kses(): array {
	$out = array();
	foreach ( array( array( 'title_save_pre', 'wp_filter_kses', 10 ), array( 'pre_comment_content', 'wp_filter_post_kses', 10 ), array( 'pre_comment_content', 'wp_filter_kses', 10 ), array( 'content_save_pre', 'wp_filter_global_styles_post', 9 ), array( 'content_filtered_save_pre', 'wp_filter_global_styles_post', 9 ), array( 'content_save_pre', 'wp_filter_post_kses', 10 ), array( 'excerpt_save_pre', 'wp_filter_post_kses', 10 ), array( 'content_filtered_save_pre', 'wp_filter_post_kses', 10 ) ) as list( $hook, $fn, $priority ) ) {
		$out[ "$hook:$fn:$priority" ] = $priority === has_filter( $hook, $fn );
	}
	return $out;
}

function kplant_t13_set_kses( array $state ): void {
	foreach ( $state as $key => $on ) {
		list( $hook, $fn, $priority ) = explode( ':', $key );
		$now                          = (int) $priority === has_filter( $hook, $fn );
		if ( $on && ! $now ) {
			add_filter( $hook, $fn, (int) $priority );
		} elseif ( ! $on && $now ) {
			remove_filter( $hook, $fn, (int) $priority );
		}
	}
}

test(
	'수정 13 C9-1 A(Codex 쪽 나눔) — 원장 승인 페이지(<!--nextpage--> 두 쪽)의 2쪽(/{slug}/2/)을 익명 1회: 그 응답 000(승인 계산은 1쪽만 — 닫힌 쪽) · 저장 기록 3·날짜 그대로 · 해제 기록 없음 · 공개 차이 알림(out:body, /{slug}/2/) → 깨끗한 1쪽 익명·로그인 111',
	function () {
		$page = 0;
		try {
			$page     = kplant_t10_publish( kplant_t12_paragraph( '원장 확인 1쪽 T13_PAGED_ONE' ) . '<!--nextpage-->' . kplant_t12_paragraph( '원장 확인 2쪽 T13_PAGED_TWO' ) );
			$approved = array( get_user_by( 'login', 'director1' )->ID, '2026-11-17' );
			assert_same( $approved, kplant_t11_raw_review( $page ), '원장 승인' );
			$one = kplant_t12_view( $page );
			assert_same( array( true, false ), array( str_contains( $one, 'T13_PAGED_ONE' ), str_contains( $one, 'T13_PAGED_TWO' ) ), '재현 조건 — 1쪽 본문' );
			kplant_t12_assert_shown( $one, '1쪽' );
			$path = (string) wp_parse_url( (string) get_permalink( $page ), PHP_URL_PATH );
			$two  = kplant_t12_view( $page, '', array( 'page' => 2 ), array(), $path . '2/' );
			assert_same( array( false, true ), array( str_contains( $two, 'T13_PAGED_ONE' ), str_contains( $two, 'T13_PAGED_TWO' ) ), '재현 조건 — 2쪽 본문' );
			kplant_t12_assert_hidden( $two, '2쪽 익명 응답' );
			assert_same( $approved, kplant_t11_raw_review( $page ), '2쪽 응답 뒤 — 저장 기록 3·날짜 그대로' );
			assert_same( array(), kplant_t12_lapse_parts( $page ), '2쪽 응답 뒤 — 해제 기록 없음' );
			$note = kplant_t13_note( $page );
			assert_same( array( array( 'out:body' ), $path . '2/' ), array( $note['parts'] ?? null, $note['url'] ?? null ), '공개 차이 알림 — 조각·주소' );
			kplant_t12_assert_shown( kplant_t12_view( $page ), '그 뒤 깨끗한 1쪽 익명' );
			kplant_t12_assert_shown( kplant_t12_view( $page, 'staff1' ), '그 뒤 1쪽 로그인(직원)' );
		} finally {
			kplant_t6_cleanup( $page );
		}
	}
);

test(
	'수정 13 C9-1 B(Codex KBoard 임의 쿼리) — 승인 페이지 본문에 KBoard 최신 글(짧은 코드 함수 직접 — 공급 KBUrl 이 $_GET 을 게시판 링크에 다시 넣는다): 깨끗한 주소 익명 111 → ?utm_source=qa13 익명 1회: 그 응답 000(링크가 다름) · 저장 기록 그대로 · 알림(주소 …?utm_source=qa13) → 깨끗한 주소 111',
	function () {
		$kb     = array();
		$page   = 0;
		$direct = kplant_t13_kboard_direct( $kb, 'T13_KBOARD_QUERY' );
		try {
			$kb       = kplant_t11_kboard();
			$page     = kplant_t10_publish( kplant_t12_paragraph( '원장 확인 본문 T13_KBOARD_QUERY' ) );
			$approved = array( get_user_by( 'login', 'director1' )->ID, '2026-11-17' );
			assert_same( $approved, kplant_t11_raw_review( $page ), '재현 조건 — 감시 훅 밖이라 승인 기록이 남는다' );
			$clean = kplant_t12_view( $page );
			assert_same( true, str_contains( $clean, 'T11_KBOARD_APPROVED' ), '재현 조건 — 공개 화면에 KBoard 글 제목' );
			kplant_t12_assert_shown( $clean, '깨끗한 주소 익명' );
			$q = kplant_t12_view( $page, '', array(), array( 'utm_source' => 'qa13' ) );
			assert_same( true, str_contains( $q, 'utm_source=qa13' ), '재현 조건 — 게시판 링크에 요청 인자' );
			kplant_t12_assert_hidden( $q, '?utm_source=qa13 익명 응답' );
			assert_same( $approved, kplant_t11_raw_review( $page ), '그 뒤 — 저장 기록 그대로' );
			assert_same( array(), kplant_t12_lapse_parts( $page ), '그 뒤 — 해제 기록 없음' );
			$url = (string) ( kplant_t13_note( $page )['url'] ?? '' );
			assert_same( true, str_ends_with( $url, '/?utm_source=qa13' ), "알림 주소 — 요청 경로와 쿼리($url)" );
			kplant_t12_assert_shown( kplant_t12_view( $page ), '그 뒤 깨끗한 주소 익명' );
			kplant_t12_assert_shown( kplant_t12_view( $page, 'director1' ), '그 뒤 깨끗한 주소 로그인(원장)' );
		} finally {
			remove_filter( 'the_content', $direct, 9 );
			kplant_t6_cleanup( $page );
			kplant_t11_kboard_cleanup( $kb );
		}
	}
);

test(
	'수정 13 Ruling 3 묶음 쓰기 — 공개 차이 알림은 페이지당 10분에 한 번(창 안에서는 조각·주소가 달라도 건너뜀) · 비교-교체(읽은 값과 DB 가 다르면 — 같은 순간 다른 요청이 먼저 씀 — 덮어쓰지 않는다): 승인 직후 첫 쓰기 경쟁 → 먼저 쓴 값 하나만 / 창 안 10번(다른 주소) → 쓰기 0 / 창이 지나면 1회(n+1) / 창 지난 뒤 경쟁 → 먼저 쓴 값 · 검토 기록·지문 캐시·세대 그대로',
	function () {
		$page      = 0;
		$live      = kplant_t13_live_only( 'T13_BATCH' );
		$race      = null; // 쓰기 바로 전(메타 쓰기 동작)에 다른 요청의 쓰기를 끼워 넣는다.
		$fire      = static function ( int $object_id, string $meta_key ) use ( &$race ): void {
			if ( KPLANT_T13_NOTE === $meta_key && null !== $race ) {
				$r    = $race;
				$race = null;
				$r( $object_id );
			}
		};
		$on_update = static fn( $meta_id, $object_id, $meta_key ) => $fire( (int) $object_id, (string) $meta_key );
		$on_add    = static fn( $object_id, $meta_key ) => $fire( (int) $object_id, (string) $meta_key );
		$other     = static function ( array $value ): callable {
			return static function ( int $id ) use ( $value ): void {
				global $wpdb;
				$row = $wpdb->get_var( $wpdb->prepare( "SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s", $id, KPLANT_T13_NOTE ) );
				if ( null === $row ) {
					$wpdb->insert( $wpdb->postmeta, array( 'post_id' => $id, 'meta_key' => KPLANT_T13_NOTE, 'meta_value' => maybe_serialize( $value ) ) ); // phpcs:ignore WordPress.DB.SlowDBQuery -- 시험: 다른 요청의 쓰기.
				} else {
					$wpdb->update( $wpdb->postmeta, array( 'meta_value' => maybe_serialize( $value ) ), array( 'meta_id' => (int) $row ) );
				}
			};
		};
		add_action( 'update_post_meta', $on_update, 10, 3 );
		add_action( 'add_post_meta', $on_add, 10, 2 );
		try {
			$page     = kplant_t10_publish( kplant_t12_paragraph( '원장 확인 본문 T13_BATCH' ) );
			$approved = array( get_user_by( 'login', 'director1' )->ID, '2026-11-17' );
			Fingerprint::of( get_post( $page ) );
			$cache = get_post_meta( $page, Fingerprint::CACHE_KEY, true );
			$gen   = kplant_t11_db_gen();
			// 1) 승인 직후 첫 쓰기 경쟁: 이 요청이 알림을 쓰려는 바로 그때 다른 요청이 먼저 썼다.
			$first = array( 't' => time(), 'at' => 'T13 다른 요청 1', 'parts' => array( 'out:body' ), 'url' => '/t13-other-1/', 'n' => 1 );
			$race  = $other( $first );
			kplant_t12_assert_hidden( kplant_t13_view( $page, '', array(), array( 'race' => '1' ) ), '첫 다른 응답' );
			assert_same( null, $race, '재현 조건 — 이 요청이 알림 쓰기를 시도했다(끼워 넣기 실행)' );
			assert_same( array( $first ), kplant_t13_note_rows( $page ), '첫 쓰기 경쟁 — 먼저 쓴 값 하나만(덮어쓰기·두 번째 행 없음)' );
			// 2) 창 안: 10번(주소가 다 다름) — 쓰기 0.
			for ( $i = 0; $i < 10; $i++ ) {
				kplant_t12_assert_hidden( kplant_t13_view( $page, '', array(), array( 'burst' => (string) $i ) ), "창 안 응답 $i" );
			}
			assert_same( array( $first ), kplant_t13_note_rows( $page ), '창 안 10번 — 쓰기 0(조각·주소가 달라도)' );
			// 3) 창이 지남 → 1회.
			kplant_t13_age_note( $page, 11 * MINUTE_IN_SECONDS );
			kplant_t13_view( $page, '', array(), array( 'after' => '1' ) );
			$rows = kplant_t13_note_rows( $page );
			assert_same( 1, count( $rows ), '창이 지난 뒤 — 행 하나' );
			assert_same( array( 2, array( 'out:body' ), true, true ), array( $rows[0]['n'] ?? null, $rows[0]['parts'] ?? null, str_ends_with( (string) ( $rows[0]['url'] ?? '' ), '/?after=1' ), abs( time() - (int) ( $rows[0]['t'] ?? 0 ) ) < 120 ), '창이 지난 뒤 — 1회 쓰기(n 1→2·새 주소·지금 시각) ' . wp_json_encode( $rows[0] ) );
			kplant_t13_view( $page, '', array(), array( 'after' => '2' ) );
			assert_same( $rows, kplant_t13_note_rows( $page ), '바로 다음 — 다시 창 안(쓰기 0)' );
			// 4) 창 지난 뒤 경쟁: 다른 요청이 먼저 새 값을 썼다.
			kplant_t13_age_note( $page, 11 * MINUTE_IN_SECONDS );
			$second = array( 't' => time(), 'at' => 'T13 다른 요청 2', 'parts' => array( 'out:title' ), 'url' => '/t13-other-2/', 'n' => 3 );
			$race   = $other( $second );
			kplant_t13_view( $page, '', array(), array( 'race' => '2' ) );
			assert_same( null, $race, '재현 조건 — 이 요청이 알림 쓰기를 시도했다' );
			assert_same( array( $second ), kplant_t13_note_rows( $page ), '창 지난 뒤 경쟁 — 먼저 쓴 값 그대로' );
			// 검토 기록·지문 캐시·세대는 건드리지 않는다.
			assert_same( $approved, kplant_t11_raw_review( $page ), '검토 기록 그대로' );
			assert_same( $gen, kplant_t11_db_gen(), '세대 그대로(알림은 출력에 안 나오는 메타)' );
			wp_cache_delete( $page, 'post_meta' );
			assert_same( $cache, get_post_meta( $page, Fingerprint::CACHE_KEY, true ), '지문 캐시 행 그대로' );
		} finally {
			remove_action( 'update_post_meta', $on_update, 10 );
			remove_action( 'add_post_meta', $on_add, 10 );
			kplant_t13_live_only_off( $live );
			kplant_t6_cleanup( $page );
		}
	}
);

test(
	'수정 13 Ruling 3 알림 내용 — {t: 시각, at: 최근 시각, parts: 다른 조각, url: 요청 경로 앞 120바이트 + 쿼리 앞 80바이트, n: 쓴 횟수}만 · 쿠키·로그인 사용자·IP·브라우저 정보 없음',
	function () {
		$page  = 0;
		$live  = kplant_t13_live_only( 'T13_SHAPE' );
		$saved = array( $_COOKIE, $_SERVER['REMOTE_ADDR'] ?? null, $_SERVER['HTTP_USER_AGENT'] ?? null );
		try {
			$page                               = kplant_t10_publish( kplant_t12_paragraph( '원장 확인 본문 T13_SHAPE' ) );
			$path                               = (string) wp_parse_url( (string) get_permalink( $page ), PHP_URL_PATH );
			$_COOKIE['wordpress_logged_in_t13'] = 'T13_COOKIE_SECRET';
			$_COOKIE['wp-postpass_t13']         = 'T13_POSTPASS_SECRET';
			$_SERVER['REMOTE_ADDR']             = '203.0.113.77';
			$_SERVER['HTTP_USER_AGENT']         = 'T13-USER-AGENT';
			$long_path                          = $path . str_repeat( 'p', 300 ) . '/';
			$query                              = 'utm_source=' . str_repeat( 'q', 300 ) . '&mail=T13_TAIL';
			kplant_t12_assert_hidden( kplant_t13_view( $page, 'staff1', array(), array(), "$long_path?$query" ), '긴 주소 로그인(직원) 응답' );
			$note = (array) kplant_t13_note( $page );
			$keys = array_keys( $note );
			sort( $keys );
			assert_same( array( 'at', 'n', 'parts', 't', 'url' ), $keys, '알림 칸 — t·at·parts·url·n 만' );
			assert_same( substr( $long_path, 0, 120 ) . '?' . substr( $query, 0, 80 ), $note['url'] ?? null, '주소 — 경로 앞 120바이트 + 쿼리 앞 80바이트' );
			$all = (string) wp_json_encode( $note );
			foreach ( array( 'T13_COOKIE_SECRET', 'T13_POSTPASS_SECRET', '203.0.113.77', 'T13-USER-AGENT', 'T13_TAIL', 'staff1' ) as $secret ) {
				assert_same( false, str_contains( $all, $secret ), "알림에 $secret 없음" );
			}
			assert_same( 1, (int) ( $note['n'] ?? 0 ), '쓴 횟수 1' );
			assert_same( 1, preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) ( $note['at'] ?? '' ) ), '최근 시각(KST 문자열)' );
		} finally {
			list( $_COOKIE, $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_USER_AGENT'] ) = $saved;
			kplant_t13_live_only_off( $live );
			kplant_t6_cleanup( $page );
		}
	}
);

test(
	'수정 13 Ruling 2 고정 문맥 — 승인 계산(Fingerprint::extract) 렌더 중에는 사용자 0·$_GET·$_POST·$_REQUEST·$_COOKIE 빈 값·REQUEST_URI = 그 페이지 주소 경로(쿼리 없음)·QUERY_STRING 빈 값 / 끝나면(렌더 중 예외여도) 현재 사용자(같은 객체·user_ID)·요청 값·전역 글·질의·kses 필터 상태(켬·뗌·일부만) 그대로',
	function () {
		$page   = 0;
		$seen   = array();
		$spy    = static function ( $html ) use ( &$seen ) {
			if ( Fingerprint::busy() && kplant_t12_on( 'T13_FIXED' ) ) {
				$seen[] = array( get_current_user_id(), is_user_logged_in(), $_GET, $_POST, $_REQUEST, $_COOKIE, $_SERVER['REQUEST_URI'] ?? null, $_SERVER['QUERY_STRING'] ?? null ); // phpcs:ignore WordPress.Security.NonceVerification -- 시험.
				if ( ! empty( $GLOBALS['kplant_t13_boom'] ) ) {
					throw new RuntimeException( 'T13 렌더 중 예외' );
				}
			}
			return $html;
		};
		$user0  = get_current_user_id();
		$kses0  = kplant_t13_kses();
		$saved0 = array( $_GET, $_POST, $_REQUEST, $_COOKIE, $_SERVER['REQUEST_URI'] ?? null, $_SERVER['QUERY_STRING'] ?? null ); // phpcs:ignore WordPress.Security.NonceVerification -- 시험.
		$arrival0 = kplant_t14_arrival();
		add_filter( 'the_content', $spy, 1 );
		try {
			$page  = kplant_t10_publish( kplant_t12_paragraph( '원장 확인 본문 T13_FIXED' ) );
			$extra = array();
			$all   = array_fill_keys( array_keys( $kses0 ), true );
			$none  = array_fill_keys( array_keys( $kses0 ), false );
			$some  = array_merge( $none, array( 'title_save_pre:wp_filter_kses:10' => true ) );
			$cases = array(
				'원장 · kses 켬'      => array( 'director1', $all ),
				'관리자 · kses 뗌'    => array( 'admin', $none ),
				'사용자 0 · kses 뗌'  => array( '', $none ),
				'직원 · kses 일부만' => array( 'staff1', $some ),
			);
			foreach ( array( false, true ) as $boom ) {
				foreach ( $cases as $name => list( $login, $kses ) ) {
					$label = ( $boom ? '예외 · ' : '' ) . $name;
					// 예외 경우는 경우마다 새 페이지(코어 core/post-content 의 재귀 방지 static $seen_ids 가 예외로 남아 같은 글을 다시 그리지 않는다 — 시험 요청 한 번 안).
					$id = $boom ? kplant_t10_publish( kplant_t12_paragraph( '원장 확인 본문 T13_FIXED ' . $name ) ) : $page;
					if ( $boom ) {
						$extra[] = $id;
					}
					$path = (string) wp_parse_url( (string) get_permalink( $id ), PHP_URL_PATH );
					wp_set_current_user( '' === $login ? 0 : (int) get_user_by( 'login', $login )->ID );
					kplant_t13_set_kses( $kses );
					$_GET                    = array( 'utm_source' => 'qa13', 'context' => 'edit' ); // phpcs:ignore WordPress.Security.NonceVerification -- 시험.
					$_POST                   = array( 'p' => 'T13_POST' );
					$_REQUEST                = $_GET + $_POST;
					$_COOKIE                 = array( 'wordpress_logged_in_t13' => 'x', 'wp-postpass_t13' => 'y' );
					$_SERVER['REQUEST_URI']  = "/wp-json/wp/v2/pages/$id?utm_source=qa13&context=edit";
					$_SERVER['QUERY_STRING'] = 'utm_source=qa13&context=edit';
					kplant_t14_arrive(); // 수정 14 A+: 들어오는 요청이 가져온 값(끈끈한 키 아님).
					$user                    = wp_get_current_user();
					$before                  = array( $_GET, $_POST, $_REQUEST, $_COOKIE, $_SERVER['REQUEST_URI'], $_SERVER['QUERY_STRING'] ); // phpcs:ignore WordPress.Security.NonceVerification -- 시험.
					$post                    = $GLOBALS['post'] ?? null;
					$query                   = $GLOBALS['wp_query'];
					$seen                    = array();
					$error                   = null;
					$GLOBALS['kplant_t13_boom'] = $boom;
					try {
						Fingerprint::freshly( static fn() => Fingerprint::extract( get_post( $id ) ) );
					} catch ( RuntimeException $e ) {
						$error = $e->getMessage();
					} finally {
						unset( $GLOBALS['kplant_t13_boom'] );
					}
					assert_same( $boom ? 'T13 렌더 중 예외' : null, $error, "$label · 예외 전달" );
					assert_same( array( 0, false, array(), array(), array(), array(), $path, '' ), $seen[0] ?? null, "$label · 렌더 중 고정 문맥" );
					assert_same( true, $user === wp_get_current_user(), "$label · 현재 사용자 같은 객체" );
					assert_same( (int) $user->ID, (int) ( $GLOBALS['user_ID'] ?? -1 ), "$label · 전역 user_ID" );
					assert_same( $before, array( $_GET, $_POST, $_REQUEST, $_COOKIE, $_SERVER['REQUEST_URI'], $_SERVER['QUERY_STRING'] ), "$label · 요청 값 그대로" ); // phpcs:ignore WordPress.Security.NonceVerification -- 시험.
					assert_same( $kses, kplant_t13_kses(), "$label · kses 필터 상태 그대로" );
					assert_same( true, $post === ( $GLOBALS['post'] ?? null ) && $query === $GLOBALS['wp_query'], "$label · 전역 글·질의 그대로" );
				}
			}
		} finally {
			remove_filter( 'the_content', $spy, 1 );
			wp_set_current_user( $user0 );
			kplant_t13_set_kses( $kses0 );
			list( $_GET, $_POST, $_REQUEST, $_COOKIE, $_SERVER['REQUEST_URI'], $_SERVER['QUERY_STRING'] ) = $saved0; // phpcs:ignore WordPress.Security.NonceVerification -- 되돌림.
			kplant_t14_arrival( $arrival0 );
			kplant_t6_cleanup( $page, ...( $extra ?? array() ) );
		}
	}
);

test(
	'수정 13 Ruling 2 고정 문맥 — C9-1 다른 문: KBoard 링크에 $_GET 이 들어가는 승인 페이지(짧은 코드 함수 직접)를 원장이 승인 → 지문 캐시가 빗나간 때(세대) 익명 REST GET /wp/v2/pages/{id}?utm_source=x · 익명 getHead 와 같은 길(REST·임의 인자 url= → JSON-LD 검토 값 PageMeta::get) · 원장 편집 패널 REST(?context=edit&_locale=user)가 승인 계산을 돌려도 기록 그대로 · 응답 검토 값 = 원장 / 그 뒤 공개 깨끗한 주소 111',
	function () {
		$kb     = array();
		$page   = 0;
		$direct = kplant_t13_kboard_direct( $kb, 'T13_KBOARD_DOORS' );
		try {
			$kb       = kplant_t11_kboard();
			$page     = kplant_t10_publish( kplant_t12_paragraph( '원장 확인 본문 T13_KBOARD_DOORS' ) );
			$director = get_user_by( 'login', 'director1' )->ID;
			$approved = array( $director, '2026-11-17' );
			assert_same( $approved, kplant_t11_raw_review( $page ), '원장 승인' );
			$link  = (string) get_permalink( $page );
			$doors = array(
				'익명 REST GET ?utm_source=x'                     => static fn() => kplant_t13_with_get( array( 'utm_source' => 'x' ), static fn() => kplant_t12_rest_anon( "/wp/v2/pages/$page", array( 'utm_source' => 'x' ) )->get_data()['meta']['kplant_reviewed_by'] ?? null ),
				'익명 getHead 와 같은 길(url=…?utm_source=x)'      => static fn() => kplant_t13_with_get(
					array( 'url' => "$link?utm_source=x" ),
					static function () use ( $page ) {
						$before = get_current_user_id();
						wp_set_current_user( 0 );
						try {
							return PageMeta::get( $page )['reviewedBy'];
						} finally {
							wp_set_current_user( $before );
						}
					}
				),
				'원장 편집 패널 REST ?context=edit&_locale=user' => static fn() => kplant_t13_with_get( array( 'context' => 'edit', '_locale' => 'user' ), static fn() => kplant_t6_rest_req_as( 'director1', 'GET', "/wp/v2/pages/$page", array( 'context' => 'edit', '_locale' => 'user' ) )->get_data()['kplant_review']['by'] ?? null ),
			);
			foreach ( $doors as $label => $door ) {
				Fingerprint::bump(); // 다른 글 저장처럼 — 지문 캐시 빗나감(승인 계산이 다시 렌더한다).
				kplant_t11_next_request();
				assert_same( $director, (int) $door(), "$label · 응답의 검토 값 = 원장" );
				assert_same( $approved, kplant_t11_raw_review( $page ), "$label · 저장 기록 그대로" );
			}
			kplant_t12_assert_shown( kplant_t12_view( $page ), '그 뒤 공개 깨끗한 주소 익명' );
		} finally {
			remove_filter( 'the_content', $direct, 9 );
			kplant_t6_cleanup( $page );
			kplant_t11_kboard_cleanup( $kb );
		}
	}
);

test(
	'수정 13 정규화 — 주소 쿼리 인자는 이름순 안정 정렬(KBoard 가 요청당 한 번 $_GET 에 빈 값을 써 넣어 KBUrl 링크의 인자 순서만 바뀐다 — 같은 주소): ① 순서만 다른 두 링크(a href·img src)는 같은 지문 ② 값이 바뀜(uid=29→30)·인자 추가·삭제·같은 이름 값의 순서 바뀜(a[]=1&a[]=2 ↔ 반대)은 다른 지문 · 같은 이름은 서로의 순서를 지킨다 · 경로·조각(#)·인코딩 그대로',
	function () {
		$a   = static fn( string $href ): string => Fingerprint::normalize( '<p>글</p><a href="' . esc_attr( $href ) . '">링크</a>' );
		$img = static fn( string $src ): string => Fingerprint::normalize( '<img src="' . esc_attr( $src ) . '" alt="그림">' );
		$same = array(
			array( home_url( '/b/?uid=29&mod=document' ), home_url( '/b/?mod=document&uid=29' ) ), // 수정 14: 정렬은 우리 사이트 주소만 — 서버 포트에 기대지 않게 home_url.
			array( '/b/?z=1&a[]=1&m=2&a[]=2#top', '/b/?a[]=1&m=2&a[]=2&z=1#top' ),
			array( '/b/?c=%EA%B0%80&b=2', '/b/?b=2&c=%EA%B0%80' ),
		);
		foreach ( $same as list( $x, $y ) ) {
			assert_same( $a( $x ), $a( $y ), "같은 주소(인자 순서만) — a href $x ↔ $y" );
		}
		assert_same( $img( '/i.png?w=2&h=1' ), $img( '/i.png?h=1&w=2' ), '같은 주소 — img src' );
		$differ = array(
			'값'              => array( '/b/?uid=29&mod=document', '/b/?uid=30&mod=document' ),
			'인자 추가'       => array( '/b/?uid=29&mod=document', '/b/?uid=29&mod=document&utm_source=qa13' ),
			'인자 삭제'       => array( '/b/?uid=29&mod=document', '/b/?uid=29' ),
			'같은 이름 순서'  => array( '/b/?a[]=1&a[]=2', '/b/?a[]=2&a[]=1' ),
			'같은 이름 순서(사이에 다른 이름)' => array( '/b/?a[]=1&z=0&a[]=2', '/b/?a[]=2&z=0&a[]=1' ),
			'경로'            => array( '/b/?uid=29', '/c/?uid=29' ),
			'조각'            => array( '/b/?uid=29#x', '/b/?uid=29#y' ),
			'인코딩'          => array( '/b/?c=%EA%B0%80', '/b/?c=%ea%b0%80' ),
		);
		foreach ( $differ as $label => list( $x, $y ) ) {
			assert_same( false, $a( $x ) === $a( $y ), "다른 주소($label) — $x ↔ $y" );
		}
		assert_same( true, str_contains( $a( '/b/?uid=29&mod=document#top' ), '/b/?mod=document&uid=29#top' ), '정규화 결과 — 이름순·조각 그대로 (' . $a( '/b/?uid=29&mod=document#top' ) . ')' );
	}
);

// ── 통합 1(foundation Task 7~9 + Task 6 수정 10~13) — Task 9 허브 자동 전환 × 수정 13 승인 계산 고정 문맥 ─────────────────────────────────

test(
	'통합 1 — 허브 자동 전환(Task 9 Routes::setStatus: 그 순간 사용자 0·kses 뗌, 끝나면 들어오기 전 상태로)의 저장 훅이 승인 계산(수정 13 Fingerprint::fixed: 사용자 0·요청 값 비움·kses 기록/복원)을 부르는 겹침: 렌더 중 = 사용자 0·$_GET·$_POST·$_REQUEST·$_COOKIE 빈 값·REQUEST_URI = 허브 경로·kses 뗌(전환 창) / 전환 뒤 = 원장(같은 ID·user_ID)·요청 값·kses(켬·뗌·일부만) 들어오기 전 그대로 · 허브 비공개 ↔ 게시·표식 · 허브 원장 승인 기록 그대로·해제 기록 없음 → 다시 게시된 허브 익명 공개 응답 111',
	function () {
		$rand     = strtolower( wp_generate_password( 6, false ) );
		$marker   = 'T13_INTEG1_HUB_' . $rand;
		$director = get_user_by( 'login', 'director1' );
		$seen     = array();
		$spy      = static function ( $html ) use ( &$seen, $marker ) {
			if ( Fingerprint::busy() && kplant_t12_on( $marker ) ) {
				$seen[] = array( get_current_user_id(), is_user_logged_in(), $_GET, $_POST, $_REQUEST, $_COOKIE, $_SERVER['REQUEST_URI'] ?? null, $_SERVER['QUERY_STRING'] ?? null, kplant_t13_kses() ); // phpcs:ignore WordPress.Security.NonceVerification -- 시험.
			}
			return $html;
		};
		$user0  = get_current_user_id();
		$kses0  = kplant_t13_kses();
		$saved0 = array( $_GET, $_POST, $_REQUEST, $_COOKIE, $_SERVER['REQUEST_URI'] ?? null, $_SERVER['QUERY_STRING'] ?? null ); // phpcs:ignore WordPress.Security.NonceVerification -- 시험.
		$arrival0 = kplant_t14_arrival();
		$hub    = 0;
		$kid    = 0;
		add_filter( 'the_content', $spy, 1 );
		try {
			// 허브(템플릿 page-hub — 관리자 게시, 하위 없음 → 자동 비공개·표식) → 원장 하위 게시 → 허브 자동 게시 → 원장이 게시 상태 허브를 저장(승인 11-17 — 편집기와
			// 같은 서버 경로 wp_update_post). 승인은 허브가 게시 상태일 때 — 원장 승인 지문 = 게시 화면.
			$hub = kplant_t9_page( 'admin', array( 'post_title' => "T13 통합1 허브 $rand", 'post_name' => "t13-integ1-hub-$rand", 'post_status' => 'publish', 'page_template' => Routes::HUB_TEMPLATE, 'post_content' => '<!-- wp:kplant/review-badge /-->' . kplant_t12_paragraph( "원장 확인 허브 소개 $marker" ), 'meta_input' => array( 'kplant_data_asof' => '2026-11-01' ) ) );
			assert_same( array( 'private', '1' ), array( kplant_t9_status( $hub ), (string) get_post_meta( $hub, Routes::HUB_WAITING, true ) ), '준비 — 하위 없는 허브 → 비공개·표식' );
			$kid = kplant_t9_page( 'director1', array( 'post_title' => "T13 통합1 하위 $rand", 'post_name' => 'k', 'post_parent' => $hub, 'post_status' => 'publish', 'post_content' => kplant_t12_paragraph( '원장 확인 하위' ) ) );
			assert_same( 'publish', kplant_t9_status( $hub ), '준비 — 원장 하위 게시 → 허브 자동 게시' );
			kplant_t6_with( kplant_t6_kst( '2026-11-17 10:00' ), null, static fn() => kplant_t9_as( 'director1', static fn() => wp_update_post( array( 'ID' => $hub, 'post_status' => 'publish' ) ) ) );
			$approved = array( (int) $director->ID, '2026-11-17' );
			assert_same( $approved, kplant_t11_raw_review( $hub ), '준비 — 허브 원장 승인 기록' );
			kplant_t12_assert_shown( kplant_t12_view( $hub ), '준비 — 원장 승인 허브 익명 공개 응답' );
			// 승인 계산 고정 문맥의 REQUEST_URI = 부른 쪽 사용자로 정한 허브 주소의 경로(쿼리 없음 — Fingerprint::fixed). 여기서 부른 쪽 = Routes 전환 창(사용자 0):
			// 게시 허브는 고유주소, 비공개 허브는 읽을 수 없는 사용자에게 /?page_id=N(wp_force_plain_post_permalink) → '/'.
			$pretty = (string) wp_parse_url( (string) get_permalink( $hub ), PHP_URL_PATH );

			$all   = array_fill_keys( array_keys( $kses0 ), true );
			$none  = array_fill_keys( array_keys( $kses0 ), false );
			$some  = array_merge( $none, array( 'title_save_pre:wp_filter_kses:10' => true ) );
			$cases = array(
				'원장 · kses 켬'     => $all,
				'원장 · kses 뗌'     => $none,
				'원장 · kses 일부만' => $some,
			);
			foreach ( $cases as $name => $kses ) {
				foreach ( array( 'private', 'publish' ) as $want ) {
					$label = "$name · 허브 → $want";
					wp_set_current_user( (int) $director->ID );
					kplant_t13_set_kses( $kses );
					// phpcs:disable WordPress.Security.NonceVerification -- 시험: 들어오는 요청의 값(편집 화면에서 하위 상태를 바꾸는 원장 요청).
					$_GET                    = array( 'utm_source' => 'integ1' );
					$_POST                   = array( 'integ1_post' => 'x' );
					$_REQUEST                = $_GET + $_POST;
					$_COOKIE                 = array( 'integ1_cookie' => 'y' );
					$_SERVER['REQUEST_URI']  = '/wp-admin/post.php?utm_source=integ1';
					$_SERVER['QUERY_STRING'] = 'utm_source=integ1';
					kplant_t14_arrive(); // 수정 14 A+: 들어오는 요청이 가져온 값(끈끈한 키 아님).
					$before                  = array( $_GET, $_POST, $_REQUEST, $_COOKIE, $_SERVER['REQUEST_URI'], $_SERVER['QUERY_STRING'] );
					// phpcs:enable
					Fingerprint::forget( $hub ); // 허브 지문 캐시 빗나감 → 전환 저장 훅(recordOnSave → Seal::sealable)의 승인 계산이 렌더한다(겹침 재현).
					$seen = array();
					wp_update_post( array( 'ID' => $kid, 'post_status' => 'publish' === $want ? 'publish' : 'draft' ) ); // 하위 상태 → Routes 가 허브를 전환.
					assert_same( true, array() !== $seen, "$label · 재현 조건 — 전환 저장 훅 안에서 허브 승인 계산이 렌더했다" );
					assert_same( array( $want, 'private' === $want ? '1' : '' ), array( kplant_t9_status( $hub ), (string) get_post_meta( $hub, Routes::HUB_WAITING, true ) ), "$label · 허브 상태·표식" );
					assert_same( array( 0, false, array(), array(), array(), array(), 'private' === $want ? '/' : $pretty, '', $none ), $seen[0], "$label · 렌더 중 = 고정 문맥 + 전환 창(kses 뗌)" );
					assert_same( array( (int) $director->ID, (int) $director->ID, 'director1' ), array( get_current_user_id(), (int) ( $GLOBALS['user_ID'] ?? -1 ), wp_get_current_user()->user_login ), "$label · 전환 뒤 현재 사용자 = 원장" );
					assert_same( $before, array( $_GET, $_POST, $_REQUEST, $_COOKIE, $_SERVER['REQUEST_URI'], $_SERVER['QUERY_STRING'] ), "$label · 요청 값 그대로" ); // phpcs:ignore WordPress.Security.NonceVerification -- 시험.
					assert_same( $kses, kplant_t13_kses(), "$label · kses 필터 상태 그대로" );
					assert_same( $approved, kplant_t11_raw_review( $hub ), "$label · 허브 원장 승인 기록 그대로" );
					assert_same( array(), kplant_t12_lapse_parts( $hub ), "$label · 해제 기록 없음" );
				}
			}

			// 비공개 ↔ 게시를 거쳐 다시 게시된 허브(원장 승인 내용 그대로) — 익명 공개 응답 111, 기록 그대로.
			wp_set_current_user( $user0 );
			kplant_t13_set_kses( $kses0 );
			list( $_GET, $_POST, $_REQUEST, $_COOKIE, $_SERVER['REQUEST_URI'], $_SERVER['QUERY_STRING'] ) = $saved0; // phpcs:ignore WordPress.Security.NonceVerification -- 되돌림.
			kplant_t14_arrival( $arrival0 );
			$html = kplant_t12_view( $hub );
			assert_same( true, str_contains( $html, $marker ), '재현 조건 — 허브 소개 본문' );
			kplant_t12_assert_shown( $html, '다시 게시된 허브 — 익명 공개 응답' );
			assert_same( $approved, kplant_t11_raw_review( $hub ), '공개 응답 뒤 기록 그대로' );
		} finally {
			remove_filter( 'the_content', $spy, 1 );
			wp_set_current_user( $user0 );
			kplant_t13_set_kses( $kses0 );
			list( $_GET, $_POST, $_REQUEST, $_COOKIE, $_SERVER['REQUEST_URI'], $_SERVER['QUERY_STRING'] ) = $saved0; // phpcs:ignore WordPress.Security.NonceVerification -- 되돌림.
			kplant_t14_arrival( $arrival0 );
			if ( $kid > 0 ) {
				wp_delete_post( $kid, true );
			}
			if ( $hub > 0 ) {
				wp_delete_post( $hub, true );
			}
		}
	}
);

// ── 수정 14(Codex 재확인 10 C10-1~3 + 통합 1 허브 제목 — 코디네이터 Ruling) ─────────────────────────────────
// Ruling 1(C10-1): 쿼리 정렬은 우리 사이트 주소에만(상대 주소·//home 호스트[:포트] — 브라우저 해석 기준 닫힌 쪽), 범위 = 첫 ? 뒤 ~ 첫 # 앞(조각은 정렬 안 함),
//   열쇠 = 이름 한 번 디코딩(+ = 공백)·앞 공백 무시·NUL 뒤 자름·[ 앞까지·공백/./[ → _·소문자. 같은 열쇠는 원래 순서. 바이트 그대로.
// Ruling 2(C10-2): 읽기 길(verifiedReview — REST·JSON-LD·getHead·배지)의 저장 기록 해제와 지문 캐시 쓰기는 edit_post·cron·WP-CLI 요청만. 그 밖은 계산이 같으면
//   응답 = 저장값, 다르면 그 응답만 0·''(+ 수정 13 알림 규칙 한 줄). 고정 문맥에 HTTP_USER_AGENT 빈 값·HTTP_SEC_CH_UA* 없음·열린 세션 빈 배열, shutdown 맨 앞 복구.
//   예약 공개 관문(holdUnsealedFuture·revokeUnsealedRevision)은 조건 밖(공개 여부 관문 — 닫힌 쪽), 캐시는 쓰지 않는다(Q2).
// Ruling 3(C10-3): 공개 요청은 알림 행을 새로 만들지 않는다(빈 자리 행 비교-교체만). Ruling 4: 고정 문맥 동안 private_title_format = '%s'.
// Ruling 5: 알림 주소 표시 제한 항목의 자동 시험(코드 변경 없음).

/** 모바일 브라우저 요청 머리(Codex env-isolated — 휴대폰 UA·Sec-CH-UA-Mobile ?1·Sec-CH-UA·플랫폼). */
const KPLANT_T14_MOBILE = array(
	'HTTP_USER_AGENT'         => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1',
	'HTTP_SEC_CH_UA_MOBILE'   => '?1',
	'HTTP_SEC_CH_UA'          => '"Chromium";v="140", "Not=A?Brand";v="24"',
	'HTTP_SEC_CH_UA_PLATFORM' => '"Android"',
);

/** 데스크톱 UA 인데 Sec-CH-UA-Mobile 만 ?1(wp_is_mobile 은 이 머리를 먼저 본다 — Codex env-isolated). */
const KPLANT_T14_HINT_ONLY = array(
	'HTTP_USER_AGENT'       => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36',
	'HTTP_SEC_CH_UA_MOBILE' => '?1',
);

/** 데스크톱(모바일 머리 없음). */
const KPLANT_T14_DESKTOP = array(
	'HTTP_USER_AGENT'         => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36',
	'HTTP_SEC_CH_UA_MOBILE'   => null,
	'HTTP_SEC_CH_UA'          => null,
	'HTTP_SEC_CH_UA_PLATFORM' => null,
);

/**
 * 요청 환경으로 $fn: $server = $_SERVER 키 → 값(null = 키 없음), $session = null(그대로)·false(세션 없음 — $_SESSION 없음)·배열(그 값). 끝나면 키 유무까지 되돌린다.
 *
 * @param array<string, string|null> $server
 * @param array|false|null           $session
 */
function kplant_t14_env( array $server, $session, callable $fn ): mixed {
	$saved = array();
	foreach ( array_keys( $server ) as $key ) {
		$saved[ $key ] = array( array_key_exists( $key, $_SERVER ), $_SERVER[ $key ] ?? null );
	}
	$had_session = isset( $_SESSION );
	$old_session = $had_session ? $_SESSION : null;
	foreach ( $server as $key => $value ) {
		if ( null === $value ) {
			unset( $_SERVER[ $key ] );
		} else {
			$_SERVER[ $key ] = $value;
		}
	}
	if ( false === $session ) {
		unset( $_SESSION );
	} elseif ( is_array( $session ) ) {
		$_SESSION = $session;
	}
	try {
		return $fn();
	} finally {
		foreach ( $saved as $key => list( $had, $value ) ) {
			if ( $had ) {
				$_SERVER[ $key ] = $value;
			} else {
				unset( $_SERVER[ $key ] );
			}
		}
		if ( null !== $session ) {
			if ( $had_session ) {
				$_SESSION = $old_session;
			} else {
				unset( $_SESSION );
			}
		}
	}
}

/** 지금 요청 환경 — UA(키 유무·값)·Sec-CH-UA* 키와 값·세션('없음' 또는 배열)·고정 문맥 제목 필터·사용자·요청 인자·주소. */
function kplant_t14_state(): array {
	$hints = array();
	foreach ( $_SERVER as $key => $value ) {
		if ( str_starts_with( (string) $key, 'HTTP_SEC_CH_UA' ) ) {
			$hints[ $key ] = $value;
		}
	}
	ksort( $hints );
	return array(
		'ua'      => array( array_key_exists( 'HTTP_USER_AGENT', $_SERVER ), $_SERVER['HTTP_USER_AGENT'] ?? null ),
		'hints'   => $hints,
		'session' => isset( $_SESSION ) ? $_SESSION : '없음',
		'title'   => apply_filters( 'private_title_format', '비공개: %s', get_post() ),
		'user'    => get_current_user_id(),
		'get'     => $_GET, // phpcs:ignore WordPress.Security.NonceVerification -- 시험.
		'uri'     => $_SERVER['REQUEST_URI'] ?? null,
	);
}

/** 고정 문맥 밖 상태(통제 확장): 요청 앞에서 정해져 고정 문맥이 되돌리지 못하는 플러그인 정적 상태를 흉내 — 이 전역이 참이면 $marker 페이지 본문에 글자를 붙인다. */
function kplant_t14_static( string $marker ): callable {
	$filter = static fn( $html ) => ! empty( $GLOBALS['kplant_t14_static'] ) && kplant_t12_on( $marker ) ? $html . '<p>T14 정적 상태가 바꾼 화면</p>' : $html;
	add_filter( 'the_content', $filter, 9 );
	return $filter;
}

/** 지문 캐시 행의 세대(DB 직접 — 없으면 null). */
function kplant_t14_cache_gen( int $id ): ?string {
	global $wpdb;
	$row = maybe_unserialize( $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id DESC LIMIT 1", $id, Fingerprint::CACHE_KEY ) ) );
	return is_array( $row ) ? (string) ( $row['g'] ?? '' ) : null;
}

/**
 * KBoard 게시판(글 $n 개 — 앞 글일수록 조회수가 많다: 조회순 ≠ 최신순, 데스크톱 page_rpp 5 · 모바일 mobile_page_rpp 2)과 그 목록을 $marker 페이지 본문에 붙이는
 * the_content 확장(공급 kboard_auto_builder 와 같은 kboard_builder 호출 — Codex B 페이지 73: KBoard 6.8 auto_page). @return array{board: int, filter: callable}
 */
function kplant_t14_kboard_list( string $marker, int $n = 7 ): array {
	global $wpdb;
	$row = $wpdb->get_row( "SELECT * FROM {$wpdb->prefix}kboard_board_setting LIMIT 1", ARRAY_A );
	if ( ! $row ) {
		$row = array( 'use_comment' => '', 'use_editor' => '', 'admin_user' => '', 'use_category' => '', 'category1_list' => '', 'category2_list' => '', 'category3_list' => '', 'category4_list' => '', 'category5_list' => '', 'created' => gmdate( 'YmdHis' ) );
	}
	unset( $row['uid'] );
	$wpdb->insert( $wpdb->prefix . 'kboard_board_setting', array( 'board_name' => 'T14 목록', 'skin' => 'default', 'permission_read' => 'all', 'permission_write' => 'all', 'page_rpp' => 5 ) + $row );
	$board = (int) $wpdb->insert_id;
	$wpdb->insert( $wpdb->prefix . 'kboard_board_meta', array( 'board_id' => $board, 'key' => 'mobile_page_rpp', 'value' => '2' ) );
	for ( $i = 1; $i <= $n; $i++ ) {
		$uid = (int) ( new KBContent() )->insertContent(
			array(
				'board_id'       => $board,
				'member_uid'     => get_user_by( 'login', 'staff1' )->ID,
				'member_display' => 'T14 직원',
				'title'          => "T14_KB_POST_$i",
				'content'        => 'T14 본문',
				'search'         => 0,
				'secret'         => '',
				'status'         => '',
			)
		);
		// 최신순 = 뒤 글부터(작성 시각 1분 간격 — 같은 초면 순서가 정해지지 않는다), 조회순 = 앞 글부터.
		$wpdb->update( $wpdb->prefix . 'kboard_board_content', array( 'view' => ( $n - $i + 1 ) * 10, 'date' => gmdate( 'YmdHis', (int) current_time( 'timestamp' ) - ( $n - $i ) * 60 ) ), array( 'uid' => $uid ) ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested -- KBoard 작성 시각 형식(현지 시각).
	}
	assert_same( true, $board > 0 && function_exists( 'kboard_builder' ), '재현 조건 — KBoard 게시판·kboard_builder' );
	$filter = static fn( $html ) => kplant_t12_on( $marker ) ? $html . kboard_builder( array( 'id' => $board ) ) : $html;
	add_filter( 'the_content', $filter, 9 );
	return array(
		'board'  => $board,
		'filter' => $filter,
	);
}

function kplant_t14_kboard_list_off( array $kb ): void {
	global $wpdb;
	if ( isset( $kb['filter'] ) ) {
		remove_filter( 'the_content', $kb['filter'], 9 );
	}
	if ( ( $kb['board'] ?? 0 ) > 0 ) {
		$wpdb->delete( $wpdb->prefix . 'kboard_board_content', array( 'board_id' => $kb['board'] ) );
		$wpdb->delete( $wpdb->prefix . 'kboard_board_meta', array( 'board_id' => $kb['board'] ) );
		$wpdb->delete( $wpdb->prefix . 'kboard_board_setting', array( 'uid' => $kb['board'] ) );
	}
}

test(
	'수정 14 C10-1 정규화(Codex link-collision) — 쿼리 정렬은 우리 사이트 주소(상대 주소·//home 호스트[:포트], 스킴 무관)에만 · 범위 = 첫 ? 뒤 ~ 첫 # 앞(# 가 앞이면 쿼리 없음 — 조각은 정렬 안 함) · 열쇠 = 이름 한 번 디코딩(+ = 공백)·앞 공백 무시·NUL 뒤 자름·[ 앞까지·공백/./[ → _·소문자, 같은 열쇠는 원래 순서(PHP 가 같은 변수로 읽는 이름 — 순서가 뜻) · 바깥 주소(브라우저 해석 기준 — 역슬래시·탭·http: 뒤 // 없음·사용자 정보·다른 포트)는 정렬 안 함 · 바이트 그대로',
	function () {
		$a    = static fn( string $href ): string => Fingerprint::normalize( '<p>글</p><a href="' . esc_attr( $href ) . '">링크</a>' );
		$home = (string) preg_replace( '#^https?:#i', '', untrailingslashit( home_url() ) ); // //호스트[:포트]
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$same = array(
			'KBoard 링크(수정 13 판단 2 — 우리 사이트 절대 주소)' => array( home_url( '/b/?uid=29&mod=document' ), home_url( '/b/?mod=document&uid=29' ) ),
			'상대 주소'                                          => array( '/b/?b=1&a=2', '/b/?a=2&b=1' ),
			'쿼리만(상대)'                                       => array( '?b=1&a=2', '?a=2&b=1' ),
			'//우리 호스트'                                      => array( "$home/b/?b=1&a=2", "$home/b/?a=2&b=1" ),
			'https·http 우리 호스트(스킴 무관)'                  => array( "https:$home/b/?b=1&a=2", "http:$home/b/?a=2&b=1" ),
			'같은 열쇠 사이 다른 이름'                           => array( '/b/?z=1&a[]=1&m=2&a[]=2#top', '/b/?a[]=1&m=2&a[]=2&z=1#top' ),
			'조각은 그대로(쿼리만 정렬)'                         => array( '/b/?b=1&a=2#x?d=1&c=2', '/b/?a=2&b=1#x?d=1&c=2' ),
			'값 인코딩은 열쇠에 안 들어감'                       => array( '/b/?c=%EA%B0%80&b=2', '/b/?b=2&c=%EA%B0%80' ),
		);
		foreach ( $same as $label => list( $x, $y ) ) {
			assert_same( $a( $x ), $a( $y ), "같은 지문($label) — $x ↔ $y" );
		}
		$differ = array(
			'%61 ↔ a(Codex A — PHP 는 둘 다 a: a=2 ↔ a=1)'    => array( '/choice?a=1&%61=2', '/choice?%61=2&a=1' ),
			'a[] ↔ a%5B%5D'                                    => array( '/b/?a[]=1&a%5B%5D=2', '/b/?a%5B%5D=2&a[]=1' ),
			'a ↔ a[](스칼라·배열)'                             => array( '/b/?a=1&a[]=2', '/b/?a[]=2&a=1' ),
			'a.b ↔ a_b(PHP 이름 바꿈)'                         => array( '/b/?a.b=1&a_b=2', '/b/?a_b=2&a.b=1' ),
			'a+b ↔ a_b(+ = 공백 → _)'                          => array( '/b/?a+b=1&a_b=2', '/b/?a_b=2&a+b=1' ),
			'a%20b ↔ a.b'                                      => array( '/b/?a%20b=1&a.b=2', '/b/?a.b=2&a%20b=1' ),
			'a[x] ↔ a[y](같은 배열 a)'                         => array( '/b/?a[x]=1&a[y]=2', '/b/?a[y]=2&a[x]=1' ),
			'앞 공백 %20a ↔ a(PHP 가 앞 공백을 버림)'          => array( '/b/?%20a=1&a=2', '/b/?a=2&%20a=1' ),
			'NUL 뒤 a%00x ↔ a(PHP 이름이 NUL 에서 끝남)'       => array( '/b/?a%00x=1&a=2', '/b/?a=2&a%00x=1' ),
			'대소문자 A ↔ a(넉넉히 묶음 — 닫힌 쪽)'            => array( '/b/?A=1&a=2', '/b/?a=2&A=1' ),
			'조각 안 ?y&x(# 가 ? 보다 앞 — 쿼리 없음)'         => array( '/b/#s?y=1&x=2', '/b/#s?x=2&y=1' ),
			'바깥 주소 https'                                  => array( 'https://example.org/b/?b=1&a=2', 'https://example.org/b/?a=2&b=1' ),
			'바깥 주소 //'                                     => array( '//example.org/b/?b=1&a=2', '//example.org/b/?a=2&b=1' ),
			'바깥 — //우리호스트@바깥(사용자 정보)'            => array( "$home@example.org/b/?b=1&a=2", "$home@example.org/b/?a=2&b=1" ),
			'바깥 — 우리 호스트 다른 포트'                     => array( "//$host:1/b/?b=1&a=2", "//$host:1/b/?a=2&b=1" ),
			'바깥 — \\\\바깥(역슬래시 = 슬래시)'               => array( '\\\\example.org/b/?b=1&a=2', '\\\\example.org/b/?a=2&b=1' ),
			'바깥 — /\\바깥'                                   => array( '/\\example.org/b/?b=1&a=2', '/\\example.org/b/?a=2&b=1' ),
			'바깥 — 탭이 낀 /<탭>/바깥(브라우저가 탭을 지움)'  => array( "/\t/example.org/b/?b=1&a=2", "/\t/example.org/b/?a=2&b=1" ),
			'바깥 — http:바깥(// 없음)'                        => array( 'http:example.org/b/?b=1&a=2', 'http:example.org/b/?a=2&b=1' ),
			'바깥 — 다른 스킴 mailto:'                         => array( 'mailto:x@example.org?subject=1&body=2', 'mailto:x@example.org?body=2&subject=1' ),
			'값'                                               => array( '/b/?uid=29&mod=document', '/b/?uid=30&mod=document' ),
			'같은 이름 순서'                                   => array( '/b/?a[]=1&a[]=2', '/b/?a[]=2&a[]=1' ),
			'인코딩'                                           => array( '/b/?c=%EA%B0%80', '/b/?c=%ea%b0%80' ),
		);
		foreach ( $differ as $label => list( $x, $y ) ) {
			assert_same( false, $a( $x ) === $a( $y ), "다른 지문($label) — $x ↔ $y" );
		}
		assert_same( true, str_contains( $a( home_url( '/b/?uid=29&mod=document#top' ) ), '/b/?mod=document&uid=29#top' ), '정규화 결과 — 우리 사이트 주소는 열쇠순·조각 그대로 (' . $a( home_url( '/b/?uid=29&mod=document#top' ) ) . ')' );
		assert_same( true, str_contains( $a( '/choice?a=1&%61=2' ), '/choice?a=1&%61=2' ), '정규화 결과 — 같은 열쇠는 원래 순서·바이트 그대로' );
	}
);

test(
	'수정 14 C10-1 A(Codex link-collision 재현) — 직원 원천(자기 공지 발췌)의 링크를 승인 페이지 본문에 그리는 확장: 원장 승인(/choice?a=1&%61=2&b=1&c=2 — PHP 해석 a=2) 공개 111 → 직원이 b·c 순서만 바꿈(같은 뜻) 111 → 직원이 /choice?%61=2&a=1&…(a=1 — 목적지가 다름)로 바꿈 → 바로 다음 공개 000 · 저장 기록 그대로 · 승인 계산(새로)도 out:body 다름',
	function () {
		$notice = 0;
		$page   = 0;
		$link   = static function ( $html ) use ( &$notice ) {
			if ( $notice <= 0 || ! kplant_t12_on( 'T14_LINK_PAGE' ) ) {
				return $html;
			}
			return $html . '<p><a href="' . esc_attr( (string) get_post_field( 'post_excerpt', $notice ) ) . '">T14 선택 링크</a></p>';
		};
		add_filter( 'the_content', $link );
		try {
			$notice  = kplant_t12_staff_notice( 'T14 링크 원천' );
			$excerpt = static function ( string $href ) use ( &$notice ): void {
				$u = kplant_t6_rest_req_as( 'staff1', 'POST', "/wp/v2/posts/$notice", array( 'excerpt' => $href ) );
				assert_same( 200, $u->get_status(), "직원 — 자기 공지 발췌 $href" );
			};
			$excerpt( '/choice?a=1&%61=2&b=1&c=2' );
			$page     = kplant_t10_publish( kplant_t12_paragraph( '원장 확인 본문 T14_LINK_PAGE' ) );
			$approved = array( get_user_by( 'login', 'director1' )->ID, '2026-11-17' );
			assert_same( $approved, kplant_t11_raw_review( $page ), '원장 승인' );
			$v = kplant_t12_view( $page );
			assert_same( true, str_contains( $v, 'T14 선택 링크' ), '재현 조건 — 승인 페이지 본문에 직원 원천 링크' );
			kplant_t12_assert_shown( $v, '승인 직후 익명' );
			$excerpt( '/choice?a=1&%61=2&c=2&b=1' );
			kplant_t12_assert_shown( kplant_t12_view( $page ), '같은 뜻(b·c 순서만) — 111' );
			$excerpt( '/choice?%61=2&a=1&c=2&b=1' );
			$v = kplant_t12_view( $page );
			assert_same( true, (bool) preg_match( '~/choice\?%61=2&(amp;|#038;)a=1~', $v ), '재현 조건 — 바뀐 링크(a=1)가 승인 페이지 본문에' );
			kplant_t12_assert_hidden( $v, '목적지가 다른 링크(a=2 → a=1) — 바로 다음 공개' );
			assert_same( $approved, kplant_t11_raw_review( $page ), '공개 응답은 저장 기록을 바꾸지 않는다(수정 13)' );
			$fresh = Fingerprint::freshly( static fn(): array => Seal::diff( get_post( $page ) ) );
			assert_same( true, in_array( 'out:body', $fresh, true ), '승인 계산(새로)도 out:body 다름(실제 ' . implode( ',', $fresh ) . ')' );
		} finally {
			remove_filter( 'the_content', $link );
			kplant_t6_cleanup( $page, $notice );
		}
	}
);

test(
	'수정 14 C10-2 고정 문맥 요청 환경(Codex env-isolated·session10·fixed-exit) — 승인 계산 렌더 중에는 HTTP_USER_AGENT 빈 값·HTTP_SEC_CH_UA* 키 없음·열린 세션 $_SESSION 빈 배열·private_title_format = %s(protected_title_format 은 그대로) / 끝나면(예외여도) UA 키 유무·값·Sec-CH-UA* 키와 값·세션 내용·제목 필터 그대로 / 치명 종료·exit 로 finally 를 못 거친 경우의 shutdown 맨 앞 복구(Fingerprint::recover — 같은 함수)가 걸린 고정 문맥을 되돌리고, 그 뒤 finally 는 다시 되돌리지 않는다',
	function () {
		$page  = 0;
		$extra = array();
		$seen  = array();
		$mode  = '';
		$spy   = static function ( $html ) use ( &$seen, &$mode ) {
			if ( Fingerprint::busy() && kplant_t12_on( 'T14_ENV' ) ) {
				$hints  = array_values( array_filter( array_keys( $_SERVER ), static fn( $k ): bool => str_starts_with( (string) $k, 'HTTP_SEC_CH_UA' ) ) );
				$seen[] = array( array_key_exists( 'HTTP_USER_AGENT', $_SERVER ), $_SERVER['HTTP_USER_AGENT'] ?? null, $hints, isset( $_SESSION ) ? $_SESSION : '없음', apply_filters( 'private_title_format', '비공개: %s', get_post() ), apply_filters( 'protected_title_format', '보호됨: %s', get_post() ) );
				if ( 'boom' === $mode ) {
					throw new RuntimeException( 'T14 렌더 중 예외' );
				}
				if ( 'recover' === $mode ) {
					if ( is_callable( array( Fingerprint::class, 'recover' ) ) ) {
						call_user_func( array( Fingerprint::class, 'recover' ) ); // shutdown 맨 앞(PHP_INT_MIN)에서 부르는 함수 — 여기서는 렌더 중에 직접.
					}
					$seen[]                    = kplant_t14_state();
					$_GET['t14_after_recover'] = '1'; // phpcs:ignore WordPress.Security.NonceVerification -- 시험: 복구 뒤 바뀐 값은 finally 가 다시 되돌리지 않는다.
				}
			}
			return $html;
		};
		add_filter( 'the_content', $spy, 1 );
		$user0    = get_current_user_id();
		$arrival0 = kplant_t14_arrival();
		try {
			$page = kplant_t10_publish( kplant_t12_paragraph( '원장 확인 본문 T14_ENV' ) );
			$envs = array(
				'모바일 머리 + 정렬 세션' => array( KPLANT_T14_MOBILE, array( 'kboard_list_sort_9' => 'viewed', 't14' => 'x' ) ),
				'UA 키 없음 · 세션 없음'  => array(
					array(
						'HTTP_USER_AGENT'         => null,
						'HTTP_SEC_CH_UA_MOBILE'   => null,
						'HTTP_SEC_CH_UA'          => null,
						'HTTP_SEC_CH_UA_PLATFORM' => null,
					),
					false,
				),
			);
			foreach ( array( '', 'boom', 'recover' ) as $m ) {
				foreach ( $envs as $name => list( $server, $session ) ) {
					$label = ( '' === $m ? '' : "$m · " ) . $name;
					$id    = '' === $m ? $page : kplant_t10_publish( kplant_t12_paragraph( "원장 확인 본문 T14_ENV $label" ) ); // 예외·복구는 경우마다 새 페이지(core/post-content 재귀 방지 static).
					if ( $id !== $page ) {
						$extra[] = $id;
					}
					kplant_t14_env(
						$server,
						$session,
						static function () use ( $id, $label, $m, &$seen, &$mode ): void {
							wp_set_current_user( (int) get_user_by( 'login', 'director1' )->ID );
							$_GET   = array( 'utm_source' => 't14' ); // phpcs:ignore WordPress.Security.NonceVerification -- 시험.
							kplant_t14_arrive(); // 수정 14 A+: 들어오는 요청이 가져온 값(끈끈한 키 아님).
							$before = kplant_t14_state();
							$seen   = array();
							$mode   = $m;
							$error  = null;
							try {
								Fingerprint::freshly( static fn() => Fingerprint::extract( get_post( $id ) ) );
							} catch ( RuntimeException $e ) {
								$error = $e->getMessage();
							} finally {
								$mode = '';
							}
							$hadsess = '없음' !== $before['session'];
							assert_same( 'boom' === $m ? 'T14 렌더 중 예외' : null, $error, "$label · 예외 전달" );
							assert_same( array( true, '', array(), $hadsess ? array() : '없음', '%s', '보호됨: %s' ), $seen[0] ?? null, "$label · 렌더 중 = UA 빈 값·Sec-CH-UA* 없음·세션 " . ( $hadsess ? '빈 배열' : '없음 그대로' ) . '·비공개 제목 %s·보호 제목 그대로' );
							if ( 'recover' === $m ) {
								assert_same( $before, $seen[1] ?? null, "$label · shutdown 맨 앞 복구(recover) 직후 = 들어오기 전 그대로" );
								assert_same( '1', $_GET['t14_after_recover'] ?? null, "$label · 복구 뒤 finally 는 다시 되돌리지 않는다" ); // phpcs:ignore WordPress.Security.NonceVerification -- 시험.
								unset( $_GET['t14_after_recover'] );
							}
							assert_same( $before, kplant_t14_state(), "$label · 끝난 뒤 = 들어오기 전 그대로(UA 키 유무·값·Sec-CH-UA*·세션·제목 필터·사용자·요청 값)" );
							if ( is_callable( array( Fingerprint::class, 'recover' ) ) ) {
								$stack = ( new ReflectionProperty( Fingerprint::class, 'undo' ) )->getValue();
								assert_same( array(), $stack, "$label · 걸린 고정 문맥 없음" );
							}
						}
					);
				}
			}
		} finally {
			remove_filter( 'the_content', $spy, 1 );
			wp_set_current_user( $user0 );
			$_GET = array(); // phpcs:ignore WordPress.Security.NonceVerification -- 시험 요청 값(러너는 비어 있다).
			kplant_t14_arrival( $arrival0 );
			kplant_t6_cleanup( $page, ...$extra );
		}
	}
);

test(
	'수정 14 C10-2 B(Codex env10·collection10·edges10·session10) — 본문에 KBoard 게시판 목록(공급 kboard_builder — 데스크톱 5·모바일 2, 조회순 ≠ 최신순)이 붙는 원장 승인 페이지: 지문 캐시가 빗나간 때마다 익명 모바일(UA·Sec-CH-UA-Mobile ?1)·익명 Sec-CH-UA-Mobile 만·익명 정렬 세션(조회순)으로 REST 단건·단건 _embed·목록·목록 _embed·getHead 와 같은 길 → 응답 검토 값 = 원장(고정 문맥 = UA 빈 값·세션 빈 배열 → 승인 계산이 같다) · 저장 기록 3·검토일 그대로·해제 기록 없음 · 권한 없는 요청은 지문 캐시를 쓰지 않는다 / 원장 휴대폰·정렬 세션 편집 패널(?context=edit) → 검토 값 = 원장·기록 그대로(권한 있는 계산은 캐시를 쓴다) → 그 뒤 공개 111 / 재현 조건: 고정 문맥 밖에서는 모바일·정렬 세션 목록이 데스크톱과 다르다',
	function () {
		$kb   = array();
		$page = 0;
		try {
			$kb       = kplant_t14_kboard_list( 'T14_KB_ENV' );
			$page     = kplant_t10_publish( kplant_t12_paragraph( '원장 확인 본문 T14_KB_ENV' ) );
			$director = (int) get_user_by( 'login', 'director1' )->ID;
			$approved = array( $director, '2026-11-17' );
			assert_same( $approved, kplant_t11_raw_review( $page ), '원장 승인(감시 훅 밖 직접 호출이라 승인된다 — Codex 페이지 73)' );
			$sort = array( "kboard_list_sort_{$kb['board']}" => 'viewed' );
			$list = static fn(): string => Fingerprint::normalize( (string) kboard_builder( array( 'id' => $kb['board'] ) ) );
			$desk = kplant_t14_env( KPLANT_T14_DESKTOP, array(), $list );
			assert_same( true, str_contains( $desk, 'T14_KB_POST_7' ) && str_contains( $desk, 'T14_KB_POST_3' ) && ! str_contains( $desk, 'T14_KB_POST_2' ), '재현 조건 — 데스크톱 최신순 5개' );
			assert_same( true, $desk !== kplant_t14_env( KPLANT_T14_MOBILE, array(), $list ), '재현 조건 — 모바일 목록은 다르다(2개)' );
			assert_same( true, $desk !== kplant_t14_env( KPLANT_T14_HINT_ONLY, array(), $list ), '재현 조건 — Sec-CH-UA-Mobile ?1 만으로도 다르다' );
			assert_same( true, $desk !== kplant_t14_env( KPLANT_T14_DESKTOP, $sort, $list ), '재현 조건 — 정렬 세션(조회순) 목록은 다르다' );

			$envs  = array(
				'익명 모바일(UA·Sec-CH-UA-Mobile ?1)'     => array( KPLANT_T14_MOBILE, null ),
				'익명 Sec-CH-UA-Mobile ?1 만(데스크톱 UA)' => array( KPLANT_T14_HINT_ONLY, null ),
				'익명 정렬 세션(조회순)'                   => array( KPLANT_T14_DESKTOP, $sort ),
			);
			$anon  = static fn( string $route, array $params = array(), bool $embed = false ) => rest_get_server()->response_to_data( kplant_t12_rest_anon( $route, $params ), $embed );
			$doors = array(
				'REST 단건'          => static fn() => $anon( "/wp/v2/pages/$page" )['meta']['kplant_reviewed_by'] ?? null,
				'REST 단건 _embed'   => static fn() => $anon( "/wp/v2/pages/$page", array(), true )['meta']['kplant_reviewed_by'] ?? null,
				'REST 목록'          => static fn() => $anon( '/wp/v2/pages', array( 'include' => array( $page ) ) )[0]['meta']['kplant_reviewed_by'] ?? null,
				'REST 목록 _embed'   => static fn() => $anon( '/wp/v2/pages', array( 'include' => array( $page ) ), true )[0]['meta']['kplant_reviewed_by'] ?? null,
				'getHead 와 같은 길' => static fn() => kplant_t13_with_get(
					array( 'url' => (string) get_permalink( $page ) ),
					static function () use ( $page ) {
						$before = get_current_user_id();
						wp_set_current_user( 0 );
						try {
							return PageMeta::get( $page )['reviewedBy'];
						} finally {
							wp_set_current_user( $before );
						}
					}
				),
			);
			foreach ( $envs as $env => list( $server, $session ) ) {
				foreach ( $doors as $door => $call ) {
					$label = "$env · $door";
					Fingerprint::bump(); // 다른 글 저장처럼 — 지문 캐시 빗나감(승인 계산이 다시 렌더한다).
					kplant_t11_next_request();
					$gen = kplant_t11_db_gen();
					$by  = kplant_t14_env( $server, $session, $call );
					assert_same( $director, (int) $by, "$label · 응답 검토 값 = 원장(승인 계산이 같다)" );
					assert_same( $approved, kplant_t11_raw_review( $page ), "$label · 저장 기록 3·검토일 그대로" );
					assert_same( array(), kplant_t12_lapse_parts( $page ), "$label · 해제 기록 없음" );
					assert_same( false, $gen === kplant_t14_cache_gen( $page ), "$label · 권한 없는 요청은 지문 캐시를 쓰지 않는다" );
				}
			}
			foreach ( array( '원장 휴대폰' => array( KPLANT_T14_MOBILE, null ), '원장 정렬 세션' => array( KPLANT_T14_DESKTOP, $sort ) ) as $label => list( $server, $session ) ) {
				Fingerprint::bump();
				kplant_t11_next_request();
				$by = kplant_t14_env( $server, $session, static fn() => kplant_t6_rest_req_as( 'director1', 'GET', "/wp/v2/pages/$page", array( 'context' => 'edit' ) )->get_data()['kplant_review']['by'] ?? null );
				assert_same( $director, (int) $by, "$label 편집 패널 · 검토 값 = 원장" );
				assert_same( $approved, kplant_t11_raw_review( $page ), "$label 편집 패널 · 저장 기록 그대로" );
				assert_same( kplant_t11_db_gen(), kplant_t14_cache_gen( $page ), "$label 편집 패널 · 권한 있는 계산은 지문 캐시를 쓴다" );
			}
			kplant_t12_assert_shown( kplant_t14_env( KPLANT_T14_DESKTOP, null, static fn() => kplant_t12_view( $page ) ), '그 뒤 공개 깨끗한 주소 익명(데스크톱)' );
		} finally {
			kplant_t14_kboard_list_off( $kb );
			kplant_t6_cleanup( $page );
		}
	}
);

test(
	'수정 14 C10-2 (b) 고정 문맥 밖 상태로 승인 계산이 다를 때(통제 확장 — 요청 앞에서 정해진 플러그인 정적 상태 흉내): 익명 REST 단건 → 그 응답 검토 값 0·"" · 저장 기록 3·검토일 그대로·해제 기록 없음 · 지문 캐시 안 씀 · 공개 차이 알림 한 줄(out:body, 주소 = 그 REST 요청) / 직원(게시된 페이지 편집 권한 없음) REST·getHead 와 같은 길도 같다(알림은 창 안이라 더 쓰지 않음) / 그 뒤 상태 없는 원장 데스크톱 편집 패널 → 검토 값 = 원장·기록 그대로(권한 없는 계산이 캐시를 거쳐 해제로 이어지지 않음 — 캐시 오염 없음) / 원장(편집 권한)이 그 상태로 다르게 계산하면 그때 해제(닫힌 쪽 — 플러그인 정적 상태 한계)',
	function () {
		$page   = 0;
		$filter = kplant_t14_static( 'T14_STATIC' );
		try {
			$page     = kplant_t10_publish( kplant_t12_paragraph( '원장 확인 본문 T14_STATIC' ) );
			$director = (int) get_user_by( 'login', 'director1' )->ID;
			$approved = array( $director, '2026-11-17' );
			assert_same( $approved, kplant_t11_raw_review( $page ), '원장 승인(상태 없음)' );
			Fingerprint::bump();
			kplant_t11_next_request();
			$gen                         = kplant_t11_db_gen();
			$GLOBALS['kplant_t14_static'] = true;
			$uri                         = "/wp-json/wp/v2/pages/$page?_embed";
			$meta                        = kplant_t14_env( array( 'REQUEST_URI' => $uri ), null, static fn() => kplant_t12_rest_anon( "/wp/v2/pages/$page" )->get_data()['meta'] ?? array() );
			assert_same( array( 0, '' ), array( $meta['kplant_reviewed_by'] ?? null, $meta['kplant_reviewed_at'] ?? null ), '익명 REST — 그 응답 검토 값 0·""(계산이 다르다)' );
			assert_same( $approved, kplant_t11_raw_review( $page ), '익명 REST 뒤 — 저장 기록 3·검토일 그대로' );
			assert_same( array(), kplant_t12_lapse_parts( $page ), '익명 REST 뒤 — 해제 기록 없음' );
			assert_same( false, $gen === kplant_t14_cache_gen( $page ), '익명 REST 뒤 — 지문 캐시 안 씀' );
			$note = kplant_t13_note( $page );
			assert_same( array( array( 'out:body' ), $uri, 1 ), array( $note['parts'] ?? null, $note['url'] ?? null, $note['n'] ?? null ), '공개 차이 알림 한 줄 — 조각·주소(그 REST 요청)·n=1' );
			kplant_t11_next_request();
			$staff = kplant_t6_rest_req_as( 'staff1', 'GET', "/wp/v2/pages/$page" )->get_data()['meta'] ?? array();
			assert_same( 0, (int) ( $staff['kplant_reviewed_by'] ?? -1 ), '직원 REST — 그 응답 검토 값 0' );
			kplant_t11_next_request();
			$head = kplant_t13_with_get(
				array( 'url' => (string) get_permalink( $page ) ),
				static function () use ( $page ) {
					$before = get_current_user_id();
					wp_set_current_user( 0 );
					try {
						return PageMeta::get( $page );
					} finally {
						wp_set_current_user( $before );
					}
				}
			);
			assert_same( array( 0, '' ), array( $head['reviewedBy'], $head['reviewedAt'] ), 'getHead 와 같은 길 — JSON-LD 검토 값 없음' );
			assert_same( $approved, kplant_t11_raw_review( $page ), '직원·getHead 뒤 — 저장 기록 그대로' );
			assert_same( 1, count( kplant_t13_note_rows( $page ) ), '알림 행 하나(창 안 — 더 쓰지 않음)' );
			assert_same( false, $gen === kplant_t14_cache_gen( $page ), '직원·getHead 뒤 — 지문 캐시 안 씀' );

			unset( $GLOBALS['kplant_t14_static'] );
			kplant_t11_next_request(); // 세대 그대로 — 익명 계산이 캐시를 썼다면 여기서 그 캐시가 맞는다(오염 재현 조건).
			$edit = kplant_t6_rest_req_as( 'director1', 'GET', "/wp/v2/pages/$page", array( 'context' => 'edit' ) )->get_data()['kplant_review'] ?? array();
			assert_same( array( $director, '2026-11-17' ), array( $edit['by'] ?? null, $edit['at'] ?? null ), '원장 데스크톱 편집 패널 — 검토 값 = 원장(캐시 오염 없음)' );
			assert_same( $approved, kplant_t11_raw_review( $page ), '원장 편집 패널 뒤 — 저장 기록 그대로' );
			kplant_t12_assert_shown( kplant_t12_view( $page ), '상태 없는 공개 응답 111' );

			$GLOBALS['kplant_t14_static'] = true;
			Fingerprint::bump();
			kplant_t11_next_request();
			$edit = kplant_t6_rest_req_as( 'director1', 'GET', "/wp/v2/pages/$page", array( 'context' => 'edit' ) )->get_data()['kplant_review'] ?? array();
			assert_same( 0, (int) ( $edit['by'] ?? -1 ), '원장(편집 권한)이 그 상태로 계산 — 검토 값 0' );
			assert_same( array( 0, '' ), kplant_t11_raw_review( $page ), '원장(편집 권한)이 다르게 계산하면 그때 해제(닫힌 쪽)' );
		} finally {
			unset( $GLOBALS['kplant_t14_static'] );
			remove_filter( 'the_content', $filter, 9 );
			kplant_t6_cleanup( $page );
		}
	}
);

test(
	'수정 14 Q2 — 예약 공개 관문(publish_future_post — holdUnsealedFuture)은 권한 조건 밖(공개 여부 관문: 승인 계산이 다르면 검토 대기 — 닫힌 쪽 그대로)이지만, 권한 없는 요청(사용자 0·cron 아님)에서 돌 때 지문 캐시는 쓰지 않는다',
	function () {
		$id     = 0;
		$filter = kplant_t14_static( 'T14_FUTURE' );
		$user0  = get_current_user_id();
		try {
			$id = kplant_t6_schedule( 'director1', kplant_t6_kst( '2026-11-17 10:00' ), array( 'kplant_data_asof' => '2026-11-01' ), array( 'post_content' => '<!-- wp:kplant/review-badge /-->' . kplant_t12_paragraph( '원장 확인 예약 본문 T14_FUTURE' ) ) );
			assert_same( true, null !== kplant_t6_pending( $id ), '원장 예약 승인' );
			foreach ( array( false, true ) as $differs ) {
				$label = $differs ? '계산이 다름' : '계산이 같음';
				if ( $differs ) {
					$GLOBALS['kplant_t14_static'] = true;
				}
				Fingerprint::bump();
				kplant_t11_next_request();
				$gen = kplant_t11_db_gen(); // 관문 계산 때의 세대(검토 대기로 내리면 그 쓰기가 세대를 또 올린다 — 비교는 이 값과).
				wp_set_current_user( 0 );
				assert_same( false, wp_doing_cron(), "$label · 재현 조건 — cron 아님" );
				PageMeta::holdUnsealedFuture( $id );
				wp_set_current_user( $user0 );
				assert_same( false, $gen === kplant_t14_cache_gen( $id ), "$label · 권한 없는 요청의 관문 계산은 지문 캐시를 쓰지 않는다" );
				clean_post_cache( $id );
				$pending = null !== kplant_t6_pending( $id );
				assert_same( $differs ? array( 'pending', false ) : array( 'future', true ), array( get_post_status( $id ), $pending ), "$label · 관문 — " . ( $differs ? '검토 대기·승인 삭제(닫힌 쪽)' : '예약 그대로' ) );
			}
		} finally {
			unset( $GLOBALS['kplant_t14_static'] );
			wp_set_current_user( $user0 );
			remove_filter( 'the_content', $filter, 9 );
			kplant_t6_cleanup( $id );
		}
	}
);

test(
	'수정 14 C10-3(Codex qa10-extra C) — 알림 빈 자리 행이 없는 옛 승인(수정 13 이전): 공개 응답이 달라도(추적 인자) 알림 행을 새로 만들지 않는다(INSERT 시도 0 — "행 없음"을 같이 본 두 요청이 둘 다 INSERT 하던 경쟁이 없어짐: 끼워 넣은 다른 요청의 INSERT 도 일어나지 않는다) · 그 응답 000·기록 그대로 / 권한 없는 REST 의 다른 계산도 같다 / 원장이 다시 승인하면 빈 자리 {t:0,n:0} 가 생기고 그 뒤 첫 다른 응답이 비교-교체 1행(n=1)',
	function () {
		global $wpdb;
		$page   = 0;
		$live   = kplant_t13_live_only( 'T14_OLD_NOTE' );
		$filter = kplant_t14_static( 'T14_OLD_NOTE' );
		$tries  = 0;
		$race   = static function ( $object_id, $meta_key ) use ( &$tries ): void {
			global $wpdb;
			if ( KPLANT_T13_NOTE !== $meta_key ) {
				return;
			}
			++$tries; // Codex C: 이 INSERT 바로 전에 다른 요청도 "행 없음"을 보고 INSERT 했다(경쟁 시점을 맞춘 재현).
			$wpdb->insert( $wpdb->postmeta, array( 'post_id' => (int) $object_id, 'meta_key' => KPLANT_T13_NOTE, 'meta_value' => maybe_serialize( array( 't' => time(), 'at' => 'T14 다른 요청', 'parts' => array( 'out:body' ), 'url' => '/t14-other/', 'n' => 1 ) ) ) ); // phpcs:ignore WordPress.DB.SlowDBQuery -- 시험.
		};
		try {
			$page     = kplant_t10_publish( kplant_t12_paragraph( '원장 확인 본문 T14_OLD_NOTE' ) );
			$approved = array( get_user_by( 'login', 'director1' )->ID, '2026-11-17' );
			assert_same( 1, count( kplant_t13_note_rows( $page ) ), '재현 조건 — 승인 때 빈 자리 행' );
			$wpdb->delete( $wpdb->postmeta, array( 'post_id' => $page, 'meta_key' => KPLANT_T13_NOTE ) ); // 수정 13 이전 승인(빈 자리 없음).
			wp_cache_delete( $page, 'post_meta' );
			add_action( 'add_post_meta', $race, 10, 2 ); // 경쟁 재현은 공개 요청부터(원장 승인의 빈 자리 만들기는 밖).
			foreach ( array( 'a', 'b', 'c' ) as $q ) {
				kplant_t12_assert_hidden( kplant_t13_view( $page, '', array(), array( 'utm_source' => "t14$q" ) ), "옛 승인 · 다른 응답 $q" );
			}
			$GLOBALS['kplant_t14_static'] = true;
			Fingerprint::bump();
			kplant_t11_next_request();
			assert_same( 0, (int) ( kplant_t12_rest_anon( "/wp/v2/pages/$page" )->get_data()['meta']['kplant_reviewed_by'] ?? -1 ), '옛 승인 · 권한 없는 REST 다른 계산 — 그 응답 0' );
			unset( $GLOBALS['kplant_t14_static'] );
			assert_same( array( 0, array() ), array( $tries, kplant_t13_note_rows( $page ) ), '옛 승인 — 공개 요청의 INSERT 시도 0·알림 행 0(그 응답은 이미 닫혔다)' );
			assert_same( $approved, kplant_t11_raw_review( $page ), '옛 승인 — 저장 기록 그대로' );
			remove_action( 'add_post_meta', $race, 10 ); // 다시 승인(원장 승인 문맥)의 빈 자리 만들기는 경쟁 재현 밖.
			$r = kplant_t6_with( kplant_t6_kst( '2026-11-17 10:00' ), null, static fn() => kplant_t6_rest_as( 'director1', $page, array( 'status' => 'publish' ) ) );
			assert_same( 200, $r->get_status(), '원장 다시 승인' );
			assert_same( array( array( 't' => 0, 'n' => 0 ) ), kplant_t13_note_rows( $page ), '다시 승인 — 빈 자리 행' );
			add_action( 'add_post_meta', $race, 10, 2 );
			kplant_t13_view( $page, '', array(), array( 'utm_source' => 't14d' ) );
			$rows = kplant_t13_note_rows( $page );
			assert_same( array( 1, 1, 0 ), array( count( $rows ), (int) ( $rows[0]['n'] ?? 0 ), $tries ), '다시 승인 뒤 첫 다른 응답 — 비교-교체 1행·n=1·INSERT 시도 0' );
		} finally {
			unset( $GLOBALS['kplant_t14_static'] );
			remove_action( 'add_post_meta', $race, 10 );
			remove_filter( 'the_content', $filter, 9 );
			kplant_t13_live_only_off( $live );
			kplant_t6_cleanup( $page );
		}
	}
);

test(
	'수정 14 Ruling 4(통합 1 알려진 한계 A — logs/integ1/hub-lapse-trace.json) — 원장이 하위 없는 허브(page-hub)를 게시 → Task 9 자동 비공개(표식) → 기록 3 · 비공개 대기 중 원장 편집 패널(REST ?context=edit — 승인 계산)·점검 → 검토 값 = 원장·기록 3·해제 기록 없음(고정 문맥 동안 private_title_format = %s — 공개되지 않은 페이지의 승인 지문 = 게시 화면) → 원장이 하위를 게시 → 허브 자동 게시 → 다시 저장하지 않고 익명 공개 응답 111',
	function () {
		$rand     = strtolower( wp_generate_password( 6, false ) );
		$director = (int) get_user_by( 'login', 'director1' )->ID;
		$hub      = 0;
		$kid      = 0;
		try {
			$hub      = kplant_t6_with(
				kplant_t6_kst( '2026-11-17 10:00' ),
				null,
				static fn() => kplant_t9_page( 'director1', array( 'post_title' => "T14 허브 $rand", 'post_name' => "t14-hub-$rand", 'post_status' => 'publish', 'page_template' => Routes::HUB_TEMPLATE, 'post_content' => '<!-- wp:kplant/review-badge /-->' . kplant_t12_paragraph( "원장 확인 허브 소개 T14_HUB_$rand" ), 'meta_input' => array( 'kplant_data_asof' => '2026-11-01' ) ) )
			);
			$approved = array( $director, '2026-11-17' );
			assert_same( array( 'private', '1' ), array( kplant_t9_status( $hub ), (string) get_post_meta( $hub, Routes::HUB_WAITING, true ) ), '하위 없는 허브 → 자동 비공개·표식' );
			assert_same( $approved, kplant_t11_raw_review( $hub ), '비공개 대기 — 원장 승인 기록 3' );
			Fingerprint::forget( $hub );
			kplant_t11_next_request();
			$edit = kplant_t6_rest_req_as( 'director1', 'GET', "/wp/v2/pages/$hub", array( 'context' => 'edit' ) )->get_data()['kplant_review'] ?? array();
			assert_same( array( $director, '2026-11-17' ), array( $edit['by'] ?? null, $edit['at'] ?? null ), '비공개 대기 중 원장 편집 패널 — 검토 값 = 원장' );
			assert_same( array( $approved, array() ), array( kplant_t11_raw_review( $hub ), kplant_t12_lapse_parts( $hub ) ), '편집 패널 뒤 — 기록 3·해제 기록 없음' );
			kplant_t11_next_request();
			$audit = kplant_t9_as( 'admin', static fn() => kplant_t13_audit( $hub ) );
			assert_same( array(), array_values( array_filter( $audit, static fn( array $r ): bool => 'lapsed' === $r['state'] ) ), '비공개 대기 중 점검 — 해제됨 없음' );
			assert_same( array( $approved, array() ), array( kplant_t11_raw_review( $hub ), kplant_t12_lapse_parts( $hub ) ), '점검 뒤 — 기록 3·해제 기록 없음' );
			$kid = kplant_t9_page( 'director1', array( 'post_title' => "T14 허브 하위 $rand", 'post_name' => 'k', 'post_parent' => $hub, 'post_status' => 'publish', 'post_content' => kplant_t12_paragraph( '원장 확인 하위' ) ) );
			assert_same( 'publish', kplant_t9_status( $hub ), '하위 게시 → 허브 자동 게시' );
			$html = kplant_t12_view( $hub );
			assert_same( true, str_contains( $html, "T14_HUB_$rand" ), '재현 조건 — 허브 소개 본문' );
			kplant_t12_assert_shown( $html, '자동 게시된 허브 — 다시 저장하지 않고 익명 공개 응답' );
			assert_same( $approved, kplant_t11_raw_review( $hub ), '끝 — 기록 그대로' );
		} finally {
			if ( $kid > 0 ) {
				wp_delete_post( $kid, true );
			}
			if ( $hub > 0 ) {
				wp_delete_post( $hub, true );
			}
		}
	}
);

test(
	'수정 14 Ruling 5(Codex 4a 표시 제한 항목의 자동 시험 — 코드 변경 없음) — 알림 주소에 꺾쇠·따옴표·javascript:·제어 바이트(ESC·CR·LF)·아주 긴 값이 든 요청: 점검 화면 HTML 의 그 행은 엔티티로만(날것 태그·속성 0) · WP-CLI url 칸(rows() url — format_items 가 그대로 찍는다)은 보이는 ASCII 만·길이 상한(경로 120 + ? + 쿼리 80)',
	function () {
		$page = 0;
		$live = kplant_t13_live_only( 'T14_DISPLAY' );
		try {
			$page = kplant_t10_publish( kplant_t12_paragraph( '원장 확인 본문 T14_DISPLAY' ) );
			$path = (string) wp_parse_url( (string) get_permalink( $page ), PHP_URL_PATH );
			$uri  = $path . '"><script>alert(1)</script><img src=x onerror=alert(2)>' . "\x1b[31m\r\nSet-Cookie: t14=1" . str_repeat( 'L', 300 )
				. '/?q="><svg/onload=alert(3)>&j=javascript:alert(4)&e=' . "\x1b\r\n'" . str_repeat( 'Q', 300 );
			kplant_t12_assert_hidden( kplant_t13_view( $page, '', array(), array(), $uri ), '표시 제한 주소 익명 응답' );
			$note = kplant_t13_note( $page );
			$url  = (string) ( $note['url'] ?? '' );
			assert_same( 1, preg_match( '/^[!-~]+$/', $url ), "알림 주소 — 보이는 ASCII 만($url)" );
			assert_same( true, strlen( $url ) <= 120 + 1 + 80, '알림 주소 — 길이 상한(' . strlen( $url ) . ')' );
			assert_same( true, str_contains( $url, '%1B' ) && str_contains( $url, '%0D%0A' ), '알림 주소 — 제어 바이트는 퍼센트 인코딩' );
			$rows = kplant_t9_as( 'admin', static fn() => kplant_t13_audit( $page ) );
			assert_same( array( 'live', $url ), array( $rows[0]['state'] ?? null, $rows[0]['url'] ?? null ), 'WP-CLI url 칸 = 알림 주소(보이는 ASCII)' );
			$screen = kplant_t9_as(
				'admin',
				static function (): string {
					ob_start();
					ReviewAudit::screen();
					return (string) ob_get_clean();
				}
			);
			assert_same( 1, preg_match( '~<tr><td>' . $page . '</td>.*?</tr>~s', $screen, $m ), '점검 화면 — 이 페이지 행' );
			$row = $m[0];
			foreach ( array( '<script', '<img', '<svg', '"><', 'onerror=alert(2)>', "\x1b", "\r" ) as $raw ) {
				assert_same( false, false !== stripos( $row, $raw ), '점검 화면 행에 날것 ' . wp_json_encode( $raw ) . ' 없음' );
			}
			assert_same( true, str_contains( $row, '&lt;script&gt;' ) && str_contains( $row, '&quot;' ), '점검 화면 행 — 엔티티로만' );
			assert_same( 1, preg_match_all( '~<a\b~i', $row ), '점검 화면 행 — 링크는 편집 링크 하나뿐(javascript: 가 속성으로 들어가지 않음)' );
		} finally {
			kplant_t13_live_only_off( $live );
			kplant_t6_cleanup( $page );
		}
	}
);

// ── 수정 14 A+(코디네이터 판단 — KBoard 6.8 kboard_mod 요청 첫 호출 static): 고정 문맥 끈끈한 키 ──────────────────────────────

/** Fingerprint 요청 시작 기록 [가져온 키, 배운 끈끈한 키](수정 14 A+ — 시험이 요청 값을 흉내 낸 뒤 되돌린다): $restore 를 주면 그 값으로 되돌린다. A+ 이전 코드면 null. */
function kplant_t14_arrival( ?array $restore = null ): ?array {
	if ( ! property_exists( Fingerprint::class, 'given' ) ) {
		return null;
	}
	$given   = new ReflectionProperty( Fingerprint::class, 'given' );
	$learned = new ReflectionProperty( Fingerprint::class, 'learned' );
	$was     = array( $given->getValue(), $learned->getValue() );
	if ( null !== $restore ) {
		$given->setValue( null, $restore[0] );
		$learned->setValue( null, $restore[1] );
	}
	return $was;
}

/**
 * 플러그인이 아무 키도 넣지 않은 새 요청 흉내(수정 14 A+): 지금 $_GET·$_POST 를 그 요청이 가져온 값으로 두고 배운 끈끈한 키를 비운다(Fingerprint::arrive — 방문자가
 * 준 키는 끈끈한 키가 아니다). 요청 값을 통째로 바꾸고 고정 렌더 안 요청 값을 단언하는 시험(KBoard 없는 페이지)이 쓴다. A+ 이전 코드면 아무것도 안 한다.
 */
function kplant_t14_arrive(): void {
	if ( is_callable( array( Fingerprint::class, 'arrive' ) ) ) {
		call_user_func( array( Fingerprint::class, 'arrive' ) );
	}
}

/**
 * 쿼리 $get 을 가져온 요청 흉내(수정 14 A+): 돌려준 $_GET 값 = $get + 지금 끈끈한 키(플러그인 첫 호출이 요청마다 다시 넣는 키 — 시험 요청 안에서는 KBoard 같은
 * static 이 남아 다시 쓰지 않으므로 이어 준다, $get 에 같은 키가 있으면 $get), 가져온 $_GET 키 = $get 키. @return array{0: array, 1: ?array} [$_GET 값, 되돌릴 기록]
 */
function kplant_t14_visit( array $get ): array {
	$arrival = kplant_t14_arrival();
	if ( null === $arrival ) {
		return array( $get, null );
	}
	$carry = ( new ReflectionMethod( Fingerprint::class, 'sticky' ) )->invoke( null );
	$given = $arrival[0] ?? array( array(), array() );
	( new ReflectionProperty( Fingerprint::class, 'given' ) )->setValue( null, array( array_fill_keys( array_map( 'strval', array_keys( $get ) ), true ), $given[1] ) );
	return array( $get + $carry[0], $arrival );
}

/**
 * 요청 첫 호출 static 흉내(통제 확장 — KBoard 6.8 kboard_mod helper/Functions.helper.php:1137 · kboard_pagination helper/Pagination.helper.php:10 과 같은 모양):
 * 이 필터의 첫 호출에만 $_GET·$_POST['t14_mod'] 를 쓰고(방문자가 준 값이면 그 값 — sanitize_key), 그 값으로 화면 종류(document = 글 보기, 그 밖 = 목록)를 정한다.
 * 쪽 링크는 $_GET 에 그 키가 있으면 t14_mod=list 를 붙인다. 필터마다 static 이 새로 — 시험 요청 안에서 새 요청(플러그인 static 처음 상태)을 흉내.
 */
function kplant_t14_first_call( string $marker ): callable {
	$mod    = null;
	$filter = static function ( $html ) use ( &$mod, $marker ) {
		if ( ! kplant_t12_on( $marker ) ) {
			return $html;
		}
		// phpcs:disable WordPress.Security.NonceVerification -- 시험: 공급 kboard_mod 와 같은 쓰기·읽기.
		if ( null === $mod ) {
			$_GET['t14_mod']  = isset( $_GET['t14_mod'] ) ? sanitize_key( (string) $_GET['t14_mod'] ) : '';
			$_POST['t14_mod'] = isset( $_POST['t14_mod'] ) ? sanitize_key( (string) $_POST['t14_mod'] ) : '';
			$mod              = '' !== $_GET['t14_mod'] ? $_GET['t14_mod'] : $_POST['t14_mod'];
		}
		$link = '/t14-board/?pageid=2' . ( array_key_exists( 't14_mod', $_GET ) ? '&t14_mod=list' : '' );
		// phpcs:enable
		return $html . '<p>T14 첫 호출 ' . ( 'document' === $mod ? '글 보기' : '목록' ) . ' <a href="' . esc_attr( $link ) . '">2쪽</a></p>';
	};
	add_filter( 'the_content', $filter, 1 );
	return $filter;
}

/** 첫 호출 흉내를 떼고 요청 값·배운 끈끈한 키에서 t14_mod 를 지운다(다음 흉내 요청·다음 시험에 남지 않게). */
function kplant_t14_first_call_off( ?callable $filter ): void {
	if ( null !== $filter ) {
		remove_filter( 'the_content', $filter, 1 );
	}
	unset( $_GET['t14_mod'], $_POST['t14_mod'], $_REQUEST['t14_mod'] ); // phpcs:ignore WordPress.Security.NonceVerification -- 시험.
	if ( property_exists( Fingerprint::class, 'learned' ) ) {
		$learned = new ReflectionProperty( Fingerprint::class, 'learned' );
		$learned->setValue(
			null,
			array_map(
				static function ( array $keys ): array {
					unset( $keys['t14_mod'] );
					return $keys;
				},
				$learned->getValue()
			)
		);
	}
}

/** 새 흉내 요청: 첫 호출 static 을 새로(필터 바꿈)·지문 캐시 지움(빗나감)·다음 요청. @return callable 새 필터 */
function kplant_t14_first_call_request( ?callable $filter, string $marker, int $page ): callable {
	kplant_t14_first_call_off( $filter );
	$fresh = kplant_t14_first_call( $marker );
	Fingerprint::forget( $page );
	kplant_t11_next_request();
	return $fresh;
}

/** 원장 초안(다른 요청) → 첫 호출 static 이 처음인 새 요청에서 원장 REST 게시(Codex 페이지 73 · HTTP 와 같은 순서). @return array{0: int, 1: callable} */
function kplant_t14_first_call_publish( string $marker ): array {
	kplant_t14_first_call_off( null );
	$c = kplant_t6_rest_req_as( 'director1', 'POST', '/wp/v2/pages', array( 'title' => kplant_t10_name( 'page' ), 'status' => 'draft', 'content' => '<!-- wp:kplant/review-badge /-->' . kplant_t12_paragraph( "원장 확인 본문 $marker" ), 'meta' => array( 'kplant_data_asof' => '2026-11-01' ) ) );
	assert_same( 201, $c->get_status(), '원장 초안' );
	$page   = (int) $c->get_data()['id'];
	$filter = kplant_t14_first_call( $marker );
	kplant_t11_next_request();
	$p = kplant_t6_with( kplant_t6_kst( '2026-11-17 10:00' ), null, static fn() => kplant_t6_rest_as( 'director1', $page, array( 'status' => 'publish' ) ) );
	assert_same( 200, $p->get_status(), '원장 REST 게시 ' . wp_json_encode( $p->get_data()['message'] ?? '' ) );
	return array( $page, $filter );
}

test(
	'수정 14 A+ a — 요청 첫 호출 static(통제 확장 — KBoard 6.8 kboard_mod 처럼 요청당 첫 호출에만 $_GET·$_POST 에 키를 쓰고, 쪽 링크는 그 키가 있으면 다르다): 한 요청 안 승인 계산(고정 문맥) 두 번 = 같은 지문(첫 고정 렌더가 넣은 키 = 끈끈한 키 → 다음 고정 렌더 시작 때 미리 넣는다) · 고정 렌더 뒤 바깥 요청 값은 키 유무까지 들어오기 전 그대로(새어 나가지 않음)',
	function () {
		$page   = 0;
		$filter = null;
		try {
			$page   = kplant_t10_publish( kplant_t12_paragraph( '원장 확인 본문 T14_FIRST_A' ) );
			$filter = kplant_t14_first_call_request( null, 'T14_FIRST_A', $page );
			$before = array( $_GET, $_POST, $_REQUEST ); // phpcs:ignore WordPress.Security.NonceVerification -- 시험.
			$x      = Fingerprint::freshly( static fn() => Fingerprint::extract( get_post( $page ) ) );
			assert_same( $before, array( $_GET, $_POST, $_REQUEST ), '첫 고정 렌더 뒤 바깥 요청 값 그대로(키 유무까지)' ); // phpcs:ignore WordPress.Security.NonceVerification -- 시험.
			$y = Fingerprint::freshly( static fn() => Fingerprint::extract( get_post( $page ) ) );
			assert_same( true, str_contains( (string) ( $x['texts']['out:body'] ?? '' ), 't14_mod=list' ), '재현 조건 — 첫 고정 렌더 = 첫 호출이 키를 쓴 화면(쪽 링크 t14_mod=list)' );
			assert_same( $x, $y, '한 요청 안 두 번째 고정 렌더 = 첫 렌더와 같은 지문' );
			assert_same( $before, array( $_GET, $_POST, $_REQUEST ), '두 번째 고정 렌더 뒤도 바깥 요청 값 그대로' ); // phpcs:ignore WordPress.Security.NonceVerification -- 시험.
		} finally {
			kplant_t14_first_call_off( $filter );
			kplant_t6_cleanup( $page );
		}
	}
);

test(
	'수정 14 A+ b — 원장 REST 게시: 초안 저장(다른 요청) 뒤 첫 호출 static 이 처음인 요청에서 원장이 게시 → 승인 지문(그 요청 첫 고정 렌더)과 같은 요청의 확인 렌더가 같다 → 저장 기록 3·해제 기록 없음 / 그 뒤 새 요청 공개 응답(첫 호출 = 바깥 본문) 111',
	function () {
		$page   = 0;
		$filter = null;
		try {
			list( $page, $filter ) = kplant_t14_first_call_publish( 'T14_FIRST_B' );
			$director              = (int) get_user_by( 'login', 'director1' )->ID;
			assert_same( array( $director, '2026-11-17' ), kplant_t11_raw_review( $page ), '원장 REST 게시 → 저장 기록 3' );
			assert_same( array(), kplant_t12_lapse_parts( $page ), '원장 REST 게시 → 해제 기록 없음' );
			$filter = kplant_t14_first_call_request( $filter, 'T14_FIRST_B', $page );
			$html   = kplant_t12_view( $page );
			assert_same( true, str_contains( $html, 't14_mod=list' ), '재현 조건 — 공개 화면 첫 호출(바깥 본문)이 키를 쓴 화면' );
			kplant_t12_assert_shown( $html, '그 뒤 새 요청 공개 응답' );
			assert_same( array( $director, '2026-11-17' ), kplant_t11_raw_review( $page ), '공개 응답 뒤 기록 그대로' );
		} finally {
			kplant_t14_first_call_off( $filter );
			kplant_t6_cleanup( $page );
		}
	}
);

test(
	'수정 14 A+ c·d·e — 원장 승인된 첫 호출 static 페이지: c 지문 캐시 지운 새 요청의 원장 편집 패널 GET ?context=edit(본문 content.rendered 가 먼저 — 첫 호출이 바깥 흐름에서 키를 쓴다 → 그 키도 끈끈한 키) → 검토 값 = 원장·저장 기록 3·해제 없음 / d 캐시 지운 새 요청 익명 REST — 본문 먼저(REST 단건)·검토 먼저(verifiedReview → 그 뒤 REST 단건) 두 순서 모두 응답 검토 값 = 원장(계산이 맞다)·기록 3 / e 방문자가 직접 준 키(?t14_mod=document — 요청이 가져온 키는 끈끈한 키가 아니다) 공개 응답 → 그 응답만 닫힘 000·기록 3·해제 없음 → 깨끗한 새 요청 111',
	function () {
		$page   = 0;
		$filter = null;
		try {
			list( $page, $filter ) = kplant_t14_first_call_publish( 'T14_FIRST_C' );
			$director              = (int) get_user_by( 'login', 'director1' )->ID;
			$approved              = array( $director, '2026-11-17' );
			assert_same( $approved, kplant_t11_raw_review( $page ), '준비 — 원장 REST 게시 → 저장 기록 3' );
			$same = static function ( string $label ) use ( $page, $approved ): void {
				assert_same( $approved, kplant_t11_raw_review( $page ), "$label · 저장 기록 3·검토일 그대로" );
				assert_same( array(), kplant_t12_lapse_parts( $page ), "$label · 해제 기록 없음" );
			};

			$filter = kplant_t14_first_call_request( $filter, 'T14_FIRST_C', $page );
			$edit   = kplant_t6_rest_req_as( 'director1', 'GET', "/wp/v2/pages/$page", array( 'context' => 'edit' ) )->get_data();
			assert_same( true, str_contains( (string) ( $edit['content']['rendered'] ?? '' ), 't14_mod=list' ), 'c 재현 조건 — 본문(content.rendered)이 먼저 그려져 첫 호출이 바깥 흐름에서 키를 썼다' );
			assert_same( $approved, array( $edit['kplant_review']['by'] ?? null, $edit['kplant_review']['at'] ?? null ), 'c 원장 편집 패널(본문 먼저) · 검토 값 = 원장' );
			$same( 'c 원장 편집 패널(본문 먼저)' );

			$filter = kplant_t14_first_call_request( $filter, 'T14_FIRST_C', $page );
			$meta   = kplant_t12_rest_anon( "/wp/v2/pages/$page" )->get_data()['meta'] ?? array();
			assert_same( $approved, array( $meta['kplant_reviewed_by'] ?? null, $meta['kplant_reviewed_at'] ?? null ), 'd 익명 REST(본문 먼저) · 응답 검토 값 = 원장' );
			$same( 'd 익명 REST(본문 먼저)' );

			$filter = kplant_t14_first_call_request( $filter, 'T14_FIRST_C', $page );
			$user0  = get_current_user_id();
			wp_set_current_user( 0 );
			try {
				$first = PageMeta::verifiedReview( $page );
			} finally {
				wp_set_current_user( $user0 );
			}
			assert_same( $approved, $first, 'd 익명 검토 먼저(verifiedReview — 첫 호출이 고정 렌더 안) · 검토 값 = 원장' );
			$meta = kplant_t12_rest_anon( "/wp/v2/pages/$page" )->get_data()['meta'] ?? array();
			assert_same( $approved, array( $meta['kplant_reviewed_by'] ?? null, $meta['kplant_reviewed_at'] ?? null ), 'd 익명 검토 먼저 → 같은 요청 REST 단건(본문 뒤) · 응답 검토 값 = 원장' );
			$same( 'd 익명 검토 먼저' );

			$filter = kplant_t14_first_call_request( $filter, 'T14_FIRST_C', $page );
			$html   = kplant_t12_view( $page, '', array(), array( 't14_mod' => 'document' ) );
			assert_same( true, str_contains( $html, 'T14 첫 호출 글 보기' ), 'e 재현 조건 — 방문자가 준 키(?t14_mod=document)로 다른 화면' );
			kplant_t12_assert_hidden( $html, 'e 방문자가 준 키 공개 응답 — 그 응답만 닫힘' );
			$same( 'e 방문자가 준 키 공개 응답 뒤' );

			$filter = kplant_t14_first_call_request( $filter, 'T14_FIRST_C', $page );
			kplant_t12_assert_shown( kplant_t12_view( $page ), '끝 — 깨끗한 새 요청 공개 응답' );
		} finally {
			kplant_t14_first_call_off( $filter );
			kplant_t6_cleanup( $page );
		}
	}
);

// ── 수정 15(Codex 재확인 11 C11-1·C11-2 — 코디네이터 Ruling 1~3) ─────────────────────────────────
// 원칙: 정규화(순서 바꾸기·합치기)는 받는 쪽(PHP·브라우저)이 같은 뜻으로 읽는 것끼리만 한다. 확실하지 않으면 바꾸지 않는다(다른 지문 = 닫힌 쪽).

/** 링크 하나를 그린 정규화 추출물. */
function kplant_t15_link( string $href ): string {
	return Fingerprint::normalize( '<p>글</p><a href="' . esc_attr( $href ) . '">링크</a>' );
}

/** 같은 밀도 후보를 둔 img(또는 source) 하나를 그린 정규화 추출물(src 없음 — Codex srcset-render11 과 같은 모양). */
function kplant_t15_srcset( string $srcset, string $tag = 'img' ): string {
	return Fingerprint::normalize( '<p>글</p><' . $tag . ' srcset="' . esc_attr( $srcset ) . '" alt="같은 밀도">' );
}

/** Codex urls11 의 23쌍 주소(이름 말뭉치가 쓴다). @return array<string, array{0: string, 1: string}> */
function kplant_t15_codex_pairs(): array {
	return array(
		'case'            => array( '/x?A=1&a=2', '/x?a=2&A=1' ),
		'double-encoding' => array( '/x?a%255B=1&a%5B=2', '/x?a%5B=2&a%255B=1' ),
		'plus-space'      => array( '/x?a+b=1&a%20b=2', '/x?a%20b=2&a+b=1' ),
		'plus-literal'    => array( '/x?a+b=1&a%2Bb=2', '/x?a%2Bb=2&a+b=1' ),
		'leading-space'   => array( '/x?%20a=1&a=2', '/x?a=2&%20a=1' ),
		'nul'             => array( '/x?a%00z=1&a=2', '/x?a=2&a%00z=1' ),
		'nested'          => array( '/x?a[b]=1&a[c]=2', '/x?a[c]=2&a[b]=1' ),
		'array-scalar'    => array( '/x?a[]=1&a=2', '/x?a=2&a[]=1' ),
		'empty-name'      => array( '/x?=1&a=2', '/x?a=2&=1' ),
		'double-amp'      => array( '/x?a=1&&a=2', '/x?&a=2&a=1' ),
		'semicolon'       => array( '/x?a=1&b;a=2', '/x?b;a=2&a=1' ),
		'open-bracket'    => array( '/x?a[=1&a_=2', '/x?a_=2&a[=1' ),
		'open-name'       => array( '/x?a[b=1&a_b=2', '/x?a_b=2&a[b=1' ),
		'open-space'      => array( '/x?a[ b=1&a__b=2', '/x?a__b=2&a[ b=1' ),
		'bracket-spaces'  => array( '/x?a [=1&a__=2', '/x?a__=2&a [=1' ),
		'dot'             => array( '/x?a.b=1&a_b=2', '/x?a_b=2&a.b=1' ),
		'array-encoded'   => array( '/x?a[]=1&a%5B%5D=2', '/x?a%5B%5D=2&a[]=1' ),
		'encoded-name'    => array( '/x?a=1&%61=2', '/x?%61=2&a=1' ),
		'invalid-inner'   => array( '/x?a[b][=1&a[b]_=2', '/x?a[b]_=2&a[b][=1' ),
		'leading-tab'     => array( '/x?%09a=1&a=2', '/x?a=2&%09a=1' ),
		'mixed-array'     => array( '/x?a[b]=1&a[]=2', '/x?a[]=2&a[b]=1' ),
		'fragment'        => array( '/x#part?b=2&a=1', '/x#part?a=1&b=2' ),
		'kboard'          => array( '/board?uid=3&mod=document', '/board?mod=document&uid=3' ),
	);
}

/** Codex 4쌍(짝 없는 [ 별칭 — 이 서버 parse_str 는 같은 변수, 순서를 바꾸면 값이 2↔1). */
function kplant_t15_four(): array {
	return array(
		'a[ ↔ a_'     => array( '/x?a[=1&a_=2', '/x?a_=2&a[=1' ),
		'a[b ↔ a_b'   => array( '/x?a[b=1&a_b=2', '/x?a_b=2&a[b=1' ),
		'a[ b ↔ a__b' => array( '/x?a[ b=1&a__b=2', '/x?a__b=2&a[ b=1' ),
		'a [ ↔ a__'   => array( '/x?a [=1&a__=2', '/x?a__=2&a [=1' ),
	);
}

/** 이 서버 parse_str 가 "{이름}=1" 에서 만드는 최상위 변수 이름(변수를 만들지 않으면 null). */
function kplant_t15_php_top( string $name ): ?string {
	parse_str( $name . '=1', $parsed );
	$keys = array_keys( $parsed );
	return array() === $keys ? null : (string) $keys[0];
}

test(
	'수정 15 C11-1 정규화(Codex urls11 — 짝 없는 [ 별칭) — 정렬 열쇠 = 이름 한 번 디코딩(+ = 공백)·앞 공백 지움·NUL 뒤 자름·[·_·공백·. 중 처음 나오는 글자 앞까지·소문자: Codex 4쌍(a[↔a_ · a[b↔a_b · a[ b↔a__b · a [↔a__ — 이 서버 parse_str 는 같은 변수, 값이 2↔1)은 다른 지문 / 지킴 — KBoard uid·mod 순서(우리 사이트)는 같은 지문, C10-1 6쌍(%61·a%5B%5D·스칼라/배열·점/밑줄·조각 뒤 ?·바깥 주소 순서)은 다른 지문',
	function () {
		foreach ( kplant_t15_four() as $label => list( $x, $y ) ) {
			parse_str( (string) wp_parse_url( $x, PHP_URL_QUERY ), $px );
			parse_str( (string) wp_parse_url( $y, PHP_URL_QUERY ), $py );
			assert_same( false, $px == $py, "재현 조건($label) — 이 서버 parse_str 결과가 다르다 " . wp_json_encode( array( $px, $py ) ) ); // phpcs:ignore Universal.Operators.StrictComparisons -- 값 비교(배열 순서 무관).
			assert_same( false, kplant_t15_link( $x ) === kplant_t15_link( $y ), "다른 지문(Codex $label) — $x ↔ $y" );
		}
		$six = array(
			'인코딩 이름 a ↔ %61'     => array( '/x?a=1&%61=2', '/x?%61=2&a=1' ),
			'배열 이름 a[] ↔ a%5B%5D' => array( '/x?a[]=1&a%5B%5D=2', '/x?a%5B%5D=2&a[]=1' ),
			'스칼라 ↔ 배열'           => array( '/x?a[]=1&a=2', '/x?a=2&a[]=1' ),
			'점 ↔ 밑줄'               => array( '/x?a.b=1&a_b=2', '/x?a_b=2&a.b=1' ),
			'조각 뒤 ?'               => array( '/x#part?b=2&a=1', '/x#part?a=1&b=2' ),
			'바깥 주소 쿼리 순서'     => array( 'https://example.org/x?b=2&a=1', 'https://example.org/x?a=1&b=2' ),
		);
		foreach ( $six as $label => list( $x, $y ) ) {
			assert_same( false, kplant_t15_link( $x ) === kplant_t15_link( $y ), "다른 지문(C10-1 지킴 $label) — $x ↔ $y" );
		}
		assert_same( kplant_t15_link( home_url( '/board?uid=3&mod=document' ) ), kplant_t15_link( home_url( '/board?mod=document&uid=3' ) ), '같은 지문(KBoard uid·mod 순서 — 우리 사이트 절대 주소)' );
		assert_same( kplant_t15_link( '/board?uid=3&mod=document' ), kplant_t15_link( '/board?mod=document&uid=3' ), '같은 지문(KBoard uid·mod 순서 — 상대 주소)' );
		$kept = kplant_t15_link( '/x?b=0&a_=2&a[=1' );
		assert_same( true, str_contains( $kept, '/x?a_=2&a[=1&b=0' ), '정규화 결과 — 열쇠 a 끼리는 원래 순서, 다른 열쇠는 열쇠순(' . $kept . ')' );
	}
);

test(
	'수정 15 C11-1 성질 — 이름 말뭉치(Codex 23쌍의 이름 + a·A·_·.·공백·[·]·%5B·%00·+·%2B 의 1~3개 조합)에서 이 서버 parse_str 의 최상위 변수가 같은 두 이름은 언제나 정렬 열쇠도 같다(열쇠가 다르면 PHP 변수가 다르다 — 그 둘의 순서를 바꿔도 뜻이 같다) · 같은 변수 무리마다 서로 다른 두 이름의 순서를 바꾼 주소는 다른 지문',
	function () {
		$key    = new ReflectionMethod( Fingerprint::class, 'queryKey' );
		$tokens = array( 'a', 'A', '_', '.', ' ', '[', ']', '%5B', '%00', '+', '%2B' );
		$names  = array();
		foreach ( kplant_t15_codex_pairs() as list( $x, $y ) ) {
			foreach ( array( $x, $y ) as $u ) {
				$q = (string) wp_parse_url( $u, PHP_URL_QUERY );
				foreach ( '' === $q ? array() : explode( '&', $q ) as $pair ) {
					$names[] = explode( '=', $pair, 2 )[0];
				}
			}
		}
		$codex = count( array_unique( $names ) );
		$level = array( '' );
		for ( $len = 1; $len <= 3; $len++ ) {
			$next = array();
			foreach ( $level as $prefix ) {
				foreach ( $tokens as $t ) {
					$next[]  = $prefix . $t;
					$names[] = $prefix . $t;
				}
			}
			$level = $next;
		}
		$names  = array_values( array_unique( $names ) );
		$groups = array();
		$none   = 0;
		foreach ( $names as $name ) {
			$top = kplant_t15_php_top( $name );
			if ( null === $top ) {
				++$none;
				continue;
			}
			$groups[ $top ][] = $name;
		}
		$bad = array();
		foreach ( $groups as $top => $members ) {
			$keys = array_values( array_unique( array_map( static fn( string $n ): string => (string) $key->invoke( null, $n . '=1' ), $members ) ) );
			if ( count( $keys ) > 1 ) {
				$bad[] = wp_json_encode( array( 'php' => (string) $top, 'names' => array_slice( $members, 0, 6 ), 'keys' => array_slice( $keys, 0, 6 ) ), JSON_UNESCAPED_UNICODE );
			}
		}
		$size = 'Codex 이름 ' . $codex . ' + 조합 → 말뭉치 ' . count( $names ) . ' · 변수 무리 ' . count( $groups ) . ' · 변수 없음 ' . $none;
		assert_same( true, count( $names ) >= 1400, "말뭉치 크기($size)" );
		assert_same( array(), array_slice( $bad, 0, 5 ), 'PHP 변수가 같은데 열쇠가 다른 무리 ' . count( $bad ) . "개($size)" );
		$checked = 0;
		foreach ( $groups as $top => $members ) {
			if ( count( $members ) < 2 ) {
				continue;
			}
			list( $m1, $m2 ) = $members;
			$x = "/x?$m1=1&$m2=2";
			$y = "/x?$m2=2&$m1=1";
			assert_same( false, kplant_t15_link( $x ) === kplant_t15_link( $y ), "같은 PHP 변수 $top 의 두 이름 순서 바꿈 → 다른 지문 — $x ↔ $y" );
			++$checked;
		}
		assert_same( true, $checked > 10, "정규화 표본 무리 수 = $checked($size)" );
	}
);

test(
	'수정 15 C11-1 A(Codex collision11-public 재현) — 직원 원천(자기 공지 발췌)의 링크를 승인 페이지 본문에 그리는 확장: Codex 4쌍마다 원장 승인 → 공개 111 → 직원이 짝 없는 [ 별칭의 순서만 바꿈(이 서버 PHP 값 2↔1 — 목적지가 다름) → 바로 다음 공개 000 · 저장 기록 그대로 · 승인 계산(새로)도 out:body 다름',
	function () {
		$notice = 0;
		$link   = static function ( $html ) use ( &$notice ) {
			if ( $notice <= 0 || ! kplant_t12_on( 'T15_LINK_PAGE' ) ) {
				return $html;
			}
			return $html . '<p><a href="' . esc_attr( (string) get_post_field( 'post_excerpt', $notice ) ) . '">T15 선택 링크</a></p>';
		};
		add_filter( 'the_content', $link );
		try {
			foreach ( kplant_t15_four() as $label => list( $x, $y ) ) {
				$page = 0;
				try {
					$notice  = kplant_t12_staff_notice( "T15 링크 원천 $label" );
					$excerpt = static function ( string $href ) use ( &$notice, $label ): void {
						$u = kplant_t6_rest_req_as( 'staff1', 'POST', "/wp/v2/posts/$notice", array( 'excerpt' => $href ) );
						assert_same( 200, $u->get_status(), "직원 — 자기 공지 발췌($label) $href" );
					};
					$excerpt( $x );
					$page     = kplant_t10_publish( kplant_t12_paragraph( '원장 확인 본문 T15_LINK_PAGE' ) );
					$approved = array( get_user_by( 'login', 'director1' )->ID, '2026-11-17' );
					assert_same( $approved, kplant_t11_raw_review( $page ), "원장 승인($label)" );
					$v = kplant_t12_view( $page );
					assert_same( true, str_contains( $v, 'T15 선택 링크' ), "재현 조건($label) — 승인 페이지 본문에 직원 원천 링크" );
					kplant_t12_assert_shown( $v, "승인 직후 익명($label)" );
					$excerpt( $y );
					$v = kplant_t12_view( $page );
					assert_same( true, str_contains( $v, str_replace( '&', '&#038;', $y ) ) || str_contains( $v, esc_attr( $y ) ), "재현 조건($label) — 바뀐 링크가 승인 페이지 본문에" );
					kplant_t12_assert_hidden( $v, "순서만 바꾼 별칭($label — PHP 값 2↔1) — 바로 다음 공개" );
					assert_same( $approved, kplant_t11_raw_review( $page ), "공개 응답은 저장 기록을 바꾸지 않는다($label — 수정 13)" );
					$fresh = Fingerprint::freshly( static fn(): array => Seal::diff( get_post( $page ) ) );
					assert_same( true, in_array( 'out:body', $fresh, true ), "승인 계산(새로)도 out:body 다름($label — 실제 " . implode( ',', $fresh ) . ')' );
				} finally {
					kplant_t6_cleanup( $page, $notice );
					$notice = 0;
				}
			}
		} finally {
			remove_filter( 'the_content', $link );
		}
	}
);

test(
	'수정 15 C11-2 정규화(Codex srcset11) — srcset 은 후보 순서를 바꾸지 않는다(HTML 표준 해석: 주소 = 공백 아닌 글자의 연속·주소 끝 쉼표는 뗌·설명자는 괄호 밖 다음 쉼표까지): A/B 같은 1x 순서·w 후보 순서·A,B 1x(주소 1개) ↔ A, B 1x(후보 2개)·picture source 후보 순서는 다른 지문 / 공백만 다름·쉼표 앞뒤 공백·http/https 는 같은 지문 / 해석이 이상하면(괄호·쉼표 두 번) 값을 그대로',
	function () {
		$differ = array(
			'Codex A/B 같은 1x 순서'               => array( '/qa/a.svg 1x, /qa/b.svg 1x', '/qa/b.svg 1x, /qa/a.svg 1x' ),
			'w 후보 순서'                          => array( '/u/a-300.png 300w, /u/a.png 1000w', '/u/a.png 1000w, /u/a-300.png 300w' ),
			'A,B 1x(주소 1개) ↔ A, B 1x(후보 2개)' => array( '/qa/a.svg,/qa/b.svg 1x', '/qa/a.svg, /qa/b.svg 1x' ),
			'A,B ↔ A, B(설명자 없음)'              => array( '/qa/a.svg,/qa/b.svg', '/qa/a.svg, /qa/b.svg' ),
			'설명자'                               => array( '/qa/a.svg 1x', '/qa/a.svg 2x' ),
			'괄호(해석 이상 — 그대로)'             => array( '/qa/a.svg 1x(q, /qa/b.svg 2x)', '/qa/a.svg 1x(q,/qa/b.svg 2x)' ),
			'쉼표 두 번(해석 이상 — 그대로)'       => array( '/qa/a.svg 1x,, /qa/b.svg 2x', '/qa/a.svg 1x, /qa/b.svg 2x' ),
			'주소 안 쉼표(쿼리 정렬 뒤 끝) ↔ 후보 경계' => array( '/x?b=1,&a=2 1x', '/x?a=2&b=1, 1x' ),
			'해석 이상한 값 ↔ 정규화한 값과 같은 글자' => array( '/x?b=1,&a=2, /y', '/x?a=2&b=1\\,, /y' ),
		);
		foreach ( $differ as $label => list( $x, $y ) ) {
			assert_same( false, kplant_t15_srcset( $x ) === kplant_t15_srcset( $y ), "다른 지문($label) — $x ↔ $y" );
		}
		assert_same( false, kplant_t15_srcset( '/qa/a.svg 1x, /qa/b.svg 1x', 'source' ) === kplant_t15_srcset( '/qa/b.svg 1x, /qa/a.svg 1x', 'source' ), '다른 지문(picture source 후보 순서)' );
		$same = array(
			'공백만'            => array( '/qa/a.svg 1x, /qa/b.svg 2x', "  /qa/a.svg\t 1x ,\n/qa/b.svg   2x  " ),
			'쉼표 앞뒤 공백'    => array( '/qa/a.svg 1x,/qa/b.svg 2x', '/qa/a.svg 1x , /qa/b.svg 2x' ),
			'http/https'        => array( 'http://x.test/u/a.png 1x, http://x.test/u/b.png 2x', 'https://x.test/u/a.png 1x, https://x.test/u/b.png 2x' ),
			'주소 끝 쉼표 하나' => array( '/qa/a.svg, /qa/b.svg 2x', '/qa/a.svg,  /qa/b.svg 2x' ),
		);
		foreach ( $same as $label => list( $x, $y ) ) {
			assert_same( kplant_t15_srcset( $x ), kplant_t15_srcset( $y ), "같은 지문($label) — $x ↔ $y" );
		}
		$kept = kplant_t15_srcset( '/qa/b.svg 1x, /qa/a.svg 1x' );
		assert_same( true, str_contains( $kept, '[/qa/b.svg 1x, /qa/a.svg 1x]' ), '정규화 결과 — 원래 순서(' . $kept . ')' );
	}
);

test(
	'수정 15 C11-2 A(Codex srcset-render11 재현) — 직원 원천(자기 글 본문)을 승인 페이지 본문 img srcset(esc_attr)에 그리는 확장: 원장 승인(A 1x, B 1x) → 공개 111 → 직원이 공백만 바꿈 111 → 직원이 B 1x, A 1x(브라우저가 고르는 그림이 다름) → 바로 다음 공개 000 · 저장 기록 그대로 · 승인 계산(새로)도 out:body 다름',
	function () {
		$source = 0;
		$page   = 0;
		$img    = static function ( $html ) use ( &$source ) {
			if ( $source <= 0 || ! kplant_t12_on( 'T15_SRCSET_PAGE' ) ) {
				return $html;
			}
			return $html . '<img id="t15-live-image" alt="T15 같은 밀도" srcset="' . esc_attr( (string) get_post_field( 'post_content', $source ) ) . '">';
		};
		add_filter( 'the_content', $img, 12 );
		try {
			$write = static function ( string $srcset ) use ( &$source ): void {
				$r = kplant_t6_rest_req_as( 'staff1', 'POST', "/wp/v2/posts/$source", array( 'content' => $srcset ) );
				assert_same( 200, $r->get_status(), "직원 — 자기 공지 본문 $srcset" );
			};
			$source = kplant_t12_staff_notice( 'T15 직원 그림 선택' );
			$write( '/qa8/srcset-a15.svg 1x, /qa8/srcset-b15.svg 1x' );
			$page     = kplant_t10_publish( kplant_t12_paragraph( '원장 확인 본문 T15_SRCSET_PAGE' ) );
			$approved = array( get_user_by( 'login', 'director1' )->ID, '2026-11-17' );
			assert_same( $approved, kplant_t11_raw_review( $page ), '원장 승인' );
			$v = kplant_t12_view( $page );
			assert_same( true, str_contains( $v, 'srcset="/qa8/srcset-a15.svg 1x, /qa8/srcset-b15.svg 1x"' ), '재현 조건 — 승인 페이지 본문 img srcset 에 직원 원천' );
			kplant_t12_assert_shown( $v, '승인 직후 익명' );
			$write( "/qa8/srcset-a15.svg  1x ,\t/qa8/srcset-b15.svg 1x" );
			kplant_t12_assert_shown( kplant_t12_view( $page ), '공백만 다름 — 111' );
			$write( '/qa8/srcset-b15.svg 1x, /qa8/srcset-a15.svg 1x' );
			$v = kplant_t12_view( $page );
			assert_same( true, str_contains( $v, 'srcset="/qa8/srcset-b15.svg 1x, /qa8/srcset-a15.svg 1x"' ), '재현 조건 — 바뀐 후보 순서(B 먼저)가 승인 페이지 본문에' );
			kplant_t12_assert_hidden( $v, '같은 1x 후보 순서 바뀜(브라우저가 B 를 고름) — 바로 다음 공개' );
			assert_same( $approved, kplant_t11_raw_review( $page ), '공개 응답은 저장 기록을 바꾸지 않는다(수정 13)' );
			$fresh = Fingerprint::freshly( static fn(): array => Seal::diff( get_post( $page ) ) );
			assert_same( true, in_array( 'out:body', $fresh, true ), '승인 계산(새로)도 out:body 다름(실제 ' . implode( ',', $fresh ) . ')' );
		} finally {
			remove_filter( 'the_content', $img, 12 );
			kplant_t6_cleanup( $page, $source );
		}
	}
);

test(
	'수정 15 C11-2 지킴 — 워드프레스 미디어 이미지(실제 첨부 1000×500 → 하위 크기 srcset 을 워드프레스가 만든다) 본문 core/image 를 원장이 게시: 정렬을 뺀 뒤에도 승인 계산과 공개 응답(익명·로그인 직원·원장)·익명 REST·편집 패널이 같다 → 공개 111 · 검토 값 = 원장 · 저장 기록 그대로',
	function () {
		$att  = kplant_t7_image( 'staff1', kplant_t10_name( 't15media' ), 1000, 500 );
		$page = 0;
		try {
			$page     = kplant_t10_publish( kplant_t10_image_block( $att ) . kplant_t12_paragraph( '원장 확인 본문 T15 미디어' ) );
			$approved = array( get_user_by( 'login', 'director1' )->ID, '2026-11-17' );
			assert_same( $approved, kplant_t11_raw_review( $page ), '원장 승인' );
			$v = kplant_t12_view( $page );
			assert_same( 1, (int) preg_match( '~<img[^>]*\bsrcset="([^"]+)"~', $v, $m ), '재현 조건 — 워드프레스가 본문 그림에 srcset 을 만든다' );
			assert_same( true, substr_count( $m[1], ',' ) >= 1, '재현 조건 — srcset 후보 2개 이상(' . $m[1] . ')' );
			kplant_t12_assert_shown( $v, '익명' );
			kplant_t12_assert_shown( kplant_t12_view( $page, 'staff1' ), '로그인 직원' );
			kplant_t12_assert_shown( kplant_t12_view( $page, 'director1' ), '로그인 원장' );
			$meta = kplant_t12_rest_anon( "/wp/v2/pages/$page" )->get_data()['meta'] ?? array();
			assert_same( $approved, array( (int) ( $meta['kplant_reviewed_by'] ?? 0 ), (string) ( $meta['kplant_reviewed_at'] ?? '' ) ), '익명 REST · 검토 값 = 원장' );
			$edit = kplant_t6_rest_req_as( 'director1', 'GET', "/wp/v2/pages/$page", array( 'context' => 'edit' ) );
			assert_same( $approved[0], (int) ( $edit->get_data()['kplant_review']['by'] ?? -1 ), '원장 편집 패널(승인 계산) · 검토 값 = 원장' );
			assert_same( array(), Fingerprint::freshly( static fn(): array => Seal::diff( get_post( $page ) ) ), '승인 계산(새로) — 다른 조각 없음' );
			assert_same( $approved, kplant_t11_raw_review( $page ), '저장 기록 그대로' );
		} finally {
			kplant_t6_cleanup( $page, $att );
		}
	}
);

test(
	'수정 15 Ruling 3 이어 붙이기(합치기) — 정규화 추출물의 줄·칸 경계가 다른 출력을 같은 문자열로 합치지 않는다: 글자 줄 ↔ 링크·img·표 줄(a /evil · img … · / · |), img 칸(src ↔ srcset ↔ alt), video 칸(src ↔ poster), source 칸, 링크 주소 안 줄바꿈 ↔ 다음 줄 → 다른 지문 / 보통 출력(한글 글자·img src·srcset·alt·바깥 링크·표)은 형식 그대로(옛 승인 지문 유지)',
	function () {
		$n      = static fn( string $html ): string => Fingerprint::normalize( $html );
		$differ = array(
			'글자 a /evil ↔ 그림을 감싼 링크'   => array( '<p>a /evil</p><img src="/i.png" alt="">', '<a href="/evil"><img src="/i.png" alt=""></a>' ),
			'글자 a /evil ↔ 빈 링크'            => array( '<p>a /evil</p><p><a href="/q">이어서</a></p>', '<a href="/evil"></a><p><a href="/q">이어서</a></p>' ),
			'글자 img … ↔ 그림'                 => array( '<p>img /i.png [] alt=</p><a href="/q">x</a>', '<img src="/i.png"><a href="/q">x</a>' ),
			'글자 / ↔ 표 줄'                    => array( '<table><tr><td>x</td></tr></table>', '<p>/</p><table><td>x</td></table>' ),
			'글자 | ↔ 표 칸'                    => array( '<p>|</p><a href="/q">x</a>', '<td></td><a href="/q">x</a>' ),
			'글자 \\a /evil ↔ 글자 a /evil'     => array( '<p>\\a /evil</p>', '<p>a /evil</p>' ),
			'img 칸 srcset ↔ alt'               => array( '<img src="/x" srcset="/y" alt="z] alt=w">', '<img src="/x" srcset="/y] alt=z" alt="w">' ),
			'img 칸 src ↔ srcset'               => array( '<img src="/x [/y" srcset="" alt="">', '<img src="/x" srcset="/y [" alt="">' ),
			'img 칸 src(공백 [) ↔ 이상한 srcset' => array( '<img src="/x [,/y" alt="">', '<img src="/x" srcset="/y [" alt="">' ),
			'img 칸 이상한 srcset(] alt=) ↔ alt' => array( '<img src="/x" srcset="/y 0w] alt=z" alt="w">', '<img src="/x" srcset="/y 0w" alt="z] alt=w">' ),
			'video 칸 src ↔ poster'             => array( '<video src="/a b" poster="/c"></video>', '<video src="/a" poster="b /c"></video>' ),
			'source 칸 src ↔ srcset'            => array( '<source src="/a [/b]" srcset="">', '<source src="/a" srcset="/b] [">' ),
			'링크 주소 안 줄바꿈 ↔ 다음 표 칸' => array( '<a href="/x&#10;|">t</a>', '<a href="/x"></a><td>t</td>' ),
		);
		foreach ( $differ as $label => list( $x, $y ) ) {
			assert_same( false, $n( $x ) === $n( $y ), "다른 지문($label) — " . wp_json_encode( array( $n( $x ), $n( $y ) ), JSON_UNESCAPED_UNICODE ) );
		}
		$plain = '<p>원장 <strong>확인</strong> 본문</p><img src="http://x.test/u/a.png" srcset="http://x.test/u/a-300x150.png 300w, http://x.test/u/a.png 1000w" alt="그림"><p><a href="https://x.test/p/?b=1&amp;a=2">링크</a></p><table><tr><td>가</td><td>나</td></tr></table><video src="/u/v.mp4" poster="/u/p.png"></video>';
		// 수정 17 Ruling 10: 보통 출력도 바뀐다(다시 고정) — 링크 끝 ⟪/a⟫·표 구조 ⟪table⟫⟪tbody⟫…⟪/tbody⟫⟪/table⟫(O-7), 인라인 줄(img·a) 앞뒤 실제 공백이 글자 줄 끝·앞
		// 공백으로 남는다(O-6 — 블록 경계는 수정 10 그대로 공백 하나: "본문 " 은 </p> 경계, " " 줄은 img 와 다음 문단 링크 사이 경계). 형식 번호 2 유지(운영 전).
		assert_same(
			"원장 확인 본문 \nimg //x.test/u/a.png [//x.test/u/a-300x150.png 300w, //x.test/u/a.png 1000w] alt=그림\n \na //x.test/p/?b=1&a=2\n링크⟪/a⟫⟪table⟫⟪tbody⟫\n/\n|\n가\n|\n나⟪/tbody⟫ ⟪/table⟫\nvideo /u/v.mp4 /u/p.png",
			$n( $plain ),
			'보통 출력 형식(수정 17 에서 다시 고정)'
		);
	}
);

test(
	'수정 15 Ruling 3 A — 직원 원천(자기 공지 본문 — 직원 KSES 를 거친 HTML)을 승인 페이지 본문에 그리는 확장: 원장 승인(공지 본문 글자 "a /evil" 다음에 원장 링크) → 공개 111 → 직원이 공지 본문을 빈 링크 <a href="/evil"></a> 로 바꿈(보이던 글자가 사라지고 링크가 생김) → 바로 다음 공개 000 · 저장 기록 그대로 · 승인 계산(새로)도 out:body 다름',
	function () {
		$notice = 0;
		$page   = 0;
		$body   = static function ( $html ) use ( &$notice ) {
			if ( $notice <= 0 || ! kplant_t12_on( 'T15_JOIN_PAGE' ) ) {
				return $html;
			}
			return $html . '<p><img src="/t15-prev.png" alt=""></p>' . (string) get_post_field( 'post_content', $notice ) . '<p><a href="/t15-next/">T15 이어서</a></p>';
		};
		add_filter( 'the_content', $body, 12 );
		try {
			$write = static function ( string $content ) use ( &$notice ): void {
				$r = kplant_t6_rest_req_as( 'staff1', 'POST', "/wp/v2/posts/$notice", array( 'content' => $content ) );
				assert_same( 200, $r->get_status(), "직원 — 자기 공지 본문 $content" );
			};
			$notice = kplant_t12_staff_notice( 'T15 이어 붙이기 원천' );
			$write( '<p>a /t15-evil/</p>' );
			$page     = kplant_t10_publish( kplant_t12_paragraph( '원장 확인 본문 T15_JOIN_PAGE' ) );
			$approved = array( get_user_by( 'login', 'director1' )->ID, '2026-11-17' );
			assert_same( $approved, kplant_t11_raw_review( $page ), '원장 승인' );
			$v = kplant_t12_view( $page );
			assert_same( true, str_contains( $v, '<p>a /t15-evil/</p>' ), '재현 조건 — 승인 페이지 본문에 직원 공지 글자' );
			kplant_t12_assert_shown( $v, '승인 직후 익명' );
			$write( '<a href="/t15-evil/"></a>' );
			$v = kplant_t12_view( $page );
			assert_same( true, str_contains( $v, '<a href="/t15-evil/"></a>' ) && ! str_contains( $v, '<p>a /t15-evil/</p>' ), '재현 조건 — 직원 KSES 를 거친 빈 링크가 글자 자리에' );
			kplant_t12_assert_hidden( $v, '보이던 글자가 빈 링크로 — 바로 다음 공개' );
			assert_same( $approved, kplant_t11_raw_review( $page ), '공개 응답은 저장 기록을 바꾸지 않는다(수정 13)' );
			$fresh = Fingerprint::freshly( static fn(): array => Seal::diff( get_post( $page ) ) );
			assert_same( true, in_array( 'out:body', $fresh, true ), '승인 계산(새로)도 out:body 다름(실제 ' . implode( ',', $fresh ) . ')' );
		} finally {
			remove_filter( 'the_content', $body, 12 );
			kplant_t6_cleanup( $page, $notice );
		}
	}
);

test(
	'수정 15 Ruling 3 대표 이미지 출력값(out:featured) 칸 — 대체 글·캡션 안 줄바꿈이 다음 칸과 섞이지 않는다: 대체 글 "x⏎caption=y"·캡션 "" ↔ 대체 글 "x"·캡션 "y⏎caption=" → 다른 지문 / 보통 값은 형식 그대로',
	function () {
		$att  = kplant_t7_image( 'staff1', kplant_t10_name( 't15feat' ), 40, 20 );
		$page = 0;
		try {
			$page = (int) kplant_t6_as( 'admin', static fn() => wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => kplant_t10_name( 't15feat' ) ) ) );
			update_post_meta( $page, '_thumbnail_id', $att );
			$featured = static function ( string $alt, string $caption ) use ( $att, $page ): string {
				update_post_meta( $att, '_wp_attachment_image_alt', $alt );
				kplant_t6_as( 'admin', static fn() => wp_update_post( array( 'ID' => $att, 'post_excerpt' => $caption ) ) );
				clean_post_cache( $att );
				return Fingerprint::featured( get_post( $page ) );
			};
			$x = $featured( "x\ncaption=y", '' );
			$y = $featured( 'x', "y\ncaption=" );
			assert_same( true, str_contains( $x, "x\ncaption=y" ) || str_contains( $x, 'x\ncaption=y' ), '재현 조건 — 대체 글 줄바꿈이 출력값에 (' . wp_json_encode( $x ) . ')' );
			assert_same( false, $x === $y, '다른 지문(대체 글 안 줄바꿈 ↔ 캡션) — ' . wp_json_encode( array( $x, $y ), JSON_UNESCAPED_UNICODE ) );
			$plain = $featured( '원장 확인 대체 글', '원장 확인 캡션' );
			assert_same( true, str_ends_with( $plain, "x20\nalt=원장 확인 대체 글\ncaption=원장 확인 캡션" ), '보통 값 형식 그대로(' . wp_json_encode( $plain, JSON_UNESCAPED_UNICODE ) . ')' );
		} finally {
			kplant_t6_cleanup( $page, $att );
		}
	}
);

// ── 수정 16(수정 15 관찰 O-1~O-5 — 코디네이터 Ruling 1~7) ─────────────────────────────────────────────
// 원칙: 태그·속성을 추출물에서 빼는 것도 그 값들을 모두 하나로 합치는 정규화다 → 링크·그림·불러오기 목적지와 글의 뜻을 바꾸는 표시는 넣는다.
// CSS 꾸밈·숨김(class·style 의 나머지·hidden·width/height·align·bgcolor·border·title)은 범위 밖(판정만). 새 칸·표시는 그 속성·태그가 있을 때만.

/** 두 HTML 의 정규화 추출물이 다르다(쌍마다 — 실패하면 두 추출물을 보여 준다). @param array<string, array{0: string, 1: string}> $pairs */
function kplant_t16_differ( array $pairs, string $what ): void {
	foreach ( $pairs as $label => list( $x, $y ) ) {
		$nx = Fingerprint::normalize( $x );
		$ny = Fingerprint::normalize( $y );
		assert_same( false, $nx === $ny, "$what 다른 지문($label) — " . wp_json_encode( array( $nx, $ny ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE ) );
	}
}

/** 두 HTML 의 정규화 추출물이 같다(공백만 다름·http↔https·받는 쪽이 같은 뜻으로 읽는 것). @param array<string, array{0: string, 1: string}> $pairs */
function kplant_t16_same( array $pairs, string $what ): void {
	foreach ( $pairs as $label => list( $x, $y ) ) {
		$nx = Fingerprint::normalize( $x );
		$ny = Fingerprint::normalize( $y );
		assert_same( $nx, $ny, "$what 같은 지문($label) — " . wp_json_encode( array( $x, $y ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE ) );
	}
}

/** 이미지 지도 하나(지도 이름 t16 — 그림 usemap #t16). */
function kplant_t16_map( string $area, string $img = '<img src="/t16/map.png" usemap="#t16" alt="지도">', string $name = 't16' ): string {
	return '<p>진료 안내 지도</p><map name="' . $name . '">' . $area . '</map>' . $img;
}

test(
	'수정 16 Ruling 1 정규화(O-4 — 지문에 안 들어가던 주소) — area href·shape·coords·alt·nohref·있음/없음·지도 안/밖, img·object usemap, map name·id, form action·method, button·input formaction(formmethod), input type=image src·alt, iframe srcdoc, SVG a·image·use·feImage href·xlink:href(SVG a 에 xlink:href 만), base href, meta refresh content, link href·rel, 옛 background 속성, style url()(따옴표·이스케이프·주석·괄호 문자열은 CSS 문법대로, 이상하면 값 그대로) → 다른 지문 / 공백만·http↔https·CSS 문법상 같은 주소 → 같은 지문 / url() 없는 style 은 넣지 않는다',
	function () {
		$area = static fn( string $attrs ): string => kplant_t16_map( '<area ' . $attrs . '>' );
		kplant_t16_differ(
			array(
				'area href'                     => array( $area( 'shape="rect" coords="0,0,10,10" href="/t16/a/" alt="진료"' ), $area( 'shape="rect" coords="0,0,10,10" href="/t16/b/" alt="진료"' ) ),
				'area shape'                    => array( $area( 'shape="rect" coords="0,0,10,10" href="/t16/a/"' ), $area( 'shape="circle" coords="0,0,10,10" href="/t16/a/"' ) ),
				'area coords'                   => array( $area( 'coords="0,0,10,10" href="/t16/a/"' ), $area( 'coords="0,0,20,20" href="/t16/a/"' ) ),
				'area alt'                      => array( $area( 'href="/t16/a/" alt="진료"' ), $area( 'href="/t16/a/" alt="예약"' ) ),
				'area alt 안 공백 ↔ 다음 칸'    => array( $area( 'href="/t16/a/" alt="진료 nohref"' ), $area( 'href="/t16/a/" alt="진료" nohref' ) ),
				'area alt 안 ⟫ ↔ 표시 끝'       => array( $area( 'href="/t16/a/" alt="진료⟫ 예약"' ), $area( 'href="/t16/a/" alt="진료"' ) . ' 예약' ),
				'area nohref 있음 ↔ 없음'       => array( $area( 'href="/t16/a/" nohref' ), $area( 'href="/t16/a/"' ) ),
				'area 있음 ↔ 없음'              => array( $area( 'href="/t16/a/"' ), kplant_t16_map( '' ) ),
				'area href 빈 값 ↔ 없음'        => array( $area( 'href=""' ), $area( '' ) ),
				'area 지도 밖 ↔ 지도 안'        => array( '<map name="t16"><area href="/t16/a/"></map><area href="/t16/b/"><img src="/m.png" usemap="#t16">', '<map name="t16"><area href="/t16/a/"><area href="/t16/b/"></map><img src="/m.png" usemap="#t16">' ),
				'map name'                      => array( kplant_t16_map( '<area href="/t16/a/">' ), kplant_t16_map( '<area href="/t16/a/">', '<img src="/t16/map.png" usemap="#t16" alt="지도">', 't17' ) ),
				'map id'                        => array( '<map id="t16"><area href="/t16/a/"></map>', '<map id="t17"><area href="/t16/a/"></map>' ),
				'img usemap'                    => array( kplant_t16_map( '<area href="/t16/a/">' ), kplant_t16_map( '<area href="/t16/a/">', '<img src="/t16/map.png" usemap="#t17" alt="지도">' ) ),
				'img usemap 있음 ↔ 없음'        => array( kplant_t16_map( '<area href="/t16/a/">' ), kplant_t16_map( '<area href="/t16/a/">', '<img src="/t16/map.png" alt="지도">' ) ),
				'object usemap'                 => array( '<object data="/t16/o.png" usemap="#t16"></object>', '<object data="/t16/o.png" usemap="#t17"></object>' ),
				'form action'                   => array( '<form action="/t16/a/"><button>보내기</button></form>', '<form action="/t16/b/"><button>보내기</button></form>' ),
				'form method'                   => array( '<form action="/t16/a/" method="get"><button>보내기</button></form>', '<form action="/t16/a/" method="post"><button>보내기</button></form>' ),
				'form 있음 ↔ 없음'              => array( '<form><button>보내기</button></form>', '<button>보내기</button>' ),
				'button formaction'             => array( '<form><button formaction="/t16/a/">보내기</button></form>', '<form><button formaction="/t16/b/">보내기</button></form>' ),
				'button formmethod'             => array( '<form><button formmethod="get">보내기</button></form>', '<form><button formmethod="post">보내기</button></form>' ),
				'input formaction'              => array( '<form><input type="submit" formaction="/t16/a/"></form>', '<form><input type="submit" formaction="/t16/b/"></form>' ),
				'input type=image src'          => array( '<form><input type="image" src="/t16/a.png" alt="보내기"></form>', '<form><input type="image" src="/t16/b.png" alt="보내기"></form>' ),
				'input type=image alt'          => array( '<form><input type="image" src="/t16/a.png" alt="보내기"></form>', '<form><input type="image" src="/t16/a.png" alt="예약"></form>' ),
				'iframe srcdoc'                 => array( '<iframe srcdoc="&lt;p&gt;가&lt;/p&gt;"></iframe>', '<iframe srcdoc="&lt;p&gt;나&lt;/p&gt;"></iframe>' ),
				'iframe srcdoc 있음 ↔ 없음'     => array( '<iframe src="/t16/f/" srcdoc="&lt;p&gt;가&lt;/p&gt;"></iframe>', '<iframe src="/t16/f/"></iframe>' ),
				'iframe srcdoc 끝 줄바꿈(pre)'  => array( '<iframe srcdoc="&lt;pre&gt;가&#10;&#10;"></iframe>', '<iframe srcdoc="&lt;pre&gt;가"></iframe>' ),
				'SVG a xlink:href'              => array( '<svg><a xlink:href="/t16/a/"><text>t</text></a></svg>', '<svg><a xlink:href="/t16/b/"><text>t</text></a></svg>' ),
				'SVG a xlink:href 만 ↔ 없음'    => array( '<svg><a xlink:href="/t16/a/"><text>t</text></a></svg>', '<svg><a><text>t</text></a></svg>' ),
				'SVG a href + xlink:href'       => array( '<svg><a href="/t16/a/" xlink:href="/t16/x/"><text>t</text></a></svg>', '<svg><a href="/t16/a/" xlink:href="/t16/y/"><text>t</text></a></svg>' ),
				'SVG image href'                => array( '<svg><image href="/t16/a.png"/></svg>', '<svg><image href="/t16/b.png"/></svg>' ),
				'SVG image xlink:href'          => array( '<svg><image xlink:href="/t16/a.png"/></svg>', '<svg><image xlink:href="/t16/b.png"/></svg>' ),
				'SVG use href'                  => array( '<svg><use href="/t16/s.svg#a"/></svg>', '<svg><use href="/t16/s.svg#b"/></svg>' ),
				'SVG use xlink:href'            => array( '<svg><use xlink:href="#a"/></svg>', '<svg><use xlink:href="#b"/></svg>' ),
				'SVG feImage href'              => array( '<svg><filter id="f"><feImage href="/t16/a.png"/></filter></svg>', '<svg><filter id="f"><feImage href="/t16/b.png"/></filter></svg>' ),
				'base href'                     => array( '<base href="/t16/a/"><p><a href="x">x</a></p>', '<base href="/t16/b/"><p><a href="x">x</a></p>' ),
				'base 있음 ↔ 없음'              => array( '<base href="/t16/a/"><p><a href="x">x</a></p>', '<p><a href="x">x</a></p>' ),
				'meta refresh content'          => array( '<meta http-equiv="refresh" content="0; url=/t16/a/">', '<meta http-equiv="refresh" content="0; url=/t16/b/">' ),
				'meta http-equiv'               => array( '<meta http-equiv="refresh" content="0; url=/t16/a/">', '<meta http-equiv="x-refresh" content="0; url=/t16/a/">' ),
				'link href'                     => array( '<link rel="stylesheet" href="/t16/a.css">', '<link rel="stylesheet" href="/t16/b.css">' ),
				'link rel'                      => array( '<link rel="stylesheet" href="/t16/a.css">', '<link rel="preload" href="/t16/a.css">' ),
				'table background'              => array( '<table background="/t16/a.png"><tr><td>가</td></tr></table>', '<table background="/t16/b.png"><tr><td>가</td></tr></table>' ),
				'td background'                 => array( '<table><tr><td background="/t16/a.png">가</td></tr></table>', '<table><tr><td background="/t16/b.png">가</td></tr></table>' ),
				'body background'               => array( '<body background="/t16/a.png"><p>가</p></body>', '<body background="/t16/b.png"><p>가</p></body>' ),
				'style url()'                   => array( '<p style="background-image:url(/t16/a.png)">가</p>', '<p style="background-image:url(/t16/b.png)">가</p>' ),
				'style url() 있음 ↔ 없음'       => array( '<p style="background-image:url(/t16/a.png)">가</p>', '<p style="color:red">가</p>' ),
				'style url() 두 개 순서'        => array( '<p style="background-image:url(/t16/a.png),url(/t16/b.png)">가</p>', '<p style="background-image:url(/t16/b.png),url(/t16/a.png)">가</p>' ),
				'style 문자열 안 )'             => array( '<p style="background-image:url(&quot;/t16/a)b.png&quot;)">가</p>', '<p style="background-image:url(&quot;/t16/a)c.png&quot;)">가</p>' ),
				'style 범위(어느 글자에)'       => array( '<p><span style="background-image:url(/t16/a.png)">가</span>나</p>', '<p><span style="background-image:url(/t16/a.png)">가나</span></p>' ),
				'style image-set(문자열 — 이상함, 값 그대로)' => array( '<p style="background-image:image-set(&quot;/t16/a.png&quot; 1x)">가</p>', '<p style="background-image:image-set(&quot;/t16/b.png&quot; 1x)">가</p>' ),
				'style url 이상함(bad-url) 값 그대로' => array( '<p style="background-image:url(/t16/a b.png)">가</p>', '<p style="background-image:url(/t16/a c.png)">가</p>' ),
				'style 이스케이프한 이름 \\75 rl(' => array( '<p style="background-image:\\75 rl(/t16/a.png)">가</p>', '<p style="background-image:\\75 rl(/t16/b.png)">가</p>' ),
			),
			'Ruling 1'
		);
		kplant_t16_same(
			array(
				'area href 앞뒤 공백'           => array( $area( 'href=" /t16/a/ "' ), $area( 'href="/t16/a/"' ) ),
				'area coords 앞뒤 공백'         => array( $area( 'coords=" 0,0,10,10 " href="/t16/a/"' ), $area( 'coords="0,0,10,10" href="/t16/a/"' ) ),
				'area href http↔https'          => array( $area( 'href="http://x.test/t16/a/"' ), $area( 'href="https://x.test/t16/a/"' ) ),
				'form action http↔https'        => array( '<form action="http://x.test/t16/a/"></form>', '<form action="https://x.test/t16/a/"></form>' ),
				'SVG xlink:href http↔https'     => array( '<svg><a xlink:href="http://x.test/t16/a/"><text>t</text></a></svg>', '<svg><a xlink:href="https://x.test/t16/a/"><text>t</text></a></svg>' ),
				'meta content 앞뒤 공백'        => array( '<meta http-equiv="refresh" content=" 0; url=/t16/a/ ">', '<meta http-equiv="refresh" content="0; url=/t16/a/">' ),
				'style url() 공백'              => array( '<p style="background-image:url( /t16/a.png )">가</p>', '<p style="background-image:url(/t16/a.png)">가</p>' ),
				'style url() 따옴표'            => array( '<p style="background-image:url(&quot;/t16/a.png&quot;)">가</p>', "<p style=\"background-image:url('/t16/a.png')\">가</p>" ),
				'style 문자열 안 ) — 따옴표 종류만' => array( '<p style="background-image:url(&quot;/t16/a)b.png&quot;)">가</p>', "<p style=\"background-image:url('/t16/a)b.png')\">가</p>" ),
				'style url() 이스케이프 \\61'   => array( '<p style="background-image:url(/t16/\\61.png)">가</p>', '<p style="background-image:url(/t16/a.png)">가</p>' ),
				'style URL( 대문자·주석'        => array( '<p style="background:/**/URL(/t16/a.png) no-repeat">가</p>', '<p style="background:url(/t16/a.png) no-repeat">가</p>' ),
				'style url() http↔https'        => array( '<p style="background-image:url(http://x.test/t16/a.png)">가</p>', '<p style="background-image:url(https://x.test/t16/a.png)">가</p>' ),
				'style url() 없는 style'        => array( '<p style="color:red;font-family:var(--wp--preset--font-family--x)">가</p>', '<p>가</p>' ),
				'style 숫자 단위 1url( 는 url 아님' => array( '<p style="x:1url(/t16/a.png);y:#url(/t16/b.png)">가</p>', '<p>가</p>' ),
				'meta name content(화면과 무관)' => array( '<meta name="description" content="가">', '<meta name="description" content="나">' ),
			),
			'Ruling 1'
		);
	}
);

test(
	'수정 16 Ruling 2 정규화(O-2 — 표 칸 병합) — td·th 의 colspan·rowspan 값을 칸 표시에 붙인다(있을 때만, 값 그대로): 같은 글자·같은 칸 수에서 병합 칸이 옮겨감·값이 다름·있음↔없음(colspan="1" 도 — 달라도 닫힌 쪽) → 다른 지문 / 병합 없는 표는 형식 그대로',
	function () {
		$t = static fn( string $row ): string => '<table><tr>' . $row . '</tr><tr><td>1</td><td>2</td><td>3</td></tr></table>';
		kplant_t16_differ(
			array(
				'colspan 이 옮겨감'  => array( $t( '<td colspan="2">가</td><td>나</td>' ), $t( '<td>가</td><td colspan="2">나</td>' ) ),
				'colspan 값'         => array( $t( '<td colspan="2">가</td><td>나</td>' ), $t( '<td colspan="3">가</td><td>나</td>' ) ),
				'rowspan'            => array( '<table><tr><td rowspan="2">가</td><td>나</td></tr><tr><td>다</td></tr></table>', '<table><tr><td>가</td><td rowspan="2">나</td></tr><tr><td>다</td></tr></table>' ),
				'th colspan'         => array( '<table><tr><th colspan="2">머리</th></tr></table>', '<table><tr><th>머리</th></tr></table>' ),
				'colspan="1" ↔ 없음' => array( $t( '<td colspan="1">가</td><td>나</td>' ), $t( '<td>가</td><td>나</td>' ) ),
			),
			'Ruling 2'
		);
		// 수정 17 Ruling 8: 표 구조(⟪table⟫·가상 ⟪tbody⟫ 여닫음 — 표 끝)가 더해졌다. 병합 없는 표에 칸 줄(탭)은 여전히 없다.
		assert_same( "⟪table⟫⟪tbody⟫\n/\n|\n가\n|\n나⟪/tbody⟫⟪/table⟫", Fingerprint::normalize( '<table><tr><td>가</td><td>나</td></tr></table>' ), '병합 없는 표 형식(칸 줄 없음)' );
	}
);

test(
	'수정 16 Ruling 3 정규화(O-1 — 블록 경계) — HTML 표준 렌더링 절 UA 스타일시트에서 display 가 inline 이 아닌 요소는 글자 사이 경계(BREAKS): the<X>rapist</X> ↔ therapist 다른 지문(fieldset·legend·form·center·menu·dir·hgroup·search·dialog·listing·optgroup·option·select·button·input·meter·progress·marquee·colgroup·col·html·body·xmp·plaintext) / display:none(link·meta·template)·인라인(span)은 경계가 아니다(붙은 글자 그대로) / xmp·plaintext 안 글자는 화면 글자(원문 그대로)',
	function () {
		$pairs = array();
		// 수정 17: colgroup·col 은 뺐다 — 표 밖 colgroup·col 여는 태그는 HTML 파서가 무시한다(in body "Parse error. Ignore the token.") → 화면 therapist 그대로(아래 같은 지문).
		// 수정 16 은 토큰만 보고(Tag Processor) 경계로 넣었다(다른 지문 — 닫힌 쪽이었다). 이제 해석기(WP_HTML_Processor)가 브라우저처럼 무시한다.
		foreach ( array( 'fieldset', 'legend', 'form', 'center', 'menu', 'dir', 'hgroup', 'search', 'dialog', 'listing', 'optgroup', 'option', 'select', 'button', 'meter', 'progress', 'marquee', 'html', 'body', 'xmp' ) as $t ) {
			$pairs[ $t ] = array( "<p>the<$t>rapist</$t></p>", '<p>therapist</p>' );
		}
		foreach ( array( 'input' ) as $void ) {
			$pairs[ "$void(빈 요소)" ] = array( "<p>the<$void>rapist</p>", '<p>therapist</p>' );
		}
		$pairs['plaintext']               = array( '<p>the<plaintext>rapist', '<p>therapist</p>' );
		$pairs['xmp 안 글자']             = array( '<xmp>가</xmp>', '<xmp>나</xmp>' );
		$pairs['plaintext 뒤 원문(태그)'] = array( '<plaintext>pl<b>x', '<plaintext>pl<i>x' );
		$pairs['plaintext 뒤 원문(링크)'] = array( '<p>가</p><plaintext><a href="/t16/a/">x</a>', '<p>가</p><plaintext><a href="/t16/b/">x</a>' );
		kplant_t16_differ( $pairs, 'Ruling 3' );
		kplant_t16_same(
			array(
				'link(display:none)'     => array( '<p>the<link>rapist</p>', '<p>therapist</p>' ),
				'meta(display:none)'     => array( '<p>the<meta>rapist</p>', '<p>therapist</p>' ),
				'template(display:none)' => array( '<p>the<template></template>rapist</p>', '<p>therapist</p>' ),
				'span(인라인)'           => array( '<p>the<span>rapist</span></p>', '<p>therapist</p>' ),
				'표 밖 colgroup(파서가 무시 — 수정 17)' => array( '<p>the<colgroup>rapist</colgroup></p>', '<p>therapist</p>' ),
				'표 밖 col(파서가 무시 — 수정 17)'      => array( '<p>the<col>rapist</p>', '<p>therapist</p>' ),
			),
			'Ruling 3'
		);
		// 수정 17 Ruling 8: 해석기(WP_HTML_Processor)는 <plaintext> 를 포기한다 → 원문 그대로(⟪!⟫ + 원문 — 뒤 원문 전부가 그대로 지문에 든다, 닫힌 쪽).
		assert_same( '⟪!⟫<plaintext>pl<b>x', Fingerprint::normalize( '<plaintext>pl<b>x' ), 'plaintext 뒤는 원문 그대로' );
	}
);

test(
	'수정 16 Ruling 4 정규화(O-5 — 뜻을 바꾸는 글자 표시) — del·s·strike(지워진 값)·ins·q(UA 따옴표)·bdo·bdi·dir 속성(글자 방향)은 글자 줄 안 표시 ⟪…⟫: <del>10mg</del> 20mg ≠ 10mg 20mg, 범위가 다르면 다름, dir 값·범위 / 글자 그대로는 표시를 만들 수 없다(⟪·⟫ 는 두 번) / 이 태그가 없는 보통 글자(역슬래시 포함)는 그대로 / mark·u·b·strong·em·i·small·code 는 꾸밈(판정만 — 같은 지문)',
	function () {
		kplant_t16_differ(
			array(
				'del'                      => array( '<p><del>10mg</del> 20mg</p>', '<p>10mg 20mg</p>' ),
				's'                        => array( '<p><s>10mg</s> 20mg</p>', '<p>10mg 20mg</p>' ),
				'strike'                   => array( '<p><strike>10mg</strike> 20mg</p>', '<p>10mg 20mg</p>' ),
				'ins'                      => array( '<p>10mg <ins>20mg</ins></p>', '<p>10mg 20mg</p>' ),
				'q'                        => array( '<p><q>하루 두 번</q></p>', '<p>하루 두 번</p>' ),
				'del ↔ ins'                => array( '<p><del>10mg</del> 20mg</p>', '<p><ins>10mg</ins> 20mg</p>' ),
				'del 범위'                 => array( '<p><del>10mg 20mg</del></p>', '<p><del>10mg</del> 20mg</p>' ),
				'bdo dir'                  => array( '<p><bdo dir="rtl">abc</bdo></p>', '<p><bdo dir="ltr">abc</bdo></p>' ),
				'bdo ↔ 없음'               => array( '<p><bdo dir="rtl">abc</bdo></p>', '<p>abc</p>' ),
				'bdi'                      => array( '<p>a<bdi>-1</bdi>b</p>', '<p>a-1b</p>' ),
				'dir 속성'                 => array( '<p dir="rtl">1-2</p>', '<p>1-2</p>' ),
				'dir 값'                   => array( '<p dir="rtl">1-2</p>', '<p dir="ltr">1-2</p>' ),
				'dir 범위'                 => array( '<p><span dir="rtl">1-</span>2</p>', '<p><span dir="rtl">1-2</span></p>' ),
				'dir 범위(링크 — 줄 태그)' => array( '<p><a href="/t16/a/" dir="rtl">1-</a>2</p>', '<p><a href="/t16/a/" dir="rtl">1-2</a></p>' ),
				'dir 범위(같은 태그 겹침)' => array( '<p><span dir="rtl">1<span>-</span>2</span></p>', '<p><span dir="rtl">1-</span>2</span></p>' ),
				'dir 앞뒤 공백(열거 값 — 공백이 있으면 무효)' => array( '<p dir=" rtl ">1-2</p>', '<p dir="rtl">1-2</p>' ),
				'글자 그대로 ⟪del⟫ ↔ 표시' => array( '<p>⟪del⟫10mg⟪/del⟫ 20mg</p>', '<p><del>10mg</del> 20mg</p>' ),
				'글자 ⟪⟪ ↔ 글자 ⟪'         => array( '<p>⟪⟪</p>', '<p>⟪</p>' ),
				'글자 ⟫ ↔ 표시 끝'         => array( '<p><del>a⟫</del></p>', '<p><del>a</del>⟫</p>' ),
			),
			'Ruling 4'
		);
		kplant_t16_same(
			array(
				'mark'   => array( '<p><mark>10mg</mark> 20mg</p>', '<p>10mg 20mg</p>' ),
				'u'      => array( '<p><u>10mg</u> 20mg</p>', '<p>10mg 20mg</p>' ),
				'b'      => array( '<p><b>10mg</b> 20mg</p>', '<p>10mg 20mg</p>' ),
				'strong' => array( '<p><strong>10mg</strong> 20mg</p>', '<p>10mg 20mg</p>' ),
				'em'     => array( '<p><em>10mg</em> 20mg</p>', '<p>10mg 20mg</p>' ),
				'i'      => array( '<p><i>10mg</i> 20mg</p>', '<p>10mg 20mg</p>' ),
				'small'  => array( '<p><small>10mg</small> 20mg</p>', '<p>10mg 20mg</p>' ),
				'code'   => array( '<p><code>10mg</code> 20mg</p>', '<p>10mg 20mg</p>' ),
			),
			'Ruling 4 꾸밈(판정만)'
		);
		assert_same( '원장 확인 본문 10mg 20mg', Fingerprint::normalize( '<p>원장 <strong>확인</strong> 본문 10mg 20mg</p>' ), '보통 글자 그대로' );
		assert_same( 'C:\\temp \\a ¯\\_(ツ)_/¯', Fingerprint::normalize( '<p>C:\\temp \\a ¯\\_(ツ)_/¯</p>' ), '역슬래시가 든 보통 글자 그대로(가운데 역슬래시는 바꾸지 않는다)' );
		assert_same( '\\\\a /evil', Fingerprint::normalize( '<p>\\a /evil</p>' ), '역슬래시로 시작하는 글자 줄 — 수정 15 규칙 그대로' );
	}
);

test(
	'수정 16 Ruling 5 정규화(O-3 — 기기·형식별 후보 고르기) — picture source 의 media·type, img·source 의 sizes 를 넣는다(있을 때만) — 맨 앞 auto 항목만 뗀다(워드프레스 wp_img_tag_add_auto_sizes 가 lazy 그림 순번에 따라 붙이거나 뺀다): media·type·sizes 값·있음↔없음 → 다른 지문 / "auto, X" ↔ "X"·대소문자·공백 → 같은 지문 / 뒤쪽 auto 는 그대로',
	function () {
		$pic = static fn( string $source ): string => '<picture>' . $source . '<img src="/t16/n.png" alt="그림"></picture>';
		kplant_t16_differ(
			array(
				'source media'             => array( $pic( '<source media="(min-width: 800px)" srcset="/t16/w.png">' ), $pic( '<source media="(min-width: 400px)" srcset="/t16/w.png">' ) ),
				'source media 있음 ↔ 없음' => array( $pic( '<source media="(min-width: 800px)" srcset="/t16/w.png">' ), $pic( '<source srcset="/t16/w.png">' ) ),
				'source type'              => array( $pic( '<source type="image/webp" srcset="/t16/w.webp">' ), $pic( '<source type="image/avif" srcset="/t16/w.webp">' ) ),
				'source sizes'             => array( $pic( '<source sizes="50vw" srcset="/t16/w.png 800w">' ), $pic( '<source sizes="100vw" srcset="/t16/w.png 800w">' ) ),
				'img sizes'                => array( '<img src="/t16/a.png" srcset="/t16/a.png 800w, /t16/b.png 400w" sizes="50vw" alt="">', '<img src="/t16/a.png" srcset="/t16/a.png 800w, /t16/b.png 400w" sizes="100vw" alt="">' ),
				'img sizes 있음 ↔ 없음'    => array( '<img src="/t16/a.png" srcset="/t16/a.png 800w" sizes="50vw" alt="">', '<img src="/t16/a.png" srcset="/t16/a.png 800w" alt="">' ),
				'sizes 뒤쪽 auto 그대로'   => array( '<img src="/t16/a.png" sizes="100vw, auto" alt="">', '<img src="/t16/a.png" sizes="100vw" alt="">' ),
			),
			'Ruling 5'
		);
		kplant_t16_same(
			array(
				'맨 앞 auto 뗌'           => array( '<img src="/t16/a.png" srcset="/t16/a.png 800w" sizes="auto, (max-width: 800px) 100vw, 800px" alt="">', '<img src="/t16/a.png" srcset="/t16/a.png 800w" sizes="(max-width: 800px) 100vw, 800px" alt="">' ),
				'AUTO 대문자·공백'        => array( '<img src="/t16/a.png" sizes=" AUTO ,100vw" alt="">', '<img src="/t16/a.png" sizes="100vw" alt="">' ),
				'source sizes 맨 앞 auto' => array( $pic( '<source sizes="auto, 50vw" srcset="/t16/w.png 800w">' ), $pic( '<source sizes="50vw" srcset="/t16/w.png 800w">' ) ),
				'media 앞뒤 공백'         => array( $pic( '<source media=" (min-width: 800px) " srcset="/t16/w.png">' ), $pic( '<source media="(min-width: 800px)" srcset="/t16/w.png">' ) ),
			),
			'Ruling 5'
		);
	}
);

test(
	'수정 16 Ruling 6 정규화(KSES 전수표에서 찾은 같은 형태 — 목적지·뜻이 바뀌는데 같은 지문이던 것) — ol start·reversed·type, li value·type(UA 가 그리는 번호), input value·placeholder·checked, textarea placeholder, option label·selected, optgroup label(화면 글자), track kind·label·srclang·default(자막), embed·object type(형식), <image>(HTML 은 img 로 그린다)·img 와 구별, img ismap(서버 쪽 지도 좌표 — 목적지), link media, button type(보내기 여부), MathML 구조(분수·첨자·근호·표 — 1/2 ↔ 12)·mtd columnspan·menclose notation·mfrac linethickness·mi mathvariant·math display, meter·progress 값(그림으로 보이는 수치), 폼 보내기 값(button·input·textarea·select name·value, option value, form accept-charset·enctype — GET 보내기 주소의 일부), SVG 표현 속성 url()(fill·filter 등 — style url() 과 같은 규칙), 잘못된 UTF-8 글자가 줄 전체를 지우지 않는다',
	function () {
		kplant_t16_differ(
			array(
				'ol start'               => array( '<ol start="5"><li>가</li></ol>', '<ol><li>가</li></ol>' ),
				'ol reversed'            => array( '<ol reversed><li>가</li><li>나</li></ol>', '<ol><li>가</li><li>나</li></ol>' ),
				'ol type'                => array( '<ol type="a"><li>가</li></ol>', '<ol type="1"><li>가</li></ol>' ),
				'ol 번호 범위'           => array( '<ol start="3"><li>가</li></ol><ol><li>나</li></ol>', '<ol start="3"><li>가</li><li>나</li></ol>' ),
				'li value'               => array( '<ol><li value="7">가</li></ol>', '<ol><li>가</li></ol>' ),
				'li type'                => array( '<ol><li type="a">가</li></ol>', '<ol><li>가</li></ol>' ),
				'input value'            => array( '<form><input type="submit" value="예약"></form>', '<form><input type="submit" value="취소"></form>' ),
				'input placeholder'      => array( '<input placeholder="이름">', '<input placeholder="전화">' ),
				'input checked'          => array( '<input type="checkbox" checked>', '<input type="checkbox">' ),
				'input 있음 ↔ 없음'      => array( '<p>가<input>나</p>', '<p>가 나</p>' ),
				'textarea placeholder'   => array( '<textarea placeholder="증상"></textarea>', '<textarea placeholder="문의"></textarea>' ),
				'option label'           => array( '<select><option label="10mg">가</option></select>', '<select><option label="20mg">가</option></select>' ),
				'option selected'        => array( '<select><option>가</option><option selected>나</option></select>', '<select><option>가</option><option>나</option></select>' ),
				'optgroup label'         => array( '<select><optgroup label="소아"><option>가</option></optgroup></select>', '<select><optgroup label="성인"><option>가</option></optgroup></select>' ),
				'track default'          => array( '<video src="/t16/v.mp4"><track src="/t16/k.vtt" default></video>', '<video src="/t16/v.mp4"><track src="/t16/k.vtt"></video>' ),
				'track kind'             => array( '<video src="/t16/v.mp4"><track src="/t16/k.vtt" kind="subtitles"></video>', '<video src="/t16/v.mp4"><track src="/t16/k.vtt" kind="metadata"></video>' ),
				'track label'            => array( '<video src="/t16/v.mp4"><track src="/t16/k.vtt" label="한국어"></video>', '<video src="/t16/v.mp4"><track src="/t16/k.vtt" label="영어"></video>' ),
				'track srclang'          => array( '<video src="/t16/v.mp4"><track src="/t16/k.vtt" srclang="ko"></video>', '<video src="/t16/v.mp4"><track src="/t16/k.vtt" srclang="en"></video>' ),
				'embed type'             => array( '<embed src="/t16/a.pdf" type="application/pdf">', '<embed src="/t16/a.pdf" type="text/html">' ),
				'object type'            => array( '<object data="/t16/a.pdf" type="application/pdf"></object>', '<object data="/t16/a.pdf" type="text/html"></object>' ),
				'<image src>'            => array( '<p><image src="/t16/a.png" alt="가"></p>', '<p><image src="/t16/b.png" alt="가"></p>' ),
				// 수정 17: HTML 문맥 <image> ↔ <img> 는 같은 지문(HTML 파서가 image 를 img 로 바꾼다 — 해석기도 같다, 아래 같은 지문 확인). SVG 안 image 는 SVG 그림(다름).
				'SVG <image> ↔ HTML <img>' => array( '<p><svg><image href="/t16/a.png"/></svg></p>', '<p><img src="/t16/a.png" alt=""></p>' ),
				'img ismap'              => array( '<a href="/t16/map/"><img src="/t16/a.png" ismap alt=""></a>', '<a href="/t16/map/"><img src="/t16/a.png" alt=""></a>' ),
				'link media'             => array( '<link rel="stylesheet" href="/t16/a.css" media="print">', '<link rel="stylesheet" href="/t16/a.css">' ),
				'button type'            => array( '<form action="/t16/a/"><button type="submit">가</button></form>', '<form action="/t16/a/"><button type="button">가</button></form>' ),
				'MathML 분수 ↔ 이어 쓴 수' => array( '<math><mfrac><mn>1</mn><mn>2</mn></mfrac></math>', '<math><mrow><mn>1</mn><mn>2</mn></mrow></math>' ),
				'MathML 분자·분모 경계'   => array( '<math><mfrac><mn>1</mn><mn>2</mn></mfrac></math>', '<math><mfrac><mn>12</mn><mn></mn></mfrac></math>' ),
				'MathML 위첨자 ↔ 이어 씀' => array( '<math><msup><mi>x</mi><mn>2</mn></msup></math>', '<math><mi>x</mi><mn>2</mn></math>' ),
				'MathML 제곱근'           => array( '<math><msqrt><mn>4</mn></msqrt></math>', '<math><mn>4</mn></math>' ),
				'MathML mtd columnspan'   => array( '<math><mtable><mtr><mtd columnspan="2"><mn>1</mn></mtd><mtd><mn>2</mn></mtd></mtr></mtable></math>', '<math><mtable><mtr><mtd><mn>1</mn></mtd><mtd columnspan="2"><mn>2</mn></mtd></mtr></mtable></math>' ),
				'MathML menclose notation' => array( '<math><menclose notation="updiagonalstrike"><mn>10</mn></menclose></math>', '<math><menclose notation="box"><mn>10</mn></menclose></math>' ),
				'MathML mfrac linethickness' => array( '<math><mfrac linethickness="0"><mi>n</mi><mi>k</mi></mfrac></math>', '<math><mfrac><mi>n</mi><mi>k</mi></mfrac></math>' ),
				'MathML mi mathvariant'   => array( '<math><mi mathvariant="double-struck">R</mi></math>', '<math><mi>R</mi></math>' ),
				'MathML math display'     => array( '<p>가<math display="block"><mi>x</mi></math>나</p>', '<p>가<math><mi>x</mi></math>나</p>' ),
				'meter value'             => array( '<meter min="0" max="100" value="90">수치</meter>', '<meter min="0" max="100" value="10">수치</meter>' ),
				'meter max'               => array( '<meter max="100" value="50">수치</meter>', '<meter max="1000" value="50">수치</meter>' ),
				'progress value'          => array( '<progress max="100" value="90">진행</progress>', '<progress max="100" value="10">진행</progress>' ),
				'button name·value(GET 보내기 주소)' => array( '<form action="/t16/s/"><button name="q" value="a">찾기</button></form>', '<form action="/t16/s/"><button name="q" value="b">찾기</button></form>' ),
				'input name(GET 보내기 주소)' => array( '<form action="/t16/s/"><input type="hidden" name="a" value="1"></form>', '<form action="/t16/s/"><input type="hidden" name="b" value="1"></form>' ),
				'textarea name'           => array( '<form action="/t16/s/"><textarea name="a">가</textarea></form>', '<form action="/t16/s/"><textarea name="b">가</textarea></form>' ),
				'select name·option value' => array( '<form action="/t16/s/"><select name="a"><option value="1">가</option></select></form>', '<form action="/t16/s/"><select name="a"><option value="2">가</option></select></form>' ),
				'select name'             => array( '<form action="/t16/s/"><select name="a"><option>가</option></select></form>', '<form action="/t16/s/"><select name="b"><option>가</option></select></form>' ),
				'form accept-charset·enctype' => array( '<form action="/t16/s/" accept-charset="euc-kr" enctype="multipart/form-data"><button>가</button></form>', '<form action="/t16/s/"><button>가</button></form>' ),
				'SVG fill url()'          => array( '<svg><rect fill="url(/t16/a.svg#g)"/></svg>', '<svg><rect fill="url(/t16/b.svg#g)"/></svg>' ),
				'SVG filter url()'        => array( '<svg><rect filter="url(/t16/a.svg#f)"/></svg>', '<svg><rect filter="url(/t16/b.svg#f)"/></svg>' ),
				'잘못된 UTF-8 글자'      => array( "<p>원장 확인 \xFF 본문 가</p>", "<p>원장 확인 \xFE 본문 나</p>" ),
				'잘못된 UTF-8 ↔ 빈 글자' => array( "<p>원장 확인 \xFF 본문</p>", '<p></p>' ),
				'잘못된 UTF-8 대체 글'   => array( "<img src=\"/t16/a.png\" alt=\"가\xFF\">", "<img src=\"/t16/a.png\" alt=\"나\xFF\">" ),
			),
			'Ruling 6'
		);
		kplant_t16_same( array( 'HTML <image> ↔ <img>(파서가 img 로 — 수정 17)' => array( '<p><image src="/t16/a.png" alt="가"></p>', '<p><img src="/t16/a.png" alt="가"></p>' ) ), 'Ruling 6' );
	}
);

test(
	'수정 16 보통 출력 그대로 — 새 칸·표시는 그 속성·태그가 있을 때만: 보통 출력 고정 문자열(수정 17 형식으로 다시 고정 — 링크 끝·표 구조·인라인 줄 앞뒤 공백) · 꾸밈 style(url 없음)·class·title·hidden·width·align·bgcolor 속성이 있어도 같은 추출물 · 워드프레스 블록 마크업(문단·목록·표·인용·이미지·버튼 링크) 추출물에 속성 칸 줄(탭)이 없다(수정 17: 목록·표·링크 끝 표시는 든다 — 고정 문자열)',
	function () {
		$plain     = '<p>원장 <strong>확인</strong> 본문</p><img src="http://x.test/u/a.png" srcset="http://x.test/u/a-300x150.png 300w, http://x.test/u/a.png 1000w" alt="그림"><p><a href="https://x.test/p/?b=1&amp;a=2">링크</a></p><table><tr><td>가</td><td>나</td></tr></table><video src="/u/v.mp4" poster="/u/p.png"></video>';
		// 수정 17 Ruling 10: 수정 15 의 보통 출력 고정 문자열을 새 형식으로 다시 고정(링크 끝 ⟪/a⟫·표 구조·인라인 줄 앞뒤 공백 — 수정 15 Ruling 3 시험과 같은 문자열).
		$fixed     = "원장 확인 본문 \nimg //x.test/u/a.png [//x.test/u/a-300x150.png 300w, //x.test/u/a.png 1000w] alt=그림\n \na //x.test/p/?b=1&a=2\n링크⟪/a⟫⟪table⟫⟪tbody⟫\n/\n|\n가\n|\n나⟪/tbody⟫ ⟪/table⟫\nvideo /u/v.mp4 /u/p.png";
		assert_same( $fixed, Fingerprint::normalize( $plain ), '보통 출력 고정 문자열(수정 17 형식)' );
		$decorated = '<p class="has-text-align-center" style="color:#123;font-size:18px" title="말풍선" hidden align="center">원장 <strong>확인</strong> 본문</p><img src="http://x.test/u/a.png" srcset="http://x.test/u/a-300x150.png 300w, http://x.test/u/a.png 1000w" alt="그림" width="300" height="150" border="0" class="wp-image-1" loading="lazy" decoding="async"><p><a class="x" target="_blank" rel="noopener" href="https://x.test/p/?b=1&amp;a=2">링크</a></p><table bgcolor="#fff" border="1" style="width:100%"><tr><td align="center" bgcolor="#eee">가</td><td width="50%">나</td></tr></table><video src="/u/v.mp4" poster="/u/p.png" controls width="640"></video>';
		assert_same( $fixed, Fingerprint::normalize( $decorated ), '꾸밈·숨김 속성(범위 밖)이 있어도 같은 추출물' );
		$blocks = '<!-- wp:paragraph --><p>가 <a href="/x/">나</a> 다</p><!-- /wp:paragraph --><ul class="wp-block-list"><li>하나</li><li>둘</li></ul><figure class="wp-block-table"><table class="has-fixed-layout"><thead><tr><th>머리</th></tr></thead><tbody><tr><td>값</td></tr></tbody></table></figure><blockquote class="wp-block-quote"><p>인용</p><cite>출처</cite></blockquote><figure class="wp-block-image size-full"><img src="/u/a.png" alt="그림" class="wp-image-3"/><figcaption class="wp-element-caption">캡션</figcaption></figure><div class="wp-block-buttons"><div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="/consult/" style="border-radius:8px">상담</a></div></div><div class="wp-block-group" style="padding-top:var(--wp--preset--spacing--40)"><p style="font-style:normal;font-weight:700">강조</p></div>';
		$n      = Fingerprint::normalize( $blocks );
		// 수정 17 Ruling 10: 보통 블록 마크업에도 목록(⟪ul⟫⟪li⟫)·표 구조(⟪table⟫⟪thead⟫⟪tbody⟫)·링크 끝(⟪/a⟫) 표시와 인라인 줄 앞뒤 공백이 든다(다시 고정). 속성 칸 줄(탭)은 여전히 없다.
		assert_same( false, str_contains( $n, "\t" ), '보통 블록 마크업에는 속성 칸 줄이 없다 ' . wp_json_encode( $n, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
		assert_same( "가 \na /x/\n나⟪/a⟫ 다⟪ul⟫ ⟪li⟫하나⟪/li⟫ ⟪li⟫둘⟪/li⟫⟪/ul⟫⟪table⟫⟪thead⟫\n/\n|\n머리⟪/thead⟫⟪tbody⟫\n/\n|\n값⟪/tbody⟫⟪/table⟫ 인용 출처 \nimg /u/a.png [] alt=그림\n 캡션 \na /consult/\n상담⟪/a⟫ 강조", $n, '보통 블록 마크업 추출물(수정 17 형식)' );
	}
);

/**
 * 수정 16 공개 응답 쌍(승인 A → 직원이 B 로) — 직원 원천을 승인 페이지 본문에 그리는 확장 하나로:
 *   'content' 직원 공지 본문(직원 KSES 를 거친 HTML)을 그대로 · 'excerpt' 직원 공지 발췌를 $wrap 의 %s 자리(esc_attr — 속성 값)에.
 * 쌍마다 원장 승인 → 공개 111 → $same(공백만·http↔https 등)마다 111 → B → 바로 다음 공개 000 · 저장 기록 그대로(3) · 승인 계산(새로)도 out:body 다름.
 *
 * 수정 17: 'priority'(그 확장의 the_content 우선순위 — 기본 12, 9 면 워드프레스 wp_filter_content_tags(12)가 그 원천 img 에 srcset·sizes·auto 를 붙인다 —
 * Codex wp-auto12) · 'write' => 'sql'(직원 KSES 를 거치지 않는 직접 SQL 원천 — Codex C12-6 의 원장 원문·직접 SQL 길).
 *
 * @param array<string, array{field: string, wrap?: string, a: string, same?: list<string>, b: string, seen_b?: string, priority?: int, write?: string}> $cases
 */
function kplant_t16_live( array $cases, string $what ): void {
	$notice = 0;
	$field  = 'content';
	$wrap   = '%s';
	$render = static function ( $html ) use ( &$notice, &$field, &$wrap ) {
		if ( $notice <= 0 || ! kplant_t12_on( 'T16_LIVE_PAGE' ) ) {
			return $html;
		}
		$value = (string) get_post_field( 'content' === $field ? 'post_content' : 'post_excerpt', $notice );
		return $html . '<div class="t16-live">' . ( 'content' === $field ? $value : sprintf( $wrap, esc_attr( $value ) ) ) . '</div><p><a href="/t16-next/">T16 이어서</a></p>';
	};
	$priority = 12;
	try {
		foreach ( $cases as $label => $c ) {
			$page     = 0;
			$field    = $c['field'];
			$wrap     = $c['wrap'] ?? '%s';
			$notice   = 0;
			$priority = (int) ( $c['priority'] ?? 12 );
			add_filter( 'the_content', $render, $priority );
			try {
				$notice = kplant_t12_staff_notice( "T16 원천 $label" );
				$sql    = 'sql' === ( $c['write'] ?? '' );
				$write  = static function ( string $value ) use ( &$notice, $field, $label, $sql ): void {
					if ( $sql ) {
						global $wpdb;
						$wpdb->update( $wpdb->posts, array( 'content' === $field ? 'post_content' : 'post_excerpt' => $value ), array( 'ID' => $notice ) ); // phpcs:ignore WordPress.DB -- 시험: 쓰기 훅 없는 원천(C12-6).
						wp_cache_flush();
						return;
					}
					$r = kplant_t6_rest_req_as( 'staff1', 'POST', "/wp/v2/posts/$notice", array( 'content' === $field ? 'content' : 'excerpt' => $value ) );
					assert_same( 200, $r->get_status(), "직원 — 자기 공지 $field($label) " . $value );
				};
				$write( $c['a'] );
				$page     = kplant_t10_publish( kplant_t12_paragraph( '원장 확인 본문 T16_LIVE_PAGE' ) );
				$approved = array( get_user_by( 'login', 'director1' )->ID, '2026-11-17' );
				assert_same( $approved, kplant_t11_raw_review( $page ), "$what 원장 승인($label)" );
				$v = kplant_t12_view( $page );
				assert_same( true, str_contains( $v, 't16-live' ), "$what 재현 조건($label) — 승인 페이지 본문에 직원 원천" );
				kplant_t12_assert_shown( $v, "$what 승인 직후 익명($label)" );
				foreach ( $c['same'] ?? array() as $i => $same ) {
					$write( $same );
					kplant_t12_assert_shown( kplant_t12_view( $page ), "$what 같은 뜻 $i($label — " . $same . ') — 111' );
				}
				$write( $c['b'] );
				$v = kplant_t12_view( $page );
				assert_same( true, str_contains( $v, $c['seen_b'] ?? $c['b'] ), "$what 재현 조건($label) — 직원이 바꾼 값이 승인 페이지 본문에 " . wp_json_encode( $c['seen_b'] ?? $c['b'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
				kplant_t12_assert_hidden( $v, "$what 직원이 바꿈($label) — 바로 다음 공개" );
				assert_same( $approved, kplant_t11_raw_review( $page ), "$what 공개 응답은 저장 기록을 바꾸지 않는다($label — 저장 3)" );
				$fresh = Fingerprint::freshly( static fn(): array => Seal::diff( get_post( $page ) ) );
				assert_same( true, in_array( 'out:body', $fresh, true ), "$what 승인 계산(새로)도 out:body 다름($label — 실제 " . implode( ',', $fresh ) . ')' );
			} finally {
				remove_filter( 'the_content', $render, $priority );
				kplant_t6_cleanup( $page, $notice );
			}
		}
	} finally {
		remove_filter( 'the_content', $render, $priority );
	}
}

test(
	'수정 16 Ruling 1 A(공개 응답) — 직원 원천이 승인 페이지 본문의 주소 속성을 바꾼다: area href(직원 KSES 를 거친 map·area·img usemap 본문 — 직원이 실제로 쓸 수 있는 길) · area href(발췌 → 속성) · form action · iframe srcdoc · SVG a xlink:href(만) · style url()(직원 KSES 본문 — background-image) → 원장 승인 111 → 공백만·http↔https 111 → 다른 주소 000 · 저장 3 · 승인 계산 out:body 다름',
	function () {
		kplant_t16_live(
			array(
				'area href 직원 본문(KSES)' => array(
					'field'  => 'content',
					'a'      => '<p><map name="t16map"><area shape="rect" coords="0,0,40,40" href="/t16-area-a/" alt="T16 지도 링크"></map><img src="/t16/map.png" usemap="#t16map" alt="T16 지도"></p>',
					'same'   => array( '<p><map name="t16map"><area shape="rect" coords=" 0,0,40,40 " href=" /t16-area-a/ " alt="T16 지도 링크"></map><img src="/t16/map.png" usemap="#t16map" alt="T16 지도"></p>' ),
					'b'      => '<p><map name="t16map"><area shape="rect" coords="0,0,40,40" href="/t16-area-b/" alt="T16 지도 링크"></map><img src="/t16/map.png" usemap="#t16map" alt="T16 지도"></p>',
					'seen_b' => 'href="/t16-area-b/"',
				),
				'area href 발췌'            => array(
					'field' => 'excerpt',
					'wrap'  => '<map name="t16m2"><area shape="rect" coords="0,0,40,40" href="%s" alt="T16 지도"></map><img src="/t16/map2.png" usemap="#t16m2" alt="">',
					'a'     => 'http://x.test/t16-area-a/',
					'same'  => array( 'https://x.test/t16-area-a/' ),
					'b'     => 'http://x.test/t16-area-b/',
				),
				'form action 발췌'          => array(
					'field' => 'excerpt',
					'wrap'  => '<form action="%s" method="get"><button>T16 보내기</button></form>',
					'a'     => '/t16-form-a/',
					'same'  => array( ' /t16-form-a/ ' ),
					'b'     => '/t16-form-b/',
				),
				'iframe srcdoc 발췌'        => array(
					'field'  => 'excerpt',
					'wrap'   => '<iframe title="T16" srcdoc="%s"></iframe>',
					'a'      => '<p>T16 원장 확인 10mg</p>',
					'b'      => '<p>T16 원장 확인 20mg</p>',
					'seen_b' => 'T16 원장 확인 20mg',
				),
				'SVG a xlink:href 발췌'     => array(
					'field' => 'excerpt',
					'wrap'  => '<svg width="10" height="10"><a xlink:href="%s"><text x="0" y="9">T16</text></a></svg>',
					'a'     => 'http://x.test/t16-svg-a/',
					'same'  => array( 'https://x.test/t16-svg-a/' ),
					'b'     => 'http://x.test/t16-svg-b/',
				),
				'style url() 직원 본문(KSES)' => array(
					'field'  => 'content',
					'a'      => '<p style="background-image:url(/t16-bg-a.png)">T16 배경 그림</p>',
					'same'   => array( "<p style=\"background-image:url('/t16-bg-a.png')\">T16 배경 그림</p>" ),
					'b'      => '<p style="background-image:url(/t16-bg-b.png)">T16 배경 그림</p>',
					'seen_b' => 't16-bg-b.png',
				),
			),
			'Ruling 1'
		);
	}
);

test(
	'수정 16 Ruling 2~4·6 A(공개 응답 — 직원 KSES 본문) — colspan 이 다른 칸으로 옮겨감(O-2) · 글자 사이에 fieldset(O-1 — the<fieldset>rapist) · <del>10mg</del> 20mg(O-5 — 지워진 값) · ol start(전수표 — 번호) · MathML 분수 ½ → 12(전수표 — 구조) → 원장 승인 111 → 다른 뜻 000 · 저장 3 · 승인 계산 out:body 다름',
	function () {
		kplant_t16_live(
			array(
				'colspan 옮겨감(O-2)' => array(
					'field'  => 'content',
					'a'      => '<table><tbody><tr><td colspan="2">T16 소아 10mg</td><td>T16 성인</td></tr><tr><td>1</td><td>2</td><td>3</td></tr></tbody></table>',
					'b'      => '<table><tbody><tr><td>T16 소아 10mg</td><td colspan="2">T16 성인</td></tr><tr><td>1</td><td>2</td><td>3</td></tr></tbody></table>',
					'seen_b' => '<td colspan="2">T16 성인</td>',
				),
				'fieldset 경계(O-1)'  => array(
					'field'  => 'content',
					'a'      => '<p>T16 the therapist</p>',
					'b'      => '<p>T16 the the<fieldset>rapist</fieldset></p>',
					'seen_b' => '<fieldset>rapist</fieldset>',
				),
				'del 지워진 값(O-5)'  => array(
					'field'  => 'content',
					'a'      => '<p>T16 하루 10mg 20mg</p>',
					'b'      => '<p>T16 하루 <del>10mg</del> 20mg</p>',
					'seen_b' => '<del>10mg</del>',
				),
				'ol start(전수표)'    => array(
					'field'  => 'content',
					'a'      => '<ol><li>T16 첫째 단계</li><li>T16 둘째 단계</li></ol>',
					'b'      => '<ol start="3"><li>T16 첫째 단계</li><li>T16 둘째 단계</li></ol>',
					'seen_b' => '<ol start="3">',
				),
				'MathML 분수(전수표)' => array(
					'field'  => 'content',
					'a'      => '<p>T16 하루 <math><mfrac><mn>1</mn><mn>2</mn></mfrac></math> 포</p>',
					'b'      => '<p>T16 하루 <math><mrow><mn>1</mn><mn>2</mn></mrow></math> 포</p>',
					'seen_b' => '<mrow><mn>1</mn><mn>2</mn></mrow>',
				),
			),
			'Ruling 2~4·6'
		);
	}
);

test(
	'수정 16 Ruling 5 A(공개 응답) — picture source media(기기 폭별 그림 고르기 — 발췌 → 속성): 원장 승인 111 → 공백만 111 → 다른 media 000 · 저장 3 · 승인 계산 out:body 다름',
	function () {
		kplant_t16_live(
			array(
				'source media 발췌' => array(
					'field' => 'excerpt',
					'wrap'  => '<picture><source media="%s" srcset="/t16/wide.png"><img src="/t16/narrow.png" alt="T16 그림"></picture>',
					'a'     => '(min-width: 800px)',
					'same'  => array( ' (min-width: 800px) ' ),
					'b'     => '(min-width: 1px)',
				),
			),
			'Ruling 5'
		);
	}
);

/** 시드 페이지(경로)의 본문·템플릿. @return array{0: string, 1: string} */
function kplant_t16_seed( string $path ): array {
	$p = get_page_by_path( $path, OBJECT, 'page' );
	assert_same( true, $p instanceof WP_Post, "시드 페이지 $path" );
	return array( (string) $p->post_content, (string) get_page_template_slug( $p ) );
}

/** 승인 계산 렌더(Fingerprint::busy)·공개 응답 렌더에서 본문 img 의 sizes 를 모은다(수정 16 Ruling 5 실측). */
function kplant_t16_sizes_probe( array &$seen ): callable {
	return static function ( $html ) use ( &$seen ) {
		if ( kplant_t12_on( 'T16_SEED' ) ) {
			preg_match_all( '~<img\b[^>]*>~', (string) $html, $m );
			$row = array();
			foreach ( $m[0] as $img ) {
				$row[] = array(
					'sizes'   => preg_match( '~\bsizes="([^"]*)"~', $img, $s ) ? $s[1] : null,
					'loading' => preg_match( '~\bloading="([^"]*)"~', $img, $l ) ? $l[1] : null,
				);
			}
			$seen[ Fingerprint::busy() ? 'approve' : 'served' ][] = $row;
		}
		return $html;
	};
}

test(
	'수정 16 과잉 차단 없음 — 시드 원장 승인 페이지(T2·T3 예방접종 주의사항·T4 검사 안내·T5 병원 허브·T5 원장·허브 성장·미디어 그림 5장 — lazy 순번 auto sizes) 본문을 원장이 게시: 익명·직원·원장 × 데스크톱·모바일 공개 111 · 승인 계산(새로) 다른 조각 없음 · 저장 기록 그대로 / (Ruling 5 실측) 승인 계산과 공개 응답의 img sizes 가 맨 앞 auto 를 뗀 뒤 같다',
	function () {
		$att   = kplant_t7_image( 'staff1', kplant_t10_name( 't16media' ), 1000, 500 );
		$feat  = kplant_t7_image( 'staff1', kplant_t10_name( 't16feat' ), 400, 200 );
		$pages = array();
		$sizes = array();
		$probe = kplant_t16_sizes_probe( $sizes );
		add_filter( 'the_content', $probe, PHP_INT_MAX );
		try {
			assert_same( true, function_exists( 'kplant_t2_markup' ) && function_exists( 'kplant_dev_seed_t2' ), 'T2 마크업(테마)·로컬 시드 원문' );
			$t2    = kplant_t2_markup( kplant_dev_seed_t2() );
			$seeds = array(
				'T2'         => array( $t2, '', 0, array( 'featured_media' => $feat ) ),
				'T3'         => array_merge( kplant_t16_seed( 'checkup/vaccination-precautions' ), array( 0, array() ) ),
				'T4'         => array_merge( kplant_t16_seed( 'guide/tests' ), array( 0, array() ) ),
				'T5 병원'    => array_merge( kplant_t16_seed( 'about' ), array( 0, array() ) ),
				'T5 원장'    => array_merge( kplant_t16_seed( 'about/doctors/go-sihwan' ), array( 0, array() ) ),
				'허브 성장'  => array_merge( kplant_t16_seed( 'growth' ), array( 0, array() ) ),
				'미디어 5장' => array( str_repeat( kplant_t10_image_block( $att ), 5 ), '', 0, array() ),
			);
			foreach ( $seeds as $label => list( $content, $template, $unused, $extra ) ) {
				$badges = 1 + substr_count( $content, 'wp:kplant/review-badge' ); // kplant_t10_publish 가 맨 앞에 하나 + 본문 안.
				$sizes = array();
				$body  = kplant_t12_paragraph( "원장 확인 본문 T16_SEED $label" ) . $content;
				if ( 'page-hub' === $template ) {
					// 허브(템플릿 page-hub)는 게시 하위가 없으면 자동 비공개(Task 9 Routes::syncHub) — 게시 하위를 먼저 두고 원장이 게시한다.
					$c = kplant_t6_rest_req_as( 'director1', 'POST', '/wp/v2/pages', array( 'title' => kplant_t10_name( 't16hub' ), 'status' => 'draft', 'template' => $template, 'content' => '<!-- wp:kplant/review-badge /-->' . $body, 'meta' => array( 'kplant_data_asof' => '2026-11-01' ) ) );
					assert_same( 201, $c->get_status(), "$label 원장 초안 " . wp_json_encode( $c->get_data()['message'] ?? '' ) );
					$page    = (int) $c->get_data()['id'];
					$pages[] = $page;
					$pages[] = (int) kplant_t6_as( 'admin', static fn() => wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_parent' => $page, 'post_title' => kplant_t10_name( 't16hubchild' ), 'post_content' => kplant_t12_paragraph( 'T16 허브 하위' ) ) ) );
					$p       = kplant_t6_with( kplant_t6_kst( '2026-11-17 10:00' ), null, static fn() => kplant_t6_rest_as( 'director1', $page, array( 'status' => 'publish' ) ) );
					assert_same( array( 200, 'publish' ), array( $p->get_status(), get_post_status( $page ) ), "$label 원장 게시(허브 — 게시 하위 있음)" );
				} else {
					$page    = kplant_t10_publish( $body, array(), $extra );
					$pages[] = $page;
				}
				$approved = array( get_user_by( 'login', 'director1' )->ID, '2026-11-17' );
				assert_same( $approved, kplant_t11_raw_review( $page ), "$label 원장 승인 — 기록" );
				foreach ( array( '' => '익명', 'staff1' => '직원', 'director1' => '원장' ) as $login => $who ) {
					foreach ( array( '데스크톱' => KPLANT_T14_DESKTOP, '모바일' => KPLANT_T14_MOBILE ) as $device => $env ) {
						$v = kplant_t14_env( $env, null, static fn() => kplant_t12_view( $page, $login ) );
						kplant_t12_assert_shown( $v, "$label · $who · $device", $badges );
					}
				}
				assert_same( array(), Fingerprint::freshly( static fn(): array => Seal::diff( get_post( $page ) ) ), "$label 승인 계산(새로) — 다른 조각 없음" );
				assert_same( $approved, kplant_t11_raw_review( $page ), "$label 저장 기록 그대로" );
				if ( '미디어 5장' === $label ) {
					$strip = static fn( array $rows ): array => array_map( static fn( array $row ): array => array_map( static fn( array $i ): ?string => null === $i['sizes'] ? null : trim( (string) preg_replace( '/^\s*auto\s*,/i', '', $i['sizes'] ) ), $row ), $rows );
					$app   = array_values( array_filter( $sizes['approve'] ?? array() ) ); // 그림 없는 렌더(발췌 — excerpt_remove_blocks)는 뺀다.
					$srv   = array_values( array_filter( $sizes['served'] ?? array() ) );
					file_put_contents( WP_CONTENT_DIR . '/kplant-t16-sizes.json', (string) wp_json_encode( array( 'approve' => $app, 'served' => $srv ), JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) ); // 실측 기록(보고서용 — DB 쓰기 없음).
					assert_same( true, array() !== $app && array() !== $srv, '실측 조건 — 승인 계산·공개 응답 렌더를 모두 봤다' );
					$autos = 0;
					foreach ( array_merge( $app, $srv ) as $row ) {
						foreach ( $row as $i ) {
							$autos += null !== $i['sizes'] && 1 === preg_match( '/^\s*auto\s*,/i', $i['sizes'] ) ? 1 : 0;
						}
					}
					assert_same( true, $autos > 0, '실측 조건 — 워드프레스가 lazy 그림에 auto 를 붙였다 ' . wp_json_encode( $srv[0] ?? array() ) );
					foreach ( $strip( $srv ) as $n => $row ) {
						assert_same( $strip( $app )[0] ?? null, $row, "auto 를 뗀 sizes — 승인 계산 = 공개 응답 $n" );
					}
				}
			}
		} finally {
			remove_filter( 'the_content', $probe, PHP_INT_MAX );
			kplant_t6_cleanup( ...array_merge( $pages, array( $att, $feat ) ) );
		}
	}
);

// ── 수정 17(Codex 재확인 12 C12-1~6 + 알려진 O-6·O-7·NBSP — 코디네이터 Ruling 1~10) ─────────────────────────────────────────────
// 원칙: 승인 지문은 화면 결과. 정규화(순서 바꾸기·합치기·빼기)는 받는 쪽(PHP·브라우저)이 같은 뜻으로 읽는 것끼리만 — 확실하지 않으면 바꾸지 않는다(다른 지문이 닫힌 쪽).

/** 우리 사이트 링크 하나 — 쿼리 인자 $n 개(dose=10mg 하나 + z0..), dose 가 맨 앞이거나 맨 뒤. */
function kplant_t17_dose_link( int $n, bool $dose_last, string $path = '/t17/dose/' ): string {
	$z = array();
	for ( $i = 0; $i < $n - 1; $i++ ) {
		$z[] = "z$i=x";
	}
	$q = $dose_last ? array_merge( $z, array( 'dose=10mg' ) ) : array_merge( array( 'dose=10mg' ), $z );
	return '<p><a href="' . esc_attr( $path . '?' . implode( '&', $q ) ) . '">T17 용량 안내</a></p>';
}

test(
	'수정 17 Ruling 1 정규화(C12-1 — PHP 입력 개수 제한) — 우리 사이트 주소의 쿼리 인자 수(& 로 나눈 빈 칸 아닌 조각)가 min(max_input_vars, 64) 보다 많으면 정렬하지 않는다(PHP 는 앞에서부터 그 수만 받는다 — 정렬하면 잘리는 인자가 바뀐다): Codex 1001개(dose 맨 앞 ↔ 맨 뒤) → 다른 지문 / 65개 역순 → 다른 지문 / 64개 이하(KBoard uid·mod 포함) 역순 → 같은 지문 / arg_separator.input 이 & 가 아니면 정렬하지 않는다',
	function () {
		$max = (int) ini_get( 'max_input_vars' );
		assert_same( true, $max >= 64, '실측 조건 — 이 서버 max_input_vars ≥ 64(정렬 상한 64): ' . $max );
		kplant_t16_differ(
			array(
				'Codex 1001개 dose 맨 앞 ↔ 맨 뒤' => array( kplant_t17_dose_link( 1001, false ), kplant_t17_dose_link( 1001, true ) ),
				'65개(상한 넘음) 역순'           => array( kplant_t17_dose_link( 65, false ), kplant_t17_dose_link( 65, true ) ),
			),
			'Ruling 1'
		);
		kplant_t16_same(
			array(
				'64개(상한) 역순'          => array( kplant_t17_dose_link( 64, false ), kplant_t17_dose_link( 64, true ) ),
				'KBoard uid·mod 역순'      => array( '<p><a href="/board/?uid=3&amp;mod=document">글</a></p>', '<p><a href="/board/?mod=document&amp;uid=3">글</a></p>' ),
				'2개 역순(수정 13 그대로)' => array( '<p><a href="/x/?b=1&amp;a=2">x</a></p>', '<p><a href="/x/?a=2&amp;b=1">x</a></p>' ),
			),
			'Ruling 1'
		);
		$sortable = new ReflectionMethod( Fingerprint::class, 'sortable' );
		assert_same( true, $sortable->invoke( null, 'a=1&&b=2&', '&', 2 ), '빈 칸은 세지 않는다(PHP php_strtok_r 와 같다)' );
		assert_same( false, $sortable->invoke( null, 'a=1&b=2&c=3', '&', 2 ), '상한보다 많으면 정렬하지 않는다' );
		assert_same( false, $sortable->invoke( null, 'a=1&b=2', ';', 64 ), 'arg_separator.input 이 ; 이면 정렬하지 않는다' );
		assert_same( false, $sortable->invoke( null, 'a=1&b=2', '&;', 64 ), 'arg_separator.input 이 &; 이면 정렬하지 않는다' );
	}
);

test(
	'수정 17 Ruling 1 A(공개 응답 — C12-1) — 직원 공지 본문(직원 KSES)의 우리 사이트 링크 쿼리 1001개에서 dose 를 맨 앞 → 맨 뒤로(PHP 가 받는 dose 10mg → 기본값 20mg): 원장 승인 111 → 바로 다음 공개 000 · 저장 3 · 승인 계산 out:body 다름',
	function () {
		kplant_t16_live(
			array(
				'1001개 쿼리 dose 순서' => array(
					'field'  => 'content',
					'a'      => kplant_t17_dose_link( 1001, false, '/t17-dose/' ),
					'b'      => kplant_t17_dose_link( 1001, true, '/t17-dose/' ),
					'seen_b' => 'z999=x&amp;dose=10mg',
				),
			),
			'Ruling 1'
		);
	}
);

/** 같은 srcset(w 후보) 그림 — 나머지 속성 $attrs. */
function kplant_t17_img( string $attrs ): string {
	return '<p><img src="/t17/a.png" srcset="/t17/a-300x150.png 300w, /t17/a.png 1000w" ' . $attrs . ' alt="그림"></p>';
}

/** picture — source sizes $source, img loading $loading. */
function kplant_t17_pic( string $source, string $loading ): string {
	return '<picture><source srcset="/t17/w-300.png 300w, /t17/w.png 1000w" sizes="' . $source . '"><img src="/t17/n.png" ' . $loading . ' alt="그림"></picture>';
}

test(
	'수정 17 Ruling 2 정규화(C12-2 — sizes 맨 앞 auto 와 loading) — HTML 표준대로 맨 앞 auto 는 loading 이 lazy(ASCII 대소문자 무시, 값 정확히)이고 sizes 가 auto 이거나 "auto," 로 시작할 때만 뜻이 있다(배치 폭으로 후보를 고른다): 그때는 auto 를 남긴다(lazy+auto ↔ eager·lazy+auto 없음 → 다른 지문), 공백이 섞여 브라우저가 쓰는지 확실하지 않은 꼴(" AUTO , …")은 값 그대로, lazy 가 아니면 맨 앞 auto 만 뗀다(같은 지문). loading 자체는 넣지 않는다(auto 가 없으면 그림 선택을 바꾸지 않는다). picture source 는 그 picture 의 img loading 기준',
	function () {
		kplant_t16_differ(
			array(
				'lazy+auto ↔ eager(auto 없음 — Codex WP)'  => array( kplant_t17_img( 'loading="lazy" sizes="auto, (max-width: 1000px) 100vw, 1000px"' ), kplant_t17_img( 'sizes="(max-width: 1000px) 100vw, 1000px"' ) ),
				'lazy+auto ↔ lazy(auto 없음)'              => array( kplant_t17_img( 'loading="lazy" sizes="auto, 100vw"' ), kplant_t17_img( 'loading="lazy" sizes="100vw"' ) ),
				'lazy auto 만 ↔ lazy 100vw'                => array( kplant_t17_img( 'loading="lazy" sizes="auto"' ), kplant_t17_img( 'loading="lazy" sizes="100vw"' ) ),
				'lazy ↔ loading=" lazy"(무효 값 — eager)'  => array( kplant_t17_img( 'loading="lazy" sizes="auto, 100vw"' ), kplant_t17_img( 'loading=" lazy" sizes="auto, 100vw"' ) ),
				'lazy " AUTO , 100vw"(확실하지 않음 — 값 그대로) ↔ lazy 100vw' => array( kplant_t17_img( 'loading="lazy" sizes=" AUTO , 100vw"' ), kplant_t17_img( 'loading="lazy" sizes="100vw"' ) ),
				'lazy " AUTO , 100vw" ↔ lazy "auto,100vw"' => array( kplant_t17_img( 'loading="lazy" sizes=" AUTO , 100vw"' ), kplant_t17_img( 'loading="lazy" sizes="auto,100vw"' ) ),
				'picture source auto — img lazy'           => array( kplant_t17_pic( 'auto, 50vw', 'loading="lazy"' ), kplant_t17_pic( '50vw', 'loading="lazy"' ) ),
			),
			'Ruling 2'
		);
		kplant_t16_same(
			array(
				'loading 없음(eager) — 맨 앞 auto 뗌'     => array( kplant_t17_img( 'sizes="auto, 100vw"' ), kplant_t17_img( 'sizes="100vw"' ) ),
				'loading=eager — 맨 앞 auto 뗌'           => array( kplant_t17_img( 'loading="eager" sizes="auto, 100vw"' ), kplant_t17_img( 'sizes="100vw"' ) ),
				'loading=" lazy"(무효) — 맨 앞 auto 뗌'   => array( kplant_t17_img( 'loading=" lazy" sizes="auto, 100vw"' ), kplant_t17_img( 'sizes="100vw"' ) ),
				'lazy auto 대소문자·쉼표 뒤 공백'          => array( kplant_t17_img( 'loading="LAZY" sizes="AUTO,  100vw"' ), kplant_t17_img( 'loading="lazy" sizes="auto,100vw"' ) ),
				'auto 가 없으면 loading 은 넣지 않는다'    => array( kplant_t17_img( 'loading="lazy" sizes="100vw"' ), kplant_t17_img( 'sizes="100vw"' ) ),
				'picture source auto — img eager'         => array( kplant_t17_pic( 'auto, 50vw', '' ), kplant_t17_pic( '50vw', '' ) ),
			),
			'Ruling 2'
		);
	}
);

test(
	'수정 17 Ruling 2 승인 계산 그림 카운터(코디네이터 조건 1) — 워드프레스 메인 루프 그림 lazy 여부는 요청 단위 정적 카운터(wp_increase_content_media_count)가 정한다: 승인 계산 렌더 동안만 0(= 새 요청의 첫 공개 응답), 끝나면(예외여도) 원래 값 / 치명 종료·exit 대신 shutdown 맨 앞 복구(recover)도 원래 값으로 되돌리고 그 뒤 finally 는 다시 되돌리지 않는다 / 겹친 고정 렌더 안쪽이 끝나면 바깥 렌더의 값',
	function () {
		$att   = 0;
		$pages = array();
		$seen  = array();
		$mode  = '';
		$inner = 0;
		$fresh = null;
		$spy   = static function ( $html ) use ( &$seen, &$mode, &$inner, &$fresh ) {
			if ( ! Fingerprint::busy() && null === $fresh && kplant_t12_on( 'T17_COUNT' ) && in_the_loop() ) {
				$fresh = wp_increase_content_media_count( 0 ); // 새 요청 공개 응답(시험 도우미가 카운터 0)의 본문 시작 시점 값(머리 템플릿이 먼저 올릴 수 있다).
			}
			if ( Fingerprint::busy() && kplant_t12_on( 'T17_COUNT' ) ) {
				$seen[] = array( 'start', wp_increase_content_media_count( 0 ) - (int) $fresh );
				if ( 'boom' === $mode ) {
					throw new RuntimeException( 'T17 렌더 중 예외' );
				}
				if ( 'recover' === $mode ) {
					$mode = '';
					Fingerprint::recover();
					$seen[] = array( 'recovered', wp_increase_content_media_count( 0 ) );
					wp_increase_content_media_count( 50 - wp_increase_content_media_count( 0 ) ); // 복구 뒤 값은 finally 가 다시 되돌리지 않는다.
				}
				if ( 'nest' === $mode && $inner > 0 ) {
					$mode = '';
					wp_increase_content_media_count( 5 - wp_increase_content_media_count( 0 ) ); // 바깥 렌더 안 값 5.
					Fingerprint::freshly( static fn() => Fingerprint::extract( get_post( $inner ) ) );
					$seen[] = array( 'after-inner', wp_increase_content_media_count( 0 ) );
				}
			}
			return $html;
		};
		add_filter( 'the_content', $spy, 1 );
		$set = static function ( int $n ): void {
			wp_increase_content_media_count( $n - wp_increase_content_media_count( 0 ) );
		};
		try {
			$att = kplant_t7_image( 'staff1', kplant_t10_name( 't17count' ), 1000, 500 );
			foreach ( array( '', 'boom', 'recover', 'nest' ) as $m ) {
				$page    = kplant_t10_publish( kplant_t12_paragraph( "원장 확인 본문 T17_COUNT $m" ) . str_repeat( kplant_t10_image_block( $att ), 5 ) );
				$pages[] = $page;
				if ( 'nest' === $m ) {
					$inner   = kplant_t10_publish( kplant_t12_paragraph( '원장 확인 본문 T17_COUNT 안쪽' ) . kplant_t10_image_block( $att ) );
					$pages[] = $inner;
				}
				if ( null === $fresh ) {
					kplant_t12_view( $page ); // 새 요청 공개 응답의 본문 시작 시점 카운터(기준).
					assert_same( true, is_int( $fresh ) && $fresh < 3, '실측 조건 — 새 요청 공개 응답 본문 시작 카운터 < 기준 3: ' . wp_json_encode( $fresh ) );
				}
				$set( 7 );
				$seen    = array();
				$mode    = $m;
				$error   = null;
				$filters = $GLOBALS['wp_current_filter'];
				try {
					Fingerprint::freshly( static fn() => Fingerprint::extract( get_post( $page ) ) );
				} catch ( RuntimeException $e ) {
					$error                        = $e->getMessage();
					$GLOBALS['wp_current_filter'] = $filters; // 시험 위생: 필터 안 예외는 워드프레스 필터 스택에 the_content 를 남긴다(그러면 머리 그림이 카운터를 올리지 않는다).
				} finally {
					$mode = '';
				}
				assert_same( 'boom' === $m ? 'T17 렌더 중 예외' : null, $error, "$m · 예외 전달" );
				assert_same( array( 'start', 0 ), $seen[0] ?? null, "$m · 승인 계산 렌더 안 카운터 = 0(새 요청)" );
				if ( 'recover' === $m ) {
					assert_same( array( 'recovered', 7 ), $seen[1] ?? null, 'recover 직후 = 들어오기 전 값' );
					$after = wp_increase_content_media_count( 0 );
					assert_same( true, $after >= 50, 'recover 뒤 finally 는 다시 되돌리지 않는다(복구 뒤 둔 50 에서 남은 렌더가 이어 센다): ' . $after );
				} elseif ( 'nest' === $m ) {
					// 겹친 안쪽 렌더도 0 에서(바깥 렌더 안 값 5 가 아니다). 바깥 the_content 안이라 워드프레스는 안쪽 머리 그림을 세지 않는다(doing_filter) — 새 요청 기준보다 작거나 같다.
					assert_same( true, 'start' === ( $seen[1][0] ?? null ) && $seen[1][1] <= 0, '겹친 안쪽 렌더도 0 에서 ' . wp_json_encode( $seen[1] ?? null ) );
					assert_same( array( 'after-inner', 5 ), $seen[2] ?? null, '안쪽이 끝나면 바깥 렌더의 값 그대로' );
					assert_same( 7, wp_increase_content_media_count( 0 ), '바깥이 끝나면 들어오기 전 값' );
				} else {
					assert_same( 7, wp_increase_content_media_count( 0 ), "$m · 끝난 뒤 = 들어오기 전 값" );
				}
				assert_same( array(), ( new ReflectionProperty( Fingerprint::class, 'undo' ) )->getValue(), "$m · 걸린 고정 문맥 없음" );
			}
		} finally {
			remove_filter( 'the_content', $spy, 1 );
			$set( 0 );
			kplant_t6_cleanup( ...array_merge( $pages, array( $att ) ) );
		}
	}
);

/** 첨부 $att 원본(1000×500)을 직원 원문처럼 쓴 img — WP(wp_filter_content_tags)가 srcset·sizes 를 붙인다(Codex wp-auto12). */
function kplant_t17_wp_img( int $att, string $loading ): string {
	return '<p><img class="wp-image-' . $att . '" src="' . esc_url( (string) wp_get_attachment_url( $att ) ) . '" width="1000" height="500" style="width:240px;height:120px" loading="' . $loading . '" alt="T17 auto"></p>';
}

test(
	'수정 17 Ruling 2 A(공개 응답 — Codex wp-auto12) — 직원 공지 본문(직원 KSES)의 첨부 그림(원본 1000×500 + 파생, 직원 원문에는 srcset·sizes 없음 — WP 가 붙인다) loading=lazy → eager 만 바꿈(같은 240px 표시 폭에서 300px 그림 → 1000px 그림): 원장 승인 111 → 같은 lazy(속성 사이 공백만 다름) 111 → eager 바로 다음 공개 000 · 저장 3 · 승인 계산 out:body 다름',
	function () {
		$att = kplant_t7_image( 'staff1', kplant_t10_name( 't17auto' ), 1000, 500 );
		try {
			$meta = wp_get_attachment_metadata( $att );
			assert_same( true, isset( $meta['sizes'] ) && array() !== $meta['sizes'], '재현 조건 — 첨부 파생 크기(srcset 후보) ' . wp_json_encode( $meta['sizes'] ?? null ) );
			kplant_t16_live(
				array(
					'lazy → eager(WP auto sizes)' => array(
						'field'    => 'content',
						'priority' => 9,
						'a'        => kplant_t17_wp_img( $att, 'lazy' ),
						'same'     => array( str_replace( '" alt=', '"  alt=', kplant_t17_wp_img( $att, 'lazy' ) ) ),
						'b'        => kplant_t17_wp_img( $att, 'eager' ),
						'seen_b'   => 'loading="eager"',
					),
				),
				'Ruling 2'
			);
		} finally {
			kplant_t6_cleanup( $att );
		}
	}
);

test(
	'수정 17 Ruling 2 과잉 차단(코디네이터 조건 2) — 첨부 그림 1·3·5·6장(카운터 기준 3 넘김) 페이지를 원장이 게시: 익명·직원·원장 × 데스크톱·모바일 공개 111(새 요청마다 카운터 0 — 시험 도우미) · 원장 편집 패널(?context=edit) 검토 값 그대로 · 점검 화면 계산(여러 페이지를 한 요청에서 — rows) 해제·차이 줄 없음 · 저장 3 / 승인 계산 렌더와 공개 응답의 그림 loading·sizes 가 똑같다(auto 를 떼지 않고)',
	function () {
		$att   = kplant_t7_image( 'staff1', kplant_t10_name( 't17many' ), 1000, 500 );
		$pages = array();
		$rows  = array();
		$probe = static function ( $html ) use ( &$rows ) {
			if ( kplant_t12_on( 'T17_MANY' ) && in_the_loop() ) { // 승인 계산·공개 응답(메인 루프) — REST content.rendered(루프 밖, 검토 표시 없음)는 뺀다.
				preg_match_all( '~<img\b[^>]*>~', (string) $html, $m );
				$row = array();
				foreach ( $m[0] as $img ) {
					$row[] = array( preg_match( '~\bloading="([^"]*)"~', $img, $l ) ? $l[1] : null, preg_match( '~\bsizes="([^"]*)"~', $img, $s ) ? $s[1] : null );
				}
				if ( array() !== $row ) {
					$rows[ Fingerprint::busy() ? 'approve' : 'served' ][] = $row;
				}
			}
			return $html;
		};
		add_filter( 'the_content', $probe, PHP_INT_MAX );
		try {
			$approved = array( get_user_by( 'login', 'director1' )->ID, '2026-11-17' );
			foreach ( array( 1, 3, 5, 6 ) as $n ) {
				$page    = kplant_t10_publish( kplant_t12_paragraph( "원장 확인 본문 T17_MANY $n" ) . str_repeat( kplant_t10_image_block( $att ), $n ) );
				$pages[] = $page;
				assert_same( $approved, kplant_t11_raw_review( $page ), "그림 $n 장 원장 승인" );
			}
			foreach ( $pages as $i => $page ) {
				$rows = array();
				foreach ( array( '' => '익명', 'staff1' => '직원', 'director1' => '원장' ) as $login => $who ) {
					foreach ( array( '데스크톱' => KPLANT_T14_DESKTOP, '모바일' => KPLANT_T14_MOBILE ) as $device => $env ) {
						kplant_t12_assert_shown( kplant_t14_env( $env, null, static fn() => kplant_t12_view( $page, $login ) ), "그림 페이지 $i · $who · $device" );
					}
				}
				kplant_t11_next_request();
				$panel = kplant_t6_rest_req_as( 'director1', 'GET', "/wp/v2/pages/$page", array( 'context' => 'edit' ) );
				assert_same( array( 200, $approved[0], $approved[1] ), array( $panel->get_status(), (int) ( $panel->get_data()['meta']['kplant_reviewed_by'] ?? 0 ), (string) ( $panel->get_data()['meta']['kplant_reviewed_at'] ?? '' ) ), "그림 페이지 $i · 원장 편집 패널 검토 값" );
				Fingerprint::freshly( static fn() => Fingerprint::extract( get_post( $page ) ) ); // 같은 요청 안 승인 계산 한 번 더(카운터가 이미 오른 뒤).
				$served = $rows['served'] ?? array();
				$app    = $rows['approve'] ?? array();
				assert_same( true, array() !== $served && array() !== $app, "그림 페이지 $i · 실측 조건 — 승인 계산·공개 응답 렌더를 모두 봤다" );
				foreach ( array_merge( $served, $app ) as $k => $row ) {
					assert_same( $app[0], $row, "그림 페이지 $i · 그림 loading·sizes — 승인 계산 = 공개 응답($k)" );
				}
			}
			kplant_t11_next_request();
			$audit = kplant_t6_as( 'admin', static fn(): array => ReviewAudit::rows() ); // 점검 화면 = 여러 페이지를 한 요청에서 승인 계산.
			foreach ( $pages as $i => $page ) {
				assert_same( array(), array_values( array_filter( $audit, static fn( array $r ): bool => $r['id'] === $page ) ), "그림 페이지 $i · 점검 화면에 해제·차이 줄 없음" );
				assert_same( $approved, kplant_t11_raw_review( $page ), "그림 페이지 $i · 저장 기록 그대로(3)" );
			}
		} finally {
			remove_filter( 'the_content', $probe, PHP_INT_MAX );
			kplant_t6_cleanup( ...array_merge( $pages, array( $att ) ) );
		}
	}
);

test(
	'수정 17 Ruling 3 정규화(C12-3 — sup·sub) — 첨자는 글자 줄 안 표시 ⟪sup⟫·⟪sub⟫(여닫음): 10<sup>2</sup> ≠ 10<sub>2</sub> ≠ 102 · 첨자 범위 · 첨자 앞 공백(인라인 경계 — BREAKS 에서 뺐다) → 다른 지문 / 첨자 뒤 공백 여러 칸 → 같은 지문',
	function () {
		kplant_t16_differ(
			array(
				'sup ↔ sub'           => array( '<p>10<sup>2</sup> mg</p>', '<p>10<sub>2</sub> mg</p>' ),
				'sup ↔ 없음'          => array( '<p>10<sup>2</sup> mg</p>', '<p>102 mg</p>' ),
				'sub ↔ 없음'          => array( '<p>H<sub>2</sub>O</p>', '<p>H2O</p>' ),
				'sup ↔ 공백'          => array( '<p>10<sup>2</sup> mg</p>', '<p>10 2 mg</p>' ),
				'sup 범위'            => array( '<p>10<sup>2 mg</sup></p>', '<p>10<sup>2</sup> mg</p>' ),
				'sup 앞 공백(인라인)' => array( '<p>10 <sup>2</sup> mg</p>', '<p>10<sup>2</sup> mg</p>' ),
			),
			'Ruling 3'
		);
		kplant_t16_same( array( 'sup 뒤 공백 여러 칸' => array( "<p>10<sup>2</sup>  \n mg</p>", '<p>10<sup>2</sup> mg</p>' ) ), 'Ruling 3' );
	}
);

test(
	'수정 17 Ruling 4 정규화(C12-4 — 원문 공백 문맥) — pre·listing·xmp·textarea 안(그 안 인라인·링크·블록, 겹친 pre 도) 공백·줄바꿈·탭은 그대로(글자 줄 안 표시 ⟪%20⟫·⟪%0A⟫·⟪%09⟫ — 줄 구조와 섞이지 않는다): 한 칸 ↔ 두 칸 · 줄바꿈 ↔ 공백 · 탭 ↔ 공백 · 빈 줄 수 · 글자 그대로 ⟪%20⟫·%20 ↔ 공백 → 다른 지문 / HTML 파서가 버리는 pre·listing·textarea 여는 태그 바로 뒤 줄바꿈 하나는 맞춘다(xmp 는 파서가 남겨 다름)·CRLF = LF·pre 가 끝난 뒤는 그대로 합침 → 같은 지문',
	function () {
		kplant_t16_differ(
			array(
				'pre 한 칸 ↔ 두 칸'          => array( '<pre>take 1 mg</pre>', '<pre>take  1 mg</pre>' ),
				'pre 줄바꿈 ↔ 공백'          => array( "<pre>take\n1 mg</pre>", '<pre>take 1 mg</pre>' ),
				'pre 탭 ↔ 공백'              => array( "<pre>a\tb</pre>", '<pre>a b</pre>' ),
				'pre 빈 줄 수'               => array( "<pre>a\n\nb</pre>", "<pre>a\nb</pre>" ),
				'pre ↔ p(두 칸)'             => array( '<pre>a  b</pre>', '<p>a  b</p>' ),
				'pre 끝 줄바꿈'              => array( "<pre>a\n</pre>", '<pre>a</pre>' ),
				'pre 글자 ⟪%20⟫ ↔ 공백'      => array( '<pre>a⟪%20⟫b</pre>', '<pre>a b</pre>' ),
				'pre 글자 %20 ↔ 공백'        => array( '<pre>a%20b</pre>', '<pre>a b</pre>' ),
				'listing 두 칸'              => array( '<listing>a  b</listing>', '<listing>a b</listing>' ),
				'xmp 두 칸'                  => array( '<xmp>a  b</xmp>', '<xmp>a b</xmp>' ),
				'xmp 첫 줄바꿈(파서가 남김)' => array( "<xmp>\na</xmp>", '<xmp>a</xmp>' ),
				'textarea 두 칸'             => array( '<textarea>a  b</textarea>', '<textarea>a b</textarea>' ),
				'textarea ↔ 글자'            => array( '<p>a<textarea>b</textarea>c</p>', '<p>a b c</p>' ),
				'textarea ↔ 공백 사이 글자'  => array( '<p>a <textarea>b</textarea> c</p>', '<p>a b c</p>' ),
				'pre 줄바꿈 ↔ img 줄(줄 구조와 섞이지 않는다)' => array( "<pre>A\nimg /x [] alt=</pre>", '<p>A<img src="/x" alt=""></p>' ),
				'겹친 pre'                   => array( '<pre>a<pre>b  c</pre></pre>', '<pre>a<pre>b c</pre></pre>' ),
				'pre 안 인라인'              => array( '<pre><b>a  b</b></pre>', '<pre><b>a b</b></pre>' ),
				'pre 안 링크'                => array( '<pre><a href="/t17/a/">a  b</a></pre>', '<pre><a href="/t17/a/">a b</a></pre>' ),
				'pre 안 블록(상속)'          => array( '<pre><div>a  b</div></pre>', '<pre><div>a b</div></pre>' ),
			),
			'Ruling 4'
		);
		kplant_t16_same(
			array(
				'pre 첫 줄바꿈(파서가 버림)'      => array( "<pre>\na</pre>", '<pre>a</pre>' ),
				'listing 첫 줄바꿈(파서가 버림)'  => array( "<listing>\na</listing>", '<listing>a</listing>' ),
				'textarea 첫 줄바꿈(파서가 버림)' => array( "<textarea>\na</textarea>", '<textarea>a</textarea>' ),
				'pre CRLF = LF'                   => array( "<pre>a\r\nb</pre>", "<pre>a\nb</pre>" ),
				'pre 끝난 뒤는 합침'              => array( '<pre>a</pre>b  c', '<pre>a</pre>b c' ),
			),
			'Ruling 4'
		);
	}
);

test(
	'수정 17 Ruling 5 정규화(C12-5 — 목록 종류) — ol·ul·menu·dir 과 li 의 여닫음 표시(⟪ol⟫·⟪li⟫ — UA 가 그리는 번호·글머리): ol ↔ ul ↔ menu ↔ dir · 중첩 ↔ 평평 · 항목 수 · 목록 ↔ 문단 → 다른 지문 / 수정 16 의 ol·li 속성은 같은 표시 안 칸(⟪ol start=3⟫ — 겹치지 않는다)',
	function () {
		kplant_t16_differ(
			array(
				'ol ↔ ul'           => array( '<ol><li>첫째</li><li>둘째</li></ol>', '<ul><li>첫째</li><li>둘째</li></ul>' ),
				'ul ↔ menu'         => array( '<ul><li>가</li></ul>', '<menu><li>가</li></menu>' ),
				'ul ↔ dir'          => array( '<ul><li>가</li></ul>', '<dir><li>가</li></dir>' ),
				'ol ↔ dir'          => array( '<ol><li>가</li></ol>', '<dir><li>가</li></dir>' ),
				'중첩 ↔ 평평'       => array( '<ul><li>가<ul><li>나</li></ul></li></ul>', '<ul><li>가</li><li>나</li></ul>' ),
				'항목 수'           => array( '<ul><li>가 나</li></ul>', '<ul><li>가</li><li>나</li></ul>' ),
				'목록 ↔ 문단'       => array( '<ul><li>가</li></ul>', '<p>가</p>' ),
				'목록 끝 범위'      => array( '<ul><li>가</li></ul><p>나</p>', '<ul><li>가</li><li>나</li></ul>' ),
				'ol start(수정 16)' => array( '<ol start="3"><li>가</li></ol>', '<ol><li>가</li></ol>' ),
			),
			'Ruling 5'
		);
		assert_same( '⟪ol start=3⟫⟪li⟫가⟪/li⟫⟪/ol⟫', Fingerprint::normalize( '<ol start="3"><li>가</li></ol>' ), 'ol 속성 칸은 여닫음 표시 안(겹치지 않는다)' );
	}
);

test(
	'수정 17 Ruling 6 정규화(C12-6 — 폼 소유) — 폼에 딸린 요소(button·fieldset·input·object·output·select·textarea)의 form 속성과 form 의 id(있을 때만): input form=A ↔ B(Codex — 보내는 곳 /a ↔ /b) · form id · 각 요소의 form → 다른 지문',
	function () {
		$two = '<form id="A" action="/a"></form><form id="B" action="/b"></form>';
		kplant_t16_differ(
			array(
				'Codex input form A ↔ B' => array( $two . '<input name="dose" value="10" form="A">', $two . '<input name="dose" value="10" form="B">' ),
				'input form 있음 ↔ 없음' => array( $two . '<input name="dose" value="10" form="A">', $two . '<input name="dose" value="10">' ),
				'form id'                => array( '<form id="A" action="/a"></form><input form="A">', '<form id="C" action="/a"></form><input form="A">' ),
				'form id 있음 ↔ 없음'    => array( '<form id="A" action="/a"></form><input form="A">', '<form action="/a"></form><input form="A">' ),
				'button form'            => array( $two . '<button form="A">보내기</button>', $two . '<button form="B">보내기</button>' ),
				'select form'            => array( $two . '<select name="s" form="A"><option>1</option></select>', $two . '<select name="s" form="B"><option>1</option></select>' ),
				'textarea form'          => array( $two . '<textarea name="t" form="A">가</textarea>', $two . '<textarea name="t" form="B">가</textarea>' ),
				'fieldset form'          => array( $two . '<fieldset form="A"><input name="a"></fieldset>', $two . '<fieldset form="B"><input name="a"></fieldset>' ),
				'object form'            => array( $two . '<object data="/t17/o.png" form="A"></object>', $two . '<object data="/t17/o.png" form="B"></object>' ),
				'output form'            => array( $two . '<output name="o" form="A">1</output>', $two . '<output name="o" form="B">1</output>' ),
			),
			'Ruling 6'
		);
	}
);

test(
	'수정 17 Ruling 7 정규화(O-6 — 태그 경계 공백) — 인라인 태그 줄(img·a·영상 등)·인라인 블록(button·input 등)이 글자를 끊을 때 앞뒤에 실제 공백이 있었는지가 지문에 든다(CSS 공백 합침: 인라인 경계를 넘는 연속 공백은 하나, 블록 경계 앞뒤 공백은 없음): 글자-링크-글자 · 링크 뒤 · 인접 링크 · 그림 앞·뒤·사이 · 영상 · 빈 요소·주석·br · 인라인 블록 앞뒤 · 첨자 · pre 안 링크 경계 → 다른 지문(모든 경계에 공백을 덧붙이지 않는다 — 붙은 단어를 떼지 않는다) / 경계 넘는 공백 여러 칸·링크 안 앞 공백·주석·빈 span 사이 공백·블록·표 칸·버튼 안 앞뒤 공백 → 같은 지문',
	function () {
		$link = static fn( string $text ): string => '<a href="/t17/a/">' . $text . '</a>';
		kplant_t16_differ(
			array(
				'글자-링크-글자(the rapist)'  => array( '<p>the' . $link( 'rapist' ) . '</p>', '<p>the ' . $link( 'rapist' ) . '</p>' ),
				'링크 뒤'                     => array( '<p>' . $link( 'the' ) . 'rapist</p>', '<p>' . $link( 'the' ) . ' rapist</p>' ),
				'인접 링크'                   => array( '<p><a href="/t17/a/">A</a><a href="/t17/b/">B</a></p>', '<p><a href="/t17/a/">A</a> <a href="/t17/b/">B</a></p>' ),
				'그림 앞'                     => array( '<p>the<img src="/t17/x.png" alt="">rapist</p>', '<p>the <img src="/t17/x.png" alt="">rapist</p>' ),
				'그림 뒤'                     => array( '<p>the<img src="/t17/x.png" alt="">rapist</p>', '<p>the<img src="/t17/x.png" alt=""> rapist</p>' ),
				'그림 사이'                   => array( '<p><img src="/t17/a.png" alt=""><img src="/t17/b.png" alt=""></p>', '<p><img src="/t17/a.png" alt=""> <img src="/t17/b.png" alt=""></p>' ),
				'영상'                        => array( '<p>a<video src="/t17/v.mp4"></video>b</p>', '<p>a <video src="/t17/v.mp4"></video>b</p>' ),
				'빈 인라인 요소'              => array( '<p>a<span></span>b</p>', '<p>a <span></span>b</p>' ),
				'주석'                        => array( '<p>a<!-- x -->b</p>', '<p>a <!-- x -->b</p>' ),
				'br'                          => array( '<p>a<br>b</p>', '<p>ab</p>' ),
				'빈 버튼 뒤(인라인 블록)'     => array( '<p>a <button></button> b</p>', '<p>a <button></button>b</p>' ),
				'input 뒤(인라인 블록)'       => array( '<p>a <input> b</p>', '<p>a <input>b</p>' ),
				'첨자 앞'                     => array( '<p>10 <sup>2</sup></p>', '<p>10<sup>2</sup></p>' ),
				'pre 안 링크 경계'            => array( '<pre>a' . $link( 'b' ) . '</pre>', '<pre>a ' . $link( 'b' ) . '</pre>' ),
				'링크 안 앞 공백(글자 붙음)'  => array( '<p>the' . $link( 'rapist' ) . '</p>', '<p>the' . $link( ' rapist' ) . '</p>' ),
				// 차분 퍼징 자가 점검(fuzz12 marked-boundary — Chrome): q 는 UA 가 여닫는 따옴표를 그린다(::before·::after) — 안 끝 공백은 닫는 따옴표 앞이라 그려진다.
				'q 안 끝 공백(“A ” ↔ “A”)'    => array( "<p><q>A\n</q></p>", "<p><q>A</q>\n</p>" ),
				'q 안 앞 공백(“ A” ↔ “A”)'    => array( '<p><q> A</q></p>', '<p> <q>A</q></p>' ),
			),
			'Ruling 7'
		);
		kplant_t16_same(
			array(
				'경계 넘는 공백 여러 칸'       => array( "<p>the  \n " . $link( 'rapist' ) . '</p>', '<p>the ' . $link( 'rapist' ) . '</p>' ),
				'링크 안 앞 공백(앞에 공백)'   => array( '<p>the ' . $link( ' rapist' ) . '</p>', '<p>the ' . $link( 'rapist' ) . '</p>' ),
				'주석 사이 공백'               => array( '<p>a <!-- x --> b</p>', '<p>a b</p>' ),
				'빈 span 사이 공백'            => array( '<p>a <span> </span> b</p>', '<p>a b</p>' ),
				'블록 경계 앞뒤 공백'          => array( '<p> ' . $link( 'A' ) . ' </p>', '<p>' . $link( 'A' ) . '</p>' ),
				'블록 사이 공백'               => array( '<p>A</p> <p>B</p>', '<p>A</p><p>B</p>' ),
				'블록 끝·처음 공백'            => array( '<p>A </p><p> B</p>', '<p>A</p><p>B</p>' ),
				'표시 넘어 블록 끝 공백'       => array( '<p><del>A </del></p><p>B</p>', '<p><del>A</del></p><p>B</p>' ),
				'표 칸 앞뒤 공백'              => array( '<table><tr><td> A </td></tr></table>', '<table><tr><td>A</td></tr></table>' ),
				'버튼 안 앞뒤 공백'            => array( '<p>a <button> x </button> b</p>', '<p>a <button>x</button> b</p>' ),
				'버튼 안 앞 공백(바깥 글자 붙음)' => array( '<p>a<button> x</button>b</p>', '<p>a<button>x</button>b</p>' ),
				'그림 앞 공백 여러 칸'         => array( '<p>the   <img src="/t17/x.png" alt=""></p>', '<p>the <img src="/t17/x.png" alt=""></p>' ),
				'문단 안 그림 앞뒤(블록 경계)' => array( '<p> <img src="/t17/x.png" alt=""> </p>', '<p><img src="/t17/x.png" alt=""></p>' ),
				'q 뒤 블록 끝 공백'            => array( "<p><q>A</q>\n</p>", '<p><q>A</q></p>' ),
			),
			'Ruling 7'
		);
	}
);

test(
	'수정 17 Ruling 8 정규화(O-7 — 범위 끝) — 링크 끝(⟪/a⟫)과 표 구조(⟪table⟫·⟪caption⟫·⟪thead⟫·⟪tbody⟫·⟪tfoot⟫ 여닫음)를 넣는다 — 구조는 이 워드프레스 WP_HTML_Processor(트리 빌더)가 브라우저처럼 정한다(암묵 닫힘·가상 tbody·a 안 a): 링크 끝 · 표 끝 · caption · thead↔tbody · tfoot 자리 · 중첩 표 끝 → 다른 지문 / 해석기가 포기하는 잘못된 HTML(표 안 맨 글자 foster parenting·블록을 넘는 닫히지 않은 서식 태그·남은 </a>·<plaintext>)과 조각 해석이 버리는 <body>·<html> 속성 병합은 원문 그대로(⟪!⟫ — 닫힌 쪽) / 닫히지 않은 td·생략한 tbody·a 안 a(파서가 앞 링크를 닫음)·칸 끝에서 닫히는 del → 같은 지문',
	function () {
		kplant_t16_differ(
			array(
				'링크 끝'                             => array( '<p><a href="/t17/a/">one</a>two</p>', '<p><a href="/t17/a/">onetwo</a></p>' ),
				'링크 끝 공백'                        => array( '<p><a href="/t17/a/">one</a> two</p>', '<p><a href="/t17/a/">one two</a></p>' ),
				'링크 끝 — 그림'                      => array( '<p><a href="/t17/a/"><img src="/t17/x.png" alt=""></a>two</p>', '<p><a href="/t17/a/"><img src="/t17/x.png" alt="">two</a></p>' ),
				'링크 안 블록'                        => array( '<a href="/t17/a/"><p>one</p></a><p>two</p>', '<a href="/t17/a/"><p>one</p><p>two</p></a>' ),
				'표 끝 ↔ 칸 안'                       => array( '<table><tr><td>A</td></tr></table>B', '<table><tr><td>A B</td></tr></table>' ),
				'표 끝 ↔ 다음 줄 칸'                  => array( '<table><tr><td>A</td></tr></table><p>B</p>', '<table><tr><td>A</td></tr><tr><td>B</td></tr></table>' ),
				'caption ↔ 칸'                        => array( '<table><caption>C</caption><tr><td>A</td></tr></table>', '<table><tr><td>C A</td></tr></table>' ),
				'thead ↔ tbody'                       => array( '<table><thead><tr><td>A</td></tr></thead></table>', '<table><tbody><tr><td>A</td></tr></tbody></table>' ),
				'tfoot 자리'                          => array( '<table><tfoot><tr><td>F</td></tr></tfoot><tbody><tr><td>B</td></tr></tbody></table>', '<table><tbody><tr><td>F</td></tr><tr><td>B</td></tr></tbody></table>' ),
				'중첩 표 끝'                          => array( '<table><tr><td>X<table><tr><td>Y</td></tr></table>Z</td></tr></table>', '<table><tr><td>X<table><tr><td>Y Z</td></tr></table></td></tr></table>' ),
				'표 안 맨 글자(foster — 원문 그대로)' => array( '<table><tr><td>A</td></tr>B</table>', '<table><tr><td>A B</td></tr></table>' ),
				'블록 넘는 a(원문 그대로)'            => array( '<p><a href="/t17/a/">one</p><p>two</p>', '<p><a href="/t17/a/">one</a></p><p>two</p>' ),
				'남은 </a>(원문 그대로)'              => array( '<a href="/t17/1/">x<a href="/t17/2/">y</a>z</a>', '<a href="/t17/1/">x</a><a href="/t17/2/">y</a>z' ),
			),
			'Ruling 8'
		);
		kplant_t16_same(
			array(
				'닫히지 않은 td'                => array( '<table><tr><td>A<td>B</table>', '<table><tr><td>A</td><td>B</td></tr></table>' ),
				'생략한 tbody'                  => array( '<table><tr><td>A</td></tr></table>', '<table><tbody><tr><td>A</td></tr></tbody></table>' ),
				'a 안 a(파서가 앞 링크를 닫음)' => array( '<a href="/t17/1/">x<a href="/t17/2/">y</a>z', '<a href="/t17/1/">x</a><a href="/t17/2/">y</a>z' ),
				'칸 끝에서 닫히는 del'          => array( '<table><tr><td><del>A</td><td>B</del></td></tr></table>', '<table><tr><td><del>A</del></td><td>B</td></tr></table>' ),
			),
			'Ruling 8'
		);
		foreach ( array( '<table><tr><td>A</td></tr>B</table>', '<plaintext>pl<b>x', '<body background="/t17/a.png"><p>가</p></body>', '<html dir="rtl"><p>가</p></html>', '<p><b>a</p><p>b</b></p>' ) as $html ) {
			assert_same( '⟪!⟫' . $html, Fingerprint::normalize( $html ), '해석기가 포기하거나 조각 해석이 속성을 버리는 HTML 은 원문 그대로 ' . $html );
		}
		assert_same( false, str_starts_with( Fingerprint::normalize( '<p>⟪!⟫가</p>' ), '⟪!⟫' ), '글자 ⟪!⟫ 는 원문 그대로 표시가 아니다(두 번 쓴다)' );
	}
);

test(
	'수정 17 Ruling 9 정규화(NBSP — 공백 합침 범위) — pre 밖 공백 합침은 HTML·CSS 문서 공백 5자(U+0009·U+000A·U+000C·U+000D·U+0020)만: NBSP·U+2003·U+3000·U+2028·U+0085 는 그대로(브라우저가 합치지 않는다) → 다른 지문 / 문서 공백 5자 연속 → 한 칸(같은 지문) / img alt 도 같은 규칙',
	function () {
		kplant_t16_differ(
			array(
				'NBSP ↔ 공백'      => array( '<p>A&nbsp;B</p>', '<p>A B</p>' ),
				'NBSP 둘 ↔ 하나'   => array( '<p>A&nbsp;&nbsp;B</p>', '<p>A&nbsp;B</p>' ),
				'NBSP 앞뒤 공백'   => array( '<p>A &nbsp; B</p>', '<p>A B</p>' ),
				'U+2003 EM SPACE'  => array( '<p>A&#x2003;B</p>', '<p>A B</p>' ),
				'U+3000 전각 공백' => array( "<p>A\u{3000}B</p>", '<p>A B</p>' ),
				'U+2028 줄 구분'   => array( '<p>A&#x2028;B</p>', '<p>A B</p>' ),
				'U+0085 NEL'       => array( "<p>A\u{0085}B</p>", '<p>A B</p>' ),
				'img alt NBSP'     => array( '<img src="/t17/a.png" alt="가&nbsp;나">', '<img src="/t17/a.png" alt="가 나">' ),
			),
			'Ruling 9'
		);
		kplant_t16_same(
			array(
				'문서 공백 5자 연속' => array( "<p>A \t\n\x0C\r\n  B</p>", '<p>A B</p>' ),
				'img alt 탭·줄바꿈'  => array( "<img src=\"/t17/a.png\" alt=\"가\t\n나\">", '<img src="/t17/a.png" alt="가 나">' ),
			),
			'Ruling 9'
		);
	}
);

test(
	'수정 17 Ruling 3~5·7~9 A(공개 응답 — 직원 KSES 본문) — sup → sub(C12-3) · pre 한 칸 → 두 칸(C12-4) · ol → ul(C12-5) · the <a>rapist → the<a>rapist(O-6) · 링크 끝(O-7) · 표 끝(O-7) · 공백 → NBSP: 원장 승인 111 → 직원이 바꿈 → 바로 다음 공개 000 · 저장 3 · 승인 계산 out:body 다름',
	function () {
		kplant_t16_live(
			array(
				'sup → sub(C12-3)'      => array( 'field' => 'content', 'a' => '<p>T17 하루 10<sup>2</sup> mg</p>', 'b' => '<p>T17 하루 10<sub>2</sub> mg</p>', 'seen_b' => '<sub>2</sub>' ),
				'pre 두 칸(C12-4)'      => array( 'field' => 'content', 'a' => '<pre>T17 take 1 mg</pre>', 'b' => '<pre>T17 take  1 mg</pre>', 'seen_b' => 'take  1 mg' ),
				'ol → ul(C12-5)'        => array( 'field' => 'content', 'a' => '<ol><li>T17 첫째</li><li>T17 둘째</li></ol>', 'b' => '<ul><li>T17 첫째</li><li>T17 둘째</li></ul>', 'seen_b' => '<ul><li>T17 첫째' ),
				'the rapist(O-6)'       => array( 'field' => 'content', 'a' => '<p>T17 the <a href="/t17-link/">rapist</a></p>', 'b' => '<p>T17 the<a href="/t17-link/">rapist</a></p>', 'seen_b' => 'the<a href="/t17-link/">rapist</a>' ),
				'링크 끝(O-7)'          => array( 'field' => 'content', 'a' => '<p><a href="/t17-a/">T17 one</a>two</p>', 'b' => '<p><a href="/t17-a/">T17 onetwo</a></p>', 'seen_b' => 'T17 onetwo</a>' ),
				'표 끝(O-7)'            => array( 'field' => 'content', 'a' => '<table><tbody><tr><td>T17 A</td></tr></tbody></table><p>T17 B</p>', 'b' => '<table><tbody><tr><td>T17 A T17 B</td></tr></tbody></table>', 'seen_b' => '<td>T17 A T17 B</td>' ),
				'공백 → NBSP(Ruling 9)' => array( 'field' => 'content', 'a' => '<p>T17 10 mg</p>', 'b' => '<p>T17 10&nbsp;mg</p>', 'seen_b' => 'T17 10&nbsp;mg' ),
			),
			'Ruling 3~9'
		);
	}
);

test(
	'수정 17 Ruling 6 A(공개 응답 — C12-6, P2: 직원 KSES 는 form·input 을 지운다 → 원장 원문·직접 SQL 길) — 원천에 두 폼(id A·B)과 input form=A → form=B(보내는 곳 /t17-a → /t17-b): 원장 승인 111 → 바로 다음 공개 000 · 저장 3 · 승인 계산 out:body 다름',
	function () {
		$two = '<form id="t17A" action="/t17-a/"></form><form id="t17B" action="/t17-b/"></form>';
		kplant_t16_live(
			array(
				'input form A → B' => array( 'field' => 'content', 'write' => 'sql', 'a' => $two . '<input type="submit" name="dose" value="10" form="t17A">', 'b' => $two . '<input type="submit" name="dose" value="10" form="t17B">', 'seen_b' => 'form="t17B"' ),
			),
			'Ruling 6'
		);
	}
);

test(
	'수정 17 Ruling 2 관리 화면 문맥(코디네이터 조건 — is_admin) — 워드프레스는 관리 화면(is_admin 참 — current_screen·WP_ADMIN)에서 본문 그림을 늘 lazy(sizes auto)로 그린다: 승인 계산 렌더 동안만 화면을 앞 화면(WP_Screen::get(\'front\') — in_admin 거짓)으로 두고 끝나면(예외·recover·겹친 렌더) 원래 값(키 유무·null·같은 객체): 관리 화면 문맥 승인 계산 = 공개 응답(그림 loading·sizes) · 다른 조각 없음 · 점검 화면(rows) 그림 5·6장 페이지 줄 없음·저장 3 / is_admin 거짓이면 화면을 건드리지 않는다',
	function () {
		require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
		require_once ABSPATH . 'wp-admin/includes/screen.php';
		$att    = 0;
		$pages  = array();
		$seen   = array();
		$served = null;
		$mode   = '';
		$inner  = 0;
		$extra  = array();
		$imgs   = static function ( string $html ): array {
			preg_match_all( '~<img\b[^>]*wp-image[^>]*>~', $html, $m );
			return array_map( static fn( string $i ): array => array( preg_match( '~\bloading="([^"]*)"~', $i, $l ) ? $l[1] : null, preg_match( '~\bsizes="([^"]*)"~', $i, $s ) ? $s[1] : null ), $m[0] );
		};
		$spy    = static function ( $html ) use ( &$seen, &$served, &$mode, &$inner, $imgs ) {
			if ( ! kplant_t12_on( 'T17_ADMIN' ) || ! in_the_loop() ) {
				return $html;
			}
			if ( ! Fingerprint::busy() ) {
				$served = $served ?? $imgs( (string) $html ); // 새 요청 공개 응답(시험 도우미 — 카운터 0, is_admin 거짓).
				return $html;
			}
			$seen[] = array( is_admin(), isset( $GLOBALS['current_screen'] ) ? $GLOBALS['current_screen']->id : null, $imgs( (string) $html ) );
			if ( 'boom' === $mode ) {
				$mode = '';
				throw new RuntimeException( 'T17 관리 화면 렌더 중 예외' );
			}
			if ( 'recover' === $mode ) {
				$mode = '';
				Fingerprint::recover();
				$seen[] = array( is_admin(), isset( $GLOBALS['current_screen'] ) ? $GLOBALS['current_screen']->id : null );
			}
			if ( 'nest' === $mode && $inner > 0 ) {
				$mode = '';
				Fingerprint::freshly( static fn() => Fingerprint::extract( get_post( $inner ) ) );
				$seen[] = array( is_admin(), isset( $GLOBALS['current_screen'] ) ? $GLOBALS['current_screen']->id : null );
			}
			return $html;
		};
		$had = array_key_exists( 'current_screen', $GLOBALS );
		$old = $GLOBALS['current_screen'] ?? null;
		add_filter( 'the_content', $spy, PHP_INT_MAX );
		try {
			$att      = kplant_t7_image( 'staff1', kplant_t10_name( 't17admin' ), 1000, 500 );
			$approved = array( get_user_by( 'login', 'director1' )->ID, '2026-11-17' );
			foreach ( array( 5, 6 ) as $n ) {
				$pages[] = kplant_t10_publish( kplant_t12_paragraph( "원장 확인 본문 T17_ADMIN $n" ) . str_repeat( kplant_t10_image_block( $att ), $n ) );
			}
			$inner   = kplant_t10_publish( kplant_t12_paragraph( '원장 확인 본문 T17_ADMIN 안쪽' ) . kplant_t10_image_block( $att ) );
			$pages[] = $inner;
			kplant_t12_view( $pages[0] );
			assert_same( 5, count( (array) $served ), '실측 조건 — 새 요청 공개 응답의 그림 5장 ' . wp_json_encode( $served ) );
			$screen = WP_Screen::get( 'tools_page_kplant-review-check' );
			foreach ( array( '', 'boom', 'recover', 'nest' ) as $m ) {
				$one     = '' === $m ? $pages[0] : kplant_t10_publish( kplant_t12_paragraph( "원장 확인 본문 T17_ADMIN $m" ) . str_repeat( kplant_t10_image_block( $att ), 5 ) ); // 예외·복구는 경우마다 새 페이지(core/post-content 재귀 방지 static — 수정 14 와 같다).
				if ( $one !== $pages[0] ) {
					$extra[] = $one; // 점검·다른 조각 확인에서는 뺀다(예외로 멈춘 렌더의 재귀 방지 static 이 남는다).
				}
				$GLOBALS['current_screen'] = $screen;
				assert_same( true, is_admin(), "$m · 재현 조건 — 관리 화면 문맥(is_admin 참)" );
				$seen    = array();
				$mode    = $m;
				$error   = null;
				$filters = $GLOBALS['wp_current_filter'];
				kplant_t11_next_request();
				try {
					Fingerprint::freshly( static fn() => Fingerprint::extract( get_post( $one ) ) );
				} catch ( RuntimeException $e ) {
					$error                        = $e->getMessage();
					$GLOBALS['wp_current_filter'] = $filters; // 시험 위생(필터 안 예외 — 카운터 시험과 같다).
				} finally {
					$mode = '';
				}
				assert_same( 'boom' === $m ? 'T17 관리 화면 렌더 중 예외' : null, $error, "$m · 예외 전달" );
				assert_same( array( false, 'front', $served ), $seen[0] ?? null, "$m · 승인 계산 렌더 안 = is_admin 거짓·화면 front·그림 loading·sizes = 새 요청 공개 응답" );
				if ( 'recover' === $m ) {
					assert_same( array( true, 'tools_page_kplant-review-check' ), $seen[1] ?? null, 'recover 직후 = 들어오기 전 화면' );
				} elseif ( 'nest' === $m ) {
					assert_same( array( false, 'front' ), $seen[2] ?? null, '겹친 안쪽 렌더가 끝나도 바깥 렌더는 앞 화면' );
				}
				assert_same( true, ( $GLOBALS['current_screen'] ?? null ) === $screen && is_admin(), "$m · 끝난 뒤 = 들어오기 전 화면(같은 객체·is_admin 참)" );
				assert_same( array(), ( new ReflectionProperty( Fingerprint::class, 'undo' ) )->getValue(), "$m · 걸린 고정 문맥 없음" );
			}
			// is_admin 거짓이면 화면을 건드리지 않는다(키 유무·null 그대로 — 이 시험 요청에는 WP_ADMIN 이 없다).
			$GLOBALS['current_screen'] = null;
			Fingerprint::freshly( static fn() => Fingerprint::extract( get_post( $pages[0] ) ) );
			assert_same( array( true, null ), array( array_key_exists( 'current_screen', $GLOBALS ), $GLOBALS['current_screen'] ), '화면 키 null 그대로' );
			unset( $GLOBALS['current_screen'] );
			Fingerprint::freshly( static fn() => Fingerprint::extract( get_post( $pages[0] ) ) );
			assert_same( false, array_key_exists( 'current_screen', $GLOBALS ), '화면 키 없음 그대로' );
			// 관리 화면 문맥 승인 계산 = 저장 지문, 점검 화면(여러 페이지를 한 요청에서) 줄 없음·저장 3.
			$GLOBALS['current_screen'] = $screen;
			foreach ( $pages as $i => $page ) {
				kplant_t11_next_request();
				assert_same( array(), Fingerprint::freshly( static fn(): array => Seal::diff( get_post( $page ) ) ), "그림 페이지 $i · 관리 화면 문맥 승인 계산 — 다른 조각 없음" );
			}
			kplant_t11_next_request();
			$audit = kplant_t6_as( 'admin', static fn(): array => ReviewAudit::rows() );
			foreach ( $pages as $i => $page ) {
				assert_same( array(), array_values( array_filter( $audit, static fn( array $r ): bool => $r['id'] === $page ) ), "그림 페이지 $i · 관리 화면 문맥 점검 줄 없음" );
				assert_same( $approved, kplant_t11_raw_review( $page ), "그림 페이지 $i · 저장 기록 그대로(3)" );
			}
		} finally {
			remove_filter( 'the_content', $spy, PHP_INT_MAX );
			if ( $had ) {
				$GLOBALS['current_screen'] = $old;
			} else {
				unset( $GLOBALS['current_screen'] );
			}
			kplant_t6_cleanup( ...array_merge( $pages, $extra, array( $att ) ) );
		}
	}
);

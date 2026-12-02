<?php
/**
 * Task 6 수정 9 — 검토 가능 블록을 "필요한 최소"로(Codex 재확인 5 F1~F5). `pnpm test:php`
 *
 * 코디네이터 결정:
 *  1. 허용 목록(Sources::SEALABLE_BLOCKS)은 T1~T5 패턴·dev 시드·설계서 §5 가 실제로 쓰는 서버 렌더 블록 + 명시 예외만. 목록 밖은 검토 불가(닫힌 쪽).
 *     짧은 코드도 같은 원칙(질문 답 A): core/shortcode 블록을 빼고 SEALABLE_SHORTCODES 를 비운다 — 해석된 본문에 등록된 짧은 코드가 있으면 검토 불가.
 *  2. rank-math/faq-block 이 읽는 것 전부: questions[].imageID·imageUrl(첨부 의존성 — 직원 403·관리자 lapse·지문), 질문 제목·답 문자열
 *     (속성 JSON 안 — 화면에서 wpautop·do_shortcode 로 그려짐)도 본문과 같은 규칙으로 스캔.
 *  3. F5: 검토 기록이 있는 페이지가 검토 불가 본문이 된 채 저장되면(원장·관리자·로그인 없는 cron 모든 경로, 예약 포함) 저장 시점에 0·''.
 *
 * schema.test.php(이름순으로 먼저 불러온다)의 도우미를 쓴다. 만든 글은 시험마다 지운다.
 */

use Kplant\Core\PageMeta;
use Kplant\Core\Seal;
use Kplant\Core\Sources;

/** 최종 허용 목록(결정 1) — 바꾸려면 docs/review-blocks.md 의 "블록 추가 규칙"을 먼저 따른다(읽는 것 전부 → Sources 수집 → 시험 → 목록). */
const KPLANT_T9_SEALABLE = array(
	'core/block',
	'core/footnotes',
	'core/image',
	'core/heading',
	'core/list',
	'core/post-title',
	'core/post-content',
	'core/post-featured-image',
	'kplant/today-bar',
	'kplant/hours-table',
	'kplant/review-badge',
	'rank-math/faq-block',
	'rank-math/rich-snippet',
);

/** 수정 8 의 38개에서 뺀 25개(결정 1) — 들어 있으면 block:{이름} 으로 검토 불가. */
const KPLANT_T9_REMOVED = array(
	'core/gallery',
	'core/cover',
	'core/media-text',
	'core/file',
	'core/video',
	'core/playlist',
	'core/playlist-track',
	'core/button',
	'core/accordion',
	'core/accordion-item',
	'core/tabs',
	'core/tab-list',
	'core/tab-panel',
	'core/icon',
	'core/social-link',
	'core/home-link',
	'core/search',
	'core/loginout',
	'core/shortcode',
	'core/post-excerpt',
	'core/post-date',
	'core/post-time-to-read',
	'core/read-more',
	'core/post-terms',
	'rank-math/howto-block',
);

function kplant_t9_name( string $label ): string {
	return 't6fix9-' . $label . '-' . strtolower( wp_generate_password( 6, false, false ) );
}

/** Rank Math FAQ 블록 — 질문 하나(제목·답·보임 + $extra: imageID·imageUrl 등). 속성은 워드프레스 직렬화(serialize_block_attributes)로. */
function kplant_t9_faq( array $extra, string $answer = '원장 확인 답' ): string {
	$q = array(
		'id'      => 'faq-t9',
		'title'   => '원장 확인 질문',
		'content' => $answer,
		'visible' => true,
	) + $extra;
	return '<!-- wp:rank-math/faq-block ' . serialize_block_attributes( array( 'questions' => array( $q ) ) ) . ' /-->';
}

/** kplant_t9_faq 와 같은 블록이되 속성 JSON 의 슬래시를 모두 \/ 로 이스케이프(유효한 JSON — parse_blocks 는 같은 값으로 푼다). 따옴표·꺾쇠는 serialize_block_attributes 가 \u0022·\u003c 로 이미 이스케이프 — 원문에는 풀린 주소·태그가 없다. */
function kplant_t9_faq_escaped( array $extra, string $answer = '원장 확인 답' ): string {
	$q = array(
		'id'      => 'faq-t9',
		'title'   => '원장 확인 질문',
		'content' => $answer,
		'visible' => true,
	) + $extra;
	return '<!-- wp:rank-math/faq-block ' . str_replace( '/', '\\/', serialize_block_attributes( array( 'questions' => array( $q ) ) ) ) . ' /-->';
}

/** 페이지 $id 의 공개 본문 HTML(단일 화면 흉내 — the_content). */
function kplant_t9_html( int $id ): string {
	return kplant_t6_on_screen( $id, static fn() => apply_filters( 'the_content', get_post( $id )->post_content ) );
}

/** 해석 불완전 사유에 $reason 이 있고 검토 기록을 붙일 수 없다(Seal::sealable 거짓). */
function kplant_t9_assert_unresolved( int $id, string $reason, string $label ): void {
	clean_post_cache( $id );
	Sources::flush();
	$deps = Sources::of( get_post( $id ) );
	assert_same( true, in_array( $reason, $deps['unresolved'], true ), "$label · 해석 불완전 사유 $reason (실제 " . implode( ',', $deps['unresolved'] ) . ')' );
	assert_same( false, Seal::sealable( get_post( $id ) ), "$label · 검토 불가" );
}

/** 저장값(출력 전, 렌더 없이) 검토 기록 [0,''] · 예약 승인 내부 메타 없음. */
function kplant_t9_assert_raw_cleared( int $id, string $label ): void {
	assert_same( array( 0, '' ), kplant_t6_review( $id ), "$label · 저장값(렌더 없음) 검토 기록 0·''" );
	assert_same( null, kplant_t6_pending( $id ), "$label · 예약 승인 내부 메타 없음" );
}

test(
	'수정 9 결정 1 — 허용 목록 = 필요한 최소 13개(T1~T5 패턴·dev 시드·설계서 §5 가 쓰는 서버 렌더 블록 + 명시 예외), 짧은 코드 허용 목록은 비어 있다 / 뺀 25개는 설치본에 등록된 서버 렌더 블록이다(시험이 뜻을 가짐)',
	function () {
		$blocks = ( new ReflectionClassConstant( Sources::class, 'SEALABLE_BLOCKS' ) )->getValue();
		$sorted = $blocks;
		sort( $sorted );
		$expect = KPLANT_T9_SEALABLE;
		sort( $expect );
		assert_same( $expect, $sorted, '허용 목록' );
		assert_same( array(), ( new ReflectionClassConstant( Sources::class, 'SEALABLE_SHORTCODES' ) )->getValue(), '짧은 코드 허용 목록 비어 있음' );
		$registry = WP_Block_Type_Registry::get_instance();
		foreach ( array_merge( KPLANT_T9_SEALABLE, KPLANT_T9_REMOVED ) as $name ) {
			$type = $registry->get_registered( $name );
			assert_same( true, $type instanceof WP_Block_Type && $type->is_dynamic(), "$name — 설치본에 등록된 서버 렌더 블록" );
		}
		foreach ( array( 'core/paragraph', 'core/list-item', 'core/table', 'core/group' ) as $name ) {
			$type = $registry->get_registered( $name );
			assert_same( true, $type instanceof WP_Block_Type && ! $type->is_dynamic(), "$name — 저장 HTML 만 쓰는 정적 블록(목록 해당 없음)" );
		}
	}
);

test(
	'수정 9 결정 1 — 뺀 25개 블록 각각(core/gallery·cover·media-text·file·video·playlist·button·accordion·tabs·icon·social-link·home-link·search·loginout·shortcode·post-excerpt·post-date·post-time-to-read·read-more·post-terms·rank-math/howto-block 등): 원장이 REST 로 게시해도 block:{이름} 해석 불완전 → 검토 기록 없음(저장값·배지·reviewedBy)',
	function () {
		$made = array();
		try {
			foreach ( KPLANT_T9_REMOVED as $name ) {
				$page = $made[] = kplant_t8_director_publish( '<!-- wp:' . $name . ' /-->' );
				kplant_t9_assert_unresolved( $page, "block:$name", $name );
				kplant_t6_assert_no_review_shown( $page, "$name — 원장 게시" );
				assert_same( 'publish', get_post_status( $page ), "$name — 게시는 된다(검토 기록만 없음)" );
			}
		} finally {
			kplant_t6_cleanup( ...$made );
		}
	}
);

test(
	'수정 9 F1 — Codex 재현: 원장이 게시한 core/gallery dynamicContent(core/attached-media — 그 페이지에 붙은 첨부를 그때그때 조회)는 검토 불가 → 검토 기록 없음, 직원이 붙은 첨부 대체 글·캡션을 바꿔도 공개에 검토 표시 없음 / 명시 이미지만 쓰는 갤러리도 T2~T5 미사용이라 검토 불가',
	function () {
		$att  = kplant_t7_image( 'staff1', kplant_t9_name( 'f1' ) );
		$made = array();
		try {
			$dynamic = '<!-- wp:gallery ' . wp_json_encode( array( 'dynamicContent' => array( 'source' => 'core/attached-media', 'args' => array( 'orderBy' => 'date', 'order' => 'desc' ) ) ) ) . ' /-->';
			$c       = kplant_t6_rest_req_as( 'director1', 'POST', '/wp/v2/pages', array( 'title' => kplant_t9_name( 'f1' ), 'status' => 'draft', 'content' => '<!-- wp:kplant/review-badge /-->' . $dynamic, 'meta' => array( 'kplant_data_asof' => '2026-11-01' ) ) );
			assert_same( 201, $c->get_status(), '원장 초안' );
			$page = $made[] = (int) $c->get_data()['id'];
			assert_same( 200, kplant_t6_rest_req_as( 'admin', 'POST', "/wp/v2/media/$att", array( 'post' => $page ) )->get_status(), '관리자 — 첨부를 그 페이지에 붙임' );
			$p = kplant_t6_with( kplant_t6_kst( '2026-11-17 10:00' ), null, static fn() => kplant_t6_rest_as( 'director1', $page, array( 'status' => 'publish' ) ) );
			assert_same( 200, $p->get_status(), '원장 게시' );
			kplant_t9_assert_unresolved( $page, 'block:core/gallery', 'dynamicContent 갤러리' );
			kplant_t6_assert_no_review_shown( $page, '원장 게시 — dynamicContent 갤러리' );
			$s = kplant_t6_rest_req_as( 'staff1', 'POST', "/wp/v2/media/$att", array( 'alt_text' => 'QA5_STAFF_ALT', 'caption' => 'QA5_STAFF_CAPTION' ) );
			if ( 200 === $s->get_status() ) {
				assert_same( true, str_contains( kplant_t9_html( $page ), 'QA5_STAFF_ALT' ), '직원 변경이 공개되는 경로(Codex F1) — 이 경로가 실제로 그려진다' );
			}
			kplant_t6_assert_no_review_shown( $page, '직원 첨부 변경 뒤 — 검토 표시 없음(승인 우회 아님)' );

			$explicit = '<!-- wp:gallery {"linkTo":"none"} --><figure class="wp-block-gallery has-nested-images"><!-- wp:image {"id":' . $att . '} --><figure class="wp-block-image"><img src="x.png" alt="원장 확인 대체 글" class="wp-image-' . $att . '"/></figure><!-- /wp:image --></figure><!-- /wp:gallery -->';
			$page2    = $made[] = kplant_t8_director_publish( $explicit );
			kplant_t9_assert_unresolved( $page2, 'block:core/gallery', '명시 이미지 갤러리' );
			kplant_t6_assert_no_review_shown( $page2, '원장 게시 — 명시 이미지 갤러리' );
		} finally {
			kplant_t6_cleanup( ...$made );
			kplant_t6_cleanup( $att );
		}
	}
);

test(
	'수정 9 F2 — Codex 재현: rank-math/faq-block questions[].imageID(imageUrl 없음)는 첨부 의존성 — 원장 게시 → 검토 표시, 공개 HTML 에 그 첨부 img(대체 글 = 첨부 값) / 직원·봇은 그 첨부를 고치거나 지울 수 없다(403, 공개·검토 그대로) / 관리자가 대체 글을 바꾸면 그 페이지 검토 0·빈 값',
	function () {
		$att  = kplant_t7_image( 'staff1', kplant_t9_name( 'f2' ) );
		$page = 0;
		try {
			$page = kplant_t8_director_publish( kplant_t9_faq( array( 'imageID' => $att ) ) );
			assert_same( true, in_array( $att, Sources::of( get_post( $page ) )['attachments'], true ), 'FAQ imageID = 첨부 의존성' );
			kplant_t7_assert_review_shown( $page, '2026-11-17', '원장 게시 — FAQ imageID' );
			$html = kplant_t9_html( $page );
			assert_same( true, (bool) preg_match( '/<img[^>]*alt="원장 확인 대체 글"/', $html ), 'FAQ 가 첨부 이미지를 그때그때 그린다(대체 글 = 첨부 값)' );
			kplant_t8_assert_staff_blocked( $att, 'FAQ imageID 첨부' );
			$alt = kplant_t6_rest_req_as( 'staff1', 'POST', "/wp/v2/media/$att", array( 'alt_text' => 'QA5_STAFF_ALT' ) );
			assert_same( 403, $alt->get_status(), '직원 · REST 대체 글' );
			kplant_t7_assert_review_shown( $page, '2026-11-17', '직원·봇 시도 뒤 — 검토 그대로' );
			assert_same( false, str_contains( kplant_t9_html( $page ), 'QA5_STAFF_ALT' ), '공개 대체 글 그대로' );
			$a = kplant_t6_with( kplant_t6_kst( '2026-11-20 10:00' ), null, static fn() => kplant_t6_rest_req_as( 'admin', 'POST', "/wp/v2/media/$att", array( 'alt_text' => '관리자 대체 글' ) ) );
			assert_same( 200, $a->get_status(), '관리자 REST 대체 글' );
			kplant_t6_assert_no_review_shown( $page, '관리자가 FAQ imageID 첨부 대체 글을 바꿈' );
			assert_same( true, (bool) preg_match( '/<img[^>]*alt="관리자 대체 글"/', kplant_t9_html( $page ) ), '공개 대체 글은 새 값(검토 표시 없이)' );
		} finally {
			kplant_t6_cleanup( $page, $att );
		}
	}
);

test(
	'수정 9 F2 지문 단독 — 첨부 변경 이벤트 규칙을 떼고 관리자가 FAQ imageID 첨부 대체 글을 바꿔도 승인 지문(첨부 지문 포함)이 출력에서 잡는다: 저장값은 남아 있지만 편집 패널 REST·배지·JSON-LD 검토 없음, 출력 뒤 0·빈 값',
	function () {
		$att  = kplant_t7_image( 'staff1', kplant_t9_name( 'f2seal' ) );
		$page = 0;
		try {
			$page = kplant_t8_director_publish( kplant_t9_faq( array( 'imageID' => $att ) ) );
			kplant_t7_assert_review_shown( $page, '2026-11-17', '원장 게시' );
			kplant_t7_without_events(
				array(
					'attachment_updated' => array( 'onAttachmentUpdated' ),
					'updated_post_meta'  => array( 'onAttachmentMetaChange' ),
					'added_post_meta'    => array( 'onAttachmentMetaChange' ),
				),
				static fn() => kplant_t6_run_as( 'admin', '2026-11-20', static fn() => update_post_meta( $att, '_wp_attachment_image_alt', '이벤트 밖 관리자 대체 글' ) )
			);
			kplant_t7_assert_lapses_on_output( $page, 'FAQ imageID 첨부 대체 글(이벤트 없이)' );
		} finally {
			kplant_t6_cleanup( $page, $att );
		}
	}
);

test(
	'수정 9 F2 — FAQ imageUrl(업로드 파일 주소 — 속성 JSON 의 슬래시 이스케이프 포함)·질문 답 문자열 안의 wp-image·업로드 주소도 첨부 의존성(직원 403) / 답 문자열 안 [gallery ids] 는 짧은 코드 → 검토 불가이고 그 첨부도 의존성',
	function () {
		$by_url  = kplant_t7_image( 'staff1', kplant_t9_name( 'f2url' ) );
		$in_text = kplant_t7_image( 'staff1', kplant_t9_name( 'f2text' ) );
		$in_sc   = kplant_t7_image( 'staff1', kplant_t9_name( 'f2sc' ) );
		$made    = array();
		try {
			$url     = (string) wp_get_attachment_url( $by_url );
			$faq_url = kplant_t9_faq_escaped( array( 'imageUrl' => $url ) );
			$page = $made[] = kplant_t8_director_publish( $faq_url );
			assert_same( false, str_contains( get_post( $page )->post_content, (string) wp_parse_url( $url, PHP_URL_PATH ) ), '저장된 원문에는 \/ 이스케이프 주소만 있다(원문 스캔으로는 못 찾는 조건)' );
			assert_same( true, in_array( $by_url, Sources::of( get_post( $page ) )['attachments'], true ), 'FAQ imageUrl(업로드 주소) = 첨부 의존성' );
			kplant_t7_assert_review_shown( $page, '2026-11-17', '원장 게시 — FAQ imageUrl' );
			kplant_t8_assert_staff_blocked( $by_url, 'FAQ imageUrl 첨부' );

			$answer  = kplant_t9_faq_escaped( array(), '답 <img src="' . (string) wp_get_attachment_url( $in_text ) . '" alt=""/>' );
			$page2   = $made[] = kplant_t8_director_publish( $answer );
			assert_same( false, str_contains( get_post( $page2 )->post_content, (string) wp_parse_url( (string) wp_get_attachment_url( $in_text ), PHP_URL_PATH ) ), '저장된 원문에는 \/ 이스케이프 주소만 있다(답 문자열)' );
			assert_same( true, in_array( $in_text, Sources::of( get_post( $page2 ) )['attachments'], true ), 'FAQ 답 문자열 안 업로드 주소 = 첨부 의존성' );
			kplant_t8_assert_staff_blocked( $in_text, 'FAQ 답 문자열 안 첨부' );

			$page3 = $made[] = kplant_t8_director_publish( kplant_t9_faq( array(), '답 [gallery ids="' . $in_sc . '"]' ) );
			kplant_t9_assert_unresolved( $page3, 'shortcode:gallery', 'FAQ 답 안 [gallery]' );
			assert_same( true, in_array( $in_sc, Sources::of( get_post( $page3 ) )['attachments'], true ), 'FAQ 답 안 [gallery ids] 의 첨부 = 의존성(속성 JSON 이스케이프(따옴표)를 풀어 해석)' );
			kplant_t6_assert_no_review_shown( $page3, '원장 게시 — FAQ 답 안 짧은 코드' );
			kplant_t8_assert_staff_blocked( $in_sc, 'FAQ 답 안 [gallery] 첨부' );
		} finally {
			kplant_t6_cleanup( ...$made );
			kplant_t6_cleanup( $by_url, $in_text, $in_sc );
		}
	}
);

test(
	'수정 9 F2(변이 D2-f 보강) — FAQ 답 문자열 안 짧은 코드의 대괄호를 JSON 유니코드 이스케이프(역슬래시 u005b·u005d)로 쓰면 저장 원문에는 [gallery 가 없어 원문 스캔이 못 찾지만, parse_blocks 가 풀고 공개 화면에서 실행된다(ids 없는 [gallery] = 그 페이지에 붙은 첨부를 그때그때 조회) → 풀린 속성 문자열 스캔으로 shortcode:gallery 검토 불가, 원장이 게시해도 기록 없음',
	function () {
		$att  = kplant_t7_image( 'staff1', kplant_t9_name( 'f2esc' ) );
		$page = 0;
		try {
			$bs     = chr( 92 );
			$markup = str_replace( array( 'T9LB', 'T9RB' ), array( $bs . 'u005b', $bs . 'u005d' ), kplant_t9_faq( array(), '답 T9LBgalleryT9RB' ) );
			assert_same( false, str_contains( $markup, '[gallery' ), '저장할 원문에는 [gallery 가 없다(원문 스캔으로는 못 찾는 조건)' );
			$page = kplant_t8_director_publish( $markup );
			assert_same( false, str_contains( get_post( $page )->post_content, '[gallery' ), '저장된 원문에도 [gallery 가 없다' );
			$faq = array_values( array_filter( parse_blocks( get_post( $page )->post_content ), static fn( array $b ): bool => 'rank-math/faq-block' === $b['blockName'] ) );
			assert_same( '답 [gallery]', $faq[0]['attrs']['questions'][0]['content'] ?? null, 'parse_blocks 가 풀면 [gallery](재현 조건)' );
			kplant_t9_assert_unresolved( $page, 'shortcode:gallery', 'FAQ 답 안 유니코드 이스케이프 [gallery]' );
			kplant_t6_assert_no_review_shown( $page, '원장 게시 — FAQ 답 안 이스케이프 [gallery]' );
			kplant_t6_run_as( 'admin', '2026-11-17', static fn() => wp_update_post( array( 'ID' => $att, 'post_parent' => $page ) ) );
			assert_same( true, str_contains( kplant_t9_html( $page ), 'galleryid-' . $page ), '공개 화면에서 [gallery] 가 실행되어 그 페이지에 붙은 첨부를 그린다(재현 조건)' );
			kplant_t6_assert_no_review_shown( $page, '첨부를 붙인 뒤 — 검토 표시 없음' );
		} finally {
			kplant_t6_cleanup( $page );
			kplant_t6_cleanup( $att );
		}
	}
);

test(
	'수정 9 F3 — Codex 재현: core/post-date(형식 없음 — 전역 date_format·humanDiff 면 현재 시각)는 검토 불가 → 원장 게시해도 기록 없음, 관리자가 날짜 형식을 바꿔 공개 날짜 문자열이 바뀌어도 검토 표시 없음',
	function () {
		$page  = 0;
		$saved = get_option( 'date_format' );
		try {
			$page = kplant_t8_director_publish( '<!-- wp:post-date /-->' );
			kplant_t9_assert_unresolved( $page, 'block:core/post-date', 'post-date' );
			kplant_t6_assert_no_review_shown( $page, '원장 게시 — post-date' );
			kplant_t6_run_as( 'admin', '2026-11-20', static fn() => update_option( 'date_format', '\\Q\\A\\5_\\D\\A\\T\\E' ) );
			assert_same( true, str_contains( kplant_t9_html( $page ), 'QA5_DATE' ), '전역 날짜 형식이 공개 날짜를 바꾼다(재현 조건)' );
			kplant_t6_assert_no_review_shown( $page, '관리자 date_format 변경 뒤' );
		} finally {
			update_option( 'date_format', $saved );
			kplant_t6_cleanup( $page );
		}
	}
);

test(
	'수정 9 F4 — Codex 재현(조건부): core/post-terms(용어 이름·주소·관계)는 검토 불가 → 페이지에 분류 관계를 만들고 원장이 게시해도 기록 없음, 관리자가 용어 이름을 바꿔도 검토 표시 없음',
	function () {
		$page = 0;
		$term = wp_insert_term( kplant_t9_name( 'term' ), 'category' );
		assert_same( false, is_wp_error( $term ), '용어 생성' );
		$tid = (int) $term['term_id'];
		try {
			$page = kplant_t8_director_publish( '<!-- wp:post-terms {"term":"category"} /-->' );
			wp_set_object_terms( $page, array( $tid ), 'category' );
			kplant_t9_assert_unresolved( $page, 'block:core/post-terms', 'post-terms' );
			kplant_t6_assert_no_review_shown( $page, '원장 게시 — post-terms' );
			kplant_t6_run_as( 'admin', '2026-11-20', static fn() => wp_update_term( $tid, 'category', array( 'name' => 'QA5_TERM_ADMIN_CHANGED' ) ) );
			kplant_t6_assert_no_review_shown( $page, '관리자 용어 이름 변경 뒤' );
		} finally {
			kplant_t6_cleanup( $page );
			wp_delete_term( $tid, 'category' );
		}
	}
);

test(
	'수정 9 결정 1(짧은 코드 — 질문 답 A) 회귀: [gallery ids] 가 든 페이지(본문 문단·동기화 패턴 안)를 원장이 게시해도 shortcode:gallery 로 검토 불가 → 기록 없음 / 수정 8 까지 허용하던 짧은 코드 9개 각각도 검토 불가 / 이스케이프한 [[gallery]] 는 글자 그대로라 검토 유지 / 그 첨부는 직원 403 그대로',
	function () {
		$att  = kplant_t6_attachment( 'staff1', kplant_t9_name( 'sc' ) );
		$made = array();
		try {
			$page = $made[] = kplant_t8_director_publish( '<!-- wp:paragraph --><p>[gallery ids="' . $att . '"]</p><!-- /wp:paragraph -->' );
			kplant_t9_assert_unresolved( $page, 'shortcode:gallery', '[gallery ids] 문단' );
			kplant_t6_assert_no_review_shown( $page, '원장 게시 — [gallery ids] 문단' );
			kplant_t8_assert_staff_blocked( $att, '[gallery ids] 페이지 첨부(검토 불가여도 게시 페이지가 쓰면 403)' );

			$pattern = $made[] = kplant_t6_pattern( '<!-- wp:paragraph --><p>[gallery ids="' . $att . '"]</p><!-- /wp:paragraph -->', 'director1' );
			$page2   = $made[] = kplant_t8_director_publish( kplant_t6_pattern_ref( $pattern ) );
			kplant_t9_assert_unresolved( $page2, 'shortcode:gallery', '패턴 안 [gallery ids]' );
			kplant_t6_assert_no_review_shown( $page2, '원장 게시 — 패턴 안 [gallery ids]' );

			foreach ( array( 'gallery', 'playlist', 'caption', 'wp_caption', 'audio', 'video', 'embed', 'rank_math_rich_snippet', 'rank_math_review_snippet' ) as $tag ) {
				global $shortcode_tags;
				assert_same( true, isset( $shortcode_tags[ $tag ] ), "[$tag] — 등록된 짧은 코드(시험이 뜻을 가짐)" );
				$p = $made[] = kplant_t8_director_publish( '<!-- wp:paragraph --><p>[' . $tag . ']</p><!-- /wp:paragraph -->' );
				kplant_t9_assert_unresolved( $p, "shortcode:$tag", "[$tag]" );
				kplant_t6_assert_no_review_shown( $p, "원장 게시 — [$tag]" );
			}

			$escaped = $made[] = kplant_t8_director_publish( '<!-- wp:paragraph --><p>예시: [[gallery ids="' . $att . '"]]</p><!-- /wp:paragraph -->' );
			kplant_t7_assert_review_shown( $escaped, '2026-11-17', '이스케이프한 [[gallery]] — 글자 그대로라 검토 유지' );
		} finally {
			kplant_t6_cleanup( ...$made );
			kplant_t6_cleanup( $att );
		}
	}
);

test(
	'수정 9 F5 — Codex 재현(렌더 없음): 원장 승인 게시 페이지를 원장이 core/query 본문으로 바꿔 예약(future) → 저장 직후 원시 검토 기록 0·\'\'·예약 승인 없음 → 로그인 없는(사용자 0) wp_publish_post 뒤에도 0·\'\'',
	function () {
		$page = 0;
		try {
			$page = kplant_t8_director_publish( '<!-- wp:paragraph --><p>원장 승인 본문</p><!-- /wp:paragraph -->' );
			kplant_t7_assert_review_shown( $page, '2026-11-17', '원장 게시' );
			$future = gmdate( 'Y-m-d H:i:s', time() + 10 * DAY_IN_SECONDS );
			$query  = '<!-- wp:kplant/review-badge /--><!-- wp:query {"query":{"postType":"post","inherit":false}} --><!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template --><!-- /wp:query -->';
			$r      = kplant_t6_run_as(
				'director1',
				'2026-11-18',
				static fn() => wp_update_post(
					array(
						'ID'            => $page,
						'post_status'   => 'future',
						'post_date'     => get_date_from_gmt( $future ),
						'post_date_gmt' => $future,
						'edit_date'     => true,
						'post_content'  => $query,
					),
					true
				)
			);
			assert_same( $page, $r, '원장 다시 예약' );
			assert_same( 'future', get_post_status( $page ), '예약 상태' );
			kplant_t9_assert_raw_cleared( $page, '원장이 검토 불가 본문으로 다시 예약' );
			kplant_t6_run_as( '', '2026-11-28', static fn() => wp_publish_post( $page ) );
			assert_same( 'publish', get_post_status( $page ), '로그인 없는 게시' );
			kplant_t9_assert_raw_cleared( $page, '사용자 0 wp_publish_post 뒤' );
		} finally {
			kplant_t6_cleanup( $page );
		}
	}
);

test(
	'수정 9 F5 — 모든 경로(렌더 없음): 검토 기록이 있는데 지금 검토 불가인 페이지(예 — 이번 수정으로 목록에서 빠진 post-date 가 든 옛 승인 페이지)를 관리자가 날짜만 바꿔 다시 예약 → 저장 직후 0·\'\' → cron(사용자 0) 공개 뒤에도 0·\'\' / 원장이 검토 불가 본문을 초안으로 저장 → 0·\'\' / 대조: 검토할 수 있는 페이지는 관리자 날짜 변경·cron 공개 뒤에도 원장·승인일',
	function () {
		$director = get_user_by( 'login', 'director1' );
		$made     = array();
		try {
			$future = gmdate( 'Y-m-d H:i:s', time() + 3 * DAY_IN_SECONDS );
			$move   = static fn( int $id ) => kplant_t6_run_as(
				'admin',
				'2026-11-19',
				static fn() => wp_update_post(
					array(
						'ID'            => $id,
						'post_status'   => 'future',
						'post_date'     => get_date_from_gmt( $future ),
						'post_date_gmt' => $future,
						'edit_date'     => true,
					),
					true
				)
			);
			$closed = $made[] = kplant_t6_reviewed_page_with( '<!-- wp:post-date /-->' );
			$open   = $made[] = kplant_t6_reviewed_page_with( '<!-- wp:paragraph --><p>원장 확인 본문</p><!-- /wp:paragraph -->' );
			assert_same( array( $director->ID, '2026-11-17' ), kplant_t6_review( $closed ), '옛 승인 기록(심음)' );
			assert_same( $closed, $move( $closed ), '관리자 다시 예약(검토 불가)' );
			assert_same( $open, $move( $open ), '관리자 다시 예약(대조)' );
			kplant_t9_assert_raw_cleared( $closed, '관리자가 검토 불가 페이지를 다시 예약' );
			assert_same( array( $director->ID, '2026-11-17' ), kplant_t6_review( $open ), '대조 — 검토할 수 있는 페이지는 날짜 변경에 기록 유지' );
			kplant_t6_cron_publish( $closed, kplant_t6_kst( '2026-11-25 09:00' ) );
			kplant_t6_cron_publish( $open, kplant_t6_kst( '2026-11-25 09:00' ) );
			kplant_t9_assert_raw_cleared( $closed, 'cron(사용자 0) 공개 뒤' );
			assert_same( array( $director->ID, '2026-11-17' ), kplant_t6_review( $open ), '대조 — cron 공개 뒤 기록 유지' );

			$draft = $made[] = kplant_t8_director_publish( '<!-- wp:paragraph --><p>원장 승인 본문</p><!-- /wp:paragraph -->' );
			kplant_t7_assert_review_shown( $draft, '2026-11-17', '원장 게시' );
			$r = kplant_t6_run_as( 'director1', '2026-11-19', static fn() => wp_update_post( array( 'ID' => $draft, 'post_status' => 'draft', 'post_content' => '<!-- wp:latest-posts /-->' ), true ) );
			assert_same( $draft, $r, '원장 초안 저장' );
			kplant_t9_assert_raw_cleared( $draft, '원장이 검토 불가 본문을 초안으로 저장' );
		} finally {
			kplant_t6_cleanup( ...$made );
		}
	}
);

test(
	'수정 9 F5 — 검토 메타 변경 경로(onReviewedMetaChange → approve, 렌더·글 저장 없음): 원장이 예약(승인)한 페이지의 동기화 패턴을 원장이 core/latest-posts 로 바꿔 검토 불가가 된 뒤 원장이 기준일(검토 대상 메타)을 고치면 → 예약 승인 없음·예전 검토 기록도 그 자리에서 0·\'\'',
	function () {
		$director = get_user_by( 'login', 'director1' );
		$pattern  = kplant_t6_pattern( KPLANT_T6_PATTERN_BODY, 'director1' );
		$page     = 0;
		try {
			$page   = kplant_t8_director_publish( kplant_t6_pattern_ref( $pattern ) );
			$future = gmdate( 'Y-m-d H:i:s', time() + 5 * DAY_IN_SECONDS );
			$r      = kplant_t6_run_as(
				'director1',
				'2026-11-18',
				static fn() => wp_update_post(
					array(
						'ID'            => $page,
						'post_status'   => 'future',
						'post_date'     => get_date_from_gmt( $future ),
						'post_date_gmt' => $future,
						'edit_date'     => true,
					),
					true
				)
			);
			assert_same( $page, $r, '원장 다시 예약(본문 그대로)' );
			assert_same( true, null !== kplant_t6_pending( $page ), '예약 승인 내부 메타 있음(검토할 수 있는 동안)' );
			kplant_t6_run_as( 'director1', '2026-11-18', static fn() => wp_update_post( array( 'ID' => $pattern, 'post_content' => '<!-- wp:latest-posts /-->' ), true ) );
			kplant_t9_assert_unresolved( $page, 'block:core/latest-posts', '원장이 바꾼 패턴' );
			assert_same( $director->ID, kplant_t6_review( $page )[0], '조건 — 원장 패턴 변경만으로는 저장값이 남아 있다(이 경로만 시험)' );
			kplant_t6_run_as( 'director1', '2026-11-19', static fn() => update_post_meta( $page, 'kplant_data_asof', '2026-11-02' ) );
			kplant_t9_assert_raw_cleared( $page, '원장이 검토 불가 예약 페이지의 기준일을 고침' );
		} finally {
			kplant_t6_cleanup( $page, $pattern );
		}
	}
);

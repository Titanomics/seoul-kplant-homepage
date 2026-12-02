<?php
/**
 * Task 6 수정 10 — 승인 지문 = "화면 결과"(대표 결정 2026-11-15). `pnpm test:php`
 *
 * 코디네이터 결정:
 *  1. 출력 지문: 검토 범위의 공개 결과(본문 the_content — 각주·동기화 패턴·덮어쓰기·짧은 코드 실행 결과 포함, 검토 대상 메타를 그리는 템플릿 블록, 대표 이미지 출력,
 *     실제 출력 SEO 값)를 렌더해 정규화 추출물(보이는 글자·img src/srcset/alt·a href·영상/iframe src·표 칸)을 해시한다. 오늘 진료 바·진료시간 표·검토 배지는 고정 토큰으로 가린다.
 *  2. 관찰한 의존성: 지문 렌더 중 실제로 읽힌 첨부·동기화 패턴을 승인 때 남기고, 직원·봇 차단·관리자 변경 lapse 는 Sources ∪ 관찰 목록.
 *  3. 캐시: (페이지, 전역 콘텐츠 세대 값) — 글·첨부·메타·옵션·용어 쓰기마다 세대가 오른다.
 *  4. 수정 10 이전 승인 기록(지문 형식 1)은 첫 출력에서 무효.
 *  5. 운영: 재승인 필요 페이지 목록(ReviewAudit — 관리 화면 도구·WP-CLI).
 *
 * Task 6 수정 11(Codex 재확인 7 C7-1·C7-2 뒤 코디네이터 Ruling — 아래 "수정 11" 묶음):
 *  C7-1 캐시 열쇠 = 세대 + 입력 값(페이지·관찰/해석한 첨부·패턴의 행과 메타 — 직접 DB 조회) / 점검이 다름을 찾으면 그 페이지 캐시를 지운다 / CACHE_TTL 10분.
 *  C7-2 지문 렌더 중 짧은 코드가 실행되거나 허용 목록 밖 서버 렌더 블록이 렌더되면 검토 불가(unresolved shortcode:{이름}·block:{이름}) — N1·N2 도 처음부터 검토 불가.
 *
 * schema.test.php·sealable.test.php(이름순으로 먼저 불러온다)의 도우미를 쓴다. 만든 글은 시험마다 지운다.
 */

use Kplant\Core\Fingerprint;
use Kplant\Core\PageMeta;
use Kplant\Core\ReviewAudit;
use Kplant\Core\Schema\Graph;
use Kplant\Core\Seal;
use Kplant\Core\Sources;

function kplant_t10_name( string $label ): string {
	return 't6fix10-' . $label . '-' . strtolower( wp_generate_password( 6, false, false ) );
}

/** 원장이 REST 로 초안(검토 배지 + $content, 기준일 + $meta, 그 밖의 요청 값 $extra)을 만들고 $ymd 에 게시 — 실제 승인 경로(recordOnSave). */
function kplant_t10_publish( string $content, array $meta = array(), array $extra = array(), string $ymd = '2026-11-17' ): int {
	$c = kplant_t6_rest_req_as(
		'director1',
		'POST',
		'/wp/v2/pages',
		array(
			'title'   => kplant_t10_name( 'page' ),
			'status'  => 'draft',
			'content' => '<!-- wp:kplant/review-badge /-->' . $content,
			'meta'    => array( 'kplant_data_asof' => '2026-11-01' ) + $meta,
		) + $extra
	);
	assert_same( 201, $c->get_status(), '원장 초안 ' . wp_json_encode( $c->get_data()['message'] ?? '' ) );
	$id = (int) $c->get_data()['id'];
	$p  = kplant_t6_with( kplant_t6_kst( "$ymd 10:00" ), null, static fn() => kplant_t6_rest_as( 'director1', $id, array( 'status' => 'publish' ) ) );
	assert_same( 200, $p->get_status(), '원장 게시 ' . wp_json_encode( $p->get_data()['message'] ?? '' ) );
	return $id;
}

/** 첨부 $att 를 쓰는 core/image(id·wp-image 클래스·원본 주소 — 편집기가 저장하는 모양). */
function kplant_t10_image_block( int $att ): string {
	$url = wp_get_attachment_url( $att );
	return '<!-- wp:image {"id":' . $att . ',"sizeSlug":"full"} --><figure class="wp-block-image size-full"><img src="' . esc_url( $url ) . '" alt="원장 확인 본문 그림" class="wp-image-' . $att . '"/></figure><!-- /wp:image -->';
}

/** 다른 그림 내용의 PNG(폭×높이)를 업로드 폴더 2026/11 에 $file 이름으로 만든다 — 하위 크기 파일 바꿔치기(N3). */
function kplant_t10_png( string $file, int $w, int $h ): void {
	$uploads = wp_upload_dir( '2026/11' );
	$img     = imagecreatetruecolor( $w, $h );
	imagefilledrectangle( $img, 0, 0, $w - 1, $h - 1, imagecolorallocate( $img, 200, 30, 30 ) );
	imagepng( $img, trailingslashit( $uploads['path'] ) . $file );
	imagedestroy( $img );
}

// ── 결정 1 — 정규화 함수 단위 시험 ─────────────────────────────────────────

test(
	'수정 10 결정 1 정규화 — 마크업만 다른 것(클래스·스타일·래퍼·공백·lazy(sizes 에 auto 가 없으면 — 수정 17)·decoding·lazy 아닌 그림의 sizes 맨 앞 auto(수정 16 Ruling 5·수정 17 Ruling 2 — 브라우저가 쓰지 않는다)·폭/높이·data-·nonce 속성·주소 http/https)은 같은 추출물 / 글자·img src·srcset 항목·srcset 후보 순서(수정 15 C11-2 — 브라우저가 고르는 그림이 순서로 바뀔 수 있다)·sizes(수정 16 — 기기 폭별 후보 고르기)·lazy + 맨 앞 auto(수정 17 — 배치 폭으로 고른다)·alt·a href·iframe·영상 src·표 칸 위치가 다르면 다른 추출물 / script·style 안 글자는 넣지 않는다',
	function () {
		$base = '<div class="a"><p>원장 <strong>확인</strong> 본문</p><figure><img src="http://x.test/u/a.png" srcset="http://x.test/u/a-300x150.png 300w, http://x.test/u/a.png 1000w" sizes="300px" alt="그림"></figure>'
			. '<p><a href="https://x.test/page/">링크</a></p><iframe src="https://v.test/e/1"></iframe><video src="/u/v.mp4"></video>'
			. '<table><tr><td>가</td><td>나</td></tr></table><script>var s="비밀";</script><style>.a{color:red}</style></div>';
		$same = "<section class=\"b\" style=\"x\" data-wp-context='{}'>\n  <p class=\"has-text\">원장   <strong class=\"s\">확인</strong>\n본문</p>"
			. '<figure class="wp-block-image"><img loading="lazy" decoding="async" sizes="300px" width="300" height="150" class="wp-image-1" data-id="1" src="https://x.test/u/a.png" srcset="https://x.test/u/a-300x150.png 300w,   https://x.test/u/a.png 1000w" alt="그림"/></figure>'
			. '<p><a rel="nofollow" target="_blank" data-nonce="abc" href="http://x.test/page/">링크</a></p><iframe loading="lazy" title="t" src="http://v.test/e/1"></iframe><video controls src="/u/v.mp4"></video>'
			. '<table class="t"><tbody><tr><td class="c">가</td><td>나</td></tr></tbody></table><script>var s="다른 스크립트";</script><style>.b{}</style></section>';
		assert_same( Fingerprint::normalize( $base ), Fingerprint::normalize( $same ), '마크업만 다름 → 같은 추출물' );
		// 수정 17 Ruling 2: lazy 가 아닌 그림의 맨 앞 auto 는 브라우저가 쓰지 않는다 → 같은 추출물. lazy + 맨 앞 auto 는 배치 폭으로 고른다 → 다른 추출물(아래 목록).
		assert_same( Fingerprint::normalize( $base ), Fingerprint::normalize( str_replace( 'sizes="300px"', 'sizes="auto, 300px"', $base ) ), 'lazy 아닌 그림의 sizes 맨 앞 auto → 같은 추출물' );
		$diffs = array(
			'글자'          => str_replace( '본문</p>', '본문 바뀜</p>', $base ),
			'img src'       => str_replace( 'u/a.png"', 'u/b.png"', $base ),
			'srcset 항목'   => str_replace( 'a-300x150.png', 'a-changed-300x150.png', $base ),
			'img sizes(수정 16)' => str_replace( 'sizes="300px"', 'sizes="1000px"', $base ),
			'lazy + sizes 맨 앞 auto(수정 17)' => str_replace( 'sizes="300px"', 'loading="lazy" sizes="auto, 300px"', $base ),
			'srcset 후보 순서(수정 15)' => str_replace( 'srcset="http://x.test/u/a-300x150.png 300w, http://x.test/u/a.png 1000w"', 'srcset="http://x.test/u/a.png 1000w, http://x.test/u/a-300x150.png 300w"', $base ),
			'alt'           => str_replace( 'alt="그림"', 'alt="다른 그림"', $base ),
			'a href'        => str_replace( 'page/', 'other/', $base ),
			'iframe src'    => str_replace( 'e/1', 'e/2', $base ),
			'영상 src'      => str_replace( 'v.mp4', 'w.mp4', $base ),
			'표 칸 위치'    => str_replace( '<td>가</td><td>나</td>', '<td>가 나</td><td></td>', $base ),
		);
		foreach ( $diffs as $label => $html ) {
			assert_same( false, Fingerprint::normalize( $base ) === Fingerprint::normalize( $html ), "$label 가 다르면 다른 추출물" );
		}
		assert_same( false, str_contains( Fingerprint::normalize( $base ), '비밀' ), 'script 글자 없음' );
		assert_same( false, str_contains( Fingerprint::normalize( $base ), 'color' ), 'style 글자 없음' );
		assert_same( true, str_contains( Fingerprint::normalize( $base ), '원장 확인 본문' ), '보이는 글자(공백 정리)' );
	}
);

// ── Codex 재확인 6 N1~N3 ─────────────────────────────────────────────────

test(
	'수정 10 N1 → 수정 11 C7-2 — Codex 재현: core/footnotes 의 각주 메타 안 [gallery ids] 는 공개 화면에서 실행되는 짧은 코드다 → 지문 렌더가 실행을 보고 처음부터 검토 불가(원장이 게시해도 검토 3표시 없음 · unresolved shortcode:gallery — "짧은 코드 허용 0" 과 같은 뜻) / 직원이 그 첨부를 바꿔도 검토 표시는 계속 없다',
	function () {
		$att  = kplant_t7_image( 'staff1', kplant_t10_name( 'n1' ) );
		$page = 0;
		try {
			$notes = wp_json_encode( array( array( 'id' => 't10-note', 'content' => '[gallery ids="' . $att . '"]' ) ) );
			$page  = kplant_t10_publish( '<!-- wp:paragraph --><p>원장 확인 본문</p><!-- /wp:paragraph --><!-- wp:footnotes /-->', array( 'footnotes' => $notes ) );
			assert_same( array(), Sources::of( get_post( $page ) )['attachments'], '재현 조건 — 입력 해석기(Sources)는 각주 안 첨부를 모른다' );
			assert_same( array(), Sources::of( get_post( $page ) )['unresolved'], '재현 조건 — 원본 문자열 검사(Sources)는 각주 안 짧은 코드를 모른다' );
			assert_same( true, (bool) preg_match( '/<img[^>]*alt="원장 확인 대체 글"/', kplant_t9_html( $page ) ), '재현 조건 — 각주 안 [gallery] 가 첨부 이미지를 그린다' );
			kplant_t6_assert_no_review_shown( $page, '원장 게시 — 각주 안 [gallery](렌더 중 짧은 코드 실행)' );
			kplant_t11_assert_unsealable( $page, 'shortcode:gallery', '각주 안 [gallery]' );
			assert_same( array(), get_post_meta( $page, Fingerprint::DEP_KEY ), '검토 불가 — 승인 지문·관찰 목록을 남기지 않는다' );
			$alt = kplant_t6_rest_req_as( 'staff1', 'POST', "/wp/v2/media/$att", array( 'alt_text' => 'QA6_UNREVIEWED_ALT' ) );
			assert_same( 200, $alt->get_status(), '직원 · REST 대체 글 — 검토 표시가 없는 페이지라 승인 원본 보호 대상이 아니다' );
			assert_same( true, str_contains( kplant_t9_html( $page ), 'QA6_UNREVIEWED_ALT' ), '재현 조건 — 직원 대체 글이 공개 화면에 나온다' );
			kplant_t6_assert_no_review_shown( $page, '직원 변경 뒤 — 검토 표시 없음 그대로' );
		} finally {
			kplant_t6_cleanup( $page, $att );
		}
	}
);

test(
	'수정 10 N2 → 수정 11 C7-2 — Codex 재현: core/block 패턴 덮어쓰기 값(JSON \\u005b 이스케이프 — 저장 원문에 [gallery 가 없다) 이 공개 화면에서 [gallery ids] 로 실행된다 → 처음부터 검토 불가(검토 3표시 없음 · unresolved shortcode:gallery) / 직원이 그 첨부를 바꿔도 검토 표시는 계속 없다',
	function () {
		$att     = kplant_t7_image( 'staff1', kplant_t10_name( 'n2' ) );
		$pattern = kplant_t6_pattern( '<!-- wp:paragraph {"metadata":{"name":"slot","bindings":{"content":{"source":"core/pattern-overrides"}}}} --><p>패턴 기본 문구</p><!-- /wp:paragraph -->' );
		$page    = 0;
		try {
			// Codex 재현 경로 그대로(novel-probe.php qpage) — 원장이 초안을 만들고(wp_insert_post) 게시(wp_update_post — recordOnSave 원장 승인).
			$page = (int) kplant_t6_as(
				'director1',
				static fn() => wp_insert_post(
					wp_slash(
						array(
							'post_type'    => 'page',
							'post_status'  => 'draft',
							'post_title'   => kplant_t10_name( 'n2' ),
							'post_content' => '<!-- wp:kplant/review-badge /--><!-- wp:block {"ref":' . $pattern . ',"content":{"slot":{"content":"' . str_replace( array( '[', ']', '"' ), array( chr( 92 ) . 'u005b', chr( 92 ) . 'u005d', chr( 92 ) . 'u0022' ), '[gallery ids="' . $att . '"]' ) . '"}}} /-->', // 대괄호·따옴표 = JSON 유니코드 이스케이프(역슬래시 = chr(92)).
							'meta_input'   => array( 'kplant_data_asof' => '2026-11-01' ),
						)
					)
				)
			);
			kplant_t6_with( kplant_t6_kst( '2026-11-17 10:00' ), null, static fn() => kplant_t6_as( 'director1', static fn() => wp_update_post( array( 'ID' => $page, 'post_status' => 'publish' ) ) ) );
			assert_same( false, str_contains( get_post( $page )->post_content, '[gallery' ), '재현 조건 — 저장 원문에 [gallery 없음' );
			assert_same( array(), Sources::of( get_post( $page ) )['attachments'], '재현 조건 — 입력 해석기는 덮어쓰기 안 첨부를 모른다' );
			assert_same( array(), Sources::of( get_post( $page ) )['unresolved'], '재현 조건 — 원본 문자열 검사는 이스케이프된 짧은 코드를 모른다' );
			assert_same( true, (bool) preg_match( '/<img[^>]*alt="원장 확인 대체 글"/', kplant_t9_html( $page ) ), '재현 조건 — 덮어쓰기 문자열이 [gallery] 로 실행된다' );
			kplant_t6_assert_no_review_shown( $page, '원장 게시 — 덮어쓰기 안 [gallery](렌더 중 짧은 코드 실행)' );
			kplant_t11_assert_unsealable( $page, 'shortcode:gallery', '덮어쓰기 안 [gallery]' );
			$alt = kplant_t6_rest_req_as( 'staff1', 'POST', "/wp/v2/media/$att", array( 'alt_text' => 'QA6_OVERRIDE_ALT' ) );
			assert_same( 200, $alt->get_status(), '직원 · REST 대체 글 — 검토 표시가 없는 페이지라 승인 원본 보호 대상이 아니다' );
			kplant_t6_assert_no_review_shown( $page, '직원 변경 뒤 — 검토 표시 없음 그대로' );
		} finally {
			kplant_t6_cleanup( $page, $pattern, $att );
		}
	}
);

test(
	'수정 10 N3 — Codex 재현: 관리자·로그인 없는 코드(cron)가 _wp_attachment_metadata.sizes.medium.file 만 다른 그림으로 바꾸면 core/image srcset·post-featured-image(medium) src 가 바뀐다 → 이벤트는 못 잡아도(최상위 폭·높이·파일 같음) 출력 지문이 출력에서 잡는다: 편집 패널 REST·배지·JSON-LD 검토 없음, 0·빈 값',
	function () {
		foreach ( array( 'admin' => 'admin', 'cron' => '' ) as $label => $login ) {
			$att  = kplant_t7_image( 'staff1', kplant_t10_name( "n3$label" ), 1000, 500 );
			$page = 0;
			try {
				$meta = wp_get_attachment_metadata( $att );
				assert_same( true, isset( $meta['sizes']['medium']['file'] ), "$label · 재현 조건 — medium 하위 크기가 있다" );
				$page = kplant_t10_publish( kplant_t10_image_block( $att ) . '<!-- wp:post-featured-image {"sizeSlug":"medium"} /-->', array(), array( 'featured_media' => $att ) );
				kplant_t7_assert_review_shown( $page, '2026-11-17', "$label · 원장 게시" );
				$changed = preg_replace( '/-300x150\.png$/', '-changed-300x150.png', $meta['sizes']['medium']['file'] );
				kplant_t10_png( $changed, 300, 150 );
				$meta['sizes']['medium']['file'] = $changed;
				kplant_t6_run_as( $login, '2026-11-20', static fn() => wp_update_attachment_metadata( $att, $meta ) );
				kplant_t7_assert_lapses_on_output( $page, "$label · sizes.medium.file 만 바꿈" );
				$html = kplant_t9_html( $page );
				assert_same( true, str_contains( $html, $changed ), "$label · 재현 조건 — 공개 HTML 이 바뀐 하위 크기 파일을 쓴다" );
			} finally {
				kplant_t6_cleanup( $page, $att );
			}
		}
	}
);

// ── 결정 1 — 출력 지문 단독(변경 이벤트 규칙을 떼고) ─────────────────────────

test(
	'수정 10 결정 1 지문 단독 — 변경 이벤트 규칙을 떼고 관리자가 ① 대표 이미지 첨부 대체 글 ② 본문 그림 첨부 캡션 ③ 동기화 패턴 본문 ④ 각주 글자를 바꿔도 출력에서 0·빈 값',
	function () {
		$made = array();
		try {
			$att        = kplant_t7_image( 'staff1', kplant_t10_name( 'alone-alt' ) );
			$made[]     = $att;
			$featured   = kplant_t10_publish( '<!-- wp:post-featured-image /-->', array(), array( 'featured_media' => $att ) );
			$made[]     = $featured;
			kplant_t7_without_events(
				array(
					'updated_post_meta' => array( 'onAttachmentMetaChange' ),
					'added_post_meta'   => array( 'onAttachmentMetaChange' ),
				),
				static fn() => kplant_t6_run_as( 'admin', '2026-11-20', static fn() => update_post_meta( $att, '_wp_attachment_image_alt', '이벤트 밖 대표 이미지 대체 글' ) )
			);
			kplant_t7_assert_lapses_on_output( $featured, '① 대표 이미지 첨부 대체 글' );

			$img    = kplant_t7_image( 'staff1', kplant_t10_name( 'alone-cap' ) );
			$made[] = $img;
			$body   = kplant_t10_publish( kplant_t10_image_block( $img ) );
			$made[] = $body;
			kplant_t7_without_events(
				array( 'attachment_updated' => array( 'onAttachmentUpdated' ) ),
				static fn() => kplant_t6_run_as(
					'admin',
					'2026-11-20',
					static fn() => wp_update_post(
						array(
							'ID'           => $img,
							'post_excerpt' => '이벤트 밖 캡션',
						)
					)
				)
			);
			kplant_t7_assert_lapses_on_output( $body, '② 본문 그림 첨부 캡션' );

			$pattern = kplant_t6_pattern( KPLANT_T6_PATTERN_BODY );
			$made[]  = $pattern;
			$uses    = kplant_t10_publish( kplant_t6_pattern_ref( $pattern ) );
			$made[]  = $uses;
			kplant_t7_without_events(
				array( 'wp_after_insert_post' => array( 'onPatternSaved' ) ),
				static fn() => kplant_t6_run_as(
					'admin',
					'2026-11-20',
					static fn() => wp_update_post(
						array(
							'ID'           => $pattern,
							'post_content' => '<!-- wp:paragraph --><p>이벤트 밖 패턴 문구</p><!-- /wp:paragraph -->',
						)
					)
				)
			);
			kplant_t7_assert_lapses_on_output( $uses, '③ 동기화 패턴 본문' );

			$notes  = static fn( string $text ): string => wp_json_encode( array( array( 'id' => 't10-alone', 'content' => $text ) ) );
			$foot   = kplant_t10_publish( '<!-- wp:footnotes /-->', array( 'footnotes' => $notes( '원장 확인 각주' ) ) );
			$made[] = $foot;
			kplant_t7_without_events(
				array( 'updated_post_meta' => array( 'onReviewedMetaChange' ) ),
				static fn() => kplant_t6_run_as( 'admin', '2026-11-20', static fn() => update_post_meta( $foot, 'footnotes', wp_slash( $notes( '이벤트 밖 각주 글자' ) ) ) )
			);
			kplant_t7_assert_lapses_on_output( $foot, '④ 각주 글자' );
		} finally {
			kplant_t6_cleanup( ...$made );
		}
	}
);

test(
	'수정 10 결정 1 대표 이미지 출력값(out:featured) — 본문에 그림 없이 대표 이미지만 있는 페이지: 관리자가 업로드 주소(CDN) 옵션을 바꾸면 JSON-LD primaryImageOfPage·og:image 원본 주소가 바뀐다(본문·첨부 입력 해시는 그대로) → 출력에서 0·빈 값',
	function () {
		$att  = kplant_t7_image( 'staff1', kplant_t10_name( 'featured' ) );
		$page = 0;
		try {
			$page = kplant_t10_publish( '<!-- wp:paragraph --><p>원장 확인 본문</p><!-- /wp:paragraph -->', array(), array( 'featured_media' => $att ) );
			kplant_t7_assert_review_shown( $page, '2026-11-17', '원장 게시 — 대표 이미지만' );
			$saved = get_option( 'upload_url_path' );
			try {
				kplant_t6_run_as( 'admin', '2026-11-20', static fn() => update_option( 'upload_url_path', 'https://cdn.t10.test/featured' ) );
				wp_upload_dir( null, false, true ); // 워드프레스는 업로드 주소를 요청 안에서 기억한다 — 다음 요청처럼 새로 읽게.
				assert_same( true, str_starts_with( (string) wp_get_attachment_image_src( $att, 'full' )[0], 'https://cdn.t10.test/featured/' ), '재현 조건 — 대표 이미지 원본 주소가 바뀌었다' );
				kplant_t7_assert_lapses_on_output( $page, '대표 이미지 원본 주소(업로드 주소 옵션) 변경' );
			} finally {
				update_option( 'upload_url_path', $saved );
				wp_upload_dir( null, false, true );
			}
		} finally {
			kplant_t6_cleanup( $page, $att );
		}
	}
);

// ── 과잉 차단 회귀 ────────────────────────────────────────────────────────

test(
	'수정 10 과잉 차단 없음 — 승인 뒤 마크업만 바꾸는 필터(img 클래스·lazy·decoding·래퍼 div·링크 rel) + 세대 값을 올려 새로 렌더해도 검토 그대로 / 오늘 진료 바·진료시간 표는 날짜·시각이 바뀌어도 검토 그대로 / 관리자 슬러그·날짜·같은 값 재저장·관련 없는 첨부 편집도 그대로',
	function () {
		$made = array();
		$add  = array();
		try {
			$att    = kplant_t7_image( 'staff1', kplant_t10_name( 'markup' ) );
			$other  = kplant_t7_image( 'staff1', kplant_t10_name( 'unrelated' ) );
			$made   = array( $att, $other );
			$page   = kplant_t10_publish( kplant_t10_image_block( $att ) . '<!-- wp:paragraph --><p>원장 <a href="https://example.org/a">링크</a></p><!-- /wp:paragraph -->' . kplant_t9_faq( array( 'imageID' => $att ) ) . '<!-- wp:post-featured-image /-->', array(), array( 'featured_media' => $att ) );
			$made[] = $page;
			$add    = array(
				array( 'wp_content_img_tag', static fn( $img ) => str_replace( '<img ', '<img data-t10="1" class="t10-extra" ', (string) $img ), 10, 1 ),
				array( 'wp_get_attachment_image_attributes', static fn( $attr ) => array( 'class' => ( $attr['class'] ?? '' ) . ' t10-extra', 'loading' => 'lazy', 'decoding' => 'async' ) + (array) $attr, 10, 1 ),
				array( 'render_block', static fn( $html, $block ) => 'core/paragraph' === ( $block['blockName'] ?? '' ) ? '<div class="t10-wrap">' . str_replace( '<a ', '<a rel="nofollow noopener" ', (string) $html ) . '</div>' : $html, 10, 2 ),
			);
			foreach ( $add as list( $hook, $fn, $priority, $args ) ) {
				add_filter( $hook, $fn, $priority, $args );
			}
			Fingerprint::bump(); // 플러그인 업데이트처럼 — 캐시가 아니라 새 렌더로 비교.
			assert_same( true, str_contains( kplant_t6_on_screen( $page, static fn() => apply_filters( 'the_content', get_post( $page )->post_content ) ), 't10-wrap' ), '재현 조건 — 마크업 필터가 공개 HTML 을 바꿨다' );
			kplant_t7_assert_review_shown( $page, '2026-11-17', '마크업만 바뀜' );
			foreach ( $add as list( $hook, $fn, $priority ) ) {
				remove_filter( $hook, $fn, $priority );
			}
			$add = array();

			$hours  = kplant_t10_publish( '<!-- wp:kplant/today-bar /--><!-- wp:kplant/hours-table /-->' );
			$made[] = $hours;
			foreach ( array( '2026-11-18 09:00', '2026-11-22 13:30', '2026-12-25 20:00' ) as $when ) {
				kplant_t6_with(
					kplant_t6_kst( $when ),
					null,
					static function () use ( $hours, $when ) {
						Fingerprint::bump();
						kplant_t7_assert_review_shown( $hours, '2026-11-17', "오늘 진료 바·진료시간 표 — $when" );
					}
				);
			}

			kplant_t6_run_as( 'admin', '2026-11-20', static fn() => wp_update_post( array( 'ID' => $page, 'post_name' => kplant_t10_name( 'slug' ) ) ) );
			kplant_t6_run_as( 'admin', '2026-11-20', static fn() => wp_update_post( array( 'ID' => $page, 'post_date' => '2026-11-01 09:00:00', 'edit_date' => true ) ) );
			$same = kplant_t6_with( kplant_t6_kst( '2026-11-20 10:00' ), null, static fn() => kplant_t6_rest_req_as( 'admin', 'POST', "/wp/v2/pages/$page", array( 'content' => get_post( $page )->post_content ) ) );
			assert_same( 200, $same->get_status(), '관리자 같은 값 재저장' );
			$u = kplant_t6_with( kplant_t6_kst( '2026-11-20 10:00' ), null, static fn() => kplant_t6_rest_req_as( 'admin', 'POST', "/wp/v2/media/$other", array( 'alt_text' => '관련 없는 첨부 대체 글', 'caption' => '관련 없는 캡션' ) ) );
			assert_same( 200, $u->get_status(), '관련 없는 첨부 편집' );
			Fingerprint::bump();
			kplant_t7_assert_review_shown( $page, '2026-11-17', '슬러그·날짜·같은 값 재저장·관련 없는 첨부 편집 뒤' );
		} finally {
			foreach ( $add as list( $hook, $fn, $priority ) ) {
				remove_filter( $hook, $fn, $priority );
			}
			kplant_t6_cleanup( ...$made );
		}
	}
);

// ── 결정 3 — 캐시 세대 값 · 결정 4 — 이전 형식 ──────────────────────────────

test(
	'수정 10 결정 3 — 세대 값은 글 메타·옵션·용어·글 저장마다 오르고 지문 자기 메타(캐시·관찰 목록·승인 지문) 쓰기로는 오르지 않는다 / 캐시는 같은 세대에서 같은 결과, 세대가 오르면 새로 렌더 / 관리자 업로드 주소 옵션 변경(본문 그림 주소가 바뀜) → 출력에서 0·빈 값',
	function () {
		$att  = kplant_t7_image( 'staff1', kplant_t10_name( 'gen' ), 1000, 500 ); // 하위 크기가 있어야 srcset(업로드 주소로 계산)이 생긴다.
		$page = 0;
		$term = 0;
		try {
			$page = kplant_t10_publish( kplant_t10_image_block( $att ) );
			$g0   = Fingerprint::generation();
			update_post_meta( $page, Fingerprint::CACHE_KEY, get_post_meta( $page, Fingerprint::CACHE_KEY, true ) );
			add_metadata( 'post', $page, Fingerprint::DEP_KEY, 'a:999999' );
			delete_metadata( 'post', $page, Fingerprint::DEP_KEY, 'a:999999' );
			assert_same( $g0, Fingerprint::generation(), '지문 자기 메타 쓰기는 세대를 올리지 않는다' );
			$first = Fingerprint::of( get_post( $page ) );
			assert_same( $first, Fingerprint::of( get_post( $page ) ), '같은 세대 — 같은 결과' );
			update_post_meta( $att, '_t10_any', '1' );
			$g1 = Fingerprint::generation();
			assert_same( false, $g0 === $g1, '글 메타 쓰기 → 세대 오름' );
			update_option( 't10_any_option', wp_generate_password( 6, false ) );
			$g2 = Fingerprint::generation();
			assert_same( false, $g1 === $g2, '옵션 쓰기 → 세대 오름' );
			$term = (int) wp_insert_term( kplant_t10_name( 'term' ), 'category' )['term_id'];
			$g3   = Fingerprint::generation();
			assert_same( false, $g2 === $g3, '용어 쓰기 → 세대 오름' );
			kplant_t7_assert_review_shown( $page, '2026-11-17', '세대만 오름 — 결과 같음' );
			$saved = get_option( 'upload_url_path' );
			try {
				kplant_t6_run_as( 'admin', '2026-11-20', static fn() => update_option( 'upload_url_path', 'https://cdn.t10.test/uploads' ) );
				wp_upload_dir( null, false, true ); // 워드프레스는 업로드 주소를 요청 안에서 기억한다 — 다음 요청처럼 새로 읽게.
				kplant_t7_assert_lapses_on_output( $page, '업로드 주소 옵션(본문 그림 srcset 주소) 변경' );
			} finally {
				update_option( 'upload_url_path', $saved );
				wp_upload_dir( null, false, true );
			}
		} finally {
			delete_option( 't10_any_option' );
			if ( $term > 0 ) {
				wp_delete_term( $term, 'category' );
			}
			kplant_t6_cleanup( $page, $att );
		}
	}
);

test(
	'수정 10 결정 4 — 수정 10 이전 형식(지문 형식 1)의 승인 기록은 지문 조각이 그때 값과 같아도 첫 출력에서 무효(검토 0·빈 값)',
	function () {
		$page = 0;
		try {
			$page = kplant_t10_publish( '<!-- wp:paragraph --><p>원장 확인 본문</p><!-- /wp:paragraph -->' );
			$old  = get_post_meta( $page, Seal::KEY, true );
			update_metadata( 'post', $page, Seal::KEY, array( 'v' => 1, 'parts' => $old['parts'] ) );
			kplant_t7_assert_lapses_on_output( $page, '지문 형식 1' );
		} finally {
			kplant_t6_cleanup( $page );
		}
	}
);

// ── 결정 5 — 재승인 필요 페이지 목록 ───────────────────────────────────────

test(
	'수정 10 결정 5 · 수정 13 Ruling 2 — 재승인 필요 페이지 목록(ReviewAudit::rows — 관리 화면·WP-CLI 가 같은 함수): 승인 직후 없음 / 하위 크기 파일 교체(이벤트 없음) → 점검이 다름(바뀐 지문 조각 out:body)을 찾으면 그 자리에서 해제(검토 기록 0·"" · "해제됨") / 출력도 검토 없음 / 원장이 다시 승인 → 없음',
	function () {
		$att  = kplant_t7_image( 'staff1', kplant_t10_name( 'audit' ), 1000, 500 );
		$page = 0;
		try {
			$page = kplant_t10_publish( kplant_t10_image_block( $att ) );
			$row  = static fn() => array_values( array_filter( ReviewAudit::rows(), static fn( array $r ): bool => $r['id'] === $page ) );
			assert_same( array(), $row(), '승인 직후 — 목록에 없음' );
			$meta    = wp_get_attachment_metadata( $att );
			$changed = preg_replace( '/-300x150\.png$/', '-changed-300x150.png', $meta['sizes']['medium']['file'] );
			kplant_t10_png( $changed, 300, 150 );
			$meta['sizes']['medium']['file'] = $changed;
			kplant_t6_run_as( 'admin', '2026-11-20', static fn() => wp_update_attachment_metadata( $att, $meta ) );
			assert_same( get_user_by( 'login', 'director1' )->ID, kplant_t6_review( $page )[0], '점검 전 — 이벤트가 못 잡아 검토 기록이 남아 있다(지문 단독 조건)' );
			$rows = $row();
			assert_same( 1, count( $rows ), '하위 크기 교체 뒤 — 목록에 있음' );
			assert_same( 'lapsed', $rows[0]['state'], '수정 13 — 점검이 그 자리에서 해제됨' );
			assert_same( true, in_array( 'out:body', $rows[0]['parts'], true ), '해제 조각 out:body (' . implode( ',', $rows[0]['parts'] ) . ')' );
			assert_same( array( 0, '' ), kplant_t6_review( $page ), "수정 13 — 점검이 검토 기록을 0·''" );
			kplant_t6_assert_no_review_shown( $page, '점검 뒤 출력' );
			$rows = $row();
			assert_same( 'lapsed', $rows[0]['state'] ?? null, '다시 열어도 — 해제됨' );
			assert_same( true, in_array( 'out:body', $rows[0]['parts'], true ), '해제 사유 조각 out:body' );
			$r = kplant_t6_with( kplant_t6_kst( '2026-11-21 10:00' ), null, static fn() => kplant_t6_rest_as( 'director1', $page, array( 'status' => 'publish' ) ) );
			assert_same( 200, $r->get_status(), '원장 다시 승인' );
			kplant_t7_assert_review_shown( $page, '2026-11-21', '원장 다시 승인' );
			assert_same( array(), $row(), '다시 승인 뒤 — 목록에 없음' );
		} finally {
			kplant_t6_cleanup( $page, $att );
		}
	}
);

// ── 수정 11 — Codex 재확인 7 C7-1(캐시 열쇠 = 입력 값·점검 즉시·10분) · C7-2(렌더 중 짧은 코드·목록 밖 블록 → 검토 불가) ──────────
// 시험은 개발 MU(kplant-compat-gate.php)의 옵션 기록처럼 우연히 세대를 올리는 쓰기에 기대지 않는다: 바꾸기는 직접 SQL(쓰기 훅 없음)로 하고, 바꾼 뒤
// 세대가 그대로인지 DB 에서 직접 확인한다. 검토 기록도 DB 에서 직접 읽는다(kplant_t6_review 는 clean_post_cache 로 세대를 올려 캐시 시험을 가린다).

/** 다음 요청처럼 — 객체 캐시·요청 안 기억(Seal·Sources·Fingerprint 지문 기억·세대 값)·업로드 주소 기억을 비운다. 페이지 메타의 지문 캐시 행은 남는다. */
function kplant_t11_next_request(): void {
	wp_cache_flush();
	Seal::flush();
	Sources::flush();
	foreach ( array( 'memo' => array(), 'gen' => null ) as $name => $value ) {
		( new ReflectionProperty( Fingerprint::class, $name ) )->setValue( null, $value );
	}
	// 수정 14 A+: 요청이 가져온 키·끈끈한 키(Fingerprint given·learned)는 그대로 — 시험 요청 안에서는 플러그인 static(KBoard kboard_mod 등)이 남아 다음 요청에서
	// 첫 호출을 다시 하지 않으므로, 그 첫 호출이 넣은 키도 다음 요청의 끈끈한 키로 남는 것이 실제 요청(첫 호출이 같은 키를 다시 넣는다)과 같다.
	wp_upload_dir( null, false, true );
	// 수정 17 Ruling 2(코디네이터 승인 B): 새 요청은 워드프레스 그림 카운터(wp_increase_content_media_count — 메인 루프 그림의 lazy 여부)가 0 에서 시작한다.
	if ( function_exists( 'wp_increase_content_media_count' ) ) {
		wp_increase_content_media_count( -wp_increase_content_media_count( 0 ) );
	}
}

/** 전역 콘텐츠 세대 값 — DB 에서 직접(요청 안 기억·객체 캐시 아님). */
function kplant_t11_db_gen(): string {
	global $wpdb;
	return (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Fingerprint::GEN_OPTION ) );
}

/** 저장된 검토 기록 [검토자 ID, 검토일] — DB 에서 직접(세대를 올리지 않는다). */
function kplant_t11_raw_review( int $id ): array {
	global $wpdb;
	$get = static fn( string $key ): string => (string) $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id DESC LIMIT 1", $id, $key ) );
	return array( (int) $get( 'kplant_reviewed_by' ), $get( 'kplant_reviewed_at' ) );
}

/**
 * 다음 요청의 편집 권한 있는 읽기(관리자 — 배지 문구)로 지문 캐시를 지금 세대로 데운다 — 다른 요청이 쓰는 캐시 행이 있는 상태(재현 조건).
 * 수정 14(C10-2): 지문 캐시는 권한 있는 요청(edit_post·cron·WP-CLI)만 쓴다 — 이 시험 요청(사용자 0)의 출력은 캐시를 쓰지 않으므로 관리자로 데운다.
 */
function kplant_t11_warm( int $id ): void {
	kplant_t11_next_request();
	assert_same( true, '' !== kplant_t6_as( 'admin', static fn() => PageMeta::badgeText( $id ) ), '데우는 읽기 — 검토 배지가 있다' );
	$cache = get_post_meta( $id, Fingerprint::CACHE_KEY, true );
	assert_same( kplant_t11_db_gen(), is_array( $cache ) ? ( $cache['g'] ?? null ) : null, '재현 조건 — 지문 캐시 행이 지금 세대로 있다' );
}

/**
 * 바로 다음 공개 출력에서 검토 3표시(배지·JSON-LD reviewedBy·lastReviewed)가 없다(출력 전에는 기록이 남아 있었다). 수정 14(C10-2): 이 출력은 권한 없는
 * 요청(사용자 0)이라 그 응답만 닫고 저장 기록은 그대로 → 이어서 편집 권한 있는 읽기(원장 편집 패널 REST — 승인 계산)가 검토 기록을 0·'' 으로 내린다.
 */
function kplant_t11_assert_lapses_on_public_output( int $id, string $label ): void {
	$approved = array( get_user_by( 'login', 'director1' )->ID, '2026-11-17' );
	assert_same( $approved, kplant_t11_raw_review( $id ), "$label · 출력 전 — 저장된 검토 기록이 남아 있다(쓰기 훅·세대가 못 잡은 조건)" );
	assert_same( '', PageMeta::badgeText( $id ), "$label · 바로 다음 출력 — 검토 배지 없음" );
	$graph = Graph::page( get_post( $id ) );
	assert_same( false, isset( $graph['reviewedBy'] ), "$label · 바로 다음 출력 — JSON-LD reviewedBy 없음" );
	assert_same( false, isset( $graph['lastReviewed'] ), "$label · 바로 다음 출력 — JSON-LD lastReviewed 없음" );
	assert_same( $approved, kplant_t11_raw_review( $id ), "$label · 수정 14 — 권한 없는 출력은 그 응답만 닫는다(저장 기록 그대로)" );
	$edit = kplant_t6_rest_req_as( 'director1', 'GET', "/wp/v2/pages/$id", array( 'context' => 'edit' ) );
	assert_same( 0, (int) ( $edit->get_data()['kplant_review']['by'] ?? -1 ), "$label · 원장 편집 패널(권한 있는 승인 계산) — 검토 값 0" );
	assert_same( array( 0, '' ), kplant_t11_raw_review( $id ), "$label · 그 계산이 검토 기록을 0·'' 으로" );
}

/** 검토 불가 — 사유 목록(Seal::unresolved = 원본 검사 ∪ 지문 렌더 중 실행 감시)에 $reason 이 있고 Seal::sealable 거짓. */
function kplant_t11_assert_unsealable( int $id, string $reason, string $label ): void {
	Sources::flush();
	Seal::flush();
	$reasons = Seal::unresolved( get_post( $id ) );
	assert_same( true, in_array( $reason, $reasons, true ), "$label · 검토 불가 사유 $reason (실제 " . implode( ',', $reasons ) . ')' );
	assert_same( false, Seal::sealable( get_post( $id ) ), "$label · 검토 불가" );
}

/** 사용자 0(로그인 없는 코드)의 직접 SQL — 워드프레스 쓰기 훅 없음. 끝에 wp_cache_flush(). @return int|false 바뀐 행 수 */
function kplant_t11_sql( callable $fn ) {
	$rows = kplant_t6_run_as( '', '2026-11-20', $fn );
	wp_cache_flush();
	return $rows;
}

/** 옵션을 직접 SQL 로(행이 없으면 넣는다) — 캐시 열쇠 밖 경로(알려진 한계). */
function kplant_t11_sql_option( string $name, string $value ): void {
	global $wpdb;
	kplant_t11_sql(
		static function () use ( $wpdb, $name, $value ) {
			$exists = null !== $wpdb->get_var( $wpdb->prepare( "SELECT option_id FROM {$wpdb->options} WHERE option_name = %s", $name ) );
			return $exists
				? $wpdb->update( $wpdb->options, array( 'option_value' => $value ), array( 'option_name' => $name ) )
				: $wpdb->insert( $wpdb->options, array( 'option_name' => $name, 'option_value' => $value, 'autoload' => 'yes' ) );
		}
	);
}

function kplant_t11_option_raw( string $name ): ?string {
	global $wpdb;
	$v = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
	return null === $v ? null : (string) $v;
}

/** 원장이 wp_insert_post 로 초안을 만들고 11-17 에 wp_update_post 로 게시(Codex qpage 경로 — 이스케이프한 블록 속성을 그대로 저장). */
function kplant_t11_director_page( string $content ): int {
	$page = (int) kplant_t6_as(
		'director1',
		static fn() => wp_insert_post(
			wp_slash(
				array(
					'post_type'    => 'page',
					'post_status'  => 'draft',
					'post_title'   => kplant_t10_name( 't11' ),
					'post_content' => '<!-- wp:kplant/review-badge /-->' . $content,
					'meta_input'   => array( 'kplant_data_asof' => '2026-11-01' ),
				)
			)
		)
	);
	kplant_t6_with( kplant_t6_kst( '2026-11-17 10:00' ), null, static fn() => kplant_t6_as( 'director1', static fn() => wp_update_post( array( 'ID' => $page, 'post_status' => 'publish' ) ) ) );
	return $page;
}

/** KBoard 게시판 + 직원(staff1) 글 하나(검색 연동 search=0 — 워드프레스 글 사본을 만들지 않는 경로, Codex kboard-probe.php 와 같다). @return array{board: int, uid: int} */
function kplant_t11_kboard(): array {
	global $wpdb;
	$row = $wpdb->get_row( "SELECT * FROM {$wpdb->prefix}kboard_board_setting LIMIT 1", ARRAY_A );
	if ( ! $row ) {
		$row = array( 'use_comment' => '', 'use_editor' => '', 'admin_user' => '', 'use_category' => '', 'category1_list' => '', 'category2_list' => '', 'category3_list' => '', 'category4_list' => '', 'category5_list' => '', 'page_rpp' => 10, 'created' => gmdate( 'YmdHis' ) );
	}
	unset( $row['uid'] );
	$row = array( 'board_name' => 'T11 의존성', 'skin' => 'default', 'permission_read' => 'all', 'permission_write' => 'all' ) + $row;
	$wpdb->insert( $wpdb->prefix . 'kboard_board_setting', $row );
	$board = (int) $wpdb->insert_id;
	$uid   = (int) ( new KBContent() )->insertContent(
		array(
			'board_id'       => $board,
			'member_uid'     => get_user_by( 'login', 'staff1' )->ID,
			'member_display' => 'T11 직원',
			'title'          => 'T11_KBOARD_APPROVED',
			'content'        => 'T11 본문',
			'search'         => 0,
			'secret'         => '',
			'status'         => '',
		)
	);
	assert_same( true, $board > 0 && $uid > 0, '재현 조건 — KBoard 게시판·글' );
	return array( 'board' => $board, 'uid' => $uid );
}

function kplant_t11_kboard_cleanup( array $kb ): void {
	global $wpdb;
	if ( ( $kb['board'] ?? 0 ) > 0 ) {
		$wpdb->delete( $wpdb->prefix . 'kboard_board_content', array( 'board_id' => $kb['board'] ) );
		$wpdb->delete( $wpdb->prefix . 'kboard_board_setting', array( 'uid' => $kb['board'] ) );
	}
}

/** Fingerprint::of() 가 다시 렌더했는가(the_content 실행 횟수 > 0 — 캐시 맞음이면 렌더하지 않는다). */
function kplant_t11_rendered( int $id ): bool {
	$renders = 0;
	$count   = static function ( $content ) use ( &$renders ) {
		++$renders;
		return $content;
	};
	add_filter( 'the_content', $count, PHP_INT_MIN );
	try {
		Fingerprint::of( get_post( $id ) );
	} finally {
		remove_filter( 'the_content', $count, PHP_INT_MIN );
	}
	return $renders > 0;
}

test(
	'수정 11 C7-1 — Codex 재현: 사용자 0 이 $wpdb->update 로 첨부 _wp_attachment_metadata 의 sizes.medium.file 만 바꾸고 wp_cache_flush() → 쓰기 훅·세대 그대로여도 지문 캐시 열쇠(입력 값)가 달라 바로 다음 공개 출력에서 검토 3표시 없음',
	function () {
		global $wpdb;
		$att  = kplant_t7_image( 'staff1', kplant_t10_name( 'c71' ), 1000, 500 );
		$page = 0;
		try {
			$page = kplant_t10_publish( '<!-- wp:post-featured-image {"sizeSlug":"medium"} /-->', array(), array( 'featured_media' => $att ) );
			kplant_t7_assert_review_shown( $page, '2026-11-17', '원장 게시 — medium 대표 이미지 블록' );
			kplant_t11_warm( $page );
			$meta    = maybe_unserialize( $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_wp_attachment_metadata'", $att ) ) );
			$changed = preg_replace( '/-300x150\.png$/', '-changed-300x150.png', $meta['sizes']['medium']['file'] );
			kplant_t10_png( $changed, 300, 150 );
			$meta['sizes']['medium']['file'] = $changed;
			$gen  = kplant_t11_db_gen();
			$rows = kplant_t11_sql( static fn() => $wpdb->update( $wpdb->postmeta, array( 'meta_value' => maybe_serialize( $meta ) ), array( 'post_id' => $att, 'meta_key' => '_wp_attachment_metadata' ) ) );
			assert_same( 1, $rows, '직접 SQL 1행' );
			assert_same( $gen, kplant_t11_db_gen(), '재현 조건 — 세대 그대로(쓰기 훅 없음)' );
			kplant_t11_next_request();
			kplant_t11_assert_lapses_on_public_output( $page, '사용자 0 직접 SQL sizes.medium.file' );
			assert_same( true, str_contains( kplant_t9_html( $page ), $changed ), '재현 조건 — 공개 HTML 이 바뀐 하위 크기 파일을 쓴다' );
		} finally {
			kplant_t6_cleanup( $page, $att );
		}
	}
);

test(
	'수정 11 C7-1 — 사용자 0 이 동기화 패턴 행(post_content)을 직접 SQL 로 바꾸고 wp_cache_flush() → 세대 그대로여도 바로 다음 공개 출력에서 검토 3표시 없음(패턴 본문은 수정 10 부터 입력 해시가 아니라 출력 지문 안)',
	function () {
		global $wpdb;
		$pattern = kplant_t6_pattern( KPLANT_T6_PATTERN_BODY );
		$page    = 0;
		try {
			$page = kplant_t10_publish( kplant_t6_pattern_ref( $pattern ) );
			kplant_t7_assert_review_shown( $page, '2026-11-17', '원장 게시 — 동기화 패턴' );
			kplant_t11_warm( $page );
			$gen  = kplant_t11_db_gen();
			$rows = kplant_t11_sql( static fn() => $wpdb->update( $wpdb->posts, array( 'post_content' => '<!-- wp:paragraph --><p>T11 직접 SQL 패턴 문구</p><!-- /wp:paragraph -->' ), array( 'ID' => $pattern ) ) );
			assert_same( 1, $rows, '직접 SQL 1행' );
			assert_same( $gen, kplant_t11_db_gen(), '재현 조건 — 세대 그대로' );
			kplant_t11_next_request();
			kplant_t11_assert_lapses_on_public_output( $page, '사용자 0 직접 SQL 패턴 본문' );
			assert_same( true, str_contains( kplant_t9_html( $page ), 'T11 직접 SQL 패턴 문구' ), '재현 조건 — 공개 HTML 이 바뀐 패턴 문구를 쓴다' );
		} finally {
			kplant_t6_cleanup( $page, $pattern );
		}
	}
);

test(
	'수정 11 C7-1 캐시 열쇠 — 페이지 행·페이지 메타·관찰/해석한 패턴 행·패턴 메타·첨부 행·첨부 메타 중 하나라도 직접 SQL 로 바뀌면(세대 그대로) 다음 요청의 지문은 다시 렌더한다 / 같은 값 다시 쓰기·출력에 안 나오는 메타(편집 잠금)·관련 없는 첨부는 캐시 그대로(다시 렌더하지 않음)',
	function () {
		global $wpdb;
		$att     = kplant_t7_image( 'staff1', kplant_t10_name( 'key' ), 1000, 500 );
		$other   = kplant_t7_image( 'staff1', kplant_t10_name( 'key-other' ) );
		$pattern = kplant_t6_pattern( KPLANT_T6_PATTERN_BODY );
		$page    = 0;
		try {
			$page = kplant_t10_publish( kplant_t10_image_block( $att ) . kplant_t6_pattern_ref( $pattern ) );
			kplant_t7_assert_review_shown( $page, '2026-11-17', '원장 게시 — 그림 + 패턴' );
			$probe = static fn( int $id ) => static fn() => $wpdb->insert( $wpdb->postmeta, array( 'post_id' => $id, 'meta_key' => '_t11_probe', 'meta_value' => wp_generate_password( 6, false ) ) );
			$order = static fn( int $id, int $value ) => static fn() => $wpdb->update( $wpdb->posts, array( 'menu_order' => $value ), array( 'ID' => $id ) );
			$cases = array(
				'페이지 행(menu_order)'           => array( $order( $page, 7 ), true ),
				'페이지 메타'                     => array( $probe( $page ), true ),
				'패턴 행(menu_order)'             => array( $order( $pattern, 7 ), true ),
				'패턴 메타'                       => array( $probe( $pattern ), true ),
				'첨부 행(menu_order)'             => array( $order( $att, 7 ), true ),
				'첨부 메타'                       => array( $probe( $att ), true ),
				'같은 값 다시 쓰기'               => array( $order( $page, 7 ), false ),
				'출력에 안 나오는 메타(편집 잠금)' => array( static fn() => $wpdb->insert( $wpdb->postmeta, array( 'post_id' => $page, 'meta_key' => '_edit_lock', 'meta_value' => time() . ':1' ) ), false ),
				'관련 없는 첨부 메타'             => array( $probe( $other ), false ),
			);
			foreach ( $cases as $label => list( $write, $rerender ) ) {
				kplant_t11_warm( $page );
				$gen = kplant_t11_db_gen();
				kplant_t11_sql( $write );
				assert_same( $gen, kplant_t11_db_gen(), "$label · 재현 조건 — 세대 그대로" );
				kplant_t11_next_request();
				assert_same( $rerender, kplant_t11_rendered( $page ), "$label · 다음 요청의 지문 " . ( $rerender ? '다시 렌더' : '캐시 그대로' ) );
			}
			kplant_t11_next_request();
			kplant_t7_assert_review_shown( $page, '2026-11-17', '출력 결과가 같은 쓰기만 — 검토 그대로' );
		} finally {
			kplant_t6_cleanup( $page, $pattern, $att, $other );
		}
	}
);

test(
	'수정 11 C7-1 점검 즉시 · 수정 13 Ruling 2 — 캐시 열쇠 밖 경로(옵션 직접 SQL: 업로드 주소 → 본문 그림 주소가 바뀜)는 점검 전까지 옛 캐시(알려진 한계) / 재승인 필요 목록(ReviewAudit — 관리 화면·wp kplant review-check)이 다름을 찾으면 그 자리에서 해제(검토 기록 0·"" · "해제됨")하고 그 페이지 지문 캐시를 지운다 → 바로 다음 공개 출력에서 검토 3표시 없음',
	function () {
		$att   = kplant_t7_image( 'staff1', kplant_t10_name( 'audit11' ), 1000, 500 );
		$page  = 0;
		$saved = kplant_t11_option_raw( 'upload_url_path' );
		try {
			$page = kplant_t10_publish( kplant_t10_image_block( $att ) );
			kplant_t7_assert_review_shown( $page, '2026-11-17', '원장 게시 — 본문 그림' );
			kplant_t11_warm( $page );
			$gen = kplant_t11_db_gen();
			kplant_t11_sql_option( 'upload_url_path', 'https://cdn.t11.test/audit' );
			assert_same( $gen, kplant_t11_db_gen(), '재현 조건 — 세대 그대로' );
			kplant_t11_next_request();
			assert_same( true, str_contains( kplant_t9_html( $page ), 'cdn.t11.test/audit' ), '재현 조건 — 공개 HTML 의 그림 주소가 바뀌었다' );
			assert_same( true, '' !== PageMeta::badgeText( $page ), '점검 전 — 옵션 직접 SQL 은 캐시 열쇠 밖(알려진 한계: 최대 10분 또는 점검 화면을 열면 즉시)' );
			$rows = array_values( array_filter( ReviewAudit::rows(), static fn( array $r ): bool => $r['id'] === $page ) );
			assert_same( 'lapsed', $rows[0]['state'] ?? null, '수정 13 — 점검이 그 자리에서 해제됨' );
			assert_same( true, in_array( 'out:body', $rows[0]['parts'] ?? array(), true ), '점검 — 바뀐 조각 out:body' );
			assert_same( false, metadata_exists( 'post', $page, Fingerprint::CACHE_KEY ), '점검이 그 페이지 지문 캐시를 지웠다' );
			assert_same( array( 0, '' ), kplant_t11_raw_review( $page ), "수정 13 — 점검이 검토 기록을 0·''" );
			kplant_t11_next_request();
			kplant_t6_assert_no_review_shown( $page, '점검 뒤 출력' );
		} finally {
			null === $saved ? delete_option( 'upload_url_path' ) : kplant_t11_sql_option( 'upload_url_path', $saved );
			wp_upload_dir( null, false, true );
			kplant_t6_cleanup( $page, $att );
		}
	}
);

test(
	'수정 11 C7-1 CACHE_TTL 10분 — 캐시 열쇠 밖 경로(옵션 직접 SQL)라도 9분 된 캐시는 그대로, 11분 된 캐시는 버리고 다시 렌더 → 그 출력에서 검토 3표시 없음',
	function () {
		$att   = kplant_t7_image( 'staff1', kplant_t10_name( 'ttl' ), 1000, 500 );
		$page  = 0;
		$saved = kplant_t11_option_raw( 'upload_url_path' );
		try {
			$page = kplant_t10_publish( kplant_t10_image_block( $att ) );
			kplant_t7_assert_review_shown( $page, '2026-11-17', '원장 게시 — 본문 그림' );
			kplant_t11_warm( $page );
			kplant_t11_sql_option( 'upload_url_path', 'https://cdn.t11.test/ttl' );
			$age = static function ( int $seconds ) use ( $page ): void {
				$cache      = get_post_meta( $page, Fingerprint::CACHE_KEY, true );
				$cache['t'] = time() - $seconds;
				update_metadata( 'post', $page, Fingerprint::CACHE_KEY, $cache );
			};
			$age( 9 * MINUTE_IN_SECONDS );
			kplant_t11_next_request();
			assert_same( true, '' !== PageMeta::badgeText( $page ), '9분 된 캐시 — 아직 옛 결과(알려진 한계 — 최대 10분)' );
			$age( 11 * MINUTE_IN_SECONDS );
			kplant_t11_next_request();
			kplant_t11_assert_lapses_on_public_output( $page, '11분 된 캐시' );
		} finally {
			null === $saved ? delete_option( 'upload_url_path' ) : kplant_t11_sql_option( 'upload_url_path', $saved );
			wp_upload_dir( null, false, true );
			kplant_t6_cleanup( $page, $att );
		}
	}
);

test(
	'수정 11 C7-2 — Codex 재현: 각주 JSON 안·패턴 덮어쓰기(\\u005b 이스케이프) 안 [kboard_latest] 는 원본 검사가 못 보지만 공개 화면에서 실행된다(KBoard 게시판 테이블 = 관찰할 수 없는 입력) → 원장이 게시해도 처음부터 검토 3표시 없음 · unresolved shortcode:kboard_latest / 직원 글 제목이 KBoard 테이블에서 바뀌어(쓰기 훅 없음·세대 그대로) 공개돼도 검토 표시는 계속 없다',
	function () {
		global $wpdb;
		$kb      = array();
		$pattern = 0;
		$pages   = array();
		try {
			$kb            = kplant_t11_kboard();
			$code          = '[kboard_latest id="' . $kb['board'] . '" url="' . home_url( '/t11-board/' ) . '" rpp="5"]';
			$pages['각주'] = kplant_t10_publish( '<!-- wp:paragraph --><p>원장 확인 본문</p><!-- /wp:paragraph --><!-- wp:footnotes /-->', array( 'footnotes' => wp_json_encode( array( array( 'id' => 't11-kb', 'content' => $code ) ) ) ) );
			$pattern       = kplant_t6_pattern( '<!-- wp:paragraph {"metadata":{"name":"slot","bindings":{"content":{"source":"core/pattern-overrides"}}}} --><p>패턴 기본 문구</p><!-- /wp:paragraph -->' );
			$escaped       = str_replace( array( '[', ']', '"' ), array( chr( 92 ) . 'u005b', chr( 92 ) . 'u005d', chr( 92 ) . 'u0022' ), $code ); // JSON 유니코드 이스케이프(역슬래시 = chr(92)).
			$pages['덮어쓰기'] = kplant_t11_director_page( '<!-- wp:block {"ref":' . $pattern . ',"content":{"slot":{"content":"' . $escaped . '"}}} /-->' );
			assert_same( false, str_contains( get_post( $pages['덮어쓰기'] )->post_content, '[kboard' ), '재현 조건 — 덮어쓰기 저장 원문에 [kboard 없음' );
			foreach ( $pages as $label => $page ) {
				assert_same( array(), Sources::of( get_post( $page ) )['unresolved'], "$label · 재현 조건 — 원본 문자열 검사(Sources)는 이 짧은 코드를 모른다" );
				assert_same( true, str_contains( kplant_t9_html( $page ), 'T11_KBOARD_APPROVED' ), "$label · 재현 조건 — 공개 화면에서 [kboard_latest] 가 실행돼 직원 글 제목을 그린다" );
				kplant_t6_assert_no_review_shown( $page, "$label · 원장 게시 — 렌더 중 [kboard_latest] 실행" );
				kplant_t11_assert_unsealable( $page, 'shortcode:kboard_latest', $label );
			}
			$gen  = kplant_t11_db_gen();
			$rows = kplant_t6_as( 'staff1', static fn() => $wpdb->update( $wpdb->prefix . 'kboard_board_content', array( 'title' => 'T11_KBOARD_STAFF_CHANGED' ), array( 'uid' => $kb['uid'] ) ) );
			assert_same( 1, $rows, '직원 글 제목 — KBoard 테이블 1행' );
			assert_same( $gen, kplant_t11_db_gen(), '재현 조건 — 세대 그대로(개발 MU 계측의 세대 부수효과 없이)' );
			kplant_t11_next_request();
			foreach ( $pages as $label => $page ) {
				assert_same( true, str_contains( kplant_t9_html( $page ), 'T11_KBOARD_STAFF_CHANGED' ), "$label · 재현 조건 — 바뀐 직원 글 제목이 공개 화면에 나온다" );
				assert_same( '', PageMeta::badgeText( $page ), "$label · 직원 변경 뒤 출력 — 검토 배지 없음" );
				$graph = Graph::page( get_post( $page ) );
				assert_same( array( false, false ), array( isset( $graph['reviewedBy'] ), isset( $graph['lastReviewed'] ) ), "$label · 직원 변경 뒤 출력 — JSON-LD reviewedBy·lastReviewed 없음" );
			}
		} finally {
			kplant_t6_cleanup( ...array_values( $pages ) );
			kplant_t6_cleanup( $pattern );
			kplant_t11_kboard_cleanup( $kb );
		}
	}
);

test(
	'수정 11 C7-2 블록 — 지문 렌더 중 허용 목록(SEALABLE_BLOCKS) 밖 서버 렌더 블록이 그려지면(정적 검사가 못 보는 경로 — 플러그인이 the_content 에서 do_blocks 앞에 블록 마크업을 덧붙임) 원장이 게시해도 처음부터 검토 3표시 없음 · unresolved block:core/latest-posts',
	function () {
		$page   = 0;
		$inject = static fn( $content ) => is_string( $content ) && str_contains( $content, 'T11_INJECT_HERE' ) ? $content . '<!-- wp:latest-posts {"postsToShow":1} /-->' : $content;
		add_filter( 'the_content', $inject, 8 );
		try {
			$page = kplant_t10_publish( '<!-- wp:paragraph --><p>원장 확인 본문 T11_INJECT_HERE</p><!-- /wp:paragraph -->' );
			assert_same( array(), Sources::of( get_post( $page ) )['unresolved'], '재현 조건 — 저장 본문에는 목록 밖 블록이 없다' );
			assert_same( true, str_contains( kplant_t9_html( $page ), 'wp-block-latest-posts' ), '재현 조건 — 공개 화면에 최신 글 블록이 그려진다' );
			kplant_t6_assert_no_review_shown( $page, '원장 게시 — 렌더 중 core/latest-posts' );
			kplant_t11_assert_unsealable( $page, 'block:core/latest-posts', '렌더 중 목록 밖 블록' );
		} finally {
			remove_filter( 'the_content', $inject, 8 );
			kplant_t6_cleanup( $page );
		}
	}
);

test(
	'수정 11 C7-2 캐시 — 렌더 중 검토 불가 사유(shortcode:gallery)는 지문 캐시 행에 함께 남아, 다음 요청의 캐시 맞음(다시 렌더하지 않음)에서도 그대로 돌려준다(검토 불가가 캐시로 풀리지 않는다)',
	function () {
		$att  = kplant_t7_image( 'staff1', kplant_t10_name( 'ucache' ) );
		$page = 0;
		try {
			// 관리자 게시(검토 기록 없음). update_post_meta 는 값을 wp_unslash 하므로 JSON 따옴표 이스케이프를 지키려고 wp_slash.
			$page = kplant_t6_page( array( 'post_content' => '<!-- wp:footnotes /-->' ), array( 'kplant_data_asof' => '2026-11-01', 'footnotes' => wp_slash( wp_json_encode( array( array( 'id' => 't11-u', 'content' => '[gallery ids="' . $att . '"]' ) ) ) ) ) );
			assert_same( true, (bool) preg_match( '/<img[^>]*alt="원장 확인 대체 글"/', kplant_t9_html( $page ) ), '재현 조건 — 각주 안 [gallery] 가 첨부 이미지를 그린다' );
			kplant_t11_next_request();
			// 수정 14(C10-2): 지문 캐시는 권한 있는 요청(edit_post·cron·WP-CLI)만 쓴다 — 캐시를 쓰는 첫 요청은 관리자(편집 패널과 같은 권한). 읽기(다음 요청)는 그대로 사용자 0.
			assert_same( true, kplant_t6_as( 'admin', static fn() => kplant_t11_rendered( $page ) ), '첫 요청(관리자) — 렌더' );
			assert_same( array( 'shortcode:gallery' ), Fingerprint::of( get_post( $page ) )['unresolved'], '첫 요청 — 렌더 중 사유' );
			kplant_t11_next_request();
			assert_same( false, kplant_t11_rendered( $page ), '다음 요청 — 캐시 맞음(다시 렌더하지 않음)' );
			assert_same( array( 'shortcode:gallery' ), Fingerprint::of( get_post( $page ) )['unresolved'], '다음 요청(캐시) — 사유 그대로' );
			assert_same( false, Seal::sealable( get_post( $page ) ), '다음 요청(캐시) — 검토 불가 그대로' );
		} finally {
			kplant_t6_cleanup( $page, $att );
		}
	}
);

test(
	'수정 11 C7-2 과잉 차단 없음 — 허용 목록의 rank-math/rich-snippet 블록과 관리자 사용자 정의 스키마의 본문 자동 삽입(reviewLocation)은 렌더 때 [rank_math_rich_snippet] 를 부르지만 고정 페이지에서는 Graph::dropSchemaShortcode 가 빈 출력으로 막아 짧은 코드 함수가 실행되지 않는다 → 원장 게시 → 검토 표시 그대로 · 검토 불가 사유 없음',
	function () {
		$page = 0;
		try {
			$c = kplant_t6_rest_req_as(
				'director1',
				'POST',
				'/wp/v2/pages',
				array(
					'title'   => kplant_t10_name( 'rich' ),
					'status'  => 'draft',
					'content' => '<!-- wp:kplant/review-badge /--><!-- wp:paragraph --><p>원장 확인 본문</p><!-- /wp:paragraph --><!-- wp:rank-math/rich-snippet /-->',
					'meta'    => array( 'kplant_data_asof' => '2026-11-01' ),
				)
			);
			assert_same( 201, $c->get_status(), '원장 초안' );
			$page   = (int) $c->get_data()['id'];
			$schema = kplant_t6_rest_route_as(
				'admin',
				'/rankmath/v1/updateSchemas',
				array(
					'objectType' => 'post',
					'objectID'   => $page,
					'schemas'    => array(
						'new-1' => array(
							'@type'    => 'Service',
							'name'     => 'T11 관리자 서비스',
							'metadata' => array(
								'title'          => 'Service',
								'type'           => 'template',
								'shortcode'      => 's-t6fix11',
								'reviewLocation' => 'bottom',
							),
						),
					),
				)
			);
			assert_same( 200, $schema->get_status(), '관리자 사용자 정의 스키마(본문 자동 삽입 — 아래)' );
			$p = kplant_t6_with( kplant_t6_kst( '2026-11-17 10:00' ), null, static fn() => kplant_t6_rest_as( 'director1', $page, array( 'status' => 'publish' ) ) );
			assert_same( 200, $p->get_status(), '원장 게시' );
			$called = array();
			$spy    = static function ( $output, $tag ) use ( &$called ) {
				$called[] = $tag;
				return $output;
			};
			add_filter( 'pre_do_shortcode_tag', $spy, 1, 2 );
			try {
				$html = kplant_t9_html( $page );
			} finally {
				remove_filter( 'pre_do_shortcode_tag', $spy, 1 );
			}
			assert_same( true, in_array( 'rank_math_rich_snippet', $called, true ), '재현 조건 — 공개 렌더가 [rank_math_rich_snippet] 를 부른다(' . implode( ',', $called ) . ')' );
			assert_same( false, str_contains( $html, 'T11 관리자 서비스' ), '재현 조건 — 고정 페이지에서는 빈 출력' );
			kplant_t7_assert_review_shown( $page, '2026-11-17', '원장 게시 — rich-snippet 블록·스키마 자동 삽입' );
			assert_same( array(), Seal::unresolved( get_post( $page ) ), '검토 불가 사유 없음(빈 출력으로 막힌 짧은 코드는 실행이 아니다)' );
		} finally {
			kplant_t6_cleanup( $page );
		}
	}
);

test(
	'수정 11 C7-2 ④ — 원장 승인 때는 글자였던 각주 안 [t11_late](등록 안 된 짧은 코드)가 나중에 플러그인 등록으로 실행되기 시작하면 그 출력에서 해제(검토 0·빈 값 · unresolved shortcode:t11_late · 재승인 필요 목록 "해제됨" 사유 unresolved)',
	function () {
		$page = 0;
		try {
			$page = kplant_t10_publish( '<!-- wp:paragraph --><p>원장 확인 본문</p><!-- /wp:paragraph --><!-- wp:footnotes /-->', array( 'footnotes' => wp_json_encode( array( array( 'id' => 't11-late', 'content' => '참고 [t11_late]' ) ) ) ) );
			kplant_t7_assert_review_shown( $page, '2026-11-17', '원장 게시 — 등록 안 된 [t11_late] 는 글자 그대로' );
			add_shortcode( 't11_late', static fn() => 'T11 늦게 등록된 짧은 코드 출력' );
			Fingerprint::bump(); // 플러그인 켜기(activated_plugin)처럼.
			kplant_t7_assert_lapses_on_output( $page, '[t11_late] 가 실행되기 시작함' );
			kplant_t11_assert_unsealable( $page, 'shortcode:t11_late', '나중에 실행되는 짧은 코드' );
			$rows = array_values( array_filter( ReviewAudit::rows(), static fn( array $r ): bool => $r['id'] === $page ) );
			assert_same( 'lapsed', $rows[0]['state'] ?? null, '재승인 필요 목록 — 해제됨' );
			assert_same( array( 'unresolved' ), $rows[0]['parts'] ?? null, '해제 사유 = 검토 불가(unresolved)' );
		} finally {
			remove_shortcode( 't11_late' );
			kplant_t6_cleanup( $page );
		}
	}
);

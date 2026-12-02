<?php
/**
 * Task 8 — 자식 테마 2: T3·T4·T5 본문 마크업·T3 목차·허브 하위 목록·T6 게시판(칼럼 두 날짜·원문 링크·작성자·같은 카테고리 이전/다음)·
 * 칼럼 메타 계약(kplant_naver_log_no·kplant_imported_at)·칼럼 JSON-LD·블록 잠금 설정. `pnpm test:php`
 *
 * schema.test.php(이 파일보다 먼저 불러온다 — 러너가 이름순)의 도우미(kplant_t6_*·kplant_t7_assert_review_shown)와 served-output.test.php 의 공개 응답 도우미
 * (kplant_t12_view·kplant_t12_assert_shown/hidden — 통합 1: 배지·reviewedBy·lastReviewed 는 실제로 보낸 응답에만 붙는다)를 쓴다.
 * 이 파일의 도우미 이름은 kplant_task8_*(schema.test.php 의 kplant_t8_* = Task 6 수정 8 과 겹치지 않게). 만든 글은 시험마다 지운다.
 */

use Kplant\Core\Columns\Meta as ColumnMeta;
use Kplant\Core\Nav;
use Kplant\Core\PageMeta;
use Kplant\Core\Schema\Graph;

/** T3 시험 본문 — h2 = 근거(1) + 하위 질문 $questions 개 + "이럴 땐 바로 병원"(1). 글은 병원 자료 원문(예방접종 전후 주의사항·발열 Q&A). */
function kplant_task8_t3( array $questions ): string {
	return kplant_t3_markup(
		array(
			'title'     => '예방접종 후에는 무엇을 주의해야 하나요?',
			'answer'    => '접종 후 20~30분간 병원에 머물며 아이의 상태를 관찰합니다.',
			'basis'     => array(
				'caption' => '병원 자료 원문 기준',
				'head'    => array( '기준', '수치', '근거' ),
				'rows'    => array( array( '접종 후 관찰', '20~30분', '병원 자료(예방접종 전후 주의사항)' ) ),
			),
			'questions' => $questions,
			'urgent'    => array(
				'intro' => '',
				'items' => array( '접종 후 열이 나거나 경련이 있으면 바로 의사에게 보여야 합니다.' ),
			),
		)
	);
}

/** 본문 안의 <h2 …>…</h2> → [[id, 글자], …](id 없으면 ''). */
function kplant_task8_h2s( string $html ): array {
	preg_match_all( '~<h2\b([^>]*)>(.*?)</h2>~s', $html, $m, PREG_SET_ORDER );
	return array_map(
		static function ( array $h ): array {
			$id = preg_match( '~\bid="([^"]*)"~', $h[1], $i ) ? html_entity_decode( $i[1], ENT_QUOTES, 'UTF-8' ) : '';
			return array( $id, trim( wp_strip_all_tags( $h[2] ) ) );
		},
		$m
	);
}

/** 목차(nav.kplant-toc)의 링크 → [[href 앵커(디코드), 글자], …]. 목차가 없으면 null. */
function kplant_task8_toc( string $html ): ?array {
	if ( ! preg_match( '~<nav\b[^>]*\bclass="[^"]*\bkplant-toc\b[^"]*"[^>]*>(.*?)</nav>~s', $html, $nav ) ) {
		return null;
	}
	preg_match_all( '~<a\b[^>]*href="#([^"]*)"[^>]*>(.*?)</a>~s', $nav[1], $links, PREG_SET_ORDER );
	return array_map( static fn( array $a ): array => array( rawurldecode( html_entity_decode( $a[1], ENT_QUOTES, 'UTF-8' ) ), trim( wp_strip_all_tags( $a[2] ) ) ), $links );
}

/** $id 화면에서 블록 하나를 그린다(템플릿이 그리는 것과 같은 블록·문맥). */
function kplant_task8_block( int $id, string $name ): string {
	return kplant_t6_on_screen(
		$id,
		static fn() => render_block(
			array(
				'blockName'    => $name,
				'attrs'        => array(),
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			)
		)
	);
}

/** 관리자가 만든 글(post) — $category = notices|columns, $meta 는 update_post_meta 로(서버 경로 — Task 12 수신 API 와 같은 쓰기). */
function kplant_task8_post( string $category, array $postarr = array(), array $meta = array() ): int {
	return kplant_t6_as(
		'admin',
		static function () use ( $category, $postarr, $meta ): int {
			$cat = get_term_by( 'slug', $category, 'category' );
			assert_same( true, $cat instanceof WP_Term, "카테고리 $category" );
			$id = wp_insert_post(
				$postarr + array(
					'post_type'     => 'post',
					'post_status'   => 'publish',
					'post_title'    => 'Task8 글 ' . wp_generate_password( 6, false ),
					'post_content'  => '<!-- wp:paragraph --><p>본문</p><!-- /wp:paragraph -->',
					'post_category' => array( (int) $cat->term_id ),
				),
				true
			);
			if ( is_wp_error( $id ) ) {
				throw new Kplant_Assertion_Failed( '글 생성 실패: ' . $id->get_error_message() );
			}
			foreach ( $meta as $key => $value ) {
				update_post_meta( $id, $key, $value );
			}
			return (int) $id;
		}
	);
}

/** Rank Math 1.0.282 가 칼럼 글 단일 화면에 만드는 모양(9414 실측 — BlogPosting richSnippet·작성자 ProfilePage Person·WebPage). */
function kplant_task8_rank_math_post( WP_Post $post ): array {
	$link   = get_permalink( $post );
	$author = home_url( '/author/columnbot/' );
	$iso    = get_post_time( 'c', false, $post );
	return array(
		'publisher'   => Graph::clinic(),
		'WebPage'     => array(
			'@type'         => 'WebPage',
			'@id'           => $link . '#webpage',
			'url'           => $link,
			'datePublished' => $iso,
			'dateModified'  => get_post_modified_time( 'c', false, $post ),
		),
		'ProfilePage' => array(
			'@type'    => 'Person',
			'@id'      => $author,
			'name'     => 'columnbot',
			'url'      => $author,
			'sameAs'   => array( 'https://staff-profile.example/' ),
			'worksFor' => array( '@id' => Graph::clinicId() ),
		),
		'richSnippet' => array(
			'@type'            => 'BlogPosting',
			'headline'         => $post->post_title,
			'datePublished'    => $iso,
			'dateModified'     => get_post_modified_time( 'c', false, $post ),
			'author'           => array(
				'@id'  => $author,
				'name' => 'columnbot',
			),
			'publisher'        => array( '@id' => Graph::clinicId() ),
			'@id'              => $link . '#richSnippet',
			'mainEntityOfPage' => array( '@id' => $link . '#webpage' ),
		),
	);
}

/** T2~T5 본문(시험용 — 병원 자료 원문). 키 = 'T2'·'T3'·'T4'·'T5 병원'·'T5 원장'. */
function kplant_task8_bodies(): array {
	return array(
		'T2'      => kplant_t2_markup( kplant_dev_seed_t2() ),
		'T3'      => kplant_task8_t3( array( array( '접종 당일에는 무엇을 피해야 하나요?', array( '접종 당일에는 외출, 목욕, 무리한 운동을 피하는 것이 좋습니다.' ) ) ) ),
		'T4'      => kplant_t4_markup(
			array(
				'table' => array(
					'caption' => '병원 자료 원문 기준',
					'head'    => array( '구분', '검사 항목', '검사 방식' ),
					'rows'    => array( array( '혈액 검사', '혈구 검사 (CBC)', '자체 당일 검사' ) ),
				),
				'notes' => array( '진료문의 032-542-2879' ),
			)
		),
		'T5 병원' => kplant_t5_clinic_markup(
			array(
				'title' => '서울케이플란트치과',
				'facts' => array( array( '상호', '서울케이플란트치과' ), array( '전화', '032-542-2879' ) ),
				'intro' => array( '내 가족의 치료를 믿고 맡길 수 있는 치과가 되겠습니다' ),
			)
		),
		'T5 원장' => kplant_t5_doctor_markup(
			array(
				'title'      => '강인식 대표원장',
				'career'     => array( array( '전문의', '통합치의학과 전문의' ), array( '학력', '연세대학교 치과대학 영상치의학 박사 과정수료' ) ),
				'philosophy' => array( '내 가족의 치료를 믿고 맡길 수 있는 치과가 되겠습니다' ),
			)
		),
	);
}

/** 그래프(키 → 노드) 안 어디든 $key 가 있나. */
function kplant_task8_has_key( array $node, string $key ): bool {
	foreach ( $node as $k => $v ) {
		if ( $k === $key || ( is_array( $v ) && kplant_task8_has_key( $v, $key ) ) ) {
			return true;
		}
	}
	return false;
}

// ── T3 목차(대표 승인 GEO 1) ───────────────────────────────────────

test(
	'T3 목차 — h2 3개 이상: 직답(첫 문단) 바로 다음에 목차, 링크 수 = h2 수, 각 링크의 앵커가 h2 id 로 있음(JS 없이 HTML) / h2 2개: 목차 없음',
	function () {
		$four = do_blocks(
			kplant_task8_t3(
				array(
					array( '접종 당일에는 무엇을 피해야 하나요?', array( '접종 당일에는 외출, 목욕, 무리한 운동을 피하는 것이 좋습니다.' ) ),
					array( '예방접종 후에 열이 나는데 괜찮은가요?', array( '예방접종 후 24~48시간 이내에 미열이나 보챔, 접종 부위 통증 등이 나타나는 것은 흔한 반응입니다.' ) ),
				)
			)
		);
		$h2s  = kplant_task8_h2s( $four );
		assert_same( 4, count( $h2s ), 'h2 4개(근거·하위 질문 2·바로 병원) ' . wp_json_encode( $h2s, JSON_UNESCAPED_UNICODE ) );
		$toc = kplant_task8_toc( $four );
		assert_same( true, is_array( $toc ), '목차 있음' );
		assert_same( array_map( static fn( array $h ): array => array( $h[0], $h[1] ), $h2s ), $toc, '목차 = h2 순서·글자·앵커' );
		foreach ( $h2s as list( $id, $text ) ) {
			assert_same( true, '' !== $id, "h2 '$text' 에 id" );
		}
		$answer = strpos( $four, '접종 후 20~30분간 병원에 머물며' );
		$nav    = strpos( $four, 'kplant-toc' );
		$first  = strpos( $four, '<h2' );
		assert_same( true, false !== $answer && $answer < $nav && $nav < $first, "순서 직답 → 목차 → 첫 h2 ($answer < $nav < $first)" );

		$two = do_blocks( kplant_task8_t3( array() ) );
		assert_same( 2, count( kplant_task8_h2s( $two ) ), 'h2 2개' );
		assert_same( null, kplant_task8_toc( $two ), 'h2 2개 — 목차 없음' );
	}
);

test(
	'T3 앵커 — 제목 글자에서 만든다(순서·위치와 무관): 앞에 새 하위 질문을 넣어 고쳐도 기존 h2 의 id 그대로 / 같은 제목은 -2 / 직접 단 id 는 그대로 / T2 본문에는 목차를 넣지 않는다',
	function () {
		$q1     = array( '접종 당일에는 무엇을 피해야 하나요?', array( '접종 당일에는 외출, 목욕, 무리한 운동을 피하는 것이 좋습니다.' ) );
		$q2     = array( '예방접종 후에 열이 나는데 괜찮은가요?', array( '대부분 자연스럽게 호전됩니다.' ) );
		$before = kplant_task8_h2s( do_blocks( kplant_task8_t3( array( $q1, $q2 ) ) ) );
		$after  = kplant_task8_h2s( do_blocks( kplant_task8_t3( array( array( '접종 부위가 부으면 어떻게 하나요?', array( '접종부위에 심하지 않은 부종은 있을 수 있습니다.' ) ), $q1, $q2 ) ) ) );
		$ids    = static fn( array $h2s ): array => array_column( $h2s, 0, 1 );
		foreach ( $ids( $before ) as $text => $id ) {
			assert_same( $id, $ids( $after )[ $text ] ?? null, "고친 뒤 '$text' 앵커 그대로" );
		}

		$dup = kplant_task8_h2s( do_blocks( kplant_task8_t3( array( array( '같은 질문', array( '하나' ) ), array( '같은 질문', array( '둘' ) ) ) ) ) );
		$got = array_column( array_filter( $dup, static fn( array $h ): bool => '같은 질문' === $h[1] ), 0 );
		assert_same( array( '같은-질문', '같은-질문-2' ), array_values( $got ), '같은 제목 → 번호' );

		$own = str_replace( '<h2 class="wp-block-heading">접종 당일에는', '<h2 class="wp-block-heading" id="today">접종 당일에는', kplant_task8_t3( array( $q1, $q2 ) ) );
		assert_same( true, str_contains( $own, 'id="today"' ), '직접 단 id 심기' );
		$toc = kplant_task8_toc( do_blocks( $own ) );
		assert_same( true, in_array( array( 'today', '접종 당일에는 무엇을 피해야 하나요?' ), (array) $toc, true ), '직접 단 id 그대로 목차에 ' . wp_json_encode( $toc, JSON_UNESCAPED_UNICODE ) );

		assert_same( null, kplant_task8_toc( do_blocks( kplant_t2_markup( kplant_dev_seed_t2() ) ) ), 'T2 본문(h2 6개)에는 목차 없음' );
	}
);

// ── T3~T5 본문 = 검토 가능(정적 블록 + 허용 목록 블록만), 바깥 그룹 contentOnly ───────────────────────

test(
	'T2~T5 본문 마크업 — 바깥 그룹 templateLock contentOnly / T3·T4·T5 본문으로 원장이 게시한 페이지는 검토 배지·reviewedBy·lastReviewed 가 붙는다(허용 목록 밖 서버 렌더 블록 없음)',
	function () {
		$bodies = kplant_task8_bodies();
		foreach ( $bodies as $label => $content ) {
			$blocks = array_values( array_filter( parse_blocks( $content ), static fn( array $b ): bool => null !== $b['blockName'] ) );
			assert_same( array( 1, 'core/group', 'contentOnly' ), array( count( $blocks ), $blocks[0]['blockName'] ?? null, $blocks[0]['attrs']['templateLock'] ?? null ), "$label · 바깥 그룹 하나 = contentOnly" );
			assert_same( array( 'move' => true, 'remove' => true ), $blocks[0]['attrs']['lock'] ?? null, "$label · 바깥 그룹 자체도 이동·삭제 잠금" );
		}
		$made = array();
		try {
			foreach ( array( 'T3', 'T4', 'T5 병원', 'T5 원장' ) as $label ) {
				$id = $made[] = kplant_t6_reviewed_page_with( $bodies[ $label ] );
				kplant_t7_assert_review_shown( $id, '2026-11-17', "$label 본문" );
			}
		} finally {
			kplant_t6_cleanup( ...$made );
		}
	}
);

test(
	'패턴 4개 등록(kplant/guide-question·info-table-page·entity-clinic·entity-doctor, 분류 kplant, 고정 페이지) — 본문 = 같은 마크업 함수, 바깥 그룹 contentOnly / T5 병원 패턴 사실 표 = 병원 정보(config/clinic.php)',
	function () {
		$registry = WP_Block_Patterns_Registry::get_instance();
		foreach ( array( 'kplant/guide-question' => 'kplant-t3', 'kplant/info-table-page' => 'kplant-t4', 'kplant/entity-clinic' => 'kplant-t5', 'kplant/entity-doctor' => 'kplant-t5' ) as $slug => $class ) {
			$p = $registry->get_registered( $slug );
			assert_same( true, is_array( $p ), "패턴 $slug 등록" );
			assert_same( array( array( 'kplant' ), array( 'page' ) ), array( $p['categories'] ?? null, $p['postTypes'] ?? null ), "$slug 분류·글 종류" );
			$blocks = array_values( array_filter( parse_blocks( $p['content'] ), static fn( array $b ): bool => null !== $b['blockName'] ) );
			assert_same( 'contentOnly', $blocks[0]['attrs']['templateLock'] ?? null, "$slug 바깥 그룹 contentOnly" );
			assert_same( true, str_contains( (string) ( $blocks[0]['attrs']['className'] ?? '' ), $class ), "$slug 바깥 그룹 $class" );
		}
		$clinic  = Graph::clinicInfo();
		$content = $registry->get_registered( 'kplant/entity-clinic' )['content'];
		foreach ( array( $clinic['name'], $clinic['telephone'], $clinic['addressText'], $clinic['representative'] ) as $fact ) {
			assert_same( true, str_contains( $content, esc_html( $fact ) ), "T5 병원 사실 표에 '$fact'" );
		}
	}
);

// ── 블록 잠금(편집기 설정) ─────────────────────────────────────────

test(
	'블록 잠금 — block_editor_settings_all: canLockBlocks·codeEditingEnabled = kplant_unlock_blocks 권한(원장·관리자 true, 직원·칼럼 봇 false)',
	function () {
		$context = new WP_Block_Editor_Context( array( 'post' => get_post( (int) get_option( 'page_on_front' ) ) ?: null ) );
		$got     = array();
		foreach ( array( 'staff1', 'seedbot', 'columnbot', 'director1', 'admin' ) as $login ) {
			$s             = kplant_t6_as( $login, static fn() => apply_filters( 'block_editor_settings_all', array( 'canLockBlocks' => true, 'codeEditingEnabled' => true ), $context ) );
			$got[ $login ] = array( $s['canLockBlocks'], $s['codeEditingEnabled'] );
		}
		assert_same(
			array(
				'staff1'    => array( false, false ),
				'seedbot'   => array( false, false ),
				'columnbot' => array( false, false ),
				'director1' => array( true, true ),
				'admin'     => array( true, true ),
			),
			$got,
			'역할별 잠금 해제·코드 편집'
		);
	}
);

// ── T4 기준일·T5 외부 프로필(템플릿 — 자기 페이지 메타) ─────────────────────

test(
	'T4 기준일(템플릿 kplant/asof) — 본문에 H1 이 없어 템플릿이 제목을 그리는 페이지에서 기준일 메타가 있으면 "기준일 Y.m.d", 본문 H1 페이지·기준일 없는 페이지는 없음',
	function () {
		$made = array();
		try {
			$t4 = $made[] = kplant_t6_page( array( 'post_content' => kplant_t4_markup( array( 'table' => array( 'caption' => '', 'head' => array( '구분', '검사 항목' ), 'rows' => array( array( '혈액 검사', '혈구 검사 (CBC)' ) ) ), 'notes' => array() ) ) ), array( 'kplant_data_asof' => '2026-10-22' ) );
			$out = kplant_task8_block( $t4, 'kplant/asof' );
			assert_same( true, str_contains( $out, 'kplant-asof' ) && str_contains( wp_strip_all_tags( $out ), '기준일 2026.10.22' ), "T4 기준일 '$out'" );
			assert_same( true, str_contains( $out, 'datetime="2026-10-22"' ), 'time datetime' );
			$no_asof = $made[] = kplant_t6_page( array( 'post_content' => kplant_t4_markup( array( 'table' => array( 'caption' => '', 'head' => array(), 'rows' => array( array( 'a', 'b' ) ) ), 'notes' => array() ) ) ) );
			assert_same( '', kplant_task8_block( $no_asof, 'kplant/asof' ), '기준일 없음' );
			$t3 = $made[] = kplant_t6_page( array( 'post_content' => kplant_task8_t3( array() ) ), array( 'kplant_data_asof' => '2026-10-22' ) );
			assert_same( '', kplant_task8_block( $t3, 'kplant/asof' ), '본문 H1(T3) — 기준일은 검토 배지가' );
		} finally {
			kplant_t6_cleanup( ...$made );
		}
	}
);

test(
	'T5 외부 프로필(템플릿 kplant/profile-links) = 페이지 메타 kplant_physician.sameAs — 구조화 데이터 Physician sameAs 와 같은 주소·순서, 없으면 구역 없음',
	function () {
		$made = array();
		try {
			$urls = array( 'https://seoulkplant.kr/sub/sub01_02.html', 'https://example.org/task8-profile' );
			$doc  = $made[] = kplant_t6_page(
				array( 'post_content' => kplant_t5_doctor_markup( array( 'title' => '시험 원장', 'career' => array( array( '전문의', '통합치의학과 전문의' ) ), 'philosophy' => array() ) ) ),
				array( 'kplant_physician' => array( 'name' => 'Task8 시험 원장 ' . wp_generate_password( 4, false ), 'sameAs' => $urls ) )
			);
			$out = kplant_task8_block( $doc, 'kplant/profile-links' );
			preg_match_all( '~<a\b[^>]*href="([^"]+)"~', $out, $m );
			assert_same( $urls, array_map( static fn( string $u ): string => html_entity_decode( $u, ENT_QUOTES ), $m[1] ), "화면 외부 프로필 = 메타 sameAs '$out'" );
			$node = array_values( array_filter( Graph::physicians(), static fn( array $p ): bool => get_permalink( $doc ) . '#physician' === $p['@id'] ) );
			assert_same( $urls, $node[0]['sameAs'] ?? null, 'Physician sameAs 같은 값' );
			$plain = $made[] = kplant_t6_page( array( 'post_content' => 'x' ) );
			assert_same( '', kplant_task8_block( $plain, 'kplant/profile-links' ), 'sameAs 없음 — 구역 없음' );
		} finally {
			kplant_t6_cleanup( ...$made );
		}
	}
);

// ── 허브 하위 목록 ────────────────────────────────────────────────

test(
	'허브 kplant/child-list = 게시된 하위 페이지 카드(메뉴 순서, 제목 = Nav 게시본) — 초안 하위·직원 같은 슬러그 초안 제목은 없다 / 하위가 없으면 구역 없음',
	function () {
		$made = array();
		try {
			$hub   = $made[] = kplant_t7_page( 'task8-hub-' . kplant_t7_rand(), 'Task8 허브' );
			$b     = $made[] = kplant_t7_page( 'b', '둘째 하위', $hub, 'publish', 2 );
			$a     = $made[] = kplant_t7_page( 'a', '첫째 하위', $hub, 'publish', 1 );
			$draft = $made[] = kplant_t7_page( 'c', '초안 하위', $hub, 'draft', 3 );
			Nav::flush();
			$out = kplant_task8_block( $hub, 'kplant/child-list' );
			preg_match_all( '~<a\b[^>]*href="([^"]+)"[^>]*>.*?kplant-child-card__title">(.*?)</span>~s', $out, $m, PREG_SET_ORDER );
			assert_same(
				array( array( get_permalink( $a ), '첫째 하위' ), array( get_permalink( $b ), '둘째 하위' ) ),
				array_map( static fn( array $x ): array => array( html_entity_decode( $x[1] ), $x[2] ), $m ),
				"게시된 하위 카드만·메뉴 순서 '$out'"
			);
			assert_same( false, str_contains( $out, '초안 하위' ), '초안 하위 없음' );
			$empty = $made[] = kplant_t7_page( 'task8-empty-' . kplant_t7_rand(), 'Task8 빈 허브' );
			Nav::flush();
			assert_same( '', kplant_task8_block( $empty, 'kplant/child-list' ), '하위 없음 — 구역 없음' );
		} finally {
			kplant_t6_cleanup( ...array_reverse( $made ) );
			Nav::flush();
		}
	}
);

// ── 칼럼 메타 계약(Task 12 가 값을 쓴다) ─────────────────────────────

test(
	'칼럼 메타 등록 — kplant_naver_log_no(숫자)·kplant_imported_at(Y-m-d) 글 메타, REST 노출, 쓰기 = 관리자·칼럼 봇만(직원 403), 날짜 아닌 값은 빈 값',
	function () {
		foreach ( array( ColumnMeta::LOG_NO, ColumnMeta::IMPORTED_AT ) as $key ) {
			assert_same( true, registered_meta_key_exists( 'post', $key, 'post' ), "$key 등록" );
		}
		$made = array();
		try {
			$notice = $made[] = (int) kplant_t6_rest_req_as( 'staff1', 'POST', '/wp/v2/posts', array( 'title' => 'Task8 직원 공지 초안', 'status' => 'draft' ) )->get_data()['id'];
			$r      = kplant_t6_rest_req_as( 'staff1', 'POST', "/wp/v2/posts/$notice", array( 'meta' => array( ColumnMeta::IMPORTED_AT => '2026-11-14' ) ) );
			assert_same( 403, $r->get_status(), '직원 — 정리일 쓰기 403' );
			$r = kplant_t6_rest_req_as( 'staff1', 'POST', "/wp/v2/posts/$notice", array( 'meta' => array( ColumnMeta::LOG_NO => '224012345678' ) ) );
			assert_same( 403, $r->get_status(), '직원 — 원문 번호 쓰기 403' );
			assert_same( array( '', '' ), array( get_post_meta( $notice, ColumnMeta::LOG_NO, true ), get_post_meta( $notice, ColumnMeta::IMPORTED_AT, true ) ), '직원 시도 뒤 빈 값' );

			$column = $made[] = (int) kplant_t6_rest_req_as( 'columnbot', 'POST', '/wp/v2/posts', array( 'title' => 'Task8 칼럼 봇 글', 'status' => 'draft', 'categories' => array( (int) get_term_by( 'slug', 'columns', 'category' )->term_id ) ) )->get_data()['id'];
			$r      = kplant_t6_rest_req_as( 'columnbot', 'POST', "/wp/v2/posts/$column", array( 'meta' => array( ColumnMeta::LOG_NO => '224012345678', ColumnMeta::IMPORTED_AT => '2026-11-14' ) ) );
			assert_same( 200, $r->get_status(), '칼럼 봇 — 쓰기 ' . wp_json_encode( $r->get_data()['message'] ?? '', JSON_UNESCAPED_UNICODE ) );
			assert_same( array( '224012345678', '2026-11-14' ), array( $r->get_data()['meta'][ ColumnMeta::LOG_NO ] ?? null, $r->get_data()['meta'][ ColumnMeta::IMPORTED_AT ] ?? null ), '칼럼 봇 — REST 값' );
			$r = kplant_t6_rest_req_as( 'admin', 'POST', "/wp/v2/posts/$column", array( 'meta' => array( ColumnMeta::IMPORTED_AT => '2026-02-30' ) ) );
			assert_same( 200, $r->get_status(), '관리자 — 쓰기' );
			assert_same( '', get_post_meta( $column, ColumnMeta::IMPORTED_AT, true ), '없는 날짜 → 빈 값' );
			update_post_meta( $column, ColumnMeta::LOG_NO, 'abc123' );
			assert_same( '', get_post_meta( $column, ColumnMeta::LOG_NO, true ), '숫자 아닌 번호 → 빈 값' );
		} finally {
			kplant_t6_cleanup( ...$made );
		}
	}
);

// ── T6 칼럼·공지 상세(대표 승인 GEO 2) ──────────────────────────────

test(
	'T6 kplant/post-meta — 칼럼 원문 번호·정리일 있음: "원문 게시 {post_date} · 홈페이지 정리 {정리일}" + 네이버 블로그 원문 링크(https://blog.naver.com/seoulkdent/{logNo}, 같은 창) / 정리일 없음: 원문 게시만 / 번호 없는 칼럼·공지: 작성일 + 수정일(다를 때만) / 작성자 = 칼럼 원장 이름, 공지 병원 이름',
	function () {
		$made   = array();
		$author = Graph::columnAuthor();
		$clinic = Graph::clinicInfo()['name'];
		try {
			$both = $made[] = kplant_task8_post( 'columns', array( 'post_date' => '2025-03-04 09:00:00' ), array( ColumnMeta::LOG_NO => '224012345678', ColumnMeta::IMPORTED_AT => '2026-11-14' ) );
			$out  = kplant_task8_block( $both, 'kplant/post-meta' );
			$text = preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $out ) );
			assert_same( true, str_contains( $text, '원문 게시 2025.03.04 · 홈페이지 정리 2026.11.14' ), "두 날짜 '$text'" );
			assert_same( 1, preg_match_all( '~<a\b([^>]*)>(.*?)</a>~s', $out, $links, PREG_SET_ORDER ) >= 1 ? 1 : 0, '링크 있음' );
			$source = array_values( array_filter( $links, static fn( array $l ): bool => str_contains( $l[2], '네이버 블로그 원문' ) ) );
			assert_same( 1, count( $source ), "원문 링크 1개 '$out'" );
			assert_same( true, str_contains( $source[0][1], 'href="https://blog.naver.com/seoulkdent/224012345678"' ), '원문 주소 정확히' );
			assert_same( false, str_contains( $source[0][1], 'target=' ), '같은 창(target 없음)' );
			assert_same( true, str_contains( $text, '작성자 ' . $author['label'] ), "칼럼 작성자 = 원장 '$text'" );
			assert_same( false, str_contains( $text, '작성일' ), '원문 칼럼 — 작성일·수정일 줄 대신 두 날짜' );

			$no_import = $made[] = kplant_task8_post( 'columns', array( 'post_date' => '2025-03-05 09:00:00' ), array( ColumnMeta::LOG_NO => '224012345679' ) );
			$text      = preg_replace( '/\s+/u', ' ', wp_strip_all_tags( kplant_task8_block( $no_import, 'kplant/post-meta' ) ) );
			assert_same( true, str_contains( $text, '원문 게시 2025.03.05' ) && ! str_contains( $text, '홈페이지 정리' ), "정리일 없음 — 원문 게시만 '$text'" );
			assert_same( true, str_contains( $text, '네이버 블로그 원문' ), '정리일 없어도 원문 링크' );

			$plain = $made[] = kplant_task8_post( 'columns', array( 'post_date' => '2025-03-06 09:00:00' ) );
			$text  = preg_replace( '/\s+/u', ' ', wp_strip_all_tags( kplant_task8_block( $plain, 'kplant/post-meta' ) ) );
			assert_same( true, str_contains( $text, '작성일 2025.03.06' ) && ! str_contains( $text, '수정일' ) && ! str_contains( $text, '원문' ), "번호 없는 칼럼, 고치지 않음 — 작성일만 '$text'" );
			kplant_t6_as( 'admin', static fn() => wp_update_post( array( 'ID' => $plain, 'post_content' => '<!-- wp:paragraph --><p>고친 본문</p><!-- /wp:paragraph -->' ) ) );
			$modified = get_the_modified_date( 'Y.m.d', $plain );
			$text     = preg_replace( '/\s+/u', ' ', wp_strip_all_tags( kplant_task8_block( $plain, 'kplant/post-meta' ) ) );
			assert_same( true, str_contains( $text, "작성일 2025.03.06 · 수정일 $modified" ), "고친 칼럼 — 수정일 '$text'" );

			$notice = $made[] = kplant_task8_post( 'notices', array( 'post_date' => '2025-12-12 09:00:00' ), array( ColumnMeta::LOG_NO => '224099999999' ) );
			$text   = preg_replace( '/\s+/u', ' ', wp_strip_all_tags( kplant_task8_block( $notice, 'kplant/post-meta' ) ) );
			assert_same( true, str_contains( $text, '작성일 2025.12.12' ) && str_contains( $text, "작성자 $clinic" ), "공지 — 작성일·병원 이름 '$text'" );
			assert_same( false, str_contains( $text, '원문' ), '공지에는 원문 번호가 있어도 원문 링크 없음(칼럼만)' );
		} finally {
			kplant_t6_cleanup( ...$made );
		}
	}
);

test(
	'T6 kplant/post-prev-next — 같은 카테고리의 이전·다음 글만(사이에 다른 카테고리 글이 있어도 건너뜀)',
	function () {
		$made = array();
		try {
			$n1 = $made[] = kplant_task8_post( 'notices', array( 'post_date' => '2020-01-01 09:00:00', 'post_title' => 'Task8 공지 1' ) );
			$c  = $made[] = kplant_task8_post( 'columns', array( 'post_date' => '2020-01-02 09:00:00', 'post_title' => 'Task8 칼럼 사이' ) );
			$n2 = $made[] = kplant_task8_post( 'notices', array( 'post_date' => '2020-01-03 09:00:00', 'post_title' => 'Task8 공지 2' ) );
			$c2 = $made[] = kplant_task8_post( 'columns', array( 'post_date' => '2020-01-04 09:00:00', 'post_title' => 'Task8 칼럼 사이 2' ) );
			$n3 = $made[] = kplant_task8_post( 'notices', array( 'post_date' => '2020-01-05 09:00:00', 'post_title' => 'Task8 공지 3' ) );
			$out = kplant_task8_block( $n2, 'kplant/post-prev-next' );
			preg_match( '~<a\b[^>]*rel="prev"[^>]*href="([^"]+)"|<a\b[^>]*href="([^"]+)"[^>]*rel="prev"~', $out, $prev );
			preg_match( '~<a\b[^>]*rel="next"[^>]*href="([^"]+)"|<a\b[^>]*href="([^"]+)"[^>]*rel="next"~', $out, $next );
			assert_same( array( get_permalink( $n1 ), get_permalink( $n3 ) ), array( html_entity_decode( $prev[1] ?: ( $prev[2] ?? '' ) ), html_entity_decode( $next[1] ?: ( $next[2] ?? '' ) ) ), "같은 카테고리 이전·다음 '$out'" );
			assert_same( false, str_contains( $out, '칼럼 사이' ), '다른 카테고리 글 없음' );
		} finally {
			kplant_t6_cleanup( ...$made );
		}
	}
);

test(
	'칼럼 JSON-LD(Graph::compose) — BlogPosting datePublished = post_date, dateModified = 정리일(있으면)·없으면 post_modified, isBasedOn·sameAs = 원문 주소, 작성자 = 원장(같은 이름의 게시된 의료진 노드 또는 Person), 작성자 프로필(칼럼 봇) 노드 없음, reviewedBy·lastReviewed 없음 / 공지 작성자 = 병원',
	function () {
		$made = array();
		try {
			$doc  = $made[] = kplant_t6_page( array( 'post_title' => 'Task8 원장', 'menu_order' => -100 ), array( 'kplant_physician' => array( 'name' => Graph::columnAuthor()['name'], 'jobTitle' => '대표원장' ) ) );
			$col  = $made[] = kplant_task8_post( 'columns', array( 'post_date' => '2025-03-04 09:00:00' ), array( ColumnMeta::LOG_NO => '224012345678', ColumnMeta::IMPORTED_AT => '2026-11-14' ) );
			$post = get_post( $col );
			$data = Graph::compose( kplant_task8_rank_math_post( $post ), $post );
			$art  = $data['richSnippet'];
			assert_same( array( get_post_time( 'c', false, $post ), '2026-11-14' ), array( $art['datePublished'], $art['dateModified'] ), '두 날짜' );
			assert_same( '2025-03-04', substr( $art['datePublished'], 0, 10 ), 'datePublished = 원문 게시일' );
			assert_same( array( 'https://blog.naver.com/seoulkdent/224012345678', array( 'https://blog.naver.com/seoulkdent/224012345678' ) ), array( $art['isBasedOn'] ?? null, $art['sameAs'] ?? null ), '원문 주소' );
			$physician = array_values( array_filter( Graph::physicians(), static fn( array $p ): bool => $p['name'] === Graph::columnAuthor()['name'] ) )[0];
			assert_same( array( '@id' => $physician['@id'] ), $art['author'], '작성자 = 원장 의료진 노드' );
			assert_same( false, isset( $data['ProfilePage'] ), '칼럼 봇 작성자 노드 없음' );
			assert_same( false, str_contains( wp_json_encode( $data ), 'columnbot' ) || str_contains( wp_json_encode( $data ), 'staff-profile' ), '칼럼 봇 프로필 흔적 없음' );
			assert_same( array( false, false ), array( kplant_task8_has_key( $data, 'reviewedBy' ), kplant_task8_has_key( $data, 'lastReviewed' ) ), '원장 검토 표시 없음(칼럼)' );
			assert_same( array( get_post_time( 'c', false, $post ), '2026-11-14' ), array( $data['WebPage']['datePublished'], $data['WebPage']['dateModified'] ), 'WebPage 날짜도 같은 값' );

			delete_post_meta( $col, ColumnMeta::IMPORTED_AT );
			$data = Graph::compose( kplant_task8_rank_math_post( get_post( $col ) ), get_post( $col ) );
			assert_same( get_post_modified_time( 'c', false, get_post( $col ) ), $data['richSnippet']['dateModified'], '정리일 없음 — post_modified' );

			$person = Graph::columnAuthor( array( 'columnAuthor' => 'Task8 없는 원장', 'columnAuthorTitle' => '원장' ) );
			assert_same( array( null, 'Task8 없는 원장 원장' ), array( $person['physician'], $person['label'] ), '의료진 페이지 없는 이름 — Person' );

			$plain = $made[] = kplant_task8_post( 'columns', array( 'post_date' => '2025-03-06 09:00:00' ) );
			$data  = Graph::compose( kplant_task8_rank_math_post( get_post( $plain ) ), get_post( $plain ) );
			assert_same( array( false, false ), array( isset( $data['richSnippet']['isBasedOn'] ), isset( $data['richSnippet']['sameAs'] ) ), '원문 번호 없는 칼럼 — 원문 주소 없음' );

			$notice = $made[] = kplant_task8_post( 'notices' );
			$data   = Graph::compose( kplant_task8_rank_math_post( get_post( $notice ) ), get_post( $notice ) );
			assert_same( array( '@id' => Graph::clinicId() ), $data['richSnippet']['author'], '공지 작성자 = 병원' );
			assert_same( false, isset( $data['ProfilePage'] ), '공지 — 작성자 프로필 노드 없음' );
		} finally {
			kplant_t6_cleanup( ...$made );
		}
	}
);

// ── Task 8 수정 1(Codex 교차 검증 F1~F6 — 코디네이터 Ruling 2026-11-15) ───────────────────────

/**
 * $id 의 익명 공개 응답 전체(실제로 보낸 화면 — served-output.test.php kplant_t12_view: 메인 질의 → 템플릿 → template_include → 버퍼 판정).
 * 통합 1(Task 6 수정 12·13 뒤): 검토 배지·JSON-LD reviewedBy·lastReviewed 는 그 응답의 공개 판정(LiveSeal)이 넣는다 — 본문만 그린 HTML(do_blocks)에는
 * 배지가 나오지 않는다(배지 블록은 판정 중인 응답에서만 자리표시를 낸다, 수정 12 Ruling 2).
 */
function kplant_task8_served( int $id ): string {
	return kplant_t12_view( $id );
}

test(
	'수정 1 F1 — T3·T4·T5 병원·T5 원장 본문: 원장 승인 → 실제 공개 응답 검토 3표시 111(배지 1개·reviewedBy·lastReviewed) = MedicalWebPage reviewedBy 있음 / 승인 전(관리자 게시 — 검토 기록 없음) → 공개 응답 000·reviewedBy 없음 / 직원 수정안을 관리자가 원장 없이 승인(직원 변경 공개) → 공개 응답 000·reviewedBy 없음',
	function () {
		$director = get_user_by( 'login', 'director1' );
		foreach ( array( 'T3', 'T4', 'T5 병원', 'T5 원장' ) as $label ) {
			$content  = kplant_task8_bodies()[ $label ];
			$before   = 0;
			$approved = 0;
			$revision = 0;
			try {
				// 승인 전 — 관리자 게시(관리자는 검토 기록 대상 아님), 기준일 있는 의학 페이지.
				$before = kplant_t6_page( array( 'post_content' => $content ), kplant_t6_medical_meta() );
				kplant_t12_assert_hidden( kplant_task8_served( $before ), "$label · 승인 전 — 공개 응답" );
				assert_same( false, isset( Graph::page( get_post( $before ) )['reviewedBy'] ), "$label · 승인 전 — reviewedBy 없음" );

				// 원장 승인 → 실제 공개 응답 검토 3표시 111(배지 1개).
				$approved = kplant_t6_reviewed_page_with( $content );
				$html     = kplant_task8_served( $approved );
				kplant_t12_assert_shown( $html, "$label · 원장 승인 — 공개 응답" );
				assert_same( true, str_contains( wp_strip_all_tags( $html ), '의학적 검토: ' . $director->display_name . ' · 기준일 2026.11.01' ), "$label · 배지 글자" );
				assert_same( array( '@type' => 'Person', 'name' => $director->display_name ), Graph::page( get_post( $approved ) )['reviewedBy'] ?? null, "$label · 원장 승인 — reviewedBy" );

				// 직원 변경 공개(직원 수정안 → 관리자가 원장 없이 승인) — 공개 응답 000, 원천 reviewedBy 없음.
				$revision = kplant_t6_submitted_revision( $approved, (string) preg_replace( '~</p>~', ' (직원 수정)</p>', $content, 1 ) );
				kplant_t6_rvy_approve( 'admin', $revision, kplant_t6_kst( '2026-11-20 10:00' ) );
				clean_post_cache( $approved );
				$html = kplant_task8_served( $approved );
				assert_same( true, str_contains( $html, '(직원 수정)' ), "$label · 직원 변경이 게시본에 반영" );
				kplant_t12_assert_hidden( $html, "$label · 직원 변경 뒤 — 공개 응답" );
				assert_same( false, isset( Graph::page( get_post( $approved ) )['reviewedBy'] ), "$label · 직원 변경 뒤 — reviewedBy 없음" );
			} finally {
				if ( $revision > 0 ) {
					kplant_t6_rev_cleanup( $approved, $revision );
				}
				kplant_t6_cleanup( $before, $approved );
			}
		}
	}
);

test(
	'수정 1 F2 — 공지(병원 명의)·칼럼(원장 글)의 Open Graph·Twitter 작성자 계열에 작성 계정 프로필 없음: 공지 article:author·twitter:creator = 병원 사이트 설정 값(없으면 빈 값 — 출력 안 함)·Slack "Written by" = 병원 이름, 칼럼 = 원장 이름(config columnAuthor)·개인 계정 값 빈 값, Rank Math 작성자 변수·oEmbed 작성자도 같은 값 / 게시판 밖 글은 Rank Math 그대로(대조)',
	function () {
		$staff   = get_user_by( 'login', 'staff1' );
		$saved   = array( $staff->display_name, (string) get_user_meta( $staff->ID, 'description', true ) );
		$titles0 = get_option( 'rank-math-options-titles' );
		$clinic  = Graph::clinicInfo()['name'];
		$doctor  = Graph::columnAuthor()['name'];
		$written = __( 'Written by', 'seo-by-rank-math' );
		$made    = array();
		try {
			$notice = $made[] = kplant_task8_post( 'notices', array( 'post_author' => $staff->ID ) );
			$column = $made[] = kplant_task8_post( 'columns', array( 'post_author' => $staff->ID ) );
			$plain  = $made[] = (int) kplant_t6_as( 'admin', static fn() => wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Task8 수정1 대조 글', 'post_author' => $staff->ID ), true ) );
			wp_update_user( array( 'ID' => $staff->ID, 'display_name' => 'UNREVIEWED 직원 이름', 'description' => 'UNREVIEWED 소개' ) );
			clean_user_cache( $staff->ID );
			$og = static fn( int $id ): array => kplant_t6_on_screen(
				$id,
				static fn(): array => array(
					'article:author'  => apply_filters( 'rank_math/opengraph/facebook/article_author', 'https://facebook.com/unreviewed-staff' ),
					'twitter:creator' => apply_filters( 'rank_math/opengraph/twitter/twitter_creator', '@unreviewed_staff' ),
					'written'         => ( apply_filters( 'rank_math/opengraph/slack_enhanced_data', array( $written => get_the_author(), 'Time to read' => '1분' ) ) )[ $written ] ?? null,
				)
			);

			// 병원 사이트 설정 값이 없으면 빈 값(출력 안 함).
			$titles = is_array( $titles0 ) ? $titles0 : array();
			update_option( 'rank-math-options-titles', array_merge( $titles, array( 'facebook_author_urls' => '', 'twitter_author_names' => '' ) ) );
			assert_same( array( 'article:author' => '', 'twitter:creator' => '', 'written' => $clinic ), $og( $notice ), '공지 — 병원 설정 없음: 작성자 태그 빈 값·Written by 병원' );
			assert_same( array( 'article:author' => '', 'twitter:creator' => '', 'written' => $doctor ), $og( $column ), '칼럼 — 개인 계정 값 빈 값·Written by 원장' );
			// 병원 사이트 설정 값이 있으면 공지는 병원 값(고정 페이지와 같은 규칙), 칼럼은 여전히 빈 값(원장 개인 계정 설정 없음).
			update_option( 'rank-math-options-titles', array_merge( $titles, array( 'facebook_author_urls' => 'https://facebook.com/kplant-clinic', 'twitter_author_names' => 'kplant_clinic' ) ) );
			assert_same( array( 'article:author' => 'https://facebook.com/kplant-clinic', 'twitter:creator' => '@kplant_clinic', 'written' => $clinic ), $og( $notice ), '공지 — 병원 설정 값' );
			assert_same( array( 'article:author' => '', 'twitter:creator' => '', 'written' => $doctor ), $og( $column ), '칼럼 — 병원 설정이 있어도 원장 글' );
			// 대조: 게시판 밖 글은 Rank Math 그대로(작성 계정 프로필 — 수정 6 ① 대조).
			assert_same( array( 'article:author' => 'https://facebook.com/unreviewed-staff', 'twitter:creator' => '@unreviewed_staff', 'written' => 'UNREVIEWED 직원 이름' ), $og( $plain ), '대조 — 게시판 밖 글은 작성 계정 값 그대로' );

			// Rank Math 작성자 변수(%name%·%post_author%·%user_description%)·oEmbed 작성자.
			assert_same( "N $clinic $clinic", trim( kplant_t7_rank_math( 'N %name% %post_author% %user_description%', $notice ) ), '공지 — 작성자 변수 = 병원' );
			assert_same( "C $doctor $doctor", trim( kplant_t7_rank_math( 'C %name% %post_author% %user_description%', $column ) ), '칼럼 — 작성자 변수 = 원장' );
			assert_same( 'P UNREVIEWED 직원 이름 UNREVIEWED 소개', kplant_t7_rank_math( 'P %name% %user_description%', $plain ), '대조 — 게시판 밖 글 작성자 변수 그대로' );
			$e = get_oembed_response_data( get_post( $notice ), 600 );
			assert_same( array( $clinic, home_url( '/' ) ), array( $e['author_name'] ?? null, $e['author_url'] ?? null ), '공지 — oEmbed 작성자 = 병원' );
			$e = get_oembed_response_data( get_post( $column ), 600 );
			assert_same( $doctor, $e['author_name'] ?? null, '칼럼 — oEmbed 작성자 = 원장' );
			assert_same( false, str_contains( (string) ( $e['author_url'] ?? '' ), '/author/' ), '칼럼 — oEmbed 작성자 주소에 작성 계정 보관함 없음' );
			$e = get_oembed_response_data( get_post( $plain ), 600 );
			assert_same( 'UNREVIEWED 직원 이름', $e['author_name'] ?? null, '대조 — 게시판 밖 글 oEmbed 작성자 그대로' );
		} finally {
			update_option( 'rank-math-options-titles', $titles0 );
			wp_update_user( array( 'ID' => $staff->ID, 'display_name' => $saved[0], 'description' => $saved[1] ) );
			clean_user_cache( $staff->ID );
			kplant_t6_cleanup( ...$made );
		}
	}
);

test(
	'수정 1 F3 — T5 사실·이력 표 첫 열 = 행 머리글(th scope="row"), 값 = td / T3·T4 표(머리 행 thead th)는 그대로',
	function () {
		$bodies = kplant_task8_bodies();
		foreach ( array( 'T5 병원' => 'facts', 'T5 원장' => 'career' ) as $label => $sec ) {
			$html = do_blocks( $bodies[ $label ] );
			assert_same( 1, preg_match( '~<section\b[^>]*\bkplant-sec-' . $sec . '\b.*?<tbody>(.*?)</tbody>~s', $html, $m ), "$label · $sec 표" );
			preg_match_all( '~<tr>(.*?)</tr>~s', $m[1], $rows );
			assert_same( true, count( $rows[1] ) >= 2, "$label · 행 2개 이상" );
			foreach ( $rows[1] as $row ) {
				assert_same( 1, preg_match( '~^<th scope="row">[^<]+</th><td>[^<]*</td>$~', $row ), "$label · 행 = th scope=row + td '$row'" );
			}
		}
		foreach ( array( 'T3', 'T4' ) as $label ) {
			$html = do_blocks( $bodies[ $label ] );
			assert_same( 0, substr_count( $html, 'scope="row"' ), "$label · 행 머리글 없음(머리 행 표)" );
			assert_same( true, str_contains( $html, '<thead><tr><th>' ), "$label · 머리 행 그대로" );
		}
	}
);

test(
	'수정 1 F6 — T2 Rank Math FAQ 블록 저장 HTML = 설치본 FAQ 블록 save 출력(편집기 검증 통과 — includes/modules/schema/blocks/faq/assets/src/save.js): div.wp-block-rank-math-faq-block > div.rank-math-faq-item > h3.rank-math-question + div.rank-math-answer · 질문이 없으면 빈 블록 / 공개 화면 FAQ(서버 렌더)는 저장 HTML 과 무관하게 그대로',
	function () {
		$seed   = kplant_dev_seed_t2();
		$blocks = array();
		$walk   = static function ( array $list ) use ( &$walk, &$blocks ): void {
			foreach ( $list as $b ) {
				if ( 'rank-math/faq-block' === $b['blockName'] ) {
					$blocks[] = $b;
				}
				$walk( $b['innerBlocks'] );
			}
		};
		$walk( parse_blocks( kplant_t2_markup( $seed ) ) );
		assert_same( 1, count( $blocks ), 'FAQ 블록 1개' );
		$faq   = $blocks[0];
		$items = '';
		foreach ( $seed['faq'] as list( $q, $a ) ) {
			$items .= '<div class="rank-math-faq-item"><h3 class="rank-math-question">' . esc_html( $q ) . '</h3><div class="rank-math-answer">' . esc_html( $a ) . '</div></div>';
		}
		assert_same( '<div class="wp-block-rank-math-faq-block">' . $items . '</div>', trim( $faq['innerHTML'] ), 'FAQ 저장 HTML = save 출력' );
		assert_same( count( $seed['faq'] ), count( $faq['attrs']['questions'] ?? array() ), '질문 속성 그대로' );

		// 질문 없는 FAQ(패턴 kplant/clinic-detail) — save 가 null → 빈 블록 주석.
		$empty = kplant_t2_markup( array( 'faq' => array() ) + $seed );
		assert_same( false, str_contains( $empty, 'wp:rank-math/faq-block' ) || str_contains( $empty, 'kplant-sec-faq' ), '질문 없음 — FAQ 구역을 내지 않는다(치과판)' );

		// 공개 화면: 서버 렌더(Rank Math render + 테마 아코디언)는 속성만 읽는다 — 저장 HTML 이 없던 때와 같은 출력.
		$bare                 = $faq;
		$bare['innerHTML']    = '';
		$bare['innerContent'] = array();
		assert_same( render_block( $bare ), render_block( $faq ), '공개 화면 FAQ 출력 그대로' );
	}
);

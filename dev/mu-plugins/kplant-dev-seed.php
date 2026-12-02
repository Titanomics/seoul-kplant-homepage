<?php
/**
 * Plugin Name: kplant 홈 예시 시드(로컬 전용)
 * Description: `pnpm dev` 하나로 홈·메뉴·T2 시험 페이지 예시가 보이게 하는 로컬 시드. 배포 대상(wp-content/) 아님 — dev/ 만 Playground 에 마운트된다.
 *
 * dev/blueprint.json 마지막 단계(runPHP)가 kplant_dev_seed() 를 한 번 부른다(새 Playground 마다 1회). 요청마다 실행되는 코드는 없다.
 * 원천: content/sitemap.json(Playground 에 /wordpress/wp-content/kplant-content 로 마운트 — dev/start.ts).
 *
 * 만드는 것(관리자 계정으로, 이미 있으면 건너뜀 — 여러 번 불러도 같은 결과):
 *  - sitemap.json 의 페이지 전부: 허브 7개는 템플릿 page-hub, 보류 1쪽(비만치료 — 코디네이터 Ruling ②. 발달·언어는 병원 의견 2026-11-19 로 삭제,
 *    정헌종 원장은 대표 지시 2026-11-26 으로 보류에서 빼 게시 — 일요일 진료 원장)은 초안(메뉴에 안 나옴),
 *    나머지는 게시. 글은 원고 전 자리 표시 한 줄(2단계 의학 원고 범위). 의학 문장을 새로 쓰지 않는다.
 *  - T2 시험 페이지 growth/precocious-puberty-test: 패턴 kplant/clinic-detail 과 같은 구조(kplant_t2_markup — 본문은 FAQ 까지, 관련·예약·전화·출처는
 *    템플릿 page.html)에 병원 자료 원문만
 *    (근거 docs/design/copy-sources.md §3). 병원 확인 대상(주말 "오후 2~3시 방문 권유")·근거 확인 대상(CRESCOM C11 등)은 넣지 않는다.
 *  - /consult/ 페이지 = 상담·예약 안내(테마 템플릿 page-consult — 네이버·카카오·전화 바로가기, 본문 비움). 수정 1차(대표 결정 2026-11-19): 비밀글 상담
 *    KBoard 게시판(Task 11)은 어디에도 연결하지 않는다 — 게시판은 consult.spec 시험 전용 페이지(kplant-consult-test.php)가 시험 동안만 건다,
 *    공지 1건(병원 공지 #37 원문).
 *  - Task 8 시험 페이지(병원 자료 docx 원문만 — 인용 위치는 각 함수 주석, docx L### = t7-prep/tools/out/kplant_docx.txt 줄):
 *    T3 checkup/vaccination-precautions(예방접종 후 주의사항·발열 Q&A) · T4 guide/tests(검사항목 — 자체 당일 검사) ·
 *    T5 병원 about(허브 본문 — 사실 표는 config/clinic.php 와 같은 값) · T5 원장 about/doctors/go-sihwan(확인된 자격 2줄 + 메타 kplant_physician)
 *    · T5 원장 about/doctors/jeong-heonjong(대표 지시 2026-11-26 문구 그대로 — content/pages/about__doctors__jeong-heonjong.md 와 같은 이력 표, 사진 없음 + 메타 kplant_physician).
 *    근거 확인 대상(C##)·병원 확인 대상([미확인])은 넣지 않는다 — 원장 경력·저서(C23)·민간 자격(C24)·주차 대수(C25)는 빠진다.
 * 운영 시드(Task 13 seed-pages)와 섞지 않는다 — 이 파일은 로컬 Playground 에만 있다.
 */

defined( 'ABSPATH' ) || exit;

if ( 'local' !== wp_get_environment_type() ) {
	return;
}

/**
 * 보류 — 병원 확인 전 초안(코디네이터 Ruling ②). 발달·언어 2쪽은 병원 의견(2026-11-19)으로 사이트에서 뺐다.
 * 정헌종 원장('about/doctors/jeong-heonjong')은 대표 지시(2026-11-26 "매주 일요일 / 정헌종 원장님 / 중앙대학교, 서울대학교 소아과 전공의 수료 도 넣어주세요")로
 * 보류에서 빼 게시한다 — 의료진 목록 카드에 나온다.
 */
const KPLANT_DEV_SEED_HOLD = array( 'adult/obesity' );

/**
 * @return array{created: list<string>, skipped: list<string>}
 */
function kplant_dev_seed( string $sitemap_path ): array {
	if ( 'local' !== wp_get_environment_type() ) {
		throw new RuntimeException( 'kplant_dev_seed: 로컬 전용' );
	}
	$raw  = is_file( $sitemap_path ) ? file_get_contents( $sitemap_path ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions
	$data = false === $raw ? null : json_decode( $raw, true );
	if ( ! is_array( $data ) || ! isset( $data['pages'] ) || ! is_array( $data['pages'] ) ) {
		throw new RuntimeException( "kplant_dev_seed: sitemap 을 읽지 못함 ($sitemap_path)" );
	}
	$admin = get_user_by( 'login', 'admin' );
	if ( ! $admin ) {
		throw new RuntimeException( 'kplant_dev_seed: admin 계정 없음' );
	}
	wp_set_current_user( $admin->ID );

	$pages = $data['pages'];
	usort( $pages, static fn( array $a, array $b ): int => substr_count( $a['path'], '/' ) <=> substr_count( $b['path'], '/' ) );
	$ids    = array();
	$result = array(
		'created' => array(),
		'skipped' => array(),
	);
	foreach ( $pages as $p ) {
		$path = trim( (string) $p['path'], '/' );
		$ids[ $path ] = kplant_dev_seed_page(
			$path,
			(string) $p['title'],
			null === $p['parent'] ? 0 : (int) ( $ids[ trim( (string) $p['parent'], '/' ) ] ?? 0 ),
			in_array( $path, KPLANT_DEV_SEED_HOLD, true ) ? 'draft' : 'publish',
			(int) $p['menu_order'],
			'hub' === $p['kind'] ? 'page-hub' : '',
			kplant_dev_seed_content( $path, (string) $p['kind'] ),
			$result
		);
	}
	// /consult/ = 상담·예약 안내(수정 1차 — 템플릿 page-consult 가 바로가기·전화·안내를 그린다, 본문 비움). 비밀 상담 KBoard 게시판은 만들어 두기만 하고
	// (consult.spec 이 시험 전용 페이지에 건다) /consult/ 에 연결하지 않는다 — 대표 결정 2026-11-19, runbook §3-6 "만들지 않음".
	kplant_dev_seed_consult_board( $result );
	kplant_dev_seed_page( 'consult', '상담·예약 안내', 0, 'publish', 0, '', '', $result );
	kplant_dev_seed_notice( $result );
	kplant_dev_seed_i18n( dirname( $sitemap_path ) . '/i18n', $result );
	// 워드프레스 설치 기본 예시 페이지(최상위 게시 → 바닥글 링크에 "Sample Page"가 나온다)는 로컬 예시에서 지운다.
	$sample = get_page_by_path( 'sample-page', OBJECT, 'page' );
	if ( $sample instanceof WP_Post && ! in_array( 'sample-page', array_column( $data['pages'], 'path' ), true ) ) {
		wp_delete_post( $sample->ID, true );
		$result['created'][] = '(sample-page 삭제)';
	}
	return $result;
}

/** 외국어 쪽 원천 표를 가진 한국어 쪽(로컬 시드가 원고 표를 옮긴다 — kplant_dev_seed_md_tables). */
const KPLANT_DEV_SEED_TABLE_PAGES = array( 'guide/fees', 'guide/certificates', 'checkup/vaccination-schedule', 'checkup/infant-checkup' );

/**
 * 원고(content/pages/{경로 __}.md)의 마크다운 표 → core/table 블록(seed-pages render.ts 의 table() 과 같은 모양: figure.wp-block-table.kplant-table > thead·tbody).
 * 표 앞 한 줄 글(있으면)을 문단으로. 로컬 전용 — 외국어 쪽 kplant/source-table 시안·시험용.
 */
function kplant_dev_seed_md_tables( string $path ): string {
	$file = '/wordpress/wp-content/kplant-content/pages/' . str_replace( '/', '__', $path ) . '.md';
	$raw  = is_file( $file ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions
	$body = (string) preg_replace( '/^---
.*?
---
/s', '', $raw );
	$out  = array();
	$rows = array();
	$flush = static function () use ( &$rows, &$out ): void {
		if ( count( $rows ) < 2 ) {
			$rows = array();
			return;
		}
		$cells = static fn( string $l ): array => array_map( 'trim', explode( '|', trim( trim( $l ), '|' ) ) );
		$head  = $cells( $rows[0] );
		$html  = '<!-- wp:table {"hasFixedLayout":false,"className":"kplant-table"} -->' . "
" . '<figure class="wp-block-table kplant-table"><table><thead><tr>';
		$html .= implode( '', array_map( static fn( string $c ): string => '<th>' . esc_html( $c ) . '</th>', $head ) ) . '</tr></thead><tbody>';
		foreach ( array_slice( $rows, 2 ) as $line ) {
			$html .= '<tr>' . implode( '', array_map( static fn( string $c ): string => '<td>' . esc_html( $c ) . '</td>', $cells( $line ) ) ) . '</tr>';
		}
		$out[] = $html . '</tbody></table></figure>' . "
" . '<!-- /wp:table -->';
		$rows  = array();
	};
	foreach ( explode( "
", $body ) as $line ) {
		if ( str_starts_with( trim( $line ), '|' ) ) {
			$rows[] = $line;
			continue;
		}
		$flush();
	}
	$flush();
	return array() === $out ? '' : implode( "

", $out );
}

/**
 * 외국어 쪽(대표 결정 2026-11-26 — 영어·베트남어·중국어 × 10쪽) — 목록 content/i18n/pages.json, 원고 content/i18n/{lang}/{file}.html({{THEME}} = 테마 주소).
 * 언어 홈 /{lang}/ 아래 9쪽. Rank Math 제목·설명은 pages.json 의 seo(사이트 이름이 한국어라 기본 형식이면 섞인다). 운영은 setup-site 가 같은 목록으로 만든다.
 */
function kplant_dev_seed_i18n( string $dir, array &$result ): void {
	$manifest = json_decode( (string) file_get_contents( "$dir/pages.json" ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	if ( ! is_array( $manifest ) || ! isset( $manifest['langs'], $manifest['pages'] ) ) {
		throw new RuntimeException( "kplant_dev_seed_i18n: $dir/pages.json 을 읽지 못함" );
	}
	$theme = untrailingslashit( get_theme_file_uri() );
	foreach ( $manifest['langs'] as $lang ) {
		$root = 0;
		foreach ( $manifest['pages'] as $page ) {
			$slug = (string) $page['slug'];
			$path = '' === $slug ? $lang : "$lang/$slug";
			$file = "$dir/$lang/{$page['file']}.html";
			$raw  = is_file( $file ) ? file_get_contents( $file ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions
			if ( false === $raw ) {
				throw new RuntimeException( "kplant_dev_seed_i18n: $file 없음" );
			}
			$before = count( $result['created'] );
			$id     = kplant_dev_seed_page( $path, (string) $manifest['titles'][ $lang ][ $slug ], '' === $slug ? 0 : $root, 'publish', (int) $page['menu_order'], '', str_replace( '{{THEME}}', $theme, $raw ), $result );
			if ( '' === $slug ) {
				$root = $id;
			}
			if ( count( $result['created'] ) > $before ) {
				[ $seo_title, $seo_description ] = $manifest['seo'][ $lang ][ $slug ];
				update_post_meta( $id, 'rank_math_title', $seo_title );
				update_post_meta( $id, 'rank_math_description', $seo_description );
			}
		}
	}
}

/**
 * 비밀글 상담 KBoard 게시판(Task 11) — 이름으로 찾아 있으면 그 번호. 관리 화면 "새 게시판"과 같은 열(KBAdminController::update).
 * 설정: 스킨 default · 목록 10개 · 댓글 켬(직원·원장 답변 = KBoard 댓글) · 편집기 없음(글 상자) · 읽기·쓰기 = 누구나(비밀글은 비밀번호로만 —
 * kplant-core Consult\Policy 가 비밀글을 강제) · 분류 없음. 비밀글 강제·동의·잠금·목록 가림·자동 삭제는 게시판 설정이 아니라 kplant-core 가 한다.
 */
function kplant_dev_seed_consult_board( array &$result ): int {
	global $wpdb;
	if ( ! class_exists( 'KBoard' ) ) {
		throw new RuntimeException( 'kplant_dev_seed: KBoard 가 켜져 있지 않음' );
	}
	$name  = '상담·예약 문의';
	$table = $wpdb->prefix . 'kboard_board_setting';
	$found = (int) $wpdb->get_var( $wpdb->prepare( "SELECT `uid` FROM `{$table}` WHERE `board_name` = %s", $name ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	if ( $found > 0 ) {
		$result['skipped'][] = 'consult-board';
		kplant_dev_seed_consult_board_meta( $found );
		return $found;
	}
	$ok = $wpdb->insert(
		$table,
		array(
			'board_name'       => $name,
			'skin'             => 'default',
			'page_rpp'         => 10,
			'use_comment'      => 'yes',
			'use_editor'       => '',
			'permission_read'  => 'all',
			'permission_write' => 'all',
			'admin_user'       => '',
			'use_category'     => '',
			'category1_list'   => '',
			'category2_list'   => '',
			'category3_list'   => '',
			'category4_list'   => '',
			'category5_list'   => '',
			'created'          => wp_date( 'YmdHis' ),
		),
		array( '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
	);
	if ( ! $ok ) {
		throw new RuntimeException( 'kplant_dev_seed: 상담 게시판 만들기 실패 — ' . $wpdb->last_error );
	}
	$result['created'][] = 'consult-board';
	$id = (int) $wpdb->insert_id;
	kplant_dev_seed_consult_board_meta( $id );
	return $id;
}

/** 게시판 메타 — 댓글 스킨 default(관리 화면 기본값. 비어 있으면 KBoard 댓글 목록·양식이 그려지지 않는다 — 실측). 이미 있으면 그대로. */
function kplant_dev_seed_consult_board_meta( int $board_id ): void {
	global $wpdb;
	$meta = $wpdb->prefix . 'kboard_board_meta';
	$has  = $wpdb->get_var( $wpdb->prepare( "SELECT `value` FROM `{$meta}` WHERE `board_id` = %d AND `key` = 'comment_skin'", $board_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	if ( null === $has || '' === $has ) {
		$wpdb->replace( $meta, array( 'board_id' => $board_id, 'key' => 'comment_skin', 'value' => 'default' ), array( '%d', '%s', '%s' ) );
	}
}

/** 페이지 하나(경로로 찾아 있으면 건너뜀). */
function kplant_dev_seed_page( string $path, string $title, int $parent, string $status, int $menu_order, string $template, string $content, array &$result ): int {
	$found = get_page_by_path( $path, OBJECT, 'page' );
	if ( $found instanceof WP_Post ) {
		$result['skipped'][] = $path;
		return (int) $found->ID;
	}
	$slug = basename( $path );
	// wp_insert_post 는 받은 값을 wp_unslash 한다 → 블록 속성 JSON 의 < 같은 역슬래시가 지워지지 않게 wp_slash.
	$id   = wp_insert_post(
		wp_slash(
			array(
				'post_type'     => 'page',
				'post_status'   => $status,
				'post_title'    => $title,
				'post_name'     => $slug,
				'post_parent'   => $parent,
				'menu_order'    => $menu_order,
				'post_content'  => $content,
				'page_template' => $template,
			)
		),
		true
	);
	if ( is_wp_error( $id ) ) {
		throw new RuntimeException( "kplant_dev_seed: $path — " . $id->get_error_message() );
	}
	foreach ( kplant_dev_seed_task8_meta( $path ) as $key => $value ) {
		update_post_meta( (int) $id, $key, $value );
	}
	$result['created'][] = $path;
	return (int) $id;
}

function kplant_dev_seed_paragraphs( array $lines ): string {
	return implode(
		"\n\n",
		array_map( static fn( string $l ): string => "<!-- wp:paragraph -->\n<p>" . esc_html( $l ) . "</p>\n<!-- /wp:paragraph -->", $lines )
	);
}

/** 페이지 글 — 원문이 확인된 몇 쪽만 채우고 나머지는 자리 표시. */
function kplant_dev_seed_content( string $path, string $kind ): string {
	if ( 'growth/precocious-puberty-test' === $path && function_exists( 'kplant_t2_markup' ) ) {
		return kplant_t2_markup( kplant_dev_seed_t2() );
	}
	$task8 = kplant_dev_seed_task8_content( $path );
	if ( '' !== $task8 ) {
		return $task8;
	}
	if ( 'hub' === $kind ) {
		if ( class_exists( 'Kplant_Theme_Blocks' ) && '' !== ( Kplant_Theme_Blocks::CLINIC_LINES[ $path ] ?? '' ) ) {
			return kplant_dev_seed_paragraphs( array( Kplant_Theme_Blocks::CLINIC_LINES[ $path ] ) );
		}
		return '';
	}
	if ( 'guide/hours' === $path ) {
		return "<!-- wp:kplant/today-bar /-->\n\n<!-- wp:kplant/hours-table /-->\n\n"
			. "<!-- wp:heading {\"anchor\":\"map\"} -->\n<h2 class=\"wp-block-heading\" id=\"map\">오시는 길</h2>\n<!-- /wp:heading -->\n\n<!-- wp:kplant/location /-->";
	}
	if ( 'about/tour' === $path ) {
		$out = '';
		foreach ( array(
			'tour-03-reception-front.webp'          => '정면에서 본 접수 데스크와 병원 간판',
			'tour-01-reception.webp'                => '삼성아이웰소아청소년과 접수 데스크와 기초검사실 입구',
			'tour-02-reception-corridor.webp'       => '접수 데스크와 진료실 복도',
			'tour-09-waiting-crop.webp'             => '넓은 대기실과 접수 데스크, 기초검사실',
			'tour-04-waiting-crop.webp'             => '대기실 소파와 접수 데스크',
			'tour-05-waiting-crop.webp'             => '대기실과 접수 데스크',
			'tour-12-waiting-respiratory-crop.webp' => '대기실과 호흡기 치료실',
			'tour-14-consult-space.webp'            => '진료 상담 공간',
			'tour-15-respiratory-room.webp'         => '호흡기 치료실',
			'tour-16-treatment-room.webp'           => '처치·주사실 침상',
			'tour-17-exam-corridor.webp'            => '진료실 복도',
			'tour-18-director-office.webp'          => '원장 진료실',
			'tour-19-basic-exam-room.webp'          => '기초검사실',
			'tour-20-respiratory-room.webp'         => '호흡기 치료실 좌석',
		) as $file => $alt ) {
			$out .= "<!-- wp:image {\"sizeSlug\":\"full\",\"linkDestination\":\"none\"} -->\n<figure class=\"wp-block-image size-full\"><img src=\"" . esc_url( get_theme_file_uri( 'assets/img/' . $file ) ) . '" alt="' . esc_attr( $alt ) . "\"/></figure>\n<!-- /wp:image -->\n\n";
		}
		return $out;
	}
	// 외국어 쪽 원천 표(2026-11-26): 외국어 쪽 kplant/source-table 이 읽는 한국어 쪽 4개는 원고(content/pages/*.md)의 표를 그대로 옮긴다(로컬 시안 — 운영은 seed-pages 가 같은 모양의 표를 만든다).
	if ( in_array( $path, KPLANT_DEV_SEED_TABLE_PAGES, true ) ) {
		return kplant_dev_seed_md_tables( $path );
	}
	return kplant_dev_seed_paragraphs( array( '[원고 준비 중 — 로컬 시안용 자리 표시. 의학 원고는 2단계(병원 자료·공신력 출처 3곳 교차검증) 범위입니다.]' ) );
}

/**
 * T2 시험 페이지 글 — 병원 자료 docx 원문(copy-sources.md §3 인용 위치). 원문에 없는 칸·병원 확인 전 값(검사별 방법·비용, 비급여 금액 기준일, 준비물)은
 * 공개 시험 콘텐츠에 넣지 않는다 — 칸은 비우고 행은 뺀다(Task 8 수정 1 F5 — 코디네이터 결정: "병원 확인 중" 같은 새 문장 없이 생략). 그 기록([미확인])은
 * 원천표 docs/design/copy-sources.md 에 그대로 남는다.
 */
function kplant_dev_seed_t2(): array {
	return array(
		'title'     => '성조숙증이 있는지 병원에서는 어떤 검사를 하나요?',
		'answer'    => array(
			'골연령(손 엑스레이), 성호르몬(LH, FSH), GnRH 자극검사 등을 시행합니다.',
			'검사시간은 2시간 정도 소요됩니다.',
			'검사 전 8시간 금식하고 오셔야 합니다.',
		),
		'headings'  => array(
			'principle' => '성조숙증과 골연령',
			'process'   => '검사 진행 순서',
			'compare'   => '골연령 검사와 호르몬 자극검사',
			'info'      => '검사 정보',
		),
		'principle' => array(
			'사춘기의 시작을 알리는 2차 성장에 여아는 8세 미만, 남아는 9세 미만에 나타나는 현상을 말합니다.',
			'2차성장의 예 : (여아) 유방발달, 초경 / (남아) 고환발달 등',
			'골연령은 외손 손목의 수골을 중심으로 보게 되며, 신생아기에는 없던 수골들이 하나 둘 생성되고 그 크기가 커지면서 골화과정을 거치게 됩니다. 아이의 나이가 몇살이냐보다 이 수골에 의한 골연령이 아이의 생리적 신체연령에 해당하게 되기에 성조숙증등의 진단 기준이 됩니다.',
		),
		'process'   => array(
			'검사 전 8시간 금식하고 오셔야 합니다.',
			'골연령판독 검사 / 호르몬 검사 (LH/RH 호르몬 자극검사)',
			'검사시간은 2시간 정도 소요됩니다.',
		),
		// 수정 1 R06: 원문(docx L572~575)은 시간·금식을 "골연령판독 검사 / 호르몬 검사" 묶음 아래에 말한다 → 특정 검사 열에 확정하지 않고 표 아래
		// 공통 안내 한 줄로. 10~40만원은 비급여 표의 원문 항목명("성조숙증", docx L444) 그대로 — 검사별 금액·시간 분리는 병원 확인 대상.
		'compare'   => array(
			'caption' => '병원 자료 원문 기준',
			'head'    => array( '항목', '골연령(성장판) 검사', '호르몬 자극검사' ),
			'rows'    => array(
				array( '무엇을 보나', '손목 수골로 본 골연령', '성호르몬(LH, FSH), GnRH 자극검사' ),
				array( '방법', '보통 왼쪽 손과 손목 X-ray를 촬영', '' ),
				array( '비용(비급여)', '성장검사 + 판독료 70,000원', '' ),
			),
			'notes'   => array(
				'골연령판독·호르몬 검사 공통 안내(원문): 검사시간은 2시간 정도 소요됩니다. 검사 전 8시간 금식하고 오셔야 합니다.',
				'비급여 항목 "성조숙증"(원문 표기): 진료후 검사항목에 따라 차이가 생김(10~40만원)',
			),
		),
		'audience'  => array(
			'intro'  => '소아청소년과 전문의의 진료가 필요한 경우',
			'groups' => array(
				'여아' => array( '유방발육', '살이 쪘다', '키가 너무 크다', '성장속도가 너무 빠르다', '여드름', '음모', '액모' ),
				'남아' => array( '성장속도가 너무 빠르다', '여드름', '변성기', '음모', '액모' ),
			),
		),
		'info'      => array(
			array( '소요시간', '2시간 정도' ),
			array( '금식', '검사 전 8시간' ),
			array( '비용 방식', '비급여 항목 "성조숙증"(원문 표기): 진료후 검사항목에 따라 차이가 생김(10~40만원)' ),
		),
		'faq'       => array(
			array( '딸아이가 7~8세에 가슴 멍울이 잡히는데 괜찮은가요?', '8세 이전에 유방 발달이 시작되면 성조숙증을 의심할 수 있습니다. 반드시 전문의 상담이 필요합니다.' ),
			array( '아들이 9세인데 고환이 커지고 음모가 보여요. 정상인가요?', '9세 이전의 성적 2차성징(고환 확대, 음모 발현)은 성조숙증의 징후입니다.' ),
			array( '아이의 유방이 커졌다고 생각했는데 며칠 후 작아졌어요. 정상인가요?', '가슴발달과정을 보면 초기에는 딱딱하고 작게 몽우리가 잡히다 소실되어지는 듯이 보이다 봉긋하게 본격적으로 올라오게 됩니다. 이는 가슴발달의 한 과정이기에 이른 연령하에 이러한 소견을 보인다면 성장판검사를 통해 골연령체크를 권해드립니다.' ),
			array( '성조숙증이 있으면 성인이 되었을 때 키가 작아지나요?', '네, 조기 성장 후 다른 또래들의 급성장기에 성장판이 일찍 닫혀 최종 키가 작아질 수 있습니다.' ),
		),
	);
}

/** 공지 1건 — 병원 공지 #37 원문(2025-12-12). 이미 있으면 건너뜀. */
function kplant_dev_seed_notice( array &$result ): void {
	$title = '2026년 1월 19일부터 진료시간이 변경됩니다.';
	$cat   = get_term_by( 'slug', 'notices', 'category' );
	if ( ! $cat ) {
		throw new RuntimeException( 'kplant_dev_seed: 공지 카테고리(notices) 없음' );
	}
	$existing = get_posts(
		array(
			'post_type'      => 'post',
			'post_status'    => 'any',
			'title'          => $title,
			'posts_per_page' => 1,
			'fields'         => 'ids',
		)
	);
	if ( array() !== $existing ) {
		$result['skipped'][] = 'notice#37';
		return;
	}
	$id = wp_insert_post(
		array(
			'post_type'     => 'post',
			'post_status'   => 'publish',
			'post_title'    => $title,
			'post_name'     => 'hours-change-2026-01-19',
			'post_date'     => '2025-12-12 09:00:00',
			'post_category' => array( (int) $cat->term_id ),
			'post_content'  => kplant_dev_seed_paragraphs(
				array(
					'삼성아이웰 소아 청소년과 – 진료시간 변경 안내',
					'26년 1월 19일 부터 변경 됩니다',
					'변경 전: 화~금 09:00~19:00 / 토/일/공휴일 09:00~15:00',
					'변경 후: 화~금 09:00~18:00 / 토/일/공휴일 09:00~13:00',
					'휴진 매주 월요일, 매달 마지막주 일요일',
					'점심시간 평일 1-2시 / 토/일/공휴일 점심시간 없이 진료',
				)
			),
		),
		true
	);
	if ( is_wp_error( $id ) ) {
		throw new RuntimeException( 'kplant_dev_seed: 공지 — ' . $id->get_error_message() );
	}
	$result['created'][] = 'notice#37';
}

// ── Task 8 시험 페이지(T3·T4·T5) — 병원 자료 docx 원문만(docx L### = t7-prep/tools/out/kplant_docx.txt 줄). 질문형 제목(H1·하위 질문 H2)은 원문 문장을
// 묻는 말로 바꾼 구조 글자이고, 답·표·목록 글자는 원문 그대로(띄어쓰기만 정리). 근거 확인 대상·병원 확인 대상 표시는 넣지 않는다(tests/unit/templates-copy.test.ts).

/** 병원 자료 수집 일시(docx L5 "수집 일시 : 2026년 10월 22일") — 원문을 옮긴 T3·T4 시험 페이지의 기준일. */
const KPLANT_DEV_SEED_SOURCE_DATE = '2026-10-22';

/** 경로 → 본문(Task 8 시험 페이지가 아니면 ''). */
function kplant_dev_seed_task8_content( string $path ): string {
	if ( ! function_exists( 'kplant_t3_markup' ) || ! class_exists( 'Kplant_Theme_Blocks' ) ) {
		return '';
	}
	switch ( $path ) {
		case 'checkup/vaccination-precautions':
			return kplant_t3_markup( kplant_dev_seed_t3() );
		case 'guide/tests':
			return kplant_t4_markup( kplant_dev_seed_t4() );
		case 'about':
			$c = Kplant_Theme_Blocks::clinic();
			return kplant_t5_clinic_markup(
				array(
					'title' => $c['name'],
					'facts' => array(
						array( '상호', $c['name'] ),
						array( '대표원장', (string) ( $c['representative'] ?? '' ) ),
						array( '진료과목', Kplant_Theme_Blocks::SPECIALTY ),
						array( '전화', $c['telephone'] ),
						array( '주소', $c['addressText'] ),
						array( '주차', Kplant_Theme_Blocks::PARKING ),
					),
					// 병원 슬로건(docx L24 · 공지 #31 docx L1074 "개원 때 우리 구성원들 가슴에 새기었던 위 캐치프레이즈").
					'intro' => array( '부모의 마음으로 미래의 건강과 꿈을 키웁니다', '아이 마음까지 살피는 소아과' ),
				)
			);
		case 'about/doctors':
			return kplant_t5_team_markup(
				array(
					'title' => '의료진 소개',
					'intro' => array(
						// content/pages/about__doctors.md 와 같은 글(대표 지시 2026-11-26 — 정헌종 원장 매주 일요일 진료·마지막주 일요일 휴진).
						'삼성아이웰소아청소년과는 고시환 대표원장(소아청소년과 전문의)과 정헌종 원장이 아이와 온 가족을 진료합니다. 매주 일요일은 정헌종 원장이 진료하고, 매월 마지막주 일요일은 휴진합니다.',
						'"부모의 마음으로 미래의 건강과 꿈을 키웁니다"를 마음에 두고, 아이의 몸과 마음을 함께 살핍니다.',
					),
				)
			);
		case 'about/doctors/go-sihwan':
			return kplant_t5_doctor_markup(
				array(
					'title'      => '고시환 대표원장', // docx L199
					'photo'      => array(
						'src' => get_theme_file_uri( 'assets/img/doctor-01-director.webp' ),
						'alt' => '고시환 대표원장',
					),
					// 확인된 자격 2줄만(docx L15·L203·L216). 나머지 경력·저서(C23)·민간 자격(C24)은 근거 확인 뒤.
					'career'     => array(
						array( '전문의', '소아청소년과 전문의' ),
						array( '학력', '순천향대학교 의학과 박사' ),
					),
					// 병원 슬로건(docx L24) — 원장 개인 문장은 병원에 받는다.
					'philosophy' => array( '부모의 마음으로 미래의 건강과 꿈을 키웁니다', '아이 마음까지 살피는 소아과' ),
				)
			);
		case 'about/doctors/jeong-heonjong':
			// 대표 지시(2026-11-26) 문구 그대로 — content/pages/about__doctors__jeong-heonjong.md 와 같은 이력 표. 사진·진료 철학은 자료가 없어 넣지 않는다.
			return kplant_t5_doctor_markup(
				array(
					'title'      => '정헌종 원장',
					'career'     => array(
						array( '직함', '원장' ),
						array( '진료', '매주 일요일 진료(매월 마지막주 일요일 휴진)' ),
						array( '경력', '중앙대학교, 서울대학교 소아과 전공의 수료' ),
					),
					'philosophy' => array(),
				)
			);
	}
	return '';
}

/** 경로 → 페이지 메타(만들 때 한 번). */
function kplant_dev_seed_task8_meta( string $path ): array {
	switch ( $path ) {
		case 'checkup/vaccination-precautions':
		case 'guide/tests':
			return array( 'kplant_data_asof' => KPLANT_DEV_SEED_SOURCE_DATE );
		case 'about/doctors/go-sihwan':
			return array(
				'kplant_physician' => array(
					'name'             => '고시환',
					'jobTitle'         => '대표원장',
					'medicalSpecialty' => 'Pediatric',
					'alumniOf'         => array( '순천향대학교' ),
					// sameAs 없음 — 확인된 외부 프로필이 없다(코디네이터 결정 2026-11-15: 옛 병원 사이트 주소는 Task 10 에서 이 페이지로 301 되므로 자기 자신을
					// 가리킨다). 원장 외부 프로필(학회·대학·저서 등 공식 주소)은 병원 확인 대상 — 받으면 편집기 "의학 정보"의 의료진 정보에 넣는다.
				),
			);
		case 'about/doctors/jeong-heonjong':
			return array(
				// 화면 이력 표와 같은 값만(대표 지시 2026-11-26): 이름·직함. 진료과(medicalSpecialty)는 전문의 자격이 확인되지 않아 넣지 않는다
				// (Physician medicalSpecialty 가 전문의로 읽힐 수 있음 — agy Neon P2 2026-11-26. 병원은 worksFor 의 MedicalClinic 이 이미 소아과).
				// 학력(alumniOf)은 전공의 수료가 졸업 학교가 아니라 넣지 않고, 외부 프로필(sameAs)도 없다.
				'kplant_physician' => array(
					'name'     => '정헌종',
					'jobTitle' => '원장',
				),
			);
	}
	return array();
}

/** T3 — 예방접종 후 주의사항(docx L414~423) + 발열 Q&A(docx L1235~1237·L1821~1824). */
function kplant_dev_seed_t3(): array {
	return array(
		'title'     => '예방접종 후에는 무엇을 주의해야 하나요?',
		'answer'    => '접종 후 20~30분간 병원에 머물며 아이의 상태를 관찰합니다.', // docx L417
		'basis'     => array(
			'caption' => '병원 자료(예방접종 전후 주의사항 · 발열 Q&A) 원문 기준',
			'head'    => array( '기준', '수치', '근거' ),
			'rows'    => array(
				array( '접종 후 병원에서 관찰', '20~30분', '예방접종 후 주의사항' ), // docx L417
				array( '흔한 반응(미열·보챔·접종 부위 통증)', '접종 후 24~48시간 이내', '발열 Q&A' ), // docx L1822~1823
				array( '진료를 받는 것이 좋은 열', '39℃ 이상, 또는 48시간 이상 지속', '발열 Q&A' ), // docx L1824
			),
		),
		'questions' => array(
			array( '접종 당일에는 무엇을 피해야 하나요?', array( '접종 당일에는 외출, 목욕, 무리한 운동을 피하는 것이 좋습니다.', '접종부위는 청결하게 해야 합니다.' ) ), // docx L415~416
			array(
				'접종 부위가 부으면 어떻게 하나요?',
				array(
					'접종부위에 심하지 않은 부종은 있을 수 있습니다. 걱정하지 않으셔도 됩니다.', // docx L419~420
					'접종부위가 많이 붓거나 아프다고 할 때 냉찜질을 하시고 그래도 심하게 붓고 힘들어할 때 의사와 상의하십시오.', // docx L421~422
					'접종 부위에 발적, 통증, 부종이 생기면 찬 물수건을 대 줍니다.', // docx L423
				),
			),
			array(
				'예방접종 후에 열이 나는데 괜찮은가요?',
				array(
					'예방접종 후 24~48시간 이내에 미열이나 보챔, 접종 부위 통증 등이 나타나는 것은 흔한 반응입니다. 대부분 자연스럽게 호전됩니다.', // docx L1822~1823
					'열이 39℃ 이상으로 높거나, 48시간 이상 지속되거나, 아이가 심하게 처지면 다른 원인이 있을 수 있으니 진료를 받는 것이 좋습니다.', // docx L1824
				),
			),
		),
		'urgent'    => array(
			'intro' => '',
			'items' => array(
				'접종 후 열이 나거나 경련이 있으면 바로 의사에게 보여야 합니다.', // docx L418
				'39℃ 이상의 고열, 심한 보챔과 처짐, 경련, 호흡 곤란 등 심각한 반응이 나타나면 즉시 응급 진료를 받아야 합니다.', // docx L1236~1237
			),
		),
	);
}

/** T4 — 검사항목 중 자체 당일 검사(docx L305~346·L353). 수탁 검사(C13·C14 근거 확인 대상 포함)와 영상 판독 문구(C12)는 넣지 않는다. */
function kplant_dev_seed_t4(): array {
	$same_day = '자체 당일 검사';
	$rows     = array();
	foreach ( array( '혈구 검사 (CBC)', '빈혈검사 (Hemoglobin)', '동맥혈/정맥혈 가스 분석 검사', '비타민D 수치 검사', '전해질 (Na, K, Cl)검사', '염증 수치 (CRP) 검사', '젖산 수치 (Lactate)', '당화혈색소 당뇨 검사 (HbA1c)', '혈당 검사 (Glucose)', '칼슘 수치 (Ca2+)' ) as $item ) {
		$rows[] = array( '혈액 검사', $item, $same_day );
	}
	foreach ( array( '독감 인플루엔자 (Influenza A, B)', '코로나-19 (COVID-19)', '아데노바이러스 (Adenovirus)', '마이코플라즈마 (Mycoplasma)', '호흡기세포융합바이러스 (RSV)' ) as $item ) {
		$rows[] = array( '호흡기 검체 검사', $item, $same_day );
	}
	$rows[] = array( '기타 검사', '기본 소변 검사', $same_day );
	return array(
		'table'   => array(
			'caption' => '병원 자료(검사항목) 원문 기준 — 원내에서 당일 하는 검사',
			'head'    => array( '구분', '검사 항목', '검사 방식' ),
			'rows'    => $rows,
		),
		'notes'   => array(),
		'contact' => '진료문의 ' . Kplant_Theme_Blocks::clinic()['telephone'], // docx L193
	);
}

/**
 * Rank Math 설정 병합(Task 9, 로컬 전용) — dev/rank-math-settings.json(블루프린트가 /wordpress/wp-content 로 복사)의 키만 기존 값 위에 덮는다.
 * modules.on/off = 켤·끌 모듈, general·titles·sitemap = 바꿀 키만. Rank Math '설정 가져오기'는 묶음을 통째로 바꿔 쓰므로 쓰지 않는다.
 *
 * @return array{modules: list<string>, changed: list<string>}
 */
function kplant_dev_rank_math_settings( string $path ): array {
	if ( 'local' !== wp_get_environment_type() ) {
		throw new RuntimeException( 'kplant_dev_rank_math_settings: 로컬 전용' );
	}
	$raw  = is_file( $path ) ? file_get_contents( $path ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions
	$data = false === $raw ? null : json_decode( $raw, true );
	if ( ! is_array( $data ) || ! isset( $data['modules']['on'], $data['modules']['off'] ) ) {
		throw new RuntimeException( "kplant_dev_rank_math_settings: 설정 파일을 읽지 못함 ($path)" );
	}
	$modules = array_values( array_diff( (array) get_option( 'rank_math_modules', array() ), (array) $data['modules']['off'] ) );
	$modules = array_values( array_unique( array_merge( $modules, (array) $data['modules']['on'] ) ) );
	update_option( 'rank_math_modules', $modules );
	$changed = array();
	foreach ( array( 'general', 'titles', 'sitemap' ) as $group ) {
		if ( empty( $data[ $group ] ) || ! is_array( $data[ $group ] ) ) {
			continue;
		}
		$option = 'rank-math-options-' . $group;
		update_option( $option, array_merge( (array) get_option( $option, array() ), $data[ $group ] ) );
		foreach ( array_keys( $data[ $group ] ) as $key ) {
			$changed[] = "$group.$key";
		}
	}
	return array(
		'modules' => $modules,
		'changed' => $changed,
	);
}

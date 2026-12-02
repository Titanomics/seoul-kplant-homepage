<?php
/**
 * Plugin Name: kplant 홈 예시 시드(로컬 전용)
 * Description: `pnpm dev` 하나로 홈·메뉴·예시 페이지가 보이게 하는 로컬 시드. 배포 대상(wp-content/) 아님 — dev/ 만 Playground 에 마운트된다.
 *
 * dev/blueprint.json 마지막 단계(runPHP)가 kplant_dev_seed() 를 한 번 부른다(새 Playground 마다 1회).
 * 원천: content/sitemap.json(Playground 에 /wordpress/wp-content/kplant-content 로 마운트 — dev/start.ts).
 *
 * 만드는 것(관리자 계정으로, 이미 있으면 건너뜀):
 *  - sitemap.json 의 페이지: phase 1 은 게시, phase 2(지역 안내·FAQ·용어 사전)는 초안. 허브 9개는 템플릿 page-hub.
 *  - 사실만으로 되는 쪽은 실제 값으로: 병원 소개·의료진 3명·장비·둘러보기·진료시간·오시는 길·비급여 진료비.
 *    출처 = 기존 홈페이지 https://seoulkplant.kr/ (2026-12-02 실측 — analysis/kplant/content/site-survey.md) · 병원 원고 · 대표 답 2026-12-02.
 *  - 원고(content/pages/*.md)가 있는 쪽은 그 원고를 그린 결과(content/rendered.json — `pnpm manuscripts`)로 채운다: 진료 상세 24 · 가이드 2 · 사실 쪽 9.
 *    로컬 시안이라 원장 승인 없이 게시 상태로 넣는다(운영에서는 초안 → 원장 승인).
 *  - /consult/(상담·예약 안내 — 템플릿 page-consult) · 공지 1건.
 * 운영 시드(seed-pages)와 섞지 않는다 — 이 파일은 로컬 Playground 에만 있다.
 */

defined( 'ABSPATH' ) || exit;

if ( 'local' !== wp_get_environment_type() ) {
	return;
}

/** 기존 홈페이지 실측일 — 사실 쪽의 기준일. */
const KPLANT_DEV_SEED_SOURCE_DATE = '2026-12-02';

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
			2 === (int) ( $p['phase'] ?? 1 ) ? 'draft' : 'publish',
			(int) $p['menu_order'],
			'hub' === $p['kind'] ? 'page-hub' : '',
			kplant_dev_seed_content( $path, (string) $p['kind'] ),
			$result
		);
	}
	kplant_dev_seed_page( 'consult', '상담·예약 안내', 0, 'publish', 0, '', '', $result );
	kplant_dev_seed_notice( $result );
	// 상담 바로가기 초기값(기존 홈페이지 단추와 같은 주소 — 로컬 예시).
	if ( class_exists( 'Kplant\Core\Consult\Links' ) && false === get_option( Kplant\Core\Consult\Links::OPTION, false ) ) {
		update_option(
			Kplant\Core\Consult\Links::OPTION,
			array(
				'naver_booking' => 'https://booking.naver.com/booking/13/bizes/1627519',
				'naver_talk'    => '',
				'kakao_channel' => 'https://pf.kakao.com/_qNyMX',
			),
			false
		);
	}
	$sample = get_page_by_path( 'sample-page', OBJECT, 'page' );
	if ( $sample instanceof WP_Post ) {
		wp_delete_post( $sample->ID, true );
		$result['created'][] = '(sample-page 삭제)';
	}
	return $result;
}

function kplant_dev_seed_page( string $path, string $title, int $parent, string $status, int $menu_order, string $template, string $content, array &$result ): int {
	$found = get_page_by_path( $path, OBJECT, 'page' );
	if ( $found instanceof WP_Post ) {
		$result['skipped'][] = $path;
		return (int) $found->ID;
	}
	$slug = basename( $path );
	// wp_insert_post 는 받은 값을 wp_unslash 한다 → 블록 속성 JSON 의 역슬래시가 지워지지 않게 wp_slash.
	$id = wp_insert_post(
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
	foreach ( kplant_dev_seed_meta( $path ) as $key => $value ) {
		update_post_meta( (int) $id, $key, $value );
	}
	$result['created'][] = $path;
	return (int) $id;
}

/** content/rendered.json(원고를 그린 결과 — tools/manuscripts/render-json.ts). 없으면 빈 배열. */
function kplant_dev_seed_rendered(): array {
	static $data = null;
	if ( null === $data ) {
		$file = WP_CONTENT_DIR . '/kplant-content/rendered.json';
		$raw  = is_file( $file ) ? file_get_contents( $file ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions
		$json = false === $raw ? null : json_decode( $raw, true );
		$data = is_array( $json ) ? $json : array();
	}
	return $data;
}

function kplant_dev_seed_paragraphs( array $lines ): string {
	return implode(
		"\n\n",
		array_map( static fn( string $l ): string => "<!-- wp:paragraph -->\n<p>" . esc_html( $l ) . "</p>\n<!-- /wp:paragraph -->", $lines )
	);
}

/** 의료진 3명(기존 홈페이지 의료진 소개 — 표기 그대로. 김한영 원장은 지금 진료하지 않아 뺀다: 대표 답 2026-12-02). */
function kplant_dev_seed_doctors(): array {
	return array(
		'kang-insik' => array(
			'name'      => '강인식',
			'jobTitle'  => '대표원장',
			'specialty' => '통합치의학과 전문의',
			'education' => '연세대학교 치과대학 영상치의학 박사 과정수료',
			'alumniOf'  => array( '연세대학교 치과대학' ),
			'photo'     => 'kang-insik.webp',
			'history'   => array(
				array( '학회', array( '대한구강악안면임플란트학회 정회원', '미국 임플란트학회 정회원', '대한영상치의학회 정회원', '대한치과보철학회 정회원' ) ),
				array( '자문', array( '오스템 임플란트 자문위원', '메가젠 임플란트 자문위원' ) ),
				array( '경력', array( '전) 강남고운미소치과 대표원장' ) ),
			),
		),
		'son-jihyun' => array(
			'name'      => '손지현',
			'jobTitle'  => '원장',
			'specialty' => '치과보존과 전문의',
			'education' => '서울대학교 치과대학 치과보존학 박사과정 수료',
			'alumniOf'  => array( '서울대학교 치과대학' ),
			'photo'     => 'son-jihyun.webp',
			'history'   => array(
				array( '경력', array( '서울대학교 치과병원 인턴', '서울대학교 치과병원 치과보존과 레지던트' ) ),
				array( '수상', array( '서울특별시 치과의사회 회장상 수상', '대한치과근관치료학회 Excellence award' ) ),
			),
		),
		'kim-hyerin' => array(
			'name'      => '김혜린',
			'jobTitle'  => '원장',
			'specialty' => '치과교정과 전문의',
			'education' => '경희대학교 치의학대학원 석사과정 졸업',
			'alumniOf'  => array( '경희대학교 치의학대학원' ),
			'photo'     => 'kim-hyerin.webp',
			'history'   => array(
				array( '경력', array( '강동경희대학교 치과병원 인턴', '강동경희대학교 치과병원 치과교정과 전공의 수료', '경희대학교 치과병원 바이오급속교정클리닉 명예 인스트럭터/자문의', '전) 서울바른치과교정과치과 부원장', '전) 서울숙면치과 교정원장' ) ),
				array( '학회', array( '대한치과교정학회 정회원', '미국치과교정학회(AAO) 국제회원, WFO 회원', '턱관절장애 교육 연구회 수료' ) ),
				array( '수상·인증', array( '2022 대한치과교정학회 포스터 최우수상', '대한치과교정학회 인증의', '인비절라인(invisalign) 인증의' ) ),
			),
		),
	);
}

/** 장비 8종 — 이름·용도만(기존 홈페이지 장비소개의 사실 부분. 효능·비교 문구는 옮기지 않는다 — 설계서 §6A). */
function kplant_dev_seed_equipment(): array {
	return array(
		array( '저선량 3D CT', '턱뼈와 치아를 3차원 영상으로 촬영하는 진단 장비', 'ct-3d.png' ),
		array( '구강스캐너', '입안을 3차원으로 스캔해 본을 뜨는 장비', 'intraoral-scanner.png' ),
		array( 'UV 임플란트 액티베이터', '식립 전 임플란트 표면에 자외선을 쬐는 장비', 'uv-implant-activator.png' ),
		array( '3D 프린터', 'CT·구강스캔 자료로 임플란트 가이드와 기공물을 원내에서 만드는 장비', '3d-printer.png' ),
		array( '전동 마취 주입기', '마취액을 넣는 속도와 압력을 기계가 조절하는 장비', 'anesthesia-injector.png' ),
		array( '핸드피스 전용 소독기', '핸드피스 안팎을 134℃ 고온 스팀으로 소독하는 장비', 'handpiece-sterilizer.png' ),
		array( 'novacare 소독수 장치', '진료용 물을 전기분해해 차아염소산수(HOCl) 소독수로 공급하는 장치', 'novacare-water.png' ),
		array( '고온고압·플라즈마 멸균기', '진료 도구와 기구를 멸균하는 장비', 'autoclave-plasma-sterilizer.png' ),
	);
}

/** 비급여 진료비 — 기존 홈페이지 "비급여 수가표" 41항목(병원 확인: 지금 적용가 — 대표 답 2026-12-02). [분류, 항목, 금액, 부가세]. */
function kplant_dev_seed_fees(): array {
	$f = array();
	foreach ( array(
		'임플란트' => array( array( '메가젠 임플란트', 1000000 ), array( '오스템 BA 임플란트', 1100000 ), array( '오스템 SOI 임플란트', 1500000 ), array( '뼈이식 (치당)', 300000 ), array( '상악동 Crestal (단순)', 500000 ), array( '상악동 Crestal (복잡)', 700000 ), array( '상악동 Lateral', 1500000 ), array( '커스텀 어벗먼트', 100000 ), array( '지르코니아 어벗먼트', 200000 ) ),
		'보철' => array( array( 'PFM 크라운', 450000 ), array( '지르코니아 크라운 (구치부)', 500000 ), array( '지르코니아 크라운 (전치부)', 600000 ), array( 'Pontic-Zir', 400000 ), array( '타원 어벗+Zir', 700000 ), array( '타원 Zir', 500000 ) ),
		'심미·보존' => array( array( '라미네이트 (싱글)', 600000 ), array( '라미네이트 (4전치 이상)', 450000, '별도' ), array( '인레이', 300000 ), array( 'Diastema', 300000 ), array( '레진코어', 50000 ), array( '포스트', 100000 ), array( '레진충전 (치당)', 60000 ) ),
		'소아·예방' => array( array( '소아레진', 80000 ), array( '치아 홈메우기 (실란트)', 30000 ), array( '불소도포', 50000 ), array( '치면세마', 10000 ), array( '스케일링', 9000 ) ),
		'기타' => array( array( '교근 보톡스', 200000 ), array( '측두근 보톡스', 300000 ), array( '턱관절 스플린트', 800000 ), array( '이갈이 장치 (Hard)', 500000 ), array( '비보험 스케일링', 9000 ), array( '미백 1 cycle', 150000, '별도' ), array( '미백 3 cycle', 390000, '별도' ) ),
		'교정' => array( array( '교정진단', 100000 ), array( '클리피씨', 3500000 ), array( '인비절라인', 7000000 ), array( 'S-line 브라켓', 3800000 ), array( '리테이너 풀세트', 600000 ), array( 'Window opening', 300000 ), array( '교정발치 (치당)', 50000 ) ),
	) as $group => $rows ) {
		foreach ( $rows as $r ) {
			$f[] = array( $group, $r[0], number_format( $r[1] ), $r[2] ?? '' );
		}
	}
	return $f;
}

/** 페이지 글 — 사실 쪽은 실제 값, 나머지는 자리 표시. */
function kplant_dev_seed_content( string $path, string $kind ): string {
	if ( ! function_exists( 'kplant_t3_markup' ) || ! class_exists( 'Kplant_Theme_Blocks' ) ) {
		return '';
	}
	$c   = Kplant_Theme_Blocks::clinic();
	$img = static fn( string $file ): string => get_theme_file_uri( 'assets/img/' . $file );
	$fig = static fn( string $file, string $alt ): string => "<!-- wp:image {\"sizeSlug\":\"full\",\"linkDestination\":\"none\"} -->\n<figure class=\"wp-block-image size-full\"><img src=\"" . esc_url( $img( $file ) ) . '" alt="' . esc_attr( $alt ) . "\"/></figure>\n<!-- /wp:image -->\n\n";
	// 원고(content/pages/*.md)를 그린 결과가 있으면 그것을 쓴다 — 운영 초안과 같은 원고·같은 렌더(content/rendered.json, `pnpm manuscripts`).
	$rendered = kplant_dev_seed_rendered();
	if ( isset( $rendered[ $path ] ) ) {
		$html = str_replace( 'https://theme.invalid/kplant', untrailingslashit( get_stylesheet_directory_uri() ), (string) $rendered[ $path ]['html'] );
		if ( 'about/tour' === $path ) {
			foreach ( kplant_dev_seed_tour() as $t ) {
				$html .= "\n\n" . $fig( 'interior/' . $t[0], $t[1] );
			}
		}
		if ( 'about/equipment' === $path ) {
			foreach ( kplant_dev_seed_equipment() as $e ) {
				$html .= "\n\n" . $fig( 'equipment/' . $e[2], $e[0] );
			}
		}
		if ( 'guide/hours' === $path ) {
			$html = "<!-- wp:kplant/today-bar /-->\n\n" . $html . "\n\n<!-- wp:heading {\"anchor\":\"map\"} -->\n<h2 class=\"wp-block-heading\" id=\"map\">오시는 길</h2>\n<!-- /wp:heading -->\n\n<!-- wp:kplant/location /-->";
		}
		return $html;
	}
	$doctors = kplant_dev_seed_doctors();
	if ( str_starts_with( $path, 'about/doctors/' ) && isset( $doctors[ basename( $path ) ] ) ) {
		$d = $doctors[ basename( $path ) ];
		return kplant_t5_doctor_markup(
			array(
				'title'      => $d['name'] . ' ' . $d['jobTitle'],
				'photo'      => array(
					'src' => $img( 'doctors/' . $d['photo'] ),
					'alt' => $d['name'] . ' ' . $d['jobTitle'],
				),
				'career'     => array(
					array( '직함', $d['jobTitle'] ),
					array( '전문의', $d['specialty'] ),
					array( '학력', $d['education'] ),
				),
				'history'    => $d['history'],
				'philosophy' => array(),
			)
		) . "\n\n" . kplant_dev_seed_paragraphs( array( '이력 출처: 서울케이플란트치과 기존 홈페이지 의료진 소개(2026-12-02 기준).' ) );
	}
	switch ( $path ) {
		case 'about':
			return kplant_t5_clinic_markup(
				array(
					'title' => $c['name'],
					'facts' => array(
						array( '상호', (string) ( $c['legalName'] ?? $c['name'] ) ),
						array( '대표원장', (string) ( $c['representative'] ?? '' ) ),
						array( '진료과목', Kplant_Theme_Blocks::SPECIALTY ),
						array( '전화', $c['telephone'] ),
						array( '주소', $c['addressText'] ),
						array( '층별 안내', '2층 임플란트센터·통합진료센터 / 3층 치아교정센터' ),
						array( '주차', Kplant_Theme_Blocks::PARKING ),
					),
					// 기존 홈페이지 진료 철학(https://seoulkplant.kr/sub/introduce.php)에서 사실·다짐 문장만(비교·보장 표현은 옮기지 않음).
					'intro' => array(
						'내 가족의 치료를 믿고 맡길 수 있는 치과가 되겠습니다.',
						'서울케이플란트치과는 통합치의학과·치과보존과·치과교정과 전문의가 함께 진료합니다.',
						'소아·청소년부터 어르신까지, 작전동·효성동·계산동 주민의 온 가족 치아 건강을 살피는 가족치과를 목표로 합니다.',
						'과잉 없는 정직한 진료, 책임감 있고 꼼꼼한 진료를 중요하게 생각합니다.',
					),
				)
			);
		case 'about/doctors':
			return kplant_t5_team_markup(
				array(
					'title' => '의료진 소개',
					'intro' => array(
						'서울케이플란트치과는 강인식 대표원장(통합치의학과 전문의), 손지현 원장(치과보존과 전문의), 김혜린 원장(치과교정과 전문의)이 진료합니다.',
						'진단 단계부터 과목이 다른 전문의가 함께 치료 방향을 의논합니다.',
					),
				)
			);
		case 'about/equipment':
			$rows = array();
			foreach ( kplant_dev_seed_equipment() as $e ) {
				$rows[] = array( $e[0], $e[1] );
			}
			$pics = '';
			foreach ( kplant_dev_seed_equipment() as $e ) {
				$pics .= $fig( 'equipment/' . $e[2], $e[0] );
			}
			return kplant_t4_markup(
				array(
					'table'   => array(
						'caption' => '서울케이플란트치과가 쓰는 진단·감염관리 장비',
						'head'    => array( '장비', '쓰는 곳' ),
						'rows'    => $rows,
					),
					'notes'   => array( '진료 기구는 환자마다 따로 쓰고, 쓴 기구는 소독·멸균 과정을 거칩니다.' ),
					'contact' => '문의 ' . $c['telephone'],
				)
			) . "\n\n" . $pics;
		case 'about/tour':
			$out = '';
			foreach ( kplant_dev_seed_tour() as $t ) {
				$out .= $fig( 'interior/' . $t[0], $t[1] );
			}
			return $out;
		case 'guide/hours':
			$transit = '';
			foreach ( (array) ( $c['transit'] ?? array() ) as $label => $text ) {
				$transit .= "<!-- wp:paragraph -->\n<p><strong>" . esc_html( $label ) . '</strong> ' . esc_html( $text ) . "</p>\n<!-- /wp:paragraph -->\n\n";
			}
			return "<!-- wp:kplant/today-bar /-->\n\n<!-- wp:kplant/hours-table /-->\n\n"
				. kplant_dev_seed_paragraphs( array( '화요일·목요일은 20:30까지 야간진료를 하며, 야간에도 모든 진료를 받으실 수 있습니다.' ) ) . "\n\n"
				. "<!-- wp:heading {\"anchor\":\"map\"} -->\n<h2 class=\"wp-block-heading\" id=\"map\">오시는 길</h2>\n<!-- /wp:heading -->\n\n<!-- wp:kplant/location /-->\n\n"
				. $transit
				. "<!-- wp:paragraph -->\n<p><strong>주차</strong> " . esc_html( Kplant_Theme_Blocks::PARKING ) . "</p>\n<!-- /wp:paragraph -->";
		case 'guide/fees':
			return kplant_t4_markup(
				array(
					'table'   => array(
						'caption' => '비급여 진료비(원) — 부가세 칸이 "별도"인 항목은 부가세 10%가 더해집니다',
						'head'    => array( '분류', '항목', '금액(원)', '부가세' ),
						'rows'    => kplant_dev_seed_fees(),
					),
					'notes'   => array( '치료 범위와 재료에 따라 비용이 달라질 수 있습니다. 진찰 뒤에 안내해 드립니다.' ),
					'contact' => '문의 ' . $c['telephone'],
				)
			);
		case 'general/wisdom-tooth':
			return function_exists( 'kplant_t2_markup' ) ? kplant_t2_markup( kplant_dev_seed_t2() ) : '';
		case 'kids/dental-trauma':
			return kplant_t3_markup( kplant_dev_seed_t3() );
	}
	if ( 'hub' === $kind ) {
		$line = Kplant_Theme_Blocks::CLINIC_LINES[ $path ] ?? '';
		return '' !== $line ? kplant_dev_seed_paragraphs( array( $line ) ) : '';
	}
	return kplant_dev_seed_paragraphs( array( '[원고 준비 중 — 로컬 시안용 자리 표시입니다. 진료 원고는 공신력 있는 출처 확인과 원장 검토를 거쳐 채웁니다.]' ) );
}

/** 둘러보기 17장 — [파일, 대체 글자(층 · 장소)]. 원천 = 기존 홈페이지 둘러보기(materials/web/site/interior/slides.json). */
function kplant_dev_seed_tour(): array {
	$places = array( '2층 임플란트센터 데스크', '2층 통합진료센터 상담실', '3층 치아교정센터 복도', '2층 임플란트센터 상담실', '2층 임플란트센터 대기실', '2층 통합진료센터 진료실', '3층 치아교정센터 진료실', '2층 임플란트센터 복도', '2층 통합진료센터 대기실', '3층 치아교정센터 상담실', '2층 임플란트센터 파우더룸', '2층 통합진료센터 파우더룸', '3층 치아교정센터 대기실', '2층 임플란트센터 수술실', '3층 치아교정센터 진료실', '2층 임플란트센터 진료실', '2층 임플란트센터 턱관절치료실' );
	$out    = array();
	foreach ( $places as $i => $place ) {
		$out[] = array( sprintf( 'interior-%02d.webp', $i + 1 ), '서울케이플란트치과 ' . $place );
	}
	return $out;
}

/** T2 예시 — 사랑니 발치(병원 원고 5-5 의 과정·질문과 답. 원고에 없는 칸은 비운다). */
function kplant_dev_seed_t2(): array {
	return array(
		'title'     => '사랑니 발치는 어떤 순서로 하나요?',
		'answer'    => array(
			'3D CT로 사랑니 위치와 신경까지의 거리를 확인한 뒤 국소마취를 하고 뽑습니다.',
			'잇몸에 묻힌 매복 사랑니는 잇몸을 먼저 절개합니다.',
			'부기와 통증은 약 3일째 가장 심하고, 약 1주일이면 대부분 가라앉습니다.',
		),
		'headings'  => array(
			'principle' => '사랑니 발치란',
			'process'   => '발치 과정',
			'compare'   => '일반 사랑니와 매복 사랑니',
			'info'      => '진료 정보',
		),
		'principle' => array(
			'사랑니 발치는 턱뼈 두께, 하치조신경까지의 거리, 옆 치아 상태를 함께 살펴서 하는 구강외과 수술입니다.',
		),
		'process'   => array(
			'진단 및 검사 — 구강 상태를 확인하고 3D CT로 발치 계획을 세웁니다.',
			'발치 — 국소마취 후 발치합니다. 매복치는 절개를 먼저 합니다.',
			'사후관리 — 지혈제·항생제를 처방하고 출혈·통증·감염을 살핍니다.',
		),
		'compare'   => array(
			'caption' => '병원 원고 기준',
			'head'    => array( '항목', '일반 사랑니', '매복 사랑니' ),
			'rows'    => array(
				array( '발치 방법', '국소마취 후 발치', '국소마취 후 잇몸 절개를 먼저 하고 발치' ),
			),
			'notes'   => array( '부기·통증·출혈의 정도와 회복 기간은 사람마다 다릅니다. 3일이 지나도 통증이 더 심해지면 병원에 오셔야 합니다.' ),
		),
		'sideEffects' => array(
			'발치 뒤에는 출혈·부기·통증이 있을 수 있고, 드물게 감염이 생길 수 있습니다. 부기와 통증은 약 3일째 가장 심하고 약 1주일이면 대부분 가라앉습니다.',
			'3일이 지났는데 통증이 더 심해지거나 피가 멎지 않으면 병원에 연락해 주세요. 증상의 정도와 회복 기간은 사람마다 다릅니다.',
		),
		'aftercare'   => array( '당일에는 부드러운 음식을 반대쪽으로 씹습니다.', '당일에는 반대쪽만 양치하고, 다음 날부터 수술 부위를 부드럽게 닦습니다.', '처방받은 약은 안내대로 드세요.' ),
		'info'      => array(
			array( '마취', '국소마취' ),
			array( '검사', '3D CT' ),
			array( '비용', '진찰 뒤 안내 (비급여 진료비 표 참고)' ),
		),
		'faq'       => array(
			array( '발치한 날 식사는 어떻게 하나요?', '당일에는 부드러운 음식을 반대쪽으로 씹어 드세요. 약 3일 뒤부터 평소처럼 드실 수 있고, 매운 음식은 피하는 것이 좋습니다.' ),
			array( '붓고 아픈 것은 언제까지 가나요?', '약 3일째 가장 심하고 약 1주일이면 대부분 가라앉습니다. 3일이 지났는데 통증이 더 심해지면 병원에 오세요.' ),
			array( '양치는 언제부터 할 수 있나요?', '당일에는 반대쪽만 닦고, 다음 날부터 수술 부위를 부드럽게 닦습니다.' ),
		),
	);
}

/** T3 예시 — 아이 치아가 다쳤을 때(병원 원고 5-6 치아 외상 응급처치 3단계). */
function kplant_dev_seed_t3(): array {
	return array(
		'title'     => '아이 치아가 다쳤을 때 어떻게 해야 하나요?',
		'answer'    => '피를 멈추고, 빠진 치아나 조각을 챙겨 1~2시간 안에 치과로 오세요.',
		'basis'     => array(
			'caption' => '병원 원고(소아진료 — 치아 외상 응급처치) 기준',
			'head'    => array( '순서', '할 일' ),
			'rows'    => array(
				array( '1단계', '출혈 멈추기' ),
				array( '2단계', '빠진 치아나 파편 보관' ),
				array( '3단계', '1~2시간 이내 치과 방문' ),
			),
		),
		'questions' => array(),
		'urgent'    => array(
			'intro' => '',
			'items' => array( '치아가 통째로 빠졌거나 피가 멎지 않으면 바로 치과에 연락하세요.' ),
		),
	);
}

/** 공지 1건 — 진료시간 안내(진료시간 설정과 같은 값). 이미 있으면 건너뜀. */
function kplant_dev_seed_notice( array &$result ): void {
	$title = '진료시간 안내 — 화·목 야간진료(20:30까지)';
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
		$result['skipped'][] = 'notice#hours';
		return;
	}
	$id = wp_insert_post(
		array(
			'post_type'     => 'post',
			'post_status'   => 'publish',
			'post_title'    => $title,
			'post_name'     => 'hours-night',
			'post_date'     => '2026-12-02 09:00:00',
			'post_category' => array( (int) $cat->term_id ),
			'post_content'  => kplant_dev_seed_paragraphs(
				array(
					'월·수·금 09:30~18:30 / 화·목 09:30~20:30(야간진료) / 토 09:30~14:00(점심시간 없이 진료)',
					'평일 점심시간 12:30~14:00',
					'일요일·공휴일은 휴진합니다.',
				)
			),
		),
		true
	);
	if ( is_wp_error( $id ) ) {
		throw new RuntimeException( 'kplant_dev_seed: 공지 — ' . $id->get_error_message() );
	}
	$result['created'][] = 'notice#hours';
}

/** 경로 → 페이지 메타(만들 때 한 번). */
function kplant_dev_seed_meta( string $path ): array {
	$rendered = kplant_dev_seed_rendered();
	if ( isset( $rendered[ $path ]['meta'] ) && is_array( $rendered[ $path ]['meta'] ) ) {
		return $rendered[ $path ]['meta'];
	}
	// 원고(content/pages/*.md)를 그린 결과가 있으면 그것을 쓴다 — 운영 초안과 같은 원고·같은 렌더(content/rendered.json, `pnpm manuscripts`).
	$rendered = kplant_dev_seed_rendered();
	if ( isset( $rendered[ $path ] ) ) {
		$html = str_replace( 'https://theme.invalid/kplant', untrailingslashit( get_stylesheet_directory_uri() ), (string) $rendered[ $path ]['html'] );
		if ( 'about/tour' === $path ) {
			foreach ( kplant_dev_seed_tour() as $t ) {
				$html .= "\n\n" . $fig( 'interior/' . $t[0], $t[1] );
			}
		}
		if ( 'about/equipment' === $path ) {
			foreach ( kplant_dev_seed_equipment() as $e ) {
				$html .= "\n\n" . $fig( 'equipment/' . $e[2], $e[0] );
			}
		}
		if ( 'guide/hours' === $path ) {
			$html = "<!-- wp:kplant/today-bar /-->\n\n" . $html . "\n\n<!-- wp:heading {\"anchor\":\"map\"} -->\n<h2 class=\"wp-block-heading\" id=\"map\">오시는 길</h2>\n<!-- /wp:heading -->\n\n<!-- wp:kplant/location /-->";
		}
		return $html;
	}
	$doctors = kplant_dev_seed_doctors();
	if ( str_starts_with( $path, 'about/doctors/' ) && isset( $doctors[ basename( $path ) ] ) ) {
		$d = $doctors[ basename( $path ) ];
		return array(
			'kplant_physician' => array(
				'name'             => $d['name'],
				'jobTitle'         => $d['jobTitle'],
				'medicalSpecialty' => 'Dentistry',
				'alumniOf'         => $d['alumniOf'],
			),
		);
	}
	if ( in_array( $path, array( 'about/equipment', 'guide/fees', 'guide/hours', 'general/wisdom-tooth', 'kids/dental-trauma' ), true ) ) {
		return array( 'kplant_data_asof' => KPLANT_DEV_SEED_SOURCE_DATE );
	}
	return array();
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

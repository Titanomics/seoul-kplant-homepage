<?php
/**
 * PublishGuard — 게시·승인 서버 검사(계획 Task 9A): 의료광고 금지 표현·부작용 구역.
 */

use Kplant\Core\PublishGuard;

/** T2 본문(테마 kplant_t2_markup)을 부작용 구역 글만 바꿔 만든다. */
function kplant_pg_t2( array $side, string $principle = '시험용 설명 문단입니다.' ): string {
	return kplant_t2_markup(
		array(
			'title'       => '시험 진료는 어떻게 하나요?',
			'answer'      => array( '시험 답변입니다.' ),
			'principle'   => array( $principle ),
			'process'     => array( '첫 단계', '둘째 단계' ),
			'sideEffects' => $side,
			'aftercare'   => array( '관리 하나' ),
			'info'        => array( array( '마취', '국소마취' ) ),
			'faq'         => array(),
		)
	);
}

const KPLANT_PG_SIDE = '치료 뒤에는 출혈, 부기, 통증이 있을 수 있고 드물게 감염이 생길 수 있습니다. 증상의 정도와 회복 기간은 사람마다 다릅니다. 부기나 통증이 3일이 지나도 심해지거나 피가 멎지 않으면 병원에 연락해 주세요.';

test(
	'PublishGuard::problems — 금지 표현(본문·제목·SEO)',
	function () {
		assert_same( array(), PublishGuard::problems( array( 'title' => '진료시간 안내', 'content' => '<p>화·목은 20:30까지 진료합니다.</p>' ) ) );
		$p = PublishGuard::problems( array( 'title' => '안내', 'content' => '<!-- wp:paragraph --><p>임플란트 전문 병원입니다.</p><!-- /wp:paragraph -->' ) );
		assert_same( 1, count( $p ) );
		assert_same( true, str_contains( $p[0], '의료광고 금지 표현' ) && str_contains( $p[0], '전문' ) );
		assert_same( 1, count( PublishGuard::problems( array( 'title' => '개원 이벤트', 'content' => '<p>안내</p>' ) ) ), '제목' );
		assert_same( 1, count( PublishGuard::problems( array( 'title' => '안내', 'content' => '<p>안내</p>', 'seo' => array( '평생 보증', '' ) ) ) ), 'SEO' );
		assert_same( array(), PublishGuard::problems( array( 'title' => '의료진', 'content' => '<p>치과교정과 전문의 · 대한치과교정학회 인증의 · 포스터 최우수상</p>' ) ), '전문의·수상·인증의 표기는 통과' );
	}
);

test(
	'PublishGuard::problems — 진료 상세(T2)의 부작용 구역: 없음·짧음·숨김·정상',
	function () {
		assert_same( array(), PublishGuard::problems( array( 'title' => 't', 'content' => kplant_pg_t2( array( KPLANT_PG_SIDE ) ) ) ), '정상' );
		$short = PublishGuard::problems( array( 'title' => 't', 'content' => kplant_pg_t2( array( '붓고 아플 수 있습니다.' ) ) ) );
		assert_same( true, 1 === count( $short ) && str_contains( $short[0], '부작용 구역이 비었습니다' ), '짧음' );
		$only = PublishGuard::problems( array( 'title' => 't', 'content' => kplant_pg_t2( array( '상담 시 안내' ) ) ) );
		assert_same( true, str_contains( $only[0], '부작용 구역이 비었습니다' ), '상담 시 안내뿐' );
		$none = str_replace( '부작용과 주의사항', '그 밖의 안내', kplant_pg_t2( array( KPLANT_PG_SIDE ) ) );
		assert_same( true, str_contains( PublishGuard::problems( array( 'title' => 't', 'content' => $none ) )[0], '구역이 없습니다' ), '제목 없음' );
		$hidden = str_replace( '<p>' . KPLANT_PG_SIDE . '</p>', '<details><summary>보기</summary><p>' . KPLANT_PG_SIDE . '</p></details>', kplant_pg_t2( array( KPLANT_PG_SIDE ) ) );
		assert_same( true, in_array( '부작용 구역을 숨길 수 없습니다(접기·숨김·작은 글씨 금지)', PublishGuard::problems( array( 'title' => 't', 'content' => $hidden ) ), true ), '접기' );
		assert_same( false, PublishGuard::isClinic( '<div class="wp-block-group kplant-t4"><p>표</p></div>' ), 'T4 는 진료 상세가 아니다' );
	}
);

test(
	'PublishGuard — 새 글을 금지 표현과 함께 게시하면 초안으로 남고 사유가 메타에 남는다, 고치면 게시된다',
	function () {
		$admin = get_user_by( 'login', 'admin' );
		wp_set_current_user( $admin->ID );
		$id = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => '게시 차단 시험 ' . wp_generate_password( 6, false ),
				'post_content' => '<!-- wp:paragraph --><p>임플란트 전문 병원, 평생 보증.</p><!-- /wp:paragraph -->',
			),
			true
		);
		assert_same( false, is_wp_error( $id ) );
		assert_same( 'draft', get_post_status( $id ), '게시되지 않는다' );
		$meta = get_post_meta( $id, PublishGuard::META, true );
		assert_same( true, is_array( $meta ) && str_contains( (string) $meta['problems'][0], '의료광고 금지 표현' ) );

		wp_update_post(
			array(
				'ID'           => $id,
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:paragraph --><p>통합치의학과 전문의가 진료합니다.</p><!-- /wp:paragraph -->',
			)
		);
		assert_same( 'publish', get_post_status( $id ), '고치면 게시' );
		assert_same( '', get_post_meta( $id, PublishGuard::META, true ), '사유 지움' );

		// 이미 공개된 글을 금지 표현으로 고치면 공개본은 그대로.
		$before = get_post( $id )->post_content;
		wp_update_post(
			array(
				'ID'           => $id,
				'post_content' => '<!-- wp:paragraph --><p>치료 후기 이벤트</p><!-- /wp:paragraph -->',
			)
		);
		assert_same( 'publish', get_post_status( $id ) );
		assert_same( $before, get_post( $id )->post_content, '공개본 그대로' );
		assert_same( true, is_array( get_post_meta( $id, PublishGuard::META, true ) ) );
		wp_delete_post( $id, true );
		wp_set_current_user( 0 ); // 뒤 시험이 로그인 없는 상태를 전제로 한다.
	}
);

test(
	'PublishGuard — SEO 제목·설명에 금지 표현이 든 값은 저장되지 않는다',
	function () {
		wp_set_current_user( get_user_by( 'login', 'admin' )->ID );
		$id = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'draft',
				'post_title'   => 'SEO 차단 시험',
				'post_content' => '<p>안내</p>',
			)
		);
		update_post_meta( $id, 'rank_math_description', '진료시간과 오시는 길 안내' );
		update_post_meta( $id, 'rank_math_description', '계양구 1위 임플란트 전문 병원' );
		assert_same( '진료시간과 오시는 길 안내', get_post_meta( $id, 'rank_math_description', true ) );
		wp_delete_post( $id, true );
		wp_set_current_user( 0 );
	}
);

test(
	'PublishGuard — 진료 상세 표시(kplant_kind)는 직원이 바꾸거나 지우지 못한다(값을 지정해 지워도)',
	function () {
		wp_set_current_user( get_user_by( 'login', 'admin' )->ID );
		$id = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'draft',
				'post_title'   => '표시 메타 시험',
				'post_content' => '<!-- wp:paragraph --><p>본문</p><!-- /wp:paragraph -->',
			)
		);
		update_post_meta( $id, PublishGuard::KIND_META, 'clinic' );
		wp_set_current_user( get_user_by( 'login', 'staff1' )->ID );
		delete_post_meta( $id, PublishGuard::KIND_META );
		delete_post_meta( $id, PublishGuard::KIND_META, 'clinic' );
		update_post_meta( $id, PublishGuard::KIND_META, 'info' );
		assert_same( 'clinic', get_post_meta( $id, PublishGuard::KIND_META, true ) );
		// 표시가 있으면 본문에 클래스가 없어도 부작용 구역을 요구한다.
		wp_set_current_user( get_user_by( 'login', 'admin' )->ID );
		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'publish',
			)
		);
		assert_same( 'draft', get_post_status( $id ) );
		wp_delete_post( $id, true );
		wp_set_current_user( 0 );
	}
);

test(
	'PublishGuard — 숨긴 감싸개 안의 부작용 구역·예약 글 재검사·블록 속성 설정 값·엔티티',
	function () {
		$body = str_repeat( '수술 뒤에는 붓기와 통증이 생길 수 있습니다. ', 8 );
		$t2   = static fn( string $open, string $close ): string => '<div class="wp-block-group kplant-t2">' . $open . '<h2 class="wp-block-heading">부작용과 주의사항</h2><p>' . $body . '</p>' . $close . '</div>';
		assert_same( array(), PublishGuard::problems( array( 'title' => '시험', 'content' => $t2( '<section>', '</section>' ) ) ) );
		foreach ( array( '<section hidden>', '<div hidden>', '<div style="display:none">', '<details>' ) as $open ) {
			$tag      = substr( $open, 1, (int) strcspn( $open, ' >' ) - 1 );
			$problems = PublishGuard::problems( array( 'title' => '시험', 'content' => $t2( $open, '</' . $tag . '>' ) ) );
			assert_same( true, str_contains( implode( ' ', $problems ), '숨길 수 없습니다' ), $open );
		}
		// 이미 닫힌 숨김 상자는 조상이 아니다.
		assert_same( array(), PublishGuard::problems( array( 'title' => '시험', 'content' => $t2( '<div hidden></div><section>', '</section>' ) ) ) );
		// 블록 속성의 설정 값("100%")은 화면 글자가 아니다 / 한글 문구는 본다.
		assert_same( array(), PublishGuard::problems( array( 'title' => '시험', 'content' => '<!-- wp:image {"width":"100%"} --><figure class="wp-block-image"><img src="a.jpg" alt=""/></figure><!-- /wp:image -->' ) ) );
		assert_same( 1, count( PublishGuard::problems( array( 'title' => '시험', 'content' => '<!-- wp:kplant/faq {"items":[{"q":"아픈가요?","a":"100% 만족합니다"}]} /-->' ) ) ) );
		// 엔티티로 적은 금지 표현(제목·SEO).
		assert_same( 1, count( PublishGuard::problems( array( 'title' => '&#xBB34;&#xD1B5; 마취', 'content' => '' ) ) ) );
		assert_same( 1, count( PublishGuard::problems( array( 'title' => '시험', 'content' => '', 'seo' => array( '&#xBB34;&#xD1B5; 마취' ) ) ) ) );
		// 문단이 다르면 부정문 예외가 넘어가지 않는다.
		assert_same( 1, count( PublishGuard::problems( array( 'title' => '시험', 'content' => '<p>무통</p><p>권하지 않습니다.</p>' ) ) ) );

		// 예약 글이 공개되는 순간 다시 검사 — 문제가 있으면 초안으로.
		wp_set_current_user( get_user_by( 'login', 'admin' )->ID );
		$id = wp_insert_post(
			array(
				'post_type'    => 'post',
				'post_status'  => 'draft',
				'post_title'   => '예약 재검사 시험',
				'post_content' => '<!-- wp:paragraph --><p>정상 본문입니다.</p><!-- /wp:paragraph -->',
			)
		);
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'future', 'post_content' => '<p>통증 없이 치료합니다.</p>' ), array( 'ID' => $id ) ); // 예약 뒤 규칙이 바뀐 상황을 흉내.
		clean_post_cache( $id );
		wp_publish_post( $id );
		clean_post_cache( $id );
		assert_same( 'draft', get_post_status( $id ) );
		assert_same( true, is_array( get_post_meta( $id, PublishGuard::META, true ) ) );
		wp_delete_post( $id, true );
		wp_set_current_user( 0 );
	}
);


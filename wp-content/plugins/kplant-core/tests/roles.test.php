<?php
/**
 * Task 3 — 역할·글 카테고리 정책·승인 우회 차단(Rank Math). `pnpm test:php`
 *
 * 러너는 REST 요청 안에서 돈다(실제 편집기·봇 요청과 같은 맥락). 사용자를 바꿔 가며 확인하고, 끝나면 비로그인(0)으로 되돌린다.
 * 만든 글은 시험마다 지운다.
 */

use Kplant\Core\ApprovalGuard;
use Kplant\Core\Roles;

/** 사용자 $login 으로 $fn 을 실행하고 원래 사용자로 되돌린다. */
function kplant_t3_as( string $login, callable $fn ): mixed {
	$before = get_current_user_id();
	$user   = get_user_by( 'login', $login );
	if ( ! $user ) {
		throw new Kplant_Assertion_Failed( "시험 계정 없음: $login" );
	}
	wp_set_current_user( $user->ID );
	try {
		return $fn( $user );
	} finally {
		wp_set_current_user( $before );
	}
}

function kplant_t3_cat( string $slug ): int {
	$term = get_term_by( 'slug', $slug, 'category' );
	if ( ! $term ) {
		throw new Kplant_Assertion_Failed( "카테고리 없음: $slug" );
	}
	return (int) $term->term_id;
}

/** 관리자로 글·페이지를 만든다(정책 대상 아님). */
function kplant_t3_fixture( array $postarr ): int {
	return kplant_t3_as(
		'admin',
		static function () use ( $postarr ): int {
			$id = wp_insert_post( $postarr + array( 'post_title' => 'T3 시험 ' . wp_generate_password( 6, false ) ), true );
			if ( is_wp_error( $id ) ) {
				throw new Kplant_Assertion_Failed( '시험 글 생성 실패: ' . $id->get_error_message() );
			}
			return (int) $id;
		}
	);
}

function kplant_t3_cleanup( int ...$ids ): void {
	foreach ( $ids as $id ) {
		if ( $id > 0 ) {
			wp_delete_post( $id, true );
		}
	}
}

test(
	'역할 3개와 핵심 권한(직원·원장·칼럼 봇·관리자)',
	function () {
		$expect = array(
			Roles::STAFF     => array(
				'edit_pages'            => true,
				'edit_others_pages'     => true,
				'publish_pages'         => false,
				'edit_published_pages'  => false,
				'delete_published_pages' => false,
				'publish_posts'         => true, // 공지 카테고리만(글 정책)
				'upload_files'          => true,
				'kplant_manage_hours'    => true,
				'kplant_read_consult'    => true,
				'kplant_reply_consult'   => true,
				'kplant_delete_consult'  => false,
				'kplant_unlock_blocks'   => false,
				'manage_options'        => false,
				'manage_categories'     => false,
			),
			Roles::DIRECTOR  => array(
				'edit_pages'             => true,
				'publish_pages'          => true,
				'edit_published_pages'   => true,
				'edit_others_pages'      => true,
				'delete_others_pages'    => true,
				'publish_posts'          => true,
				'kplant_manage_hours'     => true,
				'kplant_read_consult'     => true,
				'kplant_reply_consult'    => true,
				'kplant_delete_consult'   => true,
				'kplant_unlock_blocks'    => true,
				'manage_options'         => false,
			),
			Roles::COLUMNBOT => array(
				'edit_posts'           => true,
				'publish_posts'        => true, // 칼럼 카테고리만(글 정책)
				'upload_files'         => true,
				'edit_others_posts'    => false,
				'edit_published_posts' => false,
				'delete_posts'         => false,
				'edit_pages'           => false,
				'kplant_manage_hours'   => false,
				'kplant_read_consult'   => false,
				'manage_options'       => false,
			),
			'administrator'  => array_fill_keys( Roles::CUSTOM_CAPS, true ),
		);
		foreach ( $expect as $slug => $caps ) {
			$role = get_role( $slug );
			assert_same( true, null !== $role, "역할 $slug 존재" );
			foreach ( $caps as $cap => $want ) {
				assert_same( $want, $role->has_cap( $cap ), "$slug · $cap" );
			}
		}
	}
);

test(
	'카테고리 notices(공지사항)·columns(치아건강 칼럼)가 있다',
	function () {
		assert_same( '공지사항', get_term_by( 'slug', Roles::NOTICES, 'category' )->name );
		assert_same( '치아건강 칼럼', get_term_by( 'slug', Roles::COLUMNS, 'category' )->name );
	}
);

test(
	'시험 계정 4개의 역할(blueprint) — seedbot 은 kplant_staff',
	function () {
		$want = array(
			'staff1'    => array( Roles::STAFF ),
			'director1' => array( Roles::DIRECTOR ),
			'columnbot' => array( Roles::COLUMNBOT ),
			'seedbot'   => array( Roles::STAFF ),
		);
		foreach ( $want as $login => $roles ) {
			$user = get_user_by( 'login', $login );
			assert_same( true, false !== $user, "계정 $login" );
			assert_same( $roles, array_values( $user->roles ), "$login 역할" );
		}
	}
);

test(
	'역할 정의 버전이 바뀌면 다음 요청에서 다시 맞춘다(zip 업데이트는 활성화 훅이 안 돎)',
	function () {
		$role = get_role( Roles::STAFF );
		$role->add_cap( 'publish_pages' ); // 누가 손으로 바꿔 놓은 상태
		update_option( Roles::VERSION_OPTION, 'old' );
		Roles::maybe_sync();
		assert_same( false, get_role( Roles::STAFF )->has_cap( 'publish_pages' ), '다시 맞춘 뒤 publish_pages 없음' );
		assert_same( Roles::VERSION, get_option( Roles::VERSION_OPTION ) );
	}
);

test(
	'직원 — 편집기 밖 경로(wp_insert_post: 빠른 편집·XML-RPC 등)도 공지만 공개, 칼럼·미분류 공개 요청은 검토 대기로',
	function () {
		$notices = kplant_t3_cat( Roles::NOTICES );
		$columns = kplant_t3_cat( Roles::COLUMNS );
		$ids     = kplant_t3_as(
			'staff1',
			static function () use ( $notices, $columns ): array {
				$make = static fn( array $cats ): int => (int) wp_insert_post(
					array(
						'post_title'    => 'T3 직원 글',
						'post_content'  => '본문',
						'post_status'   => 'publish',
						'post_category' => $cats,
					),
					true
				);
				return array( 'notice' => $make( array( $notices ) ), 'column' => $make( array( $columns ) ), 'none' => $make( array() ), 'mixed' => $make( array( $notices, $columns ) ) );
			}
		);
		try {
			assert_same( 'publish', get_post_status( $ids['notice'] ), '공지 글' );
			assert_same( 'pending', get_post_status( $ids['column'] ), '칼럼 글' );
			assert_same( 'pending', get_post_status( $ids['none'] ), '카테고리 없음(미분류)' );
			assert_same( 'pending', get_post_status( $ids['mixed'] ), '공지+칼럼' );
		} finally {
			kplant_t3_cleanup( ...array_values( $ids ) );
		}
	}
);

test(
	'칼럼 봇 — 편집기 밖 경로에서도 칼럼 글만 만들 수 있다(공지·미분류는 만들어지지 않음)',
	function () {
		$notices = kplant_t3_cat( Roles::NOTICES );
		$columns = kplant_t3_cat( Roles::COLUMNS );
		$result  = kplant_t3_as(
			'columnbot',
			static function () use ( $notices, $columns ): array {
				$make = static fn( array $cats, string $status ) => wp_insert_post(
					array(
						'post_title'    => 'T3 봇 글',
						'post_content'  => '본문',
						'post_status'   => $status,
						'post_category' => $cats,
					),
					true
				);
				return array(
					'column'       => $make( array( $columns ), 'publish' ),
					'notice_draft' => $make( array( $notices ), 'draft' ),
					'notice'       => $make( array( $notices ), 'publish' ),
					'none'         => $make( array(), 'publish' ),
				);
			}
		);
		try {
			assert_same( 'publish', get_post_status( $result['column'] ), '칼럼 글 공개' );
			foreach ( array( 'notice_draft', 'notice', 'none' ) as $k ) {
				assert_same( true, is_wp_error( $result[ $k ] ), "$k 생성 거부" );
			}
		} finally {
			kplant_t3_cleanup( ...array_filter( $result, 'is_int' ) );
		}
	}
);

test(
	'게시된 글 수정·삭제 권한은 카테고리를 따른다(직원: 공지만 / 칼럼 봇: 칼럼만)',
	function () {
		$notice       = kplant_t3_fixture( array( 'post_status' => 'publish', 'post_category' => array( kplant_t3_cat( Roles::NOTICES ) ) ) );
		$column       = kplant_t3_fixture( array( 'post_status' => 'publish', 'post_category' => array( kplant_t3_cat( Roles::COLUMNS ) ) ) );
		$notice_draft = kplant_t3_fixture( array( 'post_status' => 'draft', 'post_category' => array( kplant_t3_cat( Roles::NOTICES ) ) ) );
		try {
			kplant_t3_as(
				'staff1',
				static function () use ( $notice, $column ): void {
					assert_same( true, current_user_can( 'edit_post', $notice ), '직원 · 게시된 공지 수정' );
					assert_same( false, current_user_can( 'edit_post', $column ), '직원 · 게시된 칼럼 수정' );
					assert_same( false, current_user_can( 'delete_post', $column ), '직원 · 게시된 칼럼 삭제' );
					assert_same( false, current_user_can( 'publish_post', $column ), '직원 · 칼럼 게시' );
				}
			);
			kplant_t3_as(
				'columnbot',
				static function () use ( $notice_draft ): void {
					assert_same( false, current_user_can( 'edit_post', $notice_draft ), '칼럼 봇 · 공지 초안 수정' );
				}
			);
			kplant_t3_as(
				'director1',
				static function () use ( $column, $notice ): void {
					assert_same( true, current_user_can( 'edit_post', $column ), '원장 · 게시된 칼럼 수정' );
					assert_same( true, current_user_can( 'edit_post', $notice ), '원장 · 게시된 공지 수정' );
				}
			);
		} finally {
			kplant_t3_cleanup( $notice, $column, $notice_draft );
		}
	}
);

test(
	'Rank Math 쓰기 경로 4개가 등록돼 있고 차단기가 모두 알아본다(경로·처리기 이름이 바뀌면 여기서 실패)',
	function () {
		$routes = rest_get_server()->get_routes();
		foreach ( ApprovalGuard::RANK_MATH_ROUTES as $route ) {
			assert_same( true, isset( $routes[ $route ] ), "경로 $route 등록" );
			foreach ( $routes[ $route ] as $handler ) {
				assert_same( true, ApprovalGuard::is_guarded( new WP_REST_Request( 'POST', $route ), $handler ), "$route 처리기 인식" );
			}
		}
		// 대소문자·끝 / 가 달라도(워드프레스 경로 비교는 대소문자 무시) 같은 경로로 본다.
		assert_same( true, ApprovalGuard::is_guarded( new WP_REST_Request( 'POST', '/RANKMATH/v1/UpdateMeta/' ), array( 'callback' => '__return_true' ) ), '경로 이름 변형' );
		assert_same( false, ApprovalGuard::is_guarded( new WP_REST_Request( 'POST', '/rankmath/v1/updateSeoScore' ), array( 'callback' => '__return_true' ) ), '관계없는 경로' );
	}
);

test(
	'승인 우회 차단 — 직원은 게시된 페이지 SEO 메타를 Rank Math 쓰기 경로로 못 바꾸고(403·값 그대로), 원장·수정 가능한 초안은 된다',
	function () {
		$page  = kplant_t3_fixture( array( 'post_type' => 'page', 'post_status' => 'publish' ) );
		$draft = kplant_t3_as(
			'staff1',
			static fn(): int => (int) wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'T3 직원 초안' ), true )
		);
		update_post_meta( $page, 'rank_math_description', '이전 설명' );
		// 거부는 상태 + 오류 코드로 본다: 'kplant_approval_required' 면 이 차단기가 Rank Math 자체 권한 확인보다 먼저 막은 것.
		$call = static function ( string $route, array $params ): string {
			$req = new WP_REST_Request( 'POST', $route );
			$req->set_body_params( $params );
			$res  = rest_do_request( $req );
			$data = $res->get_data();
			return $res->get_status() . ( $res->is_error() && isset( $data['code'] ) ? ' ' . $data['code'] : '' );
		};
		$denied = '403 kplant_approval_required';
		$meta      = static fn( int $id ): array => array( 'objectType' => 'post', 'objectID' => $id, 'meta' => array( 'rank_math_description' => '우회 설명' ) );
		try {
			kplant_t3_as(
				'staff1',
				static function () use ( $call, $meta, $page, $draft, $denied ): void {
					assert_same( $denied, $call( '/rankmath/v1/updateMeta', $meta( $page ) ), 'updateMeta 게시 페이지' );
					assert_same( $denied, $call( '/RankMath/v1/UPDATEMETA', $meta( $page ) ), 'updateMeta 경로 대소문자 변형' );
					assert_same( $denied, $call( '/rankmath/v1/updateMetaBulk', array( 'objectType' => 'post', 'rows' => array( $page => array( 'description' => '우회 설명' ) ) ) ), 'updateMetaBulk 게시 페이지' );
					assert_same( $denied, $call( '/rankmath/v1/updateMetaBulk', array( 'objectType' => 'user', 'rows' => array( $page => array( 'description' => '우회 설명' ) ) ) ), 'updateMetaBulk objectType=user(Rank Math 는 글로 처리)' );
					$schema = array( 'new-1' => array( '@type' => 'WebPage', 'name' => '우회 스키마', 'metadata' => array( 'title' => 'WebPage', 'type' => 'template' ) ) );
					assert_same( $denied, $call( '/rankmath/v1/updateSchemas', array( 'objectType' => 'post', 'objectID' => $page, 'schemas' => $schema ) ), 'updateSchemas 게시 페이지' );
					assert_same( $denied, $call( '/rankmath/v1/updateRedirection', array( 'objectID' => $page, 'hasRedirect' => true, 'redirectionUrl' => 'https://example.test/' ) ), 'updateRedirection 게시 페이지' );
					assert_same( '200', $call( '/rankmath/v1/updateMeta', $meta( $draft ) ), 'updateMeta 본인 초안(과잉 차단 아님)' );
				}
			);
			assert_same( '이전 설명', get_post_meta( $page, 'rank_math_description', true ), '게시 페이지 설명 그대로' );
			kplant_t3_as(
				'director1',
				static function () use ( $call, $meta, $page ): void {
					assert_same( '200', $call( '/rankmath/v1/updateMeta', $meta( $page ) ), '원장 updateMeta 게시 페이지' );
				}
			);
			assert_same( '우회 설명', get_post_meta( $page, 'rank_math_description', true ), '원장은 바꿀 수 있음' );
		} finally {
			kplant_t3_cleanup( $page, $draft );
		}
	}
);

test(
	'승인 우회 차단 — 관리 막대 AJAX(rank_math_mark_page_as: noindex·nofollow)도 같은 판정',
	function () {
		$page = kplant_t3_fixture( array( 'post_type' => 'page', 'post_status' => 'publish' ) );
		try {
			$post = array( 'what' => 'noindex', 'objectType' => 'post', 'objectID' => (string) $page );
			assert_same( true, kplant_t3_as( 'staff1', static fn() => ApprovalGuard::mark_page_as_denied( $post ) ), '직원 · 게시 페이지' );
			assert_same( false, kplant_t3_as( 'director1', static fn() => ApprovalGuard::mark_page_as_denied( $post ) ), '원장 · 게시 페이지' );
		} finally {
			kplant_t3_cleanup( $page );
		}
	}
);

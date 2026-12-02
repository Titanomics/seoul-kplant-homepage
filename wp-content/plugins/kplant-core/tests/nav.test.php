<?php
/**
 * Task 7 — 메뉴 트리(Nav::tree)·공개 목적지 규칙(Nav::publicUrl)·브레드크럼·형제 이전/다음. `pnpm test:php`
 *
 * 사이트에는 로컬 시드(dev/mu-plugins/kplant-dev-seed.php)가 만든 페이지가 있을 수도, 없을 수도 있다 →
 * 시험은 자기가 만든 페이지(이름에 난수)만 놓고 판정하고, 허브 상태를 바꾸면 끝에 되돌린다. 만든 글은 시험마다 지운다.
 */

use Kplant\Core\Nav;

/** 관리자로 $fn 실행 후 원래 사용자로. */
function kplant_t7_as_admin( callable $fn ): mixed {
	$before = get_current_user_id();
	$admin  = get_user_by( 'login', 'admin' );
	if ( ! $admin ) {
		throw new Kplant_Assertion_Failed( '시험 계정 없음: admin' );
	}
	wp_set_current_user( $admin->ID );
	try {
		return $fn();
	} finally {
		wp_set_current_user( $before );
	}
}

/** 고정 페이지 하나(관리자). */
function kplant_t7_page( string $slug, string $title, int $parent = 0, string $status = 'publish', int $menu_order = 0 ): int {
	return kplant_t7_as_admin(
		static function () use ( $slug, $title, $parent, $status, $menu_order ): int {
			$id = wp_insert_post(
				array(
					'post_type'   => 'page',
					'post_status' => $status,
					'post_title'  => $title,
					'post_name'   => $slug,
					'post_parent' => $parent,
					'menu_order'  => $menu_order,
				),
				true
			);
			if ( is_wp_error( $id ) ) {
				throw new Kplant_Assertion_Failed( '페이지 만들기 실패: ' . $id->get_error_message() );
			}
			return (int) $id;
		}
	);
}

/**
 * 허브 $slug 를 게시 상태로 맞추고 $fn(허브 ID) 실행. 끝나면 원래대로(없던 허브는 지우고, 상태를 바꿨으면 되돌린다).
 * $status 를 주면 그 상태로 둔다(비공개 허브 시험).
 */
function kplant_t7_with_hub( string $slug, callable $fn, string $status = 'publish' ): mixed {
	$existing = get_page_by_path( $slug, OBJECT, 'page' );
	$created  = false;
	$before   = null;
	if ( $existing instanceof WP_Post && 0 === (int) $existing->post_parent ) {
		$id     = (int) $existing->ID;
		$before = $existing->post_status;
		if ( $before !== $status ) {
			kplant_t7_as_admin( static fn() => wp_update_post( array( 'ID' => $id, 'post_status' => $status ) ) );
		}
	} else {
		$id      = kplant_t7_page( $slug, Nav::HUBS[ $slug ] ?? $slug, 0, $status );
		$created = true;
	}
	try {
		return $fn( $id );
	} finally {
		if ( $created ) {
			wp_delete_post( $id, true );
		} elseif ( null !== $before && $before !== $status ) {
			kplant_t7_as_admin( static fn() => wp_update_post( array( 'ID' => $id, 'post_status' => $before ) ) );
		}
	}
}

/** 트리에서 허브 노드(path 로). */
function kplant_t7_hub_node( array $tree, string $slug ): ?array {
	foreach ( $tree as $hub ) {
		if ( $hub['path'] === $slug ) {
			return $hub;
		}
	}
	return null;
}

/** 노드 목록의 path 들. */
function kplant_t7_paths( array $nodes ): array {
	return array_map( static fn( array $n ): string => $n['path'], $nodes );
}

function kplant_t7_rand(): string {
	return strtolower( wp_generate_password( 6, false ) );
}

test( '1차 = 허브 7개 고정 목록(병원 의견 2026-11-19 — 발달·언어 삭제, 성장 앞으로) — 최상위 비허브 게시 페이지는 1차에 없다', function () {
	$rand = kplant_t7_rand();
	$top  = kplant_t7_page( "t7-top-$rand", "T7 최상위 $rand" );
	try {
		kplant_t7_with_hub(
			'implant',
			static function () use ( $rand ): void {
				$tree  = Nav::tree();
				$paths = kplant_t7_paths( $tree );
				assert_same( false, in_array( "t7-top-$rand", $paths, true ), '최상위 비허브 페이지는 1차 메뉴가 아님' );
				assert_same( array(), array_values( array_diff( $paths, array_keys( Nav::HUBS ) ) ), '1차는 허브 목록 안에서만' );
				assert_same( array_values( array_intersect( array_keys( Nav::HUBS ), $paths ) ), $paths, '1차 순서 = 허브 목록 순서' );
				assert_same( true, in_array( 'implant', $paths, true ), '게시된 허브는 1차에 있음' );
				foreach ( $tree as $hub ) {
					assert_same( 'hub', $hub['kind'], "{$hub['path']} 종류" );
				}
			}
		);
	} finally {
		wp_delete_post( $top, true );
	}
} );

test( '하위 = 게시된 페이지만 menu_order 순(같으면 ID 순) — 초안·검토 대기·비공개·예약은 없다', function () {
	$rand = kplant_t7_rand();
	kplant_t7_with_hub(
		'health',
		static function ( int $hub ) use ( $rand ): void {
			$ids = array(
				'late'    => kplant_t7_page( "t7-late-$rand", "T7 늦은 $rand", $hub, 'publish', 997 ),
				'early'   => kplant_t7_page( "t7-early-$rand", "T7 이른 $rand", $hub, 'publish', 996 ),
				'draft'   => kplant_t7_page( "t7-draft-$rand", "T7 초안 $rand", $hub, 'draft', 995 ),
				'pending' => kplant_t7_page( "t7-pending-$rand", "T7 대기 $rand", $hub, 'pending', 995 ),
				'private' => kplant_t7_page( "t7-private-$rand", "T7 비공개 $rand", $hub, 'private', 995 ),
			);
			try {
				$node     = kplant_t7_hub_node( Nav::tree(), 'health' );
				$children = kplant_t7_paths( $node['children'] ?? array() );
				$mine     = array_values( array_filter( $children, static fn( string $p ): bool => str_contains( $p, $rand ) ) );
				assert_same( array( "health/t7-early-$rand", "health/t7-late-$rand" ), $mine, '게시된 것만, menu_order 순' );
				$late = array_values( array_filter( $node['children'], static fn( array $n ): bool => $n['path'] === "health/t7-late-$rand" ) )[0];
				assert_same( "T7 늦은 $rand", $late['title'], '제목' );
				assert_same( get_permalink( $ids['late'] ), $late['url'], '주소 = 고유주소' );
				assert_same( true, $late['public'], '공개' );
			} finally {
				foreach ( $ids as $id ) {
					wp_delete_post( $id, true );
				}
			}
		}
	);
} );

test( '초안을 게시하면 바로 다음 조회부터 트리에 나온다(저장해 둔 메뉴 없음)', function () {
	$rand = kplant_t7_rand();
	kplant_t7_with_hub(
		'esthetic',
		static function ( int $hub ) use ( $rand ): void {
			$id = kplant_t7_page( "t7-later-$rand", "T7 나중 $rand", $hub, 'draft', 990 );
			try {
				$before = kplant_t7_paths( kplant_t7_hub_node( Nav::tree(), 'esthetic' )['children'] ?? array() );
				assert_same( false, in_array( "esthetic/t7-later-$rand", $before, true ), '초안은 메뉴에 없음' );
				kplant_t7_as_admin( static fn() => wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ) ) );
				$after = kplant_t7_paths( kplant_t7_hub_node( Nav::tree(), 'esthetic' )['children'] ?? array() );
				assert_same( true, in_array( "esthetic/t7-later-$rand", $after, true ), '게시 뒤 메뉴에 있음' );
				kplant_t7_as_admin( static fn() => wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ) ) );
				$again = kplant_t7_paths( kplant_t7_hub_node( Nav::tree(), 'esthetic' )['children'] ?? array() );
				assert_same( false, in_array( "esthetic/t7-later-$rand", $again, true ), '다시 초안이면 메뉴에서 빠짐' );
			} finally {
				wp_delete_post( $id, true );
			}
		}
	);
} );

/** 고정 항목 목적지 열림 필터를 $open 으로 바꾼 채 $fn 실행(끝나면 필터 제거). */
function kplant_t7_with_routes( callable $open, callable $fn ): mixed {
	add_filter( 'kplant/nav/route_available', $open, 10, 2 );
	Nav::flush();
	try {
		return $fn();
	} finally {
		remove_filter( 'kplant/nav/route_available', $open, 10 );
		Nav::flush();
	}
}

/** 트리 전체에서 고정 항목(kind fixed) 경로. */
function kplant_t7_fixed_paths(): array {
	$out = array();
	foreach ( Nav::tree() as $hub ) {
		foreach ( $hub['children'] as $child ) {
			if ( 'fixed' === $child['kind'] ) {
				$out[] = $child['path'];
			}
		}
	}
	return $out;
}

// 수정 1 R03(코디네이터 Ruling): 목적지가 아직 없는 고정 항목은 메뉴에 내지 않는다. 브리프의 "고정 메뉴 3개 소속" 판정은 세 목적지를 모두 연 상태
// (Task 9·11 이 경로를 만든 뒤와 같음)에서 그대로 본다 — 뜻 유지.
test( '고정 메뉴 3개(목적지가 모두 열렸을 때) — 공지사항 /notices/ → 병원소개, 상담·예약 안내 /consult/ → 진료안내, 치아건강 칼럼 /columns/ → 건강정보(주소 계층과 별개, 하위 맨 끝)', function () {
	$expect = array(
		'about'  => array( 'notices', '공지사항' ),
		'guide'  => array( 'consult', '상담·예약 안내' ), // 수정 1차(2026-11-19): 상담 = 네이버/카카오 바로가기 안내 페이지
		'health' => array( 'columns', '치아건강 칼럼' ),
	);
	kplant_t7_with_routes(
		'__return_true',
		static function () use ( $expect ): void {
			foreach ( $expect as $hub_slug => list( $path, $title ) ) {
				kplant_t7_with_hub(
					$hub_slug,
					static function () use ( $hub_slug, $path, $title ): void {
						$node = kplant_t7_hub_node( Nav::tree(), $hub_slug );
						assert_same( true, null !== $node, "$hub_slug 허브 노드" );
						$last = end( $node['children'] );
						assert_same( $path, $last['path'], "$hub_slug 하위 마지막 = 고정 항목" );
						assert_same( $title, $last['title'], "$path 이름" );
						assert_same( 'fixed', $last['kind'], "$path 종류" );
						foreach ( Nav::tree() as $other ) {
							if ( $other['path'] !== $hub_slug ) {
								assert_same( false, in_array( $path, kplant_t7_paths( $other['children'] ), true ), "$path 는 $hub_slug 에만" );
							}
						}
					}
				);
			}
			assert_same( home_url( '/notices/' ), Nav::publicUrl( 'notices' ), '열린 공지 목록 주소(카테고리 목록 — Task 9 재작성)' );
			assert_same( home_url( '/columns/' ), Nav::publicUrl( 'columns' ), '열린 칼럼 목록 주소' );
			assert_same( true, Nav::isPublic( 'notices' ), '열린 공지 목록은 공개' );
		}
	);
} );

/**
 * Task 9 이후 Routes(kplant-core)가 kplant/nav/route_available 에 공지·칼럼 목록 열림(게시 글 1건 이상 — 코디네이터 ③)을 건다.
 * Nav 자체의 기본값(상담만 열림 — Task 7 수정 1 R03)은 그 필터를 잠시 뗀 채로 본다. 열린 뒤 동작은 routes.test.php.
 */
function kplant_t7_without_routes( callable $fn ): mixed {
	$cb       = array( \Kplant\Core\Routes::class, 'routeAvailable' );
	$priority = has_filter( 'kplant/nav/route_available', $cb );
	if ( false !== $priority ) {
		remove_filter( 'kplant/nav/route_available', $cb, $priority );
	}
	Nav::flush();
	try {
		return $fn();
	} finally {
		if ( false !== $priority ) {
			add_filter( 'kplant/nav/route_available', $cb, $priority, 2 );
		}
		Nav::flush();
	}
}

test( '목적지 열림 필터 kplant/nav/route_available 기본값 — 상담(/consult/)만 열림: 공지사항·치아건강 칼럼은 머리·드로어·바닥글이 쓰는 트리에 없고 목록 주소로 링크하지 않는다', function () {
	kplant_t7_without_routes(
		static function (): void {
			assert_same( true, Nav::routeAvailable( 'consult' ), '상담 기본 열림' );
			assert_same( false, Nav::routeAvailable( 'notices' ), '공지 목록 기본 닫힘(Task 9)' );
			assert_same( false, Nav::routeAvailable( '/columns/' ), '칼럼 목록 기본 닫힘(Task 9)' );
			kplant_t7_with_hub(
				'about',
				static function (): void {
					kplant_t7_with_hub(
						'health',
						static function (): void {
							$fixed = kplant_t7_fixed_paths();
							assert_same( false, in_array( 'notices', $fixed, true ), '공지사항 항목 없음' );
							assert_same( false, in_array( 'columns', $fixed, true ), '치아건강 칼럼 항목 없음' );
							assert_same( false, Nav::isPublic( 'notices' ), '닫힌 목록은 공개 아님' );
							assert_same( false, home_url( '/notices/' ) === Nav::publicUrl( 'notices' ), '닫힌 공지 목록 주소로 링크하지 않음' );
							assert_same( false, home_url( '/columns/' ) === Nav::publicUrl( 'columns' ), '닫힌 칼럼 목록 주소로 링크하지 않음' );
						}
					);
				}
			);
			kplant_t7_with_hub(
				'guide',
				static function (): void {
					assert_same( true, in_array( 'consult', kplant_t7_fixed_paths(), true ), '상담 항목은 있음' );
				}
			);
			// Task 9 가 공지 목록을 만들면 필터로 켠다 → 그 항목만 나온다.
			kplant_t7_with_routes(
				static fn( bool $open, string $path ): bool => $open || 'notices' === $path,
				static function (): void {
					kplant_t7_with_hub(
						'about',
						static function (): void {
							$fixed = kplant_t7_fixed_paths();
							assert_same( true, in_array( 'notices', $fixed, true ), '켜면 공지사항 나옴' );
							assert_same( false, in_array( 'columns', $fixed, true ), '칼럼은 그대로 없음' );
						}
					);
				}
			);
		}
	);
} );

test( '허브가 비공개여도 게시된 하위·고정 항목이 있으면 1차 열을 보이고, 허브 링크는 공개 목적지 규칙으로 홈', function () {
	$rand = kplant_t7_rand();
	kplant_t7_with_hub(
		'preserve',
		static function ( int $hub ) use ( $rand ): void {
			$child = kplant_t7_page( "t7-child-$rand", "T7 하위 $rand", $hub, 'publish', 990 );
			try {
				$node = kplant_t7_hub_node( Nav::tree(), 'preserve' );
				assert_same( true, null !== $node, '게시된 하위가 있는 비공개 허브도 열은 보임' );
				assert_same( false, $node['public'], '허브 자체는 비공개' );
				assert_same( home_url( '/' ), $node['url'], '비공개 허브 링크 → 홈' );
				assert_same( true, in_array( "preserve/t7-child-$rand", kplant_t7_paths( $node['children'] ), true ), '게시된 하위는 보임' );
			} finally {
				wp_delete_post( $child, true );
			}
			$empty = kplant_t7_hub_node( Nav::tree(), 'preserve' );
			$own   = array_values( array_filter( $empty['children'] ?? array(), static fn( array $n ): bool => 'fixed' !== $n['kind'] ) );
			assert_same( true, null === $empty || array() !== $own, '게시된 하위도 고정 항목도 없는 비공개 허브는 1차에 없음' );
		},
		'draft'
	);
} );

test( '공개 목적지 규칙 — 공개면 그 주소, 비공개면 1차 허브(공개일 때), 허브도 비공개면 홈', function () {
	$rand = kplant_t7_rand();
	kplant_t7_with_hub(
		'ortho',
		static function ( int $hub ) use ( $rand ): void {
			$pub   = kplant_t7_page( "t7-pub-$rand", "T7 공개 $rand", $hub, 'publish' );
			$draft = kplant_t7_page( "t7-hidden-$rand", "T7 숨김 $rand", $hub, 'draft' );
			try {
				assert_same( get_permalink( $pub ), Nav::publicUrl( "ortho/t7-pub-$rand" ), '공개 → 그 주소' );
				assert_same( get_permalink( $hub ), Nav::publicUrl( "ortho/t7-hidden-$rand" ), '비공개 → 허브' );
				assert_same( get_permalink( $hub ), Nav::publicUrl( "/ortho/t7-nowhere-$rand/" ), '없는 주소 → 허브' );
				assert_same( get_permalink( $pub ) . '#map', Nav::publicUrl( "ortho/t7-pub-$rand#map" ), '공개면 앵커 유지' );
				assert_same( get_permalink( $hub ), Nav::publicUrl( "ortho/t7-hidden-$rand#map" ), '대체되면 앵커 버림' );
				assert_same( true, Nav::isPublic( "ortho/t7-pub-$rand" ), 'isPublic 공개' );
				assert_same( false, Nav::isPublic( "ortho/t7-hidden-$rand" ), 'isPublic 초안' );
				kplant_t7_as_admin( static fn() => wp_update_post( array( 'ID' => $hub, 'post_status' => 'private' ) ) );
				assert_same( home_url( '/' ), Nav::publicUrl( "ortho/t7-hidden-$rand" ), '허브도 비공개 → 홈' );
				assert_same( home_url( '/' ), Nav::publicUrl( 'ortho' ), '비공개 허브 자체 → 홈' );
			} finally {
				kplant_t7_as_admin( static fn() => wp_update_post( array( 'ID' => $hub, 'post_status' => 'publish' ) ) );
				wp_delete_post( $pub, true );
				wp_delete_post( $draft, true );
			}
		}
	);
	assert_same( home_url( '/' ), Nav::publicUrl( '' ), '홈은 항상 공개' );
	assert_same( home_url( '/' ), Nav::publicUrl( "t7-no-hub-$rand" ), '허브 없는 비공개 → 홈' );
} );

test( '고정 항목 상담 — /consult/ 페이지가 비공개면 소속 허브(진료안내), 허브도 비공개면 홈', function () {
	$existing = get_page_by_path( 'consult', OBJECT, 'page' );
	$created  = 0;
	$before   = null;
	if ( $existing instanceof WP_Post ) {
		$before = $existing->post_status;
		$id     = (int) $existing->ID;
	} else {
		$id      = kplant_t7_page( 'consult', '상담·예약 안내', 0, 'draft' );
		$created = $id;
	}
	try {
		kplant_t7_as_admin( static fn() => wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ) ) );
		kplant_t7_with_hub(
			'guide',
			static function ( int $hub ): void {
				$fixed = array_values( array_filter( kplant_t7_hub_node( Nav::tree(), 'guide' )['children'], static fn( array $n ): bool => 'consult' === $n['path'] ) );
				assert_same( 1, count( $fixed ), '상담 항목 1개' );
				assert_same( get_permalink( $hub ), $fixed[0]['url'], '비공개 상담 → 진료안내 허브' );
				assert_same( false, $fixed[0]['public'], '비공개 표시' );
			}
		);
		kplant_t7_with_hub(
			'guide',
			static function (): void {
				assert_same( home_url( '/' ), Nav::publicUrl( 'consult', 'guide' ), '허브도 비공개 → 홈' );
			},
			'draft'
		);
		kplant_t7_as_admin( static fn() => wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ) ) );
		assert_same( get_permalink( $id ), Nav::publicUrl( 'consult', 'guide' ), '공개 상담 → 그 주소' );
		kplant_t7_with_hub(
			'guide',
			static function () use ( $id ): void {
				$s = Nav::section( $id );
				assert_same( 'guide', $s['hub']['path'] ?? null, '상담 페이지 구역 = 진료안내(메뉴 소속)' );
				assert_same( 'consult', $s['active'] ?? null, '활성 2차 = 상담' );
			}
		);
	} finally {
		if ( $created ) {
			wp_delete_post( $created, true );
		} elseif ( null !== $before ) {
			kplant_t7_as_admin( static fn() => wp_update_post( array( 'ID' => $id, 'post_status' => $before ) ) );
		}
	}
} );

test( '브레드크럼 — 홈 > 허브 > 현재(현재는 링크 표시만), 비공개 조상은 생략(화면·JSON-LD 같은 원천 — 수정 1 R04)', function () {
	$rand = kplant_t7_rand();
	kplant_t7_with_hub(
		'preserve', // 수정 1차: 발달·언어 허브 삭제 → 자연치아 허브를 빌린다
		static function ( int $hub ) use ( $rand ): void {
			$mid  = kplant_t7_page( "t7-mid-$rand", "T7 중간 $rand", $hub, 'draft' );
			$leaf = kplant_t7_page( "t7-leaf-$rand", "T7 끝 $rand", $mid, 'publish' );
			$two  = kplant_t7_page( "t7-two-$rand", "T7 둘째 $rand", $hub, 'publish' );
			try {
				$crumbs = Nav::breadcrumb( $two );
				assert_same( array( '홈', get_the_title( $hub ), "T7 둘째 $rand" ), array_column( $crumbs, 'title' ), '이름' );
				assert_same( array( home_url( '/' ), get_permalink( $hub ), get_permalink( $two ) ), array_column( $crumbs, 'url' ), '주소' );
				assert_same( array( false, false, true ), array_map( static fn( array $c ): bool => ! empty( $c['current'] ), $crumbs ), '현재 표시' );

				$deep = Nav::breadcrumb( $leaf );
				assert_same( array( '홈', get_the_title( $hub ), "T7 끝 $rand" ), array_column( $deep, 'title' ), '깊은 이름 — 초안 조상 생략' );
				assert_same( array( home_url( '/' ), get_permalink( $hub ), get_permalink( $leaf ) ), array_column( $deep, 'url' ), '깊은 주소' );
				assert_same( array( true, true, true ), array_column( $deep, 'public' ), '남은 항목은 모두 공개' );
			} finally {
				wp_delete_post( $leaf, true );
				wp_delete_post( $mid, true );
				wp_delete_post( $two, true );
			}
		}
	);
} );

test( '브레드크럼 — 허브가 비공개면 허브 항목을 생략(홈 링크로 바꾼 허브 이름을 남기지 않음): 홈 > 현재', function () {
	$rand = kplant_t7_rand();
	kplant_t7_with_hub(
		'esthetic',
		static function ( int $hub ) use ( $rand ): void {
			$leaf = kplant_t7_page( "t7-orphan-$rand", "T7 고아 $rand", $hub, 'publish' );
			try {
				$crumbs = Nav::breadcrumb( $leaf );
				assert_same( array( '홈', "T7 고아 $rand" ), array_column( $crumbs, 'title' ), '이름' );
				assert_same( array( home_url( '/' ), get_permalink( $leaf ) ), array_column( $crumbs, 'url' ), '주소' );
			} finally {
				wp_delete_post( $leaf, true );
			}
		},
		'draft'
	);
} );

test( '형제 이전/다음 — 같은 부모의 게시된 형제 menu_order 순, 초안 형제는 건너뜀, 끝에서는 없음', function () {
	$rand = kplant_t7_rand();
	kplant_t7_with_hub(
		'guide',
		static function ( int $hub ) use ( $rand ): void {
			$a = kplant_t7_page( "t7-sa-$rand", "T7 가 $rand", $hub, 'publish', 9001 );
			$b = kplant_t7_page( "t7-sb-$rand", "T7 나 $rand", $hub, 'draft', 9002 );
			$c = kplant_t7_page( "t7-sc-$rand", "T7 다 $rand", $hub, 'publish', 9003 );
			$d = kplant_t7_page( "t7-sd-$rand", "T7 라 $rand", $hub, 'publish', 9004 );
			try {
				$mid = Nav::siblings( $c );
				assert_same( get_permalink( $a ), $mid['prev']['url'] ?? null, '이전 = 초안 건너뛴 가' );
				assert_same( "T7 가 $rand", $mid['prev']['title'] ?? null, '이전 이름' );
				assert_same( get_permalink( $d ), $mid['next']['url'] ?? null, '다음 = 라' );
				assert_same( null, Nav::siblings( $d )['next'], '마지막은 다음 없음' );
				assert_same( array( 'prev' => null, 'next' => null ), Nav::siblings( $hub ), '최상위(허브)는 형제 이동 없음' );
			} finally {
				foreach ( array( $a, $b, $c, $d ) as $id ) {
					wp_delete_post( $id, true );
				}
			}
		}
	);
} );

test( '구역(section) — 페이지가 속한 1차 허브와 펼칠 2차 항목, 상담 페이지는 진료안내 구역', function () {
	$rand = kplant_t7_rand();
	kplant_t7_with_hub(
		'about',
		static function ( int $hub ) use ( $rand ): void {
			$mid  = kplant_t7_page( "t7-m-$rand", "T7 둘째 $rand", $hub, 'publish', 9100 );
			$leaf = kplant_t7_page( "t7-l-$rand", "T7 셋째 $rand", $mid, 'publish' );
			try {
				$s = Nav::section( $leaf );
				assert_same( 'about', $s['hub']['path'] ?? null, '허브' );
				assert_same( "about/t7-m-$rand", $s['active'] ?? null, '셋째 단계 → 2차 조상이 활성' );
				assert_same( "about/t7-m-$rand", Nav::section( $mid )['active'] ?? null, '2차 자신이 활성' );
				$own = Nav::section( $hub );
				assert_same( true, is_array( $own ) && array_key_exists( 'active', $own ) && null === $own['active'], '허브 자신은 활성 2차 없음' );
				assert_same( 'about', $own['hub']['path'] ?? null, '허브 자신의 구역' );
			} finally {
				wp_delete_post( $leaf, true );
				wp_delete_post( $mid, true );
			}
		}
	);
	$top = kplant_t7_page( "t7-solo-$rand", "T7 홀로 $rand" );
	try {
		assert_same( null, Nav::section( $top ), '허브 밖 최상위 페이지는 구역 없음' );
	} finally {
		wp_delete_post( $top, true );
	}
} );

test( '관련 페이지(Nav::related — 수정 3, 템플릿 kplant/related) = 같은 1차 허브의 게시된 하위(2차) 메뉴 순서 앞 3개, 자기 제외 — 초안·고정 항목·3단계 페이지는 없고, 3단계 페이지에서는 허브의 2차 앞 3개, 허브 밖 최상위 페이지는 빈 목록', function () {
	$rand = kplant_t7_rand();
	kplant_t7_with_hub(
		'preserve',
		static function ( int $hub ) use ( $rand ): void {
			$made = array();
			try {
				$a     = $made[] = kplant_t7_page( "t7r-a-$rand", "T7R 가 $rand", $hub, 'publish', -100 );
				$draft = $made[] = kplant_t7_page( "t7r-d-$rand", "T7R 초안 $rand", $hub, 'draft', -99 );
				$b     = $made[] = kplant_t7_page( "t7r-b-$rand", "T7R 나 $rand", $hub, 'publish', -98 );
				$c     = $made[] = kplant_t7_page( "t7r-c-$rand", "T7R 다 $rand", $hub, 'publish', -97 );
				$d     = $made[] = kplant_t7_page( "t7r-e-$rand", "T7R 라 $rand", $hub, 'publish', -96 );
				$leaf  = $made[] = kplant_t7_page( "t7r-l-$rand", "T7R 셋째 $rand", $b, 'publish' );
				$ids   = static fn( array $list ): array => array_column( $list, 'id' );
				assert_same( array( $b, $c, $d ), $ids( Nav::related( $a ) ), '첫째 — 자기 제외 앞 3개(초안 건너뜀)' );
				assert_same( array( $a, $b, $d ), $ids( Nav::related( $c ) ), '셋째 — 자기 제외 앞 3개' );
				assert_same( array( $a, $b, $c ), $ids( Nav::related( $leaf ) ), '3단계 페이지 — 허브의 2차 앞 3개(3단계 형제 없음)' );
				assert_same( array( $a, $b ), $ids( Nav::related( $c, 2 ) ), '최대 개수 인자' );
				assert_same( array( "T7R 나 $rand", get_permalink( $b ), "preserve/t7r-b-$rand" ), array( Nav::related( $a )[0]['title'], Nav::related( $a )[0]['url'], Nav::related( $a )[0]['path'] ), '항목 = 게시본 제목·주소·경로' );
				foreach ( Nav::related( $a, 50 ) as $p ) {
					assert_same( true, str_starts_with( $p['path'], 'preserve/' ) && $p['id'] > 0 && $p['id'] !== $draft, '고정 항목·초안 없음 ' . $p['path'] );
				}
			} finally {
				foreach ( array_reverse( $made ) as $id ) {
					wp_delete_post( $id, true );
				}
			}
		}
	);
	$top = kplant_t7_page( "t7r-solo-$rand", "T7R 홀로 $rand" );
	try {
		assert_same( array(), Nav::related( $top ), '허브 밖 최상위 페이지 — 빈 목록' );
	} finally {
		wp_delete_post( $top, true );
	}
} );

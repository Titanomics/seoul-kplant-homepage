<?php
/**
 * 통합 2 — Rank Math XML·HTML 사이트맵 캐시 끔(Crawl::register — 필터 rank_math/sitemap/enable_caching = false). `pnpm test:php`.
 *
 * 왜: Rank Math 1.0.282 는 저장 때 사이트맵 캐시를 비우는 Cache_Watcher 를 관리 화면·크론 요청에서만 만든다
 * (includes/modules/sitemap/class-sitemap.php:47 `if ( is_admin() || wp_doing_cron() ) new Cache_Watcher();`).
 * REST 저장 — 칼럼 자동 등록(columns/import, Task 12)·편집기 저장·그 저장 안의 허브 자동 공개(Task 9 Routes::syncHub) — 은 캐시를 비우지 않아,
 * 캐시가 한 번 데워지면 새 글·새로 공개된 허브가 사이트맵에 늦게(관리 화면 저장·설정 변경 전까지) 나온다(통합 2 전체 e2e crawl.spec:333 실측).
 * 캐시 판정은 Sitemap::is_cache_enabled()(class-sitemap.php:273 apply_filters( 'rank_math/sitemap/enable_caching', true ) — 요청마다 static 한 번).
 *
 * 이 시험: 이 요청(REST — Cache_Watcher 없음 = 운영 REST 저장과 같은 조건)에서 post·page 사이트맵 캐시를 낡은 값으로 데운 뒤
 * REST 로 칼럼 import·원장 하위 게시(허브 자동 공개) → Rank Math 가 그 주소로 보낼 사이트맵(Sitemap_XML::output 의 캐시 판정·생성 그대로 —
 * 보내기·die 만 뺌)에 새 칼럼·허브·하위 주소가 바로 있고 낡은 값이 없다.
 */

use Kplant\Core\Routes;
use RankMath\Sitemap\Cache as RmSitemapCache;
use RankMath\Sitemap\Sitemap as RmSitemap;
use RankMath\Sitemap\Sitemap_XML as RmSitemapXml;

/** Sitemap_XML::output() 의 판정 그대로: 캐시에 있으면 그 값(has_sitemap_in_cache), 없으면 build_sitemap(). 보내기·die 는 하지 않는다. */
$integ2_sitemap_served = static function ( string $type ): string {
	$ref = new ReflectionClass( RmSitemapXml::class );
	$xml = $ref->newInstanceWithoutConstructor();
	foreach ( array( 'type' => $type, 'cache' => new RmSitemapCache(), 'current_page' => 1 ) as $name => $value ) {
		$prop = $ref->getProperty( $name );
		$prop->setAccessible( true );
		$prop->setValue( $xml, $value );
	}
	$has = $ref->getMethod( 'has_sitemap_in_cache' );
	$has->setAccessible( true );
	if ( ! $has->invoke( $xml ) ) {
		$xml->build_sitemap();
	}
	$out = $ref->getProperty( 'sitemap' );
	$out->setAccessible( true );
	return (string) $out->getValue( $xml );
};

$integ2_as = static function ( string $login, callable $fn ) {
	$before = get_current_user_id();
	$user   = get_user_by( 'login', $login );
	assert_same( true, $user instanceof WP_User, "시험 계정 $login" );
	wp_set_current_user( $user->ID );
	try {
		return $fn();
	} finally {
		wp_set_current_user( $before );
	}
};

$integ2_rest = static function ( string $method, string $route, array $body ): WP_REST_Response {
	$req = new WP_REST_Request( $method, $route );
	$req->set_header( 'content-type', 'application/json' );
	$req->set_body( wp_json_encode( $body ) );
	return rest_ensure_response( rest_do_request( $req ) );
};

test(
	'통합 2 — 사이트맵 캐시 끔: 캐시를 낡은 값으로 데운 뒤 REST 칼럼 import·REST 하위 게시(허브 자동 공개) → post·page 사이트맵에 바로 있음(낡은 값 아님)',
	function () use ( $integ2_sitemap_served, $integ2_as, $integ2_rest ) {
		assert_same( true, class_exists( RmSitemapXml::class ) && class_exists( RmSitemapCache::class ), 'Rank Math 사이트맵 모듈' );
		assert_same( false, is_admin() || wp_doing_cron(), '재현 조건 — 관리 화면·크론 아님(Cache_Watcher 없음 = 운영 REST 저장과 같음)' );

		$rand  = strtolower( wp_generate_password( 8, false ) );
		$stale = static fn( string $t ): string => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<urlset><url><loc>https://stale.invalid/integ2-$t-$rand/</loc></url></urlset>";
		$cache = new RmSitemapCache();
		foreach ( array( 'post', 'page' ) as $t ) {
			$cache->store_sitemap( $t, 1, $stale( $t ) ); // 캐시 데우기(Rank Math 가 사이트맵 요청 때 쓰는 그 자리).
		}
		$made = array();
		try {
			// 칼럼 자동 등록(Task 12) — columnbot REST columns/import.
			$log_no = '7' . wp_rand( 10000000, 99999999 ) . wp_rand( 100, 999 );
			$res    = $integ2_as(
				'columnbot',
				static fn() => $integ2_rest(
					'POST',
					'/kplant/v1/columns/import',
					array(
						'logNo'       => $log_no,
						'title'       => "통합 2 사이트맵 칼럼 $rand",
						'contentHtml' => "<!-- wp:paragraph -->\n<p>통합 2 사이트맵 $rand</p>\n<!-- /wp:paragraph -->",
						'date'        => '2026-08-06T03:07:07.000Z',
						'mediaIds'    => array(),
					)
				)
			);
			assert_same( 201, $res->get_status(), 'columns/import 201' );
			$column = (int) $res->get_data()['id'];
			$made[] = $column;

			// 허브 자동 공개(Task 9) — 하위 없는 허브(자동 비공개) → 원장이 REST 로 하위 게시 → 허브 자동 게시.
			$hub = $integ2_as(
				'admin',
				static function () use ( $rand ): int {
					$id = wp_insert_post( array( 'post_type' => 'page', 'post_title' => "통합 2 허브 $rand", 'post_name' => "integ2-hub-$rand", 'post_status' => 'publish', 'page_template' => 'page-hub' ), true );
					assert_same( false, is_wp_error( $id ), '허브 만들기' );
					return (int) $id;
				}
			);
			$made[] = $hub;
			clean_post_cache( $hub );
			assert_same( 'private', get_post_status( $hub ), '하위 없음 → 자동 비공개' );
			$kid = $integ2_as( 'director1', static fn() => $integ2_rest( 'POST', '/wp/v2/pages', array( 'title' => "통합 2 하위 $rand", 'slug' => 'k1', 'parent' => $hub, 'status' => 'publish', 'content' => "<!-- wp:paragraph -->\n<p>통합 2 하위 $rand</p>\n<!-- /wp:paragraph -->" ) ) );
			assert_same( 201, $kid->get_status(), '원장 REST 하위 게시' );
			$made[] = (int) $kid->get_data()['id'];
			clean_post_cache( $hub );
			assert_same( 'publish', get_post_status( $hub ), '하위 게시 → 허브 자동 게시' );
			assert_same( '', (string) get_post_meta( $hub, Routes::HUB_WAITING, true ), '자동 비공개 표식 지움' );

			$post_xml = $integ2_sitemap_served( 'post' );
			$page_xml = $integ2_sitemap_served( 'page' );
			assert_same( false, str_contains( $post_xml, 'stale.invalid' ), 'post 사이트맵 = 낡은 캐시 아님' );
			assert_same( false, str_contains( $page_xml, 'stale.invalid' ), 'page 사이트맵 = 낡은 캐시 아님' );
			assert_same( true, str_contains( $post_xml, '<loc>' . get_permalink( $column ) . '</loc>' ), 'post 사이트맵에 REST 로 들어온 칼럼 ' . get_permalink( $column ) );
			assert_same( true, str_contains( $page_xml, '<loc>' . get_permalink( $hub ) . '</loc>' ), 'page 사이트맵에 자동 공개된 허브 ' . get_permalink( $hub ) );
			assert_same( true, str_contains( $page_xml, '<loc>' . get_permalink( $made[2] ) . '</loc>' ), 'page 사이트맵에 하위 ' . get_permalink( $made[2] ) );
			assert_same( false, RmSitemap::is_cache_enabled(), 'Rank Math 사이트맵 캐시 끔(rank_math/sitemap/enable_caching — XML·HTML 사이트맵 같은 판정)' );
		} finally {
			foreach ( array_reverse( $made ) as $id ) {
				wp_delete_post( $id, true );
			}
			RmSitemapCache::invalidate_storage(); // 데운 시험 캐시 지움(파일·전이 값).
		}
	}
);

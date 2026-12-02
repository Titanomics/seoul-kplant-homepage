<?php
/**
 * Title: 홈 — 히어로(사진 + 병원 이름·슬로건·사실 3개·버튼)
 * Slug: kplant/home-hero
 * Categories: kplant
 * Inserter: no
 * Description: 글자 이미지 없이 HTML 글자. 첫 줄 = H1(병원 이름), 다음 = 병원 정의 한 문장(kplant/clinic-definition — config/clinic.php). 슬로건 = 기존 홈페이지 진료 철학 제목. 사진 = 원내 대기실(기존 홈페이지 둘러보기).
 */

defined( 'ABSPATH' ) || exit;
$kplant_img = esc_url( get_theme_file_uri( 'assets/img/interior/interior-05.webp' ) );
?>
<!-- wp:group {"tagName":"section","className":"kplant-section kplant-home-hero","layout":{"type":"default"}} -->
<section class="wp-block-group kplant-section kplant-home-hero"><!-- wp:group {"tagName":"div","className":"kplant-hero","layout":{"type":"default"}} -->
<div class="wp-block-group kplant-hero"><!-- wp:group {"tagName":"div","className":"kplant-hero__text","layout":{"type":"default"}} -->
<div class="wp-block-group kplant-hero__text"><!-- wp:heading {"level":1,"className":"kplant-hero__title"} -->
<h1 class="wp-block-heading kplant-hero__title">서울케이플란트치과</h1>
<!-- /wp:heading -->

<!-- wp:kplant/clinic-definition /-->

<!-- wp:paragraph {"className":"kplant-hero__lead"} -->
<p class="kplant-hero__lead">내 가족의 치료를 믿고 맡길 수 있는 치과가 되겠습니다</p>
<!-- /wp:paragraph -->

<!-- wp:group {"tagName":"div","className":"kplant-hero__facts","layout":{"type":"default"}} -->
<div class="wp-block-group kplant-hero__facts"><!-- wp:kplant/topbar-note /-->

<!-- wp:paragraph -->
<p>통합치의학과·치과보존과·치과교정과 전문의 진료</p>
<!-- /wp:paragraph -->

<!-- wp:paragraph -->
<p>인천1호선 작전역 4번 출구 도보 약 5분</p>
<!-- /wp:paragraph --></div>
<!-- /wp:group -->

<!-- wp:kplant/cta {"variant":"hero"} /--></div>
<!-- /wp:group -->

<!-- wp:image {"sizeSlug":"full","linkDestination":"none","className":"kplant-hero__media"} -->
<figure class="wp-block-image size-full kplant-hero__media"><img src="<?php echo $kplant_img; // phpcs:ignore WordPress.Security.EscapeOutput -- esc_url 위 ?>" alt="서울케이플란트치과 2층 임플란트센터 대기실과 접수 데스크"/></figure>
<!-- /wp:image --></div>
<!-- /wp:group --></section>
<!-- /wp:group -->

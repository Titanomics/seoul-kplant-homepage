<?php
/**
 * Title: 홈 — 원내 사진(둘러보기)
 * Slug: kplant/home-tour
 * Categories: kplant
 * Inserter: no
 * Description: 기존 홈페이지 둘러보기 사진(웹용 사본 — materials/web/approved.json). 가로 스크롤은 목록 상자 안에서만.
 */

defined( 'ABSPATH' ) || exit;
$kplant_tour = array(
	array( 'interior/interior-01.webp', '2층 임플란트센터 데스크' ),
	array( 'interior/interior-05.webp', '2층 임플란트센터 대기실' ),
	array( 'interior/interior-08.webp', '2층 임플란트센터 복도' ),
	array( 'interior/interior-16.webp', '2층 임플란트센터 진료실' ),
	array( 'interior/interior-14.webp', '2층 임플란트센터 수술실' ),
	array( 'interior/interior-06.webp', '2층 통합진료센터 진료실' ),
	array( 'interior/interior-13.webp', '3층 치아교정센터 대기실' ),
	array( 'interior/interior-07.webp', '3층 치아교정센터 진료실' ),
);
?>
<!-- wp:group {"tagName":"section","className":"kplant-section kplant-home-tour","layout":{"type":"default"}} -->
<section class="wp-block-group kplant-section kplant-home-tour"><!-- wp:group {"tagName":"div","className":"kplant-section__inner","layout":{"type":"default"}} -->
<div class="wp-block-group kplant-section__inner"><!-- wp:heading -->
<h2 class="wp-block-heading">서울케이플란트치과 둘러보기</h2>
<!-- /wp:heading -->

<!-- wp:group {"tagName":"div","className":"kplant-tour","layout":{"type":"default"}} -->
<div class="wp-block-group kplant-tour">
<?php foreach ( $kplant_tour as list( $kplant_file, $kplant_alt ) ) : ?>
<!-- wp:image {"sizeSlug":"full","linkDestination":"none","className":"kplant-tour__item"} -->
<figure class="wp-block-image size-full kplant-tour__item"><img src="<?php echo esc_url( get_theme_file_uri( 'assets/img/' . $kplant_file ) ); ?>" alt="<?php echo esc_attr( $kplant_alt ); ?>"/></figure>
<!-- /wp:image -->
<?php endforeach; ?>
</div>
<!-- /wp:group -->

<!-- wp:kplant/link {"path":"about/tour","label":"병원 둘러보기"} /--></div>
<!-- /wp:group --></section>
<!-- /wp:group -->

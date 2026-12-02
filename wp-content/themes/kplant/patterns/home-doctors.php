<?php
/**
 * Title: 홈 — 의료진
 * Slug: kplant/home-doctors
 * Categories: kplant
 * Inserter: no
 * Description: 원장 3명(이름·직함·전문의 과목·학력 — 기존 홈페이지 의료진 소개 표기 그대로). 자세한 이력은 원장별 페이지.
 */

defined( 'ABSPATH' ) || exit;
?>
<!-- wp:group {"tagName":"section","className":"kplant-section kplant-home-doctors","layout":{"type":"default"}} -->
<section class="wp-block-group kplant-section kplant-home-doctors"><!-- wp:group {"tagName":"div","className":"kplant-section__inner","layout":{"type":"default"}} -->
<div class="wp-block-group kplant-section__inner"><!-- wp:heading -->
<h2 class="wp-block-heading">의료진</h2>
<!-- /wp:heading -->

<!-- wp:group {"tagName":"div","className":"kplant-doctors","layout":{"type":"default"}} -->
<div class="wp-block-group kplant-doctors"><!-- wp:group {"tagName":"div","className":"kplant-doctor","layout":{"type":"default"}} -->
<div class="wp-block-group kplant-doctor"><!-- wp:image {"sizeSlug":"full","linkDestination":"none","className":"kplant-doctor__photo"} -->
<figure class="wp-block-image size-full kplant-doctor__photo"><img src="<?php echo esc_url( get_theme_file_uri( 'assets/img/doctors/kang-insik.webp' ) ); ?>" alt="강인식 대표원장"/></figure>
<!-- /wp:image -->

<!-- wp:group {"tagName":"div","className":"kplant-doctor__text","layout":{"type":"default"}} -->
<div class="wp-block-group kplant-doctor__text"><!-- wp:paragraph {"className":"kplant-doctor__role"} -->
<p class="kplant-doctor__role">대표원장</p>
<!-- /wp:paragraph -->

<!-- wp:heading {"level":3,"className":"kplant-doctor__name"} -->
<h3 class="wp-block-heading kplant-doctor__name">강인식</h3>
<!-- /wp:heading -->

<!-- wp:list {"className":"kplant-doctor__creds"} -->
<ul class="wp-block-list kplant-doctor__creds"><!-- wp:list-item -->
<li>통합치의학과 전문의</li>
<!-- /wp:list-item -->

<!-- wp:list-item -->
<li>연세대학교 치과대학 영상치의학 박사 과정수료</li>
<!-- /wp:list-item --></ul>
<!-- /wp:list -->

<!-- wp:kplant/link {"path":"about/doctors/kang-insik","label":"강인식 대표원장 소개"} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group -->

<!-- wp:group {"tagName":"div","className":"kplant-doctor","layout":{"type":"default"}} -->
<div class="wp-block-group kplant-doctor"><!-- wp:image {"sizeSlug":"full","linkDestination":"none","className":"kplant-doctor__photo"} -->
<figure class="wp-block-image size-full kplant-doctor__photo"><img src="<?php echo esc_url( get_theme_file_uri( 'assets/img/doctors/son-jihyun.webp' ) ); ?>" alt="손지현 원장"/></figure>
<!-- /wp:image -->

<!-- wp:group {"tagName":"div","className":"kplant-doctor__text","layout":{"type":"default"}} -->
<div class="wp-block-group kplant-doctor__text"><!-- wp:paragraph {"className":"kplant-doctor__role"} -->
<p class="kplant-doctor__role">원장</p>
<!-- /wp:paragraph -->

<!-- wp:heading {"level":3,"className":"kplant-doctor__name"} -->
<h3 class="wp-block-heading kplant-doctor__name">손지현</h3>
<!-- /wp:heading -->

<!-- wp:list {"className":"kplant-doctor__creds"} -->
<ul class="wp-block-list kplant-doctor__creds"><!-- wp:list-item -->
<li>치과보존과 전문의</li>
<!-- /wp:list-item -->

<!-- wp:list-item -->
<li>서울대학교 치과대학 치과보존학 박사과정 수료</li>
<!-- /wp:list-item --></ul>
<!-- /wp:list -->

<!-- wp:kplant/link {"path":"about/doctors/son-jihyun","label":"손지현 원장 소개"} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group -->

<!-- wp:group {"tagName":"div","className":"kplant-doctor","layout":{"type":"default"}} -->
<div class="wp-block-group kplant-doctor"><!-- wp:image {"sizeSlug":"full","linkDestination":"none","className":"kplant-doctor__photo"} -->
<figure class="wp-block-image size-full kplant-doctor__photo"><img src="<?php echo esc_url( get_theme_file_uri( 'assets/img/doctors/kim-hyerin.webp' ) ); ?>" alt="김혜린 원장"/></figure>
<!-- /wp:image -->

<!-- wp:group {"tagName":"div","className":"kplant-doctor__text","layout":{"type":"default"}} -->
<div class="wp-block-group kplant-doctor__text"><!-- wp:paragraph {"className":"kplant-doctor__role"} -->
<p class="kplant-doctor__role">원장</p>
<!-- /wp:paragraph -->

<!-- wp:heading {"level":3,"className":"kplant-doctor__name"} -->
<h3 class="wp-block-heading kplant-doctor__name">김혜린</h3>
<!-- /wp:heading -->

<!-- wp:list {"className":"kplant-doctor__creds"} -->
<ul class="wp-block-list kplant-doctor__creds"><!-- wp:list-item -->
<li>치과교정과 전문의</li>
<!-- /wp:list-item -->

<!-- wp:list-item -->
<li>경희대학교 치의학대학원 석사과정 졸업</li>
<!-- /wp:list-item --></ul>
<!-- /wp:list -->

<!-- wp:kplant/link {"path":"about/doctors/kim-hyerin","label":"김혜린 원장 소개"} /--></div>
<!-- /wp:group --></div>
<!-- /wp:group --></div>
<!-- /wp:group --></div>
<!-- /wp:group --></section>
<!-- /wp:group -->

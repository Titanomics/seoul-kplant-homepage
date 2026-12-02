<?php
/**
 * Title: 홈 — 오늘 진료·진료시간
 * Slug: kplant/home-hours
 * Categories: kplant
 * Inserter: no
 * Description: 진료시간 설정에서 계산하는 블록(kplant/today-bar·kplant/hours-table)만 쓴다 — 시간을 글로 다시 쓰지 않는다.
 */

defined( 'ABSPATH' ) || exit;
?>
<!-- wp:group {"tagName":"section","className":"kplant-section kplant-home-hours is-tint","layout":{"type":"default"}} -->
<section class="wp-block-group kplant-section kplant-home-hours is-tint"><!-- wp:group {"tagName":"div","className":"kplant-section__inner","layout":{"type":"default"}} -->
<div class="wp-block-group kplant-section__inner"><!-- wp:heading -->
<h2 class="wp-block-heading">오늘 진료·진료시간</h2>
<!-- /wp:heading -->

<!-- wp:group {"tagName":"div","className":"kplant-hours-grid","layout":{"type":"default"}} -->
<div class="wp-block-group kplant-hours-grid"><!-- wp:group {"tagName":"div","className":"kplant-hours-today","layout":{"type":"default"}} -->
<div class="wp-block-group kplant-hours-today"><!-- wp:paragraph {"className":"kplant-eyebrow"} -->
<p class="kplant-eyebrow">오늘</p>
<!-- /wp:paragraph -->

<!-- wp:kplant/today-bar /-->

<!-- wp:kplant/cta {"variant":"inline"} /-->

<!-- wp:kplant/link {"path":"guide/hours","label":"진료시간·오시는 길·주차 자세히"} /--></div>
<!-- /wp:group -->

<!-- wp:kplant/hours-table /--></div>
<!-- /wp:group --></div>
<!-- /wp:group --></section>
<!-- /wp:group -->

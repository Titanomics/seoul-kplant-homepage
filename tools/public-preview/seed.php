<?php
// Fresh preview only: no database dump, test accounts, example posts, or saved credentials.
require_once '/wordpress/wp-load.php';
global $wpdb;
$admin = get_user_by( 'login', 'admin' );
if ( ! $admin ) { throw new RuntimeException( 'Fresh Playground admin is required' ); }
wp_set_current_user( $admin->ID );
foreach ( get_posts( array( 'post_type' => 'any', 'post_status' => 'any', 'numberposts' => -1 ) ) as $post ) { wp_delete_post( $post->ID, true ); }
foreach ( get_comments( array( 'status' => 'all' ) ) as $comment ) { wp_delete_comment( $comment->comment_ID, true ); }
$settings = json_decode( file_get_contents( __DIR__ . '/rank-math-settings.json' ), true );
$modules = array_diff( (array) get_option( 'rank_math_modules', array() ), $settings['modules']['off'] );
update_option( 'rank_math_modules', array_values( array_unique( array_merge( $modules, $settings['modules']['on'] ) ) ) );
foreach ( array( 'general', 'titles', 'sitemap' ) as $group ) {
    update_option( 'rank-math-options-' . $group, array_merge( (array) get_option( 'rank-math-options-' . $group, array() ), $settings[$group] ) );
}
$pages = json_decode( file_get_contents( __DIR__ . '/pages.json' ), true );
usort( $pages, static fn( $a, $b ) => substr_count( $a['path'], '/' ) <=> substr_count( $b['path'], '/' ) );
$ids = array();
foreach ( $pages as $p ) {
    $html = str_replace( 'https://theme.invalid/kplant', untrailingslashit( get_stylesheet_directory_uri() ), $p['html'] );
    if ( 'guide/hours' === $p['path'] ) {
        $html = "<!-- wp:kplant/today-bar /-->\n" . $html . "\n<!-- wp:heading {\"anchor\":\"map\"} --><h2 class=\"wp-block-heading\" id=\"map\">오시는 길</h2><!-- /wp:heading --><!-- wp:kplant/location /-->";
    }
    if ( in_array( $p['path'], array( 'about/tour', 'about/equipment' ), true ) ) {
        $folder = 'about/tour' === $p['path'] ? 'interior' : 'equipment';
        foreach ( glob( get_stylesheet_directory() . '/assets/img/' . $folder . '/*' ) as $image ) {
            $url = get_stylesheet_directory_uri() . '/assets/img/' . $folder . '/' . basename( $image );
            $html .= "\n" . '<!-- wp:image {"sizeSlug":"full","linkDestination":"none"} --><figure class="wp-block-image size-full"><img src="' . esc_url( $url ) . '" alt="' . esc_attr( $p['title'] ) . '"/></figure><!-- /wp:image -->';
        }
    }
    $id = wp_insert_post( wp_slash( array(
        'post_type' => 'page', 'post_status' => 'publish', 'post_title' => $p['title'],
        'post_name' => basename( $p['path'] ), 'post_parent' => $p['parent'] ? $ids[$p['parent']] : 0,
        'menu_order' => $p['menu_order'], 'post_content' => $html, 'page_template' => $p['template'],
    ) ), true );
    if ( is_wp_error( $id ) ) { throw new RuntimeException( $p['path'] . ': ' . $id->get_error_message() ); }
    $ids[$p['path']] = $id;
    foreach ( $p['meta'] as $key => $value ) { update_post_meta( $id, $key, $value ); }
    if ( 'clinic' === ( $p['kind'] ?? '' ) ) { update_post_meta( $id, 'kplant_kind', 'clinic' ); }
    if ( 'publish' !== get_post_status( $id ) && 'page-hub' !== $p['template'] ) {
        throw new RuntimeException( 'Page was not published: ' . $p['path'] . ' ' . wp_json_encode( get_post_meta( $id, 'kplant_publish_blocked', true ) ) );
    }
}
update_option( 'kplant_consult_links', array( 'naver_booking' => 'https://booking.naver.com/booking/13/bizes/1627519', 'naver_talk' => '', 'kakao_channel' => 'https://pf.kakao.com/_qNyMX' ) );
update_option( 'blog_public', '0' );
update_option( 'cron', array() );
update_option( 'default_comment_status', 'closed' );
update_option( 'default_ping_status', 'closed' );
Kplant\Core\Routes::syncAllHubs();
flush_rewrite_rules();
// Disable the hosted Playground's default admin auto-login and default password.
wp_set_password( wp_generate_password( 64, true, true ), $admin->ID );
$wpdb->update( $wpdb->users, array( 'user_login' => 'preview-' . wp_generate_password( 20, false ), 'user_email' => '', 'user_activation_key' => '' ), array( 'ID' => $admin->ID ) );
delete_user_meta( $admin->ID, 'session_tokens' );
delete_user_meta( $admin->ID, '_application_passwords' );
wp_set_current_user( 0 );
wp_cache_flush();
$guard = <<<'PHP'
<?php
// Preview only. Visitors cannot log in, submit information, or trigger scheduled work.
add_filter( 'wp_robots', static function( $robots ) { return array( 'noindex' => true, 'nofollow' => true, 'noarchive' => true ); }, PHP_INT_MAX );
add_filter( 'rank_math/frontend/robots', static function( $robots ) { return array( 'index' => 'noindex', 'follow' => 'nofollow', 'archive' => 'noarchive' ); }, PHP_INT_MAX );
add_filter( 'robots_txt', static fn() => "User-agent: *\nDisallow: /\n", PHP_INT_MAX );
add_action( 'send_headers', static function() { header( 'X-Robots-Tag: noindex, nofollow, noarchive' ); } );
add_filter( 'show_admin_bar', '__return_false' );
add_filter( 'pre_wp_mail', '__return_false' );
add_filter( 'pre_option_blog_public', static fn() => '0' );
add_filter( 'pre_option_cron', static fn() => array() );
add_action( 'init', static function() {
    if ( is_admin() || in_array( $GLOBALS['pagenow'] ?? '', array( 'wp-login.php', 'wp-signup.php', 'wp-cron.php' ), true ) ) {
        status_header( 403 ); exit( '방문자용 홈페이지 미리보기입니다.' );
    }
}, -999 );
PHP;
if ( ! is_dir( WPMU_PLUGIN_DIR ) ) { mkdir( WPMU_PLUGIN_DIR, 0777, true ); }
file_put_contents( WPMU_PLUGIN_DIR . '/kplant-public-preview.php', $guard );
echo wp_json_encode( array( 'preview_pages' => count( $ids ), 'posts' => wp_count_posts()->publish, 'blog_public' => get_option( 'blog_public' ), 'default_admin_exists' => (bool) get_user_by( 'login', 'admin' ) ) );

<?php
/**
 * Minimal WordPress stand-ins, so the package can be tested without WordPress.
 */

// Before the autoloader, which loads src/functions.php and its ABSPATH check.
define( 'ABSPATH', '/srv/www/' );

require dirname( __DIR__ ) . '/vendor/autoload.php';

define( 'WP_CONTENT_DIR', '/srv/www/wp-content' );
define( 'WP_PLUGIN_DIR', '/srv/www/wp-content/plugins' );

$GLOBALS['wp_stub'] = [];

function wp_stub_reset(): void {
    $GLOBALS['wp_stub'] = [ 'scripts' => [], 'styles' => [], 'enqueued' => [], 'filters' => [] ];
}
wp_stub_reset();

function wp_register_script( $handle, $src, $deps = [], $ver = false, $args = [] ) {
    $GLOBALS['wp_stub']['scripts'][ $handle ] = compact( 'src', 'deps', 'ver', 'args' );
    return true;
}
function wp_register_style( $handle, $src, $deps = [], $ver = false, $media = 'all' ) {
    $GLOBALS['wp_stub']['styles'][ $handle ] = compact( 'src', 'deps', 'ver', 'media' );
    return true;
}
function wp_enqueue_script( $handle ) {
    $GLOBALS['wp_stub']['enqueued'][] = 'script:' . $handle;
}
function wp_enqueue_style( $handle ) {
    $GLOBALS['wp_stub']['enqueued'][] = 'style:' . $handle;
}
function wp_script_is( $handle, $status = 'enqueued' ) {
    return isset( $GLOBALS['wp_stub']['scripts'][ $handle ] );
}
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
    $GLOBALS['wp_stub']['filters'][ $hook ][] = $callback;
    return true;
}
function esc_html( $text ) {
    return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}
function plugins_url( $path = '' ) {
    return 'https://example.test/wp-content/plugins/' . ltrim( $path, '/' );
}
function content_url( $path = '' ) {
    return 'https://example.test/wp-content/' . ltrim( $path, '/' );
}
function site_url( $path = '' ) {
    return 'https://example.test/' . ltrim( $path, '/' );
}

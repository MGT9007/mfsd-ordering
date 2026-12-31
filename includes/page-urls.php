<?php
/**
 * Week-free page addresses (#27 spec v1.5.0 section 6, Page URLs).
 * - mfsd_get_task_page_url(): a task's page from its Task Order row, so tasks can move between weeks.
 * - When a page (or a parent page) moves, its old address is remembered and answered with a 301,
 *   and any Task Order page address pointing at it follows the move.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

const MFSD_ORDERING_MOVES_OPT = 'mfsd_ordering_moved_pages';

/**
 * Absolute page address for a task. Task Order page_url first, else $fallback_path (the plugin's
 * old constant), else ''. With $student_id, adds ?student_id= for parent links.
 */
function mfsd_get_task_page_url( $task_slug, $fallback_path = '', $student_id = 0 ) {
    global $wpdb;
    static $cache = [];
    if ( ! array_key_exists( $task_slug, $cache ) ) {
        $cache[ $task_slug ] = function_exists( 'mfsd_ordering_schema_ok' ) && mfsd_ordering_schema_ok()
            ? (string) $wpdb->get_var( $wpdb->prepare( "SELECT page_url FROM {$wpdb->prefix}mfsd_task_order WHERE task_slug = %s ORDER BY active DESC, id ASC LIMIT 1", $task_slug ) )
            : '';
    }
    $url = MFSD_Page_Moves::task_url( $cache[ $task_slug ], (string) $fallback_path, home_url( '/' ) );
    if ( $url !== '' && (int) $student_id > 0 ) $url = add_query_arg( 'student_id', (int) $student_id, $url );
    return $url;
}

/** Every active task that has a page address in the Task Order: [ task_slug => absolute URL ]. One query per request. */
function mfsd_get_task_page_urls() {
    global $wpdb;
    if ( ! function_exists( 'mfsd_ordering_schema_ok' ) || ! mfsd_ordering_schema_ok() ) return [];
    if ( ! isset( $GLOBALS['mfsd_ordering_cache'] ) ) mfsd_ordering_reset_cache();
    if ( isset( $GLOBALS['mfsd_ordering_cache']['page_urls'] ) ) return $GLOBALS['mfsd_ordering_cache']['page_urls'];
    $out = [];
    foreach ( (array) $wpdb->get_results( "SELECT task_slug, page_url FROM {$wpdb->prefix}mfsd_task_order WHERE active = 1 AND page_url IS NOT NULL AND page_url <> '' ORDER BY sequence_order ASC" ) as $r ) {
        $out[ $r->task_slug ] = MFSD_Page_Moves::task_url( (string) $r->page_url, '', home_url( '/' ) );
    }
    return $GLOBALS['mfsd_ordering_cache']['page_urls'] = $out;
}

/** post_updated: remember a moved page's old address (and its child pages'), and keep page_url in step. */
function mfsd_ordering_page_moved( $post_id, $after, $before ) {
    if ( ! $after || ! $before || $after->post_type !== 'page' || $after->post_status !== 'publish' || $before->post_status !== 'publish' ) return;
    if ( $after->post_name === $before->post_name && (int) $after->post_parent === (int) $before->post_parent ) return;

    $old = MFSD_Page_Moves::path( (string) get_permalink( $before ) );
    $new = MFSD_Page_Moves::path( (string) get_permalink( (int) $post_id ) );
    if ( $old === $new || $old === '/' ) return;

    $map  = (array) get_option( MFSD_ORDERING_MOVES_OPT, [] );
    $moves = [ [ $old, $new, (int) $post_id ] ];
    foreach ( (array) get_pages( [ 'child_of' => (int) $post_id, 'post_status' => 'publish' ] ) as $child ) {
        $c_new = MFSD_Page_Moves::path( (string) get_permalink( (int) $child->ID ) );
        if ( strpos( $c_new, $new ) !== 0 ) continue;
        $moves[] = [ $old . substr( $c_new, strlen( $new ) ), $c_new, (int) $child->ID ];
    }
    global $wpdb;
    foreach ( $moves as [ $o, $n, $id ] ) {
        $map = MFSD_Page_Moves::record( $map, $o, $n, $id );
        $wpdb->update( "{$wpdb->prefix}mfsd_task_order", [ 'page_url' => $n ], [ 'page_url' => $o ] );
    }
    update_option( MFSD_ORDERING_MOVES_OPT, $map, false );
    unset( $GLOBALS['mfsd_ordering_cache']['page_urls'] );
}
add_action( 'post_updated', 'mfsd_ordering_page_moved', 10, 3 );

/** 301 an old task page address to where the page lives now (keeps ?student_id= and other query args). */
function mfsd_ordering_redirect_moved() {
    if ( ! is_404() ) return;
    $uri = (string) ( $_SERVER['REQUEST_URI'] ?? '' );
    $id  = MFSD_Page_Moves::lookup( (array) get_option( MFSD_ORDERING_MOVES_OPT, [] ), $uri );
    if ( ! $id || get_post_status( $id ) !== 'publish' ) return;
    $to = get_permalink( $id );
    if ( ! $to ) return;
    $qs = (string) parse_url( $uri, PHP_URL_QUERY );
    wp_safe_redirect( $qs !== '' ? $to . ( strpos( $to, '?' ) === false ? '?' : '&' ) . $qs : $to, 301 );
    exit;
}
add_action( 'template_redirect', 'mfsd_ordering_redirect_moved', 1 );

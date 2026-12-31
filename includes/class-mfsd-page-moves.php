<?php
/**
 * MFSD_Page_Moves — pure rules for week-free page addresses (#27 spec v1.5.0 section 6).
 * A task's page address comes from its Task Order row (page_url). When a page moves,
 * its old address is remembered and answered with a 301, so links in sent emails keep working.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class MFSD_Page_Moves {

    const CAP = 500;

    /** URL or path → "/a/b/" (no host, no query, one leading and one trailing slash). */
    public static function path( string $url ): string {
        $p = (string) parse_url( $url, PHP_URL_PATH );
        if ( $p === '' && $url !== '' && strpos( $url, '://' ) === false ) $p = strtok( $url, '?#' );
        $p = '/' . trim( preg_replace( '#/+#', '/', $p ), '/' ) . '/';
        return $p === '//' ? '/' : $p;
    }

    /** Remember that $old now lives at page $post_id. Moving back to an old address forgets it. */
    public static function record( array $map, string $old, string $new, int $post_id ): array {
        $old = self::path( $old ); $new = self::path( $new );
        if ( $old === $new ) return $map;
        unset( $map[ $new ] );          // the page lives there again: never redirect away from it
        unset( $map[ $old ] );          // re-add at the end (newest)
        $map[ $old ] = $post_id;
        while ( count( $map ) > self::CAP ) array_shift( $map );
        return $map;
    }

    public static function lookup( array $map, string $url ): ?int {
        $p = self::path( $url );
        return isset( $map[ $p ] ) ? (int) $map[ $p ] : null;
    }

    /** Absolute page address: the Task Order's page_url, else the plugin's own fallback path, else ''. */
    public static function task_url( string $page_url, string $fallback_path, string $home ): string {
        $u = trim( $page_url ) !== '' ? trim( $page_url ) : trim( $fallback_path );
        if ( $u === '' ) return '';
        if ( preg_match( '#^https?://#i', $u ) ) return $u;
        return rtrim( $home, '/' ) . '/' . ltrim( $u, '/' );
    }
}

<?php
/** Week-free page addresses and 301s for moved pages (#27 spec v1.5.0 section 6, Page URLs). */
require_once __DIR__ . '/../includes/class-mfsd-page-moves.php';
$M = 'MFSD_Page_Moves';

// ── Path normalising ───────────────────────────────────────
t_eq( '/my-future-self-foundation-course/week-2/dream-life/', $M::path( 'https://myfutureself.academy/my-future-self-foundation-course/week-2/dream-life/?student_id=5' ), 'full URL → path, query dropped' );
t_eq( '/a/b/', $M::path( '/a/b' ), 'trailing slash added' );
t_eq( '/a/b/', $M::path( 'a/b/' ), 'leading slash added' );
t_eq( '/', $M::path( '' ), 'empty → root' );
t_eq( '/a/b/', $M::path( '/a//b/' ), 'double slashes collapsed' );

// ── Recording moves ────────────────────────────────────────
$map = $M::record( [], '/course/week-2/dream-life/', '/course/dream-life/', 147 );
t_eq( [ '/course/week-2/dream-life/' => 147 ], $map, 'old address → page ID' );
$map = $M::record( $map, '/course/dream-life/', '/course/week-4/dream-life/', 147 );
t_eq( 147, $map['/course/dream-life/'], 'a second move adds the next old address' );
t_eq( 147, $map['/course/week-2/dream-life/'], 'the first old address still works' );
$map = $M::record( $map, '/course/week-4/dream-life/', '/course/dream-life/', 147 );
t_eq( false, isset( $map['/course/dream-life/'] ), 'moving back to an old address removes it from the map (no redirect loop)' );
t_eq( $map, $M::record( $map, '/x/', '/x/', 9 ), 'same address: no change' );
$big = [];
for ( $i = 0; $i < 510; $i++ ) $big = $M::record( $big, "/old-$i/", "/new-$i/", $i );
t_eq( 500, count( $big ), 'map capped at 500' );
t_eq( false, isset( $big['/old-0/'] ), 'oldest dropped first' );
t_eq( 509, $big['/old-509/'], 'newest kept' );

// ── Lookup ─────────────────────────────────────────────────
t_eq( 147, $M::lookup( $map, 'https://academy.test/course/week-2/dream-life?student_id=3' ), 'lookup ignores host, query and trailing slash' );
t_eq( null, $M::lookup( $map, '/course/unknown/' ), 'unknown address: none' );

// ── Task page address from the Task Order row ──────────────
t_eq( 'https://academy.test/course/dream-life/', $M::task_url( '/course/dream-life/', '/course/week-2/dream-life/', 'https://academy.test' ), 'Task Order page_url wins' );
t_eq( 'https://academy.test/course/week-2/dream-life/', $M::task_url( '', '/course/week-2/dream-life/', 'https://academy.test' ), 'no page_url: the plugin\'s own fallback' );
t_eq( 'https://other.test/x/', $M::task_url( 'https://other.test/x/', '', 'https://academy.test' ), 'absolute page_url kept as is' );
t_eq( '', $M::task_url( '', '', 'https://academy.test' ), 'nothing known: empty' );
t_eq( 'https://academy.test/course/x/', $M::task_url( 'course/x/', '', 'https://academy.test/' ), 'relative without slash, home with slash: one slash' );

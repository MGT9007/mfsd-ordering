<?php
/**
 * Test runner for mfsd-ordering. Run: php tests/run.php
 * Tests the pure pacing logic (no WordPress needed).
 */
define( 'ABSPATH', __DIR__ . '/' );
require_once __DIR__ . '/../includes/class-mfsd-pacing.php';

$GLOBALS['mfsd_t'] = [ 'pass' => 0, 'fail' => 0 ];
function t_eq( $expected, $actual, string $label ): void {
    if ( $expected === $actual ) { $GLOBALS['mfsd_t']['pass']++; return; }
    $GLOBALS['mfsd_t']['fail']++;
    echo "FAIL: $label\n  expected: " . var_export( $expected, true ) . "\n  actual:   " . var_export( $actual, true ) . "\n";
}
function t_true( $v, string $label ): void { t_eq( true, (bool) $v, $label ); }

foreach ( glob( __DIR__ . '/test-*.php' ) as $f ) require $f;

$r = $GLOBALS['mfsd_t'];
echo "\n{$r['pass']} passed, {$r['fail']} failed\n";
exit( $r['fail'] ? 1 : 0 );

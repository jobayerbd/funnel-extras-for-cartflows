<?php
/**
 * Command-line check: apply the patch files to a CartFlows copy and report what matched.
 *
 * Usage:
 *   php tools/test-patches.php /path/to/wp-content/plugins/cartflows [output-dir]
 *
 * Exit code 0 when every patch applied, 1 otherwise. With output-dir, the patched
 * bundles are written there so you can run `node --check` on them.
 *
 * @package FunnelExtrasForCartFlows
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}

require dirname( __DIR__ ) . '/includes/class-fefc-bundle-patcher.php';

$cartflows = isset( $argv[1] ) ? rtrim( $argv[1], '/\\' ) : '';
$out_dir   = isset( $argv[2] ) ? rtrim( $argv[2], '/\\' ) : '';

if ( ! $cartflows || ! is_dir( $cartflows ) ) {
	fwrite( STDERR, "Usage: php tools/test-patches.php /path/to/plugins/cartflows [output-dir]\n" );
	exit( 2 );
}

ini_set( 'pcre.backtrack_limit', '10000000' );

$ok = true;

foreach ( FEFC_Bundle_Patcher::BUNDLES as $key => $bundle ) {
	$stock  = file_get_contents( $cartflows . '/' . $bundle['path'] );
	$set    = json_decode( file_get_contents( dirname( __DIR__ ) . '/patches/' . $key . '.json' ), true );
	$start  = microtime( true );
	$result = FEFC_Bundle_Patcher::apply( $stock, $set );

	printf( "%s: %d applied, %d skipped (%.2fs)\n", $key, count( $result['applied'] ), count( $result['failed'] ), microtime( true ) - $start );
	foreach ( $result['failed'] as $id => $reason ) {
		printf( "  SKIPPED %s: %s\n", $id, $reason );
		$ok = false;
	}

	if ( $out_dir ) {
		if ( ! is_dir( $out_dir ) ) {
			mkdir( $out_dir, 0777, true );
		}
		file_put_contents( $out_dir . '/' . $key . '.js', $result['source'] );
	}
}

exit( $ok ? 0 : 1 );

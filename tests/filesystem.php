<?php
/** Inject rollback failures without changing production filesystem behavior. */
namespace CoreExtras\Modules;

if ( 'cli' !== PHP_SAPI ) {
	http_response_code( 404 );
	exit;
}


function rename( $source, $destination ) {
	if ( str_starts_with( basename( $source ), 'backup-' ) && $destination === ( $GLOBALS['test_restore_destination'] ?? null ) ) {
		if ( 'throw' === ( $GLOBALS['test_restore_failure'] ?? '' ) ) {
			throw new \RuntimeException( 'Simulated rollback filesystem failure.' );
		}
		return false;
	}
	return \rename( $source, $destination );
}

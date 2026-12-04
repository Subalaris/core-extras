<?php
/** Build and verify the installable WordPress release archive. */

if ( 'cli' !== PHP_SAPI ) {
	http_response_code( 404 );
	exit;
}

function read_release_file( string $root, string $relative ): string {
	$path = $root . '/' . $relative;
	$resolved = realpath( $path );
	if ( ! is_file( $path ) || is_link( $path ) || false === $resolved || str_replace( '\\', '/', $resolved ) !== $path ) {
		throw new RuntimeException( "Expected a regular release file: $relative" );
	}
	$content = file_get_contents( $path );
	if ( false === $content ) {
		throw new RuntimeException( "Could not read release file: $relative" );
	}
	return $content;
}

function release_files( string $root ): array {
	$files = array(
		'coreextras.php', 'uninstall.php', 'readme.txt', 'README.md', 'CHANGELOG.md', 'LICENSE', 'THIRD-PARTY.txt',
		'assets/admin.css', 'assets/admin.js', 'assets/redirects.js',
		'docs/VERIFICATION-1.1.md', 'docs/VERIFICATION.md', 'docs/settings-schema-v1.json', 'docs/settings-schema-v2.json',
		'includes/autoload.php',
		'includes/Admin.php',
		'includes/Guard.php',
		'includes/Plugin.php',
		'includes/RedirectManager.php',
		'includes/RedirectRules.php',
		'includes/RedirectStore.php',
		'includes/Settings.php',
		'includes/Modules/AdminCleanup.php',
		'includes/Modules/Columns.php',
		'includes/Modules/Comments.php',
		'includes/Modules/Duplicate.php',
		'includes/Modules/ImageSizes.php',
		'includes/Modules/Maintenance.php',
		'includes/Modules/Media.php',
		'includes/Modules/Redirects.php',
		'includes/Modules/Revisions.php',
		'includes/Modules/Svg.php',
		'includes/Modules/Transfer.php',
		'includes/templates/maintenance-page.php',
		'languages/coreextras.pot',
		'lib/svg-sanitize/LICENSE', 'lib/svg-sanitize/composer.json',
	);
	foreach ( array( 'languages/coreextras-*.mo', 'languages/coreextras-*.po', 'languages/coreextras-*.json', 'languages/coreextras-*.l10n.php' ) as $pattern ) {
		$matches = glob( $root . '/' . $pattern );
		if ( false === $matches ) {
			throw new RuntimeException( "Could not list release files matching $pattern." );
		}
		foreach ( $matches as $path ) {
			$files[] = substr( str_replace( '\\', '/', $path ), strlen( $root ) + 1 );
		}
	}

	$vendor = 'lib/svg-sanitize/';
	// Use the checksum manifest during packaging only.
	$manifest = read_release_file( $root, $vendor . 'SHA256SUMS' );
	$checksums = array();
	foreach ( preg_split( '/\R/', trim( $manifest ) ) as $line ) {
		if ( ! preg_match( '~^([a-f0-9]{64})  (src/(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-]+\.php)$~D', $line, $match ) ) {
			throw new RuntimeException( 'Invalid entry in the bundled SVG sanitizer checksum manifest.' );
		}
		$checksums[ $vendor . $match[2] ] = $match[1];
	}
	if ( ! isset( $checksums[ $vendor . 'src/Sanitizer.php' ] ) ) {
		throw new RuntimeException( 'The bundled SVG sanitizer manifest is missing Sanitizer.php.' );
	}

	$files = array_merge( $files, array_keys( $checksums ) );
	sort( $files, SORT_STRING );
	$contents = array();
	foreach ( $files as $relative ) {
		$content = read_release_file( $root, $relative );
		if ( isset( $checksums[ $relative ] ) && hash( 'sha256', $content ) !== $checksums[ $relative ] ) {
			throw new RuntimeException( "Bundled dependency checksum mismatch: $relative" );
		}
		if ( str_ends_with( $relative, '.php' ) ) {
			$command = escapeshellarg( PHP_BINARY ) . ' -l ' . escapeshellarg( $root . '/' . $relative );
			$output = array();
			exec( $command . ' 2>&1', $output, $status );
			if ( 0 !== $status ) {
				throw new RuntimeException( "PHP lint failed for $relative.\n" . implode( "\n", $output ) );
			}
		}
		$contents[ 'coreextras/' . $relative ] = $content;
	}
	return $contents;
}

function build_release_zip( string $path, array $contents ): void {
	$zip = new ZipArchive();
	$status = $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
	if ( true !== $status ) {
		throw new RuntimeException( "Could not open the temporary ZIP (error $status)." );
	}
	foreach ( $contents as $entry => $content ) {
		if ( ! $zip->addFromString( $entry, $content ) ) {
			throw new RuntimeException( "Could not add $entry to the ZIP." );
		}
	}
	if ( ! $zip->close() ) {
		throw new RuntimeException( 'Could not finish writing the ZIP.' );
	}

	if ( true !== $zip->open( $path, ZipArchive::RDONLY | ZipArchive::CHECKCONS ) ) {
		throw new RuntimeException( 'Could not reopen the ZIP for verification.' );
	}
	try {
		if ( count( $contents ) !== $zip->numFiles ) {
			throw new RuntimeException( 'The ZIP file count does not match the release manifest.' );
		}
		foreach ( $contents as $entry => $content ) {
			if ( $content !== $zip->getFromName( $entry ) ) {
				throw new RuntimeException( "ZIP verification failed for $entry." );
			}
		}
	} finally {
		$zip->close();
	}
}

function package_release( string $root ): string {
	if ( ! class_exists( 'ZipArchive' ) ) {
		throw new RuntimeException( 'The PHP Zip extension is required.' );
	}
	$contents = release_files( $root );
	$entry = $contents['coreextras/coreextras.php'];
	$readme = $contents['coreextras/readme.txt'];
	if ( ! preg_match( '/^ \* Version: ([0-9]+\.[0-9]+\.[0-9]+)[ \t]*\r?$/m', $entry, $version ) ) {
		throw new RuntimeException( 'Missing release version in coreextras.php.' );
	}
	if ( ! preg_match( '/^Stable tag: ([0-9]+\.[0-9]+\.[0-9]+)[ \t]*\r?$/m', $readme, $stable ) || $version[1] !== $stable[1] ) {
		throw new RuntimeException( 'The Stable tag in readme.txt must match the plugin version.' );
	}

	$dist = $root . '/dist';
	if ( is_link( $dist ) || ( ! is_dir( $dist ) && ! @mkdir( $dist ) && ! is_dir( $dist ) ) ) {
		throw new RuntimeException( 'Could not create the dist directory.' );
	}
	$filename = 'coreextras-' . $version[1] . '.zip';
	$destination = $dist . '/' . $filename;
	$lock = fopen( $dist . '/.package.lock', 'c' );
	if ( false === $lock ) {
		throw new RuntimeException( 'Could not open the release lock.' );
	}
	$temp_zip = false;
	$temp_checksum = false;
	try {
		if ( ! flock( $lock, LOCK_EX ) ) {
			throw new RuntimeException( 'Could not lock the release directory.' );
		}
		foreach ( array( $destination, $destination . '.sha256' ) as $output ) {
			if ( is_link( $output ) || ( file_exists( $output ) && ! is_file( $output ) ) ) {
				throw new RuntimeException( "Invalid release output path: $output" );
			}
		}
		$temp_zip = tempnam( $dist, '.zip-' );
		$temp_checksum = tempnam( $dist, '.sha256-' );
		$resolved_dist = realpath( $dist );
		if ( false === $temp_zip || false === $temp_checksum || realpath( dirname( $temp_zip ) ) !== $resolved_dist || realpath( dirname( $temp_checksum ) ) !== $resolved_dist ) {
			throw new RuntimeException( 'Could not stage temporary release files in dist.' );
		}
		build_release_zip( $temp_zip, $contents );
		$hash = hash_file( 'sha256', $temp_zip );
		if ( false === $hash ) {
			throw new RuntimeException( 'Could not calculate the ZIP checksum.' );
		}
		$checksum = "$hash  $filename\n";
		if ( strlen( $checksum ) !== file_put_contents( $temp_checksum, $checksum ) ) {
			throw new RuntimeException( 'Could not write the staged checksum.' );
		}
		$permissions = 0666 & ~umask();
		if ( ! chmod( $temp_zip, $permissions ) || ! chmod( $temp_checksum, $permissions ) ) {
			throw new RuntimeException( 'Could not set permissions on the staged release files.' );
		}
		if ( ! rename( $temp_zip, $destination ) ) {
			throw new RuntimeException( 'Could not publish the verified ZIP.' );
		}
		if ( ! rename( $temp_checksum, $destination . '.sha256' ) ) {
			if ( is_file( $destination . '.sha256' ) ) {
				unlink( $destination . '.sha256' );
			}
			throw new RuntimeException( 'Published the ZIP but could not publish its checksum.' );
		}
	} finally {
		foreach ( array( $temp_zip, $temp_checksum ) as $temporary ) {
			if ( false !== $temporary && is_file( $temporary ) ) {
				unlink( $temporary );
			}
		}
		fclose( $lock );
	}
	return $destination;
}

try {
	echo package_release( str_replace( '\\', '/', dirname( __DIR__ ) ) ) . "\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, 'Packaging failed. ' . $error->getMessage() . "\n" );
	exit( 1 );
}

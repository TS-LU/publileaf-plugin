<?php
/**
 * Refusals of the archive parsers, each on a hostile archive built from invented content.
 *
 * Usage: wp eval-file tests/integration/archive-refusals.php
 *
 * @package PubliLeaf
 */

use PubliLeaf\Import;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! defined( 'PUBLILEAF_INTEGRATION_TEST' )
	|| true !== PUBLILEAF_INTEGRATION_TEST || 'local' !== wp_get_environment_type()
	|| '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	throw new RuntimeException( 'This test requires a disposable local WordPress installation.' );
}

$work = get_temp_dir() . 'publileaf-refusals-' . bin2hex( random_bytes( 8 ) );
mkdir( $work, 0700 );
register_shutdown_function(
	static function () use ( $work ): void {
		array_map( 'unlink', (array) glob( $work . '/*' ) );
		rmdir( $work );
	}
);

/**
 * Write an archive; $finish may change entry attributes before it is closed.
 *
 * @param array<string, string> $entries Name and content.
 */
function refusal_zip( string $work, array $entries, ?callable $finish = null ): string {
	$file = $work . '/' . bin2hex( random_bytes( 8 ) ) . '.zip';
	$zip  = new ZipArchive();
	$zip->open( $file, ZipArchive::CREATE );
	foreach ( $entries as $name => $content ) {
		$zip->addFromString( (string) $name, $content );
	}
	if ( $finish ) {
		$finish( $zip );
	}
	$zip->close();
	return $file;
}

/** A file of zero bytes that takes no disk space. */
function refusal_zeros( string $work, int $bytes ): string {
	$file   = $work . '/' . bin2hex( random_bytes( 8 ) ) . '.bin';
	$handle = fopen( $file, 'w' );
	ftruncate( $handle, $bytes );
	fclose( $handle );
	return $file;
}

/** A PNG header that claims the given size; enough for the size checks. */
function refusal_header( int $width, int $height ): string {
	$data = 'IHDR' . pack( 'NNCCCCC', $width, $height, 8, 2, 0, 0, 0 );
	return "\x89PNG\r\n\x1a\n" . pack( 'N', 13 ) . $data . pack( 'N', crc32( $data ) );
}

function refusal_check( string $expected, callable $call, string $case ): void {
	try {
		$call();
		$got = 'accepted';
	} catch ( Import\Epub_Error $error ) {
		$got = $error->getMessage();
	}
	if ( $expected !== $got ) {
		WP_CLI::error( "$case: expected $expected, got $got" );
	}
}

$image = imagecreatetruecolor( 64, 96 );
ob_start();
imagepng( $image );
$page = ob_get_clean();
$comic = static fn( array $entries, ?callable $finish = null ): callable => static function () use ( $work, $entries, $finish ): void {
	Import\Cbz_Inspector::inspect( refusal_zip( $work, $entries, $finish ) );
};

// Without this, a parser that refused everything would pass every case below.
refusal_check( 'accepted', $comic( array( 'pages/1.png' => $page ) ), 'a plain comic' );

foreach ( array( '../1.png', '/1.png', './1.png', 'pages//1.png', 'pages/../1.png', 'pages\\1.png', 'c:1.png', 'a#1.png', 'a?1.png', "a\t1.png" ) as $name ) {
	refusal_check( 'invalid_path', $comic( array( $name => $page ) ), "entry named $name" );
}
refusal_check( 'invalid_path', $comic( array( 'pages' => $page, 'pages/' => '' ) ), 'a file and a directory of one name' );
WP_CLI::log( 'PASS unsafe and duplicate entry names are refused' );

refusal_check(
	'encrypted_archive',
	$comic( array( '1.png' => $page ), static fn( ZipArchive $zip ) => $zip->setEncryptionName( '1.png', ZipArchive::EM_AES_256, 'synthetic' ) ),
	'a password-protected entry'
);
refusal_check( 'encrypted_archive', $comic( array( '1.png' => $page, 'META-INF/encryption.xml' => '<encryption/>' ) ), 'declared encryption' );
WP_CLI::log( 'PASS encrypted archives are refused' );

refusal_check(
	'unsupported_resource',
	$comic( array( '1.png' => $page, '2.png' => '/etc/hostname' ), static fn( ZipArchive $zip ) => $zip->setExternalAttributesName( '2.png', ZipArchive::OPSYS_UNIX, 0120777 << 16 ) ),
	'a symbolic link'
);
WP_CLI::log( 'PASS links inside a comic are refused' );

refusal_check( 'archive_limit', static fn() => Import\Cbz_Inspector::inspect( refusal_zeros( $work, 128 * 1024 * 1024 + 1 ) ), 'an upload over 128 MiB' );
// Directories are not pages, so only the entry limit can refuse this one.
$entries = array( '1.png' => $page );
for ( $number = 1; $number <= 8000; ++$number ) {
	$entries[ "folder$number/" ] = '';
}
refusal_check( 'archive_limit', $comic( $entries ), '8001 entries' );
refusal_check( 'archive_limit', $comic( array_fill_keys( array_map( static fn( int $n ): string => "$n.png", range( 1, 401 ) ), $page ) ), '401 pages' );
$one = refusal_zeros( $work, 64 * 1024 * 1024 + 1 );
refusal_check( 'archive_limit', $comic( array(), static fn( ZipArchive $zip ) => $zip->addFile( $one, '1.png' ) ), 'one entry over 64 MiB' );
$large = refusal_zeros( $work, 60 * 1024 * 1024 );
refusal_check(
	'archive_limit',
	$comic(
		array(),
		static function ( ZipArchive $zip ) use ( $large ): void {
			for ( $number = 1; $number <= 9; ++$number ) {
				$zip->addFile( $large, "$number.png" );
			}
		}
	),
	'more than 512 MiB once unpacked'
);
WP_CLI::log( 'PASS upload, entry, page and unpacked size limits are enforced' );

refusal_check( 'image_limit', $comic( array( '1.png' => str_pad( refusal_header( 64, 96 ), 12 * 1024 * 1024 + 1, "\0" ) ) ), 'an image over 12 MiB' );
refusal_check( 'invalid_image', $comic( array( '1.png' => refusal_header( 5001, 100 ) ) ), 'an image wider than 5000 pixels' );
refusal_check( 'invalid_image', $comic( array( '1.png' => refusal_header( 100, 5001 ) ) ), 'an image taller than 5000 pixels' );
refusal_check( 'invalid_image', $comic( array( '1.png' => refusal_header( 4000, 2501 ) ) ), 'an image over 10 million pixels' );
refusal_check( 'image_limit', $comic( array( '1.png' => '' ) ), 'an empty image' );
refusal_check( 'invalid_image', $comic( array( '1.jpg' => $page ) ), 'a PNG named as a JPEG' );
WP_CLI::log( 'PASS image byte, type and pixel limits are enforced' );

$book = static function ( array $entries, ?callable $finish = null ) use ( $work ): callable {
	return static function () use ( $work, $entries, $finish ): void {
		Import\Epub_Inspector::inspect( refusal_zip( $work, $entries, $finish ) );
	};
};
$stored = static fn( ZipArchive $zip ) => $zip->setCompressionName( 'mimetype', ZipArchive::CM_STORE );
refusal_check( 'invalid_mimetype', $book( array( 'mimetype' => 'application/zip+fake' ), $stored ), 'a wrong mimetype' );
refusal_check( 'invalid_mimetype', $book( array( 'mimetype' => "application/epub+zip\n" ), $stored ), 'a mimetype with a line break' );
refusal_check( 'invalid_mimetype', $book( array( 'mimetype' => 'application/epub+zip' ), static fn( ZipArchive $zip ) => $zip->setCompressionName( 'mimetype', ZipArchive::CM_DEFLATE ) ), 'a compressed mimetype' );
refusal_check( 'invalid_mimetype', $book( array( 'first.txt' => 'application/epub+zip', 'mimetype' => 'application/epub+zip' ), $stored ), 'a mimetype that is not first' );
refusal_check( 'invalid_mimetype', $book( array( 'first.txt' => 'x' ) ), 'no mimetype' );
WP_CLI::log( 'PASS an EPUB without its exact mimetype entry is refused' );

refusal_check(
	'invalid_reference',
	$book(
		array(
			'mimetype'               => 'application/epub+zip',
			'META-INF/container.xml' => '<?xml version="1.0"?><container version="1.0" xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><rootfiles><rootfile full-path="../package.opf" media-type="application/oebps-package+xml"/></rootfiles></container>',
		),
		$stored
	),
	'a package outside the archive'
);
foreach ( array( '', '../../secret', '%2e%2e/%2e%2e/secret', 'pages%2fsecret', '/etc/hostname', 'https://example.invalid/x', 'pages\\secret' ) as $href ) {
	refusal_check( 'invalid_reference', static fn() => Import\Book_Archive::resolve( 'Book/package.opf', $href ), "reference '$href'" );
}
if ( 'images/1.png' !== Import\Book_Archive::resolve( 'Book/package.opf', '../images/1.png' ) ) {
	WP_CLI::error( 'A reference that stays inside the archive must resolve.' );
}
WP_CLI::log( 'PASS references that leave the archive are refused' );

foreach ( array( '', str_repeat( 'a', 61 ), 'a/b', 'a;b', '🙂' ) as $mark ) {
	refusal_check( 'invalid_watermark', static fn() => Import\watermarked_export( 0, str_repeat( '0', 64 ), $mark ), "watermark '$mark'" );
}
WP_CLI::log( 'PASS unusable watermark texts are refused' );

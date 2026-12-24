<?php
/**
 * The storage limit of an account and the reserve on the disk.
 *
 * Usage: wp eval-file tests/integration/account-storage.php <reflowable.epub>
 * Needs private storage and the users that foundation.php creates.
 *
 * @package PubliLeaf
 */

// phpcs:disable Universal.Namespaces, WordPress.WP.AlternativeFunctions, Universal.Files.SeparateFunctionsFromOO -- The first namespace replaces a PHP function for the plugin.

namespace PubliLeaf\Storage {
	/**
	 * What the test says is free on the disk. The plugin asks for the function without a leading backslash.
	 */
	function disk_free_space(): float|false {
		return $GLOBALS['publileaf_test_free'];
	}
}

namespace PubliLeaf\Import {
	/**
	 * The test has no HTTP request, so the plugin takes its page image as an upload.
	 */
	function is_uploaded_file( string $file ): bool {
		return is_file( $file );
	}
}

namespace {
	use PubliLeaf\Admin;
	use PubliLeaf\Catalogue;
	use PubliLeaf\Import;
	use PubliLeaf\Storage;

	if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! defined( 'PUBLILEAF_INTEGRATION_TEST' )
		|| true !== PUBLILEAF_INTEGRATION_TEST || 'local' !== wp_get_environment_type()
		|| '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
		throw new RuntimeException( 'This test requires a disposable local WordPress installation.' );
	}

	function check_space( bool $condition, string $test ): void {
		if ( ! $condition ) {
			WP_CLI::error( $test );
		}
		WP_CLI::log( 'PASS ' . $test );
	}

	function space_refusal( callable $work ): string {
		try {
			$work();
			return '';
		} catch ( Import\Epub_Error $error ) {
			return $error->getMessage();
		}
	}

	$GLOBALS['publileaf_test_free'] = 500.0 * GB_IN_BYTES;

	$fixture = (string) $args[0];
	$bytes   = (string) file_get_contents( $fixture );
	$account = static fn( string $login ): int => get_user_by( 'login', $login )->ID;
	$creator = $account( 'reader_one' );
	$admin   = $account( 'admin_test' );

	// Another end comment of the archive makes another file with the same book in it.
	$variant = static function ( string $mark ) use ( $bytes ): string {
		return substr( $bytes, 0, -2 ) . pack( 'v', strlen( $mark ) ) . $mark;
	};
	$store = static function ( int $book, string $content ): string {
		return space_refusal(
			static fn() => Import\with_edition_lock(
				$book,
				static function ( string $directory ) use ( $book, $content ): void {
					$temporary = Storage\temporary_file( $directory, 'publication-' );
					file_put_contents( $temporary, $content );
					try {
						Import\store_edition( $book, $directory, $temporary, hash( 'sha256', $content ), 'epub' );
					} finally {
						if ( is_file( $temporary ) ) {
							unlink( $temporary );
						}
					}
				}
			)
		);
	};
	$limit_bytes = static function ( int $limit ): void {
		remove_all_filters( 'publileaf_account_storage_bytes' );
		add_filter( 'publileaf_account_storage_bytes', static fn(): int => $limit );
	};

	delete_option( Storage\ACCOUNT_LIMIT_OPTION );
	wp_set_current_user( $creator );
	check_space( 5 * GB_IN_BYTES === Storage\account_limit( $creator ), 'an account that makes books may use 5 GB by default' );
	check_space( 0 === Storage\account_limit( $admin ), 'an account that may edit every book has no limit' );
	update_option( Storage\ACCOUNT_LIMIT_OPTION, 2 );
	check_space( 2 * GB_IN_BYTES === Storage\account_limit( $creator ), 'the setting changes the limit' );
	update_option( Storage\ACCOUNT_LIMIT_OPTION, 0 );
	check_space( 0 === Storage\account_limit( $creator ), 'zero switches the limit off' );
	check_space( array( 0, 7, 5, 5, 10000 ) === array_map( Storage\normalize_account_limit( ... ), array( '0', '7', '-1', 'many', '99999999' ) ), 'the setting takes whole gigabytes only' );
	delete_option( Storage\ACCOUNT_LIMIT_OPTION );

	$before = Storage\account_usage( $creator );
	$book   = Catalogue\save_draft( 0, 'Fictional storage book' );
	$first  = $variant( 'first' );
	check_space( '' === $store( $book, $first ), 'a file within the limit is stored' );
	check_space( Storage\account_usage( $creator ) === $before + strlen( $first ), 'the files of the account are counted' );

	$limit_bytes( Storage\account_usage( $creator ) + 10 );
	check_space( 'account_full' === $store( $book, $variant( 'second' ) ), 'a file over the limit is refused' );
	check_space( hash( 'sha256', $first ) === Import\edition( $book )['digest'], 'the earlier file stays selected' );
	check_space( '' === $store( $book, $first ), 'the same file again is not counted twice' );
	$master = Import\edition_directory( $book ) . '/' . hash( 'sha256', $first ) . '.epub';
	unlink( $master );
	$limit_bytes( 1 );
	check_space( '' === $store( $book, $first ) && is_file( $master ), 'a missing file can always be repaired' );

	wp_set_current_user( $admin );
	check_space( '' === $store( $book, $variant( 'third' ) ), 'an account without a limit can still replace the file' );
	wp_set_current_user( $creator );

	// Everything else that is written for a book asks for its room too.
	$sample = static fn(): string => space_refusal( static fn() => Import\generate_sample( $book, Import\edition( $book )['digest'], array( 1 ) ) );
	$limit_bytes( Storage\account_usage( $creator ) );
	check_space( 'account_full' === $sample() && ! glob( dirname( $master ) . '/*.sample.json' ), 'a reading sample over the limit is refused' );
	$limit_bytes( GB_IN_BYTES );
	check_space( '' === $sample(), 'a reading sample within the limit is made' );
	$samples = Storage\account_usage( $creator );
	$limit_bytes( $samples );
	check_space( '' === $sample() && Storage\account_usage( $creator ) === $samples, 'a sample that takes no more room can be made again' );
	$turn = Storage\account_lock( Storage\verified_directory() );
	check_space( '' === $sample(), 'a request that has its turn does not wait for itself' );
	fclose( $turn );

	$limit_bytes( 100 * GB_IN_BYTES );
	$edition   = Import\edition( $book )['digest'];
	$snapshot  = hash( 'sha256', Catalogue\sample_snapshot( Import\read_sample( $book, Import\edition( $book ) ) ) );
	$GLOBALS['publileaf_test_free'] = (float) Storage\DISK_RESERVE;
	check_space( 'disk_full' === $sample(), 'a reading sample leaves the last free space' );
	check_space( 'disk_full' === space_refusal( static fn() => Import\watermarked_export( $book, $edition, 'Test' ) ), 'a marked copy leaves the last free space' );
	$sold = static fn(): string => space_refusal( static fn() => Import\marked_copy( $master, 'epub', 'TEST-1234', 'Test', 'Fictional notice', 'en-US' ) );
	$forgotten = dirname( $master ) . '/watermarked-stopped.epub';
	touch( $forgotten, time() - DAY_IN_SECONDS );
	check_space( 'disk_full' === $sold() && ! glob( dirname( $master ) . '/watermarked-*' ), 'a copy for a buyer leaves the last free space' );
	$GLOBALS['publileaf_test_free'] = 500.0 * GB_IN_BYTES;
	check_space( '' === $sold(), 'and is made while there is room' );
	$GLOBALS['publileaf_test_free'] = (float) Storage\DISK_RESERVE;
	wp_set_current_user( $admin );
	check_space( 'disk_full' === space_refusal( static fn() => Catalogue\approve_sample( $book, $edition, $snapshot ) ), 'an approved sample leaves the last free space' );
	check_space( 'disk_full' === space_refusal( static fn() => Catalogue\approve_cover( $book, $edition, 'Fictional cover' ) ), 'an approved cover leaves the last free space' );
	// Visitors must not fill the disk either: without room a small cover or page picture is made anew each time.
	$small = dirname( $master ) . '/' . str_repeat( 'c', 64 ) . '.small.jpg';
	Catalogue\keep_derived_picture( $small, 'fictional picture', 'cover-' );
	check_space( ! file_exists( $small ), 'a picture made for visitors leaves the last free space' );
	$GLOBALS['publileaf_test_free'] = 500.0 * GB_IN_BYTES;
	Catalogue\keep_derived_picture( $small, 'fictional picture', 'cover-' );
	check_space( is_file( $small ), 'and is kept while there is room' );
	unlink( $small );
	check_space( '' === space_refusal( static fn() => Catalogue\approve_sample( $book, $edition, $snapshot ) ), 'an approved sample is stored while there is room' );
	wp_set_current_user( $creator );

	// A comic of plain pages is tiny. Its marked copy is many times larger.
	$make_page = static function ( string $type ): string {
		$image = imagecreatetruecolor( 1200, 1600 );
		imagefill( $image, 0, 0, 0xf0f0f0 );
		ob_start();
		'jpeg' === $type ? imagejpeg( $image, null, 80 ) : imagepng( $image );
		return (string) ob_get_clean();
	};
	$comic     = wp_tempnam( 'comic' );
	$zip       = new ZipArchive();
	$zip->open( $comic, ZipArchive::OVERWRITE );
	foreach ( range( 1, 6 ) as $number ) {
		$zip->addFromString( "$number.png", $make_page( 'png' ) );
	}
	$zip->close();
	$keep   = static fn( int $book, string $file, string $format ): string => space_refusal(
		static fn() => Import\with_edition_lock(
			$book,
			static function ( string $directory ) use ( $book, $file, $format ): void {
				$temporary = Storage\temporary_file( $directory, 'publication-' );
				copy( $file, $temporary );
				try {
					Import\store_edition( $book, $directory, $temporary, hash_file( 'sha256', $file ), $format );
				} finally {
					if ( is_file( $temporary ) ) {
						unlink( $temporary );
					}
				}
			}
		)
	);
	$drawn  = Catalogue\save_draft( 0, 'Fictional comic' );
	check_space( '' === $keep( $drawn, $comic, 'cbz' ), 'a comic is stored' );
	$size   = filesize( $comic );
	$copy   = Import\watermarked_export( $drawn, hash_file( 'sha256', $comic ), 'Test' );
	$larger = filesize( $copy );
	unlink( $copy );
	check_space( $larger > 3 * $size, 'its marked copy is much larger' );
	$GLOBALS['publileaf_test_free'] = (float) Storage\DISK_RESERVE + $larger;
	check_space( 'disk_full' === space_refusal( static fn() => Import\watermarked_export( $drawn, hash_file( 'sha256', $comic ), 'Test' ) ), 'a marked copy that grows leaves the last free space too' );
	check_space( ! preg_grep( '/^(watermarked|marked-image)-/', scandir( Import\edition_directory( $drawn ) ) ), 'and nothing of it stays' );
	$GLOBALS['publileaf_test_free'] = 500.0 * GB_IN_BYTES;

	// Without tools on the server the browser sends the cover of a PDF. It is kept beside the file and counts.
	if ( ! Import\Pdf_Process::available() ) {
		$page = wp_tempnam( 'page' );
		file_put_contents( $page, $make_page( 'jpeg' ) );
		$_POST[ Import\Browser_Pdf::INFO_FIELD ]  = '{"pages":3}';
		$_FILES[ Import\Browser_Pdf::PAGE_FIELD ] = array(
			'tmp_name' => array( 1 => $page ),
			'size'     => array( 1 => filesize( $page ) ),
			'error'    => array( 1 => UPLOAD_ERR_OK ),
		);
		$pdf = wp_tempnam( 'pdf' );
		file_put_contents( $pdf, "%PDF-1.4\nFictional pages" );
		$paper = Catalogue\save_draft( 0, 'Fictional pages' );
		$used  = Storage\account_usage( $creator );
		$limit_bytes( $used + filesize( $pdf ) );
		check_space( 'account_full' === $keep( $paper, $pdf, 'pdf' ), 'a PDF is refused when its cover does not fit' );
		check_space( Storage\account_usage( $creator ) === $used && ! Import\edition( $paper ), 'and nothing of it is kept' );
		$limit_bytes( $used + GB_IN_BYTES );
		$GLOBALS['publileaf_test_free'] = (float) Storage\DISK_RESERVE;
		check_space( 'disk_full' === $keep( $paper, $pdf, 'pdf' ) && Storage\account_usage( $creator ) === $used, 'a full disk keeps no half of a PDF' );
		$GLOBALS['publileaf_test_free'] = 500.0 * GB_IN_BYTES;
		check_space( '' === $keep( $paper, $pdf, 'pdf' ), 'a PDF within the limit is stored' );
		$limit_bytes( Storage\account_usage( $creator ) );
		check_space( '' === $keep( $paper, $pdf, 'pdf' ), 'the same PDF again is not counted twice' );
		unset( $_POST[ Import\Browser_Pdf::INFO_FIELD ], $_FILES[ Import\Browser_Pdf::PAGE_FIELD ] );
		unlink( $pdf );
		unlink( $page );
		wp_delete_post( $paper, true );
	} else {
		WP_CLI::log( 'SKIP PDF from the browser: this server has the PDF tools' );
	}
	unlink( $comic );
	wp_delete_post( $drawn, true );
	$limit_bytes( 100 * GB_IN_BYTES );

	// Working files of this moment, such as a marked copy for a buyer.
	$counted = Storage\account_usage( $creator );
	foreach ( array( 'watermarked-Test1', 'marked-image-Test1', 'publication-Test1', 'pages-Test1' ) as $name ) {
		file_put_contents( dirname( $master ) . '/' . $name, 'working file' );
	}
	check_space( Storage\account_usage( $creator ) === $counted, 'working files do not count' );
	foreach ( glob( dirname( $master ) . '/*-Test1' ) as $file ) {
		unlink( $file );
	}

	remove_all_filters( 'publileaf_account_storage_bytes' );
	$GLOBALS['publileaf_test_free'] = (float) Storage\DISK_RESERVE;
	check_space( 'disk_full' === space_refusal( static fn() => Storage\require_disk_space( 1 ) ), 'the last free space stays free' );
	$GLOBALS['publileaf_test_free'] = (float) Storage\DISK_RESERVE + 1000;
	check_space( '' === space_refusal( static fn() => Storage\require_disk_space( 1000 ) ), 'a file that leaves the reserve is taken' );
	$upload = wp_tempnam( 'upload', dirname( $master ) . '/' );
	check_space( 0 === Storage\bytes_to_add( $upload, dirname( $master ), 1000 ), 'an upload on the same disk takes no more space' );
	check_space( ! is_dir( '/dev/shm' ) || stat( '/dev/shm' )['dev'] === stat( $upload )['dev'] || 1000 === Storage\bytes_to_add( $upload, '/dev/shm', 1000 ), 'an upload from another disk does' );
	unlink( $upload );
	add_filter( 'publileaf_disk_reserve', static fn(): int => 5000 );
	$GLOBALS['publileaf_test_free'] = 6000.0;
	check_space( '' === space_refusal( static fn() => Storage\require_disk_space( 1000 ) ), 'a small host can choose a smaller reserve' );
	remove_all_filters( 'publileaf_disk_reserve' );
	$GLOBALS['publileaf_test_free'] = false;
	check_space( '' === space_refusal( static fn() => Storage\require_disk_space( 1000 ) ), 'a host that does not tell the free space blocks nothing' );

	check_space( null !== Admin\known_error_message( 'account_full' ) && null !== Admin\known_error_message( 'disk_full' ), 'both refusals are explained' );

	$output = static function ( callable $render ): string {
		ob_start();
		$render();
		return (string) ob_get_clean();
	};
	$GLOBALS['publileaf_test_free'] = 900.0 * MB_IN_BYTES;
	check_space( str_contains( $output( Admin\render_disk_space( ... ) ), 'data-publileaf-check="space"' ), 'Setup warns when little space is left' );
	$GLOBALS['publileaf_test_free'] = 500.0 * GB_IN_BYTES;
	check_space( '' === $output( Admin\render_disk_space( ... ) ), 'Setup says nothing while there is enough' );
	check_space( '' === $output( Admin\render_account_usage( ... ) ), 'no usage is shown far below the limit' );
	$limit_bytes( (int) ( Storage\account_usage( $creator ) * 1.1 ) );
	check_space( str_contains( $output( Admin\render_account_usage( ... ) ), 'publileaf-usage' ), 'the usage is shown near the limit' );
	remove_all_filters( 'publileaf_account_storage_bytes' );

	foreach ( get_posts( array( 'post_type' => Catalogue\BOOK_TYPE, 'include' => array( $book ), 'post_status' => 'any' ) ) as $post ) {
		wp_delete_post( $post->ID, true );
	}
	WP_CLI::success( 'Account storage checks passed.' );
}

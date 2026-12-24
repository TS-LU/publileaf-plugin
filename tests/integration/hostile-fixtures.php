<?php
/**
 * Every hostile EPUB fixture is refused, and for the expected reason. A fixture
 * without a line here fails this check, and so does a line without its fixture.
 *
 * Run through `wp eval-file` with the generated fixtures directory.
 *
 * @package PubliLeaf
 */

use PubliLeaf\Import\Epub_Error;
use PubliLeaf\Import\Epub_Inspector;

// Fixture name without "hostile-", then the reason code and, for references, the cause.
$expected = array(
	// ZIP structure.
	'comment-long'             => 'invalid_archive',
	'comment-record'           => 'invalid_archive',
	'double-zip64'             => 'invalid_archive',
	'extra-bulk'               => 'archive_limit',
	'huge-entry'               => 'invalid_archive',
	'local-method'             => 'invalid_archive',
	'null-after-end'           => 'invalid_archive',
	'null-before-directory'    => 'invalid_archive',
	'null-before-first'        => 'invalid_archive',
	'null-between-entries'     => 'invalid_archive',
	'second-end'               => 'invalid_archive',
	'shared-header'            => 'invalid_archive',
	'streamed-header'          => 'invalid_archive',
	'unlisted-entry'           => 'invalid_archive',
	'zip64-shadow'             => 'invalid_archive',
	// Entry names.
	'case-collision'           => 'invalid_path',
	'code-page'                => 'invalid_path',
	'deep-name'                => 'invalid_path',
	'first-name'               => 'invalid_path',
	'lead-space-name'          => 'invalid_path',
	'local-name'               => 'invalid_path',
	'local-unicode'            => 'invalid_path',
	'long-names'               => 'invalid_path',
	'long-second-name'         => 'invalid_path',
	'mark-run'                 => 'invalid_path',
	'name-dot'                 => 'invalid_path',
	'name-space'               => 'invalid_path',
	'null-name'                => 'invalid_path',
	'second-name'              => 'invalid_path',
	'second-name-local'        => 'invalid_path',
	// Links and files passed off as another kind.
	'image-as-svgz'            => 'unsupported_resource',
	'image-as-xht'             => 'unsupported_resource',
	'image-as-xml'             => 'unsupported_resource',
	'link-asi'                 => 'unsupported_resource',
	'link-libarchive'          => 'unsupported_resource',
	'page-as-image'            => 'unsupported_resource',
	'symlink'                  => 'unsupported_resource',
	'symlink-other-system'     => 'unsupported_resource',
	'template-as-css'          => 'unsupported_resource',
	// XML and document types.
	'doctype'                  => 'invalid_xml',
	'doctype-foreign'          => 'invalid_xml',
	'doctype-in-cdata'         => 'invalid_xml',
	'doctype-none-entity'      => 'invalid_xml',
	'doctype-public'           => 'invalid_xml',
	'doctype-subset'           => 'invalid_xml',
	'doctype-twice'            => 'invalid_xml',
	'doctype-unknown-entity'   => 'invalid_xml',
	'entity-lang'              => 'invalid_xml',
	'entity-rang'              => 'invalid_xml',
	'metainf-entity'           => 'invalid_xml',
	'metainf-broken'           => 'invalid_xml',
	'ncx-entity'               => 'invalid_xml',
	'ncx-broken'               => 'invalid_xml',
	'ncx-subset'               => 'invalid_xml',
	'null-xml'                 => 'invalid_xml',
	'open-comments'            => 'invalid_xml',
	'xml-latin1'               => 'invalid_xml',
	'xml-utf7-doctype'         => 'invalid_xml',
	'xpgt-broken'              => 'invalid_xml',
	// Package and reading order.
	// The declared item names a file the archive does not hold, so no link is read.
	'lead-space-reference'     => 'invalid_manifest',
	'long-id'                  => 'invalid_manifest',
	'many-sections'            => 'archive_limit',
	'xml-base'                 => 'invalid_manifest',
	// Markup and what it may do.
	'attributes'               => 'markup_limit',
	'css-instruction'          => 'unsupported_markup',
	'fixed-instruction'        => 'unsupported_markup',
	'fixed-stylesheet'         => 'unsupported_fixed_styles',
	'handler'                  => 'unsupported_markup',
	'link-charset'             => 'unsupported_markup',
	'namespaces'               => 'markup_limit',
	'ping'                     => 'unsupported_markup',
	'preload'                  => 'unsupported_markup',
	'references'               => 'markup_limit',
	'refresh'                  => 'unsupported_markup',
	'script'                   => 'unsupported_markup',
	'style-child'              => 'unsupported_markup',
	'stylesheet-instructions'  => 'unsupported_markup',
	'svg-foreign'              => 'unsupported_markup',
	'svg-script'               => 'unsupported_markup',
	'svg-style-child'          => 'unsupported_markup',
	'tags'                     => 'markup_limit',
	'xpgt-instruction'         => 'unsupported_markup',
	// Links that leave the book.
	'data-link'                => 'invalid_reference',
	'link-to-image'            => 'unsupported_reference',
	'long-reference'           => 'invalid_reference',
	'remote-image'             => 'invalid_reference',
	'remote-style'             => 'invalid_reference',
	'script-link'              => 'invalid_reference',
	'svg-remote'               => 'invalid_reference',
	// Styles.
	'attribute-bom'            => 'unsupported_reference function',
	'charset-latin'            => 'unsupported_reference charset',
	'css-attribute'            => 'unsupported_reference remote',
	'css-backslash-newline'    => 'unsupported_reference syntax',
	'css-backslashes'          => 'unsupported_reference remote',
	'css-block'                => 'unsupported_reference import',
	'css-charset'              => 'unsupported_reference charset',
	'css-comment'              => 'unsupported_reference import',
	'css-control-escape'       => 'unsupported_reference remote',
	'css-data-document'        => 'unsupported_reference remote',
	'css-encoding'             => 'unsupported_reference',
	'css-escape'               => 'unsupported_reference remote',
	'css-escaped-function'     => 'unsupported_reference function',
	'css-escaped-import'       => 'unsupported_reference import',
	'css-file'                 => 'unsupported_reference remote',
	'css-hash-url'             => 'unsupported_reference remote',
	'css-hash-url-run'         => 'unsupported_reference remote',
	'css-hash-url-start'       => 'unsupported_reference remote',
	'css-image'                => 'unsupported_reference function',
	'css-image-set'            => 'unsupported_reference function',
	'css-missing-target'       => 'unsupported_reference missing',
	'css-namespace-flood'      => 'unsupported_reference syntax',
	'css-open-comment'         => 'unsupported_reference syntax',
	'css-open-string'          => 'unsupported_reference syntax',
	'css-set-after-data'       => 'unsupported_reference function',
	'css-set-scheme-only'      => 'unsupported_reference function',
	'css-space-flood'          => 'unsupported_reference remote',
	'css-src'                  => 'unsupported_reference function',
	'css-too-large'            => 'unsupported_reference size',
	'css-triple-slash'         => 'unsupported_reference function',
	'css-unknown-function'     => 'unsupported_reference function',
	'css-unknown-rule'         => 'unsupported_reference rule',
	'css-url-scheme-only'      => 'unsupported_reference remote',
	'css-var-url'              => 'unsupported_reference syntax',
	'css-webkit-set'           => 'unsupported_reference function',
	'css-xmlns-cover'          => 'unsupported_reference remote',
	'null-css'                 => 'unsupported_reference',
	'same-hash'                => 'unsupported_reference import',
	'style-attribute-set'      => 'unsupported_reference function',
	'style-block-set'          => 'unsupported_reference function',
	'style-bom'                => 'unsupported_reference function',
	'style-bom-after-file'     => 'unsupported_reference function',
	'style-comment'            => 'unsupported_reference import',
	'svg-paint'                => 'unsupported_reference remote',
	// Page templates.
	'template-comment'         => 'unsupported_reference import',
	'template-link-css'        => 'unsupported_reference',
	'template-link-untyped'    => 'unsupported_reference',
	'template-nbsp'            => 'unsupported_reference remote',
	'template-tab'             => 'unsupported_reference remote',
	'template-too-large'       => 'unsupported_reference size',
	'template-unc'             => 'unsupported_reference remote',
	'xpgt-attribute'           => 'unsupported_reference remote',
	'xpgt-style'               => 'unsupported_reference remote',
	'xpgt-text'                => 'unsupported_reference remote',
);

$files = array();
foreach ( glob( "$args[0]/hostile-*.epub" ) as $file ) {
	$files[ substr( basename( $file, '.epub' ), 8 ) ] = $file;
}
$problems = array();
foreach ( array_keys( array_diff_key( $files, $expected ) ) as $name ) {
	$problems[] = "$name: no expected result";
}
foreach ( array_keys( array_diff_key( $expected, $files ) ) as $name ) {
	$problems[] = "$name: no such fixture";
}
foreach ( array_intersect_key( $files, $expected ) as $name => $file ) {
	$started = microtime( true );
	try {
		Epub_Inspector::inspect( $file );
		$result = 'accepted';
	} catch ( Epub_Error $error ) {
		// Refused markup also names the thing to change; that is checked below.
		$result = trim( $error->getMessage() . ' ' . ( 'unsupported_markup' === $error->getMessage() ? '' : $error->cause ) );
	}
	if ( $expected[ $name ] !== $result ) {
		$problems[] = "$name: $result, expected {$expected[ $name ]}";
	}
	// Refusing must not take the time of a whole request.
	if ( microtime( true ) - $started > 10 ) {
		$problems[] = "$name: took too long";
	}
}
// The author is told the page and what to change in it.
foreach ( array(
	'handler'           => 'attribute',
) as $name => $cause ) {
	try {
		Epub_Inspector::inspect( $files[ $name ] );
	} catch ( Epub_Error $error ) {
		PubliLeaf\Admin\remember_rejection( $error );
		$said = PubliLeaf\Admin\unsupported_markup_message();
		if ( $cause !== $error->cause || ! str_contains( $said, $error->source ) || ! str_ends_with( $error->source, '.xhtml' ) ) {
			$problems[] = "$name: the refusal does not say what to change: $said";
		}
	}
}
if ( $problems ) {
	WP_CLI::error( "FAIL hostile fixtures:\n" . implode( "\n", $problems ) );
}
WP_CLI::log( sprintf( 'PASS all %d hostile fixtures are refused for the expected reason', count( $files ) ) );

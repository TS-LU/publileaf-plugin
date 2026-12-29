<?php
/**
 * Typed scalar request fields.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf;

defined( 'ABSPATH' ) || exit;

/**
 * Read an unslashed HTTP string, rejecting arrays before invoking its sanitizer.
 *
 * @param int      $type     INPUT_GET or INPUT_POST.
 * @param string   $name     Field name.
 * @param callable $sanitize Context-specific sanitizer.
 */
function request_string( int $type, string $name, ?callable $sanitize = null ): ?string {
	$sanitize ??= 'sanitize_text_field';
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Enforce scalar type before the context-specific sanitizer below.
	$value = filter_input( $type, $name, FILTER_UNSAFE_RAW, FILTER_REQUIRE_SCALAR );
	return is_string( $value ) ? $sanitize( $value ) : null;
}

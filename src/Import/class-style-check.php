<?php
/**
 * Lets only known CSS constructs through, so a book cannot load anything from outside itself.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Import;

defined( 'ABSPATH' ) || exit;

/**
 * Small linear reader for CSS: comments, strings, url(), function names and at-rules.
 *
 * Strings outside url() cannot load anything, because every function that would turn one into
 * an address is missing from the allowed list. Anything unclear is rejected.
 */
final class Style_Check {
	private const AT_RULES = array( 'annotation', 'bottom-center', 'bottom-left', 'bottom-left-corner', 'bottom-right', 'bottom-right-corner', 'character-variant', 'container', 'counter-style', 'font-face', 'font-feature-values', 'font-palette-values', 'footnote', 'keyframes', 'layer', 'left-bottom', 'left-middle', 'left-top', 'list', 'media', 'ornaments', 'page', 'property', 'right-bottom', 'right-middle', 'right-top', 'starting-style', 'styleset', 'stylistic', 'supports', 'swash', 'top-center', 'top-left', 'top-left-corner', 'top-right', 'top-right-corner', 'viewport' );

	private const FUNCTIONS = array( 'alpha', 'any', 'attr', 'blur', 'brightness', 'calc', 'circle', 'clamp', 'color', 'color-mix', 'color-stop', 'conic-gradient', 'contrast', 'counter', 'counters', 'cubic-bezier', 'cue', 'dir', 'drop-shadow', 'ellipse', 'env', 'fit-content', 'format', 'from', 'gradient', 'grayscale', 'has', 'hsl', 'hsla', 'hue-rotate', 'hwb', 'inset', 'invert', 'is', 'lab', 'lang', 'lch', 'leader', 'light-dark', 'linear', 'linear-gradient', 'local', 'matrix', 'matrix3d', 'max', 'min', 'minmax', 'not', 'nth-child', 'nth-last-child', 'nth-last-of-type', 'nth-of-type', 'oklab', 'oklch', 'opacity', 'path', 'perspective', 'polygon', 'radial-gradient', 'rect', 'repeat', 'repeating-conic-gradient', 'repeating-linear-gradient', 'repeating-radial-gradient', 'rgb', 'rgba', 'rotate', 'rotate3d', 'rotatex', 'rotatey', 'rotatez', 'round', 'saturate', 'scale', 'scale3d', 'scalex', 'scaley', 'scalez', 'selector', 'sepia', 'sin', 'skew', 'skewx', 'skewy', 'steps', 'string', 'stylistic', 'target-counter', 'target-counters', 'tech', 'to', 'translate', 'translate3d', 'translatex', 'translatey', 'translatez', 'var', 'view', 'where' );

	private const ESCAPE = '\\\\(?:[0-9a-fA-F]{1,6}[ \t\n]?|[^\n0-9a-fA-F])';

	private const NAME = '~\G(?:[A-Za-z0-9_\x80-\xff-]++|' . self::ESCAPE . ')++~';

	/**
	 * Read position.
	 *
	 * @var int
	 */
	private int $at = 0;

	/**
	 * Holds one stylesheet.
	 *
	 * @param string $css   Style text with line feeds as its only line breaks.
	 * @param string $path  Book path of the file the styles are in.
	 * @param array  $files Files of the book, keyed by path.
	 */
	private function __construct( private readonly string $css, private readonly string $path, private readonly array $files ) {}

	/**
	 * Rejects styles that hold anything outside the allowed constructs.
	 *
	 * @param string $css   Style text.
	 * @param string $path  Book path of the file the styles are in.
	 * @param array  $files   Files of the book, keyed by path.
	 * @param bool   $is_file Whether the text is a whole stylesheet file.
	 * @throws Epub_Error When the styles are not allowed.
	 */
	public static function check( string $css, string $path, array $files, bool $is_file = false ): void {
		// Only a file has a byte order mark that browsers skip; elsewhere it is part of a name.
		if ( $is_file && str_starts_with( $css, "\xEF\xBB\xBF" ) ) {
			$css = substr( $css, 3 );
		}
		$css    = str_replace( array( "\r\n", "\r", "\f" ), "\n", $css );
		$reader = new self( $css, $path, $files );
		if ( str_contains( $css, "\x00" ) ) {
			$reader->reject( 'syntax' );
		}
		$reader->scan();
	}

	/**
	 * Walks the whole style text.
	 */
	private function scan(): void {
		$length = strlen( $this->css );
		while ( $this->at < $length ) {
			Book_Archive::check_time();
			if ( $this->comment() ) {
				continue;
			}
			$char = $this->css[ $this->at ];
			if ( '"' === $char || "'" === $char ) {
				$this->quoted();
				continue;
			}
			if ( '@' === $char ) {
				++$this->at;
				$name = $this->name();
				if ( null !== $name ) {
					$this->at_rule( $name );
				}
				continue;
			}
			// "#name" is one token, so a bracket after it opens a plain block and never a function.
			if ( '#' === $char ) {
				++$this->at;
				$this->name();
				continue;
			}
			$name = $this->name();
			if ( null !== $name ) {
				if ( $this->next( '(' ) ) {
					$this->call( $name );
				}
				continue;
			}
			if ( '\\' === $char ) {
				$this->reject( 'syntax' );
			}
			if ( null === $this->take( '~\G[^"\'/#@\\\\A-Za-z0-9_\x80-\xff-]++~' ) ) {
				++$this->at;
			}
		}
	}

	/**
	 * Judges an at-rule.
	 *
	 * @param string $name Rule name without the at sign.
	 */
	private function at_rule( string $name ): void {
		$base = $this->base( $name );
		if ( 'namespace' === $base ) {
			$this->space_name();
		} elseif ( 'charset' === $base ) {
			if ( null === $this->take( '~\G[ \t\n]*+(?:"utf-8"|\'utf-8\')[ \t\n]*+;~i' ) ) {
				$this->reject( 'charset' );
			}
		} elseif ( 'import' === $base ) {
			$this->reject( 'import' );
		} elseif ( ! in_array( $base, self::AT_RULES, true ) ) {
			$this->reject( 'rule', '@' . $name );
		}
	}

	/**
	 * Reads a namespace rule. Its address is a name and is never loaded.
	 */
	private function space_name(): void {
		$this->blank();
		$name = $this->name();
		if ( null !== $name && ! $this->next( '(' ) ) {
			$this->blank();
			$name = $this->name();
			if ( null !== $name && ! $this->next( '(' ) ) {
				$this->reject( 'syntax' );
			}
		}
		if ( null === $name ) {
			$this->quoted();
		} elseif ( 'url' === $name ) {
			$this->address();
		} else {
			$this->reject( 'syntax' );
		}
		$this->blank();
		if ( ! $this->next( ';' ) ) {
			$this->reject( 'syntax' );
		}
	}

	/**
	 * Judges a function call.
	 *
	 * @param string $name Function name.
	 */
	private function call( string $name ): void {
		if ( 'url' === $name ) {
			$this->target( $this->address() );
		} elseif ( ! in_array( $this->base( $name ), self::FUNCTIONS, true ) ) {
			$this->reject( 'function', $name );
		}
	}

	/**
	 * Reads the inside of url() up to its closing bracket.
	 *
	 * @return string The decoded address.
	 */
	private function address(): string {
		$this->take( '~\G[ \t\n]*+~' );
		$quoted = in_array( $this->css[ $this->at ] ?? '', array( '"', "'" ), true );
		$raw    = $quoted ? substr( $this->quoted(), 1, -1 ) : (string) $this->take( '~\G(?:[^\x00-\x20"\'()\\\\\x7f]++|' . self::ESCAPE . ')++~' );
		if ( $quoted ) {
			$this->blank();
		} else {
			$this->take( '~\G[ \t\n]*+~' );
		}
		if ( ! $this->next( ')' ) ) {
			$this->reject( 'syntax' );
		}
		return trim( $this->decode( $raw ), ' ' );
	}

	/**
	 * Allows a file of the book, an embedded image or font, or a reference within the page.
	 *
	 * @param string $address Decoded address.
	 */
	private function target( string $address ): void {
		// Browsers drop control characters, which would change what the address means.
		if ( $this->found( '/[\x00-\x1f\x7f]/', $address ) ) {
			$this->reject( 'remote', $address );
		}
		if ( str_starts_with( $address, '#' ) || $this->found( '~\Adata:(?:image/|font/|application/(?:x-font|font-|vnd\.ms-|octet-stream))~i', $address ) ) {
			return;
		}
		$outside = str_starts_with( $address, '//' ) || str_contains( $address, ':' ) || str_contains( $address, '\\' );
		$file    = substr( $address, 0, strcspn( $address, '?#' ) );
		try {
			$target = Book_Archive::resolve( $this->path, $file );
		} catch ( Epub_Error ) {
			$this->reject( $outside ? 'remote' : 'missing', $address );
		}
		if ( $outside || ! isset( $this->files[ $target ] ) ) {
			$this->reject( $outside ? 'remote' : 'missing', $address );
		}
	}

	/**
	 * Reads a name, if one starts here.
	 *
	 * @return string|null Decoded, lower-case name.
	 */
	private function name(): ?string {
		$raw = $this->take( self::NAME );
		return null === $raw ? null : strtolower( $this->decode( $raw ) );
	}

	/**
	 * Drops a vendor prefix.
	 *
	 * @param string $name Name.
	 * @return string
	 */
	private function base( string $name ): string {
		foreach ( array( '-webkit-', '-moz-', '-ms-', '-o-', '-epub-', '-adobe-' ) as $prefix ) {
			if ( str_starts_with( $name, $prefix ) ) {
				return substr( $name, strlen( $prefix ) );
			}
		}
		return $name;
	}

	/**
	 * Reads a quoted string.
	 *
	 * @return string The string with its quotes.
	 */
	private function quoted(): string {
		$text = $this->take( '~\G(?:"(?:[^"\\\\\n]++|\\\\.)*+"|\'(?:[^\'\\\\\n]++|\\\\.)*+\')~s' );
		if ( null === $text ) {
			$this->reject( 'syntax' );
		}
		return $text;
	}

	/**
	 * Skips a comment, if one starts here.
	 *
	 * @return bool
	 */
	private function comment(): bool {
		if ( '/*' !== substr( $this->css, $this->at, 2 ) ) {
			return false;
		}
		$end = strpos( $this->css, '*/', $this->at + 2 );
		if ( false === $end ) {
			$this->reject( 'syntax' );
		}
		$this->at = $end + 2;
		return true;
	}

	/**
	 * Skips white space and comments.
	 */
	private function blank(): void {
		do {
			$this->take( '~\G[ \t\n]*+~' );
		} while ( $this->comment() );
	}

	/**
	 * Consumes one expected character.
	 *
	 * @param string $char Character.
	 * @return bool
	 */
	private function next( string $char ): bool {
		if ( ( $this->css[ $this->at ] ?? '' ) !== $char ) {
			return false;
		}
		++$this->at;
		return true;
	}

	/**
	 * Consumes what the pattern matches here.
	 *
	 * @param string $pattern Anchored pattern.
	 * @return string|null
	 */
	private function take( string $pattern ): ?string {
		if ( ! $this->found( $pattern, $this->css, $this->at, $hit ) ) {
			return null;
		}
		$this->at += strlen( $hit[0] );
		return $hit[0];
	}

	/**
	 * Matches and fails closed when the matcher gives up.
	 *
	 * @param string $pattern Pattern.
	 * @param string $subject Text.
	 * @param int    $offset  Start position.
	 * @param array  $hit     Match, by reference.
	 * @return bool
	 */
	private function found( string $pattern, string $subject, int $offset = 0, ?array &$hit = null ): bool {
		$result = preg_match( $pattern, $subject, $hit, 0, $offset );
		// A matcher that gave up must never look like a clean miss.
		if ( false === $result || PREG_NO_ERROR !== preg_last_error() ) {
			$this->reject( 'syntax' );
		}
		return 1 === $result;
	}

	/**
	 * Resolves CSS escapes.
	 *
	 * @param string $text Raw text.
	 * @return string
	 */
	private function decode( string $text ): string {
		$decoded = preg_replace_callback(
			'/\\\\(?:([0-9a-fA-F]{1,6})[ \t\n]?|\n|(.))/s',
			static function ( array $escape ): string {
				if ( isset( $escape[2] ) ) {
					return $escape[2];
				}
				return isset( $escape[1] ) ? self::utf8( (int) hexdec( $escape[1] ) ) : '';
			},
			$text
		);
		if ( null === $decoded || PREG_NO_ERROR !== preg_last_error() ) {
			$this->reject( 'syntax' );
		}
		return $decoded;
	}

	/**
	 * Stops the import and keeps what the author needs to fix the file.
	 *
	 * @param string $cause   Cause code.
	 * @param string $subject Rejected name or address.
	 * @throws Epub_Error Always.
	 */
	private function reject( string $cause, string $subject = '' ): never {
		// Shown only through esc_html().
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		throw new Epub_Error( 'unsupported_reference', $this->path, $cause, Book_Archive::clip( $subject, 80 ) );
	}

	/**
	 * Encodes a code point as UTF-8, the way CSS reads an escape.
	 *
	 * @param int $code Code point.
	 * @return string
	 */
	private static function utf8( int $code ): string {
		if ( 0 === $code || $code > 0x10FFFF || ( $code >= 0xD800 && $code <= 0xDFFF ) ) {
			$code = 0xFFFD;
		}
		if ( $code < 0x80 ) {
			return chr( $code );
		}
		if ( $code < 0x800 ) {
			return chr( 0xC0 | $code >> 6 ) . chr( 0x80 | $code & 0x3F );
		}
		if ( $code < 0x10000 ) {
			return chr( 0xE0 | $code >> 12 ) . chr( 0x80 | $code >> 6 & 0x3F ) . chr( 0x80 | $code & 0x3F );
		}
		return chr( 0xF0 | $code >> 18 ) . chr( 0x80 | $code >> 12 & 0x3F ) . chr( 0x80 | $code >> 6 & 0x3F ) . chr( 0x80 | $code & 0x3F );
	}
}

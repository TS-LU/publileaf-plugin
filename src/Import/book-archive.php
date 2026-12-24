<?php
/**
 * Bounded, read-only access to EPUB and CBZ container entries.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Import;

final class Book_Archive {
	// The second limit bounds our own marked copy, whose re-encoded pages can be larger than the originals.
	public const MAX_ARCHIVE_BYTES   = 128 * 1024 * 1024;
	public const MAX_COPY_BYTES      = 512 * 1024 * 1024;
	private const MAX_EXPANDED_BYTES = 512 * 1024 * 1024;
	private const MAX_ASSET_BYTES    = 64 * 1024 * 1024;
	private const MAX_MARKUP_BYTES   = 4 * 1024 * 1024;
	private const MAX_XML_TOTAL      = 24 * 1024 * 1024;
	private const MAX_ENTRIES        = 8000;
	private const MAX_EXTRA_BYTES    = 1024 * 1024;
	private const MAX_COMMENT_BYTES  = 4096;
	// Everything taken from a book is limited before the first costly step reads it.
	private const MAX_NAME_BYTES      = 1024;
	private const MAX_REFERENCE_BYTES = 3 * self::MAX_NAME_BYTES;
	private const MAX_NAMESPACES      = 1000;
	private const MAX_FOLDERS         = 32;
	// Tags of all markup files together, far above what a long book holds.
	private const MAX_TAGS = 1500000;
	// Reordering a long run of combining marks takes quadratic time; real text has no such run.
	private const MARK_RUN = '~\p{M}{31}~u';
	// More attributes on one tag than any exporter writes; parsers compare them in pairs.
	private const CROWDED_TAG = '~<[^\s<>/!?]++(?:\s++[^\s=<>/]++\s*+=\s*+(?:"[^"<]*+"|\'[^\'<]*+\')){257}~';
	// Readers and disks may drop these, and would then open another file than the one checked.
	private const TRIMMED_NAMES = '~[. ](?:/|\z)|(?:\A|/) ~';
	// The start of a ZIP entry, with any method a reader could unpack.
	private const ENTRY_HEADER = '/PK\x03\x04.{4}[\x00\x08\x09\x0c\x0e\x5d\x5f\x62\x63]\x00/s';
	// The characters of code page 437 from byte 128 on.
	private const CP437 = "ÇüéâäàåçêëèïîìÄÅÉæÆôöòûùÿÖÜ¢£¥₧ƒáíóúñÑªº¿⌐¬½¼¡«»░▒▓│┤╡╢╖╕╣║╗╝╜╛┐└┴┬├─┼╞╟╚╔╩╦╠═╬╧╨╤╥╙╘╒╓╫╪┘┌█▄▌▐▀αßΓπΣσµτΦΘΩδ∞φε∩≡±≥≤⌠⌡÷≈°∙·√ⁿ²■\u{a0}";

	/**
	 * Most seconds the check of one file may take, so that an input the limits
	 * miss is refused instead of blocking the server.
	 *
	 * @var float
	 */
	public static float $seconds = 25.0;

	/**
	 * When the running check has to stop, or zero outside a check.
	 *
	 * @var float
	 */
	private static float $deadline = 0.0;

	private array $entries = array();
	private int $xml_bytes = 0;
	/**
	 * Tags seen in the markup files so far.
	 *
	 * @var int
	 */
	private int $tags = 0;

	private function __construct( private \ZipArchive $zip ) {}

	/**
	 * Open the local archive for the duration of a read-only operation.
	 *
	 * @param string   $file      Local archive.
	 * @param callable $inspect   Reads from the opened archive and returns its result.
	 * @param string   $format    Either epub or cbz.
	 * @param int      $max_bytes Largest accepted file.
	 */
	public static function read( string $file, callable $inspect, string $format = 'epub', int $max_bytes = self::MAX_ARCHIVE_BYTES ): array {
		if ( ! class_exists( \ZipArchive::class ) || ! class_exists( \DOMDocument::class ) ) {
			throw new Epub_Error( 'missing_extensions' );
		}

		$local_file = realpath( $file );
		if ( false === $local_file || ! is_file( $local_file ) || ! is_readable( $local_file ) ) {
			throw new Epub_Error( 'unreadable_file' );
		}

		$size = filesize( $local_file );
		if ( false === $size || $size > $max_bytes ) {
			throw new Epub_Error( 'archive_limit' );
		}

		$outer          = self::$deadline;
		self::$deadline = $outer ? $outer : microtime( true ) + self::$seconds;
		try {
			return self::open( $local_file, $size, $inspect, $format );
		} finally {
			self::$deadline = $outer;
		}
	}

	/**
	 * Stops a check that has used up its time. Called in every loop over the content of a file.
	 *
	 * @throws Epub_Error When the time is over.
	 */
	public static function check_time(): void {
		if ( self::$deadline && microtime( true ) > self::$deadline ) {
			throw new Epub_Error( 'time_limit' );
		}
	}

	/**
	 * Reads an archive within the running time limit.
	 *
	 * @param string   $local_file Archive.
	 * @param int      $size       Its size in bytes.
	 * @param callable $inspect    Takes the opened archive.
	 * @param string   $format     'epub' or 'cbz'.
	 * @throws Epub_Error When the file is refused.
	 */
	private static function open( string $local_file, int $size, callable $inspect, string $format ): array {
		self::check_headers( $local_file, $size );
		$zip = new \ZipArchive();
		if ( true !== $zip->open( $local_file, \ZipArchive::RDONLY ) ) {
			throw new Epub_Error( 'invalid_archive' );
		}

		try {
			$archive = new self( $zip );
			$archive->index_entries( $format );
			return $inspect( $archive );
		} finally {
			$zip->close();
		}
	}

	/**
	 * Refuses what would let a reader or unpacker see other files than the check does:
	 * extra fields that create links, a local header with another name, and a second
	 * Unicode name. PHP exposes none of these, so the directory and headers are read here.
	 * A file that is no ZIP archive is left to the caller.
	 *
	 * @param string $file Local archive.
	 * @param int    $size Its size.
	 * @throws Epub_Error When one is present or the directory cannot be followed.
	 */
	private static function check_headers( string $file, int $size ): void {
		// phpcs:disable WordPress.WP.AlternativeFunctions
		$handle = fopen( $file, 'rb' );
		if ( false === $handle ) {
			throw new Epub_Error( 'unreadable_file' );
		}
		$read = static function ( int $offset, int $length ) use ( $handle ): string {
			if ( $length < 1 || $offset < 0 || 0 !== fseek( $handle, $offset ) ) {
				return '';
			}
			return (string) fread( $handle, $length );
		};
		try {
			$tail = $read( max( 0, $size - 65557 ), min( $size, 65557 ) );
			$end  = strpos( $tail, "PK\x05\x06" );
			if ( false === $end ) {
				return;
			}
			// Programs differ in which end record they take, so there is only one, at the very end.
			if ( strrpos( $tail, "PK\x05\x06" ) !== $end || strlen( $tail ) < $end + 22
				|| strlen( $tail ) !== $end + 22 + unpack( 'v', substr( $tail, $end + 20, 2 ) )[1] ) {
				throw new Epub_Error( 'invalid_archive' );
			}
			// Some programs give up on a long comment or look for records inside it.
			$comment = substr( $tail, $end + 22 );
			if ( strlen( $comment ) > self::MAX_COMMENT_BYTES || preg_match( '/PK(\x01\x02|\x03\x04|\x06[\x06\x07])/', $comment ) ) {
				throw new Epub_Error( 'invalid_archive' );
			}
			$directory = self::directory( $read, $size - strlen( $tail ) + $end, substr( $tail, $end, 22 ) );

			$at      = $directory['offset'];
			$entries = array();
			$names   = array();
			$spent   = 0;
			for ( $index = 0; $index < $directory['count']; ++$index ) {
				$header = $read( $at, 46 );
				if ( 46 !== strlen( $header ) || ! str_starts_with( $header, "PK\x01\x02" ) ) {
					throw new Epub_Error( 'invalid_archive' );
				}
				$central = unpack( 'vflags/vmethod/Vtime/Vcrc/Vpacked/Vsize/vname/vextra/vcomment', substr( $header, 8, 26 ) );
				$start   = unpack( 'V', substr( $header, 42, 4 ) )[1];
				// Both headers count, which bounds the work a directory can ask for.
				$spent += $central['extra'];
				if ( $spent > self::MAX_EXTRA_BYTES ) {
					throw new Epub_Error( 'archive_limit' );
				}
				if ( $central['name'] > self::MAX_NAME_BYTES ) {
					throw new Epub_Error( 'invalid_path' );
				}
				$name  = $read( $at + 46, $central['name'] );
				$extra = self::extra_fields( $read( $at + 46 + $central['name'], $central['extra'] ) );
				list( $central['size'], $central['packed'], $start ) = self::wide( array( $central['size'], $central['packed'], $start ), $extra[1] ?? '' );
				// Nothing may claim to reach past the directory; this bounds every later step.
				foreach ( array( $central['size'], $central['packed'], $start ) as $value ) {
					if ( $value < 0 ) {
						throw new Epub_Error( 'invalid_archive' );
					}
				}
				if ( $start > $directory['offset'] || $central['packed'] > $directory['offset'] ) {
					throw new Epub_Error( 'invalid_archive' );
				}
				if ( isset( $entries[ $start ] ) ) {
					throw new Epub_Error( 'invalid_archive' );
				}

				$front = $read( $start, 30 );
				if ( 30 !== strlen( $front ) || ! str_starts_with( $front, "PK\x03\x04" ) ) {
					throw new Epub_Error( 'invalid_archive' );
				}
				$local  = unpack( 'vflags/vmethod/Vtime/Vcrc/Vpacked/Vsize/vname/vextra', substr( $front, 6, 24 ) );
				$spent += $local['extra'];
				if ( $spent > self::MAX_EXTRA_BYTES ) {
					throw new Epub_Error( 'archive_limit' );
				}
				$other = self::extra_fields( $read( $start + 30 + $local['name'], $local['extra'] ) );
				if ( $local['name'] !== $central['name'] || str_contains( $name, "\0" ) || $read( $start + 30, $local['name'] ) !== $name ) {
					throw new Epub_Error( 'invalid_path' );
				}
				// A reader that trusts the local header must unpack the same bytes.
				list( $local['size'], $local['packed'] ) = self::wide( array( $local['size'], $local['packed'] ), $other[1] ?? '' );
				$later                                   = 0 !== ( $central['flags'] & 8 );
				foreach ( array( 'flags', 'method', 'crc', 'packed', 'size' ) as $key ) {
					if ( $local[ $key ] !== $central[ $key ] && ! ( $later && 0 === $local[ $key ] && 'flags' !== $key && 'method' !== $key ) ) {
						throw new Epub_Error( 'invalid_archive' );
					}
				}
				// A second name must be the same in both headers and belong to the first.
				$second = $extra[0x7075] ?? null;
				if ( ( $other[0x7075] ?? null ) !== $second || ( null !== $second
					&& ( substr( $second, 0, 5 ) !== "\x01" . pack( 'V', crc32( $name ) ) || substr( $second, 5 ) !== ( preg_match( '//u', $name ) ? $name : self::code_page( $name ) ) ) ) ) {
					throw new Epub_Error( 'invalid_path' );
				}
				// ASi Unix and libarchive fields can each turn an entry into a link.
				$extra += $other;
				if ( isset( $extra[0x756E] ) || isset( $extra[0x6C78] ) ) {
					throw new Epub_Error( 'unsupported_resource' );
				}
				$data = $start + 30 + $local['name'] + $local['extra'];
				// With a size of zero the check reads nothing, so there must be nothing an unpacker could write.
				if ( 0 === $central['size'] && 0 !== $central['packed'] && 0 === ( $central['flags'] & 1 )
					&& ! ( 8 === $central['method'] && $central['packed'] <= 5 && in_array( $read( $data, $central['packed'] ), array( "\x03\x00", "\x01\x00\x00\xff\xff" ), true ) ) ) {
					throw new Epub_Error( 'invalid_archive' );
				}
				$entries[ $start ] = array( $data + $central['packed'], $later, $central, $data );
				// Programs that ignore the Unicode name or flag read the first name as code page 437.
				$decoded = 0 !== ( $central['flags'] & 0x800 ) ? $name : self::code_page( $name );
				$path    = rtrim( $decoded, '/' );
				if ( ! self::valid_name( $path ) ) {
					throw new Epub_Error( 'invalid_path' );
				}
				$names[] = $decoded;
				$at     += 46 + $central['name'] + $central['extra'] + $central['comment'];
			}
			if ( $at !== $directory['offset'] + $directory['length'] ) {
				throw new Epub_Error( 'invalid_archive' );
			}
			if ( self::names_collide( $names ) ) {
				throw new Epub_Error( 'invalid_path' );
			}
			self::check_gaps( $read, $entries, $directory['offset'] );
		} finally {
			fclose( $handle );
		}
		// phpcs:enable WordPress.WP.AlternativeFunctions
	}

	/**
	 * Finds the directory, and refuses end records that name two different ones.
	 *
	 * @param \Closure $read   Reads a part of the archive.
	 * @param int      $finish Position of the end record.
	 * @param string   $end    The end record without its comment.
	 * @return array{count: int, length: int, offset: int}
	 * @throws Epub_Error When the records disagree.
	 */
	private static function directory( \Closure $read, int $finish, string $end ): array {
		$short   = unpack( 'vdisk/vstart/vhere/vcount/Vlength/Voffset', substr( $end, 4, 16 ) );
		$locator = $finish >= 20 ? $read( $finish - 20, 20 ) : '';
		$full    = $short;
		if ( str_starts_with( $locator, "PK\x06\x07" ) ) {
			// Some programs prefer these records even when the short one needs no help.
			$finish -= 76;
			$record  = $read( $finish, 56 );
			if ( unpack( 'P', substr( $locator, 8, 8 ) )[1] !== $finish || 56 !== strlen( $record )
				|| ! str_starts_with( $record, "PK\x06\x06" ) || 44 !== unpack( 'P', substr( $record, 4, 8 ) )[1] ) {
				throw new Epub_Error( 'invalid_archive' );
			}
			$full = unpack( 'Vdisk/Vstart/Phere/Pcount/Plength/Poffset', substr( $record, 16, 40 ) );
			foreach ( array(
				'disk'   => 0xFFFF,
				'start'  => 0xFFFF,
				'here'   => 0xFFFF,
				'count'  => 0xFFFF,
				'length' => 0xFFFFFFFF,
				'offset' => 0xFFFFFFFF,
			) as $name => $moved ) {
				if ( $short[ $name ] !== $moved && $short[ $name ] !== $full[ $name ] ) {
					throw new Epub_Error( 'invalid_archive' );
				}
			}
		}
		if ( $full['count'] > self::MAX_ENTRIES ) {
			throw new Epub_Error( 'archive_limit' );
		}
		if ( 0 !== $full['disk'] || 0 !== $full['start'] || $full['here'] !== $full['count'] || $full['count'] < 0
			|| $full['offset'] < 0 || $full['length'] < 0 || $full['offset'] + $full['length'] !== $finish ) {
			throw new Epub_Error( 'invalid_archive' );
		}
		return $full;
	}

	/**
	 * Takes the values that did not fit into a header from the 64-bit field,
	 * which lists only those, in the order of the header.
	 *
	 * @param int[]  $values Values of the header.
	 * @param string $field  Contents of the 64-bit field.
	 * @return int[]
	 * @throws Epub_Error When the field is too short.
	 */
	private static function wide( array $values, string $field ): array {
		$at = 0;
		foreach ( $values as $key => $value ) {
			if ( 0xFFFFFFFF === $value ) {
				if ( strlen( $field ) < $at + 8 ) {
					throw new Epub_Error( 'invalid_archive' );
				}
				$values[ $key ] = unpack( 'P', substr( $field, $at, 8 ) )[1];
				$at            += 8;
			}
		}
		return $values;
	}

	/**
	 * Refuses bytes that belong to no listed entry: a program that reads the
	 * file from the front could find further files in them.
	 *
	 * @param \Closure $read    Reads a part of the archive.
	 * @param array    $entries End of the data, descriptor flag and values by position.
	 * @param int      $finish  Position of the directory.
	 * @throws Epub_Error When the entries do not fill the space before the directory.
	 */
	private static function check_gaps( \Closure $read, array $entries, int $finish ): void {
		ksort( $entries );
		$next = array_keys( $entries );
		if ( $entries && 0 !== $next[0] ) {
			throw new Epub_Error( 'invalid_archive' );
		}
		$next[] = $finish;
		$index  = 0;
		foreach ( $entries as list( $end, $later, $values, $data ) ) {
			self::check_time();
			$gap = $next[ ++$index ] - $end;
			// Checked first, so that the search below never covers another entry or a made-up length.
			if ( $later ? $gap < 12 || $gap > 24 : 0 !== $gap ) {
				throw new Epub_Error( 'invalid_archive' );
			}
			// Without sizes in front, a front-to-back reader takes the next header it sees.
			if ( $later && self::holds_header( $read, $data, $end ) ) {
				throw new Epub_Error( 'invalid_archive' );
			}
			if ( ! $later ) {
				continue;
			}
			// The sizes follow the data, with or without a signature, in 32 or 64 bits.
			$found = $read( $end, $gap );
			$found = 16 === $gap || 24 === $gap ? ( str_starts_with( $found, "PK\x07\x08" ) ? substr( $found, 4 ) : '' ) : $found;
			$size  = strlen( $found ) > 12 ? 'P' : 'V';
			if ( '' === $found || pack( 'V' . $size . '2', $values['crc'], $values['packed'], $values['size'] ) !== $found ) {
				throw new Epub_Error( 'invalid_archive' );
			}
		}
	}

	/**
	 * Whether a part of the archive looks like it starts another entry.
	 *
	 * @param \Closure $read Reads a part of the archive.
	 * @param int      $from Start of the part.
	 * @param int      $to   End of the part.
	 */
	private static function holds_header( \Closure $read, int $from, int $to ): bool {
		// The pieces overlap by one byte less than a match is long.
		for ( ; $from < $to; $from += 1048576 ) {
			self::check_time();
			if ( preg_match( self::ENTRY_HEADER, $read( $from, min( 1048576 + 9, $to - $from ) ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A name as code page 437 reads it.
	 *
	 * @param string $name Bytes of the name.
	 */
	private static function code_page( string $name ): string {
		static $characters = null;
		$characters      ??= array_combine( array_map( 'chr', range( 128, 255 ) ), preg_split( '//u', self::CP437, -1, PREG_SPLIT_NO_EMPTY ) );
		return strtr( $name, $characters );
	}

	/**
	 * Splits the extra data of a ZIP header into its fields.
	 *
	 * @param string $data Extra data.
	 * @return array<int, string> Contents by field number.
	 * @throws Epub_Error When a field that places or names a file appears twice.
	 */
	private static function extra_fields( string $data ): array {
		$fields = array();
		$length = strlen( $data );
		for ( $at = 0; $at + 4 <= $length; $at += 4 + $field['length'] ) {
			$field = unpack( 'vid/vlength', substr( $data, $at, 4 ) );
			if ( isset( $fields[ $field['id'] ] ) && ( 1 === $field['id'] || 0x7075 === $field['id'] ) ) {
				throw new Epub_Error( 'invalid_archive' );
			}
			$fields[ $field['id'] ] = substr( $data, $at + 4, $field['length'] );
		}
		return $fields;
	}

	private function index_entries( string $format ): void {
		if ( $this->zip->numFiles > self::MAX_ENTRIES ) {
			throw new Epub_Error( 'archive_limit' );
		}

		$total = 0;
		for ( $index = 0; $index < $this->zip->numFiles; ++$index ) {
			$entry = $this->zip->statIndex( $index );
			if ( false === $entry ) {
				throw new Epub_Error( 'invalid_archive' );
			}

			$path = rtrim( $entry['name'], '/' );
			// This may be the second name of the entry, which the header check saw only as bytes.
			if ( ! self::valid_name( $path ) || isset( $this->entries[ $path ] ) ) {
				throw new Epub_Error( 'invalid_path' );
			}

			if ( ( $entry['encryption_method'] ?? 0 ) !== 0 || 'META-INF/encryption.xml' === $path ) {
				throw new Epub_Error( 'encrypted_archive' );
			}
			// A link unpacked to disk would lead a reader to a file that was not checked.
			// Some unpackers create links whatever system the entry claims to come from.
			if ( $this->zip->getExternalAttributesIndex( $index, $system, $attributes )
				&& ! in_array( ( $attributes >> 16 ) & 0170000, array( 0, 0040000, 0100000 ), true ) ) {
				throw new Epub_Error( 'unsupported_resource' );
			}

			$total += $entry['size'];
			if ( $entry['size'] < 0 || $entry['size'] > self::MAX_ASSET_BYTES || $total > self::MAX_EXPANDED_BYTES ) {
				throw new Epub_Error( 'archive_limit' );
			}

			$this->entries[ $path ] = $entry;
		}
		if ( self::names_collide( array_map( 'strval', array_keys( $this->entries ) ) ) ) {
			throw new Epub_Error( 'invalid_path' );
		}

		if ( 'cbz' === $format ) {
			return;
		}
		$mimetype = $this->entries['mimetype'] ?? array();
		if ( ( $mimetype['index'] ?? null ) !== 0 || $mimetype['comp_method'] !== \ZipArchive::CM_STORE
			|| 20 !== $mimetype['size'] || 'application/epub+zip' !== $this->entry_bytes( $mimetype ) ) {
			throw new Epub_Error( 'invalid_mimetype' );
		}
	}

	/**
	 * The content of an entry, if it is as long as the archive says.
	 *
	 * @param array $entry Entry as ZipArchive describes it.
	 */
	private function entry_bytes( array $entry ): string|false {
		// One byte more than declared is asked for, so that a size that is too small shows.
		$bytes = $this->zip->getFromIndex( $entry['index'], $entry['size'] + 1 );
		return false !== $bytes && strlen( $bytes ) === $entry['size'] ? $bytes : false;
	}

	public function file_names(): array {
		return array_values(
			array_map(
				static fn( array $entry ): string => $entry['name'],
				array_filter( $this->entries, static fn( array $entry ): bool => ! str_ends_with( $entry['name'], '/' ) )
			)
		);
	}

	public function has_file( string $path ): bool {
		$entry = $this->entries[ $path ] ?? null;

		return null !== $entry && ! str_ends_with( $entry['name'], '/' );
	}

	public function image( string $path ): string {
		if ( ! $this->has_file( $path ) ) {
			throw new Epub_Error( 'missing_resource' );
		}
		$entry = $this->entries[ $path ];
		if ( $entry['size'] < 1 || $entry['size'] > 12 * 1024 * 1024 ) {
			throw new Epub_Error( 'image_limit' );
		}
		$image = $this->entry_bytes( $entry );
		if ( false === $image ) {
			throw new Epub_Error( 'invalid_image' );
		}
		return $image;
	}

	/**
	 * The bytes of a file that xml() has read and checked, without counting them again.
	 *
	 * @param string $path Book path.
	 */
	public function source( string $path ): string {
		self::check_time();
		return (string) $this->entry_bytes( $this->entries[ $path ] );
	}

	/**
	 * A bounded UTF-8 text entry, such as a stylesheet.
	 *
	 * @param string $path Entry path inside the archive.
	 * @throws Epub_Error When the entry is missing, too large or not UTF-8.
	 */
	public function text( string $path ): string {
		if ( ! $this->has_file( $path ) ) {
			throw new Epub_Error( 'missing_resource' );
		}
		$entry            = $this->entries[ $path ];
		$this->xml_bytes += $entry['size'];
		if ( $entry['size'] > self::MAX_MARKUP_BYTES || $this->xml_bytes > self::MAX_XML_TOTAL ) {
			throw new Epub_Error( 'markup_limit' );
		}
		$text = 0 === $entry['size'] ? '' : $this->entry_bytes( $entry );
		// Another encoding could hide addresses from the checks that read this text.
		if ( false === $text || ! preg_match( '//u', $text ) || str_contains( $text, "\x00" ) ) {
			throw new Epub_Error( 'unsupported_reference' );
		}
		return $text;
	}

	public function xml( string $path ): \DOMDocument {
		self::check_time();
		if ( ! $this->has_file( $path ) ) {
			throw new Epub_Error( 'missing_resource' );
		}

		$entry            = $this->entries[ $path ];
		$this->xml_bytes += $entry['size'];
		if ( $entry['size'] < 1 || $entry['size'] > self::MAX_MARKUP_BYTES || $this->xml_bytes > self::MAX_XML_TOTAL ) {
			throw new Epub_Error( 'markup_limit' );
		}

		$xml = $this->entry_bytes( $entry );
		if ( false === $xml || ! preg_match( '//u', $xml ) || str_contains( $xml, "\x00" ) ) {
			throw new Epub_Error( 'invalid_xml' );
		}
		// The limits below read the bytes, so the parser may not be told to read them otherwise.
		if ( preg_match( '~\A(?:\xEF\xBB\xBF)?<\?xml\s[^>]*?\sencoding\s*+=\s*+(?!["\']utf-8["\'])~i', $xml ) ) {
			throw new Epub_Error( 'invalid_xml' );
		}
		$this->tags += substr_count( $xml, '<' );
		if ( $this->tags > self::MAX_TAGS || 0 !== preg_match( self::CROWDED_TAG, $xml )
			|| preg_match_all( '~\sxmlns(?::[^\s=<>]++)?+\s*+=~', $xml ) > self::MAX_NAMESPACES ) {
			throw new Epub_Error( 'markup_limit' );
		}
		$xml = self::without_standard_doctype( $xml );
		// The document type of the contents list that older EPUB files carry.
		$xml = preg_replace( '~\A(?:\xEF\xBB\xBF)?(?:<\?xml\s[^>]*?\?>)?(?:\s++|<!--(?:(?!-->).)*+-->)*+\K<!DOCTYPE\s+ncx\s+PUBLIC\s+(["\'])-//NISO//DTD ncx 2005-1//EN\1\s+(["\'])http://www\.daisy\.org/z3986/2005/ncx-2005-1\.dtd\2\s*>~s', '', $xml, 1 ) ?? '<!DOCTYPE';
		// Only the bare HTML5 doctype may remain: no identifiers and no internal subset.
		if ( str_contains( preg_replace( '/<!DOCTYPE\s+html\s*>/', '', $xml, 1 ) ?? '<!DOCTYPE', '<!DOCTYPE' ) ) {
			throw new Epub_Error( 'invalid_xml' );
		}

		$document = new \DOMDocument();
		if ( ! @$document->loadXML( $xml, LIBXML_NONET ) ) {
			throw new Epub_Error( 'invalid_xml' );
		}
		// DOM property names are not ours.
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		// Another declared encoding could hide a document type from the check on the bytes, so ask the parser too.
		$doctype = $document->doctype;
		if ( ( $document->xmlEncoding && 0 !== strcasecmp( $document->xmlEncoding, 'utf-8' ) )
			|| ( $doctype && ( 'html' !== $doctype->name || $doctype->publicId || $doctype->systemId || $doctype->internalSubset ) ) ) {
			throw new Epub_Error( 'invalid_xml' );
		}
		// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

		return $document;
	}

	/**
	 * Takes out the XHTML 1 doctype that EPUB 2 books use and writes their named characters
	 * directly, so that the parser never needs a document type definition.
	 *
	 * @param string $xml Markup of a book file.
	 * @return string The markup, unchanged if it has no such doctype.
	 * @throws Epub_Error When the markup cannot be read.
	 */
	private static function without_standard_doctype( string $xml ): string {
		// Only before the first element is it a document type; anywhere else it is text.
		$doctype = '~\A(?:\xEF\xBB\xBF)?(?:<\?xml\s[^>]*?\?>)?(?:\s++|<!--(?:(?!-->).)*+-->)*+\K<!DOCTYPE\s+html\s+PUBLIC\s+(["\'])-//W3C//DTD XHTML (?:1\.1|1\.0 (?:Strict|Transitional|Frameset))//EN\1'
			. '\s+(["\'])https?://www\.w3\.org/TR/xhtml1[1]?/DTD/xhtml1(?:1|-strict|-transitional|-frameset)\.dtd\2\s*>~s';
		$found   = 0;
		$without = preg_replace( $doctype, '', $xml, 1, $found );
		if ( null === $without || ! $found ) {
			return $xml;
		}

		// The five XML names stay, and so does everything that is not markup text.
		// Browsers read lang and rang as other characters than this table, so both stay unresolved.
		$characters = array_diff(
			array_flip( get_html_translation_table( HTML_ENTITIES, ENT_QUOTES | ENT_HTML401, 'UTF-8' ) ),
			array( '&', '<', '>', '"', "'" )
		);
		unset( $characters['&lang;'], $characters['&rang;'] );
		$written = preg_replace_callback(
			// An unclosed section runs to the end, so that no later start searches it again.
			'~<!\[CDATA\[.*?(?:\]\]>|\z)|<!--.*?(?:-->|\z)|<\?.*?(?:\?>|\z)|&[A-Za-z][A-Za-z0-9]*+;~s',
			static fn( array $found ): string => $characters[ $found[0] ] ?? $found[0],
			$without
		);
		if ( null === $written ) {
			throw new Epub_Error( 'invalid_xml' );
		}
		return $written;
	}

	/**
	 * The start of a text, at most so many bytes and ending between two characters.
	 *
	 * @param string $text  Text.
	 * @param int    $bytes Most bytes.
	 */
	public static function clip( string $text, int $bytes ): string {
		if ( strlen( $text ) <= $bytes ) {
			return $text;
		}
		$start = substr( $text, 0, $bytes );
		while ( '' !== $start && ! preg_match( '//u', $start ) ) {
			$start = substr( $start, 0, -1 );
		}
		return $start;
	}

	/**
	 * Resolve a relative reference inside the archive without filesystem access.
	 */
	public static function resolve( string $from, string $href ): string {
		self::check_time();
		if ( strlen( $href ) > self::MAX_REFERENCE_BYTES ) {
			throw new Epub_Error( 'invalid_reference' );
		}
		// Browsers drop spaces and controls around a reference before they follow it.
		$href = trim( $href, "\x00..\x20" );
		if ( '' === $href || preg_match( '/%(?:2f|5c)/i', $href ) ) {
			throw new Epub_Error( 'invalid_reference' );
		}

		$relative = rawurldecode( $href );
		if ( ! self::valid_path( $relative, true ) ) {
			throw new Epub_Error( 'invalid_reference' );
		}

		$parent = dirname( $from );
		$parts  = '.' === $parent ? array() : explode( '/', $parent );
		foreach ( explode( '/', $relative ) as $part ) {
			if ( '..' === $part ) {
				if ( ! $parts ) {
					throw new Epub_Error( 'invalid_reference' );
				}
				array_pop( $parts );
			} elseif ( '.' !== $part ) {
				$parts[] = $part;
			}
		}

		return implode( '/', $parts );
	}

	/**
	 * Whether a disk could store two of these names as one file, so that an unchecked file
	 * would replace a checked one. Disks ignore case and the way accents are composed.
	 *
	 * @param string[] $paths    Valid, different paths.
	 * @param bool     $intl     Use the intl extension if present.
	 * @param bool     $mbstring Use the mbstring extension if present.
	 * @return bool
	 */
	public static function names_collide( array $paths, bool $intl = true, bool $mbstring = true ): bool {
		$intl     = $intl && class_exists( \Normalizer::class );
		$mbstring = $mbstring && function_exists( 'mb_convert_case' );
		$seen     = array();
		$compared = 0;
		$shapes   = array();
		foreach ( $paths as $path ) {
			self::check_time();
			$name = $intl ? (string) \Normalizer::normalize( $path, \Normalizer::FORM_D ) : $path;
			$name = $mbstring ? mb_convert_case( $name, MB_CASE_FOLD, 'UTF-8' ) : strtolower( $name );
			if ( $intl ) {
				$name = (string) \Normalizer::normalize( $name, \Normalizer::FORM_C );
			}
			if ( isset( $seen[ $name ] ) ) {
				return true;
			}
			$seen[ $name ] = true;
			if ( $intl && $mbstring ) {
				continue;
			}

			// Compare the shape of names: every character outside ASCII counts as "some letter".
			$decomposed = false;
			$shape      = preg_replace_callback(
				'/\X/u',
				static function ( array $cluster ) use ( &$decomposed ): string {
					if ( ! preg_match( '/[^\x00-\x7f]/', $cluster[0] ) ) {
						return $cluster[0];
					}
					$decomposed = $decomposed || preg_match_all( '/./su', $cluster[0] ) > 1;
					return "\x01";
				},
				$name
			);
			if ( $mbstring ) {
				// Without intl, a composed and a decomposed spelling cannot be told apart.
				if ( isset( $shapes[ $shape ][ (int) ! $decomposed ] ) ) {
					return true;
				}
				$shapes[ $shape ][ (int) $decomposed ] = true;
				continue;
			}
			$others = $shapes[ $shape ] ?? array();
			foreach ( $others as $other ) {
				// The comparisons without mbstring get a budget in bytes as well.
				$compared += strlen( $name );
				if ( $compared > 4194304 ) {
					return true;
				}
				if ( ! $intl && $other['decomposed'] !== $decomposed ) {
					return true;
				}
				if ( preg_match( '/\A' . preg_quote( $other['name'], '/' ) . '\z/iu', $name ) ) {
					return true;
				}
			}
			// Without mbstring names of one shape are compared in pairs, so their number is limited.
			if ( count( $others ) >= 200 ) {
				return true;
			}
			$shapes[ $shape ][] = compact( 'name', 'decomposed' );
		}
		return false;
	}

	/**
	 * Whether an entry name is short enough to work with and safe to unpack.
	 *
	 * @param string $path Name in UTF-8, without a final slash.
	 */
	private static function valid_name( string $path ): bool {
		// Code page 437 writes a byte as up to three bytes of UTF-8.
		return strlen( $path ) <= self::MAX_REFERENCE_BYTES && self::valid_path( $path )
			&& substr_count( $path, '/' ) <= self::MAX_FOLDERS && ! preg_match( self::TRIMMED_NAMES, $path ) && ! preg_match( self::MARK_RUN, $path );
	}

	private static function valid_path( string $path, bool $relative_reference = false ): bool {
		return '' !== $path && (bool) preg_match( '//u', $path )
			&& ! preg_match( '~^/|/$|//|[\\\\\\\\:#?\x00-\x1f\x7f]~', $path )
			&& ( $relative_reference || ! preg_match( '~(?:^|/)\.{1,2}(?:/|$)~', $path ) );
	}
}

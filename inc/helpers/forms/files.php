<?php

// File fields: what a form accepts, the input it prints, and the check every uploaded file goes through.
//
// A file field is one entry of the 'fields' map a form already gives devbase_form_send(), with 'type' => 'file':
//
//   'photos' => array(
//       'label'     => 'Photos',
//       'type'      => 'file',
//       'accept'    => 'images',   // 'images', 'documents', an extension, or a list of these
//       'max_files' => 5,          // default 1
//       'max_size'  => 10,         // MB per file, default 10 (never above what the server takes)
//       'required'  => false,
//       'shrink'    => 2400,       // photos larger than this many pixels are made smaller in the browser; 0 = never
//   ),
//
// and one call in the template, with the same settings:
//
//   {{ function('devbase_form_file_input', 'photos', spec, { id: 'photos', class: 'field' })|raw }}
//   <p data-error-for="photos"></p>
//
// Files are checked here, stored by devbase_form_store() once every gate has passed, and read back through
// inc/forms/files.php (private folder, signed links, deletion). A refused submission leaves nothing behind.

/** Every kind of file a form may accept: extension => MIME type. What runs or can carry a script (SVG, HTML, PHP...) is not here, and cannot be added by a form. */
const DEVBASE_FORM_FILE_TYPES = array(
	'jpg'  => 'image/jpeg',
	'jpeg' => 'image/jpeg',
	'png'  => 'image/png',
	'webp' => 'image/webp',
	'gif'  => 'image/gif',
	'pdf'  => 'application/pdf',
	'doc'  => 'application/msword',
	'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
	'odt'  => 'application/vnd.oasis.opendocument.text',
	'rtf'  => 'application/rtf',
	'txt'  => 'text/plain',
	'csv'  => 'text/csv',
	'xls'  => 'application/vnd.ms-excel',
	'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
	'ods'  => 'application/vnd.oasis.opendocument.spreadsheet',
	'ppt'  => 'application/vnd.ms-powerpoint',
	'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
	'mp3'  => 'audio/mpeg',
	'm4a'  => 'audio/mp4',
	'wav'  => 'audio/wav',
	'mp4'  => 'video/mp4',
	'mov'  => 'video/quicktime',
	'zip'  => 'application/zip',
);

const DEVBASE_FORM_FILE_GROUPS = array(
	'images'    => array( 'jpg', 'jpeg', 'png', 'webp', 'gif' ),
	'documents' => array( 'pdf', 'doc', 'docx', 'odt', 'rtf', 'txt', 'csv', 'xls', 'xlsx', 'ods', 'ppt', 'pptx' ),
);

/** Whether an entry of a form's 'fields' map is a file field. */
function devbase_form_is_file_field( $spec ) {
	return is_array( $spec ) && 'file' === ( $spec['type'] ?? '' );
}

/**
 * A file field's settings, complete.
 *
 * @param array $spec As written by the form (see the top of this file).
 * @return array{types: array<string,string>, max_files: int, max_size: int, required: bool, shrink: int} max_size in bytes.
 */
function devbase_form_file_spec( array $spec ) {
	$types = array();

	foreach ( (array) ( $spec['accept'] ?? 'images' ) as $wanted ) {
		$wanted = strtolower( ltrim( (string) $wanted, '.' ) );

		foreach ( DEVBASE_FORM_FILE_GROUPS[ $wanted ] ?? array( $wanted ) as $extension ) {
			if ( isset( DEVBASE_FORM_FILE_TYPES[ $extension ] ) ) {
				$types[ $extension ] = DEVBASE_FORM_FILE_TYPES[ $extension ];
			}
		}
	}

	$megabytes = (float) ( $spec['max_size'] ?? 10 );

	return array(
		'types'     => $types,
		'max_files' => max( 1, (int) ( $spec['max_files'] ?? 1 ) ),
		'max_size'  => (int) max( 1, min( $megabytes * MB_IN_BYTES, wp_max_upload_size() ) ),
		'required'  => ! empty( $spec['required'] ),
		'shrink'    => max( 0, (int) ( $spec['shrink'] ?? 2400 ) ),
	);
}

/** The words a visitor may see about their files, shared by the server's answer and assets/js/forms.js. */
function devbase_form_file_messages( array $spec ) {
	$extensions = array_diff( array_keys( $spec['types'] ), array( 'jpeg' ) );

	return array(
		'required' => __( 'Please choose a file.', 'devbase_parent_theme' ),
		'many'     => sprintf(
			/* translators: %d: how many files a form accepts. */
			_n( 'You can send %d file.', 'You can send up to %d files.', $spec['max_files'], 'devbase_parent_theme' ),
			$spec['max_files']
		),
		/* translators: 1: the file's name (filled in later), 2: a size, e.g. "10 MB". */
		'size'     => sprintf( __( '%1$s is too large. The limit is %2$s.', 'devbase_parent_theme' ), '{file}', size_format( $spec['max_size'], $spec['max_size'] % MB_IN_BYTES ? 1 : 0 ) ),
		/* translators: 1: the file's name (filled in later), 2: file types, e.g. "JPG, PNG". */
		'type'     => sprintf( __( '%1$s cannot be sent. Accepted: %2$s.', 'devbase_parent_theme' ), '{file}', strtoupper( implode( ', ', $extensions ) ) ),
		/* translators: %s: the file's name (filled in later). */
		'failed'   => sprintf( __( '%s did not arrive. Please try again.', 'devbase_parent_theme' ), '{file}' ),
		'total'    => __( 'These files are too large to send together. Please remove one.', 'devbase_parent_theme' ),
		'remove'   => __( 'Remove', 'devbase_parent_theme' ),
	);
}

/**
 * The <input type="file"> of a file field, with everything assets/js/forms.js needs: it checks each file as it is
 * chosen, makes large photos smaller, and lists what was chosen (each with a Remove button) in a
 * <ul class="devbase-files"> right after the input.
 *
 * @param string $name       The field's name in the form's 'fields' map.
 * @param array  $spec       Its settings, the same as in the handler.
 * @param array  $attributes More attributes for the input (id, class, aria-describedby...). true prints the name alone.
 * @return string HTML, already escaped.
 */
function devbase_form_file_input( $name, array $spec = array(), array $attributes = array() ) {
	$spec  = devbase_form_file_spec( $spec );
	$post  = wp_convert_hr_to_bytes( (string) ini_get( 'post_max_size' ) );
	$attrs = array_merge( $attributes, array(
		'type'                => 'file',
		'name'                => $name . '[]',
		// The MIME types matter on an iPhone: seeing image/jpeg, it converts its own HEIC photos.
		'accept'              => implode( ',', array_unique( array_merge( array_values( $spec['types'] ), array_map( function ( $extension ) {
			return '.' . $extension;
		}, array_keys( $spec['types'] ) ) ) ) ),
		'multiple'            => $spec['max_files'] > 1,
		'required'            => $spec['required'],
		'data-devbase-files'  => (string) $spec['max_files'],
		'data-max-size'       => (string) $spec['max_size'],
		'data-max-total'      => (string) ( $post > 0 ? max( 1, $post - 256 * KB_IN_BYTES ) : 0 ), // room for the other fields
		'data-shrink'         => (string) $spec['shrink'],
		'data-files-messages' => (string) wp_json_encode( devbase_form_file_messages( $spec ) ),
	) );

	if ( $spec['required'] && ! isset( $attrs['data-error'] ) ) {
		$attrs['data-error'] = devbase_form_file_messages( $spec )['required'];
	}

	$html = '<input';

	foreach ( $attrs as $attribute => $value ) {
		if ( false === $value || null === $value ) {
			continue;
		}
		$html .= ' ' . esc_attr( (string) $attribute ) . ( true === $value ? '' : '="' . esc_attr( (string) $value ) . '"' );
	}

	return $html . '>';
}

/**
 * The files sent for one field, checked. Nothing is stored yet: each entry still points at PHP's temporary file, which
 * devbase_form_store() moves once the submission is accepted.
 *
 * @param string $name  The field's name.
 * @param array  $spec  Its settings (raw, as written by the form).
 * @param array  $files As in $_FILES.
 * @return array{files: array<int, array{name: string, type: string, size: int, tmp: string}>, error: string}
 */
function devbase_form_collect_files( $name, array $spec, array $files ) {
	$spec     = devbase_form_file_spec( $spec );
	$messages = devbase_form_file_messages( $spec );
	$sent     = $files[ $name ] ?? null;
	$out      = array();
	$rows     = array();

	if ( is_array( $sent ) && isset( $sent['name'], $sent['tmp_name'], $sent['error'] ) ) {
		foreach ( (array) $sent['name'] as $i => $file_name ) {
			$tmp   = ( (array) $sent['tmp_name'] )[ $i ] ?? '';
			$error = ( (array) $sent['error'] )[ $i ] ?? UPLOAD_ERR_NO_FILE;

			// photos[a][b]: not a field this theme prints.
			if ( is_string( $file_name ) && is_string( $tmp ) && is_scalar( $error ) && UPLOAD_ERR_NO_FILE !== (int) $error ) {
				$rows[] = array( 'name' => $file_name, 'tmp' => $tmp, 'error' => (int) $error );
			}
		}
	}

	$fail = function ( $key, $file = '' ) use ( $messages ) {
		return array( 'files' => array(), 'error' => str_replace( '{file}', $file, $messages[ $key ] ) );
	};

	if ( ! $rows ) {
		return $spec['required'] ? $fail( 'required' ) : array( 'files' => array(), 'error' => '' );
	}

	if ( count( $rows ) > $spec['max_files'] ) {
		return $fail( 'many' );
	}

	foreach ( $rows as $row ) {
		$shown = devbase_form_file_name( $row['name'] );

		if ( in_array( $row['error'], array( UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ), true ) ) {
			return $fail( 'size', $shown );
		}

		if ( UPLOAD_ERR_OK !== $row['error'] || ! devbase_form_is_upload( $row['tmp'] ) || ! filesize( $row['tmp'] ) ) {
			return $fail( 'failed', $shown );
		}

		if ( filesize( $row['tmp'] ) > $spec['max_size'] ) {
			return $fail( 'size', $shown );
		}

		// By content, not only by name. A photo with the wrong extension gets the right one ('proper_filename').
		$real = wp_check_filetype_and_ext( $row['tmp'], $shown, $spec['types'] );

		if ( ! empty( $real['proper_filename'] ) ) {
			$shown = devbase_form_file_name( $real['proper_filename'] );
		}

		$extension = strtolower( (string) $real['ext'] );

		if ( '' === $extension || ( $spec['types'][ $extension ] ?? '' ) !== $real['type'] ) {
			return $fail( 'type', $shown );
		}

		// Where the photo was taken, on what phone, and when: not ours to keep.
		if ( 0 === strpos( $real['type'], 'image/' ) && ! devbase_form_strip_image_metadata( $row['tmp'], $real['type'] ) ) {
			return $fail( 'type', $shown );
		}

		clearstatcache( true, $row['tmp'] );
		$out[] = array( 'name' => $shown, 'type' => $real['type'], 'size' => (int) filesize( $row['tmp'] ), 'tmp' => $row['tmp'] );
	}

	return array( 'files' => $out, 'error' => '' );
}

/** A visitor's file name, safe to show and to send in a header, and never longer than 120 characters. */
function devbase_form_file_name( $name ) {
	$name      = sanitize_file_name( wp_basename( wp_check_invalid_utf8( (string) $name, true ) ) );
	$extension = pathinfo( $name, PATHINFO_EXTENSION );
	$stem      = mb_substr( pathinfo( $name, PATHINFO_FILENAME ), 0, 110 );

	return ( '' !== $stem ? $stem : 'file' ) . ( '' !== $extension ? '.' . mb_substr( $extension, 0, 8 ) : '' );
}

/** Whether a path is a file PHP itself just received. The filter is for tests, which cannot make a real upload. */
function devbase_form_is_upload( $path ) {
	return '' !== $path && ( is_uploaded_file( $path ) || ( (bool) apply_filters( 'devbase/forms/accept_local_file', false, $path ) && is_file( $path ) ) );
}

/**
 * Removes what a photo says beyond its pixels (EXIF with the place it was taken, XMP, comments, a second picture hidden
 * after the end), without recompressing it. A JPEG keeps its orientation, or it would lie on its side.
 *
 * @return bool False when the file is not a well-formed image of that type, or could not be written.
 */
function devbase_form_strip_image_metadata( $path, $type ) {
	if ( 'image/gif' === $type ) {
		return true; // carries no EXIF
	}

	$data  = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local temporary file.
	$clean = 'image/jpeg' === $type ? devbase_form_clean_jpeg( $data ) : ( 'image/png' === $type ? devbase_form_clean_png( $data ) : devbase_form_clean_webp( $data ) );

	if ( '' === $clean ) {
		return false;
	}

	return $clean === $data || strlen( $clean ) === file_put_contents( $path, $clean ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
}

function devbase_form_clean_jpeg( $data ) {
	if ( "\xFF\xD8" !== substr( $data, 0, 2 ) ) {
		return '';
	}

	$out         = '';
	$orientation = 1;
	$at          = 2;
	$scanned     = false;
	$length      = strlen( $data );

	while ( $at + 1 < $length ) {
		if ( "\xFF" !== $data[ $at ] ) {
			return '';
		}

		$marker = ord( $data[ $at + 1 ] );

		if ( 0xFF === $marker ) { // padding
			++$at;
			continue;
		}

		if ( 0xD9 === $marker ) { // the end; anything after it is dropped
			break;
		}

		if ( $at + 4 > $length ) {
			break;
		}

		$size    = unpack( 'n', substr( $data, $at + 2, 2 ) )[1];
		$segment = substr( $data, $at, $size + 2 );

		if ( $size < 2 || strlen( $segment ) !== $size + 2 ) {
			return '';
		}

		$at += $size + 2;

		if ( 0xE1 === $marker && "Exif\0\0" === substr( $segment, 4, 6 ) ) {
			$orientation = devbase_form_exif_orientation( substr( $segment, 10 ) );
		}

		// Kept: everything needed to draw it, and the color profile. JFIF is APP0, ICC is APP2, Adobe's color flag is APP14.
		$is_info = ( $marker >= 0xE0 && $marker <= 0xEF ) || 0xFE === $marker;

		if ( ! $is_info || 0xE0 === $marker || 0xEE === $marker || ( 0xE2 === $marker && "ICC_PROFILE\0" === substr( $segment, 4, 12 ) ) ) {
			$out .= $segment;
		}

		if ( 0xDA === $marker ) { // the pixels, up to the next real marker
			$scanned = true;
			$next    = preg_match( '/\xFF[^\x00\xFF\xD0-\xD7]/', $data, $found, PREG_OFFSET_CAPTURE, $at ) ? $found[0][1] : $length;
			$out    .= substr( $data, $at, $next - $at );
			$at      = $next;
		}
	}

	if ( ! $scanned ) {
		return '';
	}

	$exif = '';

	if ( $orientation > 1 ) { // the smallest EXIF block there is: one entry, the orientation
		$tiff = "MM\0\x2A\0\0\0\x08" . "\0\x01" . "\x01\x12\0\x03\0\0\0\x01" . pack( 'n', $orientation ) . "\0\0" . "\0\0\0\0";
		$exif = "\xFF\xE1" . pack( 'n', 8 + strlen( $tiff ) ) . "Exif\0\0" . $tiff;
	}

	return "\xFF\xD8" . $exif . $out . "\xFF\xD9";
}

/** The orientation (1 to 8) written in an EXIF block; 1 when it says nothing readable. */
function devbase_form_exif_orientation( $tiff ) {
	$order = substr( $tiff, 0, 2 );

	if ( ! in_array( $order, array( 'II', 'MM' ), true ) || strlen( $tiff ) < 14 ) {
		return 1;
	}

	$short = 'II' === $order ? 'v' : 'n';
	$start = unpack( 'II' === $order ? 'V' : 'N', substr( $tiff, 4, 4 ) )[1];

	if ( $start + 2 > strlen( $tiff ) ) {
		return 1;
	}

	$count = unpack( $short, substr( $tiff, $start, 2 ) )[1];

	for ( $i = 0; $i < $count; $i++ ) {
		$entry = substr( $tiff, $start + 2 + 12 * $i, 12 );

		if ( strlen( $entry ) < 12 ) {
			break;
		}

		if ( 0x0112 === unpack( $short, $entry )[1] ) {
			$value = unpack( $short, substr( $entry, 8, 2 ) )[1];

			return $value >= 1 && $value <= 8 ? $value : 1;
		}
	}

	return 1;
}

function devbase_form_clean_png( $data ) {
	if ( "\x89PNG\r\n\x1A\n" !== substr( $data, 0, 8 ) ) {
		return '';
	}

	$out = substr( $data, 0, 8 );
	$at  = 8;

	while ( $at + 12 <= strlen( $data ) ) {
		$size  = unpack( 'N', substr( $data, $at, 4 ) )[1];
		$type  = substr( $data, $at + 4, 4 );
		$chunk = substr( $data, $at, $size + 12 );

		if ( strlen( $chunk ) !== $size + 12 ) {
			return '';
		}

		if ( ! in_array( $type, array( 'eXIf', 'tEXt', 'zTXt', 'iTXt', 'tIME' ), true ) ) {
			$out .= $chunk;
		}

		if ( 'IEND' === $type ) {
			return $out;
		}

		$at += $size + 12;
	}

	return '';
}

function devbase_form_clean_webp( $data ) {
	if ( 'RIFF' !== substr( $data, 0, 4 ) || 'WEBP' !== substr( $data, 8, 4 ) ) {
		return '';
	}

	$out = '';
	$end = min( strlen( $data ), 8 + unpack( 'V', substr( $data, 4, 4 ) )[1] );
	$at  = 12;

	while ( $at + 8 <= $end ) {
		$type  = substr( $data, $at, 4 );
		$size  = unpack( 'V', substr( $data, $at + 4, 4 ) )[1];
		$whole = 8 + $size + ( $size % 2 );
		$chunk = substr( $data, $at, $whole );

		if ( strlen( $chunk ) < 8 + $size ) {
			return '';
		}

		if ( 'VP8X' === $type && $size >= 1 ) {
			$chunk[8] = chr( ord( $chunk[8] ) & ~0x0C ); // "has EXIF" and "has XMP": no longer
		}

		if ( 'EXIF' !== $type && 'XMP ' !== $type ) {
			$out .= $chunk;
		}

		$at += $whole;
	}

	return '' === $out ? '' : 'RIFF' . pack( 'V', 4 + strlen( $out ) ) . 'WEBP' . $out;
}
